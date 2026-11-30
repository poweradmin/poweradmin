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
use Poweradmin\Domain\Enum\AuthMethod;
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Domain\ValueObject\OidcUserInfo;
use Poweradmin\Domain\ValueObject\SamlUserInfo;
use Poweradmin\Domain\ValueObject\UserInfoInterface;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Database\DbCompat;
use Poweradmin\Infrastructure\Logger\Logger;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use ReflectionClass;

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
    public const AUTH_METHOD_SQL = 'sql';
    public const AUTH_METHOD_LDAP = 'ldap';
    public const AUTH_METHOD_OIDC = 'oidc';
    public const AUTH_METHOD_SAML = 'saml';

    private PDO $db;
    private ConfigurationManager $configManager;
    private UserManager $userManager;
    private DbUserRepository $userRepository;

    /** Collation clause forcing byte-exact matches on OIDC/SAML subject lookups. */
    private string $binaryCollation;
    private string $dbType;

    public function __construct(
        PDO $connection,
        ConfigurationManager $configManager,
        Logger $logger
    ) {
        $shortClassName = (new ReflectionClass(self::class))->getShortName();
        parent::__construct($logger, $shortClassName);

        $this->db = $connection;
        $this->configManager = $configManager;
        $this->userManager = new UserManager($connection, $configManager);
        $this->userRepository = new DbUserRepository($connection, $configManager);
        $this->dbType = (string)$connection->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->binaryCollation = DbCompat::binaryCollation($this->dbType);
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
            // First, try to find existing user by subject
            $existingUserId = $authMethod === self::AUTH_METHOD_SAML
                ? $this->findUserBySamlSubject($userInfo->getSubject(), $providerId)
                : $this->findUserByOidcSubject($userInfo->getSubject(), $providerId);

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
                ($authConfig['link_by_email'] ?? true)
                && !empty($userInfo->getEmail())
                && $this->emailClaimIsLinkable($userInfo)
            ) {
                $existingUserId = $this->findUserByEmail($userInfo->getEmail());

                if ($existingUserId !== null && $this->userHoldsSuperuserPermission($existingUserId)) {
                    // An address is not proof of identity, so it may never hand out
                    // the account that can rewrite every zone and every other user.
                    $this->logWarning('Refusing to link {method} identity to superuser account {id} by email', [
                        'method' => strtoupper($authMethod),
                        'id' => $existingUserId
                    ]);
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
                    // Whoever set this address on a password account could otherwise sign in with that
                    // password as the provider identity. Returning here also keeps auto-provisioning
                    // from creating a second active account with the same email.
                    $this->logWarning(
                        'Refusing {method} sign-in: its email matches account {id}, which signs in with a local password; clear that password or the address to let the identity link',
                        ['method' => strtoupper($authMethod), 'id' => $existingUserId]
                    );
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
                    if ($authMethod === self::AUTH_METHOD_SAML) {
                        $this->linkSamlToExistingUser($existingUserId, $userInfo, $providerId);
                    } else {
                        $this->linkOidcToExistingUser($existingUserId, $userInfo, $providerId);
                    }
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

    /**
     * Whether the provider vouched for the email address it just sent.
     */
    private function emailClaimIsLinkable(UserInfoInterface $userInfo): bool
    {
        $claims = $userInfo->getRawData();
        if (!array_key_exists('email_verified', $claims)) {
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
            $this->logWarning('Provider reported email_verified=false; skipping email-based account linking');
        }

        return $isVerified;
    }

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

    private function accountHasLocalPassword(int $userId): bool
    {
        try {
            $stmt = $this->db->prepare('SELECT password FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $hash = $stmt->fetchColumn();

            return !is_string($hash) || ($hash !== '' && !in_array($hash, ['LDAP_USER', 'REMOTE_USER'], true));
        } catch (\Exception $e) {
            // Fail closed: an unreadable account must not be linked
            $this->logError('Error checking local password: {error}', ['error' => $e->getMessage()]);
            return true;
        }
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

            // Generate a unique username if needed
            $username = $this->ensureUniqueUsername($userInfo->getUsername());
            $this->logInfo('Final username for creation: {username}', ['username' => $username]);

            // A directory or provider address another account holds would break its password reset
            $email = $userInfo->getEmail();
            if ($email !== '' && $this->emailHeldByAnotherUser($email, 0)) {
                $this->logWarning('Not storing email for new user {username}: another account already holds the address', ['username' => $username]);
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
                'sso', // Template assigned via SSO provisioning
                0,  // use_ldap = 0 for external auth users
                $authMethod  // auth_method (oidc, saml, etc.)
            ]);

            if (!$success) {
                $errorInfo = $stmt->errorInfo();
                $this->logError('Database INSERT failed. PDO Error: {error}', ['error' => $errorInfo]);
                throw new \RuntimeException('Failed to insert user. PDO Error: ' . implode(' - ', $errorInfo));
            }

            $userId = (int)$this->db->lastInsertId();
            $this->logInfo('User INSERT successful, new user ID: {userId}', ['userId' => $userId]);

            // Link identity to user
            $this->logInfo('Linking {method} identity to user ID: {userId}', ['method' => strtoupper($authMethod), 'userId' => $userId]);
            if ($authMethod === self::AUTH_METHOD_SAML) {
                $this->linkSamlToExistingUser($userId, $userInfo, $providerId);
            } else {
                $this->linkOidcToExistingUser($userId, $userInfo, $providerId);
            }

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
            $this->logError('Error creating new OIDC user: {error} at {origin}', [
                'error' => $e->getMessage(),
                'origin' => $e->getFile() . ':' . $e->getLine()
            ]);
            return null;
        }
    }

    private function emailHeldByAnotherUser(string $email, int $userId): bool
    {
        $match = DbCompat::caseInsensitiveEquals($this->dbType, 'email');
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM users WHERE $match AND id <> ?");
        $stmt->execute([$email, $userId]);

        return (int)$stmt->fetchColumn() > 0;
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

            // Update user information if configured to sync
            $authConfig = $this->getAuthMethodConfig($authMethod);
            if ($authConfig['sync_user_info'] ?? true) {
                if (!empty($userInfo->getDisplayName())) {
                    $updateFields[] = 'fullname = ?';
                    $updateValues[] = $this->limitFullName(UserManager::cleanFullname((string)$userInfo->getDisplayName()));
                }

                if (!empty($userInfo->getEmail())) {
                    if (!$this->emailFitsColumn($userInfo->getEmail())) {
                        $this->logWarning('Not syncing email to user {userId}: the address is longer than {max} characters', [
                            'userId' => $userId,
                            'max' => self::MAX_EMAIL_LENGTH
                        ]);
                    } elseif ($this->emailHeldByAnotherUser($userInfo->getEmail(), $userId)) {
                        $this->logWarning('Skipping email sync for user {userId}: another account already holds the address', ['userId' => $userId]);
                    } else {
                        $updateFields[] = 'email = ?';
                        $updateValues[] = $userInfo->getEmail();
                    }
                }
            }

            // Only update auth_method if it's safe to do so (prevent overwriting LDAP/other methods)
            $currentAuthMethod = $this->getCurrentUserAuthMethod($userId);
            if ($this->shouldUpdateAuthMethod($currentAuthMethod, $authMethod)) {
                $updateFields[] = 'auth_method = ?';
                $updateValues[] = $authMethod;
                $this->logInfo('Updating auth_method from {old} to {new} for user {userId}', [
                    'old' => $currentAuthMethod,
                    'new' => $authMethod,
                    'userId' => $userId
                ]);
            } else {
                $this->logInfo('Preserving existing auth_method {current} for user {userId} (not overwriting with {new})', [
                    'current' => $currentAuthMethod,
                    'new' => $authMethod,
                    'userId' => $userId
                ]);
            }

            // Update permission template based on current groups
            $newPermissionTemplateId = $this->determinePermissionTemplate($userInfo->getGroups(), $authMethod, false);
            if ($newPermissionTemplateId) {
                $updateFields[] = 'perm_templ = ?';
                $updateValues[] = $newPermissionTemplateId;
                $updateFields[] = 'perm_templ_source = ?';
                $updateValues[] = 'sso';
            } else {
                // No group mapping matched - check if we should revoke SSO-assigned template
                $currentSource = $this->getPermTemplSource($userId);
                if ($currentSource === 'sso') {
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
        $this->logInfo('Determining permission template for groups: {groups}', ['groups' => $groups]);

        $permissionTemplateMapping = $this->configManager->get($authMethod, 'permission_template_mapping', []);
        $this->logInfo('Available permission template mappings: {mappings}', ['mappings' => $permissionTemplateMapping]);

        // Check if user's groups match any configured mappings
        foreach ($permissionTemplateMapping as $groupName => $templateName) {
            $this->logInfo('Checking if group {groupName} is in user groups', ['groupName' => $groupName]);
            if ($this->groupMatches((string)$groupName, $groups)) {
                $this->logInfo('Found matching group: {group}', ['group' => $groupName]);
                $templateId = $this->findPermissionTemplateByName($templateName);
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

        $defaultTemplateId = $this->findPermissionTemplateByName($defaultTemplateName);

        if ($defaultTemplateId) {
            $this->logInfo('Using default permission template: {template} (ID: {id})', [
                'template' => $defaultTemplateName,
                'id' => $defaultTemplateId
            ]);
            return $defaultTemplateId;
        }

        // No arbitrary fallback: the lowest template id is the bundled Administrator
        // template, so guessing one would hand out superuser access.
        $this->logError('Default permission template {template} not found in database!', ['template' => $defaultTemplateName]);

        return null;
    }

    private function getPermTemplSource(int $userId): ?string
    {
        try {
            $stmt = $this->db->prepare("SELECT perm_templ_source FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $result = $stmt->fetchColumn();
            return $result ?: null;
        } catch (\Exception $e) {
            $this->logError('Error getting perm_templ_source for user {userId}: {error}', [
                'userId' => $userId,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    /**
     * Whether the user's current template is one of the templates the provider's group
     * mapping grants. Fails closed: a lookup error counts as "holds".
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
        return $this->findPermissionTemplateByName($defaultTemplateName);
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
        $stmt = $this->db->prepare(
            "SELECT id FROM perm_templ WHERE name = ? ORDER BY CASE WHEN template_type = 'user' THEN 0 ELSE 1 END, id LIMIT 1"
        );
        $stmt->execute([$templateName]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ? (int)$result['id'] : null;
    }

    private function findPermissionTemplateByName(string $templateName): ?int
    {
        try {
            return $this->resolveTemplateIdByName($templateName);
        } catch (\Exception $e) {
            $this->logError('Error finding permission template by name: {error}', ['error' => $e->getMessage()]);
            return null;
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
     * Get the current auth_method for a user
     */
    private function getCurrentUserAuthMethod(int $userId): ?string
    {
        try {
            $stmt = $this->db->prepare("SELECT auth_method FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            return $result ? $result['auth_method'] : null;
        } catch (\Exception $e) {
            $this->logError('Error getting current auth method for user {userId}: {error}', [
                'userId' => $userId,
                'error' => $e->getMessage()
            ]);
            return null;
        }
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
            $this->logInfo('No group mapping configured for {method}, skipping group membership sync', [
                'method' => strtoupper($authMethod)
            ]);
            return;
        }

        $this->logInfo('Synchronizing group membership for user {userId} based on {method} groups: {groups}', [
            'userId' => $userId,
            'method' => strtoupper($authMethod),
            'groups' => $externalGroups
        ]);

        // Determine which Poweradmin groups the user should be in based on external groups.
        // Each mapping value may be a single group name (legacy format) or a list of
        // group names, letting one external group grant access to several Poweradmin groups.
        $targetGroupIds = [];
        $targetGroupNames = [];
        foreach ($groupMapping as $externalGroupName => $mappedValue) {
            if (!$this->groupMatches((string)$externalGroupName, $externalGroups)) {
                continue;
            }
            foreach ($this->normalizeMappedGroupNames($mappedValue) as $poweradminGroupName) {
                $groupId = $this->findGroupByName($poweradminGroupName);
                if ($groupId) {
                    $targetGroupIds[$groupId] = $groupId;
                    $targetGroupNames[$groupId] = $poweradminGroupName;
                } else {
                    $this->logWarning('Poweradmin group {group} not found for mapping from external group {external}', [
                        'group' => $poweradminGroupName,
                        'external' => $externalGroupName
                    ]);
                }
            }
        }
        $targetGroupIds = array_values($targetGroupIds);

        // Get all mapped Poweradmin group IDs (regardless of current external groups)
        $allMappedGroupIds = [];
        $allMappedGroupNames = [];
        foreach ($groupMapping as $mappedValue) {
            foreach ($this->normalizeMappedGroupNames($mappedValue) as $poweradminGroupName) {
                $groupId = $this->findGroupByName($poweradminGroupName);
                if ($groupId) {
                    $allMappedGroupIds[$groupId] = $groupId;
                    $allMappedGroupNames[$groupId] = $poweradminGroupName;
                }
            }
        }
        $allMappedGroupIds = array_values($allMappedGroupIds);

        // Remove user from mapped groups they should no longer be in
        $groupsToRemove = array_diff($allMappedGroupIds, $targetGroupIds);
        foreach ($groupsToRemove as $groupId) {
            if ($this->removeUserFromGroup($userId, $groupId)) {
                $this->logInfo('Removed user {userId} from group: {group} (no longer in external group)', [
                    'userId' => $userId,
                    'group' => $allMappedGroupNames[$groupId] ?? $groupId
                ]);
            }
        }

        // Add user to groups they should be in
        $addedGroups = [];
        foreach ($targetGroupIds as $groupId) {
            if ($this->addUserToGroup($userId, $groupId)) {
                $addedGroups[] = $targetGroupNames[$groupId];
            }
        }

        if (!empty($addedGroups)) {
            $this->logInfo('User {userId} membership synchronized, in groups: {groups}', [
                'userId' => $userId,
                'groups' => implode(', ', $addedGroups)
            ]);
        } else {
            $this->logInfo('User {userId} not a member of any mapped groups', ['userId' => $userId]);
        }
    }

    /**
     * Whether a permission_template_mapping / group_mapping key names one of the
     * user's external groups.
     *
     * PHP stores a numeric array key as an int, so a group id such as '1001'
     * arrives here as an integer while the claim carries strings. Some providers
     * also emit the claim itself as JSON numbers, so both sides are compared as
     * strings and either representation matches.
     *
     * @param string $configKey Mapping key from configuration
     * @param array $groups External group values from the identity provider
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
            $stmt = $this->db->prepare("SELECT id FROM user_groups WHERE name = ?");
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
