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
 * RESTful API controller for user operations
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller\Api\V2;

use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Service\GroupMembershipService;
use Poweradmin\Application\Service\LoginAttemptService;
use Poweradmin\Application\Service\PasswordChangeService;
use Poweradmin\Application\Service\PasswordPolicyService;
use Poweradmin\Application\Service\UserAuthenticationService;
use Poweradmin\Domain\Enum\AuthMethod;
use Poweradmin\Domain\Model\Pagination;
use Poweradmin\Domain\Model\UserGroup;
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\GroupReferenceResolver;
use Poweradmin\Domain\Service\PermissionService;
use Poweradmin\Domain\Service\PermissionTemplateAssignmentGuard;
use Poweradmin\Domain\Service\SelfEditFieldGuard;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\Service\UserManagementService;
use Poweradmin\Domain\Repository\UserGroupRepositoryInterface;
use Poweradmin\Domain\Repository\UserRepository;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;

#[OA\OpenApi(
    info: new OA\Info(
        version: '2.0.0',
        description: 'RESTful API for Poweradmin DNS Management (v2 - with wrapped responses)',
        title: 'Poweradmin API v2'
    ),
    servers: [
        new OA\Server(url: '/api', description: 'API Server')
    ]
)]
#[OA\SecurityScheme(
    securityScheme: 'bearerAuth',
    type: 'http',
    bearerFormat: 'API Key',
    scheme: 'bearer'
)]
#[OA\SecurityScheme(
    securityScheme: 'apiKeyHeader',
    type: 'apiKey',
    name: 'X-API-Key',
    in: 'header'
)]

class UsersController extends PublicApiController
{
    protected function acceptsZoneRestrictedKey(): bool
    {
        return false;
    }

    /** Guards against a single request fanning out into thousands of membership queries. */
    private const MAX_GROUPS_PER_REQUEST = 50;

