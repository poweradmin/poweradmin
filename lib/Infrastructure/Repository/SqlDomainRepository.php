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
use Poweradmin\Domain\Model\Constants;
use Poweradmin\Domain\Model\ZoneStartingLetter;
use Poweradmin\Domain\Model\ZoneSummary;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneTemplateRepositoryInterface;
use Poweradmin\Domain\Utility\DnsIdnService;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Database\DbCompat;
use Poweradmin\Domain\Database\ZoneHealthSql;
use Poweradmin\Domain\Database\PdnsTable;
use Poweradmin\Domain\Database\TableNameService;
use Poweradmin\Infrastructure\Utility\SortHelper;
use Poweradmin\Domain\Enum\ZoneSoaHealth;

/**
 * Domain lookups on the domains table.
 */
final class SqlDomainRepository implements DomainRepositoryInterface
{
    private PDO $db;
    private ConfigurationInterface $config;
    private HostnameValidator $hostnameValidator;
    private TableNameService $tableNameService;
    private ?ZoneTemplateRepositoryInterface $zoneTemplateRepository = null;

    public function __construct(PDO $db, ConfigurationInterface $config)
    {
        $this->db = $db;
        $this->config = $config;
        $this->hostnameValidator = new HostnameValidator(HostnamePolicy::fromConfig($config));
        $this->tableNameService = new TableNameService($config);
    }

    /**
     * Template names for the zone listing; built on first use since most listings never show them.
     */
    private function zoneTemplateRepository(): ZoneTemplateRepositoryInterface
    {
        return $this->zoneTemplateRepository ??= new DbZoneTemplateRepository($this->db);
    }

    public function zoneIdExists(int $zid): bool
    {
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->prepare("SELECT 1 FROM $domains_table WHERE id = :id");
        $stmt->bindValue(':id', $zid, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchColumn() !== false;
    }

    public function getDomainNameById(int $id): ?string
    {
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->prepare("SELECT name FROM $domains_table WHERE id = :id");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetchColumn();
        return $result === false ? null : (string)$result;
    }

    public function getDomainIdByName(string $name): ?int
    {
        if (empty($name)) {
            return null;
        }

        return $this->findDomainIdByLowerName(strtolower($name));
    }

    /**
     * The indexed exact match goes first so a lowercase row wins; only a miss falls back to
     * LOWER(name), which finds a legacy mixed-case row but cannot use the name index.
     */
    private function findDomainIdByLowerName(string $lower): ?int
    {
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        foreach (['name', 'LOWER(name)'] as $column) {
            $stmt = $this->db->prepare("SELECT id FROM $domains_table WHERE $column = :name ORDER BY id");
            $stmt->execute([':name' => $lower]);
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                return (int)$id;
            }
        }

        return null;
    }

    public function getDomainType(int $id): string
    {
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->prepare("SELECT type FROM $domains_table WHERE id = :id");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        return ((string)$stmt->fetchColumn()) ?: 'NATIVE';
    }

    public function getDomainMaster(int $id): ?string
    {
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->prepare("SELECT master FROM $domains_table WHERE id = :id");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetchColumn();
        return $result ?: null;
    }

    public function domainExists(string $domain): bool
    {
        if (!$this->hostnameValidator->isValid($domain)) {
            return false;
        }

        return $this->findDomainIdByLowerName(strtolower($domain)) !== null;
    }

