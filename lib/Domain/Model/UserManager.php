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
use Poweradmin\Application\Service\HybridPermissionService;
use Poweradmin\Application\Service\UserAuthenticationService;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\Dns\DomainManager;
use Poweradmin\Domain\Service\DnsRecord;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\Service\Validator;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Repository\DbUserGroupMemberRepository;
use Poweradmin\Infrastructure\Repository\DbUserGroupRepository;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use Poweradmin\Infrastructure\Service\MessageService;
use Poweradmin\Infrastructure\Database\CanonicalZoneSql;
use Poweradmin\Infrastructure\Database\DbCompat;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;

class UserManager
{
    private PDO $db;
    private ConfigurationManager $config;
    private MessageService $messageService;

    public function __construct(PDO $db, ConfigurationManager $config)
    {
        $this->db = $db;
        $this->config = $config;
        $this->messageService = new MessageService();
    }

    /**
     * Verify User has Permission Name
     *
     * Function to see if user has right to do something. It will check if
     * user has "ueberuser" bit set. If it isn't, it will check if the user has
     * the specific permission from either their direct user template or from
     * any groups they belong to. It returns "false" if the user doesn't have the
     * right, and "true" if the user has.
     *
     * This function checks both:
     * 1. Direct user permissions (from user's perm_templ)
     * 2. Group permissions (from user_groups via user_group_members)
     *
     * @param string $arg Permission name
     *
     * @return boolean true if user has permission, false otherwise
     */
    public static function verifyPermission(object $db, string $arg): bool
    {
        $permission = $arg;

        static $cache = false;

        if ($cache !== false) {
            return array_key_exists('user_is_ueberuser', $cache) || array_key_exists($permission, $cache);
        }

        if ((!isset($_SESSION['userid'])) || (!is_object($db))) {
            return false;
        }

        // Query to get both direct user permissions and group permissions
        // UNION combines permissions from both sources
        // Note: We filter out NULL permission names to handle orphaned template items
        $query = $db->prepare("
            SELECT perm_items.name AS permission
            FROM perm_templ_items
            INNER JOIN perm_items ON perm_items.id = perm_templ_items.perm_id
            INNER JOIN perm_templ ON perm_templ.id = perm_templ_items.templ_id
            INNER JOIN users ON perm_templ.id = users.perm_templ
            WHERE users.id = ? AND perm_items.name IS NOT NULL

            UNION

            SELECT pi.name AS permission
            FROM user_group_members ugm
            INNER JOIN user_groups ug ON ugm.group_id = ug.id
            INNER JOIN perm_templ pt ON ug.perm_templ = pt.id
            INNER JOIN perm_templ_items pti ON pt.id = pti.templ_id
            INNER JOIN perm_items pi ON pti.perm_id = pi.id
            WHERE ugm.user_id = ? AND pi.name IS NOT NULL
        ");
        $query->execute(array($_SESSION['userid'], $_SESSION['userid']));
        $cache = $query->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_ASSOC);

        return array_key_exists('user_is_ueberuser', $cache) || array_key_exists($permission, $cache);
    }