    private UserManagementService $userManagementService;
    private ApiPermissionService $apiPermissionService;
    private UserRepository $userRepository;
    private UserGroupRepositoryInterface $groupRepository;
    private GroupMembershipService $membershipService;
    private LegacyLogger $auditLogger;
    private IpAddressRetriever $ipAddressRetriever;
    private ?PasswordChangeService $passwordChangeService = null;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $this->userRepository = $this->createUserRepository();
        $this->groupRepository = $this->createUserGroupRepository();
        $permissionService = new PermissionService($this->userRepository);
        $this->userManagementService = new UserManagementService(
            $this->userRepository,
            $permissionService,
            $this->groupRepository,
            (bool)$this->config->get('security', 'protect_last_admin_on_edit', false),
            new UserAuthenticationService(
                $this->config->get('security', 'password_encryption', 'bcrypt'),
                $this->config->get('security', 'password_cost', 12)
            ),
            new PasswordPolicyService($this->config),
            (bool)$this->config->get('ldap', 'enabled', false)
        );
        $this->membershipService = new GroupMembershipService(
            $this->createUserGroupMemberRepository(),
            $this->groupRepository
        );
        $this->apiPermissionService = new ApiPermissionService($this->db);
        $this->auditLogger = new LegacyLogger($this->db);
        $this->ipAddressRetriever = new IpAddressRetriever($_SERVER);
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
            default => $this->returnApiError('Method not allowed', 405),
        };

        $response->send();
        exit;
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
    #[OA\Response(
        response: 200,
        description: 'User information retrieved successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'User information retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    properties: [
                        new OA\Property(
                            property: 'user',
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
                                new OA\Property(
                                    property: 'groups',
                                    type: 'array',
                                    items: new OA\Items(properties: [
                                        new OA\Property(property: 'id', type: 'integer', example: 3),
                                        new OA\Property(property: 'name', type: 'string', example: 'dns-operators')
                                    ], type: 'object')
                                ),
                                new OA\Property(property: 'created_at', type: 'string', example: '2025-01-01 12:00:00'),
                                new OA\Property(property: 'updated_at', type: 'string', example: '2025-01-02 14:30:00')
                            ],
                            type: 'object'
                        )
                    ],
                    type: 'object'
                ),
                new OA\Property(
                    property: 'meta',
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
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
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
        schema: new OA\Schema(type: 'integer', default: 1)
    )]
    #[OA\Parameter(
        name: 'per_page',
        description: 'Number of users per page (optional, omit or set to 0 to return all users)',
        in: 'query',
        schema: new OA\Schema(type: 'integer', default: 0)
    )]
    #[OA\Parameter(
        name: 'username',
        description: 'Filter by username (optional)',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Parameter(
        name: 'email',
        description: 'Filter by email (optional)',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(
        response: 200,
        description: 'Users retrieved successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Users retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    type: 'object',
                    properties: [
                        new OA\Property(
                            property: 'users',
                            type: 'array',
                            items: new OA\Items(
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
                                    new OA\Property(
                                        property: 'groups',
                                        type: 'array',
                                        items: new OA\Items(properties: [
                                            new OA\Property(property: 'id', type: 'integer', example: 3),
                                            new OA\Property(property: 'name', type: 'string', example: 'dns-operators')
                                        ], type: 'object')
                                    )
                                ],
                                type: 'object'
                            )
                        )
                    ]
                ),
                new OA\Property(
                    property: 'pagination',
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
            $username = $this->request->query->get('username');
            $email = $this->request->query->get('email');

            // Handle filtering
            if ($username || $email) {
                $users = [];

                if ($username) {
                    $user = $this->userManagementService->getUserByUsername($username);
                    if ($user) {
                        $users[] = $user;
                    }
                } elseif ($email) {
                    $user = $this->userManagementService->getUserByEmail($email);
                    if ($user) {
                        $users[] = $user;
                    }
                }

                return $this->returnApiResponse(['users' => $users], true, 'Users retrieved successfully', 200);
            }

            // Get pagination parameters (defaults to returning all users)
            $perPage = (int)$this->request->query->get('per_page', 0);

            // If per_page is 0 or not specified, return all users
            if ($perPage === 0) {
                // Get all users without pagination
                $pagination = new Pagination(0, PHP_INT_MAX, 1);
                $result = $this->userManagementService->getUsersList($pagination);
                $users = $result['data'];

                $responseData = [
                    'meta' => [
                        'timestamp' => date('Y-m-d H:i:s')
                    ]
                ];

                return $this->returnApiResponse(['users' => $users], true, 'Users retrieved successfully', 200, $responseData);
            } else {
                // Use pagination
                $page = max(1, (int)$this->request->query->get('page', 1));
                $perPage = min(10000, max(1, $perPage)); // Allow up to 10k per page

                // Create pagination object
                $pagination = new Pagination(0, $perPage, $page);

                // Use the domain service to get users list
                $result = $this->userManagementService->getUsersList($pagination);
                $users = $result['data'];
                $totalCount = $result['total_count'];

                $responseData = [
                    'pagination' => [
                        'current_page' => $page,
                        'per_page' => $perPage,
                        'total' => $totalCount,
                        'last_page' => (int)ceil($totalCount / $perPage)
                    ],
                    'meta' => [
                        'timestamp' => date('Y-m-d H:i:s')
                    ]
                ];

                return $this->returnApiResponse(['users' => $users], true, 'Users retrieved successfully', 200, $responseData);
            }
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
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'User created successfully'),
                new OA\Property(
                    property: 'data',
                    properties: [
                        new OA\Property(property: 'user_id', type: 'integer', example: 123),
                        new OA\Property(
                            property: 'groups',
                            description: 'Group memberships that were actually created',
                            type: 'array',
                            items: new OA\Items(properties: [
                                new OA\Property(property: 'id', type: 'integer', example: 3),
                                new OA\Property(property: 'name', type: 'string', example: 'dns-operators')
                            ], type: 'object')
                        )
                    ],
                    type: 'object'
                ),
                new OA\Property(
                    property: 'meta',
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
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'Username is required'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    #[OA\Response(
        response: 403,
        description: 'Forbidden - no permission to create users, or groups was supplied without user_is_ueberuser',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'You do not have permission to assign groups'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    #[OA\Response(
        response: 409,
        description: 'Conflict - username or email already exists',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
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

            $input = json_decode($this->request->getContent(), true);

            // A truthy scalar body reached the array-typed guards below as a TypeError.
            if (!is_array($input) || $input === []) {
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
                $this->createPermissionTemplateRepository()->getMinimalPermissionTemplateId('user'),
                null
            );
            if ($templateGate !== null) {
                return $templateGate;
            }

            // Use the domain service to create user
            $result = $this->userManagementService->createUser($input);

            if (!$result['success']) {
                $statusCode = $result['status'] ?? 400;

                return $this->returnApiError($result['message'], $statusCode, null, [
                    'meta' => [
                        'timestamp' => date('Y-m-d H:i:s')
                    ]
                ]);
            }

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
                    property: 'use_ldap',
                    description: 'Whether the user should use LDAP authentication. Must be explicitly included when setting to false - omitting leaves the current value unchanged.',
                    type: 'boolean',
                    example: false
                ),
                new OA\Property(
                    property: 'current_password',
                    description: 'The caller\'s current password. Required when an API key changes its own password, email, username or sign-in method (use_ldap); Basic auth and other users\' accounts do not need it.',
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
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'User updated successfully'),
                new OA\Property(
                    property: 'data',
                    properties: [
                        new OA\Property(property: 'user_id', type: 'integer', example: 123)
                    ],
                    type: 'object'
                ),
                new OA\Property(
                    property: 'meta',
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
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'Invalid JSON in request body'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    #[OA\Response(
        response: 403,
        description: 'Forbidden - no permission to edit this user, or current_password is missing or wrong when an API key changes its own password, email, username or sign-in method',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'current_password is required to change your own password, email or username'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    #[OA\Response(
        response: 404,
        description: 'Not found - user does not exist',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'User not found'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    #[OA\Response(
        response: 409,
        description: 'Conflict - username or email already exists, or cannot disable last super admin',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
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

            $input = json_decode($this->request->getContent(), true);

            if (!$input) {
                return $this->returnApiError('Invalid JSON in request body', 400);
            }

            // Setting another user's password requires user_passwd_edit_others,
            // matching the web flow; without it the password field is not writable.
            if (
                UserManagementService::passwordGiven($input)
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
                    $this->apiPermissionService,
                    $currentUserId,
                    $targetUserId,
                    $currentUser,
                    $input
                );
                if ($selfEditGate !== null) {
                    return $this->returnApiError($selfEditGate, 403);
                }
            }

            if ($currentUser !== null && ($proofGate = $this->requireOwnCredentialProof($currentUserId, $targetUserId, $currentUser, $input)) !== null) {
                return $proofGate;
            }

            // Use the domain service to update user
            $result = $this->userManagementService->updateUser($targetUserId, $input);

            if (!$result['success']) {
                $statusCode = $result['status'] ?? 400;

                return $this->returnApiError($result['message'], $statusCode, null, [
                    'meta' => [
                        'timestamp' => date('Y-m-d H:i:s')
                    ]
                ]);
            }

            if ($currentUser !== null && $targetUserId !== $currentUserId) {
                // Compare with the stored value: the update may leave an IdP-managed address alone
                UserManager::resetEmailMfaAfterForeignEmailChange(
                    $this->db,
                    $targetUserId,
                    $currentUser['email'] ?? null,
                    (string)($this->userRepository->getUserById($targetUserId)['email'] ?? ''),
                    $this->getAuthenticatedUsername()
                );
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
        $methodChange = $this->changesSignInMethod($method, $stored, $input);
        if (($identityChange && $method === AuthMethod::LDAP) || ($methodChange && !$method->allowsLocalPassword())) {
            return $this->returnApiError('Authentication settings can only be changed by an administrator', 403);
        }
        if (!$method->allowsLocalPassword()) {
            return null;
        }

        if (!$identityChange && !$methodChange && !UserManagementService::passwordGiven($input)) {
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
     * Whether the request moves the account to another sign-in method, judged by the rule
     * the repository applies to use_ldap. An unparseable use_ldap counts as a change.
     *
     * @param array<string, mixed> $storedRow
     * @param array<string, mixed> $input
     */
    private function changesSignInMethod(AuthMethod $stored, array $storedRow, array $input): bool
    {
        if (!array_key_exists('use_ldap', $input)) {
            return false;
        }

        $useLdap = filter_var($input['use_ldap'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($useLdap === null) {
            return true;
        }

        return AuthMethod::resolve($useLdap, $stored->value) !== $stored || (int)$useLdap !== (int)($storedRow['use_ldap'] ?? 0);
    }

    private function passwordChangeService(): PasswordChangeService
    {
        return $this->passwordChangeService ??= new PasswordChangeService(
            $this->userRepository,
            new UserAuthenticationService(
                $this->config->get('security', 'password_encryption', 'bcrypt'),
                $this->config->get('security', 'password_cost', 12)
            ),
            new UserContextService(),
            new LoginAttemptService($this->db, $this->config),
            $this->ipAddressRetriever->getClientIp() ?: '0.0.0.0'
        );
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
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'User deleted successfully. 3 zones transferred'),
                new OA\Property(property: 'data', properties: [
                    new OA\Property(property: 'zones_affected', type: 'integer', example: 3)
                ], type: 'object')
            ]
        )
    )]
    #[OA\Response(
        response: 404,
        description: 'Not found - user to delete or transfer target user does not exist',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'User not found')
            ]
        )
    )]
    #[OA\Response(
        response: 400,
        description: 'Bad request - user owns zones and no transfer target was provided',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'User owns zones. Please specify transfer_to_user_id to transfer zones to another user.')
            ]
        )
    )]
    #[OA\Response(
        response: 403,
        description: 'Forbidden - caller may not delete this user or may not reassign one of their zones',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'You do not have permission to reassign zone 12')
            ]
        )
    )]
    #[OA\Response(
        response: 409,
        description: 'Conflict - cannot delete the last remaining super admin',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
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

            // Get request body for zone transfer options
            $requestBody = json_decode($this->request->getContent(), true);
            if (!is_array($requestBody)) {
                $requestBody = [];
            }
            $transferToUserId = null;
            if (isset($requestBody['transfer_to_user_id'])) {
                // An array or boolean must not be cast into user 1
                $transferToUserId = $this->inputInt($requestBody, 'transfer_to_user_id');
                if ($transferToUserId === null || $transferToUserId <= 0) {
                    return $this->returnApiError('transfer_to_user_id must be a numeric ID', 400);
                }
            }

            // Use the domain service to delete the user
            $result = $this->userManagementService->deleteUser($targetUserId, $transferToUserId, $currentUserId);

            if (!$result['success']) {
                $statusCode = $result['status'] ?? 400;
                return $this->returnApiError($result['message'], $statusCode);
            }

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
    #[OA\Response(
        response: 200,
        description: 'Permission template assigned successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Permission template assigned successfully'),
                new OA\Property(
                    property: 'data',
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
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'User not found')
            ]
        )
    )]
    #[OA\Response(
        response: 400,
        description: 'Bad request - invalid permission template ID',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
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

            $input = json_decode($this->request->getContent(), true);

            if (!$input || !isset($input['perm_templ'])) {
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

            // Use the domain service to assign permission template
            $result = $this->userManagementService->assignPermissionTemplate($targetUserId, $permTemplId);

            if (!$result['success']) {
                $statusCode = $result['status'] ?? 400;
                return $this->returnApiError($result['message'], $statusCode);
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
            return $this->returnApiError('Failed to assign permission template: ' . $e->getMessage(), 500);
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
        if (!$this->apiPermissionService->userHasPermission($currentUserId, 'user_is_ueberuser')) {
            return $this->returnApiError('You do not have permission to assign groups', 403);
        }

        $result = (new GroupReferenceResolver($this->groupRepository))
            ->resolve($submitted, self::MAX_GROUPS_PER_REQUEST);

        if (!$result['success']) {
            return $this->returnApiError($result['message'], $result['status'] ?? 400);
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

            $this->auditLogger->logGroupInfo(sprintf(
                'client_ip:%s user:%s operation:api_add_members group:%s group_id:%d count:1 members:%s',
                $this->ipAddressRetriever->getClientIp(),
                $this->getAuthenticatedUsername(),
                str_replace(' ', '_', $group->getName()),
                $groupId,
                $username
            ), $groupId);
        }

        return $assigned;
    }

    private function guardPermissionTemplateAssignment(int $currentUserId, array &$input, ?int $defaultUserTemplateId, ?int $targetUserId): ?JsonResponse
    {
        $error = PermissionTemplateAssignmentGuard::apply(
            $this->apiPermissionService,
            $defaultUserTemplateId,
            $currentUserId,
            $input,
            $targetUserId
        );

        return $error === null ? null : $this->returnApiError($error, 403);
    }
}
