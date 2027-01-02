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

use Poweradmin\Application\Http\RefusalStatus;
use Poweradmin\Domain\Error\GroupNotFoundException;
use Poweradmin\Domain\Error\LastZoneOwnerException;
use InvalidArgumentException;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Http\ListPaging;
use Poweradmin\Application\Http\ListSort;
use Poweradmin\Application\Service\User\GroupService;
use Poweradmin\Application\Service\User\GroupMembershipService;
use Poweradmin\Application\Service\Zone\ZoneGroupService;
use Poweradmin\Application\Service\Zone\ZoneLimitInput;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\UserGroup;
use Poweradmin\Domain\Model\ZoneGroup;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Service\Zone\ZoneOwnershipLimit;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;
use Exception;

/**
 * /api/v2/groups: lists, creates, updates and deletes user groups.
 */
class GroupsController extends PublicApiController
{
    /** Fields accepted by the `sort` parameter of GET /groups */
    private const GROUP_SORT_FIELDS = ['id', 'name', 'member_count', 'zone_count', 'created_at'];

    private const MAX_ZONES_INVALID = 'max_zones must be null or a whole number from 0 to ' . ZoneOwnershipLimit::MAX_LIMIT;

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

        $groupRepository = $this->services()->userGroupRepository();
        $memberRepository = $this->services()->userGroupMemberRepository();

