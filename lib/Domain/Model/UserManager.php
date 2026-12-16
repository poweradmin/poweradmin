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

namespace Poweradmin\Domain\Model;

use PDO;
use Poweradmin\Application\Service\UserAuthenticationService;
use Poweradmin\Domain\Repository\UserRepository;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\Dns\DomainManager;
use Poweradmin\Domain\Service\PermissionService;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\Service\Validator;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use Poweradmin\Infrastructure\Service\DnsServiceFactory;
use Poweradmin\Infrastructure\Service\MessageService;
use Poweradmin\Domain\Service\SessionKeys;
use Poweradmin\Domain\Enum\AuthMethod;
use Poweradmin\Application\Service\DnsBackendProviderFactory;
use Poweradmin\Infrastructure\Database\DbCompat;
use Poweradmin\Infrastructure\Database\SharedZoneIds;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class UserManager
{
    private PDO $db;
    private ConfigurationManager $config;
    private MessageService $messageService;
    private ?PermissionService $permissionService = null;
    private ?ApiPermissionService $apiPermissionService = null;
    private ?UserRepository $userRepository = null;
    private LoggerInterface $logger;

    public function __construct(PDO $db, ConfigurationManager $config, ?LoggerInterface $logger = null)
    {
        $this->db = $db;
        $this->config = $config;
        $this->messageService = new MessageService();
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Check if the logged-in user has the given permission (admins always pass)
     */
    private function hasPermission(string $permission): bool
    {
        $userId = (new UserContextService())->getLoggedInUserId();
        if ($userId === null) {
            return false;
        }
        $this->permissionService ??= new PermissionService(new DbUserRepository($this->db, $this->config));
        return $this->permissionService->hasPermission($userId, $permission);
    }

    /**
     * Check whether the caller may write the given permission template.
     *
     * The rules live in ApiPermissionService so the web and the API cannot drift;
     * this only turns its fixed contract strings into localized UI messages.
     *
     * @param ?int $targetUserId Account being written, or null when creating one
     * @return ?string Error to surface, or null when the assignment is allowed
     */
    private function permissionTemplateAssignmentError(int $permTemplId, ?int $targetUserId): ?string
    {
        $userId = (new UserContextService())->getLoggedInUserId();
        if ($userId === null) {
            return _('You do not have the permission to change the permission template.');
        }

        $this->apiPermissionService ??= new ApiPermissionService($this->db);

        return match ($this->apiPermissionService->checkPermissionTemplateAssignment($userId, $targetUserId, $permTemplId)) {
            null => null,
            ApiPermissionService::TEMPLATE_SELF_ASSIGN_DENIED =>
                _('Changing your own permission template requires the permission to edit other users.'),
            ApiPermissionService::TEMPLATE_SUPERUSER_DENIED =>
                _('Assigning a permission template with administrator rights requires administrator rights.'),
            ApiPermissionService::TEMPLATE_SUBSET_DENIED =>
                _('You can only assign a permission template whose permissions you already hold.'),
            default => _('You do not have the permission to change the permission template.'),
        };
    }

    /**
     * Reject a permission template write, reporting the reason to the user.
     *
     * An unchanged ordinary template is not gated, so a self-editor keeps being
     * able to save their own profile. Leaving a superuser template in place is
     * still gated, otherwise relabelling nothing would hand a delegated manager
     * write access to a protected account.
     *
     * @param ?int $currentTemplId Template the account holds now, null when creating one
     * @param ?int $targetUserId Account being written, null when creating one
     */
    private function templateAssignmentRejected(?int $currentTemplId, int $newTemplId, ?int $targetUserId): bool
    {
        $this->apiPermissionService ??= new ApiPermissionService($this->db);

        if ($currentTemplId === $newTemplId && !$this->apiPermissionService->templateGrantsSuperuser($newTemplId)) {
            return false;
        }

        $error = $this->permissionTemplateAssignmentError($newTemplId, $targetUserId);
        if ($error === null) {
            return false;
        }

        $this->messageService->addSystemError($error);

        return true;
    }

    /**
     * Refuse moving the last active super admin to a template without super admin.
     *
     * Same check as UserManagementService::assignPermissionTemplate(). Opt-in through
     * security.protect_last_admin_on_edit, so existing installs keep today's behaviour
     * until they turn it on.
     */
    private function lastAdminDemotionRejected(int $targetUserId, int $newTemplId): bool
    {
        if (!$this->config->get('security', 'protect_last_admin_on_edit', false)) {
            return false;
        }

        $this->userRepository ??= new DbUserRepository($this->db, $this->config);

        if (
            !$this->userRepository->isUberuser($targetUserId)
            || $this->userRepository->countUberusers() > 1
            || $this->userRepository->templateGrantsUberuser($newTemplId)
        ) {
            return false;
        }

        $this->messageService->addSystemError(_('Cannot remove super admin from the last remaining super admin user.'));

        return true;
    }

    /**
     * Check if Username Exists
     *
     * Checks if a given username exists in the database.
     *
     * @param string $user Username
     *
     * @return boolean true if exists, false if not
     */
    public static function userExists($db, string $user): bool
    {
        $stmt = $db->prepare("SELECT id FROM users WHERE username = :username");
        $stmt->execute([':username' => $user]);
        $response = $stmt->fetchColumn();
        return (bool)$response;
    }

    /**
     * Drops control characters, bidi controls and invisible separators, so a name
     * cannot carry line breaks into mail or spoof its display; joiners are kept.
     */
    public static function cleanFullname(string $fullname): string
    {
        $clean = preg_replace(
            '/[\p{Cc}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}\x{061C}\x{E0000}-\x{E007F}]/u',
            '',
            mb_scrub($fullname, 'UTF-8')
        );

        return $clean ?? '';
    }

    /**
     * Accepts what the original check accepted plus RFC 5322 local parts such as
     * user+tag@example.com, so no address that saved before is refused now (#1674).
     */
    public static function isAcceptableEmail(Validator $validation, string $email): bool
    {
        if ($validation->isValidEmail($email)) {
            return true;
        }
        $at = strrpos($email, '@');

        // The domain still has to pass the configured hostname policy (dns.strict_tld_check)
        return $at !== false
            && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && $validation->isValidEmail('a' . substr($email, $at));
    }

    /**
     * Switch off email MFA on an account whose address was changed by someone else.
     *
     * Email codes follow users.email, so an editor who sets the address would receive the
     * target's codes. The owner has to enrol again; other factors are left alone.
     *
     * @return bool True when an email MFA enrolment was disabled
     */
    public static function resetEmailMfaAfterForeignEmailChange(PDO $db, int $userId, ?string $oldEmail, string $newEmail, string $actorName): bool
    {
        if (strcasecmp((string)$oldEmail, $newEmail) === 0) {
            return false;
        }

        $dbType = (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $stmt = $db->prepare(
            "UPDATE user_mfa SET enabled = " . DbCompat::boolFalse($dbType) . ", verification_data = NULL, updated_at = :now
             WHERE user_id = :id AND type = 'email' AND enabled = " . DbCompat::boolTrue($dbType)
        );
        $stmt->execute([':now' => date('Y-m-d H:i:s'), ':id' => $userId]);
        if ($stmt->rowCount() === 0) {
            return false;
        }

        (new LegacyLogger($db))->logInfo(sprintf(
            'client_ip:%s user:%s operation:mfa_disable mfa_type:email target_user_id:%d reason:email_changed_by_other',
            (new IpAddressRetriever($_SERVER))->getClientIp(),
            $actorName,
            $userId
        ));

        return true;
    }

    /**
     * Check whether an email address is already assigned to a user.
     *
     * @param object $db PDO database connection
     * @param string $email Email address to look for
     * @param int|null $excludeUserId User to ignore (the account being edited)
     * @return bool True if another user already has this email
     */
    public static function emailExists($db, string $email, ?int $excludeUserId = null): bool
    {
        // Compare case-insensitively so User@x and user@x are treated as the same
        // address; PostgreSQL and SQLite match case-sensitively by default.
        $query = "SELECT id FROM users WHERE LOWER(email) = LOWER(:email)";
        $params = [':email' => $email];
        if ($excludeUserId !== null) {
            $query .= " AND id != :exclude_id";
            $params[':exclude_id'] = $excludeUserId;
        }
        $stmt = $db->prepare($query);
        $stmt->execute($params);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Delete User ID
     *
     * Delete a user from the system. Will also delete zones owned by user or
     * re-assign those zones to a new specified owner.
     * $zones is an array of zone 'zid's to delete or re-assign depending on
     * 'target' value [delete,new_owner] and 'newowner' value
     *
     * @param int $uid User ID to delete
     * @param array $zones Array of zones
     *
     * @return boolean true on success, false otherwise
     */
    public function deleteUser(int $uid, array $zones): bool
    {
        if (($uid != $_SESSION[SessionKeys::USERID] && !$this->hasPermission('user_edit_others')) || ($uid == $_SESSION[SessionKeys::USERID] && !$this->hasPermission('user_edit_own'))) {
            $this->messageService->addSystemError(_("You do not have the permission to delete this user."));

            return false;
        } else {
            // Same rule as the API: deleting the last active super admin would lock everyone out of administration
            $this->userRepository ??= new DbUserRepository($this->db, $this->config);
            if ($this->userRepository->isUberuser($uid) && $this->userRepository->countUberusers() <= 1) {
                $this->messageService->addSystemError(_('Cannot delete the last remaining super admin user.'));

                return false;
            }

            // A zone handed to the user being deleted would go with them; refuse before any zone is touched
            foreach ($zones as $zone) {
                if (is_array($zone) && ($zone['target'] ?? null) === 'new_owner' && (int)($zone['newowner'] ?? 0) === $uid) {
                    $this->messageService->addSystemError(_('The selected user already owns the zone.'));
                    return false;
                }
            }

            // Every decision is checked before the first zone is touched
            if (!$this->zoneDecisionsAllowed($uid, $zones)) {
                return false;
            }

            $domainManager = DnsServiceFactory::createDomainManager($this->db, $this->config);
            foreach ($zones as $zone) {
                if ($zone ['target'] == "delete") {
                    $domainManager->deleteDomain($zone ['zid']);
                } elseif ($zone ['target'] == "new_owner") {
                    DomainManager::handOverZone($this->db, (int)$zone ['zid'], $uid, (int)$zone ['newowner']);
                }
            }

            // Checked again under the lock; the zone work above cannot share the transaction
            $lock = $this->userRepository instanceof DbUserRepository ? $this->userRepository : null;
            $lockOwned = false;
            $removed = false;
            $email = null;
            try {
                $lockOwned = $lock?->beginUberuserLock() ?? false;
                if ($this->userRepository->isUberuser($uid) && $this->userRepository->countUberusers() <= 1) {
                    $this->messageService->addSystemError(_('Cannot delete the last remaining super admin user.'));

                    return false;
                }

                if (DnsBackendProviderFactory::isApiBackend($this->config)) {
                    // The user's named rows carry zones in API mode; an id one opens may open another zone once it goes
                    $stmt = $this->db->prepare("SELECT id FROM zones WHERE owner = :uid AND zone_name IS NOT NULL");
                    $stmt->execute([':uid' => $uid]);
                    SharedZoneIds::releaseIdsOpenedByRows($this->db, $stmt->fetchAll(PDO::FETCH_COLUMN), $this->logger);
                }
                $stmt = $this->db->prepare("DELETE FROM zones WHERE owner = :uid");
                $stmt->execute([':uid' => $uid]);

                (new DbUserRepository($this->db, $this->config))->deleteUserLinkedRows($uid);

                $stmt = $this->db->prepare("SELECT email FROM users WHERE id = :uid");
                $stmt->execute([':uid' => $uid]);
                $email = $stmt->fetchColumn();

                $stmt = $this->db->prepare("DELETE FROM users WHERE id = :uid");
                $stmt->execute([':uid' => $uid]);
                $removed = true;
            } finally {
                $lock?->endUberuserLock($lockOwned, $removed);
            }

            // Last, so a failure here cannot skip the template cleanup above
            if (is_string($email) && $email !== '') {
                (new DbUserRepository($this->db, $this->config))->deleteEmailRequestsIfUnused($email);
            }
        }
        return true;
    }

    /**
     * A decision may only name a zone the deleted user owns, and a delete needs the
     * caller's own delete right for that zone.
     *
     * @param array<int|string, mixed> $zones
     */
    private function zoneDecisionsAllowed(int $uid, array $zones): bool
    {
        if ($zones === []) {
            return true;
        }

        $callerId = (int)($_SESSION[SessionKeys::USERID] ?? 0);
        $repository = new DbUserRepository($this->db, $this->config);

        foreach ($zones as $zone) {
            // The no-JS form posts a "leave" row for every listed zone; those need no check
            if (!is_array($zone)) {
                $this->messageService->addSystemError(_('Invalid or unexpected input given.'));
                return false;
            }
            if (!in_array($zone['target'] ?? null, ['delete', 'new_owner'], true)) {
                continue;
            }

            $zid = (int)($zone['zid'] ?? 0);
            if ($zid <= 0 || !$repository->userOwnsZone($uid, $zid)) {
                $this->messageService->addSystemError(_('Invalid or unexpected input given.'));
                return false;
            }

            if ($zone['target'] !== 'delete') {
                continue;
            }
            $mayDelete = $this->hasPermission('zone_delete_others')
                || ($this->hasPermission('zone_delete_own') && $repository->userOwnsZone($callerId, $zid));
            if (!$mayDelete) {
                $this->messageService->addSystemError(_("You do not have the permission to delete a zone."));
                return false;
            }
        }

        return true;
    }

    /**
     * Modify User Details
     *
     * Edit the information of a user. Sloppy implementation with too many queries.
     *
     * @param int $id User ID
     * @param string $user Username
     * @param string $fullname Full Name
     * @param string $email Email address
     * @param string $perm_templ Permission Template Name
     * @param string $description Description
     * @param int $active Active User
     * @param string $user_password Password
     *
     * @return boolean true if succesful, false otherwise
     */
    public function editUser(int $id, string $user, string $fullname, string $email, string $perm_templ, string $description, int $active, #[\SensitiveParameter] string $user_password, $useLdap): bool
    {
        $perm_edit_own = $this->hasPermission('user_edit_own');
        $perm_edit_others = $this->hasPermission('user_edit_others');

        if (($id == $_SESSION[SessionKeys::USERID] && $perm_edit_own) || ($id != $_SESSION[SessionKeys::USERID] && $perm_edit_others)) {
            // Fetch the current record up front: needed for the username-change check
            // below and to know whether this is an externally authenticated user.
            $stmt = $this->db->prepare("SELECT username, email, auth_method, perm_templ FROM users WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $usercheck = $stmt->fetch();

            // External-auth users have an IdP-managed email that may legitimately be
            // empty, so skip the format check for them; internal users still need a
            // valid address. Only OIDC/SAML emails are IdP-managed; LDAP accounts
            // keep Poweradmin-maintained identity fields, so they are validated.
            $newAuthMethod = self::resolveAuthMethod((bool)$useLdap, $usercheck['auth_method'] ?? null);
            $isIdpManagedEmail = AuthMethod::fromDb($newAuthMethod)
                ->isIdpManaged((bool)$this->config->get('ldap', 'sync_user_info', false));
            $validation = new Validator($this->config);
            if (!$isIdpManagedEmail && !self::isAcceptableEmail($validation, $email)) {
                $this->messageService->addSystemError(_('Enter a valid email address.'));

                return false;
            }

            if ($active != 1) {
                $active = 0;
            }

            // Before updating the database we need to check whether the user wants to
            // change the username. If the user wants to change the username, we need
            // to make sure it doesn't already exist.

            if ((string)$usercheck['username'] !== $user) {
                // Username of user ID in the database is different from the name
                // we have been given. User wants a change of username. Now, make
                // sure it doesn't already exist.

                $stmt = $this->db->prepare("SELECT id FROM users WHERE username = :username");
                $stmt->execute([':username' => $user]);
                $response = $stmt->fetchColumn();
                if ($response) {
                    $this->messageService->addSystemError(_('Username exist already, please choose another one.'));

                    return false;
                }
            }

            // Reject a changed email that another account already uses; unchanged
            // addresses stay editable even if existing data contains duplicates.
            if ($email !== '' && strcasecmp($email, (string)$usercheck['email']) !== 0 && self::emailExists($this->db, $email, $id)) {
                $this->messageService->addSystemError(_('Email address already exists, please choose another one.'));

                return false;
            }

            // So, user doesn't want to change username or, if he wants, there is not
            // another user that goes by the wanted username. So, go ahead!

            $query = "UPDATE users SET username = :username, fullname = :fullname, email = :email";

            $mayAssignTemplate = $this->hasPermission('user_edit_templ_perm');

            $lock = null;
            $lockOwned = false;
            if ($mayAssignTemplate && $this->config->get('security', 'protect_last_admin_on_edit', false)) {
                $this->userRepository ??= new DbUserRepository($this->db, $this->config);
                $lock = $this->userRepository instanceof DbUserRepository ? $this->userRepository : null;
                $lockOwned = $lock?->beginUberuserLock() ?? false;
            }
            $saved = false;
            $passwordHash = null;
            try {
                if ($mayAssignTemplate) {
                    if ($this->templateAssignmentRejected((int)$usercheck['perm_templ'], (int)$perm_templ, $id)) {
                        return false;
                    }

                    if ($this->lastAdminDemotionRejected($id, (int)$perm_templ)) {
                        return false;
                    }

                    $query .= ", perm_templ = :perm_templ, perm_templ_source = 'admin'";
                }

                $query .= ", description = :description, active = :active, use_ldap = :use_ldap, auth_method = :auth_method";

                $edit_own_perm = $this->hasPermission('user_edit_own');
                $passwd_edit_others_perm = $this->hasPermission('user_passwd_edit_others');
                // Changing another user's password requires user_passwd_edit_others;
                // without it the posted password is ignored and the other fields still save.
                $may_set_password = $id == $_SESSION[SessionKeys::USERID] ? ($edit_own_perm || $passwd_edit_others_perm) : $passwd_edit_others_perm;

                if ($user_password != "" && $may_set_password) {
                    $config = ConfigurationManager::getInstance();
                    $config->initialize();
                    $userAuthService = new UserAuthenticationService(
                        $config->get('security', 'password_encryption', 'bcrypt'),
                        $config->get('security', 'password_cost', 12)
                    );

                    $passwordHash = $useLdap ? 'LDAP_USER' : $userAuthService->hashPassword($user_password);
                    $query .= ", password = :password";
                }

                $query .= " WHERE id = :id";

                $stmt = $this->db->prepare($query);

                $stmt->bindValue(':username', $user, PDO::PARAM_STR);
                $stmt->bindValue(':fullname', self::cleanFullname($fullname), PDO::PARAM_STR);
                $stmt->bindValue(':email', $email, PDO::PARAM_STR);
                $stmt->bindValue(':description', $description, PDO::PARAM_STR);
                $stmt->bindValue(':active', $active, PDO::PARAM_INT);
                $stmt->bindValue(':use_ldap', $useLdap ?: 0, PDO::PARAM_INT);

                $stmt->bindValue(':auth_method', $newAuthMethod, PDO::PARAM_STR);
                $stmt->bindValue(':id', $id, PDO::PARAM_INT);

                if ($mayAssignTemplate) {
                    $stmt->bindValue(':perm_templ', $perm_templ, PDO::PARAM_INT);
                }

                if ($passwordHash !== null) {
                    $stmt->bindValue(':password', $passwordHash, PDO::PARAM_STR);
                }

                $stmt->execute();
                $saved = true;
                $this->dropSsoLinksOnMoveToLdap($id, $usercheck['auth_method'] ?? null, $newAuthMethod);
                $this->resetEmailMfaWhenEditedByOther((int)$id, $usercheck['email'] ?? null, $email);
            } finally {
                $lock?->endUberuserLock($lockOwned, $saved);
            }
            if ($passwordHash !== null) {
                (new DbUserRepository($this->db, $this->config))->expireResetTokensForUser((int)$id, isset($usercheck['email']) ? (string)$usercheck['email'] : null);
            }
        } else {
            $this->messageService->addSystemError(_("You do not have the permission to edit this user."));
            return false;
        }
        return true;
    }

    private function resetEmailMfaWhenEditedByOther(int $userId, ?string $oldEmail, string $newEmail): void
    {
        if ($userId === (int)($_SESSION[SessionKeys::USERID] ?? 0)) {
            return;
        }

        self::resetEmailMfaAfterForeignEmailChange(
            $this->db,
            $userId,
            $oldEmail,
            $newEmail,
            (string)(new UserContextService())->getLoggedInUsername()
        );
    }

    /**
     * An account moved to LDAP sign-in keeps no provider identity linked to it.
     */
    private function dropSsoLinksOnMoveToLdap(int $userId, ?string $oldMethod, string $newMethod): void
    {
        if ($newMethod === AuthMethod::LDAP->value && $oldMethod !== AuthMethod::LDAP->value) {
            (new DbUserRepository($this->db, $this->config))->deleteSsoLinks($userId);
        }
    }

    /**
     * Resolve auth_method value, preserving external auth types (oidc, saml).
     *
     * @param bool $useLdap Whether LDAP is being enabled
     * @param string|null $currentAuthMethod Current auth_method from the database
     * @return string The resolved auth_method value
     */
    private static function resolveAuthMethod(bool $useLdap, ?string $currentAuthMethod): string
    {
        return AuthMethod::resolve($useLdap, $currentAuthMethod)->value;
    }

    /**
     * Update User Details
     *
     * @param array $details User details
     *
     * @return boolean true on success, false otherwise
     */
    public function updateUserDetails(array $details): bool
    {
        // A loose comparison with a non-numeric uid would miss the own row while the database still matched it
        if (!isset($details['uid']) || !is_scalar($details['uid']) || !ctype_digit((string)$details['uid'])) {
            return false;
        }
        $details['uid'] = (int)$details['uid'];

        $perm_edit_own = $this->hasPermission('user_edit_own');
        $perm_edit_others = $this->hasPermission('user_edit_others');
        $perm_edit_user_templ = $this->hasPermission('user_edit_templ_perm');
        $perm_is_godlike = $this->hasPermission('user_is_ueberuser');

        if (($details['uid'] == $_SESSION[SessionKeys::USERID] && $perm_edit_own) || ($details['uid'] != $_SESSION[SessionKeys::USERID] && $perm_edit_others)) {
            $validation = new Validator($this->config);
            if (!self::isAcceptableEmail($validation, $details['email'])) {
                $this->messageService->addSystemError(_('Enter a valid email address.'));

                return false;
            }

            if (!isset($details['active']) || $details['active'] != "on") {
                $active = 0;
            } else {
                $active = 1;
            }

            if (isset($details['use_ldap']) && $details['use_ldap'] == "1") {
                $use_ldap = 1;
            } else {
                $use_ldap = 0;
            }

            // Before updating the database we need to check whether the user wants to
            // change the username. If the user wants to change the username, we need
            // to make sure it doesn't already exist.
            //
            // First find the current username of the user ID we want to change. If the
            // current username is not the same as the username that was given by the
            // user, the username should apparently be changed. If so, check if the "new"
            // username already exists.
            $query = "SELECT username, email, auth_method, perm_templ, active FROM users WHERE id = :id";
            $stmt = $this->db->prepare($query);
            $stmt->bindParam(':id', $details['uid'], PDO::PARAM_INT);
            $stmt->execute();
            $userCheck = $stmt->fetch();

            // Username and active flag are not self-service (#1327)
            if ($details['uid'] == $_SESSION[SessionKeys::USERID] && !$perm_edit_others) {
                $details['username'] = $userCheck['username'];
                $active = (int)$userCheck['active'];
            }

            // Your own sign-in identity and password change through the edit form, which asks for the current password
            if ($details['uid'] == $_SESSION[SessionKeys::USERID]) {
                $details['username'] = $userCheck['username'];
                $details['email'] = (string)$userCheck['email'];
                unset($details['password']);
            }

            // Reject a changed email that another account already uses; unchanged
            // addresses stay editable even if existing data contains duplicates.
            if (strcasecmp($details['email'], (string)$userCheck['email']) !== 0 && self::emailExists($this->db, $details['email'], $details['uid'])) {
                $this->messageService->addSystemError(_('Email address already exists, please choose another one.'));

                return false;
            }

            if ((string)$userCheck['username'] !== (string)$details['username']) {
                // Username of user ID in the database is different from the name
                // we have been given. User wants a change of username. Now, make
                // sure it doesn't already exist.
                $stmt = $this->db->prepare("SELECT id FROM users WHERE username = :username");
                $stmt->execute([':username' => $details['username']]);
                $response = $stmt->fetchColumn();
                if ($response) {
                    $this->messageService->addSystemError(_('Username exist already, please choose another one.'));

                    return false;
                }
            }

            // So, user doesn't want to change username or, if he wants, there is not
            // another user that goes by the wanted username. So, go ahead!
            $query = "UPDATE users SET
                username = :username,
                fullname = :fullname,
                email = :email,
                active = :active";

            // If the user is allowed to change the permission template, set it.
            if ($perm_edit_user_templ == "1") {
                if (
                    $this->templateAssignmentRejected(
                        (int)$userCheck['perm_templ'],
                        (int)$details['templ_id'],
                        $details['uid']
                    )
                ) {
                    return false;
                }

                $query .= ", perm_templ = :templ_id, perm_templ_source = 'admin'";
            }

            // If the user is allowed to change the use_ldap flag, set it; never on the own row,
            // where the method changes only through the edit form with the current password.
            $writeMethod = $perm_is_godlike == "1" && $details['uid'] != $_SESSION[SessionKeys::USERID];
            if ($writeMethod) {
                $query .= ", use_ldap = :use_ldap, auth_method = :auth_method";
            }

            $passwd_edit_others_perm = $this->hasPermission('user_passwd_edit_others');
            $hashedPassword = null;
            if (isset($details['password']) && $details['password'] != "" && $passwd_edit_others_perm) {
                $config = ConfigurationManager::getInstance();
                $config->initialize();
                $userAuthService = new UserAuthenticationService(
                    $config->get('security', 'password_encryption', 'bcrypt'),
                    $config->get('security', 'password_cost', 12)
                );
                $hashedPassword = $userAuthService->hashPassword($details['password']);
                $query .= ", password = :password";
            }

            $query .= " WHERE id = :uid";

            $stmt = $this->db->prepare($query);

            $stmt->bindValue(':username', $details['username'], PDO::PARAM_STR);
            $stmt->bindValue(':fullname', self::cleanFullname((string)$details['fullname']), PDO::PARAM_STR);
            $stmt->bindValue(':email', $details['email'], PDO::PARAM_STR);
            $stmt->bindValue(':active', $active, PDO::PARAM_INT);

            if ($perm_edit_user_templ == "1") {
                $stmt->bindValue(':templ_id', $details['templ_id'], PDO::PARAM_INT);
            }
            if ($writeMethod) {
                $stmt->bindValue(':use_ldap', $use_ldap, PDO::PARAM_INT);

                $stmt->bindValue(':auth_method', self::resolveAuthMethod((bool) $use_ldap, $userCheck['auth_method'] ?? null), PDO::PARAM_STR);
            }
            if (isset($details['password']) && $details['password'] != "" && $passwd_edit_others_perm) {
                $stmt->bindValue(':password', $hashedPassword, PDO::PARAM_STR);
            }

            $stmt->bindValue(':uid', $details['uid'], PDO::PARAM_INT);

            $stmt->execute();
            $this->resetEmailMfaWhenEditedByOther($details['uid'], $userCheck['email'] ?? null, (string)$details['email']);
            if ($writeMethod) {
                $this->dropSsoLinksOnMoveToLdap(
                    $details['uid'],
                    $userCheck['auth_method'] ?? null,
                    self::resolveAuthMethod((bool) $use_ldap, $userCheck['auth_method'] ?? null)
                );
            }
            if ($hashedPassword !== null) {
                (new DbUserRepository($this->db, $this->config))->expireResetTokensForUser($details['uid'], isset($userCheck['email']) ? (string)$userCheck['email'] : null);
            }
        } else {
            $this->messageService->addSystemError(_("You do not have the permission to edit this user."));

            return false;
        }
        return true;
    }

    /**
     * Add a new user
     *
     * @param array $details Array of User details
     * @param bool $templateDefaulted True when the application filled in the minimal
     *                                template itself rather than taking the caller's choice
     *
     * @return int|false The new user ID on success, false otherwise
     */
    public function addNewUser(array $details, bool $templateDefaulted = false): int|false
    {
        $ldap_use = $this->config->get('ldap', 'enabled');
        $validation = new Validator($this->config);

        if (!$this->hasPermission('user_add_new')) {
            $this->messageService->addSystemError(_("You do not have the permission to add a new user."));

            return false;
        } elseif (self::userExists($this->db, $details['username'])) {
            $this->messageService->addSystemError(_('Username exist already, please choose another one.'));

            return false;
        } elseif ($details['username'] === '') {
            $this->messageService->addSystemError(_('Enter a valid user name.'));

            return false;
        } elseif (!self::isAcceptableEmail($validation, $details['email'])) {
            $this->messageService->addSystemError(_('Enter a valid email address.'));

            return false;
        } elseif (self::emailExists($this->db, $details['email'])) {
            $this->messageService->addSystemError(_('Email address already exists, please choose another one.'));

            return false;
        }

        // Callers without user_edit_templ_perm inherit the creator's own template
        // below, and a defaulted template is not a choice, so only a chosen one is gated.
        $mayAssignTemplate = $this->hasPermission('user_edit_templ_perm');
        if ($mayAssignTemplate && !$templateDefaulted && $this->templateAssignmentRejected(null, (int)($details['perm_templ'] ?? 0), null)) {
            return false;
        }

        // Set active status (defaults to 0 if not set)
        $active = isset($details['active']) && $details['active'] == 1 ? 1 : 0;

        if ($ldap_use && isset($details['use_ldap']) && $details['use_ldap'] == 1) {
            $use_ldap = 1;
            $auth_method = AuthMethod::resolve(true, null)->value;
            $password_hash = 'LDAP_USER';
        } else {
            $use_ldap = 0;
            $auth_method = AuthMethod::resolve(false, null)->value;
            $config = ConfigurationManager::getInstance();
            $config->initialize();
            $userAuthService = new UserAuthenticationService(
                $config->get('security', 'password_encryption'),
                $config->get('security', 'password_cost')
            );
            $password_hash = $userAuthService->hashPassword($details['password']);
        }

        $query = "INSERT INTO users (username, password, fullname, email, description, perm_templ, active, use_ldap, auth_method) VALUES (:username, :password, :fullname, :email, :description, :perm_templ, :active, :use_ldap, :auth_method)";

        $stmt = $this->db->prepare($query);
        $stmt->bindValue(':username', $details['username']);
        $stmt->bindValue(':password', $password_hash);
        $stmt->bindValue(':fullname', self::cleanFullname((string)($details['fullname'] ?? '')));
        $stmt->bindValue(':email', $details['email']);
        $stmt->bindValue(':description', $details['descr'] ?? '');

        if ($mayAssignTemplate) {
            $stmt->bindValue(':perm_templ', $details['perm_templ'], PDO::PARAM_INT);
        } else {
            $userRepository = new DbUserRepository($this->db, $this->config);
            $current_user = $userRepository->getUserDetailList((bool)$ldap_use, null, (int)$_SESSION[SessionKeys::USERID]);
            $stmt->bindValue(':perm_templ', $current_user[0]['tpl_id'], PDO::PARAM_INT);
        }

        $stmt->bindValue(':active', $active, PDO::PARAM_INT);
        $stmt->bindValue(':use_ldap', $use_ldap, PDO::PARAM_INT);
        $stmt->bindValue(':auth_method', $auth_method);
        $stmt->execute();

        return (int)$this->db->lastInsertId('users_id_seq');
    }
}
