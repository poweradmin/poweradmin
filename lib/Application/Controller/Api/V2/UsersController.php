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
use Poweradmin\Application\Http\ListPaging;
use Poweradmin\Application\Http\ListSort;
use Poweradmin\Application\Service\User\GroupMembershipService;
use Poweradmin\Application\Service\Auth\UserAuthenticationService;
use Poweradmin\Application\Service\User\PasswordChangeService;
use Poweradmin\Application\Service\User\UserCommandFactory;
use Poweradmin\Application\Service\Zone\ZoneLimitInput;
use Poweradmin\Domain\Enum\AuthMethod;
use Poweradmin\Domain\Model\Pagination;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\UserGroup;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Service\User\GroupReferenceResolver;
use Poweradmin\Domain\Service\Auth\PermissionTemplateAssignmentGuard;
use Poweradmin\Domain\Service\Auth\SelfEditFieldGuard;
use Poweradmin\Domain\Service\User\UpdateUserCommand;
use Poweradmin\Domain\Service\User\UserManagementService;
use Poweradmin\Domain\Service\Validation\Refusal;
use Poweradmin\Domain\Service\Zone\ZoneOwnershipLimit;
use Poweradmin\Domain\Repository\UserGroupLookupInterface;
use Poweradmin\Domain\Repository\UserLookupInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;
use Poweradmin\Application\Http\RefusalStatus;

/**
 * /api/v2/users: lists, creates, updates and deletes users and assigns their permission template.
 */
class UsersController extends PublicApiController
{
    protected function acceptsZoneRestrictedKey(): bool
    {
        return false;
    }

    /** Guards against a single request fanning out into thousands of membership queries. */
    private const MAX_GROUPS_PER_REQUEST = 50;

    /** Fields accepted by the `sort` parameter of GET /users */
    private const USER_SORT_FIELDS = ['id', 'username', 'fullname', 'email'];

