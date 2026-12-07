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

namespace Poweradmin\Infrastructure\Repository;

use PDO;
use Poweradmin\Domain\Model\User;
use Poweradmin\Domain\Model\UserId;
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Domain\Repository\UserRepository;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Database\CanonicalZoneSql;
use Poweradmin\Infrastructure\Database\DbCompat;
use Poweradmin\Infrastructure\Database\SharedZoneIds;
use Poweradmin\Application\Service\DnsBackendProviderFactory;
use Poweradmin\Domain\Enum\PermissionTemplateType;
use Poweradmin\Domain\Enum\AuthMethod;

class DbUserRepository implements UserRepository
{
    private object $db;
    private ConfigurationManager $config;

    public function __construct($db, ConfigurationManager $config)
    {
        $this->db = $db;
        $this->config = $config;
    }

    public function canViewOthersContent(UserId $user): bool
    {
        $query = "SELECT DISTINCT u.id
                  FROM users u
                  JOIN perm_templ pt ON u.perm_templ = pt.id
                  JOIN perm_templ_items pti ON pti.templ_id = pt.id
                  JOIN (SELECT id FROM perm_items WHERE name IN ('zone_content_view_others', 'user_is_ueberuser')) pit ON pti.perm_id = pit.id
                  WHERE u.id = :userId";

        $stmt = $this->db->prepare($query);
        $stmt->execute(['userId' => $user->getId()]);

        return (bool)$stmt->fetchColumn();
    }

    public function findByUsername(string $username): ?User
    {
        // Accent-exact match, so a look-alike username cannot resolve to another account.
        $match = DbCompat::accentSensitiveEquals($this->db->getAttribute(PDO::ATTR_DRIVER_NAME), 'username');
        $stmt = $this->db->prepare("SELECT id, password, use_ldap FROM users WHERE $match");
        $stmt->execute([$username]);

        $data = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$data) {
            return null;
        }