    /**
     * Joins and aggregate that rank a page of zones by owner, record count or group.
     * Returns null for column sorts, which the DISTINCT id query can order directly.
     *
     * @return array{joins: string, key: string}|null
     */
    private function pageSortKey(string $sqlSortBy, string $sortDirection, string $domainsTable, string $recordsTable): ?array
    {
        if (str_contains($sqlSortBy, 'users.username')) {
            return [
                'joins' => "LEFT JOIN zones page_zones ON page_zones.domain_id = $domainsTable.id
                            LEFT JOIN users page_users ON page_users.id = page_zones.owner",
                // A zone with several owners is listed under its first owner in the requested direction
                'key' => ($sortDirection === 'DESC' ? 'MAX' : 'MIN') . '(page_users.username)',
            ];
        }
        if (str_contains($sqlSortBy, 'COUNT(')) {
            return [
                'joins' => "LEFT JOIN $recordsTable page_records ON page_records.domain_id = $domainsTable.id AND page_records.type IS NOT NULL",
                'key' => 'COUNT(DISTINCT page_records.id)',
            ];
        }
        if (str_contains($sqlSortBy, 'user_groups.name')) {
            return [
                'joins' => "LEFT JOIN zones_groups page_groups ON page_groups.domain_id = $domainsTable.id
                            LEFT JOIN user_groups page_group_names ON page_group_names.id = page_groups.group_id",
                'key' => 'MIN(page_group_names.name)',
            ];
        }
        return null;
    }

    /**
     * SQL fragment restricting zones to a starting letter (see ZoneStartingLetter).
     */
    private function buildLetterCondition(string $domains_table, string $db_type, string $letterstart, array &$params): string
    {
        if ($letterstart === ZoneStartingLetter::ALL) {
            return '';
        }

        if ($letterstart === ZoneStartingLetter::IDN) {
            return " AND $domains_table.name LIKE 'xn--%' ";
        }

        if ($letterstart === ZoneStartingLetter::DIGITS) {
            return " AND " . DbCompat::substr($db_type) . "($domains_table.name,1,1) " . DbCompat::regexp($db_type) . " '[0-9]'";
        }

        $params[':letterstart'] = $letterstart;

        return " AND " . DbCompat::substr($db_type) . "($domains_table.name,1,1) = :letterstart"
            . " AND $domains_table.name NOT LIKE 'xn--%' ";
    }

    public function getZones(
        string $perm,
        int $userid = 0,
        string $letterstart = 'all',
        int $rowstart = 0,
        int $rowamount = Constants::DEFAULT_MAX_ROWS,
        string $sortby = 'name',
        string $sortDirection = 'ASC',
        bool $excludeReverse = false,
        ?bool $showSerial = null,
        ?bool $showTemplate = null,
        bool $includeHealth = true,
        bool $includeRecordCount = true
    ): array {
        $allowedSortColumns = $includeRecordCount
            ? ['name', 'type', 'count_records', 'owner', 'group']
            : ['name', 'type', 'owner', 'group'];
        // Hiding the Records column drops its sort key, but a session set while
        // the column was visible still asks for it - fall back instead of failing
        if (!$includeRecordCount && $sortby === 'count_records') {
            $sortby = 'name';
        }
        $sortby = $this->tableNameService->validateOrderBy($sortby, $allowedSortColumns);
        $sortDirection = $this->tableNameService->validateDirection($sortDirection);

        $db_type = $this->config->get('database', 'type');
        $pdnssec_use = $this->config->get('dnssec', 'enabled');
        $iface_zone_comments = $this->config->get('interface', 'show_zone_comments');
        $iface_zonelist_serial = $showSerial ?? $this->config->get('interface', 'display_serial_in_zone_list');
        $iface_zonelist_template = $showTemplate ?? $this->config->get('interface', 'display_template_in_zone_list');

        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $cryptokeys_table = $this->tableNameService->getTable(PdnsTable::CRYPTOKEYS);
        $domainmetadata_table = $this->tableNameService->getTable(PdnsTable::DOMAINMETADATA);

        $sql_add = '';
        if ($perm != "own" && $perm != "all") {
            return [];
        } else {
            $params = [];
            if ($perm == "own") {
                $sql_add = " AND (zones.owner = :userid OR EXISTS (
                    SELECT 1 FROM zones_groups zg
                    INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                    INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                    WHERE zg.domain_id = $domains_table.id AND ugm.user_id = :userid_group
                ))";
                $params[':userid'] = $userid;
                $params[':userid_group'] = $userid;
            }

            $letterCondition = $this->buildLetterCondition($domains_table, $db_type, $letterstart, $params);
            $sql_add .= $letterCondition;

