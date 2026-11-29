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

namespace Poweradmin\Domain\Service\User;

use Exception;
use Poweradmin\Domain\Port\EmailChangeNotifierInterface;
use Poweradmin\Domain\Port\PasswordHasherInterface;
use Poweradmin\Domain\Port\PasswordPolicyInterface;
use Poweradmin\Domain\Port\TransactionInterface;
use Poweradmin\Domain\Model\UserMfa;
use Poweradmin\Domain\Repository\UserMfaRepositoryInterface;
use Poweradmin\Domain\Repository\UserRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Dns\DomainManagerInterface;
use Poweradmin\Domain\Service\Dns\SupermasterManager;
use Poweradmin\Domain\Model\Pagination;
use Poweradmin\Domain\Enum\AuthMethod;
use Poweradmin\Domain\Service\Zone\ZoneAccountSyncService;
use Poweradmin\Domain\Service\Zone\ZoneManagementService;
use Poweradmin\Domain\Service\Zone\ZoneOwnershipLimit;
use Poweradmin\Domain\Service\Zone\ZoneLimitBreach;
use Poweradmin\Domain\Service\Dns\ZoneWriteResult;
use Poweradmin\Domain\Service\Validation\Refusal;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Domain service for user management operations
 *
 * This service encapsulates business logic related to user operations
 * and coordinates between repositories and other domain services.
 */
class UserManagementService
{
    public const ERR_USERNAME_REQUIRED = 'username_required';
    public const ERR_INVALID_LDAP = 'invalid_ldap';
    public const ERR_INVALID_AUTH_METHOD = 'invalid_auth_method';
    public const ERR_ZONE_LIMIT = 'zone_limit';
    public const ERR_PASSWORD_REQUIRED = 'password_required';
    public const ERR_PASSWORD_POLICY = 'password_policy';
    public const ERR_FIELD_LENGTH = 'field_length';
    public const ERR_USERNAME_EXISTS = 'username_exists';
    public const ERR_USERNAME_CLAIMED = 'username_claimed';
    public const ERR_EMAIL_EXISTS = 'email_exists';
    public const ERR_INVALID_EMAIL = 'invalid_email';
    public const ERR_NO_TEMPLATE = 'no_template';
    public const ERR_TEMPLATE_NOT_FOUND = 'template_not_found';
    public const ERR_NOT_FOUND = 'not_found';
    public const ERR_PASSWORD_FORBIDDEN = 'password_forbidden';
    public const ERR_LAST_ADMIN = 'last_admin';
    public const ERR_LAST_ADMIN_DEMOTE = 'last_admin_demote';
    public const ERR_TRANSFER_TARGET = 'transfer_target';
    public const ERR_ZONE_DELETE_FORBIDDEN = 'zone_delete_forbidden';
    public const ERR_ZONE_META_FORBIDDEN = 'zone_meta_forbidden';
    public const ERR_ZONE_NOT_OWNED = 'zone_not_owned';
    public const ERR_ZONE_WRITE = 'zone_write';
    public const ERR_WRITE = 'write';

    private UserRepositoryInterface $userRepository;
    private PermissionService $permissions;
    private UserProfileAssembler $profileAssembler;
    private PasswordHasherInterface $authService;
    private PasswordPolicyInterface $passwordPolicy;
    private bool $ldapEnabled;
    private bool $remoteUserEnabled;
    private bool $protectLastAdminOnEdit;
    private ?ZoneOwnershipLimit $ownershipLimit;
    private DomainManagerInterface $domainManager;
    private ZoneManagementService $zones;
    private LoggerInterface $logger;

    public function __construct(
        UserRepositoryInterface $userRepository,
        PermissionService $permissionService,
        UserProfileAssembler $profileAssembler,
        PasswordHasherInterface $authService,
        PasswordPolicyInterface $passwordPolicy,
        bool $ldapEnabled,
        DomainManagerInterface $domainManager,
        ZoneManagementService $zones,
        bool $remoteUserEnabled = false,
        ?ZoneOwnershipLimit $ownershipLimit = null,
        bool $protectLastAdminOnEdit = false,
        ?LoggerInterface $logger = null,
        private readonly ?TransactionInterface $transaction = null,
        private readonly ?EmailChangeNotifierInterface $emailChangeNotifier = null,
        private readonly ?ZoneAccountSyncService $accountSync = null,
        private readonly ?SupermasterManager $supermasters = null,
        private readonly ?UserMfaRepositoryInterface $mfaRepository = null,
        private readonly bool $adoptsZoneOwnerFromAccount = false
    ) {
        $this->ownershipLimit = $ownershipLimit;
        $this->protectLastAdminOnEdit = $protectLastAdminOnEdit;
        $this->userRepository = $userRepository;
        $this->permissions = $permissionService;
        $this->profileAssembler = $profileAssembler;
        $this->authService = $authService;
        $this->passwordPolicy = $passwordPolicy;
        $this->ldapEnabled = $ldapEnabled;
        $this->remoteUserEnabled = $remoteUserEnabled;
        $this->domainManager = $domainManager;
        $this->zones = $zones;
        $this->logger = $logger ?? new NullLogger();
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
        if (!$user) {
            return null;
        }

        // Read apart from getUserById(), which sign-in paths share
        $user['max_zones'] = $this->userRepository->findZoneLimit($userId);

        return $this->profileAssembler->assembleDetail($user);
    }

