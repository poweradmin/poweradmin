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
use Poweradmin\Application\Http\RefusalStatus;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Repository\ZoneTemplateRepositoryInterface;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Service\Template\ZoneTemplateWriteResult;
use Poweradmin\Domain\Service\Validation\Refusal;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * /api/v2/zone-templates: lists, creates, updates and deletes zone templates.
 */
class ZoneTemplatesController extends PublicApiController
{
    /** Fields accepted by the `sort` parameter of GET /zone-templates */
    private const TEMPLATE_SORT_FIELDS = ['id', 'name', 'zones_linked'];

    protected function acceptsZoneRestrictedKey(): bool
    {
        return false;
    }

    private ZoneTemplateRepositoryInterface $repository;
    private ApiPermissionService $apiPermissionService;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);
        $this->repository = $this->services()->zoneTemplateRepository();
        $this->apiPermissionService = $this->services()->apiPermissionService();
    }

    /**
     * Handle zone template requests
     */
    public function run(): void
    {
        $method = $this->request->getMethod();

        $response = match ($method) {
            'GET' => isset($this->pathParameters['id']) ? $this->getZoneTemplate() : $this->listZoneTemplates(),
            'POST' => $this->createZoneTemplate(),
            'PUT' => $this->updateZoneTemplate(),
            'DELETE' => $this->deleteZoneTemplate(),
            default => $this->methodNotAllowed(['GET', 'POST', 'PUT', 'DELETE']),
        };

        $this->sendAndHalt($response);
    }

    #[OA\Get(
        path: '/v2/zone-templates',
        operationId: 'v2ListZoneTemplates',
        summary: 'Get list of zone templates',
        tags: ['zone-templates'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        parameters: [
            new OA\Parameter(
                name: 'q',
                in: 'query',
                description: 'Case-insensitive substring filter on the template name or description',
                required: false,
                schema: new OA\Schema(type: 'string', example: 'mail')
            ),
            new OA\Parameter(
                name: 'sort',
                in: 'query',
                description: 'Sort order: comma-separated fields, each optionally suffixed with :asc or :desc. Allowed fields: id, name, zones_linked. Default: name in database order (sort=name uses natural, case-insensitive order)',
                required: false,
                schema: new OA\Schema(type: 'string', example: 'zones_linked:desc,name')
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
                description: 'List of zone templates',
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
                            required: ['templates'],
                            properties: [
                                new OA\Property(
                                    property: 'templates',
                                    type: 'array',
                                    items: new OA\Items(
                                        type: 'object',
                                        required: ['id', 'name', 'description', 'owner', 'is_global', 'zones_linked', 'groups'],
                                        properties: [
                                            new OA\Property(property: 'id', type: 'integer', example: 1),
                                            new OA\Property(property: 'name', type: 'string', example: 'Default Template'),
                                            new OA\Property(property: 'description', type: 'string', example: 'Default zone template'),
                                            new OA\Property(property: 'owner', type: 'integer', example: 1),
                                            new OA\Property(property: 'is_global', type: 'boolean', example: false),
                                            new OA\Property(property: 'zones_linked', type: 'integer', example: 3),
                                            new OA\Property(
                                                property: 'groups',
                                                type: 'array',
                                                description: 'User groups the template is shared with. A non-owner sees only groups they belong to.',
                                                items: new OA\Items(
                                                    type: 'object',
                                                    required: ['id', 'name'],
                                                    properties: [
                                                        new OA\Property(property: 'id', type: 'integer', example: 2),
                                                        new OA\Property(property: 'name', type: 'string', example: 'Operators')
                                                    ]
                                                )
                                            )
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
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function listZoneTemplates(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();

            if (!$this->apiPermissionService->canViewZoneTemplates($userId)) {
                return $this->returnApiError('You do not have permission to view zone templates', 403);
            }

            $sort = ListSort::fromQuery($this->request->query->get('sort'), self::TEMPLATE_SORT_FIELDS);
            if ($sort->error !== null) {
                return $this->returnApiError($sort->error, 400);
            }
            $isUeberuser = $this->apiPermissionService->userHasPermission($userId, Permission::PERM_USER_IS_UEBERUSER);

            $zoneOwnerId = $this->apiPermissionService->permissions()->getEditPermissionLevel($userId) !== 'all' ? $userId : null;

            $templates = $this->repository->listZoneTemplates($userId, $isUeberuser, $zoneOwnerId);

            $formatted = array_map(function (array $template): array {
                return [
                    'id' => (int)$template['id'],
                    'name' => $template['name'],
                    'description' => $template['descr'],
                    'owner' => (int)$template['owner'],
                    'is_global' => (int)$template['owner'] === 0,
                    'zones_linked' => (int)$template['zones_linked'],
                    'groups' => $template['groups'] ?? [],
                ];
            }, $templates);

            // A user sees few templates, all loaded already, so filter, sort and page the formatted list
            [$formatted, $extra] = $this->filterSortAndPage($formatted, $sort, [
                'q' => static fn(array $t): array => [$t['name'], $t['description']],
            ]);

            return $this->returnApiResponse(['templates' => $formatted], true, null, 200, $extra);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZoneTemplatesController::listZoneTemplates', 'Failed to fetch zone templates');
        }
    }

    #[OA\Get(
        path: '/v2/zone-templates/{id}',
        operationId: 'v2GetZoneTemplate',
        summary: 'Get specific zone template with records',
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
        responses: [
            new OA\Response(
                response: 200,
                description: 'Zone template details with records',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['success', 'data'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            required: ['template'],
                            properties: [
                                new OA\Property(
                                    property: 'template',
                                    type: 'object',
                                    required: ['id', 'name', 'description', 'owner', 'is_global', 'groups', 'records'],
                                    properties: [
                                        new OA\Property(property: 'id', type: 'integer', example: 1),
                                        new OA\Property(property: 'name', type: 'string', example: 'Default Template'),
                                        new OA\Property(property: 'description', type: 'string', example: 'Default zone template'),
                                        new OA\Property(property: 'owner', type: 'integer', example: 1),
                                        new OA\Property(property: 'is_global', type: 'boolean', example: false),
                                        new OA\Property(
                                            property: 'groups',
                                            type: 'array',
                                            description: 'User groups the template is shared with. A non-owner sees only groups they belong to.',
                                            items: new OA\Items(
                                                type: 'object',
                                                required: ['id', 'name'],
                                                properties: [
                                                    new OA\Property(property: 'id', type: 'integer', example: 2),
                                                    new OA\Property(property: 'name', type: 'string', example: 'Operators')
                                                ]
                                            )
                                        ),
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
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Zone template not found'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function getZoneTemplate(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();

            if (!$this->apiPermissionService->canViewZoneTemplates($userId)) {
                return $this->returnApiError('You do not have permission to view zone templates', 403);
            }

            $isUeberuser = $this->apiPermissionService->userHasPermission($userId, Permission::PERM_USER_IS_UEBERUSER);

            $id = (int)$this->pathParameters['id'];

            $template = $this->repository->getZoneTemplateDetails($id);
            if (!$template) {
                return $this->returnApiError('Zone template not found', 404);
            }

            $owner = (int)$template['owner'];
            if ($owner !== 0 && $owner !== $userId && !$isUeberuser && !$this->repository->isSharedWithUser($id, $userId)) {
                return $this->returnApiError('You do not have permission to view this zone template', 403);
            }

            $records = $this->repository->getZoneTemplateRecords($id);

            $formattedRecords = array_map([$this, 'formatTemplateRecord'], $records);

            return $this->returnApiResponse(['template' => [
                'id' => (int)$template['id'],
                'name' => $template['name'],
                'description' => $template['descr'],
                'owner' => $owner,
                'is_global' => $owner === 0,
                'groups' => $this->repository->listGroupsForTemplates([$id], $isUeberuser ? null : $userId)[$id] ?? [],
                'records' => $formattedRecords,
            ]]);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZoneTemplatesController::getZoneTemplate', 'Failed to fetch zone template');
        }
    }

    /**
     * A 400 for a groups field that is not a list of ids, or that names groups for a global template.
     */
    private function groupsInputError(mixed $groups, bool $global): ?JsonResponse
    {
        if (!is_array($groups) || !array_is_list($groups)) {
            return $this->returnApiError('groups must be an array of group ids', 400);
        }
        if ($global && $groups !== []) {
            return $this->returnApiError('A global zone template cannot be shared with groups', 400);
        }

        return null;
    }

    protected function formatTemplateRecord(array $record): array
    {
        return [
            'id' => (int)$record['id'],
            'name' => $record['name'],
            'type' => $record['type'],
            'content' => $this->stripTxtQuotes($record['content'], $record['type']),
            'ttl' => (int)$record['ttl'],
            'priority' => (int)$record['prio'],
        ];
    }

    #[OA\Post(
        path: '/v2/zone-templates',
        operationId: 'v2CreateZoneTemplate',
        summary: 'Create new zone template',
        tags: ['zone-templates'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                type: 'object',
                required: ['name', 'description'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', example: 'Default Template'),
                    new OA\Property(property: 'description', type: 'string', example: 'Default zone template'),
                    new OA\Property(
                        property: 'is_global',
                        type: 'boolean',
                        example: false,
                        description: 'Whether the template is global (owner=0). Requires ueberuser permission.'
                    ),
                    new OA\Property(
                        property: 'groups',
                        type: 'array',
                        items: new OA\Items(type: 'integer'),
                        example: [3],
                        description: 'Ids of the user groups to share the template with. The owner shares with groups they belong to, '
                            . 'a ueberuser with any group; needs zone_templ_edit. Not allowed on a global template. On update, leave it out '
                            . 'to keep the current shares; groups the caller may not share with stay as they are.'
                    )
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Zone template created successfully',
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
                                new OA\Property(property: 'id', type: 'integer', example: 1)
                            ]
                        ),
                        new OA\Property(property: 'message', type: 'string', example: 'Zone template created successfully')
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad Request'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 409, description: 'Conflict - Template name already exists'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function createZoneTemplate(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();

            if (!$this->apiPermissionService->canCreateZoneTemplate($userId)) {
                return $this->returnApiError('You do not have permission to create zone templates', 403);
            }

            $data = $this->getJsonInput();

            if (
                !$data || !isset($data['name']) || !isset($data['description']) ||
                is_array($data['name']) || is_array($data['description']) ||
                empty(trim($data['name'])) || empty(trim($data['description']))
            ) {
                return $this->returnApiError('Missing required fields: name, description', 400);
            }

            $name = trim($data['name']);
            $description = trim($data['description']);
            $isGlobal = !empty($data['is_global']);

            if ($isGlobal && !$this->apiPermissionService->userHasPermission($userId, Permission::PERM_USER_IS_UEBERUSER)) {
                return $this->returnApiError('Only ueberusers can create global zone templates', 403);
            }

            $groupIds = [];
            if (array_key_exists('groups', $data)) {
                $refused = $this->groupsInputError($data['groups'], $isGlobal);
                if ($refused !== null) {
                    return $refused;
                }
                $groupIds = $this->services()->zoneTemplateGroupShares()->groupsForNewTemplate($data['groups'], $userId);
                if ($groupIds instanceof ZoneTemplateWriteResult) {
                    return $this->returnApiError((string)$groupIds->message, RefusalStatus::of($groupIds->refusal ?? Refusal::INVALID_INPUT));
                }
            }

            if ($this->repository->zoneTemplateNameExists($name)) {
                return $this->returnApiError('A zone template with this name already exists', 409);
            }

            $owner = $isGlobal ? 0 : $userId;
            $newId = $this->repository->createZoneTemplate($name, $description, $owner, $userId, $groupIds);

            $this->services()->auditService()->logApiZoneTemplateAdd($newId, $name);

            return $this->returnApiResponse(['id' => $newId], true, 'Zone template created successfully', 201);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZoneTemplatesController::createZoneTemplate', 'Failed to create zone template');
        }
    }

    #[OA\Put(
        path: '/v2/zone-templates/{id}',
        operationId: 'v2UpdateZoneTemplate',
        summary: 'Update zone template',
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
                required: ['name', 'description'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', example: 'Default Template'),
                    new OA\Property(property: 'description', type: 'string', example: 'Default zone template'),
                    new OA\Property(
                        property: 'is_global',
                        type: 'boolean',
                        example: false,
                        description: 'Whether the template is global (owner=0). Requires ueberuser permission.'
                    ),
                    new OA\Property(
                        property: 'groups',
                        type: 'array',
                        items: new OA\Items(type: 'integer'),
                        example: [3],
                        description: 'Ids of the user groups to share the template with. The owner shares with groups they belong to, '
                            . 'a ueberuser with any group; needs zone_templ_edit. Not allowed on a global template. On update, leave it out '
                            . 'to keep the current shares; groups the caller may not share with stay as they are.'
                    )
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Zone template updated successfully',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['success', 'data'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'message', type: 'string', example: 'Zone template updated successfully'),
                        new OA\Property(property: 'data', type: 'object', nullable: true, example: null)
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad Request'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Zone template not found'),
            new OA\Response(response: 409, description: 'Conflict - Template name already exists'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function updateZoneTemplate(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();

            if (!$this->apiPermissionService->canEditZoneTemplate($userId)) {
                return $this->returnApiError('You do not have permission to edit zone templates', 403);
            }

            if (!isset($this->pathParameters['id'])) {
                return $this->returnApiError('Zone template ID is required', 400);
            }

            $id = (int)$this->pathParameters['id'];

            if (!$this->repository->zoneTemplateExists($id)) {
                return $this->returnApiError('Zone template not found', 404);
            }

            $isUeberuser = $this->apiPermissionService->userHasPermission($userId, Permission::PERM_USER_IS_UEBERUSER);
            $owner = $this->repository->getOwner($id);

            if ($owner === 0 && !$isUeberuser) {
                return $this->returnApiError('Only ueberusers can edit global zone templates', 403);
            }

            if ($owner !== 0 && $owner !== $userId && !$isUeberuser && !$this->repository->isSharedWithUser($id, $userId)) {
                return $this->returnApiError('You do not have permission to edit this zone template', 403);
            }

            $data = $this->getJsonInput();

            if (
                !$data || !isset($data['name']) || !isset($data['description']) ||
                is_array($data['name']) || is_array($data['description']) ||
                empty(trim($data['name'])) || empty(trim($data['description']))
            ) {
                return $this->returnApiError('Missing required fields: name, description', 400);
            }

            $name = trim($data['name']);
            $description = trim($data['description']);

            if ($this->repository->zoneTemplateNameExists($name, $id)) {
                return $this->returnApiError('A zone template with this name already exists', 409);
            }

            $newOwner = null;
            if (isset($data['is_global'])) {
                if ($data['is_global'] && !$isUeberuser) {
                    return $this->returnApiError('Only ueberusers can set templates as global', 403);
                }
                if ($data['is_global']) {
                    $newOwner = 0;
                } elseif ($owner === 0) {
                    // Converting from global to non-global: assign to current user
                    $newOwner = $userId;
                }
                // Otherwise: non-global staying non-global, preserve existing owner
            }

            $groups = $data['groups'] ?? null;
            $shares = array_key_exists('groups', $data) ? $this->services()->zoneTemplateGroupShares() : null;
            if ($shares !== null) {
                $refused = $this->groupsInputError($groups, ($newOwner ?? $owner) === 0);
                if ($refused !== null) {
                    return $refused;
                }
                $shareRefusal = $shares->refusal($id, $groups, $userId);
                if ($shareRefusal !== null) {
                    return $this->returnApiError((string)$shareRefusal->message, RefusalStatus::of($shareRefusal->refusal ?? Refusal::INVALID_INPUT));
                }
            }

            $this->repository->updateZoneTemplate($id, $name, $description, $newOwner);

            // A template made global just dropped its shares, and takes no new ones
            if ($shares !== null && ($newOwner ?? $owner) !== 0) {
                $shared = $shares->update($id, $groups, $userId);
                if (!$shared->success) {
                    return $this->returnApiError((string)$shared->message, RefusalStatus::of($shared->refusal ?? Refusal::INVALID_INPUT));
                }
            }

            $this->services()->auditService()->logApiZoneTemplateEdit($id, $name);

            return $this->returnApiResponse(null, true, 'Zone template updated successfully');
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZoneTemplatesController::updateZoneTemplate', 'Failed to update zone template');
        }
    }

    #[OA\Delete(
        path: '/v2/zone-templates/{id}',
        operationId: 'v2DeleteZoneTemplate',
        summary: 'Delete zone template',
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
        responses: [
            new OA\Response(
                response: 200,
                description: 'Zone template deleted successfully',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['success', 'data'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'message', type: 'string', example: 'Zone template deleted successfully'),
                        new OA\Property(property: 'data', type: 'object', nullable: true, example: null)
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Zone template not found'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function deleteZoneTemplate(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();

            if (!$this->apiPermissionService->canEditZoneTemplate($userId)) {
                return $this->returnApiError('You do not have permission to delete zone templates', 403);
            }

            if (!isset($this->pathParameters['id'])) {
                return $this->returnApiError('Zone template ID is required', 400);
            }

            $id = (int)$this->pathParameters['id'];

            if (!$this->repository->zoneTemplateExists($id)) {
                return $this->returnApiError('Zone template not found', 404);
            }

            $isUeberuser = $this->apiPermissionService->userHasPermission($userId, Permission::PERM_USER_IS_UEBERUSER);
            $owner = $this->repository->getOwner($id);

            if ($owner === 0 && !$isUeberuser) {
                return $this->returnApiError('Only ueberusers can delete global zone templates', 403);
            }

            if ($owner !== 0 && $owner !== $userId && !$isUeberuser) {
                return $this->returnApiError('You do not have permission to delete this zone template', 403);
            }

            $this->repository->deleteZoneTemplate($id);

            $this->services()->auditService()->logApiZoneTemplateDelete($id);

            return $this->returnApiResponse(null, true, 'Zone template deleted successfully');
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZoneTemplatesController::deleteZoneTemplate', 'Failed to delete zone template');
        }
    }
}