        return new User($data['id'], $data['password'], (bool)$data['use_ldap']);
    }

    public function updatePassword(int $userId, string $hashedPassword): bool
    {
        $email = $this->readEmail($userId);
        $stmt = $this->db->prepare('UPDATE users SET password = ? WHERE id = ?');
        $written = $stmt->execute([$hashedPassword, $userId]);
        if ($written) {
            $this->expireResetTokensForUser($userId, $email);
        }

        return $written;
    }

    /**
     * Spends outstanding reset links once a password is set, so a link requested
     * earlier (perhaps by someone else) stops working. The rows stay, since the
     * per-address request limit counts them. A shared address is left alone.
     */
    public function expireResetTokensForUser(int $userId, ?string $email = null): void
    {
        $email ??= $this->readEmail($userId);
        if ($email === null || $email === '' || $this->emailHeldByOtherUser($userId, $email)) {
            return;
        }

        $dbType = (string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $match = DbCompat::caseInsensitiveEquals($dbType, 'email', ':email');
        $stmt = $this->db->prepare('UPDATE password_reset_tokens SET used = ' . DbCompat::boolTrue($dbType)
            . ' WHERE used = ' . DbCompat::boolFalse($dbType) . " AND $match");
        $stmt->execute([':email' => $email]);
    }

    private function readEmail(int $userId): ?string
    {
        $stmt = $this->db->prepare('SELECT email FROM users WHERE id = :id');
        $stmt->execute([':id' => $userId]);
        $email = $stmt->fetchColumn();

        return is_string($email) ? $email : null;
    }

    private function emailHeldByOtherUser(int $userId, string $email): bool
    {
        $match = DbCompat::caseInsensitiveEquals($this->db->getAttribute(PDO::ATTR_DRIVER_NAME), 'email', ':email');
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM users WHERE $match AND id <> :id");
        $stmt->execute([':email' => $email, ':id' => $userId]);

        return (int)$stmt->fetchColumn() > 0;
    }

    /**
     * Get user by ID
     *
     * @param int $userId The user ID to fetch
     * @return array|null User data or null if not found
     */
    public function getUserById(int $userId): ?array
    {
        // The join is restricted to user-type templates so a row pointing at a group
        // template reports a NULL name rather than that group template's name.
        $stmt = $this->db->prepare('SELECT users.id, users.username, users.fullname, users.email,
            users.description, users.active, users.perm_templ, users.use_ldap, users.auth_method,
            perm_templ.name AS perm_templ_name
            FROM users
            LEFT JOIN perm_templ ON users.perm_templ = perm_templ.id
                 AND perm_templ.template_type = \'user\'
            WHERE users.id = ?');
        $stmt->execute([$userId]);

        $userData = $stmt->fetch(PDO::FETCH_ASSOC);
        return $userData ?: null;
    }

    public function getFullNameById(int $userId): ?string
    {
        $stmt = $this->db->prepare("SELECT fullname FROM users WHERE id = :id");
        $stmt->execute([':id' => $userId]);
        $fullname = $stmt->fetchColumn();
        return $fullname !== false ? (string)$fullname : null;
    }

    public function getZoneOwnerFullNames(int $domainId): string
    {
        if (DnsBackendProviderFactory::isApiBackend($this->config) && SharedZoneIds::isShared($this->db, $domainId)) {
            $owner = SharedZoneIds::resolvedOwner($this->db, $domainId);
            if ($owner === null) {
                return '';
            }
            $stmt = $this->db->prepare("SELECT fullname FROM users WHERE id = :id");
            $stmt->bindValue(':id', $owner, PDO::PARAM_INT);
            $stmt->execute();

            return (string)($stmt->fetchColumn() ?: '');
        }

        // PARAM_INT: the canonical expression has no column affinity, so SQLite would compare as text
        $canonicalId = CanonicalZoneSql::canonicalIdColumn('zones');
        $stmt = $this->db->prepare("SELECT users.fullname FROM users, zones WHERE $canonicalId = :id AND zones.owner = users.id ORDER BY fullname");
        $stmt->bindValue(':id', $domainId, PDO::PARAM_INT);
        $stmt->execute();

        $names = [];
        while ($row = $stmt->fetch()) {
            $names[] = $row['fullname'];
        }
        return implode(', ', $names);
    }

    /**
     * Check if a user owns a zone directly or via group membership
     *
     * @param int $userId User ID to check
     * @param int $domainId Domain/zone ID
     * @return bool True if the user owns the zone
     */
    public function userOwnsZone(int $userId, int $domainId): bool
    {
        if (DnsBackendProviderFactory::isApiBackend($this->config) && SharedZoneIds::isShared($this->db, $domainId)) {
            return SharedZoneIds::ownsResolvedZone($this->db, $userId, $domainId);
        }

        $canonicalId = CanonicalZoneSql::canonicalIdColumn('zones');
        $stmt = $this->db->prepare("SELECT zones.id FROM zones WHERE zones.owner = :userid AND $canonicalId = :zoneid");
        $stmt->bindValue(':userid', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':zoneid', $domainId, PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->fetchColumn()) {
            return true;
        }

        $stmt = $this->db->prepare("
            SELECT zg.id
            FROM zones_groups zg
            INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
            WHERE ugm.user_id = :userid AND zg.domain_id = :zoneid
        ");
        $stmt->execute([
            ':userid' => $userId,
            ':zoneid' => $domainId
        ]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Get all permissions for a specific user
     *
     * @param int $userId User ID to get permissions for
     * @return array Array of permission names
     */
    public function getUserPermissions(int $userId): array
    {
        // Direct template and group permissions via UNION (dedupes overlaps, positional
        // params avoid PDO binding issues); a missing user naturally yields no rows

        $query = "
            SELECT perm_items.name AS permission
            FROM perm_templ_items
            INNER JOIN perm_items ON perm_items.id = perm_templ_items.perm_id
            INNER JOIN perm_templ ON perm_templ.id = perm_templ_items.templ_id
            INNER JOIN users ON perm_templ.id = users.perm_templ
            WHERE users.id = ?
                AND perm_items.name IS NOT NULL

            UNION

            SELECT pi.name AS permission
            FROM user_group_members ugm
            INNER JOIN user_groups ug ON ugm.group_id = ug.id
            INNER JOIN perm_templ pt ON ug.perm_templ = pt.id
            INNER JOIN perm_templ_items pti ON pt.id = pti.templ_id
            INNER JOIN perm_items pi ON pti.perm_id = pi.id
            WHERE ugm.user_id = ?
                AND pi.name IS NOT NULL

            ORDER BY permission
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute([$userId, $userId]);

        $userPermissions = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($row['permission'] !== null) {
                $userPermissions[] = $row['permission'];
            }
        }

        return $userPermissions;
    }

    /**
     * Check if a user has admin permissions
     *
     * @param int $userId User ID to check
     * @return bool True if the user is an admin
     */
    public function hasAdminPermission(int $userId): bool
    {
        // Check both direct user permissions and group permissions
        // Using positional parameters for UNION queries to avoid PDO binding issues
        $query = "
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
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute([$userId, $userId]);

        return $stmt->fetch() !== false;
    }

    /**
     * Get a paginated list of users with zone counts
     *
     * @param int $offset Starting offset for pagination
     * @param int $limit Maximum number of users to return
     * @return array Array of user data with zone counts
     */
    public function getUsersList(int $offset, int $limit): array
    {
        $query = "SELECT users.id AS id,
            users.username AS username,
            users.fullname AS fullname,
            users.email AS email,
            users.description AS description,
            users.active AS active,
            users.perm_templ AS perm_templ,
            perm_templ.name AS perm_templ_name,
            COUNT(zones.owner) AS zone_count
            FROM users
            LEFT JOIN zones ON users.id = zones.owner
            LEFT JOIN perm_templ ON users.perm_templ = perm_templ.id
                 AND perm_templ.template_type = 'user'
            GROUP BY
            users.id,
            users.username,
            users.fullname,
            users.email,
            users.description,
            users.perm_templ,
            perm_templ.name,
            users.active
            ORDER BY users.id
            LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($query);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $users = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $users[] = [
                'id' => $row['id'],
                'username' => $row['username'],
                'fullname' => $row['fullname'],
                'email' => $row['email'],
                'description' => $row['description'],
                'active' => $row['active'],
                'perm_templ' => $row['perm_templ'],
                'perm_templ_name' => $row['perm_templ_name'],
                'zone_count' => $row['zone_count']
            ];
        }

        return $users;
    }

    /**
     * Get all users with the number of zones each one owns
     *
     * @return array Array of user rows [id, username, fullname, email, description, active, numdomains]
     */
    public function getUsersWithZoneCounts(): array
    {
        $query = "SELECT users.id AS id,
            users.username AS username,
            users.fullname AS fullname,
            users.email AS email,
            users.description AS description,
            users.active AS active,
            COUNT(zones.owner) AS zone_count
            FROM users
            LEFT JOIN zones ON users.id = zones.owner
            GROUP BY users.id, users.username, users.fullname, users.email, users.description, users.active
            ORDER BY users.fullname";

        $stmt = $this->db->query($query);

        $users = [];
        while ($row = $stmt->fetch()) {
            $users[] = [
                'id' => $row['id'],
                'username' => $row['username'],
                'fullname' => $row['fullname'],
                'email' => $row['email'],
                'description' => $row['description'],
                'active' => $row['active'],
                'numdomains' => $row['zone_count'],
            ];
        }
        return $users;
    }

    /**
     * Search predicate over the user columns shown in the list. LOWER() is applied on both
     * sides because PostgreSQL LIKE is case-sensitive while MySQL's default collation is not.
     * Each column gets its own placeholder: repeating one name breaks native prepares.
     *
     * @return array{0: string, 1: array<string, string>} WHERE fragment and its bindings
     */
    private function buildUserSearchFilter(?string $search): array
    {
        $search = $search === null ? '' : trim($search);
        if ($search === '') {
            return ['', []];
        }

        $pattern = '%' . DbCompat::escapeLike($search) . '%';
        $clauses = [];
        $bindings = [];

        foreach (['users.username', 'users.fullname', 'users.email', 'users.description'] as $index => $column) {
            $placeholder = ':search' . $index;
            $clauses[] = "LOWER($column) LIKE LOWER($placeholder) ESCAPE '!'";
            $bindings[$placeholder] = $pattern;
        }

        return [' AND (' . implode(' OR ', $clauses) . ')', $bindings];
    }

    /**
     * Get detailed user list with template, group, and MFA info
     *
     * @param bool $ldapUse Whether the LDAP column should be included
     * @param int|null $restrictToUserId Return only this user (for users without view-others permission)
     * @param int|null $specific User ID to fetch (overrides the restriction)
     * @param int|null $limit Number of records to return (optional)
     * @param int|null $offset Starting offset (optional)
     * @param string|null $search Filter on username, full name, email or description
     * @return array Array of user details
     */
    public function getUserDetailList(bool $ldapUse, ?int $restrictToUserId, ?int $specific = null, ?int $limit = null, ?int $offset = null, ?string $search = null): array
    {
        [$searchCondition, $searchBindings] = $this->buildUserSearchFilter($search);

        if ($specific) {
            $sql_add = "AND users.id = :specific";
        } elseif ($restrictToUserId === null) {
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

        if ($ldapUse) {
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
        WHERE 1=1 " . $sql_add . $searchCondition . "
        ORDER BY username";

        if ($limit !== null) {
            $query .= " LIMIT :limit OFFSET :offset";
        }

        $stmt = $this->db->prepare($query);

        if ($specific) {
            $stmt->bindValue(':specific', $specific, PDO::PARAM_INT);
        } elseif ($restrictToUserId !== null) {
            $stmt->bindValue(':userid', $restrictToUserId, PDO::PARAM_INT);
        }

        foreach ($searchBindings as $placeholder => $value) {
            $stmt->bindValue($placeholder, $value, PDO::PARAM_STR);
        }

        if ($limit !== null) {
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset ?? 0, PDO::PARAM_INT);
        }

        $stmt->execute();
        $response = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $userGroups = $this->getUserGroupsMap();
        $mfaStatus = $this->getUserMfaStatusMap();

        // Resolve the fallback template only when at least one row has a dangling perm_templ.
        // Using the minimum-permission user template keeps the dropdown's <option selected>
        // pointing somewhere safe: a stale save lands on minimum permissions rather than
        // letting the browser auto-pick the first <option> (which is typically Administrator).
        $fallbackTplId = null;
        $fallbackTplName = null;
        foreach ($response as $user) {
            if ($user['tpl_id'] === null) {
                $templateRepository = new DbPermissionTemplateRepository($this->db, $this->config);
                $fallbackTplId = $templateRepository->getMinimalPermissionTemplateId('user');
                if ($fallbackTplId !== null) {
                    $fallbackTplName = $this->getPermissionTemplateName($fallbackTplId);
                }
                break;
            }
        }

        $userList = [];
        foreach ($response as $user) {
            $tplId = $user['tpl_id'];
            $tplName = $user['tpl_name'];
            $tplDescr = $user['tpl_descr'];
            if ($tplId === null && $fallbackTplId !== null) {
                $tplId = $fallbackTplId;
                $tplName = $fallbackTplName;
                $tplDescr = null;
            }

            $userList[] = [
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
            ];
        }
        return $userList;
    }

    /**
     * Look up a permission template's display name by ID
     */
    private function getPermissionTemplateName(int $templId): ?string
    {
        $stmt = $this->db->prepare("SELECT name FROM perm_templ WHERE id = :id");
        $stmt->execute([':id' => $templId]);
        $name = $stmt->fetchColumn();
        return $name === false ? null : (string)$name;
    }

    /**
     * Get a map of user IDs to their group names
     *
     * @return array Map of user_id => array of group names
     */
    private function getUserGroupsMap(): array
    {
        $query = "SELECT ugm.user_id, ug.name AS group_name
                  FROM user_group_members ugm
                  INNER JOIN user_groups ug ON ugm.group_id = ug.id
                  ORDER BY ugm.user_id, ug.name";

        $stmt = $this->db->prepare($query);
        $stmt->execute();
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $userGroups = [];
        foreach ($results as $row) {
            $userGroups[$row['user_id']][] = $row['group_name'];
        }

        return $userGroups;
    }

    /**
     * Get a map of user IDs to their MFA enabled status
     *
     * @return array Map of user_id => bool (true if MFA enabled)
     */
    private function getUserMfaStatusMap(): array
    {
        try {
            $enabled = DbCompat::boolTrue((string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME));
            $stmt = $this->db->prepare("SELECT user_id, enabled FROM user_mfa WHERE enabled = $enabled");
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
     * Get total count of users in the system
     *
     * @param int|null $restrictToUserId Count only this user (for users without view-others permission)
     * @param string|null $search Filter on username, full name, email or description
     * @return int Total number of users
     */
    public function getTotalUserCount(?int $restrictToUserId = null, ?string $search = null): int
    {
        [$searchCondition, $searchBindings] = $this->buildUserSearchFilter($search);

        if ($restrictToUserId === null && $searchCondition === '') {
            $stmt = $this->db->query("SELECT COUNT(*) FROM users");
            return (int)$stmt->fetchColumn();
        }

        $query = "SELECT COUNT(*) FROM users WHERE 1=1";
        if ($restrictToUserId !== null) {
            $query .= " AND users.id = :id";
        }
        $query .= $searchCondition;

        $stmt = $this->db->prepare($query);
        if ($restrictToUserId !== null) {
            $stmt->bindValue(':id', $restrictToUserId, PDO::PARAM_INT);
        }
        foreach ($searchBindings as $placeholder => $value) {
            $stmt->bindValue($placeholder, $value, PDO::PARAM_STR);
        }
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }

    /**
     * Delete a user by ID
     *
     * @param int $userId User ID to delete
     * @return bool True if the user was deleted successfully
     */
    public function deleteUser(int $userId): bool
    {
        // Start transaction to ensure atomicity; join one the caller holds
        $ownsTransaction = !$this->db->inTransaction();
        try {
            if ($ownsTransaction) {
                $this->db->beginTransaction();
            }

            $stmt = $this->db->prepare("SELECT email FROM users WHERE id = :userId");
            $stmt->execute([':userId' => $userId]);
            $email = $stmt->fetchColumn();

            $this->deleteUserLinkedRows($userId);

            // Finally delete the user
            $stmt = $this->db->prepare("DELETE FROM users WHERE id = :userId");
            $result = $stmt->execute([':userId' => $userId]);

            if ($result && is_string($email) && $email !== '') {
                $this->deleteEmailRequestsIfUnused($email);
            }

            if ($result) {
                if ($ownsTransaction) {
                    $this->db->commit();
                }
                return true;
            } else {
                if ($ownsTransaction) {
                    $this->db->rollback();
                }
                return false;
            }
        } catch (\Exception $e) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }

    /**
     * Removes the OIDC and SAML sign-in links of an account, so a provider identity
     * cannot keep reaching an account that was moved to LDAP sign-in.
     */
    public function deleteSsoLinks(int $userId): void
    {
        foreach (['oidc_user_links', 'saml_user_links'] as $table) {
            if (DbCompat::tableExists($this->db, $table)) {
                $stmt = $this->db->prepare("DELETE FROM {$table} WHERE user_id = :userId");
                $stmt->execute([':userId' => $userId]);
            }
        }
    }

    /**
     * Removes the rows keyed to a user id, which SQLite hands to the next account and
     * which no FK cascade is guaranteed to clear: sign-in links, group memberships, API
     * keys, MFA, preferences, login attempts, agreements and the user's own zone templates.
     * Tables a schema lacks are skipped. Also called by UserManager::deleteUser().
     */
    public function deleteUserLinkedRows(int $userId): void
    {
        $queries = [
            "api_key_zones" => "DELETE FROM api_key_zones WHERE api_key_id IN (SELECT id FROM api_keys WHERE created_by = :userId)",
            "api_keys" => "DELETE FROM api_keys WHERE created_by = :userId",
            "oidc_user_links" => "DELETE FROM oidc_user_links WHERE user_id = :userId",
            "saml_user_links" => "DELETE FROM saml_user_links WHERE user_id = :userId",
            "user_group_members" => "DELETE FROM user_group_members WHERE user_id = :userId",
            "user_mfa" => "DELETE FROM user_mfa WHERE user_id = :userId",
            "user_preferences" => "DELETE FROM user_preferences WHERE user_id = :userId",
            "login_attempts" => "DELETE FROM login_attempts WHERE user_id = :userId",
            "user_agreements" => "DELETE FROM user_agreements WHERE user_id = :userId",
        ];
        foreach ($queries as $table => $query) {
            if (DbCompat::tableExists($this->db, $table)) {
                $stmt = $this->db->prepare($query);
                $stmt->execute([':userId' => $userId]);
            }
        }

        // Templates the user owns, whatever the caller may edit; zones using one are unlinked so a reused id does not relink them
        $owned = "SELECT id FROM zone_templ WHERE owner = :userId";
        $templateQueries = [
            "zone_templ_records" => "DELETE FROM zone_templ_records WHERE zone_templ_id IN ($owned)",
            "records_zone_templ" => "DELETE FROM records_zone_templ WHERE zone_templ_id IN ($owned)",
            "records_zone_templ_api" => "DELETE FROM records_zone_templ_api WHERE zone_templ_id IN ($owned)",
            "zones" => "UPDATE zones SET zone_templ_id = 0 WHERE zone_templ_id IN ($owned)",
            "zone_templ" => "DELETE FROM zone_templ WHERE owner = :userId",
        ];
        $hasTemplates = DbCompat::tableExists($this->db, 'zone_templ');
        foreach ($templateQueries as $table => $query) {
            if ($hasTemplates && DbCompat::tableExists($this->db, $table)) {
                $stmt = $this->db->prepare($query);
                $stmt->execute([':userId' => $userId]);
            }
        }
    }

    /**
     * Removes password reset tokens and username recovery requests for an address
     * no remaining account uses; while another account shares it, its rows stay.
     * Also called by UserManager::deleteUser(), the web UI delete path.
     */
    public function deleteEmailRequestsIfUnused(string $email): void
    {
        if ($this->countUsersByEmail($email) > 0) {
            return;
        }
        $match = DbCompat::caseInsensitiveEquals($this->db->getAttribute(PDO::ATTR_DRIVER_NAME), 'email', ':email');
        foreach (['password_reset_tokens', 'username_recovery_requests'] as $table) {
            $stmt = $this->db->prepare("DELETE FROM $table WHERE $match");
            $stmt->execute([':email' => $email]);
        }
    }

    /**
     * Get zones owned by a user
     *
     * @param int $userId User ID
     * @return array Array of zone data owned by the user
     */
    public function getUserZones(int $userId): array
    {
        $query = "SELECT z.id, z.domain_id
                  FROM zones z
                  WHERE z.owner = :userId";
        $stmt = $this->db->prepare($query);
        $stmt->execute([':userId' => $userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Transfer zone ownership from one user to another
     *
     * @param int $fromUserId Source user ID
     * @param int $toUserId Target user ID
     * @return bool True if zones were transferred successfully
     */
    public function transferUserZones(int $fromUserId, int $toUserId): bool
    {
        $stmt = $this->db->prepare("UPDATE zones SET owner = :toUserId WHERE owner = :fromUserId");
        return $stmt->execute([':toUserId' => $toUserId, ':fromUserId' => $fromUserId]);
    }

    /**
     * Count total number of uberusers (super admins) in the system
     *
     * @return int Number of uberusers
     */
    public function countUberusers(): int
    {
        $query = "SELECT COUNT(DISTINCT users.id)
                  FROM users
                  JOIN perm_templ ON users.perm_templ = perm_templ.id
                  JOIN perm_templ_items ON perm_templ.id = perm_templ_items.templ_id
                  JOIN perm_items ON perm_templ_items.perm_id = perm_items.id
                  WHERE perm_items.name = 'user_is_ueberuser'
                  AND users.active = 1";

        $stmt = $this->db->query($query);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Opens a transaction that holds the active super admin rows, so a last-admin check
     * and the write it protects cannot interleave with another one.
     *
     * @return bool True when this call opened the transaction and endUberuserLock() must close it
     */
    public function beginUberuserLock(): bool
    {
        $owned = !$this->db->inTransaction();
        $driver = (string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($owned) {
            $this->db->beginTransaction();
            if ($driver === 'sqlite') {
                // A write statement takes SQLite's write lock now, even when it matches no row
                $this->db->exec('UPDATE users SET active = active WHERE id = -1');
            }
        }

        $stmt = $this->db->query(
            "SELECT users.id FROM users
             WHERE users.active = 1
             AND users.perm_templ IN (
                 SELECT perm_templ_items.templ_id
                 FROM perm_templ_items
                 JOIN perm_items ON perm_templ_items.perm_id = perm_items.id
                 WHERE perm_items.name = 'user_is_ueberuser')
             ORDER BY users.id" . DbCompat::rowLock($driver)
        );
        $stmt->fetchAll(PDO::FETCH_COLUMN);

        return $owned;
    }

    /**
     * Closes the transaction opened by beginUberuserLock(); a no-op when that call joined an outer one.
     */
    public function endUberuserLock(bool $owned, bool $commit): void
    {
        if (!$owned || !$this->db->inTransaction()) {
            return;
        }

        $commit ? $this->db->commit() : $this->db->rollBack();
    }

    /**
     * Check if a specific user is an uberuser
     *
     * @param int $userId User ID to check
     * @return bool True if user is an uberuser
     */
    public function isUberuser(int $userId): bool
    {
        $query = "SELECT COUNT(*)
                  FROM users
                  JOIN perm_templ ON users.perm_templ = perm_templ.id
                  JOIN perm_templ_items ON perm_templ.id = perm_templ_items.templ_id
                  JOIN perm_items ON perm_templ_items.perm_id = perm_items.id
                  WHERE perm_items.name = 'user_is_ueberuser'
                  AND users.id = :userId
                  AND users.active = 1";

        $stmt = $this->db->prepare($query);
        $stmt->execute([':userId' => $userId]);
        return (bool)$stmt->fetchColumn();
    }

    public function templateGrantsUberuser(int $permTemplId): bool
    {
        $query = "SELECT COUNT(*)
                  FROM perm_templ_items
                  JOIN perm_items ON perm_templ_items.perm_id = perm_items.id
                  WHERE perm_templ_items.templ_id = :templId
                  AND perm_items.name = 'user_is_ueberuser'";

        $stmt = $this->db->prepare($query);
        $stmt->execute([':templId' => $permTemplId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Whether the template carries the named permission and is in force for a superuser,
     * either as their own template or as the template of a group they belong to.
     */
    public function templateGrantsToSuperuser(int $permTemplId, string $permissionName): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM perm_templ_items pti
             JOIN perm_items pi ON pi.id = pti.perm_id
             WHERE pti.templ_id = :templId AND pi.name = :name"
        );
        $stmt->execute([':templId' => $permTemplId, ':name' => $permissionName]);
        if ($stmt->fetchColumn() === false) {
            return false;
        }

        $holders = $this->db->prepare(
            "SELECT id AS user_id FROM users WHERE perm_templ = :templId
             UNION
             SELECT ugm.user_id FROM user_group_members ugm
             JOIN user_groups ug ON ug.id = ugm.group_id
             WHERE ug.perm_templ = :templId2"
        );
        $holders->execute([':templId' => $permTemplId, ':templId2' => $permTemplId]);
        foreach ($holders->fetchAll(PDO::FETCH_COLUMN) as $userId) {
            if ($this->hasAdminPermission((int)$userId)) {
                return true;
            }
        }

        return false;
    }

    public function getPermissionIdsByName(string $name): array
    {
        // Every row with this name grants it, matching templateGrantsUberuser()
        $stmt = $this->db->prepare("SELECT id FROM perm_items WHERE name = :name ORDER BY id");
        $stmt->execute([':name' => $name]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function createUser(array $userData): ?int
    {
        $useLdap = (int)($userData['use_ldap'] ?? 0);

        // No implicit template: defaulting to id 1 handed the bundled
        // Administrator template to every caller that omitted perm_templ.
        $permTemplId = (int)($userData['perm_templ'] ?? 0);
        if ($permTemplId <= 0) {
            return null;
        }

        $query = "INSERT INTO users (username, password, fullname, email, description, active, perm_templ, use_ldap, auth_method)
                  VALUES (:username, :password, :fullname, :email, :description, :active, :perm_templ, :use_ldap, :auth_method)";

        $stmt = $this->db->prepare($query);
        $result = $stmt->execute([
            ':username' => $userData['username'],
            ':password' => $userData['password'],
            ':fullname' => UserManager::cleanFullname((string)($userData['fullname'] ?? '')),
            ':email' => $userData['email'] ?? '',
            ':description' => $userData['description'] ?? '',
            ':active' => (int)($userData['active'] ?? 1),
            ':perm_templ' => $permTemplId,
            ':use_ldap' => $useLdap,
            ':auth_method' => AuthMethod::resolve((bool)$useLdap, null)->value
        ]);

        if ($result) {
            return (int)$this->db->lastInsertId('users_id_seq');
        }

        return null;
    }

    public function getUserByUsername(string $username): ?array
    {
        $query = "SELECT users.*, perm_templ.name AS perm_templ_name
                  FROM users
                  LEFT JOIN perm_templ ON users.perm_templ = perm_templ.id
                       AND perm_templ.template_type = 'user'
                  WHERE users.username = :username LIMIT 1";
        $stmt = $this->db->prepare($query);
        $stmt->execute([':username' => $username]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ?: null;
    }

    public function getUserByEmail(string $email): ?array
    {
        // Case-insensitive but accent-exact, so a look-alike email cannot resolve to another account.
        $match = DbCompat::caseInsensitiveEquals($this->db->getAttribute(PDO::ATTR_DRIVER_NAME), 'users.email', ':email');
        $query = "SELECT users.*, perm_templ.name AS perm_templ_name
                  FROM users
                  LEFT JOIN perm_templ ON users.perm_templ = perm_templ.id
                       AND perm_templ.template_type = 'user'
                  WHERE $match LIMIT 1";
        $stmt = $this->db->prepare($query);
        $stmt->execute([':email' => $email]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ?: null;
    }

    public function countUsersByEmail(string $email): int
    {
        $match = DbCompat::caseInsensitiveEquals($this->db->getAttribute(PDO::ATTR_DRIVER_NAME), 'email', ':email');
        $query = "SELECT COUNT(*) FROM users WHERE $match";
        $stmt = $this->db->prepare($query);
        $stmt->execute([':email' => $email]);

        return (int)$stmt->fetchColumn();
    }

    public function updateUser(int $userId, array $userData): bool
    {
        // Build dynamic update query based on provided fields
        $setFields = [];
        $params = [':id' => $userId];

        $allowedFields = ['username', 'password', 'fullname', 'email', 'description', 'active', 'perm_templ', 'use_ldap'];

        // An empty password means "leave it unchanged"; callers only hash non-empty
        // values, so storing it verbatim would replace the hash with an empty string.
        if (array_key_exists('password', $userData) && (string)$userData['password'] === '') {
            unset($userData['password']);
        }

        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $userData)) {
                $setFields[] = "{$field} = :{$field}";

                // Handle type casting for specific fields
                if ($field === 'active' || $field === 'perm_templ' || $field === 'use_ldap') {
                    $params[":{$field}"] = (int)$userData[$field];
                } elseif ($field === 'fullname' && is_string($userData[$field])) {
                    $params[":{$field}"] = UserManager::cleanFullname($userData[$field]);
                } else {
                    $params[":{$field}"] = $userData[$field];
                }
            }
        }

        // Keep auth_method in sync with use_ldap; preserve external methods (oidc, saml)
        // when LDAP is being disabled.
        if (array_key_exists('use_ldap', $userData)) {
            $setFields[] = 'auth_method = :auth_method';
            $useLdap = (int)$userData['use_ldap'] === 1;

            // The current method keeps an SSO account from being downgraded to sql when
            // LDAP is switched off, and tells whether the account is being moved to LDAP.
            $currentStmt = $this->db->prepare('SELECT auth_method FROM users WHERE id = :id');
            $currentStmt->execute([':id' => $userId]);
            $currentAuthMethod = (string)($currentStmt->fetchColumn() ?: 'sql');

            $params[':auth_method'] = AuthMethod::resolve($useLdap, $useLdap ? null : $currentAuthMethod)->value;
            $movedToLdap = $useLdap && $currentAuthMethod !== AuthMethod::LDAP->value;
        }

        if (empty($setFields)) {
            return true; // No fields to update
        }

        $query = "UPDATE users SET " . implode(', ', $setFields) . " WHERE id = :id";
        $stmt = $this->db->prepare($query);
        $previousEmail = array_key_exists('password', $userData) ? $this->readEmail($userId) : null;
        $written = $stmt->execute($params);
        if ($written && ($movedToLdap ?? false)) {
            $this->deleteSsoLinks($userId);
        }
        if ($written && array_key_exists('password', $userData)) {
            $this->expireResetTokensForUser($userId, $previousEmail);
        }

        return $written;
    }

    /**
     * Assign permission template to a user
     *
     * @param int $userId User ID
     * @param int $permTemplId Permission template ID
     * @return bool True if assignment was successful
     */
    public function assignPermissionTemplate(int $userId, int $permTemplId): bool
    {
        $stmt = $this->db->prepare("UPDATE users SET perm_templ = :permTemplId WHERE id = :userId");
        return $stmt->execute([':permTemplId' => $permTemplId, ':userId' => $userId]);
    }

    /**
     * Check if a permission template exists
     *
     * @param int $permTemplId Permission template ID
     * @param string|null $templateType Optional template_type filter ('user' or 'group')
     * @return bool True if the permission template exists (and matches type when set)
     */
    public function permissionTemplateExists(int $permTemplId, ?string $templateType = null): bool
    {
        if ($templateType !== null && PermissionTemplateType::isValid($templateType)) {
            $stmt = $this->db->prepare(
                "SELECT COUNT(*) FROM perm_templ WHERE id = :permTemplId AND template_type = :templateType"
            );
            $stmt->execute([':permTemplId' => $permTemplId, ':templateType' => $templateType]);
        } else {
            $stmt = $this->db->prepare("SELECT COUNT(*) FROM perm_templ WHERE id = :permTemplId");
            $stmt->execute([':permTemplId' => $permTemplId]);
        }
        return (int)$stmt->fetchColumn() > 0;
    }
}