    /**
     * Check if a specific user has superuser permission
     *
     * Function to check if a specific user ID has the "user_is_ueberuser" permission
     * from either their direct user template or from any groups they belong to.
     *
     * This function checks both:
     * 1. Direct user permissions (from user's perm_templ)
     * 2. Group permissions (from user_groups via user_group_members)
     *
     * @param PDO $db Database connection
     * @param int $userId User ID to check
     *
     * @return bool true if user is superuser, false otherwise
     */
    public static function isUserSuperuser(PDO $db, int $userId): bool
    {
        // Superuser status does not change within a request, so memoize per user to
        // avoid repeat queries when bulk-record loops check the same user many times.
        static $cache = [];
        if (isset($cache[$userId])) {
            return $cache[$userId];
        }

        // Check both direct user permissions and group permissions
        // Uses same logic as verifyPermission for consistency
        $query = $db->prepare("
            SELECT perm_items.name AS permission
            FROM perm_templ_items
            INNER JOIN perm_items ON perm_items.id = perm_templ_items.perm_id
            INNER JOIN perm_templ ON perm_templ.id = perm_templ_items.templ_id
            INNER JOIN users ON perm_templ.id = users.perm_templ
            WHERE users.id = ?
                AND perm_items.name = 'user_is_ueberuser'
                AND perm_items.name IS NOT NULL

            UNION

            SELECT pi.name AS permission
            FROM user_group_members ugm
            INNER JOIN user_groups ug ON ugm.group_id = ug.id
            INNER JOIN perm_templ pt ON ug.perm_templ = pt.id
            INNER JOIN perm_templ_items pti ON pt.id = pti.templ_id
            INNER JOIN perm_items pi ON pti.perm_id = pi.id
            WHERE ugm.user_id = ?
                AND pi.name = 'user_is_ueberuser'
                AND pi.name IS NOT NULL
        ");
        $query->execute([$userId, $userId]);
        $result = $query->fetch();

        return $cache[$userId] = ($result !== false);
    }

    /**
     * Get a list of all available permission templates
     *
     * @return array array of templates [id, name, descr]
     */
    public static function listPermissionTemplates($db, ?string $filter_type = null): array
    {
        if ($filter_type !== null && in_array($filter_type, ['user', 'group'])) {
            $query = "SELECT * FROM perm_templ WHERE template_type = :template_type ORDER BY name";
            $stmt = $db->prepare($query);
            $stmt->execute([':template_type' => $filter_type]);
            $response = $stmt;
        } else {
            $query = "SELECT * FROM perm_templ ORDER BY name";
            $response = $db->query($query);
        }

        $template_list = array();
        while ($template = $response->fetch()) {
            $template_list [] = array(
                "id" => $template ['id'],
                "name" => $template ['name'],
                "descr" => $template ['descr'],
                "template_type" => $template ['template_type'] ?? 'user'
            );
        }
        return $template_list;
    }

    /**
     * Get the permission template with the minimum number of permissions
     * Useful for setting a secure default when creating new users
     *
     * @param object $db Database connection
     * @param string|null $templateType Restrict to 'user' or 'group' templates; null = no filter
     * @return int|null Template ID with minimal permissions, or null if no templates exist
     */
    public static function getMinimalPermissionTemplateId($db, ?string $templateType = null): ?int
    {
        // Find the template with the fewest permissions assigned
        // If multiple templates have the same number of permissions, prefer by name order
        // Superuser templates are skipped: user_is_ueberuser is a single permission,
        // so the bundled Administrator template would otherwise rank as the minimum.
        $query = "SELECT pt.id, pt.name, COUNT(pti.perm_id) as perm_count
                  FROM perm_templ pt
                  LEFT JOIN perm_templ_items pti ON pt.id = pti.templ_id
                  WHERE NOT EXISTS (
                      SELECT 1 FROM perm_templ_items sup
                      INNER JOIN perm_items spi ON sup.perm_id = spi.id
                      WHERE sup.templ_id = pt.id AND spi.name = 'user_is_ueberuser'
                  )";

        if ($templateType !== null) {
            $query .= " AND pt.template_type = :template_type";
        }

        $query .= " GROUP BY pt.id, pt.name
                  ORDER BY perm_count ASC, pt.name ASC
                  LIMIT 1";

        $stmt = $db->prepare($query);
        if ($templateType !== null) {
            $stmt->bindValue(':template_type', $templateType);
        }
        $stmt->execute();
        $result = $stmt->fetch();

        return $result ? (int)$result['id'] : null;
    }

    /**
     * Retrieve all users
     *
     * It's to show_users therefore the odd name. Has to be changed.
     *
     * @param int|string $id Exclude User ID
     * @param int $rowstart Startring row number
     * @param int $rowamount Number of rows to return this query
     *
     * @return array array with all users [id,username,fullname,email,description,active,numdomains]
     */
    public static function showUsers($db, int|string $id = '', int $rowstart = 0, int $rowamount = Constants::DEFAULT_MAX_ROWS): array
    {
        $add = '';
        $params = [];
        if (is_numeric($id)) {
            // When a user id is given, it is excluded from the userlist returned.
            $add = " WHERE users.id != :exclude_id";
            $params[':exclude_id'] = $id;
        }

        // Make a huge query.
        $query = "SELECT users.id AS id,
	users.username AS username,
	users.fullname AS fullname,
	users.email AS email,
	users.description AS description,
	users.active AS active,
	users.perm_templ AS perm_templ,
	count(zones.owner) AS aantal FROM users
	LEFT JOIN zones ON users.id=zones.owner$add
	GROUP BY
	users.id,
	users.username,
	users.fullname,
	users.email,
	users.description,
	users.perm_templ,
	users.active
	ORDER BY
	users.fullname";

        if ($rowamount < Constants::DEFAULT_MAX_ROWS) {
            $query .= " LIMIT " . $rowamount;
            if ($rowstart > 0) {
                $query .= " OFFSET " . $rowstart;
            }
        }

        // Execute the huge query.
        if (!empty($params)) {
            $stmt = $db->prepare($query);
            $stmt->execute($params);
            $response = $stmt;
        } else {
            $response = $db->query($query);
        }

        $ret = array();
        while ($r = $response->fetch()) {
            $ret [] = array(
                "id" => $r ["id"],
                "username" => $r ["username"],
                "fullname" => $r ["fullname"],
                "email" => $r ["email"],
                "description" => $r ["description"],
                "active" => $r ["active"],
                "numdomains" => $r ["aantal"]
            );
        }
        return $ret;
    }

    /**
     * Check if Valid User
     *
     * Check if the given $userid is connected to a valid user.
     *
     * @param int $id User ID
     *
     * @return boolean true if user exists, false if users doesnt exist
     */
    public static function isValidUser($db, int $id): bool
    {
        $stmt = $db->prepare("SELECT id FROM users WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $response = $stmt->fetchColumn();
        return (bool)$response;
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
            LegacyLogger::encodeUser($actorName),
            $userId
        ));

        return true;
    }

