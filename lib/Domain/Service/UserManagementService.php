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

namespace Poweradmin\Domain\Service;

use Exception;
use Poweradmin\Application\Service\PasswordPolicyService;
use Poweradmin\Application\Service\UserAuthenticationService;
use Poweradmin\Domain\Repository\UserGroupRepositoryInterface;
use Poweradmin\Domain\Repository\UserRepository;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use Poweradmin\Domain\Model\Pagination;
use Poweradmin\Domain\Enum\AuthMethod;

/**
 * Domain service for user management operations
 *
 * This service encapsulates business logic related to user operations
 * and coordinates between repositories and other domain services.
 */
class UserManagementService
{
    private UserRepository $userRepository;
    private PermissionService $permissionService;
    private UserProfileAssembler $profileAssembler;
    private bool $protectLastAdminOnEdit;
    private UserAuthenticationService $authService;
    private ?PasswordPolicyService $passwordPolicy;
    private bool $ldapEnabled;

    /**
     * @param UserAuthenticationService|null $authService Hashes passwords; defaults to bcrypt
     * @param PasswordPolicyService|null $passwordPolicy Checked on every new password when given
     * @param bool $ldapEnabled Whether use_ldap accounts may be created
     */
    public function __construct(
        UserRepository $userRepository,
        PermissionService $permissionService,
        UserGroupRepositoryInterface $groupRepository,
        bool $protectLastAdminOnEdit = false,
        ?UserAuthenticationService $authService = null,
        ?PasswordPolicyService $passwordPolicy = null,
        bool $ldapEnabled = false
    ) {
        $this->userRepository = $userRepository;
        $this->permissionService = $permissionService;
        $this->protectLastAdminOnEdit = $protectLastAdminOnEdit;
        $this->authService = $authService ?? new UserAuthenticationService();
        $this->passwordPolicy = $passwordPolicy;
        $this->ldapEnabled = $ldapEnabled;
        $this->profileAssembler = new UserProfileAssembler($permissionService, $groupRepository);
    }

    /**
     * Get a user by ID with complete information including permissions
     *
     * @param int $userId User ID
     * @return array|null User data with permissions or null if not found
     */
    public function getUserById(int $userId): ?array
    {
        $user = $this->userRepository->getUserById($userId);

        return $user ? $this->profileAssembler->assembleDetail($user) : null;
    }

    /**
     * Get paginated list of users with their details and permissions
     *
     * @param Pagination $pagination Pagination parameters
     * @return array Array with 'data' and 'total_count' keys
     */
    public function getUsersList(Pagination $pagination): array
    {
        $users = $this->userRepository->getUsersList(
            $pagination->getOffset(),
            $pagination->getLimit()
        );

        return [
            'data' => $this->profileAssembler->assembleList($users),
            'total_count' => $this->userRepository->getTotalUserCount()
        ];
    }

    /**
     * Check if a user exists by ID
     *
     * @param int $userId User ID
     * @return bool True if user exists, false otherwise
     */
    public function userExists(int $userId): bool
    {
        return $this->userRepository->getUserById($userId) !== null;
    }

    /**
     * Check if a user exists by username
     *
     * @param string $username Username to check
     * @return bool True if user exists, false otherwise
     */
    public function userExistsByUsername(string $username): bool
    {
        return $this->userRepository->getUserByUsername($username) !== null;
    }

    /**
     * Check if a user exists by email
     *
     * @param string $email Email to check
     * @return bool True if user exists, false otherwise
     */
    public function userExistsByEmail(string $email): bool
    {
        return $this->userRepository->getUserByEmail($email) !== null;
    }

    /**
     * Get user details by username (similar to list format)
     *
     * @param string $username Username to search for
     * @return array|null User data in list format or null if not found
     */
    public function getUserByUsername(string $username): ?array
    {
        $user = $this->userRepository->getUserByUsername($username);

        if (!$user) {
            return null;
        }

        return $this->profileAssembler->assembleLookup($user);
    }