    /**
     * Get paginated list of users with their details and permissions
     *
     * @param Pagination $pagination Pagination parameters
     * @return array Array with 'data' and 'total_count' keys
     */
    public function getUsersList(Pagination $pagination): array
    {
        return [
            'data' => $this->getUsersPage($pagination),
            'total_count' => $this->userRepository->getTotalUserCount()
        ];
    }

    /**
     * Get one page of users with their details and permissions, without counting them
     *
     * @param string|null $search Case-insensitive substring filter on username, full name, email or description
     * @param list<array{field: string, desc: bool}> $sort Sort keys (id, username, fullname or email); empty sorts by id
     * @return list<array>
     */
    public function getUsersPage(Pagination $pagination, ?string $search = null, array $sort = []): array
    {
        return $this->profileAssembler->assembleList(
            $this->userRepository->getUsersList($pagination->getOffset(), $pagination->getLimit(), $search, $sort)
        );
    }

    /**
     * Count all users, or those matching the search
     *
     * @param string|null $search Case-insensitive substring filter on username, full name, email or description
     */
    public function countUsers(?string $search = null): int
    {
        return $this->userRepository->getTotalUserCount(null, $search);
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
     * Create a new user
     *
     * @return array Result with success status, message, and user ID if successful
     */
    public function createUser(CreateUserCommand $command, ?int $actingUserId = null): array
    {
        if ($command->username === '') {
            return [
                'success' => false,
                'message' => 'Username is required',
                'refusal' => Refusal::INVALID_INPUT,
                'code' => self::ERR_USERNAME_REQUIRED,
            ];
        }

        if (($ldapError = $this->useLdapError($command->useLdap)) !== null) {
            return $ldapError;
        }
        if (($remoteUserError = $this->useRemoteUserError($command->useLdap, $command->useRemoteUser)) !== null) {
            return $remoteUserError;
        }
        $authMethod = $command->authMethod();
        // An LDAP or web server account has no local password to require
        $external = $authMethod->isExternal();

        if (!$external && !$command->passwordGiven()) {
            return [
                'success' => false,
                'message' => 'Password is required',
                'refusal' => Refusal::INVALID_INPUT,
                'code' => self::ERR_PASSWORD_REQUIRED,
            ];
        }

        if (!$external && ($policyError = $this->passwordPolicyError((string)$command->password)) !== null) {
            return $policyError;
        }

        $lengthError = $this->validateFieldLengths($command->username, $command->fullname, $command->email, $command->description);
        if ($lengthError !== null) {
            return $lengthError;
        }

        if (!self::isCleanUsername($command->username)) {
            return $this->usernameUnclean();
        }

        // Check if username already exists
        if ($this->userRepository->getUserByUsername($command->username)) {
            return $this->usernameExists();
        }
        if ($this->accountNameClaimed($command->username, $actingUserId)) {
            return $this->usernameClaimed();
        }

        if ($command->email !== '' && ($emailError = $this->invalidEmailError($command->email)) !== null) {
            return $emailError;
        }

        // Check if email already exists (if provided)
        if ($command->email !== '' && $this->userRepository->getUserByEmail($command->email)) {
            return [
                'success' => false,
                'message' => 'Email already exists',
                'refusal' => Refusal::CONFLICT,
                'code' => self::ERR_EMAIL_EXISTS,
            ];
        }

        // A template must be resolved by now; without one the row would inherit
        // Administrator. Group templates are rejected to match the web UI flow.
        if ($command->permissionTemplateId === null) {
            return [
                'success' => false,
                'message' => 'No permission template available to assign',
                'refusal' => Refusal::INVALID_INPUT,
                'code' => self::ERR_NO_TEMPLATE,
            ];
        }

        if (!$this->permissionTemplateExists($command->permissionTemplateId, 'user')) {
            return $this->templateNotFound();
        }

        try {
            $stored = $command->withPassword(match ($authMethod) {
                AuthMethod::LDAP => AuthMethod::LDAP_PASSWORD_PLACEHOLDER,
                AuthMethod::REMOTE_USER => AuthMethod::REMOTE_USER_PASSWORD_PLACEHOLDER,
                default => $this->authService->hashPassword((string)$command->password),
            });

            $userId = $this->userRepository->createUser($stored);

            if (!$userId) {
                return [
                    'success' => false,
                    'message' => 'Failed to create user',
                    'refusal' => Refusal::BACKEND_FAILURE,
                    'code' => self::ERR_WRITE,
                ];
            }

            return [
                'success' => true,
                'message' => 'User created successfully',
                'user_id' => $userId
            ];
        } catch (Exception $e) {
            // users.username is unique: a concurrent create with the same name loses here
            if ($this->usernameTakenByAnother($command->username, null)) {
                return $this->usernameExists();
            }
            $this->logFailure('create user', $e);
            return [
                'success' => false,
                'message' => 'Failed to create user',
                'refusal' => Refusal::BACKEND_FAILURE,
                'code' => self::ERR_WRITE,
            ];
        }
    }

    /**
     * Update an existing user
     *
     * @param int $userId User ID to update
     * @return array Result with success status and message
     */
    public function updateUser(int $userId, UpdateUserCommand $command, ?int $actingUserId = null): array
    {
        $user = $this->userRepository->getUserById($userId);
        if ($user === null) {
            return [
                'success' => false,
                'message' => 'User not found',
                'refusal' => Refusal::NOT_FOUND,
                'code' => self::ERR_NOT_FOUND,
            ];
        }

        $lengthError = $this->validateFieldLengths($command->username, $command->fullname, $command->email, $command->description);
        if ($lengthError !== null) {
            return $lengthError;
        }

        if (($emptyError = $this->validateFieldsNotEmpty($command->username)) !== null) {
            return $emptyError;
        }

        if (($ldapError = $this->useLdapError($command->useLdap)) !== null) {
            return $ldapError;
        }
        if (($remoteUserError = $this->useRemoteUserError($command->useLdap, $command->useRemoteUser)) !== null) {
            return $remoteUserError;
        }

        // Judge by the method the repository will persist, so switching an LDAP
        // account back to SQL in the same request may (and must) set a password.
        $storedMethod = AuthMethod::fromDb($user['auth_method'] ?? null);
        $targetMethod = $command->authMethodAfter($storedMethod) ?? $storedMethod;
        $passwordGiven = $command->passwordGiven();

        if ($passwordGiven && $targetMethod->isExternal()) {
            return [
                'success' => false,
                'message' => sprintf(
                    'Cannot set password for %s authenticated users. This user authenticates via %s.',
                    strtoupper($targetMethod->value),
                    strtoupper($targetMethod->value)
                ),
                'refusal' => Refusal::INVALID_INPUT,
                'code' => self::ERR_PASSWORD_FORBIDDEN,
            ];
        }

        if ($targetMethod === AuthMethod::LDAP && $storedMethod !== AuthMethod::LDAP) {
            $command = $command->withPassword(AuthMethod::LDAP_PASSWORD_PLACEHOLDER);
        }

        // The old local password must not keep working next to the web server
        if ($targetMethod === AuthMethod::REMOTE_USER && $storedMethod !== AuthMethod::REMOTE_USER) {
            $command = $command->withPassword(AuthMethod::REMOTE_USER_PASSWORD_PLACEHOLDER);
        }

        if ($storedMethod === AuthMethod::LDAP && $targetMethod === AuthMethod::SQL && !$passwordGiven) {
            return [
                'success' => false,
                'message' => 'Password is required when disabling LDAP authentication',
                'refusal' => Refusal::INVALID_INPUT,
                'code' => self::ERR_PASSWORD_REQUIRED,
            ];
        }

        if ($storedMethod === AuthMethod::REMOTE_USER && $targetMethod === AuthMethod::SQL && !$passwordGiven) {
            return [
                'success' => false,
                'message' => 'Password is required when disabling web server authentication',
                'refusal' => Refusal::INVALID_INPUT,
                'code' => self::ERR_PASSWORD_REQUIRED,
            ];
        }

        if ($passwordGiven && ($policyError = $this->passwordPolicyError((string)$command->password)) !== null) {
            return $policyError;
        }

        // A changed username must be free; an unchanged one is not looked up, since
        // legacy data may hold it twice and the lookup could land on the other row.
        if ($command->username !== null && $command->username !== (string)($user['username'] ?? '')) {
            if (!self::isCleanUsername($command->username)) {
                return $this->usernameUnclean();
            }
            $existingUser = $this->userRepository->getUserByUsername($command->username);
            if ($existingUser && (int)$existingUser['id'] !== $userId) {
                return $this->usernameExists();
            }
            if ($this->accountNameClaimed($command->username, $actingUserId)) {
                return $this->usernameClaimed();
            }
        }

        // A changed email must be free; an unchanged one stays editable even where
        // older data already holds duplicates.
        if ($command->email !== null && $command->email !== '' && strcasecmp($command->email, (string)($user['email'] ?? '')) !== 0) {
            if (($emailError = $this->invalidEmailError($command->email)) !== null) {
                return $emailError;
            }
            $existingUser = $this->userRepository->getUserByEmail($command->email);
            if ($existingUser && (int)$existingUser['id'] !== $userId) {
                return [
                    'success' => false,
                    'message' => 'Email already exists',
                    'refusal' => Refusal::CONFLICT,
                    'code' => self::ERR_EMAIL_EXISTS,
                ];
            }
        }

        // Group templates are rejected to match the web UI flow.
        if ($command->permissionTemplateId !== null && !$this->permissionTemplateExists($command->permissionTemplateId, 'user')) {
            return $this->templateNotFound();
        }

        try {
            if ($passwordGiven) {
                $command = $command->withPassword($this->authService->hashPassword((string)$command->password));
            }

            // The last-admin checks and the write share one transaction holding the super admin rows
            $mfaReset = false;
            $written = $this->underUberuserLock(function () use ($userId, $command, $user, $actingUserId, &$mfaReset) {
                // Check if trying to disable the last remaining uberuser
                if ($command->active === false && $this->userRepository->isLastUberuser($userId)) {
                    return [
                        'success' => false,
                        'message' => 'Cannot disable the last remaining super admin user. At least one active super admin must exist in the system.',
                        'refusal' => Refusal::CONFLICT,
                        'code' => self::ERR_LAST_ADMIN,
                    ];
                }

                // Same guard as assignPermissionTemplate(): the edit form and API PUT must not
                // move the last super admin to a template without the super admin permission.
                // Opt-in through security.protect_last_admin_on_edit, so existing installs keep
                // today's behaviour until they turn it on.
                if (
                    $this->protectLastAdminOnEdit
                    && $command->permissionTemplateId !== null
                    && $this->userRepository->isLastUberuser($userId)
                    && !$this->userRepository->templateGrantsUberuser($command->permissionTemplateId)
                    && !$this->userRepository->holdsUberuserThroughGroup($userId)
                ) {
                    return [
                        'success' => false,
                        'message' => 'Cannot remove super admin from the last remaining super admin user. At least one active super admin must exist in the system.',
                        'refusal' => Refusal::CONFLICT,
                        'code' => self::ERR_LAST_ADMIN_DEMOTE,
                    ];
                }

                $saved = $this->userRepository->updateUser($userId, $command);
                if ($saved) {
                    $mfaReset = $this->resetEmailMfaAfterForeignEmailChange($userId, $user, $command, $actingUserId);
                }

                return $saved;
            });
            if (is_array($written)) {
                return $written;
            }
            $success = $written;

            if (!$success) {
                return [
                    'success' => false,
                    'message' => 'Failed to update user',
                    'refusal' => Refusal::BACKEND_FAILURE,
                    'code' => self::ERR_WRITE,
                ];
            }

            if ($command->permissionTemplateId !== null) {
                $this->permissions->forgetUser($userId);
            }

            $this->notifyOldEmail($user, $command);
            $this->followRename((string)($user['username'] ?? ''), $command->username);

            return [
                'success' => true,
                'message' => 'User updated successfully',
                'user_id' => $userId,
                'mfa_reset' => $mfaReset,
            ];
        } catch (Exception $e) {
            $renamed = $command->username !== null && $command->username !== (string)($user['username'] ?? '');
            if ($renamed && $this->usernameTakenByAnother($command->username, $userId)) {
                return $this->usernameExists();
            }
            $this->logFailure('update user', $e);
            return [
                'success' => false,
                'message' => 'Failed to update user',
                'refusal' => Refusal::BACKEND_FAILURE,
                'code' => self::ERR_WRITE,
            ];
        }
    }

    /**
     * Email codes go to the stored address, so an address set by someone else would
     * receive them. The user's own change already needs their password and is left alone.
     *
     * @param array<string, mixed> $before The stored row before the write
     * @return bool True when an enabled email factor was switched off
     */
    private function resetEmailMfaAfterForeignEmailChange(int $userId, array $before, UpdateUserCommand $command, ?int $actingUserId): bool
    {
        if (
            $this->mfaRepository === null
            || $actingUserId === null
            || $actingUserId === $userId
            || $command->email === null
            || strcasecmp((string)($before['email'] ?? ''), $command->email) === 0
        ) {
            return false;
        }

        $mfa = $this->mfaRepository->findByUserId($userId);
        if ($mfa === null || !$mfa->isEnabled() || $mfa->getType() !== UserMfa::TYPE_EMAIL) {
            return false;
        }

        $mfa->disable();
        $this->mfaRepository->save($mfa);

        return true;
    }

    /**
     * A renamed user's old name is still on the zones and supermasters that carried it as
     * their account, where the next person to take the name would inherit them. A failure
     * is logged and never undoes the rename.
     */
    private function followRename(string $oldUsername, ?string $newUsername): void
    {
        if ($newUsername === null || $newUsername === '' || $newUsername === $oldUsername) {
            return;
        }

        try {
            $this->accountSync?->followRenamedUsername($oldUsername, $newUsername);
        } catch (\Throwable $e) {
            $this->logFailure('move the zone accounts of a renamed user', $e);
        }
        try {
            $this->supermasters?->renameAccount($oldUsername, $newUsername);
        } catch (\Throwable $e) {
            $this->logFailure('move the supermaster accounts of a renamed user', $e);
        }
    }

    /**
     * Tells the previous address its account moved. A mail failure is logged and
     * never undoes the edit; self-edits are noticed too, since a hijacked session
     * could make that change.
     *
     * @param array<string, mixed> $before The stored row before the write
     */
    private function notifyOldEmail(array $before, UpdateUserCommand $command): void
    {
        $old = (string)($before['email'] ?? '');
        if ($this->emailChangeNotifier === null || $old === '' || $command->email === null || $command->email === '' || strcasecmp($old, $command->email) === 0) {
            return;
        }

        try {
            $name = (string)($before['fullname'] ?? '') ?: (string)($before['username'] ?? '');
            if (!$this->emailChangeNotifier->notifyEmailChanged($old, $command->email, $name)) {
                $this->logger->warning('Email change notice was not sent', ['user_id' => $before['id'] ?? null]);
            }
        } catch (\Throwable $e) {
            $this->logFailure('send email change notice', $e);
        }
    }

    /**
     * Delete a user and transfer their zones to another user
     *
     * @param int $userId User ID to delete
     * @param int|null $transferToUserId User ID to transfer zones to (required if user has zones)
     * @param int|null $actingUserId When given, the transfer needs meta-edit rights on every zone, as the web form requires,
     *                               and this user inherits the deleted user's templates shared with groups
     * @return array Result with success status and message
     */
    public function deleteUser(int $userId, ?int $transferToUserId = null, ?int $actingUserId = null): array
    {
        if (($refusal = $this->deleteRefusal($userId)) !== null) {
            return $refusal;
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
                        'refusal' => Refusal::INVALID_INPUT,
                        'code' => self::ERR_TRANSFER_TARGET,
                    ];
                }

                // The target must differ from the user being deleted, otherwise the
                // zones are transferred to an account that is deleted moments later
                // and left orphaned (there is no FK from zones.owner to users.id).
                if ($transferToUserId === $userId) {
                    return [
                        'success' => false,
                        'message' => 'Cannot transfer zones to the user being deleted. Specify a different transfer_to_user_id.',
                        'refusal' => Refusal::INVALID_INPUT,
                        'code' => self::ERR_TRANSFER_TARGET,
                    ];
                }

                // Check if transfer target user exists
                if (!$this->userExists($transferToUserId)) {
                    return [
                        'success' => false,
                        'message' => 'Transfer target user not found',
                        'refusal' => Refusal::NOT_FOUND,
                        'code' => self::ERR_TRANSFER_TARGET,
                    ];
                }

                // Giving away a zone is a meta edit; a user manager without that right must not gain zones this way.
                if ($actingUserId !== null && $this->permissions->getZoneMetaEditPermissionLevel($actingUserId) !== 'all') {
                    foreach ($userZones as $zone) {
                        // API-mode rows can have no domain_id; the row id then identifies the zone
                        $zoneId = (int)($zone['domain_id'] ?? 0) ?: (int)($zone['id'] ?? 0);
                        if (!$this->permissions->canEditZoneMeta($actingUserId, $zoneId)) {
                            return [
                                'success' => false,
                                'message' => 'You do not have permission to reassign zone ' . $zoneId,
                                'refusal' => Refusal::FORBIDDEN,
                                'code' => self::ERR_ZONE_META_FORBIDDEN,
                            ];
                        }
                    }
                }

                // Transfer zones to the specified user
                $write = fn(): bool => $this->userRepository->transferUserZones($userId, $transferToUserId);
                $transferred = $this->ownershipLimit !== null ? $this->ownershipLimit->transferZones($userId, $transferToUserId, $write) : $write();
                if ($transferred instanceof ZoneLimitBreach) {
                    return [
                        'success' => false,
                        'message' => $transferred->message(),
                        'refusal' => Refusal::CONFLICT,
                        'code' => self::ERR_ZONE_LIMIT,
                        'zone_limit' => $transferred,
                    ];
                }
                if (!$transferred) {
                    return [
                        'success' => false,
                        'message' => 'Failed to transfer zones to target user',
                        'refusal' => Refusal::BACKEND_FAILURE,
                        'code' => self::ERR_ZONE_WRITE,
                    ];
                }
                $this->permissions->forgetUser($transferToUserId);
            }

