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
use Poweradmin\Domain\Repository\PermissionTemplateRepositoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * /api/v2/permissions: read-only listing of the permission catalogue and single permissions.
 */
class PermissionsController extends PublicApiController
{
    /** Fields accepted by the `sort` parameter of GET /permissions */
    private const PERMISSION_SORT_FIELDS = ['id', 'name'];

    protected function acceptsZoneRestrictedKey(): bool
    {
        return false;
    }

    private PermissionTemplateRepositoryInterface $permissionTemplateRepository;
    private ApiPermissionService $apiPermissionService;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);
        $this->permissionTemplateRepository = $this->services()->permissionTemplateRepository();
        $this->apiPermissionService = $this->services()->apiPermissionService();
    }

    /**
     * Handle permission requests
     */
    public function run(): void
    {
        $method = $this->request->getMethod();

        $response = match ($method) {
            'GET' => isset($this->pathParameters['id']) ? $this->getPermission() : $this->listPermissions(),
            default => $this->methodNotAllowed(['GET']),
        };

        $this->sendAndHalt($response);
    }

    /**
     * Get list of available permissions
     */
    #[OA\Get(
        path: '/v2/permissions',
        operationId: 'v2ListPermissions',
        summary: 'Get list of available permissions',
        tags: ['permissions'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        parameters: [
            new OA\Parameter(
                name: 'q',
                in: 'query',
                description: 'Case-insensitive substring filter on the permission name or description',
                required: false,
                schema: new OA\Schema(type: 'string', example: 'zone')
            ),
            new OA\Parameter(
                name: 'sort',
                in: 'query',
                description: 'Sort order: comma-separated fields, each optionally suffixed with :asc or :desc. Allowed fields: id, name. Default: name in database order (sort=name uses natural, case-insensitive order)',
                required: false,
                schema: new OA\Schema(type: 'string', example: 'name:desc')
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
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'List of available permissions',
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
                            required: ['permissions'],
                            properties: [
                                new OA\Property(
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
            ),
            new OA\Response(response: 400, description: 'Invalid sort parameter'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function listPermissions(): JsonResponse
    {
        try {
            $currentUserId = $this->getAuthenticatedUserId();

            // Check if user has permission to view permissions
            // Must match web UI requirement: templ_perm_edit permission
            $canViewPermissions = $this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_USER_IS_UEBERUSER) ||
                                  $this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_TEMPL_PERM_EDIT);

            if (!$canViewPermissions) {
                return $this->returnApiError('You do not have permission to view permissions', 403);
            }

            $sort = ListSort::fromQuery($this->request->query->get('sort'), self::PERMISSION_SORT_FIELDS);
            if ($sort->error !== null) {
                return $this->returnApiError($sort->error, 400);
            }
            $permissions = $this->permissionTemplateRepository->getPermissionsByTemplateId(0);
            [$permissions, $extra] = $this->filterSortAndPage($permissions, $sort, [
                'q' => static fn(array $p): array => [$p['name'], $p['descr']],
            ]);

            return $this->returnApiResponse(['permissions' => $permissions], true, null, 200, $extra);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'PermissionsController::listPermissions', 'Failed to fetch permissions');
        }
    }

    /**
     * Get a specific permission by ID
     */
    #[OA\Get(
        path: '/v2/permissions/{id}',
        operationId: 'v2GetPermission',
        summary: 'Get a specific permission',
        tags: ['permissions'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Permission ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Permission retrieved successfully',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['success', 'data'],
                    properties: [
                        'success' => new OA\Property(property: 'success', type: 'boolean', example: true),
                        'data' => new OA\Property(
                            property: 'data',
                            required: ['permission'],
                            properties: [
                                'permission' => new OA\Property(
                                    property: 'permission',
                                    required: ['id', 'name', 'descr'],
                                    properties: [
                                        'id' => new OA\Property(property: 'id', type: 'integer', example: 1),
                                        'name' => new OA\Property(property: 'name', type: 'string', example: Permission::PERM_ZONE_CONTENT_VIEW_OWN),
                                        'descr' => new OA\Property(property: 'descr', type: 'string', example: 'User may view the content of zones he owns')
                                    ],
                                    type: 'object'
                                )
                            ],
                            type: 'object'
                        )
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Permission not found'),
            new OA\Response(response: 500, description: 'Internal Server Error')
        ]
    )]
    private function getPermission(): JsonResponse
    {
        try {
            $currentUserId = $this->getAuthenticatedUserId();

            // Check if user has permission to view permissions
            // Must match web UI requirement: templ_perm_edit permission
            $canViewPermissions = $this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_USER_IS_UEBERUSER) ||
                                  $this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_TEMPL_PERM_EDIT);

            if (!$canViewPermissions) {
                return $this->returnApiError('You do not have permission to view permissions', 403);
            }

            $permissionId = (int)($this->pathParameters['id'] ?? 0);
            if ($permissionId <= 0) {
                return $this->returnApiError('Valid permission ID is required', 400);
            }

            // Get all permissions and find the one with matching ID
            $permissions = $this->permissionTemplateRepository->getPermissionsByTemplateId(0);
            $permission = array_filter($permissions, fn($p) => (int)$p['id'] === $permissionId);

            if (empty($permission)) {
                return $this->returnApiError('Permission not found', 404);
            }

            return $this->returnApiResponse(['permission' => array_values($permission)[0]]);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'PermissionsController::getPermission', 'Failed to fetch permission');
        }
    }
}
