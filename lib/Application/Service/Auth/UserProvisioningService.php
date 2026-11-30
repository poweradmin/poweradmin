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

namespace Poweradmin\Application\Service\Auth;

use Poweradmin\Domain\Repository\ExternalIdentityRepositoryInterface;
use Poweradmin\Domain\Repository\UserGroupLookupInterface;
use Poweradmin\Domain\Repository\UserGroupMemberRepositoryInterface;
use Poweradmin\Domain\Repository\UserRepositoryInterface;
use Poweradmin\Domain\ValueObject\UserInfoInterface;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Infrastructure\Logger\ClassContextLogger;
use Psr\Log\LoggerInterface;
use Poweradmin\Domain\Enum\AuthMethod;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\UberuserChange;
use Poweradmin\Domain\Service\User\FullName;
use Poweradmin\Domain\Service\User\LastSuperAdminGuard;
use Poweradmin\Domain\Service\User\UserManagementService;

/**
 * Creates or updates the local user for an LDAP, OIDC or SAML login and maps their groups to a permission template.
 */
class UserProvisioningService
{
    // Authentication method constants
    /** Aliases kept for callers; {@see AuthMethod} owns the vocabulary. */
    public const AUTH_METHOD_SQL = AuthMethod::SQL->value;
    public const AUTH_METHOD_LDAP = AuthMethod::LDAP->value;
    public const AUTH_METHOD_OIDC = AuthMethod::OIDC->value;
    public const AUTH_METHOD_SAML = AuthMethod::SAML->value;
    public const AUTH_METHOD_REMOTE_USER = AuthMethod::REMOTE_USER->value;

    /** users.fullname and users.email are varchar(255). */
    private const MAX_FULLNAME_LENGTH = 255;
    private const MAX_EMAIL_LENGTH = 255;

    /** Methods with an identity link table; LDAP identity is the username itself. */
    private const LINKABLE_AUTH_METHODS = [self::AUTH_METHOD_OIDC, self::AUTH_METHOD_SAML];

    /** Permissions that let an account change other accounts or what they may do; an email match never links these. */
    private const ACCOUNT_ADMIN_PERMISSIONS = [
        Permission::PERM_USER_ADD_NEW,
        Permission::PERM_USER_EDIT_OTHERS,
        Permission::PERM_USER_PASSWD_EDIT_OTHERS,
        Permission::PERM_USER_EDIT_TEMPL_PERM,
        Permission::PERM_TEMPL_PERM_ADD,
        Permission::PERM_TEMPL_PERM_EDIT,
    ];

    private LoggerInterface $logger;
    private ConfigurationInterface $configManager;
    private UserRepositoryInterface $userRepository;
    private ExternalIdentityRepositoryInterface $identities;
    private UserGroupLookupInterface $groups;
    private UserGroupMemberRepositoryInterface $groupMembers;
    private LastSuperAdminGuard $superAdminGuard;

    public function __construct(
        ConfigurationInterface $configManager,
        LoggerInterface $logger,
        UserRepositoryInterface $userRepository,
        ExternalIdentityRepositoryInterface $identities,
        UserGroupLookupInterface $groups,
        UserGroupMemberRepositoryInterface $groupMembers,
        ?LastSuperAdminGuard $superAdminGuard = null
    ) {
        $this->logger = ClassContextLogger::for($logger, self::class);

        $this->configManager = $configManager;
        $this->userRepository = $userRepository;
        $this->identities = $identities;
        $this->groups = $groups;
        $this->groupMembers = $groupMembers;
        $this->superAdminGuard = $superAdminGuard ?? new LastSuperAdminGuard($userRepository);
    }

    /**
     * Sync an already-matched user from external auth data. Identity fields,
     * template mapping and group membership are driven by the auth method's
     * config section; nothing is written when the data is unchanged.
     *
     * @return bool False when a provider-assigned template had to be revoked and could not be, so the sign-in must be refused
     */
    public function syncExistingUser(int $userId, UserInfoInterface $userInfo): bool
    {
        return $this->updateExistingUser($userId, $userInfo, $this->determineAuthMethodFromUserInfo($userInfo));
    }