    /**
     * Get user details by email (similar to list format)
     *
     * @param string $email Email to search for
     * @return array|null User data in list format or null if not found
     */
    public function getUserByEmail(string $email): ?array
    {
        $user = $this->userRepository->getUserByEmail($email);

        if (!$user) {
            return null;
        }

        return $this->profileAssembler->assembleLookup($user);
    }

    /**
     * Get basic user information for verification purposes
     *
     * @param int $userId User ID
     * @return array|null Basic user data or null if not found
     */
    public function getUserForVerification(int $userId): ?array
    {
        $user = $this->userRepository->getUserById($userId);

        if (!$user) {
            return null;
        }

        $permissions = $this->userRepository->getUserPermissions($userId);
        $isAdmin = $this->userRepository->hasAdminPermission($userId);

        return [
            'user_id' => (int)$user['id'],
            'username' => $user['username'],
            'is_admin' => $isAdmin,
            'permissions' => [
                'is_admin' => $isAdmin,
                'zone_creation_allowed' => in_array('zone_master_add', $permissions) || $isAdmin,
                'zone_management_allowed' => in_array('zone_content_view_others', $permissions) || $isAdmin
            ]
        ];
    }

    /**
     * Create a new user
     *
     * @param array $userData User data containing username, fullname, email, password, etc.
     * @return array Result with success status, message, and user ID if successful
     */
    public function createUser(array $userData): array
    {
        // Validate required fields
        if (empty($userData['username'])) {
            return [
                'success' => false,
                'message' => 'Username is required',
                'status' => 400
            ];
        }

        if (($ldapError = $this->normalizeUseLdap($userData)) !== null) {
            return $ldapError;
        }
        $useLdap = ($userData['use_ldap'] ?? 0) === 1;

        if (!$useLdap && !self::passwordGiven($userData)) {
            return [
                'success' => false,
                'message' => 'Password is required',
                'status' => 400
            ];
        }

        if (!$useLdap && ($policyError = $this->passwordPolicyError((string)$userData['password'])) !== null) {
            return $policyError;
        }

        if (($lengthError = $this->validateFieldLengths($userData)) !== null) {
            return $lengthError;
        }

        // Check if username already exists
        if ($this->userRepository->getUserByUsername($userData['username'])) {
            return [
                'success' => false,
                'message' => 'Username already exists',
                'status' => 409
            ];
        }

        if (!empty($userData['email']) && ($emailError = $this->invalidEmailError($userData['email'])) !== null) {
            return $emailError;
        }

        // Check if email already exists (if provided)
        if (!empty($userData['email']) && $this->userRepository->getUserByEmail($userData['email'])) {
            return [
                'success' => false,
                'message' => 'Email already exists',
                'status' => 409
            ];
        }

        // A template must be resolved by now; without one the row would inherit
        // Administrator. Group templates are rejected to match the web UI flow.
        if (!array_key_exists('perm_templ', $userData) || $userData['perm_templ'] === null) {
            return [
                'success' => false,
                'message' => 'No permission template available to assign',
                'status' => 400
            ];
        }

        $permTemplId = $this->normalizePermTemplId($userData['perm_templ']);
        if ($permTemplId === null || !$this->permissionTemplateExists($permTemplId, 'user')) {
            return [
                'success' => false,
                'message' => 'Permission template not found',
                'status' => 400
            ];
        }
        $userData['perm_templ'] = $permTemplId;

        try {
            $userData['password'] = $useLdap
                ? AuthMethod::LDAP_PASSWORD_PLACEHOLDER
                : $this->authService->hashPassword((string)$userData['password']);

            $userId = $this->userRepository->createUser($userData);

            if (!$userId) {
                return [
                    'success' => false,
                    'message' => 'Failed to create user',
                    'status' => 500
                ];
            }

            return [
                'success' => true,
                'message' => 'User created successfully',
                'user_id' => $userId
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => 'Failed to create user: ' . $e->getMessage(),
                'status' => 500
            ];
        }
    }