    private function resetEmailMfaWhenEditedByOther(int $userId, ?string $oldEmail, string $newEmail): void
    {
        if ($userId === (int)($_SESSION['userid'] ?? 0)) {
            return;
        }

        self::resetEmailMfaAfterForeignEmailChange($this->db, $userId, $oldEmail, $newEmail, (string)(new UserContextService())->getLoggedInUsername());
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
        if (($uid != $_SESSION['userid'] && !self::verifyPermission($this->db, 'user_edit_others')) || ($uid == $_SESSION['userid'] && !self::verifyPermission($this->db, 'user_edit_own'))) {
            $this->messageService->addSystemError(_("You do not have the permission to delete this user."));

            return false;
        } else {
            // A zone handed to the user being deleted would go with them; refuse before any zone is touched
            foreach ($zones as $zone) {
                if (is_array($zone) && ($zone['target'] ?? null) === 'new_owner' && (int)($zone['newowner'] ?? 0) === $uid) {
                    $this->messageService->addSystemError(_('The selected user already owns the zone.'));
                    return false;
                }
            }

            if (!$this->zoneDecisionsAreAllowed($uid, $zones)) {
                return false;
            }

            $dnsRecord = new DnsRecord($this->db, $this->config);
            foreach ($zones as $zone) {
                if ($zone ['target'] == "delete") {
                    $dnsRecord->deleteDomain($zone ['zid']);
                } elseif ($zone ['target'] == "new_owner") {
                    DomainManager::handOverZone($this->db, (int)$zone ['zid'], $uid, (int)$zone ['newowner'], $this->config);
                }
            }

            $stmt = $this->db->prepare("DELETE FROM zones WHERE owner = :uid");
            $stmt->execute([':uid' => $uid]);

            $stmt = $this->db->prepare("SELECT email FROM users WHERE id = :uid");
            $stmt->execute([':uid' => $uid]);
            $email = $stmt->fetchColumn();

            // Links, memberships, keys, MFA and templates all go with the user, whatever the caller may edit
            $users = new DbUserRepository($this->db, $this->config);
            $users->deleteUserDependents($uid);

            $stmt = $this->db->prepare("DELETE FROM users WHERE id = :uid");
            $stmt->execute([':uid' => $uid]);

            // Last, so a failure here cannot skip the cleanup above
            if (is_string($email) && $email !== '') {
                $users->deleteEmailRequestsIfUnused($email);
            }
        }
        return true;
    }