    /**
     * The account id for an external identity, creating or linking it as configured.
     * The id may belong to a disabled account; callers check isActiveUser() before signing in.
     */
    public function provisionUser(UserInfoInterface $userInfo, string $providerId): ?int
    {
        // Determine auth method from the actual UserInfo type being used
        $authMethod = $this->determineAuthMethodFromUserInfo($userInfo);
        $this->logger->info('Starting user provisioning for {method} user: {username}', [
            'method' => strtoupper($authMethod),
            'username' => $userInfo->getUsername()
        ]);

        if (!$userInfo->isValid()) {
            $this->logger->warning('Invalid OIDC user info provided for provisioning: {details}', [
                'details' => [
                    'username' => $userInfo->getUsername(),
                    'email' => $userInfo->getEmail(),
                    'subject' => $userInfo->getSubject()
                ]
            ]);
            return null;
        }

        // Before any lookup, so it applies to accounts that are already linked too
        if (!$this->requiredClaimsMatch($userInfo, $authMethod)) {
            return null;
        }

        try {
            // First, try to find existing user by subject (LDAP identity is the
            // username itself - there is no separate link table)
            $existingUserId = match ($authMethod) {
                self::AUTH_METHOD_SAML => $this->findUserBySamlSubject($userInfo->getSubject(), $providerId),
                self::AUTH_METHOD_LDAP => $this->findLdapUserByUsername($userInfo->getUsername()),
                self::AUTH_METHOD_REMOTE_USER => $this->findRemoteUserByUsername($userInfo->getUsername()),
                default => $this->findUserByOidcSubject($userInfo->getSubject(), $providerId),
            };

            if ($existingUserId) {
                $this->logger->info('Found existing user by {method} subject: {subject}', [
                    'method' => strtoupper($authMethod),
                    'subject' => $userInfo->getSubject()
                ]);
                // A refused login must not write provider data onto the disabled account
                if ($this->userRepository->isActiveUser($existingUserId) && !$this->updateExistingUser($existingUserId, $userInfo, $authMethod)) {
                    return null;
                }
                return $existingUserId;
            }

            // Try to find by email if email linking is enabled
            $authConfig = $this->getAuthMethodConfig($authMethod);
            if (
                in_array($authMethod, self::LINKABLE_AUTH_METHODS, true)
                && ($authConfig['link_by_email'] ?? true)
                && !empty($userInfo->getEmail())
                && $this->emailClaimIsLinkable($userInfo, $authConfig)
            ) {
                $existingUserId = $this->findUserByEmail($userInfo->getEmail());

                if ($existingUserId !== null && $this->userHoldsSuperuserPermission($existingUserId)) {
                    // An address is not proof of identity, so it may never hand out
                    // the account that can rewrite every zone and every other user.
                    $this->logger->warning(
                        'Refusing to link {method} identity to superuser account {id} by email',
                        ['method' => strtoupper($authMethod), 'id' => $existingUserId]
                    );
                    $existingUserId = null;
                }

                if ($existingUserId !== null && $this->userIsLinkedToAnotherSubject($existingUserId, $providerId, $authMethod)) {
                    // The account already belongs to a different identity at this provider;
                    // a matching address must not re-point the link and lock that identity out.
                    $this->logger->warning(
                        'Refusing to link {method} identity to account {id} by email: the account is already linked to another subject at provider {provider}; if the provider changed the subject, delete that link row so the next login re-links',
                        ['method' => strtoupper($authMethod), 'id' => $existingUserId, 'provider' => $providerId]
                    );
                    $existingUserId = null;
                }

                if ($existingUserId !== null && $this->accountSignsInExternally($existingUserId)) {
                    // An LDAP or header account keeps its own sign-in; an address the user may control in the
                    // directory is not proof of the identity, and linking would let both sign-ins share the account.
                    $this->logger->warning(
                        'Refusing {method} sign-in: its email matches account {id}, which signs in through LDAP or a remote-user header; link it by deleting the account or clearing its address',
                        ['method' => strtoupper($authMethod), 'id' => $existingUserId]
                    );
                    return null;
                }

                if ($existingUserId !== null && $this->accountHasLocalPassword($existingUserId)) {
                    // Whoever set this address on a password account (its owner, or a user creator) could sign in
                    // with that password as this identity; auto-provisioning instead would duplicate the address.
                    $this->logger->warning(
                        'Refusing {method} sign-in: its email matches account {id}, which signs in with a local password; clear that password or the address to let the identity link',
                        ['method' => strtoupper($authMethod), 'id' => $existingUserId]
                    );
                    return null;
                }

                if ($existingUserId !== null && $this->userHoldsAccountAdminPermission($existingUserId)) {
                    // Rights over other users or permission templates lead to superuser in a few steps.
                    $this->logger->warning(
                        'Refusing to link {method} identity to account {id} by email: the account can manage users or permission templates',
                        ['method' => strtoupper($authMethod), 'id' => $existingUserId]
                    );
                    $existingUserId = null;
                }

                if ($existingUserId) {
                    $this->logger->info('Found existing user by email: {email}', ['email' => $userInfo->getEmail()]);
                    if (!array_key_exists('email_verified', $userInfo->getRawData())) {
                        // Allowed by default, but only as safe as the provider's control over
                        // who may set which address; require_verified_email closes this path.
                        $this->logger->warning(
                            'Matched {method} identity to existing account {id} by email although the provider sent no email_verified claim; set require_verified_email to refuse such matches',
                            ['method' => strtoupper($authMethod), 'id' => $existingUserId]
                        );
                    }
                    $this->linkIdentity($existingUserId, $userInfo, $providerId, $authMethod);
                    if (!$this->updateExistingUser($existingUserId, $userInfo, $authMethod)) {
                        return null;
                    }
                    return $existingUserId;
                }

                // Hand back a disabled match so the caller refuses it, rather than
                // auto-provisioning a fresh active account for the same person.
                $disabledUserId = $this->userRepository->findInactiveUserIdByEmail($userInfo->getEmail());
                if ($disabledUserId !== null) {
                    $this->logger->warning('{method} identity matches disabled account {id} by email', [
                        'method' => strtoupper($authMethod),
                        'id' => $disabledUserId
                    ]);
                    return $disabledUserId;
                }
            }

            // Create new user if auto-provisioning is enabled
            if ($authConfig['auto_provision'] ?? true) {
                return $this->createNewUser($userInfo, $providerId, $authMethod);
            }

            $this->logger->warning(
                'User not found and auto-provisioning disabled: {username}',
                ['username' => $userInfo->getUsername()]
            );
            return null;
        } catch (\Exception $e) {
            $this->logger->error('Error provisioning OIDC user {username}: {error}', [
                'username' => $userInfo->getUsername(),
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    private function findUserByOidcSubject(string $subject, string $providerId): ?int
    {
        try {
            $this->logger->info('Looking for existing user by OIDC subject: {subject} and provider: {provider}', [
                'subject' => $subject,
                'provider' => $providerId
            ]);

            $userId = $this->identities->findUserIdByOidcSubject($subject, $providerId);

            if ($userId !== null) {
                // Verify the user actually exists in the users table
                if ($this->userRepository->getUserById($userId) !== null) {
                    $this->logger->info('Found existing user by OIDC subject, user ID: {userId}', ['userId' => $userId]);
                    return $userId;
                } else {
                    $this->logger->warning('Found OIDC link for user ID {userId} but user no longer exists, cleaning up orphaned record', ['userId' => $userId]);
                    $this->cleanupOrphanedOidcLinks($subject, $providerId);
                }
            } else {
                $this->logger->info('No existing user found by OIDC subject');
            }

            return null;
        } catch (\Exception $e) {
            $this->logger->error('Error finding user by OIDC subject (table may not exist): {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    private function findLdapUserByUsername(string $username): ?int
    {
        $user = $this->userRepository->findByUsername($username);

        return $user !== null && $user->isLdapUser() ? $user->getId() : null;
    }

    /**
     * Only an account already set to web server sign-in matches, so the web server
     * can never take over a local, LDAP or SSO account that shares the name.
     */
    private function findRemoteUserByUsername(string $username): ?int
    {
        $user = $this->userRepository->findByUsername($username);
        if ($user === null) {
            return null;
        }

        $profile = $this->userRepository->getProvisioningProfile($user->getId());

        return ($profile['auth_method'] ?? null) === self::AUTH_METHOD_REMOTE_USER ? $user->getId() : null;
    }

    /**
     * Record the external identity for methods that keep a link table.
     * LDAP is a no-op: its identity is the username itself.
     */
    private function linkIdentity(int $userId, UserInfoInterface $userInfo, string $providerId, string $authMethod): void
    {
        if (!in_array($authMethod, self::LINKABLE_AUTH_METHODS, true)) {
            return;
        }

        $this->logger->info('Linking {method} identity to user ID: {userId}', ['method' => strtoupper($authMethod), 'userId' => $userId]);
        if ($authMethod === self::AUTH_METHOD_SAML) {
            $this->linkSamlToExistingUser($userId, $userInfo, $providerId);
        } else {
            $this->linkOidcToExistingUser($userId, $userInfo, $providerId);
        }
    }

    /**
     * Whether the user already holds a link at this provider. Only called after the
     * subject lookup missed, so any stored subject belongs to a different identity.
     * Fails closed: a lookup error counts as linked.
     */
    private function userIsLinkedToAnotherSubject(int $userId, string $providerId, string $authMethod): bool
    {
        try {
            $subject = $authMethod === self::AUTH_METHOD_SAML
                ? $this->identities->findSamlSubjectByUserId($userId, $providerId)
                : $this->identities->findOidcSubjectByUserId($userId, $providerId);
        } catch (\Exception $e) {
            $this->logger->error('Error checking existing identity link for user {id}: {error}', ['id' => $userId, 'error' => $e->getMessage()]);
            return true;
        }

        return $subject !== null;
    }

    /**
     * Decide whether the provider's email claim may be used to match an account.
     *
     * OpenID Connect defines email_verified so a relying party can tell whether
     * the provider actually confirmed the address; a provider that says "false"
     * is stating the address is attacker-settable. SAML has no equivalent claim,
     * so an absent value stays permissive and the superuser rule carries the load,
     * unless require_verified_email asks for the claim to be present and true.
     *
     * @param array<string, mixed> $authConfig
     */
    private function emailClaimIsLinkable(UserInfoInterface $userInfo, array $authConfig): bool
    {
        $claims = $userInfo->getRawData();
        if (!array_key_exists('email_verified', $claims)) {
            if ($authConfig['require_verified_email'] ?? false) {
                $this->logger->warning(
                    'Provider sent no email_verified claim and require_verified_email is on; skipping email-based account linking for {email}',
                    ['email' => $userInfo->getEmail()]
                );
                return false;
            }

            return true;
        }

        $verified = $claims['email_verified'];
        // SAML attribute bags wrap every value in an array; OIDC sends it bare.
        if (is_array($verified)) {
            $verified = $verified[0] ?? null;
        }

        // Providers serialize this as bool, "true"/"false", or 1/0.
        $isVerified = filter_var($verified, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;

        if (!$isVerified) {
            $this->logger->warning(
                'Provider reported email_verified=false; skipping email-based account linking for {email}',
                ['email' => $userInfo->getEmail()]
            );
        }

        return $isVerified;
    }

    /**
     * A sign-in must not move an account onto an address another account holds, or one
     * the provider has not verified when require_verified_email is on.
     *
     * @param array<string, mixed> $authConfig
     */
    private function mayCopyProviderEmail(int $userId, string $email, UserInfoInterface $userInfo, array $authConfig): bool
    {
        if (!$this->emailFitsColumn($email)) {
            $this->logger->warning('Not syncing email to user {userId}: the address is longer than {max} characters', [
                'userId' => $userId,
                'max' => self::MAX_EMAIL_LENGTH
            ]);
            return false;
        }

        if (($authConfig['require_verified_email'] ?? false) && !$this->claimsEmailVerified($userInfo)) {
            $this->logger->warning('Not syncing email {email} to user {userId}: require_verified_email is on and the provider did not confirm it', [
                'email' => $email,
                'userId' => $userId
            ]);
            return false;
        }

        if ($this->userRepository->emailUsedByOtherUser($userId, $email)) {
            $this->logger->warning('Not syncing email {email} to user {userId}: another account already uses it', [
                'email' => $email,
                'userId' => $userId
            ]);
            return false;
        }

        return true;
    }

    private function claimsEmailVerified(UserInfoInterface $userInfo): bool
    {
        $claims = $userInfo->getRawData();
        if (!array_key_exists('email_verified', $claims)) {
            return false;
        }

        $verified = $claims['email_verified'];
        if (is_array($verified)) {
            $verified = $verified[0] ?? null;
        }

        return (filter_var($verified, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false) === true;
    }

    /**
     * Check whether an account carries user_is_ueberuser, directly or via a group.
     */
    private function userHoldsSuperuserPermission(int $userId): bool
    {
        try {
            return $this->userRepository->hasAdminPermission($userId);
        } catch (\Exception $e) {
            // Fail closed: an unreadable permission state must not permit linking.
            $this->logger->error('Error checking superuser permission: {error}', ['error' => $e->getMessage()]);
            return true;
        }
    }

    /**
     * Check whether an account may manage other users or permission templates, directly or via a group.
     */
    private function userHoldsAccountAdminPermission(int $userId): bool
    {
        try {
            $held = $this->userRepository->getUserPermissions($userId);
        } catch (\Exception $e) {
            // Fail closed: an unreadable permission state must not permit linking.
            $this->logger->error('Error checking account permissions: {error}', ['error' => $e->getMessage()]);
            return true;
        }

        return array_intersect($held, self::ACCOUNT_ADMIN_PERMISSIONS) !== [];
    }

    private function accountSignsInExternally(int $userId): bool
    {
        try {
            $method = $this->userRepository->getProvisioningProfile($userId)['auth_method'] ?? null;
        } catch (\Exception $e) {
            // Fail closed: an unreadable account must not be linked
            $this->logger->error('Error checking account auth method: {error}', ['error' => $e->getMessage()]);
            return true;
        }

        return in_array($method, [self::AUTH_METHOD_LDAP, self::AUTH_METHOD_REMOTE_USER], true);
    }

    private function accountHasLocalPassword(int $userId): bool
    {
        try {
            return $this->userRepository->hasLocalPassword($userId);
        } catch (\Exception $e) {
            // Fail closed: an unreadable account must not be linked
            $this->logger->error('Error checking local password: {error}', ['error' => $e->getMessage()]);
            return true;
        }
    }

    private function findUserByEmail(string $email): ?int
    {
        try {
            return $this->userRepository->findActiveUserIdByEmail($email);
        } catch (\Exception $e) {
            $this->logger->error('Error finding user by email: {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * The address stored on a new account: blank when another account already holds it, or
     * when require_verified_email is on and the provider did not confirm it. The sign-in proceeds.
     */
    private function emailForNewUser(UserInfoInterface $userInfo, string $authMethod): string
    {
        $email = (string)$userInfo->getEmail();
        if ($email === '') {
            return '';
        }

        if (($this->getAuthMethodConfig($authMethod)['require_verified_email'] ?? false) && !$this->claimsEmailVerified($userInfo)) {
            $this->logger->warning('Not storing email {email} on the new {method} account {username}: require_verified_email is on and the provider did not confirm it', [
                'email' => $email,
                'method' => strtoupper($authMethod),
                'username' => $userInfo->getUsername()
            ]);
            return '';
        }

        if ($this->userRepository->emailUsedByOtherUser(0, $email)) {
            $this->logger->warning('Not storing email {email} on the new {method} account {username}: another account already uses it', [
                'email' => $email,
                'method' => strtoupper($authMethod),
                'username' => $userInfo->getUsername()
            ]);
            return '';
        }

        return $email;
    }

    private function emailFitsColumn(string $email): bool
    {
        return mb_strlen($email, 'UTF-8') <= self::MAX_EMAIL_LENGTH;
    }

    private function limitFullName(string $name): string
    {
        return mb_substr($name, 0, self::MAX_FULLNAME_LENGTH, 'UTF-8');
    }

    private function createNewUser(UserInfoInterface $userInfo, string $providerId, string $authMethod = self::AUTH_METHOD_OIDC): ?int
    {
        try {
            if (!$this->emailFitsColumn((string)$userInfo->getEmail())) {
                $this->logger->error('Cannot auto-provision {method} user {username}: the email address is longer than {max} characters', [
                    'method' => strtoupper($authMethod),
                    'username' => $userInfo->getUsername(),
                    'max' => self::MAX_EMAIL_LENGTH
                ]);
                return null;
            }

            $this->logger->info('Creating new user from {method}: {username}', [
                'method' => strtoupper($authMethod),
                'username' => $userInfo->getUsername()
            ]);

            // Determine permission template based on groups
            $permissionTemplateId = $this->determinePermissionTemplate($userInfo->getGroups(), $authMethod);

            if (!$permissionTemplateId) {
                $this->logger->error('No permission template ID determined for user: {username}', ['username' => $userInfo->getUsername()]);
                return null;
            }

            $this->logger->info('Permission template ID determined: {templateId}', ['templateId' => $permissionTemplateId]);

            // LDAP and web server logins authenticate by exact username, so a suffixed
            // variant would never be matched again - fail instead of uniquifying.
            $username = $userInfo->getUsername();
            if ($authMethod === self::AUTH_METHOD_LDAP || $authMethod === self::AUTH_METHOD_REMOTE_USER) {
                // Sign-in matches the name exactly, so a cleaned copy would never be found again
                if (!UserManagementService::isCleanUsername($username)) {
                    $this->logger->error('Cannot auto-provision {method} user {username}: the username has surrounding whitespace or control characters', [
                        'method' => strtoupper($authMethod),
                        'username' => $username
                    ]);
                    return null;
                }
                if ($this->usernameExists($username)) {
                    $this->logger->error('Cannot auto-provision {method} user {username}: username is taken by another account', [
                        'method' => strtoupper($authMethod),
                        'username' => $username
                    ]);
                    return null;
                }
            } else {
                // Single sign-on accounts are found by the provider's subject, so the name only needs cleaning
                $username = UserManagementService::cleanUsername($username);
                if ($username === '') {
                    $this->logger->error('Cannot auto-provision {method} user: the username is empty once cleaned', ['method' => strtoupper($authMethod)]);
                    return null;
                }
                $username = $this->ensureUniqueUsername($username);
            }
            $this->logger->info('Final username for creation: {username}', ['username' => $username]);

            $email = $this->emailForNewUser($userInfo, $authMethod);

            // Log all the data that will be inserted
            $userData = [
                'username' => $username,
                'password' => '',
                'fullname' => $this->limitFullName(FullName::plain((string)($userInfo->getDisplayName() ?: $userInfo->getFullName()))),
                'email' => $email,
                'description' => 'Created via ' . strtoupper($authMethod) . ' from ' . $providerId,
                'active' => 1,
                'perm_templ' => $permissionTemplateId
            ];
            $this->logger->info('User data to be inserted: {userData}', ['userData' => $userData]);

            $userId = $this->userRepository->createProvisionedUser([
                'username' => $username,
                'fullname' => $userData['fullname'],
                'email' => $userData['email'],
                'description' => $userData['description'],
                'perm_templ' => $permissionTemplateId,
                'perm_templ_source' => $authMethod, // Template ownership: only this provider may revoke it later
                'use_ldap' => $authMethod === self::AUTH_METHOD_LDAP ? 1 : 0,
                'auth_method' => $authMethod,
            ]);
            $this->logger->info('User INSERT successful, new user ID: {userId}', ['userId' => $userId]);

            $this->linkIdentity($userId, $userInfo, $providerId, $authMethod);

            // Apply group membership based on external groups
            $this->applyGroupMembership($userId, $userInfo->getGroups(), $authMethod);

            $this->logger->info('Successfully created new user: {username} with ID: {id}', [
                'username' => $username,
                'id' => $userId
            ]);

            return $userId;
        } catch (\Exception $e) {
            $this->logger->error('Error creating new {method} user: {error} at {origin}', [
                'method' => strtoupper($authMethod),
                'error' => $e->getMessage(),
                'origin' => $e->getFile() . ':' . $e->getLine()
            ]);
            return null;
        }
    }

    private function updateExistingUser(int $userId, UserInfoInterface $userInfo, string $authMethod = self::AUTH_METHOD_OIDC): bool
    {
        // Set once a revocation is due: failing to apply it then refuses the sign-in
        $revocationDue = false;
        $groupsUnreadable = false;
        try {
            $updates = [];

            $current = $this->userRepository->getProvisioningProfile($userId);

            // Update user information if configured to sync, skipping unchanged values
            $authConfig = $this->getAuthMethodConfig($authMethod);
            if ($authConfig['sync_user_info'] ?? true) {
                $displayName = $this->limitFullName(FullName::plain((string)$userInfo->getDisplayName()));
                if ($displayName !== '' && $displayName !== ($current['fullname'] ?? null)) {
                    $updates['fullname'] = $displayName;
                }

                $email = $userInfo->getEmail();
                if (!empty($email) && $email !== ($current['email'] ?? null) && $this->mayCopyProviderEmail($userId, $email, $userInfo, $authConfig)) {
                    $updates['email'] = $email;
                }
            }

            // Only update auth_method if it's safe to do so (prevent overwriting LDAP/other methods)
            $currentAuthMethod = isset($current['auth_method']) ? (string)$current['auth_method'] : null;
            if ($currentAuthMethod !== $authMethod && $this->shouldUpdateAuthMethod($currentAuthMethod, $authMethod)) {
                $updates['auth_method'] = $authMethod;
                $this->logger->info('Updating auth_method from {old} to {new} for user {userId}', [
                    'old' => $currentAuthMethod,
                    'new' => $authMethod,
                    'userId' => $userId
                ]);
            } elseif ($currentAuthMethod !== $authMethod) {
                $this->logger->info('Preserving existing auth_method {current} for user {userId} (not overwriting with {new})', [
                    'current' => $currentAuthMethod,
                    'new' => $authMethod,
                    'userId' => $userId
                ]);
            }

            // Update permission template based on current groups
            $newPermissionTemplateId = $this->determinePermissionTemplate($userInfo->getGroups(), $authMethod, false);
            if ($newPermissionTemplateId) {
                if ($newPermissionTemplateId !== (int)($current['perm_templ'] ?? 0) || ($current['perm_templ_source'] ?? '') !== $authMethod) {
                    $updates['perm_templ'] = $newPermissionTemplateId;
                    $updates['perm_templ_source'] = $authMethod;
                }
            } else {
                // Only the provider that assigned the template may revoke it
                // ('sso' is the legacy label from before per-method sources)
                $currentSource = $current['perm_templ_source'] ?? null;
                if ($currentSource === $authMethod || $currentSource === 'sso') {
                    $revocationDue = true;
                    // User previously got template from SSO mapping but no longer matches any group
                    // Fall back to default permission template
                    $defaultTemplateId = $this->getDefaultPermissionTemplateId($authMethod);
                    if ($defaultTemplateId) {
                        $updates['perm_templ'] = $defaultTemplateId;
                        $this->logger->info('Revoked SSO group-mapped template for user {userId}, falling back to default template', [
                            'userId' => $userId
                        ]);
                    } elseif ($this->isMappedTemplate((int)($current['perm_templ'] ?? 0), $authMethod)) {
                        // A template the group mapping grants may not outlive the mapping match
                        $this->logger->warning('Refusing sign-in of user {userId}: the group-mapped template must be revoked but no default template could be resolved', [
                            'userId' => $userId
                        ]);
                        return false;
                    } else {
                        $this->logger->warning('SSO template should be revoked for user {userId} but no default template configured - keeping current template', [
                            'userId' => $userId
                        ]);
                        $revocationDue = false;
                    }
                } else {
                    $this->logger->info('No matching group mapping for user {userId}, keeping admin-assigned permissions unchanged', [
                        'userId' => $userId
                    ]);
                }
            }

            // Grants land before revokes, so super admin moving between the template and a
            // group in one sign-in is not held back by the last-super-admin checks
            try {
                $groupPlan = $this->planGroupMembership($userId, $userInfo->getGroups(), $authMethod);
            } catch (\Exception $e) {
                // Profile and template still sync; the sign-in is refused below, as a stale mapped group cannot be ruled out
                $this->logger->error('Error reading group membership of user {userId}: {error}', ['userId' => $userId, 'error' => $e->getMessage()]);
                $groupPlan = null;
                $groupsUnreadable = true;
            }
            if ($groupPlan !== null) {
                $this->addMappedGroups($userId, $groupPlan);
            }

            // Check and write share the super admin row lock, so two concurrent sign-ins cannot both demote
            $this->superAdminGuard->underLock(function () use ($userId, $updates): bool {
                // A provider mapping must not demote the last super admin; it is retried on the next sign-in
                if (
                    isset($updates['perm_templ'])
                    && $this->userRepository->isLastUberuser($userId)
                    && !$this->userRepository->templateGrantsUberuser((int)$updates['perm_templ'])
                    && !$this->userRepository->holdsUberuserThroughGroup($userId)
                ) {
                    unset($updates['perm_templ'], $updates['perm_templ_source']);
                    $this->logger->warning('Kept the template of user {userId}: changing it would remove the last super admin', [
                        'userId' => $userId
                    ]);
                }

                if (!empty($updates)) {
                    $this->userRepository->updateProvisionedUser($userId, $updates);

                    $this->logger->info('Updated user information and permissions for user ID: {id}', ['id' => $userId]);
                }

                return true;
            });

            // Applied: only a failed group removal below refuses the sign-in now
            $revocationDue = false;

            if ($groupsUnreadable) {
                $this->logger->warning('Refusing sign-in of user {userId}: group membership could not be read', ['userId' => $userId]);
                return false;
            }

            if ($groupPlan !== null && !$this->removeMappedGroups($userId, $groupPlan)) {
                $this->logger->warning('Refusing sign-in of user {userId}: a mapped group could not be removed', ['userId' => $userId]);
                return false;
            }
        } catch (\Exception $e) {
            $this->logger->error('Error updating existing user: {error}', ['error' => $e->getMessage()]);

            return !$revocationDue && !$groupsUnreadable;
        }

        return true;
    }

    private function linkOidcToExistingUser(int $userId, UserInfoInterface $userInfo, string $providerId): void
    {
        try {
            $this->identities->linkOidc($userId, $providerId, $userInfo->getSubject(), $userInfo->getUsername(), $userInfo->getEmail());

            $this->logger->info('Linked external identity to user ID: {id}', ['id' => $userId]);
        } catch (\Exception $e) {
            $this->logger->error('Error linking external identity: {error}', ['error' => $e->getMessage()]);
        }
    }

    private function findUserBySamlSubject(string $subject, string $providerId): ?int
    {
        try {
            $this->logger->info('Looking for existing user by SAML subject: {subject} and provider: {provider}', [
                'subject' => $subject,
                'provider' => $providerId
            ]);

            $userId = $this->identities->findUserIdBySamlSubject($subject, $providerId);

            if ($userId !== null) {
                // Verify the user actually exists in the users table
                if ($this->userRepository->getUserById($userId) !== null) {
                    $this->logger->info('Found existing user by SAML subject, user ID: {userId}', ['userId' => $userId]);
                    return $userId;
                } else {
                    $this->logger->warning('Found SAML link for user ID {userId} but user no longer exists, cleaning up orphaned record', ['userId' => $userId]);
                    $this->cleanupOrphanedSamlLinks($subject, $providerId);
                }
            } else {
                $this->logger->info('No existing user found by SAML subject');
            }

            return null;
        } catch (\Exception $e) {
            $this->logger->error('Error finding user by SAML subject (table may not exist): {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    private function linkSamlToExistingUser(int $userId, UserInfoInterface $userInfo, string $providerId): void
    {
        try {
            $this->identities->linkSaml($userId, $providerId, $userInfo->getSubject(), $userInfo->getUsername(), $userInfo->getEmail());

            $this->logger->info('Linked SAML identity to user ID: {id}', ['id' => $userId]);
        } catch (\Exception $e) {
            $this->logger->error('Error linking SAML identity: {error}', ['error' => $e->getMessage()]);
        }
    }


    private function determinePermissionTemplate(array $groups, string $authMethod = self::AUTH_METHOD_OIDC, bool $useDefaultFallback = true): ?int
    {
        $this->logger->debug('Determining permission template for groups: {groups}', ['groups' => $groups]);

        $permissionTemplateMapping = $this->configManager->get($authMethod, 'permission_template_mapping', []);
        $this->logger->debug('Available permission template mappings: {mappings}', ['mappings' => $permissionTemplateMapping]);

        // Check if user's groups match any configured mappings
        foreach ($permissionTemplateMapping as $groupName => $templateName) {
            if ($this->groupMatches((string)$groupName, $groups)) {
                $this->logger->info('Found matching group: {group}', ['group' => $groupName]);
                $templateId = $this->findPermissionTemplateByName($templateName, $authMethod);
                if ($templateId) {
                    $this->logger->info('Mapped OIDC group {group} to permission template: {template} (ID: {id})', [
                        'group' => $groupName,
                        'template' => $templateName,
                        'id' => $templateId
                    ]);
                    return $templateId;
                } else {
                    $this->logger->warning('Permission template {template} not found for group {group}', [
                        'template' => $templateName,
                        'group' => $groupName
                    ]);
                }
            }
        }

        if (!$useDefaultFallback) {
            $this->logger->info('No matching group mapping found for existing user, keeping current permissions');
            return null;
        }

        $this->logger->info('No matching groups found, proceeding to default template');

        // Fall back to default permission template
        $defaultTemplateName = $this->configManager->get($authMethod, 'default_permission_template', '');

        if (empty($defaultTemplateName)) {
            $this->logger->error('No default permission template configured and user has no matching groups. User provisioning failed.');
            return null;
        }

        $this->logger->info('Falling back to default permission template: {template}', ['template' => $defaultTemplateName]);

        $defaultTemplateId = $this->findPermissionTemplateByName($defaultTemplateName, $authMethod);

        if ($defaultTemplateId) {
            $this->logger->info('Using default permission template: {template} (ID: {id})', [
                'template' => $defaultTemplateName,
                'id' => $defaultTemplateId
            ]);
            return $defaultTemplateId;
        }

        // Fail closed. Picking "any available template" resolved to the lowest id,
        // which is the bundled Administrator template, so a renamed or deleted
        // default silently provisioned external identities as superusers.
        $this->logger->error(
            'Default permission template {template} not found in database; refusing to provision user.',
            ['template' => $defaultTemplateName]
        );

        return null;
    }

    /**
     * Whether the provider's permission_template_mapping can grant this template.
     */
    private function isMappedTemplate(int $templateId, string $authMethod): bool
    {
        if ($templateId === 0) {
            return false;
        }
        // The raw lookup: a superuser template is still mapped when superuser provisioning is off
        try {
            foreach ((array)$this->configManager->get($authMethod, 'permission_template_mapping', []) as $templateName) {
                if (!is_scalar($templateName)) {
                    continue;
                }
                if ($this->userRepository->findPermissionTemplateIdByName((string)$templateName) === $templateId) {
                    return true;
                }
            }
        } catch (\Exception $e) {
            $this->logger->error('Error reading the mapped permission templates: {error}', ['error' => $e->getMessage()]);

            return true;
        }

        return false;
    }

    private function getDefaultPermissionTemplateId(string $authMethod): ?int
    {
        $defaultTemplateName = $this->configManager->get($authMethod, 'default_permission_template', '');
        if (empty($defaultTemplateName)) {
            return null;
        }
        return $this->findPermissionTemplateByName($defaultTemplateName, $authMethod);
    }

    /**
     * Whether a matched account may sign in; provisionUser() can return a disabled account.
     */
    public function isActiveUser(int $userId): bool
    {
        return $this->userRepository->isActiveUser($userId);
    }

    /**
     * The stored username, full name and email of an account, which the session
     * shows; provisioning has already synced them from the provider where it sent any.
     *
     * @return array{username: string, fullname: string, email: string}|null
     */
    public function accountProfile(int $userId): ?array
    {
        $user = $this->userRepository->getUserById($userId);

        return $user === null ? null : [
            'username' => (string)$user['username'],
            'fullname' => (string)($user['fullname'] ?? ''),
            'email' => (string)($user['email'] ?? ''),
        ];
    }

    /**
     * Get the database username for a user ID
     * Used to set correct session username when linking existing users
     */
    public function getDatabaseUsername(int $userId): ?string
    {
        try {
            $user = $this->userRepository->getUserById($userId);

            return $user !== null ? (string)$user['username'] : null;
        } catch (\Exception $e) {
            $this->logger->error('Error getting database username for user ID {userId}: {error}', [
                'userId' => $userId,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    private function findPermissionTemplateByName(string $templateName, string $authMethod): ?int
    {
        try {
            $templateId = $this->userRepository->findPermissionTemplateIdByName($templateName);
            if ($templateId === null) {
                return null;
            }

            if (!$this->superuserProvisioningAllowed($authMethod) && $this->templateGrantsSuperuser($templateId)) {
                $this->logger->warning(
                    'Refusing to provision superuser template {template} from {method}; '
                    . 'set allow_superuser_provisioning to permit it',
                    ['template' => $templateName, 'method' => strtoupper($authMethod)]
                );
                return null;
            }

            return $templateId;
        } catch (\Exception $e) {
            $this->logger->error('Error finding permission template by name: {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Whether this auth method may hand out superuser rights without an admin acting.
     */
    private function superuserProvisioningAllowed(string $authMethod): bool
    {
        return (bool)$this->configManager->get($authMethod, 'allow_superuser_provisioning', false);
    }

    private function templateGrantsSuperuser(int $permTemplId): bool
    {
        try {
            return $this->userRepository->templateGrantsUberuser($permTemplId);
        } catch (\Exception $e) {
            // Fail closed: an unreadable template must not be assumed harmless.
            $this->logger->error('Error checking template permissions: {error}', ['error' => $e->getMessage()]);
            return true;
        }
    }

    /**
     * Whether membership of this group would confer superuser rights on its members.
     */
    private function groupGrantsSuperuser(int $groupId): bool
    {
        try {
            $group = $this->groups->findById($groupId);

            return $group !== null && $this->templateGrantsSuperuser($group->getPermTemplId());
        } catch (\Exception $e) {
            $this->logger->error('Error checking group permissions: {error}', ['error' => $e->getMessage()]);
            return true;
        }
    }

    private function ensureUniqueUsername(string $username): string
    {
        $originalUsername = $username;
        $counter = 1;

        while ($this->usernameExists($username)) {
            $username = $originalUsername . '_' . $counter;
            $counter++;

            // Prevent infinite loop
            if ($counter > 100) {
                $username = $originalUsername . '_' . uniqid();
                break;
            }
        }

        return $username;
    }

    private function usernameExists(string $username): bool
    {
        try {
            return $this->userRepository->getUserByUsername($username) !== null;
        } catch (\Exception $e) {
            $this->logger->error('Error checking username existence: {error}', ['error' => $e->getMessage()]);
            return true; // Assume it exists to be safe
        }
    }


    /**
     * Determine authentication method from the UserInfo type being used
     * This prevents ambiguity when OIDC and SAML providers have the same provider ID
     */
    private function determineAuthMethodFromUserInfo(UserInfoInterface $userInfo): string
    {
        return $userInfo->authMethod()->value;
    }

    /**
     * Whether the identity carries every claim (OIDC `required_claims`) or attribute
     * (SAML `required_attributes`) the configuration asks for. Each one must be present
     * and equal the configured value, or contain it when it is a list. Nothing
     * configured admits everyone.
     */
    private function requiredClaimsMatch(UserInfoInterface $userInfo, string $authMethod): bool
    {
        $setting = match ($authMethod) {
            self::AUTH_METHOD_OIDC => 'required_claims',
            self::AUTH_METHOD_SAML => 'required_attributes',
            default => null,
        };
        if ($setting === null) {
            return true;
        }

        // Not ??: a null setting must refuse like any other malformed value, not admit everyone
        $methodConfig = $this->getAuthMethodConfig($authMethod);
        $required = array_key_exists($setting, $methodConfig) ? $methodConfig[$setting] : [];
        if (!$this->isValidRequiredClaims($required)) {
            // Fail closed: a typo must not open sign-in to everyone the provider knows
            $this->logger->error('{method} {setting} must map claim names to non-empty single values; refusing the login', [
                'method' => strtoupper($authMethod),
                'setting' => $setting,
            ]);
            return false;
        }

        $claims = $userInfo->getRawData();
        foreach ($required as $name => $expected) {
            if (!$this->claimContains($claims[$name] ?? null, $expected)) {
                $this->logger->warning('Refusing {method} login for {username}: {name} is missing or does not match {setting}', [
                    'method' => strtoupper($authMethod),
                    'username' => $userInfo->getUsername(),
                    'name' => $name,
                    'setting' => $setting,
                ]);
                return false;
            }
        }

        return true;
    }

    /**
     * @phpstan-assert-if-true array<string, bool|int|float|string> $required
     */
    private function isValidRequiredClaims(mixed $required): bool
    {
        if (!is_array($required)) {
            return false;
        }
        foreach ($required as $name => $expected) {
            if (!is_string($name) || !is_scalar($expected) || $expected === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a claim equals the expected value, or contains it when the claim is a list
     * (OIDC groups or roles, every SAML attribute). Values compare as text, so `true`
     * matches true and "true" but not 1. A JSON object claim (address, realm_access)
     * never matches.
     */
    private function claimContains(mixed $actual, bool|int|float|string $expected): bool
    {
        $text = static fn(mixed $value): ?string => match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string)$value,
            default => null,
        };

        $values = match (true) {
            is_array($actual) => array_is_list($actual) ? array_map($text, $actual) : [],
            is_scalar($actual) => [$text($actual)],
            default => [],
        };

        return in_array($text($expected), $values, true);
    }

    /**
     * Get configuration settings based on auth method
     */
    private function getAuthMethodConfig(string $authMethod): array
    {
        return $this->configManager->getGroup($authMethod);
    }

    /**
     * Determine if we should update the auth_method field
     * Only update if:
     * - Current method is null/empty (new user or unset)
     * - Current method matches the new method (refreshing same auth type)
     * - Transitioning between SAML and OIDC (both external SSO methods)
     *
     * NOTE: We preserve SQL auth_method to allow users to continue using
     * SQL authentication even after logging in via external providers.
     */
    private function shouldUpdateAuthMethod(?string $currentAuthMethod, string $newAuthMethod): bool
    {
        // If no current auth method, it's safe to set
        if (empty($currentAuthMethod)) {
            return true;
        }

        // Safe to refresh the same auth method
        if ($currentAuthMethod === $newAuthMethod) {
            return true;
        }

        // Allow transitions between SAML and OIDC (both external SSO methods)
        $externalSsoMethods = [self::AUTH_METHOD_SAML, self::AUTH_METHOD_OIDC];
        if (
            in_array($currentAuthMethod, $externalSsoMethods, true) &&
            in_array($newAuthMethod, $externalSsoMethods, true)
        ) {
            return true;
        }

        // Don't overwrite SQL, LDAP or other auth methods to preserve existing login capabilities
        return false;
    }

    /**
     * Clean up orphaned external authentication links
     * This method finds and removes OIDC/SAML links that point to non-existent users
     *
     * @return array Array with counts of cleaned up links
     */
    public function cleanupOrphanedAuthLinks(): array
    {
        try {
            $cleanupCount = 0;

            $orphanedLinks = $this->identities->findOrphanedOidcLinks();

            if (!empty($orphanedLinks)) {
                $this->logger->info('Found {count} orphaned external auth links to clean up', ['count' => count($orphanedLinks)]);

                foreach ($orphanedLinks as $link) {
                    $this->logger->info('Cleaning up orphaned link: user_id={user_id}, provider={provider}, username={username}', [
                        'user_id' => $link['user_id'],
                        'provider' => $link['provider_id'],
                        'username' => $link['username']
                    ]);
                }

                $cleanupCount = $this->identities->deleteOrphanedOidcLinks();

                $this->logger->info('Successfully cleaned up {count} orphaned external auth links', ['count' => $cleanupCount]);
            } else {
                $this->logger->info('No orphaned external auth links found');
            }

            return [
                'success' => true,
                'cleaned_up_count' => $cleanupCount,
                'orphaned_links' => $orphanedLinks
            ];
        } catch (\Exception $e) {
            $this->logger->error('Error cleaning up orphaned auth links: {error}', ['error' => $e->getMessage()]);
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'cleaned_up_count' => 0
            ];
        }
    }

    /**
     * Clean up orphaned SAML user links that reference non-existent users
     */
    private function cleanupOrphanedSamlLinks(string $subject, string $providerId): void
    {
        try {
            $this->logger->info('Checking for orphaned SAML links for subject: {subject}', ['subject' => $subject]);

            $linkIds = $this->identities->findOrphanedSamlLinkIds($subject, $providerId);

            if (!empty($linkIds)) {
                $this->logger->warning('Found {count} orphaned SAML links for subject {subject}, cleaning up...', [
                    'count' => count($linkIds),
                    'subject' => $subject
                ]);

                $this->identities->deleteSamlLinks($linkIds);

                $this->logger->info('Successfully cleaned up {count} orphaned SAML links', ['count' => count($linkIds)]);
            }
        } catch (\Exception $e) {
            $this->logger->error('Error cleaning up orphaned SAML links: {error}', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Clean up orphaned OIDC user links that reference non-existent users
     */
    private function cleanupOrphanedOidcLinks(string $subject, string $providerId): void
    {
        try {
            $this->logger->info('Checking for orphaned OIDC links for subject: {subject}', ['subject' => $subject]);

            $linkIds = $this->identities->findOrphanedOidcLinkIds($subject, $providerId);

            if (!empty($linkIds)) {
                $this->logger->warning('Found {count} orphaned OIDC links for subject {subject}, cleaning up...', [
                    'count' => count($linkIds),
                    'subject' => $subject
                ]);

                $this->identities->deleteOidcLinks($linkIds);

                $this->logger->info('Successfully cleaned up {count} orphaned OIDC links', ['count' => count($linkIds)]);
            }
        } catch (\Exception $e) {
            $this->logger->error('Error cleaning up orphaned OIDC links: {error}', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Synchronize group membership based on OIDC/SAML groups
     * Maps external groups to Poweradmin groups, adds user to matching groups,
     * and removes user from mapped groups they no longer belong to.
     *
     * @param int $userId User ID to sync groups for
     * @param array $externalGroups Groups from external identity provider
     * @param string $authMethod Authentication method (oidc or saml)
     */
    private function applyGroupMembership(int $userId, array $externalGroups, string $authMethod): void
    {
        $plan = $this->planGroupMembership($userId, $externalGroups, $authMethod);
        if ($plan !== null) {
            $this->addMappedGroups($userId, $plan);
            $this->removeMappedGroups($userId, $plan);
        }
    }

    /**
     * Works out which mapped groups the user joins and leaves, without writing.
     *
     * @return array{add: list<int>, remove: list<int>, names: array<int, string>}|null Null when no mapping is configured
     */
    private function planGroupMembership(int $userId, array $externalGroups, string $authMethod): ?array
    {
        $groupMapping = $this->configManager->get($authMethod, 'group_mapping', []);

        if (empty($groupMapping)) {
            $this->logger->debug('No group mapping configured for {method}, skipping group membership sync', [
                'method' => strtoupper($authMethod)
            ]);
            return null;
        }

        $this->logger->debug('Synchronizing group membership for user {userId} based on {method} groups: {groups}', [
            'userId' => $userId,
            'method' => strtoupper($authMethod),
            'groups' => $externalGroups
        ]);

        // Resolve every mapped Poweradmin group name once (name => id). Each
        // mapping value may be a single group name (legacy format) or a list.
        $mappedGroupIds = [];
        foreach ($groupMapping as $mappedValue) {
            foreach ($this->normalizeMappedGroupNames($mappedValue) as $poweradminGroupName) {
                if (array_key_exists($poweradminGroupName, $mappedGroupIds)) {
                    continue;
                }
                $mappedGroupIds[$poweradminGroupName] = $this->findGroupByName($poweradminGroupName);
                if ($mappedGroupIds[$poweradminGroupName] === null) {
                    $this->logger->warning('Poweradmin group {group} from {method} group_mapping not found', [
                        'group' => $poweradminGroupName,
                        'method' => strtoupper($authMethod)
                    ]);
                }
            }
        }
        $idToName = array_flip(array_filter($mappedGroupIds));

        // Groups the user should be in, based on matching external groups
        $targetGroupIds = [];
        foreach ($groupMapping as $externalGroupName => $mappedValue) {
            if (!$this->groupMatches((string)$externalGroupName, $externalGroups)) {
                continue;
            }
            foreach ($this->normalizeMappedGroupNames($mappedValue) as $poweradminGroupName) {
                if (!empty($mappedGroupIds[$poweradminGroupName])) {
                    $targetGroupIds[] = $mappedGroupIds[$poweradminGroupName];
                }
            }
        }
        $targetGroupIds = array_values(array_unique($targetGroupIds));

        // A group whose template grants superuser turns an IdP claim into full access,
        // so membership of it is not something an assertion may hand out on its own.
        if (!$this->superuserProvisioningAllowed($authMethod)) {
            $targetGroupIds = array_values(array_filter($targetGroupIds, function (int $groupId) use ($idToName, $authMethod): bool {
                if (!$this->groupGrantsSuperuser($groupId)) {
                    return true;
                }

                $this->logger->warning(
                    'Refusing to add {method} user to superuser group {group}; '
                    . 'set allow_superuser_provisioning to permit it',
                    ['method' => strtoupper($authMethod), 'group' => $idToName[$groupId] ?? $groupId]
                );
                return false;
            }));
        }

        // Current memberships among mapped groups, so unchanged state costs no writes
        $currentGroupIds = [];
        $allMappedIds = array_keys($idToName);
        if ($allMappedIds !== []) {
            foreach ($this->groupMembers->findByUserId($userId) as $membership) {
                if (in_array($membership->getGroupId(), $allMappedIds, true)) {
                    $currentGroupIds[] = $membership->getGroupId();
                }
            }
        }

        return [
            'add' => array_values(array_diff($targetGroupIds, $currentGroupIds)),
            'remove' => array_values(array_diff($currentGroupIds, $targetGroupIds)),
            'names' => $idToName,
        ];
    }

    /**
     * @param array{add: list<int>, remove: list<int>, names: array<int, string>} $plan
     */
    private function addMappedGroups(int $userId, array $plan): void
    {
        $addedGroups = [];
        foreach ($plan['add'] as $groupId) {
            if ($this->addUserToGroup($userId, $groupId)) {
                $addedGroups[] = $plan['names'][$groupId] ?? $groupId;
            }
        }

        if (!empty($addedGroups)) {
            $this->logger->info('User {userId} membership synchronized, in groups: {groups}', [
                'userId' => $userId,
                'groups' => implode(', ', $addedGroups)
            ]);
        }
    }

    /**
     * Run after the adds and the template change, so the last-super-admin check on a
     * removal already counts what the provider granted in this sign-in.
     *
     * @param array{add: list<int>, remove: list<int>, names: array<int, string>} $plan
     * @return bool False when a removal failed; a kept last super admin is not a failure
     */
    private function removeMappedGroups(int $userId, array $plan): bool
    {
        $allRemoved = true;
        foreach ($plan['remove'] as $groupId) {
            try {
                $removed = $this->removeUserFromGroup($userId, $groupId);
            } catch (\Exception $e) {
                $this->logger->error('Error removing user {userId} from group {groupId}: {error}', [
                    'userId' => $userId,
                    'groupId' => $groupId,
                    'error' => $e->getMessage()
                ]);
                $allRemoved = false;
                continue;
            }
            if ($removed) {
                $this->logger->info('Removed user {userId} from group: {group} (no longer in external group)', [
                    'userId' => $userId,
                    'group' => $plan['names'][$groupId] ?? $groupId
                ]);
            }
        }

        return $allRemoved;
    }

    /**
     * True when a mapping key equals a group value exactly.
     *
     * Matching only the first RDN of a DN would discard the OU and DC that
     * distinguish two identically named groups, so a directory user able to
     * create a group in their own OU could satisfy a mapping meant for another.
     * DN-shaped groups must therefore be configured as the full DN.
     *
     * PHP stores a numeric array key as an int, and some providers emit the
     * groups claim as JSON numbers, so both sides are compared as strings.
     */
    private function groupMatches(string $configKey, array $groups): bool
    {
        foreach ($groups as $group) {
            if (is_scalar($group) && (string)$group === $configKey) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalize a group_mapping value into a list of Poweradmin group names.
     * Accepts the legacy single-string form ('team1' => 'Administrators') and the
     * 1:n array form ('team1' => ['lab1', 'lab2']) so existing configs keep working.
     *
     * @param mixed $value Raw mapping value from configuration
     * @return string[] Non-empty Poweradmin group names
     */
    private function normalizeMappedGroupNames(mixed $value): array
    {
        if (is_string($value)) {
            return $value === '' ? [] : [$value];
        }
        if (!is_array($value)) {
            return [];
        }

        $names = [];
        foreach ($value as $entry) {
            if (is_string($entry) && $entry !== '') {
                $names[] = $entry;
            }
        }
        return $names;
    }

    /**
     * Find a Poweradmin group by name
     *
     * @param string $groupName Group name to find
     * @return int|null Group ID or null if not found
     */
    private function findGroupByName(string $groupName): ?int
    {
        try {
            return $this->groups->findIdByExactName($groupName);
        } catch (\Exception $e) {
            $this->logger->error('Error finding group by name: {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Add a user to a group if not already a member
     *
     * @param int $userId User ID
     * @param int $groupId Group ID
     * @return bool True if user was added or already a member
     */
    private function addUserToGroup(int $userId, int $groupId): bool
    {
        try {
            // add() returns the existing membership when the user is already in the group
            $this->groupMembers->add($groupId, $userId);

            return true;
        } catch (\Exception $e) {
            $this->logger->error('Error adding user {userId} to group {groupId}: {error}', [
                'userId' => $userId,
                'groupId' => $groupId,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Remove a user from a group
     *
     * @param int $userId User ID
     * @param int $groupId Group ID
     * @return bool True if user was removed or wasn't a member
     * @throws \Exception when the removal itself fails
     */
    private function removeUserFromGroup(int $userId, int $groupId): bool
    {
        $removed = $this->superAdminGuard->guard(
            UberuserChange::memberRemoved($groupId, $userId),
            fn(): bool => $this->groupMembers->remove($groupId, $userId)
        );
        if (is_array($removed)) {
            // The sign-in goes on; the membership stays until another super admin exists
            $this->logger->warning('Kept user {userId} in group {groupId}: removing them would leave no active super admin', [
                'userId' => $userId,
                'groupId' => $groupId
            ]);
            return false;
        }

        return $removed;
    }
}
