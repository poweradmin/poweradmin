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

use Poweradmin\Infrastructure\Database\SharedZoneIds;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use Poweradmin\Domain\Port\TransactionInterface;
use Exception;
use LogicException;
use PDO;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Model\Constants;
use Poweradmin\Domain\Repository\ZoneTemplateRepositoryInterface;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Service\Dns\DnsFormatter;
use Poweradmin\Domain\Service\Template\ZoneTemplatePlaceholders;
use Poweradmin\Domain\Database\CanonicalZoneSql;
use Poweradmin\Domain\Database\DbCompat;
use Poweradmin\Domain\Database\PdnsTable;
use Poweradmin\Domain\Database\TableNameService;

/**
 * SQL persistence for zone templates in zone_templ and their records in zone_templ_records.
 *
 * The zone listings join the PowerDNS tables on SQL backends; on the API backend
 * they read the Poweradmin-native zones table only and take zone details from
 * the backend provider.
 */
class DbZoneTemplateRepository implements ZoneTemplateRepositoryInterface
{
    /**
     * Default SOA record stamped into a template that carries none.
     */
    private const DEFAULT_SOA_NAME = '[ZONE]';
    private ?TransactionInterface $transactionPort = null;
    private const DEFAULT_SOA_CONTENT = '[NS1] [HOSTMASTER] [SERIAL] 28800 7200 604800 86400';

    private object $db;

    /**
     * Read-only lookups never touch configuration, so callers that only read
     * (the zone listings resolving template names) may omit it.
     */
    private ?ConfigurationInterface $config;
    private ?DnsBackendProviderInterface $backendProvider;
    private ?DnsFormatter $dnsFormatter = null;
    private ?TableNameService $tableNameService = null;
    /** @var array{from: string, idColumn: string, detailColumns: ?string, detailJoin: string, orderBy: string}|null */
    private ?array $linkedZonesSource = null;

    public function __construct(object $db, ?ConfigurationInterface $config = null, ?DnsBackendProviderInterface $backendProvider = null)
    {
        $this->db = $db;
        $this->config = $config;
        $this->backendProvider = $backendProvider;
    }

    private function config(): ConfigurationInterface
    {
        if ($this->config === null) {
            throw new LogicException('DbZoneTemplateRepository was built without configuration; this operation needs it.');
        }

        return $this->config;
    }

    private function dnsFormatter(): DnsFormatter
    {
        return $this->dnsFormatter ??= new DnsFormatter($this->config());
    }

    private function dbType(): string
    {
        return (string) $this->config()->get('database', 'type');
    }

    private function pdnsTable(PdnsTable $table): string
    {
        $this->tableNameService ??= new TableNameService($this->config());

        return $this->tableNameService->getTable($table);
    }

    /**
     * Where the zones linked to a template are read from. A backend that allocates
     * zone ids locally is served by the zones table alone and the zone details come
     * from the backend; otherwise the PowerDNS domains table is joined in, which drops
     * links whose domain is gone and lets the details come from SQL.
     *
     * @return array{from: string, idColumn: string, detailColumns: ?string, detailJoin: string, orderBy: string}
     */
    private function linkedZonesSource(): array
    {
        if ($this->linkedZonesSource !== null) {
            return $this->linkedZonesSource;
        }
        if ($this->zonesTableIsCanonical()) {
            return $this->linkedZonesSource = [
                'from' => 'zones',
                'idColumn' => CanonicalZoneSql::canonicalIdColumn('zones', true),
                'detailColumns' => null,
                'detailJoin' => '',
                'orderBy' => '1',
            ];
        }

        $domains = $this->pdnsTable(PdnsTable::DOMAINS);
        $records = $this->pdnsTable(PdnsTable::RECORDS);

        return $this->linkedZonesSource = [
            'from' => "zones INNER JOIN $domains ON $domains.id = zones.domain_id",
            'idColumn' => 'zones.domain_id',
            'detailColumns' => "$domains.name, $domains.type, Record_Count.count_records",
            'detailJoin' => " LEFT JOIN (SELECT COUNT(domain_id) AS count_records, domain_id FROM $records GROUP BY domain_id) Record_Count ON Record_Count.domain_id = $domains.id",
            'orderBy' => "$domains.name",
        ];
    }

    /**
     * SELECT over the linked-zone source for one template, optionally narrowed to an owner.
     *
     * @return array{0: string, 1: array<string, int>} Query and its parameters
     */
    private function linkedZonesSelect(string $columns, int $templateId, ?int $ownerId, string $joins = '', string $orderBy = ''): array
    {
        $source = $this->linkedZonesSource();
        $params = [':zone_templ_id' => $templateId];
        $filter = '';
        if ($ownerId !== null) {
            $filter = $this->ownedZoneFilter();
            $params += self::ownedZoneParams($ownerId);
        }
        $query = "SELECT $columns FROM {$source['from']}$joins WHERE zones.zone_templ_id = :zone_templ_id" . $filter
            . ($orderBy === '' ? '' : " ORDER BY $orderBy");

        return [$query, $params];
    }