    /**
     * Update an existing user
     *
     * @param int $userId User ID to update
     * @param array $userData Updated user data
     * @return array Result with success status and message
     */
    public function updateUser(int $userId, array $userData): array
    {
        $user = $this->userRepository->getUserById($userId);
        if ($user === null) {
            return [
                'success' => false,
                'message' => 'User not found',
                'status' => 404
            ];
        }

        if (($lengthError = $this->validateFieldLengths($userData)) !== null) {
            return $lengthError;
        }

        if (($emptyError = $this->validateFieldsNotEmpty($userData)) !== null) {
            return $emptyError;
        }

        if (($ldapError = $this->normalizeUseLdap($userData)) !== null) {
            return $ldapError;
        }

        // Judge by the method the repository will persist, so switching an LDAP
        // account back to SQL in the same request may (and must) set a password.
        $storedMethod = AuthMethod::fromDb($user['auth_method'] ?? null);
        $targetMethod = array_key_exists('use_ldap', $userData)
            ? AuthMethod::resolve($userData['use_ldap'] === 1, $user['auth_method'] ?? null)
            : $storedMethod;
        $passwordGiven = self::passwordGiven($userData);

        if ($passwordGiven && $targetMethod->isExternal()) {
            return [
                'success' => false,
                'message' => sprintf(
                    'Cannot set password for %s authenticated users. This user authenticates via %s.',
                    strtoupper($targetMethod->value),
                    strtoupper($targetMethod->value)
                ),
                'status' => 400
            ];
        }

        if ($targetMethod === AuthMethod::LDAP && $storedMethod !== AuthMethod::LDAP) {
            $userData['password'] = AuthMethod::LDAP_PASSWORD_PLACEHOLDER;
        }

        if ($passwordGiven && ($policyError = $this->passwordPolicyError((string)$userData['password'])) !== null) {
            return $policyError;
        }

        // Check if username already exists (exclude current user)
        if (!empty($userData['username'])) {
            $existingUser = $this->userRepository->getUserByUsername($userData['username']);
            if ($existingUser && (int)$existingUser['id'] !== $userId) {
                return [
                    'success' => false,
                    'message' => 'Username already exists',
                    'status' => 409
                ];
            }
        }

        // Only a changed address is checked, so a client echoing back a stored value still passes,
        // even where older data already holds the same address in another case
        if (!empty($userData['email']) && strcasecmp((string)$userData['email'], (string)($this->userRepository->getUserById($userId)['email'] ?? '')) !== 0) {
            if (($emailError = $this->invalidEmailError($userData['email'])) !== null) {
                return $emailError;
            }

            $existingUser = $this->userRepository->getUserByEmail($userData['email']);
            if ($existingUser && (int)$existingUser['id'] !== $userId) {
                return [
                    'success' => false,
                    'message' => 'Email already exists',
                    'status' => 409
                ];
            }
        }

        // Reject invalid permission template ids; on update path null also fails (no repo default).
        // Group templates are rejected to match the web UI flow.
        if (array_key_exists('perm_templ', $userData)) {
            $permTemplId = $userData['perm_templ'] === null
                ? null
                : $this->normalizePermTemplId($userData['perm_templ']);
            if ($permTemplId === null || !$this->permissionTemplateExists($permTemplId, 'user')) {
                return [
                    'success' => false,
                    'message' => 'Permission template not found',
                    'status' => 400
                ];
            }
            $userData['perm_templ'] = $permTemplId;
        }

        $needsLock = $this->userRepository->isUberuser($userId)
            && (($this->protectLastAdminOnEdit && array_key_exists('perm_templ', $userData))
                || (array_key_exists('active', $userData) && !$userData['active']));

        return $this->underUberuserLock($needsLock, function () use ($userId, $userData, $passwordGiven): array {
            // Same guard as assignPermissionTemplate(): API PUT must not move the last
            // super admin to a template without the super admin permission. Opt-in
            // through security.protect_last_admin_on_edit, so existing installs keep
            // today's behaviour until they turn it on.
            if (
                $this->protectLastAdminOnEdit
                && array_key_exists('perm_templ', $userData)
                && $this->userRepository->isUberuser($userId)
                && $this->userRepository->countUberusers() <= 1
                && !$this->userRepository->templateGrantsUberuser((int)$userData['perm_templ'])
            ) {
                return [
                    'success' => false,
                    'message' => 'Cannot remove super admin from the last remaining super admin user. At least one active super admin must exist in the system.',
                    'status' => 409
                ];
            }

            // Check if trying to disable the last remaining uberuser
            if (array_key_exists('active', $userData) && !$userData['active']) {
                if ($this->userRepository->isUberuser($userId)) {
                    $uberuserCount = $this->userRepository->countUberusers();
                    if ($uberuserCount <= 1) {
                        return [
                            'success' => false,
                            'message' => 'Cannot disable the last remaining super admin user. At least one active super admin must exist in the system.',
                            'status' => 409
                        ];
                    }
                }
            }

            try {
                if ($passwordGiven) {
                    $userData['password'] = $this->authService->hashPassword((string)$userData['password']);
                }

                $success = $this->userRepository->updateUser($userId, $userData);

                if (!$success) {
                    return [
                        'success' => false,
                        'message' => 'Failed to update user',
                        'status' => 500
                    ];
                }

                return [
                    'success' => true,
                    'message' => 'User updated successfully',
                    'user_id' => $userId
                ];
            } catch (Exception $e) {
                return [
                    'success' => false,
                    'message' => 'Failed to update user: ' . $e->getMessage(),
                    'status' => 500
                ];
            }
        });
    }