            if ($excludeReverse) {
                $sql_add .= " AND $domains_table.name NOT LIKE '%.in-addr.arpa' AND $domains_table.name NOT LIKE '%.ip6.arpa'";
            }
        }

        if ($sortby == 'owner') {
            $sortby = 'users.username';
        } elseif ($sortby == 'count_records') {
            $sortby = "COUNT(DISTINCT $records_table.id)";
        } elseif ($sortby == 'group') {
            $sortby = "MIN(user_groups.name)";
        } else {
            $sortby = "$domains_table.$sortby";
        }

        $sql_sortby = $sortby == "$domains_table.name" ? SortHelper::getNaturalSortOrder($domains_table, $db_type, $sortDirection) : $sortby . " " . $sortDirection;
        if ($sortby == "$domains_table.type") {
            // Most zones share a type: the name tiebreak keeps LIMIT pages from overlapping
            $sql_sortby .= ", $domains_table.name " . $sortDirection;
        }

        if ($rowamount < Constants::DEFAULT_MAX_ROWS) {
            $originalSqlMode = DbCompat::handleSqlMode($this->db, $db_type);
            $pageSort = null;

            // The natural sort is an expression over name, so a driver that cannot
            // ORDER BY it under DISTINCT pages by the plain column instead.
            if (!DbCompat::distinctAllowsOrderByExpression($db_type) && $sortby == "$domains_table.name") {
                $id_query = "SELECT DISTINCT $domains_table.id, $domains_table.name
                            FROM $domains_table";

                if ($perm == "own") {
                    $id_query .= " LEFT JOIN zones ON $domains_table.id = zones.domain_id";
                }

                $id_query .= " WHERE 1=1";

                if ($perm == "own") {
                    $id_query .= " AND (zones.owner = :userid OR EXISTS (
                        SELECT 1 FROM zones_groups zg
                        INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                        INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                        WHERE zg.domain_id = $domains_table.id AND ugm.user_id = :userid_group
                    ))";
                    if (!isset($params[':userid_group'])) {
                        $params[':userid_group'] = $userid;
                    }
                }

                $id_query .= $letterCondition;

                if ($excludeReverse) {
                    $id_query .= " AND $domains_table.name NOT LIKE '%.in-addr.arpa' AND $domains_table.name NOT LIKE '%.ip6.arpa'";
                }

                $id_query .= " ORDER BY $domains_table.name " . $sortDirection;
                $id_query .= " LIMIT " . intval($rowamount) . " OFFSET " . intval($rowstart);
            } else {
                $pageSort = $this->pageSortKey($sql_sortby, $sortDirection, $domains_table, $records_table);

                if ($pageSort !== null) {
                    // Rank zones by the owner, record count or group itself before LIMIT, so every page is in global order
                    $id_query = "SELECT $domains_table.id, $domains_table.name, " . $pageSort['key'] . " AS page_rank
                                FROM $domains_table " . $pageSort['joins'];
                } else {
                    $select_columns = "$domains_table.id";
                    if (strpos($sql_sortby, "$domains_table.type") !== false) {
                        $select_columns .= ", $domains_table.type, $domains_table.name";
                    } elseif (strpos($sql_sortby, "$domains_table.name") !== false) {
                        $select_columns .= ", $domains_table.name";
                    }

                    $id_query = "SELECT DISTINCT $select_columns
                                FROM $domains_table";
                }

                if ($perm == "own") {
                    $id_query .= " LEFT JOIN zones ON $domains_table.id = zones.domain_id";
                }

                $id_query .= " WHERE 1=1";

                if ($perm == "own") {
                    $id_query .= " AND (zones.owner = :userid OR EXISTS (
                        SELECT 1 FROM zones_groups zg
                        INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                        INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                        WHERE zg.domain_id = $domains_table.id AND ugm.user_id = :userid_group
                    ))";
                    if (!isset($params[':userid_group'])) {
                        $params[':userid_group'] = $userid;
                    }
                }

                $id_query .= $letterCondition;

                if ($excludeReverse) {
                    $id_query .= " AND $domains_table.name NOT LIKE '%.in-addr.arpa' AND $domains_table.name NOT LIKE '%.ip6.arpa'";
                }

                if ($pageSort !== null) {
                    $id_query .= " GROUP BY $domains_table.id, $domains_table.name"
                        . " ORDER BY " . $pageSort['key'] . " " . $sortDirection . ", $domains_table.name";
                } else {
                    $id_query .= " ORDER BY " . $sql_sortby;
                }

                $id_query .= " LIMIT " . intval($rowamount) . " OFFSET " . intval($rowstart);
            }

            $sortByGroup = strpos($sql_sortby, 'user_groups.name') !== false;

            $needsRecordsJoin = $includeRecordCount || $includeHealth;

            // The listing follows the rank that picked the page, so ownerless rows cannot reorder it
            $pagedOrderBy = $pageSort !== null
                ? "MIN(limited_domains.page_rank) $sortDirection, $domains_table.name, users.username $sortDirection"
                : $sql_sortby;

            $query = "SELECT $domains_table.id,
                            $domains_table.name,
                            $domains_table.type,
                            " . ($includeRecordCount ? "COUNT(DISTINCT $records_table.id) AS count_records," : "") . "
                            " . ($includeHealth ? ZoneHealthSql::soaHealthColumns($domains_table, $records_table) . "," : "") . "
                            users.username,
                            users.fullname
                            " . ($pdnssec_use ? ", MAX(CASE WHEN $cryptokeys_table.id IS NOT NULL OR $domainmetadata_table.id IS NOT NULL THEN 1 ELSE 0 END) AS secured" : "") . "
                            " . ($iface_zone_comments ? ", zones.comment" : "") . "
                        FROM $domains_table
                        INNER JOIN (" . $id_query . ") AS limited_domains ON $domains_table.id = limited_domains.id
                        LEFT JOIN zones ON $domains_table.id=zones.domain_id
                        " . ($needsRecordsJoin ? "LEFT JOIN $records_table ON $records_table.domain_id=$domains_table.id AND $records_table.type IS NOT NULL" : "") . "
                        LEFT JOIN users ON users.id=zones.owner";

            if ($sortByGroup) {
                $query .= " LEFT JOIN zones_groups ON zones_groups.domain_id = $domains_table.id
                            LEFT JOIN user_groups ON user_groups.id = zones_groups.group_id";
            }

            if ($pdnssec_use) {
                $query .= " LEFT JOIN $cryptokeys_table ON $domains_table.id = $cryptokeys_table.domain_id AND $cryptokeys_table.active
                            LEFT JOIN $domainmetadata_table ON $domains_table.id = $domainmetadata_table.domain_id AND $domainmetadata_table.kind = 'PRESIGNED'";
            }

            $query .= " GROUP BY $domains_table.name, $domains_table.id, $domains_table.type, users.username, users.fullname
                        " . ($iface_zone_comments ? ", zones.comment" : "") . "
                        ORDER BY " . $pagedOrderBy;

            if (!empty($params)) {
                $stmt = $this->db->prepare($query);
                $stmt->execute($params);
                $result = $stmt;
            } else {
                $result = $this->db->query($query);
            }

            DbCompat::restoreSqlMode($this->db, $db_type, $originalSqlMode);
        } else {
            $originalSqlMode = DbCompat::handleSqlMode($this->db, $db_type);

            $sortByGroup = strpos($sql_sortby, 'user_groups.name') !== false;
            // The group, owner and DNSSEC joins repeat each record row, so DISTINCT keeps the count accurate
            $needsRecordsJoin = $includeRecordCount || $includeHealth;

            $query = "SELECT $domains_table.id,
                            $domains_table.name,
                            $domains_table.type,
                            " . ($includeRecordCount ? "COUNT(DISTINCT $records_table.id) AS count_records," : "") . "
                            " . ($includeHealth ? ZoneHealthSql::soaHealthColumns($domains_table, $records_table) . "," : "") . "
                            users.username,
                            users.fullname
                            " . ($pdnssec_use ? ", COUNT($cryptokeys_table.id) > 0 OR COUNT($domainmetadata_table.id) > 0 AS secured" : "") . "
                            " . ($iface_zone_comments ? ", zones.comment" : "") . "
                            FROM $domains_table
                            LEFT JOIN zones ON $domains_table.id=zones.domain_id
                            " . ($needsRecordsJoin ? "LEFT JOIN $records_table ON $records_table.domain_id=$domains_table.id AND $records_table.type IS NOT NULL" : "") . "
                            LEFT JOIN users ON users.id=zones.owner";

            if ($sortByGroup) {
                $query .= " LEFT JOIN zones_groups ON zones_groups.domain_id = $domains_table.id
                            LEFT JOIN user_groups ON user_groups.id = zones_groups.group_id";
            }

            if ($pdnssec_use) {
                $query .= " LEFT JOIN $cryptokeys_table ON $domains_table.id = $cryptokeys_table.domain_id AND $cryptokeys_table.active
                            LEFT JOIN $domainmetadata_table ON $domains_table.id = $domainmetadata_table.domain_id AND $domainmetadata_table.kind = 'PRESIGNED'";
            }

            $query .= " WHERE 1=1" . $sql_add . "
                        GROUP BY $domains_table.name, $domains_table.id, $domains_table.type, users.username, users.fullname
                        " . ($iface_zone_comments ? ", zones.comment" : "") . "
                        ORDER BY " . $sql_sortby;

            if (!empty($params)) {
                $stmt = $this->db->prepare($query);
                $stmt->execute($params);
                $result = $stmt;
            } else {
                $result = $this->db->query($query);
            }

            DbCompat::restoreSqlMode($this->db, $db_type, $originalSqlMode);
        }

        $ret = array();
        while ($r = $result->fetch()) {
            $domainName = $r["name"];
            $utf8Name = DnsIdnService::toUtf8($domainName);

            $ret[$domainName]["id"] = $r["id"];
            $ret[$domainName]["name"] = $domainName;
            $ret[$domainName]["utf8_name"] = $utf8Name;
            $ret[$domainName]["type"] = $r["type"];
            $ret[$domainName]["count_records"] = $r["count_records"] ?? 0;
            $ret[$domainName] = array_merge($ret[$domainName], ZoneSoaHealth::fromBackend([
                'is_disabled' => !empty($r["is_disabled"] ?? null),
                'is_missing_soa' => !empty($r["is_missing_soa"] ?? null),
            ])->toZoneFields());
            // A zone with several owners yields one row per owner and only one of them
            // carries the comment, so the first non-empty one wins
            if (empty($ret[$domainName]["comment"])) {
                $ret[$domainName]["comment"] = $r["comment"] ?? '';
            }

            if ($r["username"] !== null) {
                $ret[$domainName]["owners"][] = $r["username"];
                $ret[$domainName]["full_names"][] = $r["fullname"] ?: '';
                $ret[$domainName]["users"][] = $r["username"];
            } else {
                if (!isset($ret[$domainName]["owners"])) {
                    $ret[$domainName]["owners"] = [];
                }
                if (!isset($ret[$domainName]["full_names"])) {
                    $ret[$domainName]["full_names"] = [];
                }
                if (!isset($ret[$domainName]["users"])) {
                    $ret[$domainName]["users"] = [];
                }
            }

            if ($pdnssec_use) {
                $ret[$domainName]["secured"] = $r["secured"];
            }

            if ($iface_zonelist_serial) {
                $recordRepository = new SqlRecordRepository($this->db, $this->config);
                $ret[$domainName]["serial"] = $recordRepository->getSerialByZid($r["id"]);
            }

            if ($iface_zonelist_template) {
                $ret[$domainName]["template"] = $this->zoneTemplateRepository()->getTemplateNameForZone($r["id"]);
            }
        }

        return array_map(ZoneSummary::fromRow(...), $ret);
    }

    public function getZoneInfoFromId(int $zid): array
    {
        [$domains_table, $records_table] = $this->tableNameService->getTables(
            PdnsTable::DOMAINS,
            PdnsTable::RECORDS
        );

        $stmt = $this->db->prepare("SELECT $domains_table.type AS type,
                $domains_table.name AS name,
                $domains_table.master AS master_ip,
                count($records_table.domain_id) AS record_count
                FROM $domains_table LEFT OUTER JOIN $records_table ON $domains_table.id = $records_table.domain_id
                WHERE $domains_table.id = :zid
                GROUP BY $domains_table.id, $domains_table.type, $domains_table.name, $domains_table.master");
        $stmt->execute([':zid' => $zid]);
        $result = $stmt->fetch();
        if ($result === false) {
            return [];
        }
        return array(
            "id" => $zid,
            "name" => $result['name'],
            "type" => $result['type'],
            "master_ip" => $result['master_ip'],
            "record_count" => $result['record_count']
        );
    }

    public function getZoneInfoFromIds(array $zones): array
    {
        $zone_infos = array();
        foreach ($zones as $zone) {
            $zone_info = $this->getZoneInfoFromId($zone);
            $zone_infos[] = $zone_info;
        }
        return $zone_infos;
    }

    public function listZoneNames(): array
    {
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $rows = $this->db->query("SELECT id, name, type FROM $domains_table ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn(array $row): array => [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'type' => (string)$row['type'],
        ], $rows);
    }

    public function getBestMatchingZoneIdFromName(string $domain): int
    {
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->prepare("SELECT name, id FROM $domains_table
                   WHERE name like :pattern
                   ORDER BY length(name) DESC");
        $stmt->execute([':pattern' => '%.arpa']);

        $lowerDomain = strtolower($domain);
        while ($r = $stmt->fetch()) {
            // The reverse zone must equal the record name or be a suffix on a label
            // boundary; ORDER BY length DESC returns the most specific match first,
            // so "12.0.192.in-addr.arpa" is not mistaken for "2.0.192.in-addr.arpa".
            if (DnsHelper::isWithinZone($lowerDomain, $r["name"])) {
                return (int)$r["id"];
            }
        }
        return -1;
    }

    public function findZoneIdsByNames(array $names): array
    {
        if ($names === []) {
            return [];
        }
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $placeholders = implode(',', array_fill(0, count($names), '?'));

        // LOWER(name) so the match is case-insensitive on every backend; the
        // names are already lowercased.
        // Each name also matches its view variants ("name..view"), escaped like findZonesUnder()
        $variantPatterns = [];
        foreach ($names as $name) {
            if ($name !== '.') {
                $variantPatterns[] = str_replace(['=', '%', '_'], ['==', '=%', '=_'], $name) . '..%';
            }
        }
        $variantClauses = str_repeat(" OR LOWER(name) LIKE ? ESCAPE '='", count($variantPatterns));

        $stmt = $this->db->prepare("SELECT id AS id, name AS name FROM $domains_table WHERE LOWER(name) IN ($placeholders)$variantClauses");
        $stmt->execute([...$names, ...$variantPatterns]);

        $result = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $result[$row['name']] = (int)$row['id'];
        }

        return $result;
    }

    public function findZonesUnder(string $suffix): array
    {
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        // Escape LIKE wildcards with '=' (not backslash, which MySQL mangles in
        // string literals) so an underscore matches literally; escape '=' first.
        $escaped = str_replace(['=', '%', '_'], ['==', '=%', '=_'], $suffix);
        $pattern = '%.' . $escaped;
        $variantPattern = '%.' . $escaped . '..%';

        $stmt = $this->db->prepare(
            "SELECT id AS id, name AS name FROM $domains_table WHERE (LOWER(name) LIKE :pattern ESCAPE '=' OR LOWER(name) LIKE :variant ESCAPE '=') ORDER BY name"
        );
        $stmt->execute([':pattern' => $pattern, ':variant' => $variantPattern]);

        $result = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $result[] = ['id' => (int)$row['id'], 'name' => (string)$row['name']];
        }

        return $result;
    }
}