            // Delete the user
            $deleted = $this->deleteUnlessLastAdmin($userId, $actingUserId);
            if (is_array($deleted)) {
                return $deleted;
            }
            if (!$deleted) {
                return [
                    'success' => false,
                    'message' => 'Failed to delete user',
                    'refusal' => Refusal::BACKEND_FAILURE,
                    'code' => self::ERR_WRITE,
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
            $this->logFailure('delete user', $e);
            return [
                'success' => false,
                'message' => 'Failed to delete user',
                'refusal' => Refusal::BACKEND_FAILURE,
                'code' => self::ERR_WRITE,
            ];
        }
    }

    /**
     * Delete a user, deciding zone by zone what happens to what they own: each
     * decision names a zone id and a target, 'delete' or 'new_owner' (with
     * 'newowner'); any other target leaves the zone as it is. Every decision is
     * checked against the acting user's zone rights before any zone is touched,
     * so a later refusal cannot leave the earlier ones half applied. That the
     * acting user may delete this user at all is the caller's check.
     *
     * @param list<mixed> $zoneDecisions Entries that are not a decision (no zid, unknown target) are ignored
     * @return array{success: true, message: string, zones_affected: int}|array{success: false, message: string, refusal: Refusal, code: string, zone_limit?: ZoneLimitBreach}
     */
    public function deleteUserWithZoneDecisions(int $actingUserId, int $userId, array $zoneDecisions): array
    {
        if (($refusal = $this->deleteRefusal($userId)) !== null) {
            return $refusal;
        }

        $zoneDecisions = array_values(array_filter(
            $zoneDecisions,
            fn(mixed $decision): bool => is_array($decision) && isset($decision['zid']) && in_array($decision['target'] ?? null, ['delete', 'new_owner'], true)
        ));
        // A decision may only name a zone the deleted user owns, directly or through a group (the zones the form lists)
        foreach ($zoneDecisions as $decision) {
            if (!$this->permissions->userOwnsZone($userId, (int)$decision['zid'])) {
                return ['success' => false, 'message' => 'Zone ' . (int)$decision['zid'] . ' is not owned by the user being deleted', 'refusal' => Refusal::INVALID_INPUT, 'code' => self::ERR_ZONE_NOT_OWNED];
            }
        }
        foreach ($zoneDecisions as $decision) {
            $zoneId = (int)$decision['zid'];
            if ($decision['target'] === 'delete' && !$this->permissions->canDeleteZoneById($actingUserId, $zoneId)) {
                return ['success' => false, 'message' => 'You do not have permission to delete zone ' . $zoneId, 'refusal' => Refusal::FORBIDDEN, 'code' => self::ERR_ZONE_DELETE_FORBIDDEN];
            }
            // A zone handed to the user being deleted would go with them
            if ($decision['target'] === 'new_owner' && (int)($decision['newowner'] ?? 0) === $userId) {
                return ['success' => false, 'message' => 'Cannot transfer zones to the user being deleted.', 'refusal' => Refusal::INVALID_INPUT, 'code' => self::ERR_TRANSFER_TARGET];
            }
            if ($decision['target'] === 'new_owner' && !$this->permissions->canEditZoneMeta($actingUserId, $zoneId)) {
                return ['success' => false, 'message' => 'You do not have permission to reassign zone ' . $zoneId, 'refusal' => Refusal::FORBIDDEN, 'code' => self::ERR_ZONE_META_FORBIDDEN];
            }
        }

        $zonesByNewOwner = [];
        foreach ($zoneDecisions as $decision) {
            if ($decision['target'] === 'new_owner') {
                $zonesByNewOwner[(int)($decision['newowner'] ?? 0)][] = (int)$decision['zid'];
            }
        }

        // Reassignments go first and all at once, so a refusal comes before any zone is deleted
        $failure = null;
        $reassign = function () use ($zonesByNewOwner, $userId, &$failure): bool {
            // Ascending zone order, so two requests locking overlapping zones queue instead of deadlocking
            $reassignments = [];
            foreach ($zonesByNewOwner as $newOwnerId => $zoneIds) {
                foreach ($zoneIds as $zoneId) {
                    $reassignments[] = [$zoneId, $newOwnerId];
                }
            }
            usort($reassignments, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
            foreach ($reassignments as [$zoneId, $newOwnerId]) {
                $result = $this->domainManager->handOverZone($zoneId, $userId, $newOwnerId);
                if (!$result->success) {
                    $failure = $result;
                    return false;
                }
            }
            return true;
        };
        $reassigned = $this->ownershipLimit !== null
            ? $this->ownershipLimit->reassignZones($zonesByNewOwner, $reassign)
            : $reassign();
        if ($reassigned instanceof ZoneLimitBreach) {
            return ['success' => false, 'message' => $reassigned->message(), 'refusal' => Refusal::CONFLICT, 'code' => self::ERR_ZONE_LIMIT, 'zone_limit' => $reassigned];
        }
        if ($failure instanceof ZoneWriteResult) {
            if ($failure->limitBreach !== null) {
                $breach = $failure->limitBreach;
                return ['success' => false, 'message' => $breach->message(), 'refusal' => Refusal::CONFLICT, 'code' => self::ERR_ZONE_LIMIT, 'zone_limit' => $breach];
            }
            return ['success' => false, 'message' => (string)$failure->message, 'refusal' => $failure->refusal ?? Refusal::BACKEND_FAILURE, 'code' => self::ERR_ZONE_WRITE];
        }
        foreach ($zonesByNewOwner as $zoneIds) {
            foreach ($zoneIds as $zoneId) {
                $this->permissions->forgetZone($zoneId);
            }
        }

        foreach ($zoneDecisions as $decision) {
            if ($decision['target'] !== 'delete') {
                continue;
            }
            // Permission was checked above; the zone service deletes keys, comments,
            // records and metadata with the zone, as the web and API deletes do
            $deleted = $this->zones->deleteZone((int)$decision['zid']);
            if (!$deleted['success']) {
                return ['success' => false, 'message' => $deleted['message'], 'refusal' => $deleted['refusal'] ?? Refusal::BACKEND_FAILURE, 'code' => self::ERR_ZONE_WRITE];
            }
        }

        $released = $this->releaseAccountsOfLeftZones($userId, $zoneDecisions);

        // Row cleanup (auth links, preferences, MFA, memberships, templates) is shared with the API.
        try {
            $deleted = $this->deleteUnlessLastAdmin($userId, $actingUserId);
        } catch (\Throwable $e) {
            $this->restoreAccounts($released);
            throw $e;
        }
        if (is_array($deleted) || !$deleted) {
            $this->restoreAccounts($released);
        }
        if (is_array($deleted)) {
            return $deleted;
        }
        if (!$deleted) {
            return ['success' => false, 'message' => 'Failed to delete user', 'refusal' => Refusal::BACKEND_FAILURE, 'code' => self::ERR_WRITE];
        }

        return ['success' => true, 'message' => 'User deleted successfully', 'zones_affected' => count($zoneDecisions)];
    }

    /**
     * Zones the deleted user owned and that stay behind get the PowerDNS account of their next
     * owner, or none. It runs before the rows go: the API backend finds the zone through them.
     *
     * @param list<array<string, mixed>> $zoneDecisions
     * @return list<int> Zones whose account was pushed
     */
    private function releaseAccountsOfLeftZones(int $userId, array $zoneDecisions): array
    {
        if ($this->accountSync === null || !$this->accountSync->isEnabled()) {
            return [];
        }

        // A handed-over zone is re-synced too: in SQL mode the deleted user stays its oldest owner row
        $deleting = array_map(
            static fn(array $decision): int => (int)$decision['zid'],
            array_filter($zoneDecisions, static fn(array $decision): bool => $decision['target'] === 'delete')
        );
        $released = [];
        foreach ($this->userRepository->getUserZones($userId) as $zone) {
            $zoneId = (int)($zone['domain_id'] ?? 0) ?: (int)($zone['id'] ?? 0);
            if ($zoneId === 0 || in_array($zoneId, $deleting, true)) {
                continue;
            }
            try {
                $this->accountSync->syncZoneAccount($zoneId, $userId);
                $released[] = $zoneId;
            } catch (\Throwable $e) {
                $this->logFailure('release the account of zone ' . $zoneId, $e);
            }
        }

        return $released;
    }

    /**
     * The delete did not happen, so the user still owns these zones: count them again.
     *
     * @param list<int> $zoneIds
     */
    private function restoreAccounts(array $zoneIds): void
    {
        foreach ($zoneIds as $zoneId) {
            try {
                $this->accountSync?->syncZoneAccount($zoneId);
            } catch (\Throwable $e) {
                $this->logFailure('restore the account of zone ' . $zoneId, $e);
            }
        }
    }

    /**
     * Why the user cannot be deleted at all, or null: unknown, or the last super admin.
     *
     * @return array{success: false, message: string, refusal: Refusal, code: string}|null
     */
    private function deleteRefusal(int $userId): ?array
    {
        if (!$this->userExists($userId)) {
            return ['success' => false, 'message' => 'User not found', 'refusal' => Refusal::NOT_FOUND, 'code' => self::ERR_NOT_FOUND];
        }

        return $this->lastAdminDeleteRefusal($userId);
    }

    /**
     * The last super admin cannot go, or nobody could administer the system.
     *
     * @return array{success: false, message: string, refusal: Refusal, code: string}|null
     */
    private function lastAdminDeleteRefusal(int $userId): ?array
    {
        if ($this->userRepository->isLastUberuser($userId)) {
            return [
                'success' => false,
                'message' => 'Cannot delete the last remaining super admin user. At least one super admin must exist in the system.',
                'refusal' => Refusal::CONFLICT,
                'code' => self::ERR_LAST_ADMIN,
            ];
        }

        return null;
    }

    /**
     * Repeats the last-admin check in the transaction that deletes, so two deletes cannot both pass.
     * The acting user inherits the templates the deleted user shares with groups.
     *
     * @return array{success: false, message: string, refusal: Refusal, code: string}|bool
     */
    private function deleteUnlessLastAdmin(int $userId, ?int $actingUserId = null): array|bool
    {
        return $this->underUberuserLock(
            fn(): array|bool => $this->lastAdminDeleteRefusal($userId) ?? $this->userRepository->deleteUser($userId, $actingUserId)
        );
    }

    /**
     * Runs a last-admin check and the write it protects in one transaction. The work returns a
     * refusal array, or the write result; only true commits.
     *
     * @param callable(): (array|bool) $work
     * @return array|bool
     */
    private function underUberuserLock(callable $work): array|bool
    {
        return (new LastSuperAdminGuard($this->userRepository, $this->transaction))->underLock($work);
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
                'refusal' => Refusal::NOT_FOUND
            ];
        }