    /**
     * Delete a user and transfer their zones to another user
     *
     * @param int $userId User ID to delete
     * @param int|null $transferToUserId User ID to transfer zones to (required if user has zones)
     * @param int|null $actingUserId When given, the transfer needs meta-edit rights on every zone, as the web form requires
     * @return array Result with success status and message
     */
    public function deleteUser(int $userId, ?int $transferToUserId = null, ?int $actingUserId = null): array
    {
        // Check if user exists
        if (!$this->userExists($userId)) {
            return [
                'success' => false,
                'message' => 'User not found',
                'status' => 404
            ];
        }

        return $this->underUberuserLock($this->userRepository->isUberuser($userId), function () use ($userId, $transferToUserId, $actingUserId): array {
            // Check if this is the last uberuser - prevent deletion to avoid system lockout
            if ($this->userRepository->isUberuser($userId)) {
                $uberuserCount = $this->userRepository->countUberusers();
                if ($uberuserCount <= 1) {
                    return [
                        'success' => false,
                        'message' => 'Cannot delete the last remaining super admin user. At least one super admin must exist in the system.',
                        'status' => 409
                    ];
                }
            }

            // Get user's zones
            $userZones = $this->userRepository->getUserZones($userId);
            $zoneCount = count($userZones);

            try {
                // Handle zones owned by the user
                if ($zoneCount > 0) {
                    if (!$transferToUserId) {
                        return [
                            'success' => false,
                            'message' => 'User owns zones. Please specify transfer_to_user_id to transfer zones to another user.',
                            'status' => 400
                        ];
                    }

                    // The target must differ from the user being deleted, otherwise the
                    // zones are transferred to an account that is deleted moments later
                    // and left orphaned (there is no FK from zones.owner to users.id).
                    if ($transferToUserId === $userId) {
                        return [
                            'success' => false,
                            'message' => 'Cannot transfer zones to the user being deleted. Specify a different transfer_to_user_id.',
                            'status' => 400
                        ];
                    }

                    // Check if transfer target user exists
                    if (!$this->userExists($transferToUserId)) {
                        return [
                            'success' => false,
                            'message' => 'Transfer target user not found',
                            'status' => 404
                        ];
                    }

                    // Giving away a zone is a meta edit; a user manager without that right must not gain zones this way.
                    if ($actingUserId !== null) {
                        $metaEditLevel = $this->permissionService->getZoneMetaEditPermissionLevel($actingUserId);
                        foreach ($userZones as $zone) {
                            // API-mode rows carry no domain_id; their canonical id is the row id.
                            $zoneId = (int)($zone['domain_id'] ?? 0) ?: (int)($zone['id'] ?? 0);
                            $mayReassign = $metaEditLevel === 'all'
                                || ($metaEditLevel === 'own' && $this->permissionService->userOwnsZone($actingUserId, $zoneId));
                            if (!$mayReassign) {
                                return [
                                    'success' => false,
                                    'message' => 'You do not have permission to reassign zone ' . $zoneId,
                                    'status' => 403
                                ];
                            }
                        }
                    }

                    // Transfer zones to the specified user
                    if (!$this->userRepository->transferUserZones($userId, $transferToUserId)) {
                        return [
                            'success' => false,
                            'message' => 'Failed to transfer zones to target user',
                            'status' => 500
                        ];
                    }
                }

                // Delete the user
                if (!$this->userRepository->deleteUser($userId)) {
                    return [
                        'success' => false,
                        'message' => 'Failed to delete user',
                        'status' => 500
                    ];
                }

                $message = $zoneCount > 0
                    ? "User deleted successfully. {$zoneCount} zones transferred"
                    : 'User deleted successfully';

                return [
                    'success' => true,
                    'message' => $message,
                    'zones_affected' => $zoneCount
                ];
            } catch (Exception $e) {
                return [
                    'success' => false,
                    'message' => 'Failed to delete user: ' . $e->getMessage(),
                    'status' => 500
                ];
            }
        });
    }