    /**
     * Whether every per-zone decision names a zone the deleted user owns and, for a delete, one the
     * caller may delete. Checked for the whole request before any zone is touched.
     *
     * @param int $uid User being deleted
     * @param array $zones Per-zone decisions
     */
    private function zoneDecisionsAreAllowed(int $uid, array $zones): bool
    {
        // The form lists the zones the user reaches directly or through a group
        $owned = $this->db->prepare("SELECT 1 FROM zones WHERE owner = :uid AND " . CanonicalZoneSql::canonicalIdColumn('zones') . " = :zid");
        $viaGroup = $this->db->prepare("SELECT 1 FROM zones_groups zg INNER JOIN user_group_members ugm ON ugm.group_id = zg.group_id WHERE ugm.user_id = :uid AND zg.domain_id = :zid");
        $perm_delete = null;

        foreach ($zones as $zone) {
            // The no-JS form posts a row with target "leave" for every listed zone
            if (!is_array($zone)) {
                $this->messageService->addSystemError(_('Invalid or unexpected input given.'));
                return false;
            }
            if (!in_array($zone['target'] ?? null, ['delete', 'new_owner'], true)) {
                continue;
            }

            $zid = (int)($zone['zid'] ?? 0);
            $found = false;
            foreach ([$owned, $viaGroup] as $lookup) {
                $lookup->bindValue(':uid', $uid, PDO::PARAM_INT);
                $lookup->bindValue(':zid', $zid, PDO::PARAM_INT);
                $lookup->execute();
                $found = $found || (bool)$lookup->fetchColumn();
            }
            if ($zid <= 0 || !$found) {
                $this->messageService->addSystemError(_('Invalid or unexpected input given.'));
                return false;
            }

            if ($zone['target'] === 'delete') {
                $perm_delete ??= Permission::getDeletePermission($this->db);
                if ($perm_delete !== 'all' && !($perm_delete === 'own' && self::verifyUserIsOwnerZoneId($this->db, $zid))) {
                    $this->messageService->addSystemError(_('You do not have the permission to delete a zone.'));
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Delete Permission Template ID
     *
     * @param int $id Permission template ID
     *
     * @return boolean true on success, false otherwise
     */
    public static function deletePermTempl($db, int $id): bool
    {
        $stmt = $db->prepare("SELECT id FROM users WHERE perm_templ = :id");
        $stmt->execute([':id' => $id]);
        $response = $stmt->fetchColumn();

        if ($response) {
            // Create a new MessageService instance since this is a static method
            $messageService = new MessageService();
            $messageService->addSystemError(_('This template is assigned to at least one user.'));

            return false;
        } else {
            $stmt = $db->prepare("DELETE FROM perm_templ_items WHERE templ_id = :id");
            $stmt->execute([':id' => $id]);

            $stmt = $db->prepare("DELETE FROM perm_templ WHERE id = :id");
            $stmt->execute([':id' => $id]);
            return true;
        }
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
    public function editUser(int $id, string $user, string $fullname, string $email, string $perm_templ, string $description, int $active, string $user_password, $useLdap): bool
    {
        $perm_edit_own = self::verifyPermission($this->db, 'user_edit_own');
        $perm_edit_others = self::verifyPermission($this->db, 'user_edit_others');

        if (($id == $_SESSION["userid"] && $perm_edit_own) || ($id != $_SESSION["userid"] && $perm_edit_others)) {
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
            $isIdpManagedEmail = in_array($newAuthMethod, ['oidc', 'saml'], true);
            $validation = new Validator($this->db, $this->config);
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

            $mayAssignTemplate = self::verifyPermission($this->db, 'user_edit_templ_perm');
            if ($mayAssignTemplate) {
                if ($this->templateAssignmentRejected((int)$usercheck['perm_templ'], (int)$perm_templ, $id)) {
                    return false;
                }

                $query .= ", perm_templ = :perm_templ, perm_templ_source = 'admin'";
            }

            $query .= ", description = :description, active = :active, use_ldap = :use_ldap, auth_method = :auth_method";

            $edit_own_perm = self::verifyPermission($this->db, 'user_edit_own');
            $passwd_edit_others_perm = self::verifyPermission($this->db, 'user_passwd_edit_others');
            // Changing another user's password requires user_passwd_edit_others;
            // without it the posted password is ignored and the other fields still save.
            $may_set_password = $id == $_SESSION["userid"] ? ($edit_own_perm || $passwd_edit_others_perm) : $passwd_edit_others_perm;

            $passwordHash = null;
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
            $this->dropSsoLinksOnMoveToLdap($id, $usercheck['auth_method'] ?? null, $newAuthMethod);
            $this->resetEmailMfaWhenEditedByOther((int)$id, $usercheck['email'] ?? null, $email);
            if ($passwordHash !== null) {
                (new DbUserRepository($this->db, $this->config))->expireResetTokensForUser($id, isset($usercheck['email']) ? (string)$usercheck['email'] : null);
            }
        } else {
            $this->messageService->addSystemError(_("You do not have the permission to edit this user."));
            return false;
        }
        return true;
    }

    /**
     * Change User Password
     *
     * @param $db
     * @param int $id User ID
     * @param $user_pass
     * @return void
     */
    public static function updateUserPassword($db, int $id, $user_pass): void
    {
        $config = ConfigurationManager::getInstance();
        $config->initialize();
        $userAuthService = new UserAuthenticationService(
            $config->get('security', 'password_encryption', 'bcrypt'),
            $config->get('security', 'password_cost', 12)
        );
        $stmt = $db->prepare("UPDATE users SET password = :password WHERE id = :id");
        $stmt->execute([
            ':password' => $userAuthService->hashPassword($user_pass),
            ':id' => $id
        ]);
    }

    /**
     * Get User FullName from User ID
     *
     * Get a fullname when you have an userid.
     *
     * @param int $id User ID
     *
     * @return string Full Name
     */
    public static function getFullnameFromUserId($db, int $id): string
    {
        $stmt = $db->prepare("SELECT fullname FROM users WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $r = $stmt->fetch();
        return $r["fullname"];
    }

    /**
     * Get Full Names of owners for a Domain ID
     *
     * @param int $id Domain ID
     *
     * @return string List of owners for domain as a comma-separated string
     */
    public static function getFullnamesOwnersFromFomainId($db, int $id)
    {
        $stmt = $db->prepare("SELECT users.id, users.fullname FROM users, zones WHERE " . CanonicalZoneSql::canonicalIdColumn('zones') . " = :id AND zones.owner = users.id ORDER by fullname");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $response = $stmt;
        if ($response) {
            $names = array();
            while ($r = $response->fetch()) {
                $names [] = $r ['fullname'];
            }
            return implode(', ', $names);
        }
        return "";
    }

    /**
     * Verify User is Zone ID owner
     *
     * Checks if user owns the zone directly or via group membership
     *
     * @param int $zoneid Zone ID
     *
     * @return bool true if owner (directly or via group), false otherwise
     */
    public static function verifyUserIsOwnerZoneId($db, int $zoneid): bool
    {
        $userid = $_SESSION["userid"];

        // Check direct ownership
        $stmt = $db->prepare("SELECT zones.id FROM zones WHERE zones.owner = :userid AND " . CanonicalZoneSql::canonicalIdColumn('zones') . " = :zoneid");
        $stmt->bindValue(':userid', $userid, PDO::PARAM_INT);
        $stmt->bindValue(':zoneid', $zoneid, PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->fetchColumn()) {
            return true;
        }

        // Check group ownership
        $stmt = $db->prepare("
            SELECT zg.id
            FROM zones_groups zg
            INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
            WHERE ugm.user_id = :userid AND zg.domain_id = :zoneid
        ");
        $stmt->execute([
            ':userid' => $userid,
            ':zoneid' => $zoneid
        ]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Count total users for pagination
     *
     * @param object $db Database connection
     * @param int|null $specific User ID (optional)
     *
     * @return int Total number of users
     */
    public static function countUsers($db, ?int $specific = null): int
    {
        $userid = $_SESSION['userid'];

        if ($specific) {
            $sql_add = "AND users.id = :specific";
        } elseif (self::verifyPermission($db, 'user_view_others')) {
            $sql_add = "";
        } else {
            $sql_add = "AND users.id = :userid";
        }

        // Restrict the join to user-type templates so users assigned to a group
        // template (legacy state) are still counted, falling under the broken-row branch.
        $query = "SELECT COUNT(*) FROM users
                  LEFT JOIN perm_templ ON users.perm_templ = perm_templ.id
                       AND perm_templ.template_type = 'user'
                  WHERE 1=1 " . $sql_add;

        $stmt = $db->prepare($query);

        if ($specific) {
            $stmt->bindValue(':specific', $specific, PDO::PARAM_INT);
        } elseif (!self::verifyPermission($db, 'user_view_others')) {
            $stmt->bindValue(':userid', $userid, PDO::PARAM_INT);
        }

        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    /**
     * Get User Details
     *
     * Gets an array of all users and their details
     *
     * @param $db
     * @param $ldap_use
     * @param int|null $specific User ID (optional)
     * @param int|null $limit Number of records to return (optional)
     * @param int|null $offset Starting offset (optional)
     *
     * @return array array of user details
     */
    public static function getUserDetailList($db, $ldap_use, ?int $specific = null, ?int $limit = null, ?int $offset = null): array
    {
        $userid = $_SESSION['userid'];

        if ($specific) {
            $sql_add = "AND users.id = :specific";
        } elseif (self::verifyPermission($db, 'user_view_others')) {
            $sql_add = "";
        } else {
            $sql_add = "AND users.id = :userid";
        }

        $query = "SELECT users.id AS uid,
        username,
        fullname,
        email,
        description AS descr,
        active,
        auth_method,";

        if ($ldap_use) {
            $query .= "use_ldap,";
        }

        // Restrict the join to user-type templates so users pointed at a deleted
        // template or a group template are surfaced with a NULL tpl_id and routed
        // through the broken-row fallback below.
        $query .= "perm_templ.id AS tpl_id,
        perm_templ.name AS tpl_name,
        perm_templ.descr AS tpl_descr
        FROM users
        LEFT JOIN perm_templ ON users.perm_templ = perm_templ.id
             AND perm_templ.template_type = 'user'
        WHERE 1=1 " . $sql_add . "
        ORDER BY username";

        if ($limit !== null) {
            $query .= " LIMIT :limit OFFSET :offset";
        }

        $stmt = $db->prepare($query);

        if ($specific) {
            $stmt->bindValue(':specific', $specific, PDO::PARAM_INT);
        } elseif (!self::verifyPermission($db, 'user_view_others')) {
            $stmt->bindValue(':userid', $userid, PDO::PARAM_INT);
        }

        if ($limit !== null) {
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset ?? 0, PDO::PARAM_INT);
        }

        $stmt->execute();
        $response = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch user groups in a separate query
        $userGroups = self::getUserGroupsMap($db);

        // Fetch MFA status in a separate query
        $mfaStatus = self::getUserMfaStatusMap($db);

        // Resolve the fallback template only when at least one row has a dangling perm_templ.
        // Using the minimum-permission user template keeps the dropdown's <option selected>
        // pointing somewhere safe: a stale save lands on minimum permissions rather than
        // letting the browser auto-pick the first <option> (which is typically Administrator).
        $fallbackTplId = null;
        $fallbackTplName = null;
        foreach ($response as $user) {
            if ($user['tpl_id'] === null) {
                $fallbackTplId = self::getMinimalPermissionTemplateId($db, 'user');
                if ($fallbackTplId !== null) {
                    $fallbackTplName = self::getPermissionTemplateName($db, $fallbackTplId);
                }
                break;
            }
        }

        $userList = array();
        foreach ($response as $user) {
            $tplId = $user['tpl_id'];
            $tplName = $user['tpl_name'];
            $tplDescr = $user['tpl_descr'];
            if ($tplId === null && $fallbackTplId !== null) {
                $tplId = $fallbackTplId;
                $tplName = $fallbackTplName;
                $tplDescr = null;
            }

            $userList[] = array(
                "uid" => $user['uid'],
                "username" => $user['username'],
                "fullname" => $user['fullname'],
                "email" => $user['email'],
                "descr" => $user['descr'],
                "active" => $user['active'],
                "use_ldap" => $user['use_ldap'] ?? 0,
                "auth_type" => $user['auth_method'] ?? 'sql',
                "tpl_id" => $tplId,
                "tpl_name" => $tplName,
                "tpl_descr" => $tplDescr,
                "groups" => $userGroups[$user['uid']] ?? [],
                "mfa_enabled" => $mfaStatus[$user['uid']] ?? false
            );
        }
        return $userList;
    }

    /**
     * An account moved to LDAP sign-in keeps no provider identity linked to it.
     */
    private function dropSsoLinksOnMoveToLdap(int $userId, ?string $oldMethod, string $newMethod): void
    {
        if ($newMethod === 'ldap' && $oldMethod !== 'ldap') {
            (new DbUserRepository($this->db, $this->config))->cleanupExternalAuthLinks($userId);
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
        if ($useLdap) {
            return 'ldap';
        }

        if (in_array($currentAuthMethod, ['oidc', 'saml'])) {
            return $currentAuthMethod;
        }

        return 'sql';
    }

    /**
     * Look up a permission template's display name by ID
     */
    private static function getPermissionTemplateName($db, int $templId): ?string
    {
        $stmt = $db->prepare("SELECT name FROM perm_templ WHERE id = :id");
        $stmt->execute([':id' => $templId]);
        $name = $stmt->fetchColumn();
        return $name === false ? null : (string)$name;
    }

    /**
     * Get a map of user IDs to their group names
     *
     * @param object $db Database connection
     * @return array Map of user_id => array of group names
     */
    private static function getUserGroupsMap($db): array
    {
        $query = "SELECT ugm.user_id, ug.name AS group_name
                  FROM user_group_members ugm
                  INNER JOIN user_groups ug ON ugm.group_id = ug.id
                  ORDER BY ugm.user_id, ug.name";

        $stmt = $db->prepare($query);
        $stmt->execute();
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $userGroups = [];
        foreach ($results as $row) {
            $userId = $row['user_id'];
            if (!isset($userGroups[$userId])) {
                $userGroups[$userId] = [];
            }
            $userGroups[$userId][] = $row['group_name'];
        }

        return $userGroups;
    }

    /**
     * Get a map of user IDs to their MFA enabled status
     *
     * @param object $db Database connection
     * @return array Map of user_id => bool (true if MFA enabled)
     */
    private static function getUserMfaStatusMap($db): array
    {
        try {
            $enabled = DbCompat::boolTrue((string)$db->getAttribute(PDO::ATTR_DRIVER_NAME));
            $query = "SELECT user_id, enabled FROM user_mfa WHERE enabled = $enabled";
            $stmt = $db->prepare($query);
            $stmt->execute();
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $mfaStatus = [];
            foreach ($results as $row) {
                $mfaStatus[$row['user_id']] = true;
            }

            return $mfaStatus;
        } catch (\PDOException $e) {
            // Table might not exist if MFA was never enabled
            return [];
        }
    }

    /**
     * Get List of Permissions
     *
     * Get a list of permissions that are available. If first argument is "0", it
     * should return all available permissions. If the first argument is > "0", it
     * should return the permissions assigned to that particular template only. If
     * second argument is true, only the permission names are returned.
     *
     * @param int $templ_id Template ID (optional) [default=0]
     * @param boolean $return_name_only Return name only or all details (optional) [default=false]
     *
     * @return array array of permissions [id,name,descr] or permission names [name]
     */
    public static function getPermissionsByTemplateId($db, int $templ_id = 0, bool $return_name_only = false): array
    {
        $limit = '';
        if ($templ_id > 0) {
            $query = "SELECT perm_items.id AS id,
			perm_items.name AS name,
			perm_items.descr AS descr
			FROM perm_items, perm_templ_items
			WHERE perm_templ_items.templ_id = :templ_id
			AND perm_templ_items.perm_id = perm_items.id
			ORDER BY name";
            $stmt = $db->prepare($query);
            $stmt->execute([':templ_id' => $templ_id]);
            $response = $stmt;
        } else {
            $query = "SELECT perm_items.id AS id,
			perm_items.name AS name,
			perm_items.descr AS descr
			FROM perm_items
			ORDER BY name";
            $response = $db->query($query);
        }

        $permission_list = array();
        while ($permission = $response->fetch()) {
            if (!$return_name_only) {
                $permission_list [] = array(
                    "id" => $permission ['id'],
                    "name" => $permission ['name'],
                    "descr" => $permission ['descr']
                );
            } else {
                $permission_list [] = $permission ['name'];
            }
        }
        return $permission_list;
    }

    /**
     * Update User Details
     *
     * @param array $details User details
     *
     * @return boolean true on success, false otherwise
     */
    /**
     * Check whether the caller may put an account on the given permission template.
     *
     * Delegated template management is not a route to superuser: the holder may not
     * hand out a template carrying user_is_ueberuser, nor retemplate their own
     * account without the right to edit other users.
     *
     * @param ?int $targetUserId Account being written, null when creating one
     * @return ?string Error to surface, or null when the assignment is allowed
     */
    private function permissionTemplateAssignmentError(
        int $permTemplId,
        ?int $targetUserId,
        bool $callerIsSuperuser,
        bool $callerMayEditOthers
    ): ?string {
        if ($callerIsSuperuser) {
            return null;
        }

        if ($targetUserId === (int)$_SESSION["userid"] && !$callerMayEditOthers) {
            return _('Changing your own permission template requires the permission to edit other users.');
        }

        if ($this->templateGrantsUberuser($permTemplId)) {
            return _('Assigning a permission template with administrator rights requires administrator rights.');
        }

        // A new account is not a route to permissions the creator does not hold.
        if ($targetUserId === null && !$callerMayEditOthers) {
            $permissionService = new ApiPermissionService($this->db);
            foreach ($permissionService->getTemplatePermissionNames($permTemplId) as $permission) {
                if (!$permissionService->userHasPermission((int)$_SESSION["userid"], $permission)) {
                    return _('You can only assign a permission template whose permissions you already hold.');
                }
            }
        }

        return null;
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
        if ($currentTemplId === $newTemplId && !$this->templateGrantsUberuser($newTemplId)) {
            return false;
        }

        $error = $this->permissionTemplateAssignmentError(
            $newTemplId,
            $targetUserId,
            self::verifyPermission($this->db, 'user_is_ueberuser'),
            self::verifyPermission($this->db, 'user_edit_others')
        );
        if ($error === null) {
            return false;
        }

        $this->messageService->addSystemError($error);

        return true;
    }

    private function templateGrantsUberuser(int $permTemplId): bool
    {
        $stmt = $this->db->prepare("
            SELECT COUNT(*)
            FROM perm_templ_items pti
            INNER JOIN perm_items pi ON pti.perm_id = pi.id
            WHERE pti.templ_id = :templ_id AND pi.name = 'user_is_ueberuser'
        ");
        $stmt->bindValue(':templ_id', $permTemplId, PDO::PARAM_INT);
        $stmt->execute();

        return (int)$stmt->fetchColumn() > 0;
    }

    /**
     * Drops control characters and invisible or bidi-override marks from a display name; joiners stay.
     */
    public static function cleanFullname(string $fullname): string
    {
        return preg_replace('/[\p{Cc}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}\x{061C}\x{E0000}-\x{E007F}]/u', '', $fullname) ?? preg_replace('/[\x00-\x1f\x7f]/', '', $fullname);
    }

    public function updateUserDetails(array $details): bool
    {
        // A loose comparison with a non-numeric uid would miss the own row while the database still matched it
        if (!isset($details['uid']) || !is_scalar($details['uid']) || !ctype_digit((string)$details['uid'])) {
            return false;
        }
        $details['uid'] = (int)$details['uid'];

        $perm_edit_own = self::verifyPermission($this->db, 'user_edit_own');
        $perm_edit_others = self::verifyPermission($this->db, 'user_edit_others');
        $perm_edit_user_templ = self::verifyPermission($this->db, 'user_edit_templ_perm');
        $perm_is_godlike = self::verifyPermission($this->db, 'user_is_ueberuser');

        if (($details['uid'] == $_SESSION["userid"] && $perm_edit_own) || ($details['uid'] != $_SESSION["userid"] && $perm_edit_others)) {
            $validation = new Validator($this->db, $this->config);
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

            // Username and active flag are not self-service (#1327).
            if ($details['uid'] == $_SESSION["userid"] && !$perm_edit_others) {
                $details['username'] = $userCheck['username'];
                $active = (int)$userCheck['active'];
            }

            // Your own sign-in identity and password change through the edit form, which asks for the current password
            if ($details['uid'] == $_SESSION["userid"]) {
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
                $templateError = (int)$details['templ_id'] === (int)$userCheck['perm_templ']
                    ? null
                    : $this->permissionTemplateAssignmentError(
                        (int)$details['templ_id'],
                        $details['uid'],
                        $perm_is_godlike == "1",
                        $perm_edit_others
                    );
                if ($templateError !== null) {
                    $this->messageService->addSystemError($templateError);

                    return false;
                }

                $query .= ", perm_templ = :templ_id, perm_templ_source = 'admin'";
            }

            // Superusers set the sign-in method of other accounts; their own goes through the edit form, which asks for the password.
            $setsSignInMethod = $perm_is_godlike == "1" && $details['uid'] != $_SESSION["userid"];
            if ($setsSignInMethod) {
                $query .= ", use_ldap = :use_ldap, auth_method = :auth_method";
            }

            $passwd_edit_others_perm = self::verifyPermission($this->db, 'user_passwd_edit_others');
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
            if ($setsSignInMethod) {
                $stmt->bindValue(':use_ldap', $use_ldap, PDO::PARAM_INT);

                $stmt->bindValue(':auth_method', self::resolveAuthMethod((bool) $use_ldap, $userCheck['auth_method'] ?? null), PDO::PARAM_STR);
            }
            if (isset($details['password']) && $details['password'] != "" && $passwd_edit_others_perm) {
                $stmt->bindValue(':password', $hashedPassword, PDO::PARAM_STR);
            }

            $stmt->bindValue(':uid', $details['uid'], PDO::PARAM_INT);

            $stmt->execute();
            $this->resetEmailMfaWhenEditedByOther($details['uid'], $userCheck['email'] ?? null, (string)$details['email']);
            if ($setsSignInMethod) {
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
     * @param bool $templateSetByApp True when the caller filled in perm_templ itself
     *                               (the minimal default), not the submitted form
     *
     * @return int|false The new user ID on success, false otherwise
     */
    public function addNewUser(array $details, bool $templateSetByApp = false): int|false
    {
        $ldap_use = $this->config->get('ldap', 'enabled');
        $validation = new Validator($this->db, $this->config);

        if (!self::verifyPermission($this->db, 'user_add_new')) {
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
        // below, so only a chosen template needs gating.
        $mayAssignTemplate = self::verifyPermission($this->db, 'user_edit_templ_perm');
        if ($mayAssignTemplate && !$templateSetByApp && $this->templateAssignmentRejected(null, (int)($details['perm_templ'] ?? 0), null)) {
            return false;
        }

        // Set active status (defaults to 0 if not set)
        $active = isset($details['active']) && $details['active'] == 1 ? 1 : 0;

        if ($ldap_use && isset($details['use_ldap']) && $details['use_ldap'] == 1) {
            $use_ldap = 1;
            $auth_method = 'ldap';
            $password_hash = 'LDAP_USER';
        } else {
            $use_ldap = 0;
            $auth_method = 'sql';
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
            $current_user = self::getUserDetailList($this->db, $ldap_use, $_SESSION['userid']);
            $stmt->bindValue(':perm_templ', $current_user[0]['tpl_id'], PDO::PARAM_INT);
        }

        $stmt->bindValue(':active', $active, PDO::PARAM_INT);
        $stmt->bindValue(':use_ldap', $use_ldap, PDO::PARAM_INT);
        $stmt->bindValue(':auth_method', $auth_method);
        $stmt->execute();

        return (int)$this->db->lastInsertId();
    }

    /**
     * Check if user can perform a specific action on a zone using hybrid permissions
     *
     * This method validates both ownership (direct or via group) AND that the user's
     * permission template (or group's template) grants the required permission.
     *
     * @param PDO $db Database connection
     * @param int $userId User ID
     * @param int $domainId Domain/Zone ID
     * @param string $permissionName Permission name (e.g., 'zone_content_edit_own')
     * @return bool True if user has the permission for this zone
     */
    public static function canUserPerformZoneAction($db, int $userId, int $domainId, string $permissionName): bool
    {
        // Check if user is überuser - they have all permissions
        if (self::isUserSuperuser($db, $userId)) {
            return true;
        }

        // Use HybridPermissionService for granular permission checking
        static $hybridPermissionService = null;
        if ($hybridPermissionService === null) {
            $groupRepository = new DbUserGroupRepository($db);
            $memberRepository = new DbUserGroupMemberRepository($db);

            $hybridPermissionService = new HybridPermissionService(
                $db,
                $groupRepository,
                $memberRepository
            );
        }

        return $hybridPermissionService->canUserPerformAction($userId, $domainId, $permissionName);
    }

    /**
     * Get all permissions a user has for a specific zone
     *
     * Returns an array with permissions from all sources (direct ownership + group memberships).
     * Useful for debugging and displaying effective permissions in the UI.
     *
     * @param PDO $db Database connection
     * @param int $userId User ID
     * @param int $domainId Domain/Zone ID
     * @return array{permissions: string[], sources: array} Permissions and their sources
     */
    public static function getUserZonePermissions($db, int $userId, int $domainId): array
    {
        // Check if user is überuser
        if (self::isUserSuperuser($db, $userId)) {
            return [
                'permissions' => ['user_is_ueberuser'], // All permissions implied
                'sources' => [
                    [
                        'type' => 'überuser',
                        'id' => $userId,
                        'permissions' => ['user_is_ueberuser']
                    ]
                ]
            ];
        }

        // Use HybridPermissionService
        static $hybridPermissionService = null;
        if ($hybridPermissionService === null) {
            $groupRepository = new DbUserGroupRepository($db);
            $memberRepository = new DbUserGroupMemberRepository($db);

            $hybridPermissionService = new HybridPermissionService(
                $db,
                $groupRepository,
                $memberRepository
            );
        }

        return $hybridPermissionService->getUserPermissionsForZone($userId, $domainId);
    }
}
