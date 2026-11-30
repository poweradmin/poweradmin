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

namespace Poweradmin\Application\Service;

use PDO;
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Domain\ValueObject\LdapUserInfo;
use Poweradmin\Domain\ValueObject\OidcUserInfo;
use Poweradmin\Domain\ValueObject\SamlUserInfo;
use Poweradmin\Domain\ValueObject\UserInfoInterface;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Database\DbCompat;
use Poweradmin\Infrastructure\Logger\Logger;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use ReflectionClass;
use Poweradmin\Domain\Enum\AuthMethod;

/**
 * User provisioning service for external authentication providers
 * Supports both OIDC and SAML user provisioning and linking
 */
class UserProvisioningService extends LoggingService
{
    /** Permissions that let an account change other accounts or what they may do; an email match never links these. */
    private const ACCOUNT_ADMIN_PERMISSIONS = [
        'user_add_new',
        'user_edit_others',
        'user_passwd_edit_others',
        'user_edit_templ_perm',
        'templ_perm_add',
        'templ_perm_edit',
    ];

    /** users.fullname and users.email are varchar(255). */
    private const MAX_FULLNAME_LENGTH = 255;
    private const MAX_EMAIL_LENGTH = 255;

    // Authentication method constants
    /** Aliases kept for callers; {@see AuthMethod} owns the vocabulary. */
    public const AUTH_METHOD_SQL = AuthMethod::SQL->value;
    public const AUTH_METHOD_LDAP = AuthMethod::LDAP->value;
    public const AUTH_METHOD_OIDC = AuthMethod::OIDC->value;
    public const AUTH_METHOD_SAML = AuthMethod::SAML->value;

    /** Methods with an identity link table; LDAP identity is the username itself. */
    private const LINKABLE_AUTH_METHODS = [self::AUTH_METHOD_OIDC, self::AUTH_METHOD_SAML];

    private PDO $db;
    private ConfigurationManager $configManager;
    private DbUserRepository $userRepository;

    /** Collation clause forcing byte-exact matches on OIDC/SAML subject lookups. */
    private string $binaryCollation;

    /** Database driver name, used to build identity-match predicates. */
    private string $dbType = '';

    /**
     * Identifies this installation so an SSO session made by another one that
     * shares the PHP session store is not accepted here.
     */
    public static function instanceFingerprint(ConfigurationManager $config): string
    {
        $parts = [
            (string)$config->get('database', 'host', ''),
            (string)$config->get('database', 'port', ''),
            (string)$config->get('database', 'name', ''),
            (string)$config->get('database', 'type', ''),
            (string)$config->get('database', 'file', ''),
            (string)$config->get('interface', 'base_url_prefix', ''),
        ];

        return hash_hmac('sha256', implode('|', $parts), (string)$config->get('security', 'session_key', ''));
    }

    public function __construct(
        PDO $connection,
        ConfigurationManager $configManager,
        Logger $logger
    ) {
        $shortClassName = (new ReflectionClass(self::class))->getShortName();
        parent::__construct($logger, $shortClassName);

        $this->db = $connection;
        $this->configManager = $configManager;
        $this->userRepository = new DbUserRepository($connection, $configManager);
        $this->dbType = (string)$connection->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->binaryCollation = DbCompat::binaryCollation($this->dbType);
    }

    /**
     * Sync an already-matched user from external auth data. Identity fields,
     * template mapping and group membership are driven by the auth method's
     * config section; nothing is written when the data is unchanged.
     */
    public function syncExistingUser(int $userId, UserInfoInterface $userInfo): bool
    {
        return $this->updateExistingUser($userId, $userInfo, $this->determineAuthMethodFromUserInfo($userInfo));
    }