        // Reject group-type templates for users, matching createUser/updateUser.
        if (!$this->permissionTemplateExists($permTemplId, 'user')) {
            return [
                'success' => false,
                'message' => 'Permission template not found',
                'refusal' => Refusal::INVALID_INPUT
            ];
        }

        // Guard against demoting the last active super admin: if this user is the
        // only remaining ueberuser and the new template drops that permission, the
        // system would be left with zero super admins. Check and write share a transaction.
        // A database exception propagates so the caller logs it instead of handing it to the client
        $assigned = $this->underUberuserLock(function () use ($userId, $permTemplId) {
            if (
                $this->userRepository->isLastUberuser($userId)
                && !$this->userRepository->templateGrantsUberuser($permTemplId)
                && !$this->userRepository->holdsUberuserThroughGroup($userId)
            ) {
                return [
                    'success' => false,
                    'message' => 'Cannot remove super admin from the last remaining super admin user. At least one active super admin must exist in the system.',
                    'refusal' => Refusal::CONFLICT
                ];
            }

            return $this->userRepository->assignPermissionTemplate($userId, $permTemplId);
        });
        if (is_array($assigned)) {
            return $assigned;
        }
        if (!$assigned) {
            return [
                'success' => false,
                'message' => 'Failed to assign permission template',
                'refusal' => Refusal::BACKEND_FAILURE
            ];
        }
        $this->permissions->forgetUser($userId);

