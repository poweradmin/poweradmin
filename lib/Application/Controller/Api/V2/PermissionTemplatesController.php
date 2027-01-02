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
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Application\Http\RefusalStatus;
use Poweradmin\Application\Service\User\PermissionTemplateWriteService;
use Poweradmin\Domain\Repository\PermissionTemplateRepositoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;
use Poweradmin\Domain\Enum\PermissionTemplateType;

/**
 * /api/v2/permission-templates: lists, creates, updates and deletes permission templates.
 */
class PermissionTemplatesController extends PublicApiController
{
    /** Fields accepted by the `sort` parameter of GET /permission-templates */
    private const TEMPLATE_SORT_FIELDS = ['id', 'name', 'template_type'];

    protected function acceptsZoneRestrictedKey(): bool
    {
        return false;
    }

    private PermissionTemplateRepositoryInterface $permissionTemplateRepository;
    private PermissionTemplateWriteService $permissionTemplateWriteService;
    private ApiPermissionService $apiPermissionService;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);
        $this->permissionTemplateRepository = $this->services()->permissionTemplateRepository();
        $this->permissionTemplateWriteService = $this->services()->permissionTemplateWriteService();
        $this->apiPermissionService = $this->services()->apiPermissionService();
    }

    /**
     * Handle permission template requests
     */
    public function run(): void
    {
        $method = $this->request->getMethod();

        $response = match ($method) {
            'GET' => isset($this->pathParameters['id']) ? $this->getPermissionTemplate() : $this->listPermissionTemplates(),
            'POST' => $this->createPermissionTemplate(),
            'PUT' => $this->updatePermissionTemplate(),
            'DELETE' => $this->deletePermissionTemplate(),
            default => $this->methodNotAllowed(['GET', 'POST', 'PUT', 'DELETE']),
        };

        $this->sendAndHalt($response);
    }

    /**
     * Get list of permission templates
     */
    #[OA\Get(
        path: '/v2/permission-templates',
        operationId: 'v2ListPermissionTemplates',
        summary: 'Get list of permission templates',
        tags: ['permission-templates'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        parameters: [
            new OA\Parameter(
                name: 'q',
                in: 'query',
                description: 'Case-insensitive substring filter on the template name or description',
                required: false,
                schema: new OA\Schema(type: 'string', example: 'zone')
            ),
            new OA\Parameter(
                name: 'sort',
                in: 'query',
                description: 'Sort order: comma-separated fields, each optionally suffixed with :asc or :desc. Allowed fields: id, name, template_type. Default: name in database order (sort=name uses natural, case-insensitive order)',
                required: false,
                schema: new OA\Schema(type: 'string', example: 'template_type,name')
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
            ),
            new OA\Parameter(
                name: 'type',
                in: 'query',
                description: 'Only templates of this type',
                required: false,
                schema: new OA\Schema(type: 'string', enum: ['user', 'group'])
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'List of permission templates',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['success', 'data'],
                    properties: [
                        'success' => new OA\Property(property: 'success', type: 'boolean', example: true),
                        'pagination' => new OA\Property(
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
                        'data' => new OA\Property(
                            property: 'data',
                            type: 'object',
                            required: ['templates'],
                            properties: [
                                'templates' => new OA\Property(
                                    property: 'templates',
                                    type: 'array',
                                    items: new OA\Items(
                                        type: 'object',
                                        required: ['id', 'name', 'descr', 'template_type'],
                                        properties: [
                                            'id' => new OA\Property(property: 'id', type: 'integer', example: 1),
                                            'name' => new OA\Property(property: 'name', type: 'string', example: 'Zone Administrator'),
                                            'descr' => new OA\Property(property: 'descr', type: 'string', example: 'Administrator for zones'),
                                            'template_type' => new OA\Property(property: 'template_type', type: 'string', enum: ['user', 'group'], example: 'user')
                                        ]
                                    )
                                )
                            ]
                        )
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Invalid sort or type parameter'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function listPermissionTemplates(): JsonResponse
    {
        try {
            $currentUserId = $this->getAuthenticatedUserId();

            // Check if user has permission to view permission templates
            // Must match web UI requirement: templ_perm_edit permission
            $canView = $this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_USER_IS_UEBERUSER) ||
                       $this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_TEMPL_PERM_EDIT);

            if (!$canView) {
                return $this->returnApiError('You do not have permission to view permission templates', 403);
            }

            $sort = ListSort::fromQuery($this->request->query->get('sort'), self::TEMPLATE_SORT_FIELDS);
            if ($sort->error !== null) {
                return $this->returnApiError($sort->error, 400);
            }
            $type = trim((string)$this->request->query->get('type', ''));
            if ($type !== '' && !PermissionTemplateType::isValid($type)) {
                return $this->returnApiError('Invalid type. Must be either "user" or "group"', 400);
            }
            $templates = $this->permissionTemplateRepository->listPermissionTemplates($type === '' ? null : $type);
            [$templates, $extra] = $this->filterSortAndPage($templates, $sort, [
                'q' => static fn(array $t): array => [$t['name'], $t['descr']],
            ]);

            return $this->returnApiResponse(['templates' => $templates], true, null, 200, $extra);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'PermissionTemplatesController::listPermissionTemplates', 'Failed to fetch permission templates');
        }
    }

    /**
     * Get specific permission template
     */
    #[OA\Get(
        path: '/v2/permission-templates/{id}',
        operationId: 'v2GetPermissionTemplate',
        summary: 'Get specific permission template',
        tags: ['permission-templates'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Permission template ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Permission template details',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['success', 'data'],
                    properties: [
                        'success' => new OA\Property(property: 'success', type: 'boolean', example: true),
                        'data' => new OA\Property(
                            property: 'data',
                            type: 'object',
                            required: ['template'],
                            properties: [
                                'template' => new OA\Property(
                                    property: 'template',
                                    type: 'object',
                                    required: ['id', 'name', 'descr', 'template_type', 'permissions'],
                                    properties: [
                                        'id' => new OA\Property(property: 'id', type: 'integer', example: 1),
                                        'name' => new OA\Property(property: 'name', type: 'string', example: 'Zone Administrator'),
                                        'descr' => new OA\Property(property: 'descr', type: 'string', example: 'Administrator for zones'),
                                        'template_type' => new OA\Property(property: 'template_type', type: 'string', enum: ['user', 'group'], example: 'user'),
                                        'permissions' => new OA\Property(
                                            property: 'permissions',
                                            type: 'array',
                                            items: new OA\Items(
                                                type: 'object',
                                                required: ['id', 'name', 'descr'],
                                                properties: [
                                                    'id' => new OA\Property(property: 'id', type: 'integer', example: 1),
                                                    'name' => new OA\Property(property: 'name', type: 'string', example: Permission::PERM_ZONE_CONTENT_VIEW_OWN),
                                                    'descr' => new OA\Property(property: 'descr', type: 'string', example: 'User may view the content of zones he owns')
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
            new OA\Response(response: 404, description: 'Permission template not found'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function getPermissionTemplate(): JsonResponse
    {
        try {
            $currentUserId = $this->getAuthenticatedUserId();

            // Check if user has permission to view permission templates
            // Must match web UI requirement: templ_perm_edit permission
            $canView = $this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_USER_IS_UEBERUSER) ||
                       $this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_TEMPL_PERM_EDIT);

            if (!$canView) {
                return $this->returnApiError('You do not have permission to view permission templates', 403);
            }

            $id = $this->pathParameters['id'];

            $template = $this->permissionTemplateRepository->getPermissionTemplateDetails($id);
            if (!$template) {
                return $this->returnApiError('Permission template not found', 404);
            }

            $template['permissions'] = $this->permissionTemplateRepository->getPermissionsByTemplateId($id);

            return $this->returnApiResponse(['template' => $template]);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'PermissionTemplatesController::getPermissionTemplate', 'Failed to fetch permission template');
        }
    }

    /**
     * Create new permission template
     */
    #[OA\Post(
        path: '/v2/permission-templates',
        operationId: 'v2CreatePermissionTemplate',
        summary: 'Create new permission template',
        tags: ['permission-templates'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                type: 'object',
                required: ['name', 'descr'],
                properties: [
                    'name' => new OA\Property(property: 'name', type: 'string', example: 'Zone Administrator'),
                    'descr' => new OA\Property(property: 'descr', type: 'string', example: 'Administrator for zones'),
                    'template_type' => new OA\Property(
                        property: 'template_type',
                        type: 'string',
                        enum: ['user', 'group'],
                        example: 'user',
                        description: 'Template type: user (global) or group (zone-specific). Defaults to "user".'
                    ),
                    'permissions' => new OA\Property(
                        property: 'permissions',
                        type: 'array',
                        items: new OA\Items(type: 'integer'),
                        example: [1, 2, 3]
                    )
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Permission template created successfully',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['success', 'data'],
                    properties: [
                        'success' => new OA\Property(property: 'success', type: 'boolean', example: true),
                        'message' => new OA\Property(property: 'message', type: 'string', example: 'Permission template created successfully'),
                        'data' => new OA\Property(
                            property: 'data',
                            required: ['id'],
                            properties: [new OA\Property(property: 'id', type: 'integer', example: 7)],
                            type: 'object'
                        )
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad Request'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function createPermissionTemplate(): JsonResponse
    {
        try {
            $currentUserId = $this->getAuthenticatedUserId();

            // Check if user has permission to create permission templates
            // Must match web UI requirement: templ_perm_add permission
            $canCreate = $this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_USER_IS_UEBERUSER) ||
                         $this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_TEMPL_PERM_ADD);

            if (!$canCreate) {
                return $this->returnApiError('You do not have permission to create permission templates', 403);
            }

            $data = $this->getJsonInput();

            if (
                !$data || !isset($data['name']) || !isset($data['descr']) ||
                is_array($data['name']) || is_array($data['descr']) ||
                empty(trim($data['name'])) || empty(trim($data['descr']))
            ) {
                return $this->returnApiError('Missing required fields: name, descr', 400);
            }

            // Default template_type to 'user' for backward compatibility
            $templateType = $data['template_type'] ?? 'user';

            // Validate template_type if provided
            if (!is_string($templateType) || !PermissionTemplateType::isValid($templateType)) {
                return $this->returnApiError('Invalid template_type. Must be either "user" or "group"', 400);
            }

            $details = [
                'templ_name' => $data['name'],
                'templ_descr' => $data['descr'],
                'template_type' => $templateType
            ];

            if (isset($data['permissions']) && is_array($data['permissions'])) {
                $details['perm_id'] = $data['permissions'];
            }

            $result = $this->permissionTemplateWriteService->create($currentUserId, $details);

            if (!$result['success']) {
                return $this->returnApiError($result['message'], $result['status']);
            }

            $this->services()->auditService()->logPermTemplateAdd((string)$data['name']);

            return $this->returnApiResponse(['id' => $result['id'] ?? null], true, $result['message'], $result['status']);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'PermissionTemplatesController::createTemplate', 'Failed to create permission template');
        }
    }

    /**
     * Update permission template
     */
    #[OA\Put(
        path: '/v2/permission-templates/{id}',
        operationId: 'v2UpdatePermissionTemplate',
        summary: 'Update permission template',
        tags: ['permission-templates'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Permission template ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                type: 'object',
                required: ['name', 'descr'],
                properties: [
                    'name' => new OA\Property(property: 'name', type: 'string', example: 'Zone Administrator'),
                    'descr' => new OA\Property(property: 'descr', type: 'string', example: 'Administrator for zones'),
                    'template_type' => new OA\Property(
                        property: 'template_type',
                        type: 'string',
                        enum: ['user', 'group'],
                        example: 'user',
                        description: 'Template type: user (global) or group (zone-specific). Defaults to "user".'
                    ),
                    'permissions' => new OA\Property(
                        property: 'permissions',
                        type: 'array',
                        items: new OA\Items(type: 'integer'),
                        example: [1, 2, 3]
                    )
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Permission template updated successfully',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['success', 'data'],
                    properties: [
                        'success' => new OA\Property(property: 'success', type: 'boolean', example: true),
                        'message' => new OA\Property(property: 'message', type: 'string', example: 'Permission template updated successfully'),
                        'data' => new OA\Property(property: 'data', type: 'object', nullable: true, example: null)
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad Request'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Permission template not found'),
            new OA\Response(response: 409, description: 'Removing user_is_ueberuser would leave no active super admin'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function updatePermissionTemplate(): JsonResponse
    {
        try {
            $currentUserId = $this->getAuthenticatedUserId();

            // Check if user has permission to edit permission templates
            // Must match web UI requirement: templ_perm_edit permission
            $canEdit = $this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_USER_IS_UEBERUSER) ||
                       $this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_TEMPL_PERM_EDIT);

            if (!$canEdit) {
                return $this->returnApiError('You do not have permission to edit permission templates', 403);
            }

            if (!isset($this->pathParameters['id'])) {
                return $this->returnApiError('Permission template ID is required', 400);
            }

            $id = $this->pathParameters['id'];
            $data = $this->getJsonInput();

            if (
                !$data || !isset($data['name']) || !isset($data['descr']) ||
                is_array($data['name']) || is_array($data['descr']) ||
                empty(trim($data['name'])) || empty(trim($data['descr']))
            ) {
                return $this->returnApiError('Missing required fields: name, descr', 400);
            }

            $existing = $this->permissionTemplateRepository->getPermissionTemplateDetails($id);
            if (!$existing) {
                return $this->returnApiError('Permission template not found', 404);
            }

            // Default template_type to existing value for backward compatibility
            $templateType = $data['template_type'] ?? $existing['template_type'];

            // Validate template_type if provided
            if (!is_string($templateType) || !PermissionTemplateType::isValid($templateType)) {
                return $this->returnApiError('Invalid template_type. Must be either "user" or "group"', 400);
            }

            $details = [
                'templ_id' => $id,
                'templ_name' => $data['name'],
                'templ_descr' => $data['descr'],
                'template_type' => $templateType
            ];

            if (isset($data['permissions']) && is_array($data['permissions'])) {
                $details['perm_id'] = $data['permissions'];
            }

            $permissionsBefore = $this->permissionTemplateRepository->getPermissionsByTemplateId((int)$id, true);
            $result = $this->permissionTemplateWriteService->update($currentUserId, $id, $details);

            if (!$result['success']) {
                return $this->returnApiError($result['message'], RefusalStatus::ofResult($result, 500));
            }

            $this->services()->auditService()->logPermTemplateEdit(
                (int)$id,
                (string)$data['name'],
                $permissionsBefore,
                $this->permissionTemplateRepository->getPermissionsByTemplateId((int)$id, true)
            );

            return $this->returnApiResponse(null, true, $result['message'], $result['status'] ?? 200);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'PermissionTemplatesController::updateTemplate', 'Failed to update permission template');
        }
    }

    /**
     * Delete permission template
     */
    #[OA\Delete(
        path: '/v2/permission-templates/{id}',
        operationId: 'v2DeletePermissionTemplate',
        summary: 'Delete permission template',
        tags: ['permission-templates'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Permission template ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Permission template deleted successfully',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['success', 'data'],
                    properties: [
                        'success' => new OA\Property(property: 'success', type: 'boolean', example: true),
                        'message' => new OA\Property(property: 'message', type: 'string', example: 'Permission template deleted successfully'),
                        'data' => new OA\Property(property: 'data', type: 'object', nullable: true, example: null)
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Permission template not found'),
            new OA\Response(response: 409, description: 'Conflict - Template is in use'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function deletePermissionTemplate(): JsonResponse
    {
        try {
            $currentUserId = $this->getAuthenticatedUserId();

            // Check if user has permission to delete permission templates
            // Must match web UI requirement: templ_perm_edit permission
            $canDelete = $this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_USER_IS_UEBERUSER) ||
                         $this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_TEMPL_PERM_EDIT);

            if (!$canDelete) {
                return $this->returnApiError('You do not have permission to delete permission templates', 403);
            }

            if (!isset($this->pathParameters['id'])) {
                return $this->returnApiError('Permission template ID is required', 400);
            }

            $id = $this->pathParameters['id'];

            $existing = $this->permissionTemplateRepository->getPermissionTemplateDetails($id);
            if (!$existing) {
                return $this->returnApiError('Permission template not found', 404);
            }

            $result = $this->permissionTemplateRepository->deletePermissionTemplate($id);

            if (!$result->isDeleted()) {
                return $this->returnApiError('Cannot delete permission template - it is assigned to one or more users', 409);
            }

            $this->services()->auditService()->logPermTemplateDelete((int)$id, (string)($existing['name'] ?? 'unknown'));

            return $this->returnApiResponse(null, true, 'Permission template deleted successfully');
        } catch (\Throwable $e) {
            return $this->handleException($e, 'PermissionTemplatesController::deleteTemplate', 'Failed to delete permission template');
        }
    }
}