    public function provisionUser(UserInfoInterface $userInfo, string $providerId): ?int
    {
        // Determine auth method from the actual UserInfo type being used
        $authMethod = $this->determineAuthMethodFromUserInfo($userInfo);
        $this->logInfo('Starting user provisioning for {method} user: {username}', [
            'method' => strtoupper($authMethod),
            'username' => $userInfo->getUsername()
        ]);

        if (!$userInfo->isValid()) {
            $this->logWarning('Invalid OIDC user info provided for provisioning: {details}', [
                'details' => [
                    'username' => $userInfo->getUsername(),
                    'email' => $userInfo->getEmail(),
                    'subject' => $userInfo->getSubject()
                ]
            ]);
            return null;
        }

        try {
            // First, try to find existing user by subject (LDAP identity is the
            // username itself - there is no separate link table)
            $existingUserId = match ($authMethod) {
                self::AUTH_METHOD_SAML => $this->findUserBySamlSubject($userInfo->getSubject(), $providerId),
                self::AUTH_METHOD_LDAP => $this->findLdapUserByUsername($userInfo->getUsername()),
                default => $this->findUserByOidcSubject($userInfo->getSubject(), $providerId),
            };

            if ($existingUserId) {
                $this->logInfo('Found existing user by {method} subject: {subject}', [
                    'method' => strtoupper($authMethod),
                    'subject' => $userInfo->getSubject()
                ]);
                // A refused login must not write provider data onto the disabled account
                if ($this->isActiveUser($existingUserId) && !$this->updateExistingUser($existingUserId, $userInfo, $authMethod)) {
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
                    $this->logWarning(
                        'Refusing to link {method} identity to superuser account {id} by email',
                        ['method' => strtoupper($authMethod), 'id' => $existingUserId]
                    );
                    $existingUserId = null;
                }

                if ($existingUserId !== null && $this->userIsLinkedToAnotherSubject($existingUserId, $providerId, $authMethod)) {
                    // The account already belongs to a different identity at this provider;
                    // a matching address must not re-point the link and lock that identity out.
                    $this->logWarning(
                        'Refusing to link {method} identity to account {id} by email: the account is already linked to another subject at provider {provider}; if the provider changed the subject, delete that link row so the next login re-links',
                        ['method' => strtoupper($authMethod), 'id' => $existingUserId, 'provider' => $providerId]
                    );
                    $existingUserId = null;
                }

                if ($existingUserId !== null && $this->accountSignsInThroughDirectory($existingUserId)) {
                    // An LDAP account takes its email from a directory attribute the user may control,
                    // so a matching address must not hand it to a provider identity.
                    $this->logWarning(
                        'Refusing {method} sign-in: its email matches account {id}, which signs in through LDAP; switch the account off LDAP first',
                        ['method' => strtoupper($authMethod), 'id' => $existingUserId]
                    );
                    return null;
                }

                if ($existingUserId !== null && $this->accountHasLocalPassword($existingUserId)) {
                    // Whoever set this address on a password account (its owner, or a user creator)
                    // could otherwise sign in with that password as the provider identity's account.
                    $this->logWarning(
                        'Refusing {method} sign-in: its email matches account {id}, which signs in with a local password; clear that password or the address to let the identity link',
                        ['method' => strtoupper($authMethod), 'id' => $existingUserId]
                    );
                    // Not provisioned either: a second account on this address would break password reset
                    return null;
                }

                if ($existingUserId !== null && $this->userHoldsAccountAdminPermission($existingUserId)) {
                    // Rights over other users or permission templates lead to superuser in a few steps.
                    $this->logWarning(
                        'Refusing to link {method} identity to account {id} by email: the account can manage users or permission templates',
                        ['method' => strtoupper($authMethod), 'id' => $existingUserId]
                    );
                    $existingUserId = null;
                }

                if ($existingUserId) {
                    $this->logInfo('Found existing user by email: {email}', ['email' => $userInfo->getEmail()]);
                    $this->linkIdentity($existingUserId, $userInfo, $providerId, $authMethod);
                    if (!$this->updateExistingUser($existingUserId, $userInfo, $authMethod)) {
                        return null;
                    }
                    return $existingUserId;
                }

                // Hand back a disabled match so the caller refuses it, rather than
                // auto-provisioning a fresh active account for the same person.
                $disabledUserId = $this->findInactiveUserIdByEmail($userInfo->getEmail());
                if ($disabledUserId !== null) {
                    $this->logWarning('{method} identity matches disabled account {id} by email', [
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

            $this->logWarning(
                'User not found and auto-provisioning disabled: {username}',
                ['username' => $userInfo->getUsername()]
            );
            return null;
        } catch (\Exception $e) {
            $this->logError('Error provisioning OIDC user {username}: {error}', [
                'username' => $userInfo->getUsername(),
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    private function findUserByOidcSubject(string $subject, string $providerId): ?int
    {
        try {
            $this->logInfo('Looking for existing user by OIDC subject: {subject} and provider: {provider}', [
                'subject' => $subject,
                'provider' => $providerId
            ]);

            $stmt = $this->db->prepare("
                SELECT user_id FROM oidc_user_links
                WHERE oidc_subject{$this->binaryCollation} = ? AND provider_id{$this->binaryCollation} = ?
            ");
            $stmt->execute([$subject, $providerId]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($result) {
                $userId = (int)$result['user_id'];

                // Verify the user actually exists in the users table
                $userCheckStmt = $this->db->prepare("SELECT id FROM users WHERE id = ?");
                $userCheckStmt->execute([$userId]);
                $userExists = $userCheckStmt->fetch(PDO::FETCH_ASSOC);

                if ($userExists) {
                    $this->logInfo('Found existing user by OIDC subject, user ID: {userId}', ['userId' => $userId]);
                    return $userId;
                } else {
                    $this->logWarning('Found OIDC link for user ID {userId} but user no longer exists, cleaning up orphaned record', ['userId' => $userId]);
                    $this->cleanupOrphanedOidcLinks($subject, $providerId);
                }
            } else {
                $this->logInfo('No existing user found by OIDC subject');
            }

            return null;
        } catch (\Exception $e) {
            $this->logError('Error finding user by OIDC subject (table may not exist): {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    private function findLdapUserByUsername(string $username): ?int
    {
        $user = $this->userRepository->findByUsername($username);

        return $user !== null && $user->isLdapUser() ? $user->getId() : null;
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

        $this->logInfo('Linking {method} identity to user ID: {userId}', ['method' => strtoupper($authMethod), 'userId' => $userId]);
        if ($authMethod === self::AUTH_METHOD_SAML) {
            $this->linkSamlToExistingUser($userId, $userInfo, $providerId);
        } else {
            $this->linkOidcToExistingUser($userId, $userInfo, $providerId);
        }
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
                $this->logWarning(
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
            $this->logWarning(
                'Provider reported email_verified=false; skipping email-based account linking for {email}',
                ['email' => $userInfo->getEmail()]
            );
        }

        return $isVerified;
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
            $this->logError('Error checking superuser permission: {error}', ['error' => $e->getMessage()]);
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
            $this->logError('Error checking account permissions: {error}', ['error' => $e->getMessage()]);
            return true;
        }

        return array_intersect($held, self::ACCOUNT_ADMIN_PERMISSIONS) !== [];
    }

    /**
     * Whether the account's stored auth method is LDAP. Fails closed: a lookup error counts as LDAP.
     */
    private function accountSignsInThroughDirectory(int $userId): bool
    {
        try {
            $stmt = $this->db->prepare('SELECT auth_method FROM users WHERE id = ?');
            $stmt->bindValue(1, $userId, PDO::PARAM_INT);
            $stmt->execute();
            $method = $stmt->fetchColumn();
        } catch (\Exception $e) {
            $this->logError('Error checking auth method for user {id}: {error}', ['id' => $userId, 'error' => $e->getMessage()]);
            return true;
        }

        return $method === AuthMethod::LDAP->value;
    }

    /**
     * Whether the account has a usable local password hash (not empty, not the LDAP placeholder).
     * Fails closed: a lookup error counts as having one.
     */
    private function accountHasLocalPassword(int $userId): bool
    {
        try {
            $stmt = $this->db->prepare('SELECT password FROM users WHERE id = ?');
            $stmt->bindValue(1, $userId, PDO::PARAM_INT);
            $stmt->execute();
            $hash = $stmt->fetchColumn();
        } catch (\Exception $e) {
            $this->logError('Error checking local password for user {id}: {error}', ['id' => $userId, 'error' => $e->getMessage()]);
            return true;
        }

        return is_string($hash) && $hash !== '' && $hash !== AuthMethod::LDAP_PASSWORD_PLACEHOLDER;
    }

    /**
     * Whether the user already holds a link at this provider. Only called after the
     * subject lookup missed, so any stored subject belongs to a different identity.
     * Fails closed: a lookup error counts as linked.
     */
    private function userIsLinkedToAnotherSubject(int $userId, string $providerId, string $authMethod): bool
    {
        [$table, $column] = $authMethod === self::AUTH_METHOD_SAML
            ? ['saml_user_links', 'saml_subject']
            : ['oidc_user_links', 'oidc_subject'];

        try {
            $stmt = $this->db->prepare("
                SELECT {$column} FROM {$table}
                WHERE user_id = ? AND provider_id{$this->binaryCollation} = ?
            ");
            $stmt->bindValue(1, $userId, PDO::PARAM_INT);
            $stmt->bindValue(2, $providerId, PDO::PARAM_STR);
            $stmt->execute();
            $subject = $stmt->fetchColumn();
        } catch (\Exception $e) {
            $this->logError('Error checking existing identity link for user {id}: {error}', ['id' => $userId, 'error' => $e->getMessage()]);
            return true;
        }

        return $subject !== false && $subject !== null;
    }

    /**
     * Whether a matched account may sign in; provisionUser() can return a disabled account.
     */
    public function isActiveUser(int $userId): bool
    {
        $stmt = $this->db->prepare('SELECT id FROM users WHERE id = :id AND active = 1');
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Accounts whose emails differ only in case can coexist on PostgreSQL and SQLite; with
     * several matches no account is picked, so the identity neither links nor is handed back.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function singleEmailMatch(array $rows): ?int
    {
        if (count($rows) > 1) {
            $this->logWarning('Refusing to match an account by email: {count} accounts share that address apart from its case', ['count' => count($rows)]);
            return null;
        }

        return $rows ? (int)$rows[0]['id'] : null;
    }

    private function findInactiveUserIdByEmail(string $email): ?int
    {
        $match = DbCompat::caseInsensitiveEquals($this->dbType, 'email');
        $stmt = $this->db->prepare("SELECT id FROM users WHERE $match AND (active IS NULL OR active <> 1)");
        $stmt->execute([$email]);

        return $this->singleEmailMatch($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function findUserByEmail(string $email): ?int
    {
        try {
            // Case-insensitive but accent-exact, so a look-alike email cannot link to another account.
            $match = DbCompat::caseInsensitiveEquals($this->dbType, 'email');
            $stmt = $this->db->prepare("SELECT id FROM users WHERE $match AND active = 1");
            $stmt->execute([$email]);

            return $this->singleEmailMatch($stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (\Exception $e) {
            $this->logError('Error finding user by email: {error}', ['error' => $e->getMessage()]);
            return null;
        }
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
                $this->logError('Cannot auto-provision {method} user {username}: the email address is longer than {max} characters', [
                    'method' => strtoupper($authMethod),
                    'username' => $userInfo->getUsername(),
                    'max' => self::MAX_EMAIL_LENGTH
                ]);
                return null;
            }

            $this->logInfo('Creating new user from {method}: {username}', [
                'method' => strtoupper($authMethod),
                'username' => $userInfo->getUsername()
            ]);

            // Determine permission template based on groups
            $permissionTemplateId = $this->determinePermissionTemplate($userInfo->getGroups(), $authMethod);

            if (!$permissionTemplateId) {
                $this->logError('No permission template ID determined for user: {username}', ['username' => $userInfo->getUsername()]);
                return null;
            }

            $this->logInfo('Permission template ID determined: {templateId}', ['templateId' => $permissionTemplateId]);

            // LDAP logins authenticate by exact username, so a suffixed variant
            // would never be matched again - fail instead of uniquifying.
            $username = $userInfo->getUsername();
            if ($authMethod === self::AUTH_METHOD_LDAP) {
                if ($this->usernameExists($username)) {
                    $this->logError('Cannot auto-provision LDAP user {username}: username is taken by a local account', ['username' => $username]);
                    return null;
                }
            } else {
                $username = $this->ensureUniqueUsername($username);
            }
            $this->logInfo('Final username for creation: {username}', ['username' => $username]);

            // Provisioning stays allowed, but the address must not duplicate another account's.
            $email = (string)$userInfo->getEmail();
            if ($email !== '' && !$this->emailSyncAllowed(0, $email, $userInfo, $this->getAuthMethodConfig($authMethod))) {
                $this->logWarning('Not storing email {email} for new user {username}: held by another account or unverified', [
                    'email' => $email,
                    'username' => $username,
                ]);
                $email = '';
            }

            // Log all the data that will be inserted
            $userData = [
                'username' => $username,
                'password' => '',
                'fullname' => $this->limitFullName(UserManager::cleanFullname((string)($userInfo->getDisplayName() ?: $userInfo->getFullName()))),
                'email' => $email,
                'description' => 'Created via ' . strtoupper($authMethod) . ' from ' . $providerId,
                'active' => 1,
                'perm_templ' => $permissionTemplateId
            ];
            $this->logInfo('User data to be inserted: {userData}', ['userData' => $userData]);

            // Create user
            $stmt = $this->db->prepare("
                INSERT INTO users (username, password, fullname, email, description, active, perm_templ, perm_templ_source, use_ldap, auth_method)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $success = $stmt->execute([
                $username,
                '', // No password for external auth users
                $this->limitFullName(UserManager::cleanFullname((string)($userInfo->getDisplayName() ?: $userInfo->getFullName()))),
                $email,
                'Created via ' . strtoupper($authMethod) . ' from ' . $providerId,
                1, // Active
                $permissionTemplateId,
                $authMethod, // Template ownership: only this provider may revoke it later
                $authMethod === self::AUTH_METHOD_LDAP ? 1 : 0,
                $authMethod  // auth_method (ldap, oidc, saml)
            ]);

            if (!$success) {
                $errorInfo = implode(' - ', $stmt->errorInfo());
                $this->logError('Database INSERT failed. PDO Error: {error}', ['error' => $errorInfo]);
                throw new \RuntimeException('Failed to insert user. PDO Error: ' . $errorInfo);
            }

            $userId = (int)$this->db->lastInsertId('users_id_seq');
            $this->logInfo('User INSERT successful, new user ID: {userId}', ['userId' => $userId]);

            $this->linkIdentity($userId, $userInfo, $providerId, $authMethod);

            // Apply group membership based on external groups
            if (!$this->applyGroupMembership($userId, $userInfo->getGroups(), $authMethod)) {
                throw new \RuntimeException('Group membership sync failed for the new user');
            }

            $this->logInfo('Successfully created new user: {username} with ID: {id}', [
                'username' => $username,
                'id' => $userId
            ]);

            return $userId;
        } catch (\Exception $e) {
            $this->logError('Error creating new {method} user: {error} at {origin}', [
                'method' => strtoupper($authMethod),
                'error' => $e->getMessage(),
                'origin' => $e->getFile() . ':' . $e->getLine()
            ]);
            return null;
        }
    }

    /**
     * Whether the provider's email may overwrite the stored one: no other account
     * may hold it, and require_verified_email must be satisfied when it is on.
     *
     * @param array<string, mixed> $authConfig
     */
    private function emailSyncAllowed(int $userId, string $email, UserInfoInterface $userInfo, array $authConfig): bool
    {
        if (!$this->emailFitsColumn($email)) {
            $this->logWarning('Not syncing email to user {userId}: the address is longer than {max} characters', [
                'userId' => $userId,
                'max' => self::MAX_EMAIL_LENGTH
            ]);
            return false;
        }

        if (($authConfig['require_verified_email'] ?? false) && !$this->emailClaimIsLinkable($userInfo, $authConfig)) {
            return false;
        }

        $match = DbCompat::caseInsensitiveEquals($this->dbType, 'email');
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM users WHERE $match AND id <> ?");
        $stmt->execute([$email, $userId]);
        if ((int)$stmt->fetchColumn() > 0) {
            $this->logWarning('Skipping email sync for user {userId}: {email} is held by another account', [
                'userId' => $userId,
                'email' => $email,
            ]);
            return false;
        }

        return true;
    }

    /**
     * @return bool false when the sign-in must be refused: a provider-assigned template had to
     *              be revoked and the fallback could not be applied
     */
    private function updateExistingUser(int $userId, UserInfoInterface $userInfo, string $authMethod = self::AUTH_METHOD_OIDC): bool
    {
        $revokePending = false;
        try {
            $updateFields = [];
            $updateValues = [];

            $stmt = $this->db->prepare("SELECT fullname, email, auth_method, perm_templ, perm_templ_source FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $current = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

            // Update user information if configured to sync, skipping unchanged values
            $authConfig = $this->getAuthMethodConfig($authMethod);
            if ($authConfig['sync_user_info'] ?? true) {
                $displayName = $this->limitFullName(UserManager::cleanFullname((string)$userInfo->getDisplayName()));
                if (!empty($displayName) && $displayName !== ($current['fullname'] ?? null)) {
                    $updateFields[] = 'fullname = ?';
                    $updateValues[] = $displayName;
                }

                $email = $userInfo->getEmail();
                if (!empty($email) && $email !== ($current['email'] ?? null) && $this->emailSyncAllowed($userId, $email, $userInfo, $authConfig)) {
                    $updateFields[] = 'email = ?';
                    $updateValues[] = $email;
                }
            }

            // Only update auth_method if it's safe to do so (prevent overwriting LDAP/other methods)
            $currentAuthMethod = isset($current['auth_method']) ? (string)$current['auth_method'] : null;
            if ($currentAuthMethod !== $authMethod && $this->shouldUpdateAuthMethod($currentAuthMethod, $authMethod)) {
                $updateFields[] = 'auth_method = ?';
                $updateValues[] = $authMethod;
                $this->logInfo('Updating auth_method from {old} to {new} for user {userId}', [
                    'old' => $currentAuthMethod,
                    'new' => $authMethod,
                    'userId' => $userId
                ]);
            } elseif ($currentAuthMethod !== $authMethod) {
                $this->logInfo('Preserving existing auth_method {current} for user {userId} (not overwriting with {new})', [
                    'current' => $currentAuthMethod,
                    'new' => $authMethod,
                    'userId' => $userId
                ]);
            }

            // Update permission template based on current groups
            $newPermissionTemplateId = $this->determinePermissionTemplate($userInfo->getGroups(), $authMethod, false);
            if ($newPermissionTemplateId) {
                if ($newPermissionTemplateId !== (int)($current['perm_templ'] ?? 0) || ($current['perm_templ_source'] ?? '') !== $authMethod) {
                    $updateFields[] = 'perm_templ = ?';
                    $updateValues[] = $newPermissionTemplateId;
                    $updateFields[] = 'perm_templ_source = ?';
                    $updateValues[] = $authMethod;
                }
            } else {
                // Only the provider that assigned the template may revoke it
                // ('sso' is the legacy label from before per-method sources)
                $currentSource = $current['perm_templ_source'] ?? null;
                if ($currentSource === $authMethod || $currentSource === 'sso') {
                    // User previously got template from SSO mapping but no longer matches any group
                    // Fall back to default permission template
                    $defaultTemplateId = $this->getDefaultPermissionTemplateId($authMethod);
                    if ($defaultTemplateId) {
                        $updateFields[] = 'perm_templ = ?';
                        $updateValues[] = $defaultTemplateId;
                        $this->logInfo('Revoked SSO group-mapped template for user {userId}, falling back to default template', [
                            'userId' => $userId
                        ]);
                        $revokePending = true;
                    } else {
                        // A template the mapping grants is the revoked access itself; one that came
                        // from the default is not, so keeping it only repeats an earlier fallback
                        if ($this->userHoldsMappedTemplate($userId, $authMethod)) {
                            $this->logWarning('SSO group-mapped template should be revoked for user {userId} but no default template could be resolved - refusing sign-in', [
                                'userId' => $userId
                            ]);
                            return false;
                        }
                        $this->logWarning('SSO group-mapped template should be revoked for user {userId} but no default template configured - keeping current template', [
                            'userId' => $userId
                        ]);
                    }
                } else {
                    $this->logInfo('No matching group mapping for user {userId}, keeping admin-assigned permissions unchanged', [
                        'userId' => $userId
                    ]);
                }
            }

            if (!empty($updateFields)) {
                $updateValues[] = $userId;
                $stmt = $this->db->prepare("
                    UPDATE users SET " . implode(', ', $updateFields) . "
                    WHERE id = ?
                ");
                $stmt->execute($updateValues);
                $revokePending = false;

                $this->logInfo('Updated user information and permissions for user ID: {id}', ['id' => $userId]);
            }

            // Apply/sync group membership based on external groups
            if (!$this->applyGroupMembership($userId, $userInfo->getGroups(), $authMethod)) {
                return false;
            }
        } catch (\Exception $e) {
            $this->logError('Error updating existing user: {error}', ['error' => $e->getMessage()]);
            if ($revokePending) {
                $this->logWarning('Revoking the group-mapped template of user {userId} failed - refusing sign-in', ['userId' => $userId]);
                return false;
            }
        }

        return true;
    }

    private function linkOidcToExistingUser(int $userId, UserInfoInterface $userInfo, string $providerId): void
    {
        try {
            // Check if link already exists
            $stmt = $this->db->prepare("
                SELECT id FROM oidc_user_links 
                WHERE user_id = ? AND provider_id{$this->binaryCollation} = ?
            ");
            $stmt->execute([$userId, $providerId]);

            if ($stmt->fetch()) {
                // Update existing link
                $stmt = $this->db->prepare("
                    UPDATE oidc_user_links 
                    SET oidc_subject = ?, username = ?, email = ?, updated_at = CURRENT_TIMESTAMP
                    WHERE user_id = ? AND provider_id{$this->binaryCollation} = ?
                ");
                $stmt->execute([
                    $userInfo->getSubject(),
                    $userInfo->getUsername(),
                    $userInfo->getEmail(),
                    $userId,
                    $providerId
                ]);
            } else {
                // Create new link
                $stmt = $this->db->prepare("
                    INSERT INTO oidc_user_links 
                    (user_id, provider_id, oidc_subject, username, email, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                ");
                $stmt->execute([
                    $userId,
                    $providerId,
                    $userInfo->getSubject(),
                    $userInfo->getUsername(),
                    $userInfo->getEmail()
                ]);
            }

            $this->logInfo('Linked external identity to user ID: {id}', ['id' => $userId]);
        } catch (\Exception $e) {
            $this->logError('Error linking external identity: {error}', ['error' => $e->getMessage()]);
        }
    }

    private function findUserBySamlSubject(string $subject, string $providerId): ?int
    {
        try {
            $this->logInfo('Looking for existing user by SAML subject: {subject} and provider: {provider}', [
                'subject' => $subject,
                'provider' => $providerId
            ]);

            $stmt = $this->db->prepare("
                SELECT user_id FROM saml_user_links
                WHERE saml_subject{$this->binaryCollation} = ? AND provider_id{$this->binaryCollation} = ?
            ");
            $stmt->execute([$subject, $providerId]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($result) {
                $userId = (int)$result['user_id'];

                // Verify the user actually exists in the users table
                $userCheckStmt = $this->db->prepare("SELECT id FROM users WHERE id = ?");
                $userCheckStmt->execute([$userId]);
                $userExists = $userCheckStmt->fetch(PDO::FETCH_ASSOC);

                if ($userExists) {
                    $this->logInfo('Found existing user by SAML subject, user ID: {userId}', ['userId' => $userId]);
                    return $userId;
                } else {
                    $this->logWarning('Found SAML link for user ID {userId} but user no longer exists, cleaning up orphaned record', ['userId' => $userId]);
                    $this->cleanupOrphanedSamlLinks($subject, $providerId);
                }
            } else {
                $this->logInfo('No existing user found by SAML subject');
            }

            return null;
        } catch (\Exception $e) {
            $this->logError('Error finding user by SAML subject (table may not exist): {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    private function linkSamlToExistingUser(int $userId, UserInfoInterface $userInfo, string $providerId): void
    {
        try {
            // Check if link already exists
            $stmt = $this->db->prepare("
                SELECT id FROM saml_user_links
                WHERE user_id = ? AND provider_id{$this->binaryCollation} = ?
            ");
            $stmt->execute([$userId, $providerId]);

            if ($stmt->fetch()) {
                // Update existing link
                $stmt = $this->db->prepare("
                    UPDATE saml_user_links
                    SET saml_subject = ?, username = ?, email = ?, updated_at = CURRENT_TIMESTAMP
                    WHERE user_id = ? AND provider_id{$this->binaryCollation} = ?
                ");
                $stmt->execute([
                    $userInfo->getSubject(),
                    $userInfo->getUsername(),
                    $userInfo->getEmail(),
                    $userId,
                    $providerId
                ]);
            } else {
                // Create new link
                $stmt = $this->db->prepare("
                    INSERT INTO saml_user_links
                    (user_id, provider_id, saml_subject, username, email, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                ");
                $stmt->execute([
                    $userId,
                    $providerId,
                    $userInfo->getSubject(),
                    $userInfo->getUsername(),
                    $userInfo->getEmail()
                ]);
            }

            $this->logInfo('Linked SAML identity to user ID: {id}', ['id' => $userId]);
        } catch (\Exception $e) {
            $this->logError('Error linking SAML identity: {error}', ['error' => $e->getMessage()]);
        }
    }


    private function determinePermissionTemplate(array $groups, string $authMethod = self::AUTH_METHOD_OIDC, bool $useDefaultFallback = true): ?int
    {
        $this->logDebug('Determining permission template for groups: {groups}', ['groups' => $groups]);

        $permissionTemplateMapping = $this->configManager->get($authMethod, 'permission_template_mapping', []);
        $this->logDebug('Available permission template mappings: {mappings}', ['mappings' => $permissionTemplateMapping]);

        // Check if user's groups match any configured mappings
        foreach ($permissionTemplateMapping as $groupName => $templateName) {
            if ($this->groupMatches((string)$groupName, $groups)) {
                $this->logInfo('Found matching group: {group}', ['group' => $groupName]);
                $templateId = $this->findPermissionTemplateByName($templateName, $authMethod);
                if ($templateId) {
                    $this->logInfo('Mapped OIDC group {group} to permission template: {template} (ID: {id})', [
                        'group' => $groupName,
                        'template' => $templateName,
                        'id' => $templateId
                    ]);
                    return $templateId;
                } else {
                    $this->logWarning('Permission template {template} not found for group {group}', [
                        'template' => $templateName,
                        'group' => $groupName
                    ]);
                }
            }
        }

        if (!$useDefaultFallback) {
            $this->logInfo('No matching group mapping found for existing user, keeping current permissions');
            return null;
        }

        $this->logInfo('No matching groups found, proceeding to default template');

        // Fall back to default permission template
        $defaultTemplateName = $this->configManager->get($authMethod, 'default_permission_template', '');

        if (empty($defaultTemplateName)) {
            $this->logError('No default permission template configured and user has no matching groups. User provisioning failed.');
            return null;
        }

        $this->logInfo('Falling back to default permission template: {template}', ['template' => $defaultTemplateName]);

        $defaultTemplateId = $this->findPermissionTemplateByName($defaultTemplateName, $authMethod);

        if ($defaultTemplateId) {
            $this->logInfo('Using default permission template: {template} (ID: {id})', [
                'template' => $defaultTemplateName,
                'id' => $defaultTemplateId
            ]);
            return $defaultTemplateId;
        }

        // Fail closed. Picking "any available template" resolved to the lowest id,
        // which is the bundled Administrator template, so a renamed or deleted
        // default silently provisioned external identities as superusers.
        $this->logError(
            'Default permission template {template} not found in database; refusing to provision user.',
            ['template' => $defaultTemplateName]
        );

        return null;
    }

    /**
     * Whether the user's current template is one of the templates the provider's group
     * mapping grants. Reads names directly, without the superuser gate of the grant path,
     * and fails closed: a lookup error counts as "holds".
     */
    private function userHoldsMappedTemplate(int $userId, string $authMethod): bool
    {
        try {
            $stmt = $this->db->prepare("SELECT perm_templ FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $current = (int)$stmt->fetchColumn();
            if ($current <= 0) {
                return false;
            }

            $mapping = $this->configManager->get($authMethod, 'permission_template_mapping', []);
            foreach (is_array($mapping) ? $mapping : [] as $templateName) {
                // Numeric names are matched as the grant path coerces them
                if (!is_scalar($templateName)) {
                    continue;
                }
                // Resolved as the grant path resolves it, so a same-named duplicate does not count
                if ($this->resolveTemplateIdByName((string)$templateName) === $current) {
                    return true;
                }
            }
        } catch (\Exception $e) {
            $this->logError('Error checking whether the current template is group-mapped: {error}', ['error' => $e->getMessage()]);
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
     * Get the database username for a user ID
     * Used to set correct session username when linking existing users
     */
    public function getDatabaseUsername(int $userId): ?string
    {
        try {
            $stmt = $this->db->prepare("SELECT username FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            return $result ? $result['username'] : null;
        } catch (\Exception $e) {
            $this->logError('Error getting database username for user ID {userId}: {error}', [
                'userId' => $userId,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    /**
     * Template names are not unique, so a user-type template wins over a group-type one
     * and the lowest id wins among equals; the same name always resolves to the same row.
     */
    private function resolveTemplateIdByName(string $templateName): ?int
    {
        // Accent-exact match, so an IdP-asserted claim cannot map to a look-alike template.
        $match = DbCompat::accentSensitiveEquals($this->dbType, 'name');
        $stmt = $this->db->prepare(
            "SELECT id FROM perm_templ WHERE $match ORDER BY CASE WHEN template_type = 'user' THEN 0 ELSE 1 END, id LIMIT 1"
        );
        $stmt->execute([$templateName]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ? (int)$result['id'] : null;
    }

    private function findPermissionTemplateByName(string $templateName, string $authMethod): ?int
    {
        try {
            $templateId = $this->resolveTemplateIdByName($templateName);
            if ($templateId === null) {
                return null;
            }

            if (!$this->superuserProvisioningAllowed($authMethod) && $this->templateGrantsSuperuser($templateId)) {
                $this->logWarning(
                    'Refusing to provision superuser template {template} from {method}; '
                    . 'set allow_superuser_provisioning to permit it',
                    ['template' => $templateName, 'method' => strtoupper($authMethod)]
                );
                return null;
            }

            return $templateId;
        } catch (\Exception $e) {
            $this->logError('Error finding permission template by name: {error}', ['error' => $e->getMessage()]);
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
            $this->logError('Error checking template permissions: {error}', ['error' => $e->getMessage()]);
            return true;
        }
    }

    /**
     * Whether membership of this group would confer superuser rights on its members.
     */
    private function groupGrantsSuperuser(int $groupId): bool
    {
        try {
            $stmt = $this->db->prepare("SELECT perm_templ FROM user_groups WHERE id = :id");
            $stmt->bindValue(':id', $groupId, PDO::PARAM_INT);
            $stmt->execute();
            $permTemplId = $stmt->fetchColumn();

            return $permTemplId !== false && $this->templateGrantsSuperuser((int)$permTemplId);
        } catch (\Exception $e) {
            $this->logError('Error checking group permissions: {error}', ['error' => $e->getMessage()]);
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
            $stmt = $this->db->prepare("SELECT id FROM users WHERE username = ?");
            $stmt->execute([$username]);
            return $stmt->fetch() !== false;
        } catch (\Exception $e) {
            $this->logError('Error checking username existence: {error}', ['error' => $e->getMessage()]);
            return true; // Assume it exists to be safe
        }
    }


    /**
     * Determine authentication method from the UserInfo type being used
     * This prevents ambiguity when OIDC and SAML providers have the same provider ID
     */
    private function determineAuthMethodFromUserInfo(UserInfoInterface $userInfo): string
    {
        if ($userInfo instanceof SamlUserInfo) {
            return self::AUTH_METHOD_SAML;
        }
        if ($userInfo instanceof OidcUserInfo) {
            return self::AUTH_METHOD_OIDC;
        }
        if ($userInfo instanceof LdapUserInfo) {
            return self::AUTH_METHOD_LDAP;
        }

        // Fallback to OIDC for backward compatibility with unknown types
        return self::AUTH_METHOD_OIDC;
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

            // Find orphaned OIDC links
            $stmt = $this->db->prepare("
                SELECT oul.id, oul.user_id, oul.provider_id, oul.username
                FROM oidc_user_links oul
                LEFT JOIN users u ON oul.user_id = u.id
                WHERE u.id IS NULL
            ");
            $stmt->execute();
            $orphanedLinks = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($orphanedLinks)) {
                $this->logInfo('Found {count} orphaned external auth links to clean up', ['count' => count($orphanedLinks)]);

                foreach ($orphanedLinks as $link) {
                    $this->logInfo('Cleaning up orphaned link: user_id={user_id}, provider={provider}, username={username}', [
                        'user_id' => $link['user_id'],
                        'provider' => $link['provider_id'],
                        'username' => $link['username']
                    ]);
                }

                // Delete all orphaned links
                $stmt = $this->db->prepare("
                    DELETE FROM oidc_user_links
                    WHERE user_id NOT IN (SELECT id FROM users)
                ");
                $stmt->execute();
                $cleanupCount = $stmt->rowCount();

                $this->logInfo('Successfully cleaned up {count} orphaned external auth links', ['count' => $cleanupCount]);
            } else {
                $this->logInfo('No orphaned external auth links found');
            }

            return [
                'success' => true,
                'cleaned_up_count' => $cleanupCount,
                'orphaned_links' => $orphanedLinks
            ];
        } catch (\Exception $e) {
            $this->logError('Error cleaning up orphaned auth links: {error}', ['error' => $e->getMessage()]);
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
            $this->logInfo('Checking for orphaned SAML links for subject: {subject}', ['subject' => $subject]);

            // Find orphaned links for this specific subject
            $stmt = $this->db->prepare("
                SELECT sul.id, sul.user_id
                FROM saml_user_links sul
                LEFT JOIN users u ON sul.user_id = u.id
                WHERE sul.saml_subject{$this->binaryCollation} = ? AND sul.provider_id{$this->binaryCollation} = ? AND u.id IS NULL
            ");
            $stmt->execute([$subject, $providerId]);
            $orphanedLinks = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($orphanedLinks)) {
                $this->logWarning('Found {count} orphaned SAML links for subject {subject}, cleaning up...', [
                    'count' => count($orphanedLinks),
                    'subject' => $subject
                ]);

                $linkIds = array_column($orphanedLinks, 'id');
                $placeholders = str_repeat('?,', count($linkIds) - 1) . '?';
                $deleteStmt = $this->db->prepare("DELETE FROM saml_user_links WHERE id IN ($placeholders)");
                $deleteStmt->execute($linkIds);

                $this->logInfo('Successfully cleaned up {count} orphaned SAML links', ['count' => count($orphanedLinks)]);
            }
        } catch (\Exception $e) {
            $this->logError('Error cleaning up orphaned SAML links: {error}', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Clean up orphaned OIDC user links that reference non-existent users
     */
    private function cleanupOrphanedOidcLinks(string $subject, string $providerId): void
    {
        try {
            $this->logInfo('Checking for orphaned OIDC links for subject: {subject}', ['subject' => $subject]);

            // Find orphaned links for this specific subject
            $stmt = $this->db->prepare("
                SELECT oul.id, oul.user_id
                FROM oidc_user_links oul
                LEFT JOIN users u ON oul.user_id = u.id
                WHERE oul.oidc_subject{$this->binaryCollation} = ? AND oul.provider_id{$this->binaryCollation} = ? AND u.id IS NULL
            ");
            $stmt->execute([$subject, $providerId]);
            $orphanedLinks = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($orphanedLinks)) {
                $this->logWarning('Found {count} orphaned OIDC links for subject {subject}, cleaning up...', [
                    'count' => count($orphanedLinks),
                    'subject' => $subject
                ]);

                $linkIds = array_column($orphanedLinks, 'id');
                $placeholders = str_repeat('?,', count($linkIds) - 1) . '?';
                $deleteStmt = $this->db->prepare("DELETE FROM oidc_user_links WHERE id IN ($placeholders)");
                $deleteStmt->execute($linkIds);

                $this->logInfo('Successfully cleaned up {count} orphaned OIDC links', ['count' => count($orphanedLinks)]);
            }
        } catch (\Exception $e) {
            $this->logError('Error cleaning up orphaned OIDC links: {error}', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Synchronize group membership, failing closed: a plan or removal error means a
     * revoked group may still be held, so the caller refuses the sign-in.
     *
     * @return bool false when the sync could not be completed
     */
    private function applyGroupMembership(int $userId, array $externalGroups, string $authMethod): bool
    {
        try {
            $this->syncGroupMembership($userId, $externalGroups, $authMethod);
            return true;
        } catch (\Throwable $e) {
            $this->logError('Group membership sync failed for user {userId}: {error}', [
                'userId' => $userId,
                'error' => $e->getMessage(),
            ]);
            return false;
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
    private function syncGroupMembership(int $userId, array $externalGroups, string $authMethod): void
    {
        $groupMapping = $this->configManager->get($authMethod, 'group_mapping', []);

        if (empty($groupMapping)) {
            $this->logDebug('No group mapping configured for {method}, skipping group membership sync', [
                'method' => strtoupper($authMethod)
            ]);
            return;
        }

        $this->logDebug('Synchronizing group membership for user {userId} based on {method} groups: {groups}', [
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
                    $this->logWarning('Poweradmin group {group} from {method} group_mapping not found', [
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

                $this->logWarning(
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
            $placeholders = implode(',', array_fill(0, count($allMappedIds), '?'));
            $stmt = $this->db->prepare("SELECT group_id FROM user_group_members WHERE user_id = ? AND group_id IN ($placeholders)");
            $stmt->execute([$userId, ...$allMappedIds]);
            $currentGroupIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }

        foreach (array_diff($currentGroupIds, $targetGroupIds) as $groupId) {
            if ($this->removeUserFromGroup($userId, $groupId)) {
                $this->logInfo('Removed user {userId} from group: {group} (no longer in external group)', [
                    'userId' => $userId,
                    'group' => $idToName[$groupId] ?? $groupId
                ]);
            }
        }

        $addedGroups = [];
        foreach (array_diff($targetGroupIds, $currentGroupIds) as $groupId) {
            if ($this->addUserToGroup($userId, $groupId)) {
                $addedGroups[] = $idToName[$groupId] ?? $groupId;
            }
        }

        if (!empty($addedGroups)) {
            $this->logInfo('User {userId} membership synchronized, in groups: {groups}', [
                'userId' => $userId,
                'groups' => implode(', ', $addedGroups)
            ]);
        }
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
            // Accent-exact match, so an IdP-asserted claim cannot map to a look-alike group.
            $match = DbCompat::accentSensitiveEquals($this->dbType, 'name');
            $stmt = $this->db->prepare("SELECT id FROM user_groups WHERE $match");
            $stmt->execute([$groupName]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            return $result ? (int)$result['id'] : null;
        } catch (\Exception $e) {
            $this->logError('Error finding group by name: {error}', ['error' => $e->getMessage()]);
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
            // Check if membership already exists
            $stmt = $this->db->prepare("SELECT id FROM user_group_members WHERE group_id = ? AND user_id = ?");
            $stmt->execute([$groupId, $userId]);

            if ($stmt->fetch()) {
                return true;
            }

            // Add user to group
            $stmt = $this->db->prepare("INSERT INTO user_group_members (group_id, user_id, created_at) VALUES (?, ?, CURRENT_TIMESTAMP)");
            $stmt->execute([$groupId, $userId]);

            return true;
        } catch (\Exception $e) {
            $this->logError('Error adding user {userId} to group {groupId}: {error}', [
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
     * @return bool True if user was removed, false if they weren't a member
     * @throws \PDOException when the delete fails
     */
    private function removeUserFromGroup(int $userId, int $groupId): bool
    {
        $stmt = $this->db->prepare("DELETE FROM user_group_members WHERE group_id = ? AND user_id = ?");
        $stmt->execute([$groupId, $userId]);

        return $stmt->rowCount() > 0;
    }
}
