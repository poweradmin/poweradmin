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
use InvalidArgumentException;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Http\ListSort;
use Poweradmin\Application\Service\User\GroupMembershipService;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;
use Exception;

/**
 * /api/v2/groups/{id}/members: lists, adds and removes the users in a group.
 */
class GroupMembersController extends PublicApiController
{
    /** Fields accepted by the `sort` parameter of GET /groups/{id}/members */
    private const MEMBER_SORT_FIELDS = ['user_id', 'username', 'fullname', 'email', 'joined_at'];

    protected function acceptsZoneRestrictedKey(): bool
    {
        return false;
    }

    private GroupMembershipService $membershipService;
    private ApiPermissionService $apiPermissionService;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $memberRepository = $this->services()->userGroupMemberRepository();
        $groupRepository = $this->services()->userGroupRepository();
        $this->membershipService = new GroupMembershipService($memberRepository, $groupRepository, $this->services()->lastSuperAdminGuard());
        $this->apiPermissionService = $this->services()->apiPermissionService();
    }

    // Adding or removing a member changes who may edit the group's zones and which permissions
    // the user holds, so it needs update rights; removing also needs delete.
    protected function requiredApiKeyOperations(): array
    {
        return match (strtoupper($this->request->getMethod())) {
            'GET', 'HEAD' => [ApiKeyScope::OP_VIEW],
            'DELETE' => [ApiKeyScope::OP_UPDATE, ApiKeyScope::OP_DELETE],
            default => [ApiKeyScope::OP_UPDATE],
        };
    }

    /**
     * Handle group member-related requests
     */
    public function run(): void
    {
        $method = $this->request->getMethod();

        $response = match ($method) {
            'GET' => $this->listMembers(),
            'POST' => $this->addMember(),
            'DELETE' => $this->removeMember(),
            default => $this->methodNotAllowed(['GET', 'POST', 'DELETE']),
        };

        $this->sendAndHalt($response);
    }

    /**
     * List group members
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Get(
        path: '/v2/groups/{id}/members',
        operationId: 'v2ListGroupMembers',
        description: 'Retrieves a list of members in a group',
        summary: 'List group members',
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
    #[OA\Parameter(
        name: 'q',
        description: 'Case-insensitive substring filter on username, full name or email',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'admin')
    )]
    #[OA\Parameter(
        name: 'sort',
        description: 'Sort order: comma-separated fields, each optionally suffixed with :asc or :desc. Allowed fields: user_id, username, fullname, email, joined_at. Default: newest member first',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'username')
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
        description: 'Members retrieved successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Members retrieved successfully'),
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
                    type: 'object',
                    required: ['members'],
                    properties: [
                        new OA\Property(
                            property: 'members',
                            type: 'array',
                            items: new OA\Items(
                                required: ['user_id', 'username', 'fullname', 'email', 'joined_at'],
                                properties: [
                                    new OA\Property(property: 'user_id', type: 'integer', example: 1),
                                    new OA\Property(property: 'username', type: 'string', example: 'admin'),
                                    new OA\Property(property: 'fullname', type: 'string', example: 'Administrator'),
                                    new OA\Property(property: 'email', type: 'string', example: 'admin@example.com'),
                                    new OA\Property(property: 'joined_at', type: 'string', example: '2025-01-01 12:00:00'),
                                ],
                                type: 'object'
                            )
                        )
                    ]
                )
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid sort parameter')]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(response: 404, description: 'Group not found')]
    private function listMembers(): JsonResponse
    {
        if (!$this->apiPermissionService->userHasPermission($this->authenticatedUserId, Permission::PERM_USER_IS_UEBERUSER)) {
            return $this->returnApiError('Only administrators can view group members', 403);
        }

        try {
            $groupId = (int)$this->pathParameters['id'];
            $members = $this->membershipService->listGroupMembers($groupId);

            $sort = ListSort::fromQuery($this->request->query->get('sort'), self::MEMBER_SORT_FIELDS);
            if ($sort->error !== null) {
                return $this->returnApiError($sort->error, 400);
            }
            $membersData = array_map(fn($m) => [
                'user_id' => $m->getUserId(),
                'username' => $m->getUsername(),
                'fullname' => $m->getFullname(),
                'email' => $m->getEmail(),
                'joined_at' => $m->getCreatedAt(),
            ], $members);
            [$membersData, $extra] = $this->filterSortAndPage($membersData, $sort, [
                'q' => static fn(array $m): array => [$m['username'], $m['fullname'], $m['email']],
            ]);

            return $this->returnApiResponse(['members' => $membersData], true, 'Members retrieved successfully', 200, $extra);
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (Exception $e) {
            return $this->handleException($e, 'GroupMembersController::listMembers', 'Failed to retrieve members');
        }
    }

    /**
     * Add member to group
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Post(
        path: '/v2/groups/{id}/members',
        operationId: 'v2AddGroupMember',
        description: 'Adds a user to a group',
        summary: 'Add member to group',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['user_id'],
                properties: [
                    new OA\Property(property: 'user_id', type: 'integer', example: 5),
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
        response: 201,
        description: 'Member added successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Member added successfully'),
                new OA\Property(property: 'data', type: 'object', nullable: true)
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid input')]
    #[OA\Response(response: 403, description: 'Forbidden')]
    private function addMember(): JsonResponse
    {
        if (!$this->apiPermissionService->userHasPermission($this->authenticatedUserId, Permission::PERM_USER_IS_UEBERUSER)) {
            return $this->returnApiError('Only administrators can add group members', 403);
        }

        try {
            $groupId = (int)$this->pathParameters['id'];
            $data = $this->getValidatedJsonBody() ?? [];

            if (empty($data['user_id'])) {
                return $this->returnApiError('Missing required field: user_id', 400);
            }

            // Reject a non-scalar user_id; (int) would silently coerce an array to 1.
            $userId = $this->inputInt($data, 'user_id');
            if ($userId === null || $userId <= 0) {
                return $this->returnApiError('Invalid user_id', 400);
            }
            $this->membershipService->addUserToGroup($groupId, $userId);
            $this->services()->permissionService()->forgetUser($userId);
            $this->services()->auditService()->logApiGroupMemberAdd($groupId, $this->groupName($groupId), $this->memberName($userId));

            return $this->returnApiResponse(null, true, 'Member added successfully', 201);
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (InvalidArgumentException $e) {
            // Domain validation refusal (already a member) - bad input, not a fault.
            return $this->returnApiError($e->getMessage(), 400);
        } catch (Exception $e) {
            return $this->handleException($e, 'GroupMembersController::addMember', 'Failed to add member');
        }
    }

    /**
     * Remove member from group
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Delete(
        path: '/v2/groups/{id}/members/{user_id}',
        operationId: 'v2RemoveGroupMember',
        description: 'Removes a user from a group',
        summary: 'Remove member from group',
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
                name: 'user_id',
                description: 'User ID to remove',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Member removed successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Member removed successfully'),
                new OA\Property(property: 'data', type: 'object', nullable: true)
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(response: 404, description: 'Member not found')]
    #[OA\Response(response: 409, description: 'Removing the member would leave no active super admin')]
    private function removeMember(): JsonResponse
    {
        if (!$this->apiPermissionService->userHasPermission($this->authenticatedUserId, Permission::PERM_USER_IS_UEBERUSER)) {
            return $this->returnApiError('Only administrators can remove group members', 403);
        }

        try {
            $groupId = (int)$this->pathParameters['id'];
            $userId = (int)($this->pathParameters['user_id'] ?? 0);

            if ($userId === 0) {
                return $this->returnApiError('Invalid user_id', 400);
            }

            $groupName = $this->groupName($groupId);
            $username = $this->memberName($userId);
            $success = $this->membershipService->removeUserFromGroup($groupId, $userId);

            if (is_array($success)) {
                return $this->returnApiError($success['message'], RefusalStatus::ofResult($success));
            }
            if (!$success) {
                return $this->returnApiError('Member not found in group', 404);
            }
            $this->services()->permissionService()->forgetUser($userId);
            $this->services()->auditService()->logGroupMembersRemove($groupId, $groupName, [$username]);

            return $this->returnApiResponse(null, true, 'Member removed successfully');
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (Exception $e) {
            return $this->handleException($e, 'GroupMembersController::removeMember', 'Failed to remove member');
        }
    }

    private function groupName(int $groupId): string
    {
        $group = $this->services()->userGroupRepository()->findById($groupId);

        return $group !== null ? $group->getName() : "ID: $groupId";
    }

    private function memberName(int $userId): string
    {
        $user = $this->services()->userRepository()->getUserById($userId);

        return $user !== null ? (string)$user['username'] : "ID: $userId";
    }
}