        return [
            'success' => true,
            'message' => 'Permission template assigned successfully'
        ];
    }

    /** The exception text can hold SQL details, so it goes to the log and the caller gets a plain message */
    private function logFailure(string $action, \Throwable $e): void
    {
        $this->logger->error('Failed to {action}: {class}: {message}', [
            'action' => $action,
            'class' => get_class($e),
            'message' => $e->getMessage(),
        ]);
    }

    /** The error for a request that asks for LDAP while it is disabled, or null. */
    private function useLdapError(?bool $useLdap): ?array
    {
        if ($useLdap === true && !$this->ldapEnabled) {
            return [
                'success' => false,
                'message' => 'LDAP authentication is not enabled',
                'refusal' => Refusal::INVALID_INPUT,
                'code' => self::ERR_INVALID_LDAP,
            ];
        }

        return null;
    }

    /**
     * @return array{success: false, message: string, refusal: Refusal, code: string}|null
     */
    private function useRemoteUserError(?bool $useLdap, ?bool $useRemoteUser): ?array
    {
        if ($useRemoteUser !== true) {
            return null;
        }

        $message = match (true) {
            !$this->remoteUserEnabled => 'Web server authentication is not enabled',
            $useLdap === true => 'An account cannot use LDAP and web server authentication at once',
            default => null,
        };

        return $message === null ? null : [
            'success' => false,
            'message' => $message,
            'refusal' => Refusal::INVALID_INPUT,
            'code' => self::ERR_INVALID_AUTH_METHOD,
        ];
    }

    /**
     * Whether a username has no leading or trailing whitespace and no control characters.
     * Such names look like another account's and fall outside what lookups match.
     */
    public static function isCleanUsername(string $username): bool
    {
        return preg_match('/^[\s\p{Z}]|[\s\p{Z}]$|\p{Cc}/u', $username) === 0;
    }

    /**
     * A username with the characters isCleanUsername() refuses taken out of it: control
     * characters everywhere, whitespace at both ends.
     */
    public static function cleanUsername(string $username): string
    {
        $stripped = preg_replace('/\p{Cc}/u', '', $username);

        return (string)preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', (string)$stripped);
    }

    /** @return array{success: false, message: string, refusal: Refusal, code: string} */
    private function usernameUnclean(): array
    {
        return [
            'success' => false,
            'message' => 'Username must not start or end with whitespace or contain control characters',
            'refusal' => Refusal::INVALID_INPUT,
            'code' => self::ERR_USERNAME_REQUIRED,
        ];
    }

    /**
     * Whether adoption would hand zones to a user of this name: an ownerless zone carries it as
     * its account, or an autoprimary does. Such a name is for the account's real user to take,
     * and an administrator may create that user.
     */
    private function accountNameClaimed(string $username, ?int $actingUserId): bool
    {
        if (!$this->adoptsZoneOwnerFromAccount || ($actingUserId !== null && $this->permissions->isAdmin($actingUserId))) {
            return false;
        }
        if ($this->accountSync?->hasOwnerlessZoneWithAccount($username)) {
            return true;
        }
        foreach ($this->supermasters?->getSupermasters() ?? [] as $supermaster) {
            if ($supermaster['account'] === $username) {
                return true;
            }
        }

        return false;
    }

    /** @return array{success: false, message: string, refusal: Refusal, code: string} */
    private function usernameClaimed(): array
    {
        return [
            'success' => false,
            'message' => 'Username matches the account of zones or autoprimaries that have no owner yet',
            'refusal' => Refusal::CONFLICT,
            'code' => self::ERR_USERNAME_CLAIMED,
        ];
    }

    private function usernameExists(): array
    {
        return [
            'success' => false,
            'message' => 'Username already exists',
            'refusal' => Refusal::CONFLICT,
            'code' => self::ERR_USERNAME_EXISTS,
        ];
    }

    /** Whether a user other than $userId (any user when null) now holds this username. */
    private function usernameTakenByAnother(?string $username, ?int $userId): bool
    {
        if ($username === null || $username === '') {
            return false;
        }

        try {
            $existing = $this->userRepository->getUserByUsername($username);
        } catch (Exception) {
            return false;
        }

        return $existing !== null && (int)$existing['id'] !== $userId;
    }

    private function templateNotFound(): array
    {
        return [
            'success' => false,
            'message' => 'Permission template not found',
            'refusal' => Refusal::INVALID_INPUT,
            'code' => self::ERR_TEMPLATE_NOT_FOUND,
        ];
    }

    /** First policy violation as a 400 result, or null when the password passes. */
    private function passwordPolicyError(#[\SensitiveParameter] string $password): ?array
    {
        $errors = $this->passwordPolicy->validatePassword($password);
        if ($errors === []) {
            return null;
        }

        return [
            'success' => false,
            'message' => $errors[0],
            'refusal' => Refusal::INVALID_INPUT,
            'code' => self::ERR_PASSWORD_POLICY,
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
    private function invalidEmailError(string $email): ?array
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            return null;
        }
        return [
            'success' => false,
            'message' => 'Invalid email address',
            'refusal' => Refusal::INVALID_INPUT,
            'code' => self::ERR_INVALID_EMAIL,
        ];
    }

    /**
     * Reject field values longer than their database column so an over-long value
     * returns a clear 400 instead of surfacing as a database truncation 500.
     * Returns a service error array on the first offending field, or null.
     */
    private function validateFieldLengths(?string $username, ?string $fullname, ?string $email, ?string $description): ?array
    {
        $limits = ['username' => [$username, 64], 'fullname' => [$fullname, 255], 'email' => [$email, 255], 'description' => [$description, 1024]];
        foreach ($limits as $field => [$value, $max]) {
            if ($value !== null && !mb_check_encoding($value, 'UTF-8')) {
                return [
                    'success' => false,
                    'message' => ucfirst($field) . ' contains invalid characters',
                    'refusal' => Refusal::INVALID_INPUT,
                    'code' => self::ERR_FIELD_LENGTH,
                ];
            }
            if ($value !== null && mb_strlen($value) > $max) {
                return [
                    'success' => false,
                    'message' => ucfirst($field) . " must not exceed $max characters",
                    'refusal' => Refusal::INVALID_INPUT,
                    'code' => self::ERR_FIELD_LENGTH,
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
     */
    private function validateFieldsNotEmpty(?string $username): ?array
    {
        if ($username !== null && trim($username) === '') {
            return [
                'success' => false,
                'message' => 'Username cannot be empty',
                'refusal' => Refusal::INVALID_INPUT,
                'code' => self::ERR_USERNAME_REQUIRED,
            ];
        }
        return null;
    }
}