    private UserManagementService $userManagementService;
    private ApiPermissionService $apiPermissionService;
    private UserLookupInterface $userRepository;
    private UserGroupLookupInterface $groupRepository;
    private GroupMembershipService $membershipService;
    private ?PasswordChangeService $passwordChangeService = null;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $this->userRepository = $this->services()->userRepository();
        $this->groupRepository = $this->services()->userGroupRepository();
        $this->userManagementService = $this->services()->userManagementService();
        $this->membershipService = new GroupMembershipService(
            $this->services()->userGroupMemberRepository(),
            $this->groupRepository,
            $this->services()->lastSuperAdminGuard()
        );
        $this->apiPermissionService = $this->services()->apiPermissionService();
    }

    /**
     * Handle user-related requests
     */
    public function run(): void
    {
        $method = $this->request->getMethod();

        $response = match ($method) {
            'GET' => isset($this->pathParameters['id']) ? $this->getUser() : $this->handleGetRequest(),
            'POST' => $this->createUser(),
            'PUT' => $this->updateUser(),
            'PATCH' => $this->assignPermissionTemplate(),
            'DELETE' => $this->deleteUser(),
            default => $this->methodNotAllowed(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']),
        };

        $this->sendAndHalt($response);
    }

    /**
     * Get user details and permissions for a specific user ID
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Get(
        path: '/v2/users/{id}',
        operationId: 'v2GetUser',
        description: 'Retrieves user information and permissions for a specific user ID',
        summary: 'Get user information by ID',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['users'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'User ID to retrieve information for',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ]
    )]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(
        response: 200,
        description: 'User information retrieved successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'User information retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    required: ['user'],
                    properties: [
                        new OA\Property(
                            property: 'user',
                            required: ['user_id', 'username', 'fullname', 'email', 'description', 'active', 'is_admin', 'permissions', 'perm_templ', 'perm_templ_name', 'max_zones', 'groups', 'created_at', 'updated_at'],
                            properties: [
                                new OA\Property(property: 'user_id', type: 'integer', example: 1),
                                new OA\Property(property: 'username', type: 'string', example: 'admin'),
                                new OA\Property(property: 'fullname', type: 'string', example: 'Administrator'),
                                new OA\Property(property: 'email', type: 'string', example: 'admin@example.com'),
                                new OA\Property(property: 'description', type: 'string', example: 'System Administrator'),
                                new OA\Property(property: 'active', type: 'boolean', example: true),
                                new OA\Property(property: 'is_admin', type: 'boolean', example: true),
                                new OA\Property(
                                    property: 'permissions',
                                    type: 'array',
                                    items: new OA\Items(type: 'string')
                                ),
                                new OA\Property(property: 'perm_templ', type: 'integer', example: 2, nullable: true),
                                new OA\Property(property: 'perm_templ_name', type: 'string', example: 'Zone Manager', nullable: true),
                                new OA\Property(property: 'max_zones', description: 'Own zone limit; null means the configured default applies', type: 'integer', example: 10, nullable: true),
                                new OA\Property(
                                    property: 'groups',
                                    type: 'array',
                                    items: new OA\Items(required: ['id', 'name'], properties: [
                                        new OA\Property(property: 'id', type: 'integer', example: 3),
                                        new OA\Property(property: 'name', type: 'string', example: 'dns-operators')
                                    ], type: 'object')
                                ),
                                new OA\Property(property: 'created_at', type: 'string', nullable: true, example: '2025-01-01 12:00:00'),
                                new OA\Property(property: 'updated_at', type: 'string', nullable: true, example: '2025-01-02 14:30:00')
                            ],
                            type: 'object'
                        )
                    ],
                    type: 'object'
                ),
                new OA\Property(
                    property: 'meta',
                    required: ['timestamp'],
                    properties: [
                        new OA\Property(property: 'timestamp', type: 'string', example: '2025-05-09 08:30:00')
                    ],
                    type: 'object'
                )
            ]
        )
    )]
    #[OA\Response(
        response: 404,
        description: 'User not found',
        content: new OA\JsonContent(
            required: ['success', 'data', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'meta', ref: '#/components/schemas/ApiMetadata'),
                new OA\Property(property: 'message', type: 'string', example: 'User not found'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    private function getUser(): JsonResponse
    {
        try {
            $currentUserId = $this->getAuthenticatedUserId();
            $targetUserId = (int)$this->pathParameters['id'];

            // Check if user has permission to view this user
            if (!$this->apiPermissionService->canViewUser($currentUserId, $targetUserId)) {
                return $this->returnApiError('You do not have permission to view this user', 403);
            }

            // Use the domain service to get user details
            $userData = $this->userManagementService->getUserById($targetUserId);

            if (!$userData) {
                return $this->returnApiError('User not found', 404, null, [
                    'meta' => [
                        'timestamp' => date('Y-m-d H:i:s')
                    ]
                ]);
            }

            // Return with standard API format including meta block with timestamp
            return $this->returnApiResponse(
                ['user' => $userData],
                true,
                'User information retrieved successfully',
                200,
                [
                    'meta' => [
                        'timestamp' => date('Y-m-d H:i:s')
                    ]
                ]
            );
        } catch (\Throwable $e) {
            return $this->handleException($e, 'UsersController::getUser', 'Failed to retrieve user');
        }
    }

    /**
     * Handle GET requests - list users with optional filtering
     *
     * @return JsonResponse The JSON response
     */
    private function handleGetRequest(): JsonResponse
    {
        // listUsers now handles both listing and filtering
        return $this->listUsers();
    }


    /**
     * List all users with optional filtering
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Get(
        path: '/v2/users',
        operationId: 'v2ListUsers',
        description: 'Get a list of users. Can optionally filter by username or email.',
        summary: 'List all users with optional filtering',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['users']
    )]
    #[OA\Parameter(
        name: 'page',
        description: 'Page number for pagination (optional, only used when per_page is specified)',
        in: 'query',
        schema: new OA\Schema(type: 'integer', default: 1, minimum: 1)
    )]
    #[OA\Parameter(
        name: 'per_page',
        description: 'Number of users per page (optional, omit or set to 0 to return all users)',
        in: 'query',
        schema: new OA\Schema(type: 'integer', default: 0)
    )]
    #[OA\Parameter(
        name: 'username',
        description: 'Look up one user by username; the list then holds only that user or is empty, page and per_page are ignored, and sort is checked but not applied (optional)',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Parameter(
        name: 'email',
        description: 'Look up one user by email address, like username, which wins when both are given (optional)',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Parameter(
        name: 'q',
        description: 'Case-insensitive substring filter on username, full name, email or description (optional, ignored together with username or email)',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'admin')
    )]
    #[OA\Parameter(
        name: 'sort',
        description: 'Sort order: comma-separated fields, each optionally suffixed with :asc or :desc. Allowed fields: id, username, fullname, email. Text fields sort case-insensitively but not naturally (user10 before user9). Default: id',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'username')
    )]
    #[OA\Response(response: 400, description: 'Invalid sort parameter')]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(
        response: 200,
        description: 'Users retrieved successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'meta', ref: '#/components/schemas/ApiMetadata'),
                new OA\Property(property: 'message', type: 'string', example: 'Users retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    required: ['users'],
                    properties: [
                        new OA\Property(
                            property: 'users',
                            type: 'array',
                            items: new OA\Items(
                                required: ['user_id', 'username', 'fullname', 'email', 'description', 'active', 'zone_count', 'is_admin', 'perm_templ', 'perm_templ_name', 'max_zones', 'groups'],
                                properties: [
                                    new OA\Property(property: 'user_id', type: 'integer', example: 1),
                                    new OA\Property(property: 'username', type: 'string', example: 'admin'),
                                    new OA\Property(property: 'fullname', type: 'string', example: 'Administrator'),
                                    new OA\Property(property: 'email', type: 'string', example: 'admin@example.com'),
                                    new OA\Property(property: 'description', type: 'string', example: 'System Administrator'),
                                    new OA\Property(property: 'active', type: 'boolean', example: true),
                                    new OA\Property(property: 'zone_count', type: 'integer', example: 5),
                                    new OA\Property(property: 'is_admin', type: 'boolean', example: true),
                                    new OA\Property(property: 'perm_templ', type: 'integer', example: 2, nullable: true),
                                    new OA\Property(property: 'perm_templ_name', type: 'string', example: 'Zone Manager', nullable: true),
                                    new OA\Property(property: 'max_zones', description: 'Own zone limit; null means the configured default applies', type: 'integer', example: 10, nullable: true),
                                    new OA\Property(
                                        property: 'groups',
                                        type: 'array',
                                        items: new OA\Items(required: ['id', 'name'], properties: [
                                            new OA\Property(property: 'id', type: 'integer', example: 3),
                                            new OA\Property(property: 'name', type: 'string', example: 'dns-operators')
                                        ], type: 'object')
                                    )
                                ],
                                type: 'object'
                            )
                        )
                    ],
                    type: 'object'
                ),
                new OA\Property(
                    property: 'pagination',
                    required: ['current_page', 'per_page', 'total', 'last_page'],
                    properties: [
                        new OA\Property(property: 'current_page', type: 'integer', example: 1),
                        new OA\Property(property: 'per_page', type: 'integer', example: 25),
                        new OA\Property(property: 'total', type: 'integer', example: 100),
                        new OA\Property(property: 'last_page', type: 'integer', example: 4)
                    ],
                    type: 'object'
                )
            ]
        )
    )]
    private function listUsers(): JsonResponse
    {
        try {
            $currentUserId = $this->getAuthenticatedUserId();

            // Check if user has permission to list users
            if (!$this->apiPermissionService->canListUsers($currentUserId)) {
                return $this->returnApiError('You do not have permission to list users', 403);
            }

            // Get filter parameters
            $username = (string)$this->request->query->get('username', '');
            $email = (string)$this->request->query->get('email', '');
            $search = trim((string)$this->request->query->get('q', ''));
            $search = $search === '' ? null : $search;
            $sort = ListSort::fromQuery($this->request->query->get('sort'), self::USER_SORT_FIELDS);
            if ($sort->error !== null) {
                return $this->returnApiError($sort->error, 400);
            }

            // Handle filtering
            if ($username !== '' || $email !== '') {
                $users = [];

                if ($username !== '') {
                    $user = $this->userManagementService->getUserByUsername($username);
                    if ($user) {
                        $users[] = $user;
                    }
                } else {
                    $user = $this->userManagementService->getUserByEmail($email);
                    if ($user) {
                        $users[] = $user;
                    }
                }

                return $this->returnApiResponse(['users' => $users], true, 'Users retrieved successfully', 200);
            }

            // Without per_page every user is returned
            [$page, $perPage] = $this->pagingParameters();
            $responseData = ['meta' => ['timestamp' => date('Y-m-d H:i:s')]];

            if ($perPage === 0) {
                $users = $this->userManagementService->getUsersPage(new Pagination(0, PHP_INT_MAX, 1), $search, $sort->fields());

                return $this->returnApiResponse(['users' => $users], true, 'Users retrieved successfully', 200, $responseData);
            }

            $totalCount = $this->userManagementService->countUsers($search);
            // Checked before the offset, which overflows to a float for a huge page
            $users = ListPaging::isPastEnd($page, $perPage, $totalCount)
                ? []
                : $this->userManagementService->getUsersPage(new Pagination(0, $perPage, $page), $search, $sort->fields());

            return $this->returnApiResponse(
                ['users' => $users],
                true,
                'Users retrieved successfully',
                200,
                $responseData + ListPaging::extra($page, $perPage, $totalCount)
            );
        } catch (\Throwable $e) {
            return $this->handleException($e, 'UsersController::listUsers', 'Failed to retrieve users');
        }
    }

    /**
     * Create a new user
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Post(
        path: '/v2/users',
        operationId: 'v2CreateUser',
        description: 'Creates a new user in the system with the provided information',
        summary: 'Create a new user',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['users']
    )]
    #[OA\RequestBody(
        description: 'User information for creating a new user',
        required: true,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'username',
                    description: 'Unique username for the user',
                    type: 'string',
                    example: 'johndoe'
                ),
                new OA\Property(
                    property: 'password',
                    description: 'User password (hashed with the configured algorithm, must satisfy the password policy). Ignored when use_ldap is true.',
                    type: 'string',
                    example: 'secure_password123'
                ),
                new OA\Property(
                    property: 'fullname',
                    description: 'Full name of the user',
                    type: 'string',
                    example: 'John Doe'
                ),
                new OA\Property(
                    property: 'email',
                    description: 'Email address of the user',
                    type: 'string',
                    example: 'johndoe@example.com'
                ),
                new OA\Property(
                    property: 'description',
                    description: 'Description or notes about the user',
                    type: 'string',
                    example: 'DNS zone manager'
                ),
                new OA\Property(
                    property: 'active',
                    description: 'Whether the user account is active',
                    type: 'boolean',
                    example: true
                ),
                new OA\Property(
                    property: 'perm_templ',
                    description: 'Permission template ID to assign to the user',
                    type: 'integer',
                    example: 1
                ),
                new OA\Property(
                    property: 'max_zones',
                    description: 'How many zones the user may own directly; null uses dns.default_max_zones_per_user. Superusers only.',
                    type: 'integer',
                    example: 10,
                    nullable: true
                ),
                new OA\Property(
                    property: 'use_ldap',
                    description: 'Whether the user should use LDAP authentication. Requires LDAP to be enabled; no local password is stored.',
                    type: 'boolean',
                    example: false
                ),
                new OA\Property(
                    property: 'groups',
                    description: 'Groups to add the user to, given as integer IDs or exact group names. Requires the user_is_ueberuser permission. Names are matched exactly, including case.',
                    type: 'array',
                    items: new OA\Items(oneOf: [
                        new OA\Schema(type: 'integer'),
                        new OA\Schema(type: 'string')
                    ]),
                    example: [3, 'dns-operators'],
                    maxItems: 50
                )
            ]
        )
    )]
    #[OA\Response(
        response: 201,
        description: 'User created successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'User created successfully'),
                new OA\Property(
                    property: 'data',
                    required: ['user_id', 'groups'],
                    properties: [
                        new OA\Property(property: 'user_id', type: 'integer', example: 123),
                        new OA\Property(
                            property: 'groups',
                            description: 'Group memberships that were actually created',
                            type: 'array',
                            items: new OA\Items(required: ['id', 'name'], properties: [
                                new OA\Property(property: 'id', type: 'integer', example: 3),
                                new OA\Property(property: 'name', type: 'string', example: 'dns-operators')
                            ], type: 'object')
                        )
                    ],
                    type: 'object'
                ),
                new OA\Property(
                    property: 'meta',
                    required: ['timestamp'],
                    properties: [
                        new OA\Property(property: 'timestamp', type: 'string', example: '2025-05-09 08:30:00')
                    ],
                    type: 'object'
                )
            ]
        )
    )]
    #[OA\Response(
        response: 400,
        description: 'Bad request - validation failed or a group reference did not resolve',
        content: new OA\JsonContent(
            required: ['success', 'data', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'meta', ref: '#/components/schemas/ApiMetadata'),
                new OA\Property(property: 'message', type: 'string', example: 'Username is required'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    #[OA\Response(
        response: 403,
        description: 'Forbidden - no permission to create users, or groups or max_zones was supplied without user_is_ueberuser',
        content: new OA\JsonContent(
            required: ['success', 'data', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'meta', ref: '#/components/schemas/ApiMetadata'),
                new OA\Property(property: 'message', type: 'string', example: 'You do not have permission to assign groups'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    #[OA\Response(
        response: 409,
        description: 'Conflict - username or email already exists',
        content: new OA\JsonContent(
            required: ['success', 'data', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'meta', ref: '#/components/schemas/ApiMetadata'),
                new OA\Property(property: 'message', type: 'string', example: 'Username already exists'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    private function createUser(): JsonResponse
    {
        try {
            $currentUserId = $this->getAuthenticatedUserId();

            // Check if user has permission to create users
            if (!$this->apiPermissionService->canCreateUser($currentUserId)) {
                return $this->returnApiError('You do not have permission to create users', 403);
            }

            $input = $this->getValidatedJsonBody();

            // A truthy scalar body reached the array-typed guards below as a TypeError.
            if ($input === null) {
                return $this->returnApiError('Invalid JSON in request body', 400);
            }

            // Resolve group references before the insert so a bad name cannot leave a
            // created-but-ungrouped user behind.
            $groups = [];
            if (array_key_exists('groups', $input)) {
                $groupGate = $this->resolveGroupReferences($currentUserId, $input['groups'], $groups);
                if ($groupGate !== null) {
                    return $groupGate;
                }
                unset($input['groups']);
            }

            $templateGate = $this->guardPermissionTemplateAssignment(
                $currentUserId,
                $input,
                $this->services()->permissionTemplateRepository()->getMinimalPermissionTemplateId('user'),
                null
            );
            if ($templateGate !== null) {
                return $templateGate;
            }

            $zoneLimit = $this->readZoneLimit($currentUserId, $input);
            if ($zoneLimit instanceof JsonResponse) {
                return $zoneLimit;
            }

            // Use the domain service to create user
            $result = UserCommandFactory::create($input);
            if (!is_array($result)) {
                $result = $this->userManagementService->createUser($result, $currentUserId);
            }

            if (!$result['success']) {
                $statusCode = RefusalStatus::ofResult($result);

                return $this->returnApiError($result['message'], $statusCode, null, [
                    'meta' => [
                        'timestamp' => date('Y-m-d H:i:s')
                    ]
                ]);
            }

            if (is_array($zoneLimit) && $zoneLimit['limit'] !== null) {
                $this->services()->zoneOwnershipLimit()->setUserLimit($currentUserId, (int)$result['user_id'], $zoneLimit['limit']);
            }

            $this->services()->auditService()->logUserAdd((string)$input['username'], (string)($input['email'] ?? ''));

            $assignedGroups = $this->assignGroups((int)$result['user_id'], $input['username'], $groups);

            return $this->returnApiResponse(
                ['user_id' => $result['user_id'], 'groups' => $assignedGroups],
                true,
                $result['message'],
                201,
                [
                    'meta' => [
                        'timestamp' => date('Y-m-d H:i:s')
                    ]
                ]
            );
        } catch (\Throwable $e) {
            return $this->handleException($e, 'UsersController::createUser', 'Failed to create user');
        }
    }

    /**
     * Update an existing user
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Put(
        path: '/v2/users/{id}',
        operationId: 'v2UpdateUser',
        description: 'Updates an existing user with the provided information. All fields are optional - only provided fields will be updated.',
        summary: 'Update an existing user',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['users']
    )]
    #[OA\Parameter(
        name: 'id',
        description: 'User ID to update',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\RequestBody(
        description: 'User information to update (all fields optional)',
        required: true,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'username',
                    description: 'New username for the user',
                    type: 'string',
                    example: 'johndoe_updated'
                ),
                new OA\Property(
                    property: 'password',
                    description: 'New password for the user (will be hashed)',
                    type: 'string',
                    example: 'new_secure_password123'
                ),
                new OA\Property(
                    property: 'fullname',
                    description: 'Updated full name of the user',
                    type: 'string',
                    example: 'John Updated Doe'
                ),
                new OA\Property(
                    property: 'email',
                    description: 'Updated email address of the user',
                    type: 'string',
                    example: 'john.updated@example.com'
                ),
                new OA\Property(
                    property: 'description',
                    description: 'Updated description or notes about the user',
                    type: 'string',
                    example: 'Senior DNS zone manager'
                ),
                new OA\Property(
                    property: 'active',
                    description: 'Whether the user account should be active. Must be explicitly included in the request even when setting to false - omitting this field leaves the current value unchanged.',
                    type: 'boolean',
                    example: true
                ),
                new OA\Property(
                    property: 'perm_templ',
                    description: 'Permission template ID to assign to the user',
                    type: 'integer',
                    example: 2
                ),
                new OA\Property(
                    property: 'max_zones',
                    description: 'How many zones the user may own directly; null uses dns.default_max_zones_per_user. Superusers only.',
                    type: 'integer',
                    example: 10,
                    nullable: true
                ),
                new OA\Property(
                    property: 'use_ldap',
                    description: 'Whether the user should use LDAP authentication. Must be explicitly included when setting to false - omitting leaves the current value unchanged.',
                    type: 'boolean',
                    example: false
                ),
                new OA\Property(
                    property: 'current_password',
                    description: 'The caller\'s current password. Required when an API key changes its own password, email or username; Basic auth and other users\' accounts do not need it.',
                    type: 'string',
                    format: 'password'
                )
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'User updated successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'User updated successfully'),
                new OA\Property(
                    property: 'data',
                    required: ['user_id'],
                    properties: [
                        new OA\Property(property: 'user_id', type: 'integer', example: 123)
                    ],
                    type: 'object'
                ),
                new OA\Property(
                    property: 'meta',
                    required: ['timestamp'],
                    properties: [
                        new OA\Property(property: 'timestamp', type: 'string', example: '2025-05-09 08:30:00')
                    ],
                    type: 'object'
                )
            ]
        )
    )]
    #[OA\Response(
        response: 400,
        description: 'Bad request - validation failed',
        content: new OA\JsonContent(
            required: ['success', 'data', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'meta', ref: '#/components/schemas/ApiMetadata'),
                new OA\Property(property: 'message', type: 'string', example: 'Invalid JSON in request body'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    #[OA\Response(
        response: 403,
        description: 'Forbidden - no permission to edit this user, max_zones was supplied without user_is_ueberuser, or current_password is missing or wrong when an API key changes its own password, email or username',
        content: new OA\JsonContent(
            required: ['success', 'data', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'meta', ref: '#/components/schemas/ApiMetadata'),
                new OA\Property(property: 'message', type: 'string', example: 'Only superusers may change zone limits'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    #[OA\Response(
        response: 404,
        description: 'Not found - user does not exist',
        content: new OA\JsonContent(
            required: ['success', 'data', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'meta', ref: '#/components/schemas/ApiMetadata'),
                new OA\Property(property: 'message', type: 'string', example: 'User not found'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    #[OA\Response(
        response: 409,
        description: 'Conflict - username or email already exists, or cannot disable last super admin',
        content: new OA\JsonContent(
            required: ['success', 'data', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'meta', ref: '#/components/schemas/ApiMetadata'),
                new OA\Property(property: 'message', type: 'string', example: 'Cannot disable the last remaining super admin user. At least one active super admin must exist in the system.'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    private function updateUser(): JsonResponse
    {
        try {
            $currentUserId = $this->getAuthenticatedUserId();
            $targetUserId = (int)$this->pathParameters['id'];

            // Check if user has permission to edit this user
            if (!$this->apiPermissionService->canEditUser($currentUserId, $targetUserId)) {
                return $this->returnApiError('You do not have permission to edit this user', 403);
            }

            $input = $this->getValidatedJsonBody();

            if ($input === null) {
                return $this->returnApiError('Invalid JSON in request body', 400);
            }

            // Setting another user's password requires user_passwd_edit_others,
            // matching the web flow; without it the password field is not writable.
            if (
                UserCommandFactory::passwordGiven($input)
                && !$this->apiPermissionService->canEditUserPassword($currentUserId, $targetUserId)
            ) {
                return $this->returnApiError('You do not have permission to change this user\'s password', 403);
            }

            // Update path passes null so an omitted perm_templ stays omitted (the
            // existing template persists). Only the create path injects a safe
            // default to replace the repository's historical fallback to id 1.
            $templateGate = $this->guardPermissionTemplateAssignment($currentUserId, $input, null, $targetUserId);
            if ($templateGate !== null) {
                return $templateGate;
            }

            // Auth-critical fields are not self-service on self-edit (#1327)
            $currentUser = $this->userRepository->getUserById($targetUserId);
            if ($currentUser !== null) {
                $selfEditGate = SelfEditFieldGuard::apply(
                    $this->apiPermissionService->permissions(),
                    $currentUserId,
                    $targetUserId,
                    $currentUser,
                    $input
                );
                if ($selfEditGate !== null) {
                    return $this->returnApiError($selfEditGate, 403);
                }
            }

            // Repointing sign-in needs the same right as setting the password, as on the web form.
            if (
                $currentUser !== null
                && array_key_exists('use_ldap', $input)
                && is_bool($useLdap = filter_var($input['use_ldap'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE))
                && (int)$useLdap !== (int)($currentUser['use_ldap'] ?? 0)
                && !$this->apiPermissionService->canEditUserPassword($currentUserId, $targetUserId)
            ) {
                return $this->returnApiError('You do not have permission to change this user\'s sign-in method', 403);
            }

            // A new username or email is a way into the account, so it needs the same right
            if (
                $currentUser !== null
                && SelfEditFieldGuard::changesSignInIdentity($currentUser, $input)
                && !$this->apiPermissionService->canEditUserPassword($currentUserId, $targetUserId)
            ) {
                return $this->returnApiError('You do not have permission to change this user\'s sign-in method', 403);
            }

            if ($currentUser !== null && ($proofGate = $this->requireOwnCredentialProof($currentUserId, $targetUserId, $currentUser, $input)) !== null) {
                return $proofGate;
            }

            $zoneLimit = $this->readZoneLimit($currentUserId, $input);
            if ($zoneLimit instanceof JsonResponse) {
                return $zoneLimit;
            }

            // Use the domain service to update user
            $result = UserCommandFactory::update($input);
            if (!is_array($result)) {
                $result = $this->userManagementService->updateUser($targetUserId, $result, $currentUserId);
            }

            if (!$result['success']) {
                $statusCode = RefusalStatus::ofResult($result);

                return $this->returnApiError($result['message'], $statusCode, null, [
                    'meta' => [
                        'timestamp' => date('Y-m-d H:i:s')
                    ]
                ]);
            }

            if (is_array($zoneLimit)) {
                $this->services()->zoneOwnershipLimit()->setUserLimit($currentUserId, $targetUserId, $zoneLimit['limit']);
            }

            $this->auditUserEdit($targetUserId, $currentUser, $input);
            if (!empty($result['mfa_reset'])) {
                $this->services()->auditService()->logMfaResetByEmailChange((string)($currentUser['username'] ?? "ID: $targetUserId"));
            }

            return $this->returnApiResponse(
                ['user_id' => $result['user_id']],
                true,
                $result['message'],
                200,
                [
                    'meta' => [
                        'timestamp' => date('Y-m-d H:i:s')
                    ]
                ]
            );
        } catch (\Throwable $e) {
            return $this->handleException($e, 'UsersController::updateUser', 'Failed to update user');
        }
    }

    /**
     * Delete a user
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Delete(
        path: '/v2/users/{id}',
        operationId: 'v2DeleteUser',
        description: 'Delete a user from the system. Prevents deletion of the last remaining super admin to avoid system lockout. If user owns zones, you must specify transfer_to_user_id to transfer zones to another user.',
        summary: 'Delete a user',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['users']
    )]
    #[OA\Parameter(
        name: 'id',
        description: 'User ID to delete',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\RequestBody(
        description: 'Zone transfer options (required if user owns zones)',
        required: false,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'transfer_to_user_id',
                    description: 'User ID to transfer zones to (required if user owns zones). The caller needs zone_meta_edit rights on every zone being transferred.',
                    type: 'integer',
                    example: 2
                )
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'User deleted successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'meta', ref: '#/components/schemas/ApiMetadata'),
                new OA\Property(property: 'message', type: 'string', example: 'User deleted successfully. 3 zones transferred'),
                new OA\Property(property: 'data', required: ['zones_affected'], properties: [
                    new OA\Property(property: 'zones_affected', type: 'integer', example: 3)
                ], type: 'object')
            ]
        )
    )]
    #[OA\Response(
        response: 404,
        description: 'Not found - user to delete or transfer target user does not exist',
        content: new OA\JsonContent(
            required: ['success', 'data', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'meta', ref: '#/components/schemas/ApiMetadata'),
                new OA\Property(property: 'data', type: 'object', nullable: true, enum: [null]),
                new OA\Property(property: 'message', type: 'string', example: 'User not found')
            ]
        )
    )]
    #[OA\Response(
        response: 400,
        description: 'Bad request - user owns zones and no transfer target was provided',
        content: new OA\JsonContent(
            required: ['success', 'data', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'meta', ref: '#/components/schemas/ApiMetadata'),
                new OA\Property(property: 'data', type: 'object', nullable: true, enum: [null]),
                new OA\Property(property: 'message', type: 'string', example: 'User owns zones. Please specify transfer_to_user_id to transfer zones to another user.')
            ]
        )
    )]
    #[OA\Response(
        response: 403,
        description: 'Forbidden - caller may not delete this user or may not reassign one of their zones',
        content: new OA\JsonContent(
            required: ['success', 'data', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'meta', ref: '#/components/schemas/ApiMetadata'),
                new OA\Property(property: 'data', type: 'object', nullable: true, enum: [null]),
                new OA\Property(property: 'message', type: 'string', example: 'You do not have permission to reassign zone 12')
            ]
        )
    )]
    #[OA\Response(
        response: 409,
        description: 'Conflict - cannot delete the last remaining super admin',
        content: new OA\JsonContent(
            required: ['success', 'data', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'meta', ref: '#/components/schemas/ApiMetadata'),
                new OA\Property(property: 'data', type: 'object', nullable: true, enum: [null]),
                new OA\Property(property: 'message', type: 'string', example: 'Cannot delete the last remaining super admin user. At least one super admin must exist in the system.')
            ]
        )
    )]
    private function deleteUser(): JsonResponse
    {
        try {
            $currentUserId = $this->getAuthenticatedUserId();
            $targetUserId = (int)$this->pathParameters['id'];

            // Check if user has permission to delete this user
            if (!$this->apiPermissionService->canDeleteUser($currentUserId, $targetUserId)) {
                return $this->returnApiError('You do not have permission to delete this user', 403);
            }

            // Get request body for zone transfer options (the body is optional here)
            $requestBody = $this->getValidatedJsonBody() ?? [];
            $transferToUserId = null;
            if (isset($requestBody['transfer_to_user_id'])) {
                $transferToUserId = $this->inputInt($requestBody, 'transfer_to_user_id');
                if ($transferToUserId === null) {
                    return $this->returnApiError('transfer_to_user_id must be a numeric ID', 400);
                }
            }

            $targetUsername = (string)($this->userRepository->getUserById($targetUserId)['username'] ?? "ID: $targetUserId");

            // Use the domain service to delete the user
            $result = $this->userManagementService->deleteUser($targetUserId, $transferToUserId, $currentUserId);

            if (!$result['success']) {
                $statusCode = RefusalStatus::ofResult($result);
                return $this->returnApiError($result['message'], $statusCode);
            }

            $this->services()->auditService()->logUserDelete($targetUsername);

            return $this->returnApiResponse(
                [
                    'zones_affected' => $result['zones_affected'] ?? 0
                ],
                true,
                $result['message'],
                200,
                [
                    'meta' => [
                        'timestamp' => date('Y-m-d H:i:s')
                    ]
                ]
            );
        } catch (\Throwable $e) {
            return $this->handleException($e, 'UsersController::deleteUser', 'Failed to delete user');
        }
    }

    /**
     * Assign permission template to user
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Patch(
        path: '/v2/users/{id}',
        operationId: 'v2AssignPermissionTemplate',
        description: 'Assigns a permission template to a specific user',
        summary: 'Assign permission template to user',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['users']
    )]
    #[OA\Parameter(
        name: 'id',
        description: 'User ID',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\RequestBody(
        description: 'Permission template assignment data',
        required: true,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'perm_templ',
                    description: 'Permission template ID to assign to the user',
                    type: 'integer',
                    example: 2
                )
            ]
        )
    )]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(
        response: 200,
        description: 'Permission template assigned successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Permission template assigned successfully'),
                new OA\Property(
                    property: 'data',
                    required: ['user_id', 'perm_templ'],
                    properties: [
                        new OA\Property(property: 'user_id', type: 'integer', example: 123),
                        new OA\Property(property: 'perm_templ', type: 'integer', example: 2)
                    ]
                )
            ]
        )
    )]
    #[OA\Response(
        response: 404,
        description: 'User not found',
        content: new OA\JsonContent(
            required: ['success', 'data', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'data', type: 'object', nullable: true, enum: [null]),
                new OA\Property(property: 'message', type: 'string', example: 'User not found')
            ]
        )
    )]
    #[OA\Response(
        response: 400,
        description: 'Bad request - invalid permission template ID',
        content: new OA\JsonContent(
            required: ['success', 'data', 'message'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'data', type: 'object', nullable: true, enum: [null]),
                new OA\Property(property: 'message', type: 'string', example: 'Invalid permission template ID')
            ]
        )
    )]
    private function assignPermissionTemplate(): JsonResponse
    {
        try {
            $currentUserId = $this->getAuthenticatedUserId();
            $targetUserId = (int)$this->pathParameters['id'];

            // Authorize against the target user, not just the generic capability, so a
            // delegated admin cannot retemplate a ueberuser account (matches updateUser).
            if (!$this->apiPermissionService->canEditUser($currentUserId, $targetUserId)) {
                return $this->returnApiError('You do not have permission to edit this user', 403);
            }

            // Check if user has permission to edit permission templates
            if (!$this->apiPermissionService->canEditPermissionTemplates($currentUserId)) {
                return $this->returnApiError('You do not have permission to edit permission templates', 403);
            }

            $input = $this->getValidatedJsonBody() ?? [];

            if (!isset($input['perm_templ'])) {
                return $this->returnApiError('Missing required field: perm_templ', 400);
            }

            $permTemplId = $this->inputInt($input, 'perm_templ', 0);
            if ($permTemplId === null) {
                return $this->returnApiError('perm_templ must be a numeric ID', 400);
            }

            // canEditPermissionTemplates() alone would let a delegated template
            // manager put their own account on the Administrator template.
            $templateGate = $this->guardPermissionTemplateAssignment(
                $currentUserId,
                $input,
                null,
                $targetUserId
            );
            if ($templateGate !== null) {
                return $templateGate;
            }

            $stored = $this->userRepository->getUserById($targetUserId);

            // Use the domain service to assign permission template
            $result = $this->userManagementService->assignPermissionTemplate($targetUserId, $permTemplId);

            if (!$result['success']) {
                $statusCode = RefusalStatus::ofResult($result);
                return $this->returnApiError($result['message'], $statusCode);
            }

            if ($stored !== null) {
                $this->services()->auditService()->logPermTemplateChange((string)$stored['username'], (int)($stored['perm_templ'] ?? 0), $permTemplId);
            }

            return $this->returnApiResponse(
                [
                    'user_id' => $targetUserId,
                    'perm_templ' => $permTemplId
                ],
                true,
                'Permission template assigned successfully',
                200,
                [
                    'meta' => [
                        'timestamp' => date('Y-m-d H:i:s')
                    ]
                ]
            );
        } catch (\Throwable $e) {
            return $this->handleException($e, 'UsersController::assignPermissionTemplate', 'Failed to assign permission template');
        }
    }

    /**
     * An API key holder changing their own password, email, username or sign-in method must prove the
     * current password, as the web form does. Basic auth already carried it.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $input
     */
    private function requireOwnCredentialProof(int $callerId, int $targetUserId, array $stored, array $input): ?JsonResponse
    {
        if ($callerId !== $targetUserId || !$this->authenticatedByApiKey()) {
            return null;
        }

        $identityChange = SelfEditFieldGuard::changesSignInIdentity($stored, $input);
        $method = AuthMethod::fromDb($stored['auth_method'] ?? null);
        $methodChange = $this->changesSignInMethod($method, $input);
        if (($identityChange && ($method === AuthMethod::LDAP || $method === AuthMethod::REMOTE_USER)) || ($methodChange && !$method->allowsLocalPassword())) {
            return $this->returnApiError('Authentication settings can only be changed by an administrator', 403);
        }
        if (!$method->allowsLocalPassword()) {
            return null;
        }

        if (!$identityChange && !$methodChange && !UserCommandFactory::passwordGiven($input)) {
            return null;
        }

        $current = $input['current_password'] ?? null;
        if (!is_string($current) || $current === '') {
            return $this->returnApiError('current_password is required to change your own password, email or username', 403);
        }

        [$confirmed, $message] = $this->passwordChangeService()->confirmPasswordOfUser($callerId, $current);

        return $confirmed ? null : $this->returnApiError($message, 403);
    }

    /**
     * Whether the request moves the account to another sign-in method, judged by the
     * same rule the service applies (use_ldap only: the API takes no use_remote_user). An unparseable use_ldap counts as a change.
     *
     * @param array<string, mixed> $input
     */
    private function changesSignInMethod(AuthMethod $stored, array $input): bool
    {
        if (!array_key_exists('use_ldap', $input)) {
            return false;
        }

        $useLdap = filter_var($input['use_ldap'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($useLdap === null) {
            return true;
        }

        $after = (new UpdateUserCommand(useLdap: $useLdap))->authMethodAfter($stored);

        return $after !== null && $after !== $stored;
    }

    private function passwordChangeService(): PasswordChangeService
    {
        return $this->passwordChangeService ??= new PasswordChangeService(
            $this->services()->userRepository(),
            UserAuthenticationService::fromConfig($this->config),
            $this->getUserContextService(),
            $this->services()->loginAttemptService(),
            $this->services()->clientContext()->ip
        );
    }

    /**
     * @param array<string, mixed>|null $stored The user row as it was before the update
     * @param array<string, mixed> $input
     */
    private function auditUserEdit(int $userId, ?array $stored, array $input): void
    {
        $after = $this->userRepository->getUserById($userId) ?? $stored ?? [];
        $authType = (string)($after['auth_method'] ?? '');
        if ($authType === '') {
            $authType = !empty($after['use_ldap']) ? 'ldap' : 'sql';
        }
        $username = (string)($after['username'] ?? $input['username'] ?? "ID: $userId");
        $permTempl = (int)($after['perm_templ'] ?? 0);

        $audit = $this->services()->auditService();
        $audit->logUserEdit($username, $permTempl, $authType);
        if ($stored !== null && (int)($stored['perm_templ'] ?? 0) !== $permTempl) {
            $audit->logPermTemplateChange($username, (int)$stored['perm_templ'], $permTempl);
        }
    }

    /**
     * Resolve the submitted group references, or return the response that rejects them
     *
     * @param mixed $submitted Raw value of the request body's groups key
     * @param UserGroup[] $groups Resolved groups, keyed by group ID
     */
    private function resolveGroupReferences(int $currentUserId, mixed $submitted, array &$groups): ?JsonResponse
    {
        // Group membership carries permissions through user_groups.perm_templ, and the
        // caller sets the new account's password. canCreateUser() is satisfied by plain
        // user_add_new, so assigning groups needs the gate every other group write uses.
        if (!$this->apiPermissionService->userHasPermission($currentUserId, Permission::PERM_USER_IS_UEBERUSER)) {
            return $this->returnApiError('You do not have permission to assign groups', 403);
        }

        $result = (new GroupReferenceResolver($this->groupRepository))
            ->resolve($submitted, self::MAX_GROUPS_PER_REQUEST);

        if (!$result['success']) {
            return $this->returnApiError($result['message'], RefusalStatus::ofResult($result));
        }

        $groups = $result['groups'];

        return null;
    }

    /**
     * Add the new user to the resolved groups and report what actually took effect
     *
     * @param UserGroup[] $groups
     * @return list<array{id: int, name: string}>
     */
    private function assignGroups(int $userId, string $username, array $groups): array
    {
        $assigned = [];

        foreach ($groups as $group) {
            $groupId = (int)$group->getId();

            try {
                $this->membershipService->addUserToGroup($groupId, $userId);
            } catch (\Throwable $e) {
                // The user row is already committed, so report the partial result rather
                // than failing the whole request. The response lists what actually stuck.
                $this->logger->error('[API Error] UsersController::assignGroups - {class}: {message}', [
                    'class' => get_class($e),
                    'message' => $e->getMessage(),
                ]);
                continue;
            }

            $assigned[] = ['id' => $groupId, 'name' => $group->getName()];

            $this->services()->auditService()->logApiGroupMemberAdd($groupId, $group->getName(), $username);
        }

        return $assigned;
    }


    /**
     * Reads max_zones when the body has it: null when absent, the parsed limit, or the refusal.
     * Only superusers may send it, so a delegated administrator cannot lift a limit.
     *
     * @return array{valid: bool, limit: ?int}|JsonResponse|null
     */
    private function readZoneLimit(int $currentUserId, array $input): array|JsonResponse|null
    {
        if (!array_key_exists('max_zones', $input)) {
            return null;
        }
        if (!$this->services()->zoneOwnershipLimit()->maySetLimits($currentUserId)) {
            return $this->returnApiError('Only superusers may change zone limits', RefusalStatus::of(Refusal::FORBIDDEN));
        }
        $zoneLimit = ZoneLimitInput::fromJson($input['max_zones']);
        if (!$zoneLimit['valid']) {
            return $this->returnApiError('max_zones must be null or a whole number from 0 to ' . ZoneOwnershipLimit::MAX_LIMIT, RefusalStatus::of(Refusal::INVALID_INPUT));
        }

        return $zoneLimit;
    }
    private function guardPermissionTemplateAssignment(int $currentUserId, array &$input, ?int $defaultUserTemplateId, ?int $targetUserId): ?JsonResponse
    {
        $error = PermissionTemplateAssignmentGuard::apply(
            $this->apiPermissionService->permissions(),
            $defaultUserTemplateId,
            $currentUserId,
            $input,
            $targetUserId
        );

        return $error === null ? null : $this->returnApiError($error, 403);
    }
}