    /**
     * Ownership is dual: the zones.owner column or membership of an owning group, the
     * same rule PermissionService::userOwnsZone() applies.
     */
    private function ownedZoneFilter(): string
    {
        return self::ownedZoneCondition('zones', $this->zonesTableIsCanonical(), ':userid', ':userid_group');
    }

    /**
     * AND-condition limiting a zones row (aliased $alias) to those the user owns directly
     * or through a group. Takes two placeholders bound to the same user id, since native
     * MySQL prepares cannot reuse one.
     */
    public static function ownedZoneCondition(string $alias, bool $canonical, string $userParam, string $groupUserParam): string
    {
        // zones_groups is keyed by the canonical id, which API mode may take from zones.id
        $canonicalId = CanonicalZoneSql::canonicalIdColumn($alias, $canonical);
        // A shared id stays off the list: its rows cannot be told apart (see SharedZoneIds)
        $unshared = $canonical ? " AND $canonicalId NOT IN (" . SharedZoneIds::sharedIdsSql() . ")" : '';

        return " AND ($alias.owner = $userParam OR EXISTS (
                SELECT 1 FROM zones_groups zg
                INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                WHERE zg.domain_id = $canonicalId AND ugm.user_id = $groupUserParam))$unshared";
    }

    /**
     * Whether zone ids come from the zones table (API backend), so zones.id may stand in
     * for a missing domain_id. Without a backend the repository serves SQL mode.
     */
    private function zonesTableIsCanonical(): bool
    {
        return $this->backendProvider !== null && $this->backendProvider->allocatesZoneIdsLocally();
    }

    /** @return array<string, int> */
    private static function ownedZoneParams(int $ownerId): array
    {
        return [':userid' => $ownerId, ':userid_group' => $ownerId];
    }

    /**
     * List zone templates visible to the given user
     *
     * @param int|null $userId User ID (null for all)
     * @param bool $isUeberuser Whether user is an ueberuser
     * @param int|null $zoneOwnerId Count only the linked zones this user owns (null counts every zone)
     * @return array List of zone templates
     */
    public function listZoneTemplates(?int $userId, bool $isUeberuser, ?int $zoneOwnerId = null): array
    {
        $query = "SELECT zt.id, zt.name, zt.descr, zt.owner, zt.created_by, zt.is_default,
                      owner_user.username as owner_username,
                      owner_user.fullname as owner_fullname,
                      creator_user.username as creator_username,
                      creator_user.fullname as creator_fullname,
                      COUNT(z.zone_templ_id) as zones_linked
                FROM zone_templ zt
                LEFT JOIN users owner_user ON zt.owner = owner_user.id
                LEFT JOIN users creator_user ON zt.created_by = creator_user.id
                LEFT JOIN zones z ON zt.id = z.zone_templ_id";
        $params = [];

        if ($zoneOwnerId !== null) {
            $query .= self::ownedZoneCondition('z', $this->zonesTableIsCanonical(), ':zowner', ':zowner_group');
            $params[':zowner'] = $zoneOwnerId;
            $params[':zowner_group'] = $zoneOwnerId;
        }

        if (!$isUeberuser && $userId !== null) {
            $query .= " WHERE " . self::visibleToUserSql('zt', ':userid', ':userid_group');
            $params[':userid'] = $userId;
            $params[':userid_group'] = $userId;
        }

        $query .= " GROUP BY zt.id, zt.name, zt.descr, zt.owner, zt.created_by, zt.is_default,
                           owner_user.username, owner_user.fullname,
                           creator_user.username, creator_user.fullname
                  ORDER BY zt.name";

        $stmt = $this->db->prepare($query);
        $stmt->execute($params);

        $rows = $stmt->fetchAll();
        $groups = $this->listGroupsForTemplates(array_map('intval', array_column($rows, 'id')), $isUeberuser ? null : $userId);

        // PostgreSQL hands is_default back as 't'/'f'; callers get a bool on every driver
        return array_map(static function (array $row) use ($groups): array {
            $row['is_default'] = (bool)DbCompat::boolFromDb($row['is_default'] ?? 0);
            $row['groups'] = $groups[(int)$row['id']] ?? [];
            return $row;
        }, $rows);
    }

    /**
     * WHERE condition for the templates a user may see: global ones, their own, and
     * those shared with a group they belong to. Takes two placeholders bound to the
     * same user id, since native MySQL prepares cannot reuse one.
     */
    public static function visibleToUserSql(string $alias, string $userParam, string $groupUserParam): string
    {
        return "($alias.owner = $userParam OR $alias.owner = 0 OR EXISTS (
                SELECT 1 FROM zone_templ_groups ztg
                INNER JOIN user_group_members ztg_m ON ztg_m.group_id = ztg.group_id
                WHERE ztg.zone_templ_id = $alias.id AND ztg_m.user_id = $groupUserParam))";
    }

    public function isSharedWithUser(int $templateId, int $userId): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM zone_templ_groups ztg
            INNER JOIN user_group_members m ON m.group_id = ztg.group_id
            WHERE ztg.zone_templ_id = :id AND m.user_id = :user_id");
        $stmt->bindValue(':id', $templateId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchColumn() !== false;
    }

    public function listGroupsForTemplates(array $templateIds, ?int $viewerId = null): array
    {
        if ($templateIds === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach (array_values($templateIds) as $i => $templateId) {
            $placeholders[] = ":t$i";
            $params[":t$i"] = (int)$templateId;
        }
        $query = "SELECT ztg.zone_templ_id, ug.id, ug.name FROM zone_templ_groups ztg
            INNER JOIN user_groups ug ON ug.id = ztg.group_id
            INNER JOIN zone_templ zt ON zt.id = ztg.zone_templ_id
            WHERE ztg.zone_templ_id IN (" . implode(', ', $placeholders) . ")";
        if ($viewerId !== null) {
            $query .= " AND (zt.owner = :viewer OR EXISTS (SELECT 1 FROM user_group_members m
                WHERE m.group_id = ztg.group_id AND m.user_id = :viewer_member))";
            $params[':viewer'] = $viewerId;
            $params[':viewer_member'] = $viewerId;
        }
        $query .= " ORDER BY ug.name, ug.id";

        $stmt = $this->db->prepare($query);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, PDO::PARAM_INT);
        }
        $stmt->execute();

        $groups = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $groups[(int)$row['zone_templ_id']][] = ['id' => (int)$row['id'], 'name' => (string)$row['name']];
        }

        return $groups;
    }

    public function replaceTemplateGroups(int $templateId, array $groupIds): void
    {
        $this->transaction()->begin();
        try {
            $stmt = $this->db->prepare("DELETE FROM zone_templ_groups WHERE zone_templ_id = :id");
            $stmt->execute([':id' => $templateId]);

            $insert = $this->db->prepare("INSERT INTO zone_templ_groups (zone_templ_id, group_id) VALUES (:id, :group_id)");
            foreach (array_unique(array_map('intval', $groupIds)) as $groupId) {
                $insert->execute([':id' => $templateId, ':group_id' => $groupId]);
            }

            $this->transaction()->commit();
        } catch (Exception $e) {
            $this->transaction()->rollBack();
            throw $e;
        }
    }

    /**
     * Get zone template details by ID
     *
     * @param int $id Zone template ID
     * @return array|false Template details or false if not found
     */
    public function getZoneTemplateDetails(int $id): array|false
    {
        $stmt = $this->db->prepare("SELECT * FROM zone_templ WHERE id = :id");
        $stmt->execute([':id' => $id]);

        return $stmt->fetch() ?: false;
    }

    /**
     * Get the template name linked to a zone
     *
     * @param int|string $zoneId Zone ID
     * @return string Template name or an empty string
     */
    public function getTemplateNameForZone(int|string $zoneId): string
    {
        $stmt = $this->db->prepare("SELECT zt.name FROM zones z JOIN zone_templ zt ON zt.id = z.zone_templ_id WHERE " . CanonicalZoneSql::canonicalIdColumn('z', $this->zonesTableIsCanonical()) . " = :zone_id");
        $stmt->bindValue(':zone_id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();

        return $result ? (string)$result['name'] : '';
    }

    /**
     * Get all records for a zone template
     *
     * @param int $templateId Zone template ID
     * @param int $rowStart Starting row
     * @param int $rowAmount Number of rows
     * @param string $sortBy Column to sort by
     * @return array Template records
     */
    public function getZoneTemplateRecords(
        int $templateId,
        int $rowStart = 0,
        int $rowAmount = Constants::DEFAULT_MAX_ROWS,
        string $sortBy = 'name'
    ): array {
        $allowedSortColumns = ['name', 'type', 'content', 'prio', 'ttl'];
        $sortBy = in_array($sortBy, $allowedSortColumns) ? htmlspecialchars($sortBy) : 'name';

        $query = "SELECT id FROM zone_templ_records WHERE zone_templ_id = :id ORDER BY " . $sortBy;
        if ($rowAmount < Constants::DEFAULT_MAX_ROWS) {
            $query .= " LIMIT " . $rowAmount;
            if ($rowStart > 0) {
                $query .= " OFFSET " . $rowStart;
            }
        }

        $stmt = $this->db->prepare($query);
        $stmt->execute([':id' => $templateId]);

        $ret = [];
        $retCount = 0;
        while ($r = $stmt->fetch()) {
            // Look each row up in full, so one shape of record array is produced here.
            $ret[$retCount] = $this->getZoneTemplateRecordById((int)$r["id"]);
            $retCount++;
        }

        return ($retCount > 0 ? $ret : []);
    }

    /**
     * Get a single zone template record by ID
     *
     * @param int $id Record ID
     * @param int|null $templateId Restrict the lookup to this template
     * @return array Record details or empty array
     */
    public function getZoneTemplateRecordById(int $id, ?int $templateId = null): array
    {
        $query = "SELECT id, zone_templ_id, name, type, content, ttl, prio FROM zone_templ_records WHERE id = :id";
        $params = [':id' => $id];

        if ($templateId !== null) {
            $query .= " AND zone_templ_id = :zone_templ_id";
            $params[':zone_templ_id'] = $templateId;
        }

        $stmt = $this->db->prepare($query);
        $stmt->execute($params);
        $result = $stmt->fetch();

        return $result ? array(
            "id" => $result["id"],
            "zone_templ_id" => $result["zone_templ_id"],
            "name" => $result["name"],
            "type" => $result["type"],
            "content" => $result["content"],
            "ttl" => $result["ttl"],
            "prio" => $result["prio"],
        ) : [];
    }

    /**
     * Count records in a zone template
     *
     * @param int $templateId Zone template ID
     * @return int Number of records
     */
    public function countZoneTemplateRecords(int $templateId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(id) FROM zone_templ_records WHERE zone_templ_id = :zone_templ_id");
        $stmt->execute([':zone_templ_id' => $templateId]);

        return (int)$stmt->fetchColumn();
    }

    /**
     * ID of the global template flagged is_default, if any
     *
     * @return int|null Template ID or null
     */
    public function findFlaggedDefaultTemplateId(): ?int
    {
        $boolTrue = DbCompat::boolTrue($this->dbType());
        $stmt = $this->db->prepare("SELECT id FROM zone_templ WHERE is_default = $boolTrue AND owner = 0 ORDER BY id LIMIT 1");
        $stmt->execute();
        $dbId = $stmt->fetchColumn();

        return ($dbId !== false && $dbId !== null) ? (int)$dbId : null;
    }

    /**
     * Whether a global template (owner 0) with this ID exists
     *
     * @param int $id Template ID
     * @return bool True if it exists and is global
     */
    public function globalTemplateExists(int $id): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM zone_templ WHERE id = :id AND owner = 0");
        $stmt->execute([':id' => $id]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Find global templates (owner 0) by name
     *
     * @param string $name Template name
     * @return int[] Matching template IDs
     */
    public function findGlobalTemplateIdsByName(string $name): array
    {
        $stmt = $this->db->prepare("SELECT id FROM zone_templ WHERE name = :name AND owner = 0");
        $stmt->execute([':name' => $name]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Flag one global template as the default, clearing every other global template
     *
     * @param int $templateId Template to flag
     */
    public function flagDefaultTemplate(int $templateId): void
    {
        // Atomic CASE-WHEN: prevents concurrent writers from each leaving
        // their chosen row flagged.
        $dbType = $this->dbType();
        $boolTrue = DbCompat::boolTrue($dbType);
        $boolFalse = DbCompat::boolFalse($dbType);
        $stmt = $this->db->prepare(
            "UPDATE zone_templ SET is_default = CASE WHEN id = :id THEN $boolTrue ELSE $boolFalse END WHERE owner = 0"
        );
        $stmt->execute([':id' => $templateId]);
    }

    /**
     * Clear the system-wide default template flag
     */
    public function clearDefaultTemplate(): void
    {
        $dbType = $this->dbType();
        $boolTrue = DbCompat::boolTrue($dbType);
        $boolFalse = DbCompat::boolFalse($dbType);
        $this->db->exec("UPDATE zone_templ SET is_default = $boolFalse WHERE is_default = $boolTrue");
    }

    /**
     * Create a new zone template with a default SOA record
     *
     * @param string $name Template name
     * @param string $description Template description
     * @param int $owner Owner user ID (0 for global)
     * @param int $createdBy Creator user ID
     * @param list<int> $groupIds User groups to share it with, written in the same transaction
     * @return int New template ID
     * @throws Exception On database error
     */
    public function createZoneTemplate(string $name, string $description, int $owner, int $createdBy, array $groupIds = []): int
    {
        return $this->createZoneTemplateWithRecords($name, $description, $owner, $createdBy, [], $groupIds);
    }

    /**
     * Create a zone template together with its records, in one transaction
     *
     * @param string $name Template name
     * @param string $description Template description
     * @param int $owner Owner user ID (0 for global)
     * @param int $createdBy Creator user ID
     * @param array<int, array{name: string, type: string, content: string, ttl: mixed, prio?: mixed}> $records
     * @param list<int> $groupIds User groups to share it with
     * @return int New template ID
     * @throws Exception On database error
     */
    public function createZoneTemplateWithRecords(
        string $name,
        string $description,
        int $owner,
        int $createdBy,
        array $records,
        array $groupIds = []
    ): int {
        $this->transaction()->begin();
        try {
            // Written explicitly: web-installer databases from 4.4 have is_default NOT NULL
            // without a default, so omitting it fails the insert.
            $stmt = $this->db->prepare("INSERT INTO zone_templ (name, descr, owner, created_by, is_default) VALUES (:name, :descr, :owner, :created_by, " . DbCompat::boolFalse($this->dbType()) . ")");
            $stmt->execute([
                ':name' => $name,
                ':descr' => $description,
                ':owner' => $owner,
                ':created_by' => $createdBy
            ]);

            // Pass the Postgres sequence name explicitly; MySQL/SQLite ignore it.
            $templateId = (int)$this->db->lastInsertId('zone_templ_id_seq');

            // Prepared once outside the loop for better performance.
            $recordStmt = $this->db->prepare("INSERT INTO zone_templ_records (zone_templ_id, name, type, content, ttl, prio) VALUES (:zone_templ_id, :name, :type, :content, :ttl, :prio)");

            $hasSOA = false;
            foreach ($records as $record) {
                if ($record['type'] === 'SOA') {
                    $hasSOA = true;
                }

                $recordStmt->execute([
                    ':zone_templ_id' => $templateId,
                    ':name' => $record['name'],
                    ':type' => $record['type'],
                    ':content' => $record['content'],
                    ':ttl' => $record['ttl'],
                    ':prio' => $record['prio'] ?? 0
                ]);
            }

            if (!$hasSOA) {
                $recordStmt->execute([
                    ':zone_templ_id' => $templateId,
                    ':name' => self::DEFAULT_SOA_NAME,
                    ':type' => 'SOA',
                    ':content' => self::DEFAULT_SOA_CONTENT,
                    ':ttl' => (int)$this->config()->get('dns', 'ttl'),
                    ':prio' => 0
                ]);
            }

            // Skipped without groups, so creating a template needs no zone_templ_groups table
            if ($groupIds !== []) {
                $groupStmt = $this->db->prepare("INSERT INTO zone_templ_groups (zone_templ_id, group_id) VALUES (:id, :group_id)");
                foreach (array_unique(array_map('intval', $groupIds)) as $groupId) {
                    $groupStmt->execute([':id' => $templateId, ':group_id' => $groupId]);
                }
            }

            $this->transaction()->commit();
            return $templateId;
        } catch (Exception $e) {
            $this->transaction()->rollBack();
            throw $e;
        }
    }

    /**
     * Update a zone template
     *
     * @param int $id Template ID
     * @param string $name New name
     * @param string $description New description
     * @param int|null $owner New owner (null to keep current)
     * @return bool True on success
     */
    public function updateZoneTemplate(int $id, string $name, string $description, ?int $owner = null): bool
    {
        $query = 'UPDATE zone_templ SET name = :name, descr = :descr';
        $params = [
            ':name' => $name,
            ':descr' => $description,
            ':id' => $id
        ];

        if ($owner !== null) {
            $query .= ', owner = :owner';
            $params[':owner'] = $owner;
            // Private templates cannot be the default; clear the flag to
            // avoid leaving an orphan that the resolver would then ignore.
            if ($owner !== 0) {
                $query .= ', is_default = ' . DbCompat::boolFalse($this->dbType());
            }
        }

        $query .= ' WHERE id = :id';
        $this->transaction()->begin();
        try {
            $stmt = $this->db->prepare($query);
            $stmt->execute($params);

            // Everyone sees a global template, so its shares would only come back if it turned private
            if ($owner === 0) {
                $this->db->prepare("DELETE FROM zone_templ_groups WHERE zone_templ_id = :id")->execute([':id' => $id]);
            }

            $this->transaction()->commit();
        } catch (Exception $e) {
            $this->transaction()->rollBack();
            throw $e;
        }

        return true;
    }

    /**
     * Delete a zone template and all related records
     *
     * @param int $id Template ID
     * @return bool True on success
     * @throws Exception On database error
     */
    public function deleteZoneTemplate(int $id): bool
    {
        $this->transaction()->begin();
        try {
            $stmt = $this->db->prepare("DELETE FROM zone_templ WHERE id = :id");
            $stmt->execute([':id' => $id]);

            $stmt = $this->db->prepare("DELETE FROM zone_templ_records WHERE zone_templ_id = :id");
            $stmt->execute([':id' => $id]);

            $stmt = $this->db->prepare("DELETE FROM records_zone_templ WHERE zone_templ_id = :id");
            $stmt->execute([':id' => $id]);

            $stmt = $this->db->prepare("DELETE FROM records_zone_templ_api WHERE zone_templ_id = :id");
            $stmt->execute([':id' => $id]);

            $stmt = $this->db->prepare("DELETE FROM zone_templ_groups WHERE zone_templ_id = :id");
            $stmt->execute([':id' => $id]);

            // Unlink the zones that used it. Leaving the id behind re-links them to
            // whichever template later reuses it (SQLite and MariaDB reuse ids).
            $stmt = $this->db->prepare("UPDATE zones SET zone_templ_id = 0 WHERE zone_templ_id = :id");
            $stmt->execute([':id' => $id]);

            $this->transaction()->commit();
            return true;
        } catch (Exception $e) {
            $this->transaction()->rollBack();
            throw $e;
        }
    }

    /**
     * Deletes every template the user owns, with its records and zone links.
     * Runs inside the caller's transaction (used by user deletion).
     */
    public function deleteZoneTemplatesOwnedBy(int $ownerId): void
    {
        $owned = "SELECT id FROM zone_templ WHERE owner = :owner";
        foreach (
            [
                "DELETE FROM zone_templ_records WHERE zone_templ_id IN ($owned)",
                "DELETE FROM records_zone_templ WHERE zone_templ_id IN ($owned)",
                "DELETE FROM records_zone_templ_api WHERE zone_templ_id IN ($owned)",
                "DELETE FROM zone_templ_groups WHERE zone_templ_id IN ($owned)",
                // Same unlink as deleteZoneTemplate(): a reused id would re-link the zones.
                "UPDATE zones SET zone_templ_id = 0 WHERE zone_templ_id IN ($owned)",
                "DELETE FROM zone_templ WHERE owner = :owner",
            ] as $query
        ) {
            $stmt = $this->db->prepare($query);
            $stmt->execute([':owner' => $ownerId]);
        }
    }

    public function listSharedTemplatesOwnedBy(int $ownerId): array
    {
        $stmt = $this->db->prepare("SELECT zt.id, zt.name FROM zone_templ zt
            WHERE zt.owner = :owner AND EXISTS (SELECT 1 FROM zone_templ_groups ztg WHERE ztg.zone_templ_id = zt.id)
            ORDER BY zt.name, zt.id");
        $stmt->bindValue(':owner', $ownerId, PDO::PARAM_INT);
        $stmt->execute();

        return array_map(
            static fn(array $row): array => ['id' => (int)$row['id'], 'name' => (string)$row['name']],
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    public function handOverSharedTemplates(int $ownerId, int $heirId): void
    {
        // Owner 0 means global; a template must never become global by inheritance
        if ($ownerId <= 0 || $heirId <= 0) {
            return;
        }
        $stmt = $this->db->prepare("UPDATE zone_templ SET owner = :heir
            WHERE owner = :owner AND EXISTS (SELECT 1 FROM zone_templ_groups ztg WHERE ztg.zone_templ_id = zone_templ.id)");
        $stmt->bindValue(':heir', $heirId, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $ownerId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Add a record to a zone template
     *
     * @param int $templateId Template ID
     * @param string $name Record name
     * @param string $type Record type
     * @param string $content Record content
     * @param int $ttl TTL
     * @param int $prio Priority
     * @return int New record ID
     */
    public function addRecord(int $templateId, string $name, string $type, string $content, int $ttl, int $prio): int
    {
        $content = $this->dnsFormatter()->formatContent($type, $content);
        if ($type === 'SOA') {
            $content = ZoneTemplatePlaceholders::withSerialPlaceholder($content);
        }

        $stmt = $this->db->prepare("INSERT INTO zone_templ_records (zone_templ_id, name, type, content, ttl, prio) VALUES (:zone_templ_id, :name, :type, :content, :ttl, :prio)");
        $stmt->execute([
            ':zone_templ_id' => $templateId,
            ':name' => $name,
            ':type' => $type,
            ':content' => $content,
            ':ttl' => $ttl,
            ':prio' => $prio
        ]);

        // Pass the Postgres sequence name explicitly; MySQL/SQLite ignore it.
        return (int)$this->db->lastInsertId('zone_templ_records_id_seq');
    }

    /**
     * Update a zone template record
     *
     * @param int $id Record ID
     * @param string $name Record name
     * @param string $type Record type
     * @param string $content Record content
     * @param int $ttl TTL
     * @param int $prio Priority
     * @return bool True on success
     */
    public function updateRecord(int $id, string $name, string $type, string $content, int $ttl, int $prio): bool
    {
        $content = $this->dnsFormatter()->formatContent($type, $content);
        if ($type === 'SOA') {
            $content = ZoneTemplatePlaceholders::withSerialPlaceholder($content);
        }

        $stmt = $this->db->prepare("UPDATE zone_templ_records SET name = :name, type = :type, content = :content, ttl = :ttl, prio = :prio WHERE id = :id");
        $stmt->execute([
            ':name' => $name,
            ':type' => $type,
            ':content' => $content,
            ':ttl' => $ttl,
            ':prio' => $prio,
            ':id' => $id
        ]);

        return true;
    }

    /**
     * Delete a zone template record
     *
     * @param int $id Record ID
     * @return bool True on success
     */
    public function deleteRecord(int $id): bool
    {
        $stmt = $this->db->prepare("DELETE FROM zone_templ_records WHERE id = :id");
        $stmt->execute([':id' => $id]);

        return true;
    }

    /**
     * Unlink a zone from its template
     *
     * @param int $zoneId Zone ID
     * @return bool True on success
     */
    public function unlinkZoneFromTemplate(int $zoneId): bool
    {
        $stmt = $this->db->prepare("UPDATE zones SET zone_templ_id = 0 WHERE domain_id = ?");
        $stmt->bindValue(1, $zoneId, PDO::PARAM_INT);
        $stmt->execute();

        // Left behind, the sync rows keep counting the zone as out of date against the template (#1660)
        $stmt = $this->db->prepare("DELETE FROM zone_template_sync WHERE zone_id IN (SELECT id FROM zones WHERE domain_id = ?)");
        $stmt->bindValue(1, $zoneId, PDO::PARAM_INT);
        $stmt->execute();

        return true;
    }

    public function getTemplateIdForZone(int $zoneId): int
    {
        $stmt = $this->db->prepare("SELECT zone_templ_id FROM zones WHERE domain_id = :zone_id");
        $stmt->bindValue(':zone_id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetchColumn();

        // NULL (PostgreSQL) or false (no row found)
        if ($result === null || $result === false) {
            return 0;
        }

        return (int) $result;
    }

    public function assignTemplateToZone(int $zoneId, int $templateId): void
    {
        $stmt = $this->db->prepare("UPDATE zones SET zone_templ_id = :zone_templ_id WHERE domain_id = :zone_id");
        $stmt->bindValue(':zone_templ_id', $templateId, PDO::PARAM_INT);
        $stmt->bindValue(':zone_id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function listZoneRowIds(int $zoneId): array
    {
        $stmt = $this->db->prepare("SELECT id FROM zones WHERE domain_id = :zone_id");
        $stmt->bindValue(':zone_id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /**
     * Check if a zone template exists
     *
     * @param int $id Template ID
     * @return bool True if exists
     */
    public function zoneTemplateExists(int $id): bool
    {
        $stmt = $this->db->prepare("SELECT COUNT(id) FROM zone_templ WHERE id = :id");
        $stmt->execute([':id' => $id]);

        return (bool)$stmt->fetchColumn();
    }

    /**
     * Check if a zone template name already exists
     *
     * @param string $name Template name
     * @param int|null $excludeId Exclude this template ID from the check (for updates)
     * @return bool True if name exists
     */
    public function zoneTemplateNameExists(string $name, ?int $excludeId = null): bool
    {
        if ($excludeId !== null) {
            $stmt = $this->db->prepare("SELECT COUNT(id) FROM zone_templ WHERE name = :name AND id != :id");
            $stmt->execute([':name' => $name, ':id' => $excludeId]);
        } else {
            $stmt = $this->db->prepare("SELECT COUNT(id) FROM zone_templ WHERE name = :name");
            $stmt->execute([':name' => $name]);
        }

        return (bool)$stmt->fetchColumn();
    }

    /**
     * Find every template ID carrying the given name
     *
     * @param string $name Zone template name
     * @return int[] Matching template IDs
     */
    public function findTemplateIdsByName(string $name): array
    {
        $stmt = $this->db->prepare("SELECT id FROM zone_templ WHERE name = :name");
        $stmt->execute([':name' => $name]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Check if user is the owner of a zone template
     *
     * @param int $templateId Template ID
     * @param int $userId User ID
     * @return bool True if user is owner
     */
    public function isOwner(int $templateId, int $userId): bool
    {
        return $this->getOwner($templateId) == $userId;
    }

    /**
     * Get the owner ID of a zone template
     *
     * @param int $templateId Template ID
     * @return int|null Owner ID or null if not found
     */
    public function getOwner(int $templateId): ?int
    {
        $stmt = $this->db->prepare("SELECT owner FROM zone_templ WHERE id = :id");
        $stmt->execute([':id' => $templateId]);
        $result = $stmt->fetchColumn();

        return ($result !== false && $result !== null) ? (int)$result : null;
    }

    /**
     * Zone IDs of the zones linked to a template
     *
     * @param int $templateId Zone template ID
     * @param int|null $ownerId Only zones owned by this user, or null for all
     * @return array Zone IDs
     */
    public function listLinkedZoneIds(int $templateId, ?int $ownerId): array
    {
        [$query, $params] = $this->linkedZonesSelect($this->linkedZonesSource()['idColumn'] . ' AS domain_id', $templateId, $ownerId);
        $stmt = $this->db->prepare($query);
        $stmt->execute($params);

        return self::uniqueInts($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * A zone with several owners has one zones row per owner; the listings that
     * count or propagate to zones want each zone once.
     *
     * @param list<mixed> $ids
     * @return list<int>
     */
    private static function uniqueInts(array $ids): array
    {
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Keep the first row per zone id (the SQL and API listings both sort by name).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function uniqueByZoneId(array $rows): array
    {
        $seen = [];
        $unique = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $unique[] = $row;
        }
        return $unique;
    }

    /**
     * Both ids of every zone linked to a template
     *
     * @param int $templateId Zone template ID
     * @param int|null $ownerId Only zones owned by this user, or null for all
     * @return array<int, array{zone_id:int, domain_id:int}>
     */
    public function listLinkedZoneIdPairs(int $templateId, ?int $ownerId): array
    {
        [$query, $params] = $this->linkedZonesSelect('zones.id AS zone_id, ' . $this->linkedZonesSource()['idColumn'] . ' AS domain_id', $templateId, $ownerId);
        $stmt = $this->db->prepare($query);
        $stmt->execute($params);

        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = [
                'zone_id' => (int) $row['zone_id'],
                'domain_id' => (int) $row['domain_id'],
            ];
        }
        return $rows;
    }

    /**
     * The zones linked to a template with name, type, record count and owner details
     *
     * @param int $templateId Zone template ID
     * @param int|null $ownerId Only zones owned by this user, or null for all
     * @return array Zone rows ordered by name
     */
    public function listLinkedZones(int $templateId, ?int $ownerId): array
    {
        $source = $this->linkedZonesSource();
        $ownerColumns = 'zones.owner, zones.comment, u.username as owner_name, u.fullname as owner_fullname';
        $ownerJoin = ' LEFT JOIN users u ON zones.owner = u.id';

        if ($source['detailColumns'] !== null) {
            [$query, $params] = $this->linkedZonesSelect(
                "{$source['idColumn']} AS id, {$source['detailColumns']}, $ownerColumns",
                $templateId,
                $ownerId,
                $ownerJoin . $source['detailJoin'],
                $source['orderBy']
            );
            $stmt = $this->db->prepare($query);
            $stmt->execute($params);

            return self::uniqueByZoneId($stmt->fetchAll());
        }

        [$query, $params] = $this->linkedZonesSelect("{$source['idColumn']} AS domain_id, $ownerColumns", $templateId, $ownerId, $ownerJoin, $source['orderBy']);
        $stmt = $this->db->prepare($query);
        $stmt->execute($params);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $zoneId = (int)$row['domain_id'];
            $zoneData = $this->backendProvider->getZoneById($zoneId);
            $count = $this->backendProvider->countZoneRecords($zoneId);
            $result[] = [
                'id' => $zoneId,
                'name' => $zoneData['name'] ?? '',
                'type' => $zoneData['type'] ?? '',
                'count_records' => $count,
                'owner' => $row['owner'],
                'comment' => $row['comment'],
                'owner_name' => $row['owner_name'],
                'owner_fullname' => $row['owner_fullname'],
            ] + ($count === null ? ['count_unknown' => true] : []);
        }

        usort($result, fn($a, $b): int => strcasecmp($a['name'], $b['name']));
        return self::uniqueByZoneId($result);
    }

    /**
     * Name and type of the given zones
     *
     * @param int[] $zoneIds Zone IDs (non-empty)
     * @return array Rows with id, name, type ordered by name
     */
    public function getZonesByIds(array $zoneIds): array
    {
        // Any wired provider answers, SQL or API; the raw query below only serves
        // a repository built without one.
        if ($this->backendProvider !== null) {
            return $this->backendProvider->getZonesByIds($zoneIds);
        }

        $domains_table = $this->pdnsTable(PdnsTable::DOMAINS);

        $placeholders = str_repeat('?,', count($zoneIds) - 1) . '?';
        $stmt = $this->db->prepare("SELECT d.id, d.name, d.type
                                    FROM $domains_table d
                                    WHERE d.id IN ($placeholders)
                                    ORDER BY d.name");
        $stmt->execute($zoneIds);
        return $stmt->fetchAll();
    }

    /**
     * Transactions go through the port: on SQLite one can be open without PDO
     * knowing, and opening a second one on the same handle then fails.
     */
    private function transaction(): TransactionInterface
    {
        return $this->transactionPort ??= new PdoTransaction($this->db);
    }
}