        $this->groupService = new GroupService($groupRepository, $this->services()->zoneOwnershipGuard(), $this->services()->lastSuperAdminGuard());
        $this->membershipService = new GroupMembershipService($memberRepository, $groupRepository, $this->services()->lastSuperAdminGuard());
        $this->zoneGroupService = $this->services()->zoneGroupService();
        $this->apiPermissionService = $this->services()->apiPermissionService();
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
            default => $this->methodNotAllowed(['GET', 'POST', 'PUT', 'DELETE']),
        };

        $this->sendAndHalt($response);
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
    #[OA\Parameter(
        name: 'q',
        description: 'Case-insensitive substring filter on the group name or description',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'dns')
    )]
    #[OA\Parameter(
        name: 'sort',
        description: 'Sort order: comma-separated fields, each optionally suffixed with :asc or :desc. Allowed fields: id, name, member_count, zone_count, created_at. Default: name in database order (sort=name uses natural, case-insensitive order)',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'zone_count:desc,name')
    )]
    #[OA\Parameter(
        name: 'page',
        description: 'Page number, starting at 1 (only used together with per_page)',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 1, minimum: 1)
    )]
    #[OA\Parameter(
        name: 'per_page',
        description: 'Items per page, capped at 10000. Omit or set to 0 to return all items without a pagination object',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 0, minimum: 0)
    )]
    #[OA\Response(
        response: 200,
        description: 'Groups retrieved successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Groups retrieved successfully'),
                new OA\Property(
                    property: 'pagination',
                    description: 'Only present when per_page is given',
                    required: ['current_page', 'per_page', 'total', 'last_page'],
                    properties: [
                        new OA\Property(property: 'current_page', type: 'integer', example: 1),
                        new OA\Property(property: 'per_page', type: 'integer', example: 25),
                        new OA\Property(property: 'total', type: 'integer', example: 40),
                        new OA\Property(property: 'last_page', type: 'integer', example: 2),
                    ],
                    type: 'object'
                ),
                new OA\Property(
                    property: 'data',
                    required: ['groups'],
                    properties: [
                        new OA\Property(
                            property: 'groups',
                            type: 'array',
                            items: new OA\Items(
                                required: ['id', 'name', 'description', 'perm_templ_id', 'max_zones', 'member_count', 'zone_count', 'created_at'],
                                properties: [
                                    new OA\Property(property: 'id', type: 'integer', example: 1),
                                    new OA\Property(property: 'name', type: 'string', example: 'DNS Admins'),
                                    new OA\Property(property: 'description', type: 'string', example: 'DNS Administration Group'),
                                    new OA\Property(property: 'perm_templ_id', type: 'integer', example: 1),
                                    new OA\Property(property: 'max_zones', type: 'integer', example: 50, nullable: true),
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
    #[OA\Response(response: 400, description: 'Invalid sort parameter')]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    private function listGroups(): JsonResponse
    {
        try {
            $sort = ListSort::fromQuery($this->request->query->get('sort'), self::GROUP_SORT_FIELDS);
            if ($sort->error !== null) {
                return $this->returnApiError($sort->error, 400);
            }
            [$page, $perPage] = $this->pagingParameters();

            $userId = $this->authenticatedUserId;
            $isAdmin = $this->apiPermissionService->userHasPermission($userId, Permission::PERM_USER_IS_UEBERUSER);

            $groups = $this->groupService->listGroups($userId, $isAdmin);

            $rows = [];
            foreach ($groups as $group) {
                $rows[] = [
                    'id' => $group->getId(),
                    'name' => $group->getName(),
                    'description' => $group->getDescription(),
                    'perm_templ_id' => $group->getPermTemplId(),
                    'max_zones' => $group->getMaxZones(),
                    'member_count' => null,
                    'zone_count' => null,
                    'created_at' => $group->getCreatedAt(),
                ];
            }
            $rows = ListPaging::filterContains($rows, (string)$this->request->query->get('q', ''), static fn(array $g): array => [$g['name'], $g['description']]);

            // The counts cost a lookup per group, so only a sort on them loads them for every group
            $sortsOnCounts = array_intersect(array_column($sort->fields(), 'field'), ['member_count', 'zone_count']) !== [];
            if ($sortsOnCounts) {
                $rows = array_map(fn(array $row): array => $this->withCounts($row, $userId, $isAdmin), $rows);
            }
            [$rows, $extra] = ListPaging::paginate($sort->sortRows($rows), $page, $perPage);
            if (!$sortsOnCounts) {
                $rows = array_map(fn(array $row): array => $this->withCounts($row, $userId, $isAdmin), $rows);
            }

            return $this->returnApiResponse(['groups' => $rows], true, 'Groups retrieved successfully', 200, $extra);
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (Exception $e) {
            return $this->handleException($e, 'GroupsController::listGroups', 'Failed to retrieve groups');
        }
    }

    /**
     * Fill in the member and zone counts of a group list row
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function withCounts(array $row, int $userId, bool $isAdmin): array
    {
        $details = $this->groupService->getGroupDetails($row['id']);
        $row['member_count'] = $details['memberCount'];
        // Same count the detail endpoint would show; only a member or a zone-scoped key needs the rows
        $row['zone_count'] = $isAdmin && !$this->getApiKeyScope()->hasZoneRestriction()
            ? $details['zoneCount']
            : count($this->visibleGroupZones($row['id'], $userId, $isAdmin));

        return $row;
    }

    /**
     * The group's zones the caller may see: a member only those they could open anyway,
     * and nothing outside a zone-scoped key's allowlist (as GroupZonesController::listZones).
     *
     * @return ZoneGroup[]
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
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(
        response: 200,
        description: 'Group retrieved successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Group retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    type: 'object',
                    required: ['group'],
                    properties: [
                        new OA\Property(
                            property: 'group',
                            required: ['id', 'name', 'description', 'perm_templ_id', 'max_zones', 'member_count', 'zone_count', 'members', 'zones', 'created_at'],
                            properties: [
                                new OA\Property(property: 'id', type: 'integer', example: 1),
                                new OA\Property(property: 'name', type: 'string', example: 'DNS Admins'),
                                new OA\Property(property: 'description', type: 'string', example: 'DNS Administration Group'),
                                new OA\Property(property: 'perm_templ_id', type: 'integer', example: 1),
                                new OA\Property(property: 'max_zones', type: 'integer', example: 50, nullable: true),
                                new OA\Property(property: 'member_count', type: 'integer', example: 5),
                                new OA\Property(property: 'zone_count', type: 'integer', example: 10),
                                new OA\Property(
                                    property: 'members',
                                    type: 'array',
                                    items: new OA\Items(
                                        required: ['user_id', 'username'],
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
                                        required: ['zone_id', 'zone_name'],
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
            $isAdmin = $this->apiPermissionService->userHasPermission($userId, Permission::PERM_USER_IS_UEBERUSER);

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
                'max_zones' => $group->getMaxZones(),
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
            return $this->handleException($e, 'GroupsController::getGroup', 'Failed to retrieve group');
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
                    new OA\Property(property: 'max_zones', description: 'How many zones the group may own; null uses dns.default_max_zones_per_group', type: 'integer', example: 50, nullable: true),
                ]
            )
        ),
        tags: ['groups']
    )]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(
        response: 201,
        description: 'Group created successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Group created successfully'),
                new OA\Property(
                    property: 'data',
                    type: 'object',
                    required: ['group'],
                    properties: [
                        new OA\Property(
                            property: 'group',
                            required: ['id', 'name', 'max_zones'],
                            properties: [
                                new OA\Property(property: 'id', type: 'integer', example: 1),
                                new OA\Property(property: 'name', type: 'string', example: 'DNS Admins'),
                                new OA\Property(property: 'max_zones', type: 'integer', example: 50, nullable: true),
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
            $data = $this->getValidatedJsonBody() ?? [];

            if (empty($data['name']) || empty($data['perm_templ_id'])) {
                return $this->returnApiError('Missing required fields: name, perm_templ_id (must be a group-type permission template ID)', 400);
            }

            // Validate that the template is a group template
            $permTemplateRepo = $this->services()->permissionTemplateRepository();
            if (!$permTemplateRepo->validateTemplateType((int)$data['perm_templ_id'], 'group')) {
                return $this->returnApiError('Invalid perm_templ_id: the specified permission template must be of type "group", not "user"', 400);
            }

            $zoneLimit = ZoneLimitInput::fromJson($data['max_zones'] ?? null);
            if (!$zoneLimit['valid']) {
                return $this->returnApiError(self::MAX_ZONES_INVALID, 400);
            }

            $group = $this->groupService->createGroup(
                $data['name'],
                (int)$data['perm_templ_id'],
                $data['description'] ?? '',
                $this->authenticatedUserId
            );

            $maxZones = $zoneLimit['limit'];
            if ($maxZones !== null) {
                $this->services()->zoneOwnershipLimit()->setGroupLimit($this->authenticatedUserId, $group->getId(), $maxZones);
            }

            $template = $permTemplateRepo->getPermissionTemplateDetails((int)$data['perm_templ_id']);
            $this->services()->auditService()->logGroupCreate(
                (int)$group->getId(),
                $group->getName(),
                is_array($template) ? (string)($template['name'] ?? 'Unknown') : 'Unknown',
                (int)$data['perm_templ_id']
            );

            return $this->returnApiResponse(['group' => [
                'id' => $group->getId(),
                'name' => $group->getName(),
                'max_zones' => $maxZones,
            ]], true, 'Group created successfully', 201);
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (InvalidArgumentException $e) {
            // Domain validation refusal (empty or duplicate name) - bad input, not a fault.
            return $this->returnApiError($e->getMessage(), 400);
        } catch (Exception $e) {
            return $this->handleException($e, 'GroupsController::createGroup', 'Failed to create group');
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
                    new OA\Property(property: 'max_zones', description: 'How many zones the group may own; null uses dns.default_max_zones_per_group', type: 'integer', example: 50, nullable: true),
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
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(
        response: 200,
        description: 'Group updated successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Group updated successfully'),
                new OA\Property(
                    property: 'data',
                    type: 'object',
                    required: ['group'],
                    properties: [
                        new OA\Property(
                            property: 'group',
                            required: ['id', 'name', 'description', 'perm_templ_id', 'max_zones', 'created_at', 'updated_at'],
                            properties: [
                                new OA\Property(property: 'id', type: 'integer', example: 1),
                                new OA\Property(property: 'name', type: 'string', example: 'DNS Admins'),
                                new OA\Property(property: 'description', type: 'string', nullable: true, example: 'DNS Administration Group'),
                                new OA\Property(property: 'perm_templ_id', type: 'integer', example: 1),
                                new OA\Property(property: 'max_zones', type: 'integer', example: 50, nullable: true),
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
    #[OA\Response(response: 409, description: 'The new template would leave no active super admin')]
    private function updateGroup(): JsonResponse
    {
        if (!$this->apiPermissionService->canManageGroups($this->authenticatedUserId)) {
            return $this->returnApiError('Only administrators can update groups', 403);
        }

        try {
            $groupId = (int)$this->pathParameters['id'];
            $data = $this->getValidatedJsonBody() ?? [];

            // Validate that the template is a group template (if provided)
            if (isset($data['perm_templ_id'])) {
                $permTemplateRepo = $this->services()->permissionTemplateRepository();
                if (!$permTemplateRepo->validateTemplateType((int)$data['perm_templ_id'], 'group')) {
                    return $this->returnApiError('Invalid permission template: must be a group template', 400);
                }
            }

            $setsLimit = array_key_exists('max_zones', $data);
            $zoneLimit = ZoneLimitInput::fromJson($data['max_zones'] ?? null);
            if (!$zoneLimit['valid']) {
                return $this->returnApiError(self::MAX_ZONES_INVALID, 400);
            }

            $before = $this->groupService->getGroupDetails($groupId)['group'];
            $group = $this->groupService->updateGroup(
                $groupId,
                $data['name'] ?? null,
                $data['description'] ?? null,
                isset($data['perm_templ_id']) ? (int)$data['perm_templ_id'] : null
            );
            if (is_array($group)) {
                return $this->returnApiError($group['message'], RefusalStatus::ofResult($group));
            }

            if ($setsLimit) {
                $this->services()->zoneOwnershipLimit()->setGroupLimit($this->authenticatedUserId, $groupId, $zoneLimit['limit']);
            }

            $changes = $this->groupChanges($before, $group, $setsLimit ? $zoneLimit['limit'] : $before->getMaxZones());
            if ($changes !== []) {
                $this->services()->auditService()->logGroupEdit($groupId, $group->getName(), $changes);
            }

            return $this->returnApiResponse(['group' => [
                'id' => $group->getId(),
                'name' => $group->getName(),
                'description' => $group->getDescription(),
                'perm_templ_id' => $group->getPermTemplId(),
                'max_zones' => $setsLimit ? $zoneLimit['limit'] : $group->getMaxZones(),
                'created_at' => $group->getCreatedAt(),
                'updated_at' => $group->getUpdatedAt(),
            ]], true, 'Group updated successfully');
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (InvalidArgumentException $e) {
            // Domain validation refusal (empty or duplicate name) - bad input, not a fault.
            return $this->returnApiError($e->getMessage(), 400);
        } catch (Exception $e) {
            return $this->handleException($e, 'GroupsController::updateGroup', 'Failed to update group');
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
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(
        response: 200,
        description: 'Group deleted successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Group deleted successfully'),
                new OA\Property(property: 'data', type: 'object', nullable: true)
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 404, description: 'Group not found')]
    #[OA\Response(response: 409, description: 'Group still owns zones and confirm was not supplied, is the last owner of a zone, or is all that keeps an active super admin')]
    private function deleteGroup(): JsonResponse
    {
        if (!$this->apiPermissionService->canManageGroups($this->authenticatedUserId)) {
            return $this->returnApiError('Only administrators can delete groups', 403);
        }

        try {
            $groupId = (int)$this->pathParameters['id'];
            $details = $this->groupService->getGroupDetails($groupId);

            // Deleting a group drops its zone ownerships. A zone that would be left with
            // no owner at all is refused below; confirm covers the zones that keep one.
            $confirmed = filter_var($this->request->query->get('confirm', 'false'), FILTER_VALIDATE_BOOLEAN);
            if (!$confirmed && $details['zoneCount'] > 0) {
                return $this->returnApiError(sprintf(
                    'Group still owns %d zone(s). Deleting it leaves them without an owner. Repeat with confirm=true to proceed.',
                    $details['zoneCount']
                ), 409);
            }

            $groupName = $details['group']->getName();
            $success = $this->groupService->deleteGroup($groupId);

            if (is_array($success)) {
                return $this->returnApiError($success['message'], RefusalStatus::ofResult($success));
            }
            if (!$success) {
                return $this->returnApiError('Group not found or deletion failed', 404);
            }

            $this->services()->auditService()->logGroupDelete($groupId, $groupName, $details['memberCount'], $details['zoneCount']);

            return $this->returnApiResponse(null, true, 'Group deleted successfully');
        } catch (LastZoneOwnerException $e) {
            return $this->returnApiError(sprintf(
                'Cannot delete this group: it is the last owner of %s. Add another owner to those zones first.',
                $e->getZoneList()
            ), 409);
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (Exception $e) {
            return $this->handleException($e, 'GroupsController::deleteGroup', 'Failed to delete group');
        }
    }

    /**
     * @return list<string> Human-readable "field: old -> new" entries for the audit line
     */
    private function groupChanges(UserGroup $before, UserGroup $after, ?int $newLimit): array
    {
        $changes = [];
        if ($before->getName() !== $after->getName()) {
            $changes[] = sprintf("name: '%s' -> '%s'", $before->getName(), $after->getName());
        }
        if ($before->getDescription() !== $after->getDescription()) {
            $changes[] = 'description changed';
        }
        if ($before->getPermTemplId() !== $after->getPermTemplId()) {
            $changes[] = sprintf('permission template: ID %d -> ID %d', $before->getPermTemplId(), $after->getPermTemplId());
        }
        if ($before->getMaxZones() !== $newLimit) {
            $changes[] = sprintf("zone limit: '%s' -> '%s'", $before->getMaxZones() ?? 'default', $newLimit ?? 'default');
        }

        return $changes;
    }
}
