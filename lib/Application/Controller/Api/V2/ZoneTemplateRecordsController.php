<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2026 Poweradmin Development Team
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace Poweradmin\Application\Controller\Api\V2;

use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Http\ListSort;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Repository\ZoneTemplateRepositoryInterface;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Service\Template\ZoneTemplateRecordValidationService;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * /api/v2/zone-templates/{id}/records: lists, creates, updates and deletes the records of a zone template.
 */
class ZoneTemplateRecordsController extends PublicApiController
{
    /** Fields accepted by the `sort` parameter of GET /zone-templates/{id}/records */
    private const RECORD_SORT_FIELDS = ['name', 'type', 'content', 'ttl', 'priority'];

    protected function acceptsZoneRestrictedKey(): bool
    {
        return false;
    }

    private ZoneTemplateRepositoryInterface $repository;
    private ApiPermissionService $apiPermissionService;
    private ?ZoneTemplateRecordValidationService $recordValidationService = null;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);
        $this->repository = $this->services()->zoneTemplateRepository();
        $this->apiPermissionService = $this->services()->apiPermissionService();
    }

    /**
     * Check a template record against the validator for its type.
     *
     * Built on demand because the validator registry instantiates every record-type
     * validator, which is wasted work on the read endpoints.
     *
     * @param array<string, mixed>|null $stored The stored row an update replaces, null when adding
     */
    private function validateTemplateRecord(int $templateId, int $recordId, string $name, string $type, string $content, int $ttl, int $priority, ?array $stored = null): ?JsonResponse
    {
        $this->recordValidationService ??= new ZoneTemplateRecordValidationService(
            $this->services()->dnsValidatorRegistry()
        );

        $result = $this->recordValidationService->validate(
            $name,
            $type,
            $content,
            $ttl,
            $priority,
            (int)$this->config->get('dns', 'ttl', 3600),
            $stored
        );

        if ($result->isValid()) {
            $result = $this->recordValidationService->validateCnameSiblings(
                $name,
                $type,
                $this->repository->getZoneTemplateRecords($templateId),
                $recordId,
                $stored
            );
        }

        return $result->isValid() ? null : $this->returnApiError($result->getFirstError(), 400);
    }

    /**
     * Handle zone template record requests
     */
    public function run(): void
    {
        $method = $this->request->getMethod();

        $response = match ($method) {
            'GET' => isset($this->pathParameters['template_id']) ? $this->getRecord() : $this->listRecords(),
            'POST' => $this->createRecord(),
            'PUT' => $this->updateRecord(),
            'DELETE' => $this->deleteRecord(),
            default => $this->methodNotAllowed(['GET', 'POST', 'PUT', 'DELETE']),
        };

        $this->sendAndHalt($response);
    }

    private function canViewTemplate(int $userId, int $templateId): bool
    {
        // Viewing zone templates requires a zone-template permission (matches the web
        // UI); global, own and group-shared templates are then readable within that.
        if (!$this->apiPermissionService->canViewZoneTemplates($userId)) {
            return false;
        }

        if ($this->apiPermissionService->userHasPermission($userId, Permission::PERM_USER_IS_UEBERUSER)) {
            return true;
        }

        $owner = $this->repository->getOwner($templateId);
        if ($owner === 0) {
            return true;
        }

        return $this->repository->isOwner($templateId, $userId)
            || ($owner !== null && $this->repository->isSharedWithUser($templateId, $userId));
    }

    private function canEditTemplate(int $userId, int $templateId): bool
    {
        if (!$this->apiPermissionService->canEditZoneTemplate($userId)) {
            return false;
        }

        if ($this->apiPermissionService->userHasPermission($userId, Permission::PERM_USER_IS_UEBERUSER)) {
            return true;
        }

        $owner = $this->repository->getOwner($templateId);
        if ($owner === 0) {
            return false;
        }

        return $this->repository->isOwner($templateId, $userId)
            || ($owner !== null && $this->repository->isSharedWithUser($templateId, $userId));
    }

    private function formatRecord(array $record): array
    {
        return [
            'id' => (int)$record['id'],
            'name' => $record['name'],
            'type' => $record['type'],
            'content' => $this->stripTxtQuotes($record['content'], $record['type']),
            'ttl' => (int)$record['ttl'],
            'priority' => (int)($record['prio'] ?? 0),
        ];
    }

    #[OA\Get(
        path: '/v2/zone-templates/{id}/records',
        operationId: 'v2ListZoneTemplateRecords',
        summary: 'List all records in a zone template',
        tags: ['zone-templates'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Zone template ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'type',
                in: 'query',
                description: 'Filter by record type (case-insensitive exact match)',
                required: false,
                schema: new OA\Schema(type: 'string', example: 'MX')
            ),
            new OA\Parameter(
                name: 'name',
                in: 'query',
                description: 'Case-insensitive substring filter on the record name',
                required: false,
                schema: new OA\Schema(type: 'string', example: 'mail')
            ),
            new OA\Parameter(
                name: 'content',
                in: 'query',
                description: 'Case-insensitive substring filter on the record content',
                required: false,
                schema: new OA\Schema(type: 'string', example: '[NS1]')
            ),
            new OA\Parameter(
                name: 'q',
                in: 'query',
                description: 'Case-insensitive substring filter on the record name or content',
                required: false,
                schema: new OA\Schema(type: 'string', example: 'mail')
            ),
            new OA\Parameter(
                name: 'sort',
                in: 'query',
                description: 'Sort order: comma-separated fields, each optionally suffixed with :asc or :desc. Allowed fields: name, type, content, ttl, priority. Default: name in database order (sort=name uses natural, case-insensitive order)',
                required: false,
                schema: new OA\Schema(type: 'string', example: 'type,name')
            ),
            new OA\Parameter(
                name: 'page',
                in: 'query',
                description: 'Page number, starting at 1 (only used together with per_page)',
                required: false,
                schema: new OA\Schema(type: 'integer', default: 1, minimum: 1)
            ),
            new OA\Parameter(
                name: 'per_page',
                in: 'query',
                description: 'Items per page, capped at 10000. Omit or set to 0 to return all items without a pagination object',
                required: false,
                schema: new OA\Schema(type: 'integer', default: 0, minimum: 0)
            )
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'List of zone template records',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['success', 'data'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(
                            property: 'pagination',
                            description: 'Only present when per_page is given',
                            type: 'object',
                            required: ['current_page', 'per_page', 'total', 'last_page'],
                            properties: [
                                new OA\Property(property: 'current_page', type: 'integer', example: 1),
                                new OA\Property(property: 'per_page', type: 'integer', example: 25),
                                new OA\Property(property: 'total', type: 'integer', example: 40),
                                new OA\Property(property: 'last_page', type: 'integer', example: 2),
                            ]
                        ),
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            required: ['records'],
                            properties: [
                                new OA\Property(
                                    property: 'records',
                                    type: 'array',
                                    items: new OA\Items(
                                        type: 'object',
                                        required: ['id', 'name', 'type', 'content', 'ttl', 'priority'],
                                        properties: [
                                            new OA\Property(property: 'id', type: 'integer', example: 1),
                                            new OA\Property(property: 'name', type: 'string', example: '[ZONE]'),
                                            new OA\Property(property: 'type', type: 'string', example: 'SOA'),
                                            new OA\Property(property: 'content', type: 'string', example: '[NS1] [HOSTMASTER] [SERIAL] 28800 7200 604800 86400'),
                                            new OA\Property(property: 'ttl', type: 'integer', example: 86400),
                                            new OA\Property(property: 'priority', type: 'integer', example: 0)
                                        ]
                                    )
                                )
                            ]
                        )
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Invalid sort parameter'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Zone template not found'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function listRecords(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();
            $templateId = (int)$this->pathParameters['id'];
            if (!$this->repository->zoneTemplateExists($templateId)) {
                return $this->returnApiError('Zone template not found', 404);
            }

            if (!$this->canViewTemplate($userId, $templateId)) {
                return $this->returnApiError('You do not have permission to view this zone template', 403);
            }

            $sort = ListSort::fromQuery($this->request->query->get('sort'), self::RECORD_SORT_FIELDS);
            if ($sort->error !== null) {
                return $this->returnApiError($sort->error, 400);
            }
            $records = $this->repository->getZoneTemplateRecords($templateId);
            $formattedRecords = array_map([$this, 'formatRecord'], $records);

            // Filter, sort and page the values the client sees, like the zone record list
            $type = trim((string)$this->request->query->get('type', ''));
            if ($type !== '') {
                $formattedRecords = array_filter($formattedRecords, static fn(array $r): bool => strcasecmp($r['type'], $type) === 0);
            }
            [$formattedRecords, $extra] = $this->filterSortAndPage($formattedRecords, $sort, [
                'name' => static fn(array $r): array => [$r['name']],
                'content' => static fn(array $r): array => [$r['content']],
                'q' => static fn(array $r): array => [$r['name'], $r['content']],
            ]);

            return $this->returnApiResponse(['records' => $formattedRecords], true, null, 200, $extra);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZoneTemplateRecordsController::listRecords', 'Failed to fetch zone template records');
        }
    }

    #[OA\Post(
        path: '/v2/zone-templates/{id}/records',
        operationId: 'v2CreateZoneTemplateRecord',
        summary: 'Create a new record in a zone template',
        tags: ['zone-templates'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Zone template ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                type: 'object',
                required: ['name', 'type', 'content'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', example: '[ZONE]'),
                    new OA\Property(property: 'type', type: 'string', example: 'A'),
                    new OA\Property(property: 'content', type: 'string', example: '192.168.1.1'),
                    new OA\Property(property: 'ttl', type: 'integer', example: 86400),
                    new OA\Property(property: 'priority', type: 'integer', example: 0)
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Zone template record created successfully',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['success', 'data'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            required: ['id'],
                            properties: [
                                new OA\Property(property: 'id', type: 'integer', example: 5)
                            ]
                        )
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad Request'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Zone template not found'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function createRecord(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();
            $templateId = (int)$this->pathParameters['id'];

            if (!$this->repository->zoneTemplateExists($templateId)) {
                return $this->returnApiError('Zone template not found', 404);
            }

            if (!$this->canEditTemplate($userId, $templateId)) {
                return $this->returnApiError('You do not have permission to edit this zone template', 403);
            }

            $data = $this->getJsonInput();

            if (
                !$data || !isset($data['name']) || !isset($data['type']) || !isset($data['content']) ||
                trim($data['name']) === '' || trim($data['type']) === '' || trim($data['content']) === ''
            ) {
                return $this->returnApiError('Missing required fields: name, type, content', 400);
            }

            $name = trim($data['name']);
            $type = strtoupper(trim($data['type']));
            $content = trim($data['content']);
            $ttl = isset($data['ttl']) ? (int)$data['ttl'] : (int)$this->config->get('dns', 'ttl');
            $priority = isset($data['priority']) ? (int)$data['priority'] : 0;

            if (!$this->apiPermissionService->canWriteTemplateRecordType($userId, $type)) {
                return $this->returnApiError('You do not have permission to store this record type in a zone template', 403);
            }

            $validationError = $this->validateTemplateRecord($templateId, 0, $name, $type, $content, $ttl, $priority);
            if ($validationError !== null) {
                return $validationError;
            }

            $recordId = $this->repository->addRecord($templateId, $name, $type, $content, $ttl, $priority);

            $this->services()->auditService()->logApiZoneTemplateRecordAdd($templateId, $recordId, $name, $type);

            return $this->returnApiResponse(['id' => $recordId], true, null, 201);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZoneTemplateRecordsController::createRecord', 'Failed to create zone template record');
        }
    }

    #[OA\Get(
        path: '/v2/zone-templates/{template_id}/records/{id}',
        operationId: 'v2GetZoneTemplateRecord',
        summary: 'Get a specific record in a zone template',
        tags: ['zone-templates'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        parameters: [
            new OA\Parameter(
                name: 'template_id',
                description: 'Zone template ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'id',
                description: 'Record ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Zone template record details',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['success', 'data'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            required: ['record'],
                            properties: [
                                new OA\Property(
                                    property: 'record',
                                    type: 'object',
                                    required: ['id', 'name', 'type', 'content', 'ttl', 'priority'],
                                    properties: [
                                        new OA\Property(property: 'id', type: 'integer', example: 1),
                                        new OA\Property(property: 'name', type: 'string', example: '[ZONE]'),
                                        new OA\Property(property: 'type', type: 'string', example: 'SOA'),
                                        new OA\Property(property: 'content', type: 'string', example: '[NS1] [HOSTMASTER] [SERIAL] 28800 7200 604800 86400'),
                                        new OA\Property(property: 'ttl', type: 'integer', example: 86400),
                                        new OA\Property(property: 'priority', type: 'integer', example: 0)
                                    ]
                                )
                            ]
                        )
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Record not found'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function getRecord(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();
            $templateId = (int)$this->pathParameters['template_id'];
            $recordId = (int)$this->pathParameters['id'];

            if (!$this->repository->zoneTemplateExists($templateId)) {
                return $this->returnApiError('Zone template not found', 404);
            }

            if (!$this->canViewTemplate($userId, $templateId)) {
                return $this->returnApiError('You do not have permission to view this zone template', 403);
            }

            $record = $this->repository->getZoneTemplateRecordById($recordId);
            if (empty($record) || (int)$record['zone_templ_id'] !== $templateId) {
                return $this->returnApiError('Record not found in this zone template', 404);
            }

            return $this->returnApiResponse(['record' => $this->formatRecord($record)]);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZoneTemplateRecordsController::getRecord', 'Failed to fetch zone template record');
        }
    }

    #[OA\Put(
        path: '/v2/zone-templates/{template_id}/records/{id}',
        operationId: 'v2UpdateZoneTemplateRecord',
        summary: 'Update a record in a zone template',
        tags: ['zone-templates'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        parameters: [
            new OA\Parameter(
                name: 'template_id',
                description: 'Zone template ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'id',
                description: 'Record ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                type: 'object',
                required: ['name', 'type', 'content'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', example: '[ZONE]'),
                    new OA\Property(property: 'type', type: 'string', example: 'A'),
                    new OA\Property(property: 'content', type: 'string', example: '192.168.1.2'),
                    new OA\Property(property: 'ttl', type: 'integer', example: 86400),
                    new OA\Property(property: 'priority', type: 'integer', example: 0)
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Zone template record updated successfully',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['success', 'data'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'message', type: 'string', example: 'Zone template record updated successfully'),
                        new OA\Property(property: 'data', type: 'object', nullable: true, example: null)
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad Request'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Record not found'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function updateRecord(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();
            $templateId = (int)$this->pathParameters['template_id'];
            $recordId = (int)$this->pathParameters['id'];

            if (!$this->repository->zoneTemplateExists($templateId)) {
                return $this->returnApiError('Zone template not found', 404);
            }

            if (!$this->canEditTemplate($userId, $templateId)) {
                return $this->returnApiError('You do not have permission to edit this zone template', 403);
            }

            $record = $this->repository->getZoneTemplateRecordById($recordId);
            if (empty($record) || (int)$record['zone_templ_id'] !== $templateId) {
                return $this->returnApiError('Record not found in this zone template', 404);
            }

            $data = $this->getJsonInput();

            if (
                !$data || !isset($data['name']) || !isset($data['type']) || !isset($data['content']) ||
                trim($data['name']) === '' || trim($data['type']) === '' || trim($data['content']) === ''
            ) {
                return $this->returnApiError('Missing required fields: name, type, content', 400);
            }

            $name = trim($data['name']);
            $type = strtoupper(trim($data['type']));
            $content = trim($data['content']);
            $ttl = isset($data['ttl']) ? (int)$data['ttl'] : (int)$record['ttl'];
            $priority = isset($data['priority']) ? (int)$data['priority'] : (int)($record['prio'] ?? 0);

            // Both types are gated: checking only the submitted one would let a
            // protected record be overwritten by relabelling it as an allowed type.
            if (
                !$this->apiPermissionService->canWriteTemplateRecordType($userId, (string)$record['type'])
                || !$this->apiPermissionService->canWriteTemplateRecordType($userId, $type)
            ) {
                return $this->returnApiError('You do not have permission to store this record type in a zone template', 403);
            }

            $validationError = $this->validateTemplateRecord($templateId, $recordId, $name, $type, $content, $ttl, $priority, $record);
            if ($validationError !== null) {
                return $validationError;
            }

            $this->repository->updateRecord($recordId, $name, $type, $content, $ttl, $priority);

            $this->services()->auditService()->logApiZoneTemplateRecordEdit($templateId, $recordId, $name, $type);

            return $this->returnApiResponse(null, true, 'Zone template record updated successfully');
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZoneTemplateRecordsController::updateRecord', 'Failed to update zone template record');
        }
    }

    #[OA\Delete(
        path: '/v2/zone-templates/{template_id}/records/{id}',
        operationId: 'v2DeleteZoneTemplateRecord',
        summary: 'Delete a record from a zone template',
        tags: ['zone-templates'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        parameters: [
            new OA\Parameter(
                name: 'template_id',
                description: 'Zone template ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'id',
                description: 'Record ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Zone template record deleted successfully',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['success', 'data'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'message', type: 'string', example: 'Zone template record deleted successfully'),
                        new OA\Property(property: 'data', type: 'object', nullable: true, example: null)
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Record not found'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function deleteRecord(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();
            $templateId = (int)$this->pathParameters['template_id'];
            $recordId = (int)$this->pathParameters['id'];

            if (!$this->repository->zoneTemplateExists($templateId)) {
                return $this->returnApiError('Zone template not found', 404);
            }

            if (!$this->canEditTemplate($userId, $templateId)) {
                return $this->returnApiError('You do not have permission to edit this zone template', 403);
            }

            $record = $this->repository->getZoneTemplateRecordById($recordId);
            if (empty($record) || (int)$record['zone_templ_id'] !== $templateId) {
                return $this->returnApiError('Record not found in this zone template', 404);
            }

            // A caller who may not create this type may not remove one either.
            if (!$this->apiPermissionService->canWriteTemplateRecordType($userId, (string)$record['type'])) {
                return $this->returnApiError('You do not have permission to delete this record type from a zone template', 403);
            }

            $this->repository->deleteRecord($recordId);

            $this->services()->auditService()->logApiZoneTemplateRecordDelete($templateId, $recordId);

            return $this->returnApiResponse(null, true, 'Zone template record deleted successfully');
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZoneTemplateRecordsController::deleteRecord', 'Failed to delete zone template record');
        }
    }
}
