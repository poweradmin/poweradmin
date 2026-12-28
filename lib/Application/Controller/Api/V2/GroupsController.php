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

/**
 * RESTful API v2 controller for group operations with wrapped responses
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2025 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller\Api\V2;

use Poweradmin\Domain\Error\GroupNotFoundException;
use InvalidArgumentException;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Service\GroupService;
use Poweradmin\Application\Service\GroupMembershipService;
use Poweradmin\Application\Service\ZoneGroupService;
use Poweradmin\Domain\Service\ApiPermissionService;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;
use Exception;

class GroupsController extends PublicApiController
{
    protected function acceptsZoneRestrictedKey(): bool
    {
        return false;
    }

    private GroupService $groupService;
    private GroupMembershipService $membershipService;
    private ZoneGroupService $zoneGroupService;
    private ApiPermissionService $apiPermissionService;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $groupRepository = $this->createUserGroupRepository();
        $memberRepository = $this->createUserGroupMemberRepository();
        $zoneGroupRepository = $this->createZoneGroupRepository();

        $this->groupService = new GroupService($groupRepository);
        $this->membershipService = new GroupMembershipService($memberRepository, $groupRepository);
        $this->zoneGroupService = new ZoneGroupService($zoneGroupRepository, $groupRepository);
        $this->apiPermissionService = new ApiPermissionService($this->db);
    }

    /**
     * Handle group-related requests
     */
    public function run(): void
    {
        $method = $this->request->getMethod();

        $response = match ($method) {
            'GET' => isset($this->pathParameters['id']) ? $this->getGroup() : $this->listGroups(),
            'POST' => $this->createGroup(),
            'PUT' => $this->updateGroup(),
            'DELETE' => $this->deleteGroup(),
            default => $this->returnApiError('Method not allowed', 405),
        };

        $response->send();
        exit;
    }

    /**
     * List all groups
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Get(
        path: '/v2/groups',
        operationId: 'v2ListGroups',
        description: 'Retrieves a list of all user groups with wrapped response',
        summary: 'List all groups',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['groups']
    )]
    #[OA\Response(
        response: 200,
        description: 'Groups retrieved successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Groups retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    properties: [
                        new OA\Property(
                            property: 'groups',
                            type: 'array',
                            items: new OA\Items(
                                properties: [
                                    new OA\Property(property: 'id', type: 'integer', example: 1),
                                    new OA\Property(property: 'name', type: 'string', example: 'DNS Admins'),
                                    new OA\Property(property: 'description', type: 'string', example: 'DNS Administration Group'),
                                    new OA\Property(property: 'perm_templ_id', type: 'integer', example: 1),
                                    new OA\Property(property: 'member_count', type: 'integer', example: 5),
                                    new OA\Property(property: 'zone_count', type: 'integer', example: 10),
                                    new OA\Property(property: 'created_at', type: 'string', example: '2025-01-01 12:00:00'),
                                ],
                                type: 'object'
                            )
                        )
                    ],
                    type: 'object'
                )
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    private function listGroups(): JsonResponse
    {
        try {
            $userId = $this->authenticatedUserId;
            $isAdmin = $this->apiPermissionService->userHasPermission($userId, 'user_is_ueberuser');

            $groups = $this->groupService->listGroups($userId, $isAdmin);

            $scope = $this->getApiKeyScope();
            $enrichedGroups = [];
            foreach ($groups as $group) {
                $details = $this->groupService->getGroupDetails($group->getId());
                // Same count the detail endpoint would show; only a member or a zone-scoped key needs the rows
                $zoneCount = $isAdmin && !$scope->hasZoneRestriction()
                    ? $details['zoneCount']
                    : count($this->visibleGroupZones($group->getId(), $userId, $isAdmin));
                $enrichedGroups[] = [
                    'id' => $group->getId(),
                    'name' => $group->getName(),
                    'description' => $group->getDescription(),
                    'perm_templ_id' => $group->getPermTemplId(),
                    'member_count' => $details['memberCount'],
                    'zone_count' => $zoneCount,
                    'created_at' => $group->getCreatedAt(),
                ];
            }

            return $this->returnApiResponse(['groups' => $enrichedGroups], true, 'Groups retrieved successfully');
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (Exception $e) {
            return $this->returnApiError($e->getMessage(), 500);
        }
    }

    /**
     * The group's zones this caller may see: a member only the zones they may view, and
     * nobody outside a zone-scoped key's allowlist (matches GroupZonesController::listZones).
     *
     * @return array<int, object>
     */
    private function visibleGroupZones(int $groupId, int $userId, bool $isAdmin): array
    {
        $zones = $this->zoneGroupService->listGroupZones($groupId);
        if (!$isAdmin) {
            $zones = array_values(array_filter($zones, fn($z) => $this->apiPermissionService->canViewZone($userId, $z->getDomainId())));
        }

        $scope = $this->getApiKeyScope();

        return array_values(array_filter($zones, fn($z) => $scope->isZoneAllowed($z->getDomainId())));
    }

    /**
     * Get group details
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Get(
        path: '/v2/groups/{id}',
        operationId: 'v2GetGroup',
        description: 'Retrieves detailed information about a specific group',
        summary: 'Get group by ID',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['groups'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Group ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Group retrieved successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Group retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    type: 'object',
                    properties: [
                        new OA\Property(
                            property: 'group',
                            properties: [
                                new OA\Property(property: 'id', type: 'integer', example: 1),
                                new OA\Property(property: 'name', type: 'string', example: 'DNS Admins'),
                                new OA\Property(property: 'description', type: 'string', example: 'DNS Administration Group'),
                                new OA\Property(property: 'perm_templ_id', type: 'integer', example: 1),
                                new OA\Property(property: 'member_count', type: 'integer', example: 5),
                                new OA\Property(property: 'zone_count', type: 'integer', example: 10),
                                new OA\Property(
                                    property: 'members',
                                    type: 'array',
                                    items: new OA\Items(
                                        properties: [
                                            new OA\Property(property: 'user_id', type: 'integer', example: 1),
                                            new OA\Property(property: 'username', type: 'string', example: 'admin'),
                                        ],
                                        type: 'object'
                                    )
                                ),
                                new OA\Property(
                                    property: 'zones',
                                    type: 'array',
                                    items: new OA\Items(
                                        properties: [
                                            new OA\Property(property: 'zone_id', type: 'integer', example: 1),
                                            new OA\Property(property: 'zone_name', type: 'string', example: 'example.com'),
                                        ],
                                        type: 'object'
                                    )
                                ),
                                new OA\Property(property: 'created_at', type: 'string', example: '2025-01-01 12:00:00'),
                            ],
                            type: 'object'
                        )
                    ]
                )
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 404, description: 'Group not found')]
    private function getGroup(): JsonResponse
    {
        try {
            $groupId = (int)$this->pathParameters['id'];
            $userId = $this->authenticatedUserId;
            $isAdmin = $this->apiPermissionService->userHasPermission($userId, 'user_is_ueberuser');

            try {
                $group = $this->groupService->getGroupById($groupId, $userId, $isAdmin);
            } catch (InvalidArgumentException $e) {
                // Permission denied
                return $this->returnApiError($e->getMessage(), 403);
            }

            if (!$group) {
                return $this->returnApiError('Group not found', 404);
            }

            $details = $this->groupService->getGroupDetails($groupId);
            // Only administrators see the member roster, matching listMembers and the web UI.
            $members = $isAdmin ? $this->membershipService->listGroupMembers($groupId) : [];
            $zones = $this->visibleGroupZones($groupId, $userId, $isAdmin);

            $data = [
                'id' => $group->getId(),
                'name' => $group->getName(),
                'description' => $group->getDescription(),
                'perm_templ_id' => $group->getPermTemplId(),
                'member_count' => $details['memberCount'],
                'zone_count' => count($zones),
                'members' => array_map(fn($m) => [
                    'user_id' => $m->getUserId(),
                    'username' => $m->getUsername(),
                ], $members),
                'zones' => array_map(fn($z) => [
                    'zone_id' => $z->getDomainId(),
                    'zone_name' => $z->getName(),
                ], $zones),
                'created_at' => $group->getCreatedAt(),
            ];

            return $this->returnApiResponse(['group' => $data], true, 'Group retrieved successfully');
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (Exception $e) {
            return $this->returnApiError($e->getMessage(), 500);
        }
    }

    /**
     * Create a new group
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Post(
        path: '/v2/groups',
        operationId: 'v2CreateGroup',
        description: 'Creates a new user group',
        summary: 'Create a new group',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name', 'perm_templ_id'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', example: 'DNS Admins'),
                    new OA\Property(property: 'description', type: 'string', example: 'DNS Administration Group'),
                    new OA\Property(property: 'perm_templ_id', description: 'ID of a group-type permission template (user-type templates are not accepted)', type: 'integer', example: 1),
                ]
            )
        ),
        tags: ['groups']
    )]
    #[OA\Response(
        response: 201,
        description: 'Group created successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Group created successfully'),
                new OA\Property(
                    property: 'data',
                    type: 'object',
                    properties: [
                        new OA\Property(
                            property: 'group',
                            properties: [
                                new OA\Property(property: 'id', type: 'integer', example: 1),
                                new OA\Property(property: 'name', type: 'string', example: 'DNS Admins'),
                            ],
                            type: 'object'
                        )
                    ]
                )
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid input')]
    private function createGroup(): JsonResponse
    {
        if (!$this->apiPermissionService->canManageGroups($this->authenticatedUserId)) {
            return $this->returnApiError('Only administrators can create groups', 403);
        }

        try {
            $data = json_decode($this->request->getContent(), true);

            if (empty($data['name']) || empty($data['perm_templ_id'])) {
                return $this->returnApiError('Missing required fields: name, perm_templ_id (must be a group-type permission template ID)', 400);
            }

            // Validate that the template is a group template
            $permTemplateRepo = $this->createPermissionTemplateRepository();
            if (!$permTemplateRepo->validateTemplateType((int)$data['perm_templ_id'], 'group')) {
                return $this->returnApiError('Invalid perm_templ_id: the specified permission template must be of type "group", not "user"', 400);
            }

            $group = $this->groupService->createGroup(
                $data['name'],
                (int)$data['perm_templ_id'],
                $data['description'] ?? '',
                $this->authenticatedUserId
            );

            return $this->returnApiResponse(['group' => [
                'id' => $group->getId(),
                'name' => $group->getName(),
            ]], true, 'Group created successfully', 201);
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (Exception $e) {
            return $this->returnApiError($e->getMessage(), 400);
        }
    }

    /**
     * Update a group
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Put(
        path: '/v2/groups/{id}',
        operationId: 'v2UpdateGroup',
        description: 'Updates an existing group',
        summary: 'Update group',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string', example: 'DNS Admins'),
                    new OA\Property(property: 'description', type: 'string', example: 'Updated description'),
                    new OA\Property(property: 'perm_templ_id', type: 'integer', example: 1),
                ]
            )
        ),
        tags: ['groups'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Group ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Group updated successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Group updated successfully'),
                new OA\Property(
                    property: 'data',
                    type: 'object',
                    properties: [
                        new OA\Property(
                            property: 'group',
                            properties: [
                                new OA\Property(property: 'id', type: 'integer', example: 1),
                                new OA\Property(property: 'name', type: 'string', example: 'DNS Admins'),
                                new OA\Property(property: 'description', type: 'string', nullable: true, example: 'DNS Administration Group'),
                                new OA\Property(property: 'perm_templ_id', type: 'integer', example: 1),
                                new OA\Property(property: 'created_at', type: 'string', nullable: true),
                                new OA\Property(property: 'updated_at', type: 'string', nullable: true),
                            ],
                            type: 'object'
                        )
                    ]
                )
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 404, description: 'Group not found')]
    private function updateGroup(): JsonResponse
    {
        if (!$this->apiPermissionService->canManageGroups($this->authenticatedUserId)) {
            return $this->returnApiError('Only administrators can update groups', 403);
        }

        try {
            $groupId = (int)$this->pathParameters['id'];
            $data = json_decode($this->request->getContent(), true);

            // Validate that the template is a group template (if provided)
            if (isset($data['perm_templ_id'])) {
                $permTemplateRepo = $this->createPermissionTemplateRepository();
                if (!$permTemplateRepo->validateTemplateType((int)$data['perm_templ_id'], 'group')) {
                    return $this->returnApiError('Invalid permission template: must be a group template', 400);
                }
            }

            $group = $this->groupService->updateGroup(
                $groupId,
                $data['name'] ?? null,
                $data['description'] ?? null,
                isset($data['perm_templ_id']) ? (int)$data['perm_templ_id'] : null
            );

            return $this->returnApiResponse(['group' => [
                'id' => $group->getId(),
                'name' => $group->getName(),
                'description' => $group->getDescription(),
                'perm_templ_id' => $group->getPermTemplId(),
                'created_at' => $group->getCreatedAt(),
                'updated_at' => $group->getUpdatedAt(),
            ]], true, 'Group updated successfully');
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (Exception $e) {
            return $this->returnApiError($e->getMessage(), 400);
        }
    }

    /**
     * Delete a group
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Delete(
        path: '/v2/groups/{id}',
        operationId: 'v2DeleteGroup',
        description: 'Deletes a group. A group that still owns zones is refused with 409 unless confirm=true is supplied, because deleting it leaves those zones without an owner. Memberships are removed without confirmation.',
        summary: 'Delete group',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['groups'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Group ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'confirm',
                description: 'Proceed even though the group still owns zones',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'boolean', default: false)
            )
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Group deleted successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Group deleted successfully'),
                new OA\Property(property: 'data', type: 'object', nullable: true)
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 404, description: 'Group not found')]
    #[OA\Response(response: 409, description: 'Group still owns zones and confirm was not supplied')]
    private function deleteGroup(): JsonResponse
    {
        if (!$this->apiPermissionService->canManageGroups($this->authenticatedUserId)) {
            return $this->returnApiError('Only administrators can delete groups', 403);
        }

        try {
            $groupId = (int)$this->pathParameters['id'];
            $details = $this->groupService->getGroupDetails($groupId);

            // Deleting a group cascades away its zone ownerships, leaving those zones
            // without an owner. Memberships are not guarded: dropping them removes the
            // association only, and the users themselves survive.
            $confirmed = filter_var($this->request->query->get('confirm', 'false'), FILTER_VALIDATE_BOOLEAN);
            if (!$confirmed && $details['zoneCount'] > 0) {
                return $this->returnApiError(sprintf(
                    'Group still owns %d zone(s). Deleting it leaves them without an owner. Repeat with confirm=true to proceed.',
                    $details['zoneCount']
                ), 409);
            }

            $success = $this->groupService->deleteGroup($groupId);

            if (!$success) {
                return $this->returnApiError('Group not found or deletion failed', 404);
            }

            return $this->returnApiResponse(null, true, 'Group deleted successfully');
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (Exception $e) {
            return $this->returnApiError($e->getMessage(), 500);
        }
    }
}