    /**
     * Assign permission template to a user
     *
     * @param int $userId User ID
     * @param int $permTemplId Permission template ID
     * @return array Result with success status and message
     */
    public function assignPermissionTemplate(int $userId, int $permTemplId): array
    {
        // Check if user exists
        if (!$this->userExists($userId)) {
            return [
                'success' => false,
                'message' => 'User not found',
                'status' => 404
            ];
        }

        // Reject group-type templates for users, matching createUser/updateUser.
        if (!$this->permissionTemplateExists($permTemplId, 'user')) {
            return [
                'success' => false,
                'message' => 'Permission template not found',
                'status' => 400
            ];
        }

        return $this->underUberuserLock($this->userRepository->isUberuser($userId), function () use ($userId, $permTemplId): array {
            // Guard against demoting the last active super admin: if this user is the
            // only remaining ueberuser and the new template drops that permission, the
            // system would be left with zero super admins.
            if (
                $this->userRepository->isUberuser($userId)
                && $this->userRepository->countUberusers() <= 1
                && !$this->userRepository->templateGrantsUberuser($permTemplId)
            ) {
                return [
                    'success' => false,
                    'message' => 'Cannot remove super admin from the last remaining super admin user. At least one active super admin must exist in the system.',
                    'status' => 409
                ];
            }

            try {
                // Assign permission template
                if (!$this->userRepository->assignPermissionTemplate($userId, $permTemplId)) {
                    return [
                        'success' => false,
                        'message' => 'Failed to assign permission template',
                        'status' => 500
                    ];
                }

                return [
                    'success' => true,
                    'message' => 'Permission template assigned successfully'
                ];
            } catch (Exception $e) {
                return [
                    'success' => false,
                    'message' => 'Failed to assign permission template: ' . $e->getMessage(),
                    'status' => 500
                ];
            }
        });
    }

    /**
     * Runs a last-admin check together with the write it protects while the active super
     * admin rows are locked. A refusal or failure rolls back, a success commits.
     *
     * @param callable(): array $work
     */
    private function underUberuserLock(bool $needed, callable $work): array
    {
        $repository = $this->userRepository;
        if (!$needed || !$repository instanceof DbUserRepository) {
            return $work();
        }

        $owned = $repository->beginUberuserLock();
        $result = [];
        try {
            $result = $work();

            return $result;
        } finally {
            $repository->endUberuserLock($owned, ($result['success'] ?? false) === true);
        }
    }

    /**
     * Coerces use_ldap to 0/1 in place so the service and the repository agree on it.
     * Missing on create means 0; missing on update leaves the stored value alone.
     */
    private function normalizeUseLdap(array &$userData): ?array
    {
        if (!array_key_exists('use_ldap', $userData)) {
            return null;
        }

        $useLdap = filter_var($userData['use_ldap'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($useLdap === null) {
            return [
                'success' => false,
                'message' => 'use_ldap must be a boolean',
                'status' => 400
            ];
        }

        if ($useLdap && !$this->ldapEnabled) {
            return [
                'success' => false,
                'message' => 'LDAP authentication is not enabled',
                'status' => 400
            ];
        }

        $userData['use_ldap'] = $useLdap ? 1 : 0;

        return null;
    }

    /** Only the empty string means "leave unchanged"; "0" is a password. */
    public static function passwordGiven(array $userData): bool
    {
        return isset($userData['password']) && (string)$userData['password'] !== '';
    }

    /** First policy violation as a 400 result, or null when the password passes. */
    private function passwordPolicyError(#[\SensitiveParameter] string $password): ?array
    {
        $errors = $this->passwordPolicy?->validatePassword($password) ?? [];
        if ($errors === []) {
            return null;
        }

        return [
            'success' => false,
            'message' => $errors[0],
            'status' => 400
        ];
    }

    /**
     * Check if a permission template exists, optionally restricted to a template type
     *
     * @param int $permTemplId Permission template ID
     * @param string|null $templateType Optional template_type filter ('user' or 'group')
     * @return bool True if the permission template exists (and matches type when set)
     */
    private function permissionTemplateExists(int $permTemplId, ?string $templateType = null): bool
    {
        return $this->userRepository->permissionTemplateExists($permTemplId, $templateType);
    }

    /**
     * Reject a malformed address; it is later written into mail headers.
     */
    private function invalidEmailError(mixed $email): ?array
    {
        if (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            return null;
        }
        return [
            'success' => false,
            'message' => 'Invalid email address',
            'status' => 400
        ];
    }

    /**
     * Reject field values longer than their database column so an over-long value
     * returns a clear 400 instead of surfacing as a database truncation 500.
     * Returns a service error array on the first offending field, or null.
     *
     * @param array $userData
     * @return array|null
     */
    private function validateFieldLengths(array $userData): ?array
    {
        $limits = ['username' => 64, 'fullname' => 255, 'email' => 255, 'description' => 1024];
        foreach ($limits as $field => $max) {
            if (isset($userData[$field]) && is_string($userData[$field]) && mb_strlen($userData[$field]) > $max) {
                return [
                    'success' => false,
                    'message' => ucfirst($field) . " must not exceed $max characters",
                    'status' => 400
                ];
            }
        }
        return null;
    }

    /**
     * Reject an empty username. The uniqueness check skips empty input, so writing one
     * through would leave an account that can never authenticate.
     * Email is deliberately not checked: IdP-managed accounts legitimately carry an
     * empty address, and a client echoing that value back must not be rejected.
     * An empty password means "leave unchanged" and is filtered by the repository.
     *
     * @param array $userData
     * @return array|null
     */
    private function validateFieldsNotEmpty(array $userData): ?array
    {
        if (array_key_exists('username', $userData) && trim((string)$userData['username']) === '') {
            return [
                'success' => false,
                'message' => 'Username cannot be empty',
                'status' => 400
            ];
        }
        return null;
    }

    /**
     * Coerce an API-supplied perm_templ to a positive int, or null if invalid.
     * Accepts ints and numeric strings; rejects malformed strings like "2foo"
     * (which (int) would silently truncate to 2).
     *
     * @param mixed $value
     * @return int|null
     */
    private function normalizePermTemplId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && $value !== '' && ctype_digit($value)) {
            $intValue = (int)$value;
            return $intValue > 0 ? $intValue : null;
        }
        return null;
    }
}
