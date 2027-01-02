<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2027 Poweradmin Development Team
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

use Poweradmin\Infrastructure\Webhook\WebhookOutbox;
use Poweradmin\Infrastructure\Database\DeadlockRetry;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use Poweradmin\Domain\Port\TransactionInterface;
use PDO;
use Poweradmin\Domain\Model\ZoneDetail;
use Poweradmin\Domain\Model\ZoneStartingLetter;
use Poweradmin\Domain\Model\ZoneSummary;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneTemplateRepositoryInterface;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\DnsIdnService;
use Poweradmin\Domain\Service\Zone\ZoneAccountSyncService;
use Poweradmin\Domain\Database\DbCompat;
use Poweradmin\Domain\Database\ZoneHealthSql;
use Poweradmin\Domain\Database\TableNameService;
use Poweradmin\Domain\Database\PdnsTable;
use Poweradmin\Infrastructure\Database\SharedZoneIds;
use Poweradmin\Infrastructure\Database\SqlZoneNames;
use Poweradmin\Infrastructure\Utility\ReverseZoneSorting;
use Poweradmin\Domain\Enum\ReverseZoneFilter;
use Poweradmin\Domain\Enum\ZoneKind;
use Poweradmin\Domain\Enum\ZoneSoaHealth;
use Poweradmin\Infrastructure\Utility\SortHelper;

/**
 * SQL zone repository over the PowerDNS domains and records tables plus the zones and zones_groups ownership tables.
 */
class DbZoneRepository implements ZoneRepositoryInterface
{
    private object $db;
    private ?TransactionInterface $transactionPort = null;
    private string $db_type;
    private ReverseZoneSorting $reverseZoneSorting;
    private object $config;
    private TableNameService $tableNameService;
    private ?DnsBackendProviderInterface $backendProvider;
    private ?ZoneTemplateRepositoryInterface $zoneTemplateRepository = null;

    public function __construct($db, $config, ?DnsBackendProviderInterface $backendProvider = null, private readonly ?WebhookOutbox $outbox = null)
    {
        $this->db = $db;
        $this->config = $config;
        $this->db_type = $config->get('database', 'type');
        $this->reverseZoneSorting = new ReverseZoneSorting();
        $this->tableNameService = new TableNameService($config);
        $this->backendProvider = $backendProvider;
    }


    /**
     * Template names for the zone listing; built on first use since most listings never show them.
     */
    private function zoneTemplateRepository(): ZoneTemplateRepositoryInterface
    {
        return $this->zoneTemplateRepository ??= new DbZoneTemplateRepository($this->db, null, $this->backendProvider);
    }

    public function getDistinctStartingLetters(int $userId, bool $viewOthers): array
    {

        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $where = " WHERE $domains_table.name NOT LIKE '%.in-addr.arpa'"
            . " AND $domains_table.name NOT LIKE '%.ip6.arpa'";
        $join = '';

        if (!$viewOthers) {
            $join = " LEFT JOIN zones ON $domains_table.id = zones.domain_id";
            $where = " WHERE (zones.owner = :userId OR EXISTS (
                SELECT 1 FROM zones_groups zg
                INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                WHERE zg.domain_id = $domains_table.id AND ugm.user_id = :userId_group
            ))"
                . " AND $domains_table.name NOT LIKE '%.in-addr.arpa'"
                . " AND $domains_table.name NOT LIKE '%.ip6.arpa'";
        }

        // Punycode zones are listed under one IDN entry, so they do not register as "x".
        $query = "SELECT DISTINCT LOWER(" . DbCompat::substr($this->db_type) . "($domains_table.name, 1, 1)) AS letter"
            . " FROM $domains_table" . $join . $where
            . " AND $domains_table.name NOT LIKE 'xn--%' ORDER BY letter";

        $stmt = $this->db->prepare($query);

        if (!$viewOthers) {
            $stmt->bindValue(':userId', $userId, PDO::PARAM_INT);
            $stmt->bindValue(':userId_group', $userId, PDO::PARAM_INT);
        }

        $stmt->execute();

        $letters = array_values(array_unique(array_filter($stmt->fetchAll(PDO::FETCH_COLUMN, 0), function ($letter) {
            return ctype_alpha($letter) || is_numeric($letter);
        })));
        sort($letters, SORT_STRING);

        $idnStmt = $this->db->prepare("SELECT 1 FROM $domains_table" . $join . $where
            . " AND $domains_table.name LIKE 'xn--%' LIMIT 1");
        if (!$viewOthers) {
            $idnStmt->bindValue(':userId', $userId, PDO::PARAM_INT);
            $idnStmt->bindValue(':userId_group', $userId, PDO::PARAM_INT);
        }
        $idnStmt->execute();
        if ($idnStmt->fetchColumn()) {
            $letters[] = ZoneStartingLetter::IDN;
        }

        return $letters;
    }

    /**
     * Get reverse zones with efficient database-level filtering and pagination
     *
     * @param string $permType Permission type ('all', 'own')
     * @param int $userId User ID (used when permType is 'own')
     * @param string $reverseType Filter by reverse zone type ('all', 'ipv4', 'ipv6')
     * @param int $offset Pagination offset
     * @param int $limit Maximum number of records to return
     * @param string $sortBy Column to sort by
     * @param string $sortDirection Sort direction ('ASC' or 'DESC')
     * @param bool $countOnly If true, returns only the count of matching zones
     * @return array<string, ZoneSummary>|int Reverse zones keyed by name, or the count if countOnly is true
     */
    public function getReverseZones(
        string $permType,
        int $userId,
        string $reverseType = 'all',
        int $offset = 0,
        int $limit = 25,
        string $sortBy = 'name',
        string $sortDirection = 'ASC',
        bool $countOnly = false,
        bool $showSerial = false,
        bool $showTemplate = false,
        bool $includeHealth = true,
        bool $includeRecordCount = true
    ) {

        // Validate sort parameters
        $allowedSortColumns = $includeRecordCount
            ? ['name', 'owner', 'count_records', 'type', 'group']
            : ['name', 'owner', 'type', 'group'];
        // Hiding the Records column drops its sort key, but a session set while
        // the column was visible still asks for it - fall back instead of failing
        if (!$includeRecordCount && $sortBy === 'count_records') {
            $sortBy = 'name';
        }
        $sortBy = $this->tableNameService->validateOrderBy($sortBy, $allowedSortColumns);
        $sortDirection = $this->tableNameService->validateDirection($sortDirection);

        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $cryptokeys_table = $this->tableNameService->getTable(PdnsTable::CRYPTOKEYS);
        $domainmetadata_table = $this->tableNameService->getTable(PdnsTable::DOMAINMETADATA);

        // Determine what fields to select
        if ($countOnly) {
            // Use a subquery for accurate counting without GROUP BY complications
            $selectFields = "COUNT(*) as count";

            // Initialize params array for count query
            $params = [];

            // For count queries, use a simpler join structure
            $query = "SELECT $selectFields
                     FROM (
                         SELECT DISTINCT $domains_table.id
                         FROM $domains_table
                         LEFT JOIN zones ON $domains_table.id = zones.domain_id
                         WHERE 1=1";

            if ($permType == 'own') {
                $query .= " AND (zones.owner = :userId OR EXISTS (
                    SELECT 1 FROM zones_groups zg
                    INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                    INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                    WHERE zg.domain_id = $domains_table.id AND ugm.user_id = :userId_group
                ))";
                $params[':userId'] = $userId;
                $params[':userId_group'] = $userId;
            }

            // Built from the enum so an unknown filter cannot emit an empty AND ()
            $filter = ReverseZoneFilter::fromRequest($reverseType);
            $clauses = [];
            if ($filter->includesIpv4()) {
                $clauses[] = "$domains_table.name LIKE '%.in-addr.arpa'";
            }
            if ($filter->includesIpv6()) {
                $clauses[] = "$domains_table.name LIKE '%.ip6.arpa'";
            }
            $query .= " AND (" . implode(' OR ', $clauses) . ")";

            $query .= ") AS distinct_domains";

            // Execute count query
            $stmt = $this->db->prepare($query);
            foreach ($params as $param => $value) {
                $stmt->bindValue($param, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $stmt->execute();

            return (int)$stmt->fetchColumn();
        } else {
            $sortByGroup = $sortBy === 'group';

            // Correlated probes keep the row set at owners (x groups) instead of
            // multiplying it by records, keys and metadata as joins would
            $selectFields = "$domains_table.id,
                           $domains_table.name,
                           $domains_table.type,
                           " . ($includeRecordCount ? $this->recordCountSubquery($domains_table, $records_table) . " AS count_records," : "") . "
                           " . ($includeHealth ? ZoneHealthSql::soaHealthColumns($domains_table, $records_table) . "," : "") . "
                           users.username,
                           users.fullname,
                           " . $this->securedProbe($domains_table, $cryptokeys_table, $domainmetadata_table) . " AS secured,
                           zones.comment";
        }

        // Build the base query
        $query = "SELECT $selectFields
                 FROM $domains_table
                 LEFT JOIN zones ON $domains_table.id = zones.domain_id
                 LEFT JOIN users ON users.id = zones.owner"
                 . ($sortByGroup ? "
                 LEFT JOIN zones_groups ON zones_groups.domain_id = $domains_table.id
                 LEFT JOIN user_groups ON user_groups.id = zones_groups.group_id" : "")
                 . " WHERE 1=1";

        // Add permission filter
        $params = [];
        if ($permType == 'own') {
            $query .= " AND (zones.owner = :userId OR EXISTS (
                SELECT 1 FROM zones_groups zg
                INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                WHERE zg.domain_id = $domains_table.id AND ugm.user_id = :userId_group
            ))";
            $params[':userId'] = $userId;
            $params[':userId_group'] = $userId;
        }

        // Built from the enum so an unknown filter cannot emit an empty AND ()
        $filter = ReverseZoneFilter::fromRequest($reverseType);
        $clauses = [];
        if ($filter->includesIpv4()) {
            $clauses[] = "$domains_table.name LIKE '%.in-addr.arpa'";
        }
        if ($filter->includesIpv6()) {
            $clauses[] = "$domains_table.name LIKE '%.ip6.arpa'";
        }
        $query .= " AND (" . implode(' OR ', $clauses) . ")";

        // GROUP BY only needed for non-count queries -
        // count queries are already handled and returned above

        // Group by needed fields
        $query .= " GROUP BY $domains_table.name, $domains_table.id, $domains_table.type, users.username, users.fullname, zones.comment";

        // Add sorting
        if ($sortBy == 'owner') {
            $sortBy = 'users.username';
        } elseif ($sortBy == 'count_records') {
            // The select alias; MySQL, PostgreSQL and SQLite all accept it in ORDER BY
            $sortBy = 'count_records';
        } elseif ($sortBy == 'group') {
            $sortBy = "MIN(user_groups.name)";
        } else {
            $sortBy = "$domains_table.$sortBy";
        }

        // Get sorting method from configuration (natural by default)
        $sortType = $this->config->get('interface', 'reverse_zone_sort', 'natural');

        $query .= " ORDER BY " . ($sortBy == "$domains_table.name" ?
            $this->reverseZoneSorting->getSortOrder("$domains_table.name", $this->db_type, $sortDirection, $sortType) :
            "$sortBy $sortDirection");

        // Add limit and offset for pagination
        $query .= " LIMIT :limit OFFSET :offset";

        // Execute query
        $stmt = $this->db->prepare($query);

        // Bind non-pagination parameters
        foreach ($params as $param => $value) {
            $stmt->bindValue($param, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        // Explicitly bind pagination parameters as integers
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        // Process results
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $zones = [];

        foreach ($results as $row) {
            $name = $row['name'];
            if (!isset($zones[$name])) {
                $zones[$name] = [
                    'id' => $row['id'],
                    'name' => $name,
                    'utf8_name' => DnsIdnService::toUtf8($name),
                    'type' => $row['type'],
                    'count_records' => $row['count_records'] ?? 0,
                    ...ZoneSoaHealth::fromBackend([
                        'is_disabled' => !empty($row['is_disabled'] ?? null),
                        'is_missing_soa' => !empty($row['is_missing_soa'] ?? null),
                    ])->toZoneFields(),
                    'comment' => $row['comment'] ?? '',
                    'secured' => $row['secured'],
                    'owners' => [],
                    'full_names' => [],
                    'users' => []
                ];

                if ($showTemplate) {
                    $zones[$name]['template'] = $this->zoneTemplateRepository()->getTemplateNameForZone($row['id']);
                }
            }

            if ($row['username'] !== null) {
                $zones[$name]['owners'][] = $row['username'];
                $zones[$name]['full_names'][] = $row['fullname'] ?: '';
                $zones[$name]['users'][] = $row['username'];
            }
        }

        // Batch fetch serial numbers (optimization: N+1 -> 1 query)
        if ($showSerial && !empty($zones)) {
            $zoneIds = array_map(fn($zone) => $zone['id'], $zones);
            $recordRepository = new SqlRecordRepository($this->db, $this->config);
            $serials = $recordRepository->getSerialsByZoneIds($zoneIds);

            foreach ($zones as $name => &$zone) {
                $zone['serial'] = $serials[$zone['id']] ?? '';
            }
            unset($zone); // Break reference
        }

        return array_map(ZoneSummary::fromRow(...), $zones);
    }

    public function countZones(string $permType, ?int $userId, string $letterStart = 'all', string $zoneType = 'forward'): int
    {
        if ($permType !== 'own' && $permType !== 'all') {
            return 0;
        }

        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $tables = $domains_table;
        $conditions = [];
        $params = [];

        if ($permType === 'own') {
            if (!$userId) {
                return 0;
            }
            // Include zones accessible via direct ownership or group membership.
            $tables .= " LEFT JOIN zones ON zones.domain_id = $domains_table.id";
            $conditions[] = "(zones.owner = ? OR EXISTS (
                SELECT 1 FROM zones_groups zg
                INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                WHERE zg.domain_id = $domains_table.id AND ugm.user_id = ?
            ))";
            $params[] = (string)$userId;
            $params[] = (string)$userId;
        }

        if ($letterStart === ZoneStartingLetter::IDN) {
            $conditions[] = "$domains_table.name LIKE 'xn--%'";
        } elseif ($letterStart !== ZoneStartingLetter::ALL) {
            if ($letterStart === ZoneStartingLetter::DIGITS) {
                $conditions[] = DbCompat::substr($this->db_type) . "($domains_table.name,1,1) " . DbCompat::regexp($this->db_type) . " '[0-9]'";
            } else {
                // Exact first-character match, so a filter of `_` (e.g. _dmarc zones)
                // matches literally instead of LIKE `_%` treating `_` as a wildcard.
                $conditions[] = DbCompat::substr($this->db_type) . "($domains_table.name,1,1) = ?";
                $conditions[] = "$domains_table.name NOT LIKE 'xn--%'";
                $params[] = $letterStart;
            }
        }

        if ($zoneType === 'forward') {
            $conditions[] = "$domains_table.name NOT LIKE '%.in-addr.arpa'";
            $conditions[] = "$domains_table.name NOT LIKE '%.ip6.arpa'";
        } elseif ($zoneType === 'reverse') {
            $conditions[] = "($domains_table.name LIKE '%.in-addr.arpa' OR $domains_table.name LIKE '%.ip6.arpa')";
        }

        $whereClause = empty($conditions) ? '' : ' WHERE ' . implode(' AND ', $conditions);
        $query = "SELECT COUNT(DISTINCT $domains_table.id) AS count_zones FROM $tables" . $whereClause;

        if (empty($params)) {
            $result = $this->db->query($query)->fetch();
            return (int)($result['count_zones'] ?? 0);
        }

        $stmt = $this->db->prepare($query);
        if ($stmt === false) {
            return 0;
        }
        $stmt->execute($params);
        $result = $stmt->fetch();
        return (int)($result['count_zones'] ?? 0);
    }

    /**
     * Get all reverse zone counts in a single query (optimization)
     *
     * @param string $permType Permission type ('all', 'own')
     * @param int $userId User ID (used when permType is 'own')
     * @return array{count_all: int, count_ipv4: int, count_ipv6: int}
     */
    public function getReverseZoneCounts(string $permType, int $userId): array
    {

        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        // Base query with conditional aggregation for all three counts
        $query = "SELECT
                    COUNT(DISTINCT d.id) AS count_all,
                    COUNT(DISTINCT CASE WHEN d.name LIKE '%.in-addr.arpa' THEN d.id END) AS count_ipv4,
                    COUNT(DISTINCT CASE WHEN d.name LIKE '%.ip6.arpa' THEN d.id END) AS count_ipv6
                  FROM $domains_table d";

        // Join with zones table for permission filtering if needed
        if ($permType === 'own') {
            $query .= " LEFT JOIN zones z ON d.id = z.domain_id";
        }

        // Filter to reverse zones only
        $query .= " WHERE (d.name LIKE '%.in-addr.arpa' OR d.name LIKE '%.ip6.arpa')";

        if ($permType === 'own') {
            $query .= " AND (z.owner = :user_id OR EXISTS (
                SELECT 1 FROM zones_groups zg
                INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                WHERE zg.domain_id = d.id AND ugm.user_id = :user_id_group
            ))";
        }

        $stmt = $this->db->prepare($query);

        if ($permType === 'own') {
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $stmt->bindValue(':user_id_group', $userId, PDO::PARAM_INT);
        }

        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'count_all' => (int)($result['count_all'] ?? 0),
            'count_ipv4' => (int)($result['count_ipv4'] ?? 0),
            'count_ipv6' => (int)($result['count_ipv6'] ?? 0),
        ];
    }

    /**
     * Get a complete list of zones accessible by the current user
     *
     * @param int|null $userId Optional user ID to filter zones
     * @param bool $viewOthers Whether to view zones owned by other users
     * @param array $filters Optional filters for zones
     * @param int $offset Pagination offset
     * @param int $limit Maximum number of records to return
     * @return list<ZoneSummary> Zones ordered by name
     */
    public function listZones(?int $userId = null, bool $viewOthers = false, array $filters = [], int $offset = 0, int $limit = 100): array
    {

        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $cryptokeys_table = $this->tableNameService->getTable(PdnsTable::CRYPTOKEYS);
        $domainmetadata_table = $this->tableNameService->getTable(PdnsTable::DOMAINMETADATA);

        // Correlated probes keep the row set at one row per owner instead of
        // multiplying it by records, keys and metadata as joins would
        $query = "SELECT
                $domains_table.id,
                $domains_table.name,
                $domains_table.type,
                " . $this->recordCountSubquery($domains_table, $records_table) . " AS count_records,
                users.username,
                users.fullname,
                " . $this->securedProbe($domains_table, $cryptokeys_table, $domainmetadata_table) . " AS secured,
                zones.comment
            FROM $domains_table
            LEFT JOIN zones ON $domains_table.id = zones.domain_id
            LEFT JOIN users ON users.id = zones.owner
            WHERE 1=1";

        $params = [];

        // Filter by owner if requested (direct ownership or group membership)
        if ($userId !== null && !$viewOthers) {
            $query .= " AND (zones.owner = :userId OR EXISTS (
                SELECT 1 FROM zones_groups zg
                INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                WHERE zg.domain_id = $domains_table.id AND ugm.user_id = :userId_group
            ))";
            $params[':userId'] = $userId;
            $params[':userId_group'] = $userId;
        }

        // Apply additional filters
        if (isset($filters['type']) && in_array($filters['type'], ZoneKind::basicValues(), true)) {
            $query .= " AND $domains_table.type = :type";
            $params[':type'] = $filters['type'];
        }

        if (isset($filters['search']) && !empty($filters['search'])) {
            $query .= " AND $domains_table.name LIKE :search";
            $params[':search'] = '%' . $filters['search'] . '%';
        }

        // Group by required fields
        $query .= " GROUP BY $domains_table.name, $domains_table.id, $domains_table.type, users.username, users.fullname, zones.comment";

        // Add ordering
        $query .= " ORDER BY $domains_table.name ASC";

        // Add pagination
        $query .= " LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($query);

        // Bind non-pagination parameters
        foreach ($params as $param => $value) {
            $stmt->bindValue($param, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        // Explicitly bind pagination parameters as integers
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $zones = [];

        foreach ($results as $row) {
            $name = $row['name'];
            if (!isset($zones[$name])) {
                $zones[$name] = [
                    'id' => $row['id'],
                    'name' => $name,
                    'utf8_name' => DnsIdnService::toUtf8($name),
                    'type' => $row['type'],
                    'count_records' => $row['count_records'],
                    'comment' => $row['comment'] ?? '',
                    'secured' => $row['secured'],
                    'owners' => [],
                    'full_names' => [],
                    'users' => []
                ];
            }

            if ($row['username'] !== null) {
                $zones[$name]['owners'][] = $row['username'];
                $zones[$name]['full_names'][] = $row['fullname'] ?: '';
                $zones[$name]['users'][] = $row['username'];
            }
        }

        // Convert associative array to indexed array for consistent API response
        return array_values(array_map(ZoneSummary::fromRow(...), $zones));
    }

    public function getZone(int $zoneId): ?ZoneDetail
    {
        $zone = $this->getZoneById($zoneId);
        if ($zone === null) {
            return null;
        }

        return ZoneDetail::fromRow($zone, $this->getZoneOwners($zoneId));
    }

    /**
     * Find forward zones associated with reverse zones through PTR records
     *
     * Optimized 3-step approach instead of slow LIKE JOIN:
     * 1. Fetch all PTR records for reverse zones
     * 2. Extract domain suffixes from PTR content in PHP
     * 3. Look up forward zones with exact IN() match (uses indexes)
     *
     * @param array $reverseZoneIds Array of reverse zone IDs
     * @return array Array of PTR record matches with forward zone information
     */
    public function findForwardZonesByPtrRecords(array $reverseZoneIds): array
    {
        if (empty($reverseZoneIds)) {
            return [];
        }


        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        // Step 1: Fetch all PTR records for the reverse zones
        $placeholders = implode(',', array_fill(0, count($reverseZoneIds), '?'));
        $ptrQuery = "SELECT domain_id, content FROM $records_table
                     WHERE domain_id IN ($placeholders) AND type = 'PTR'";

        $stmt = $this->db->prepare($ptrQuery);
        $paramIndex = 1;
        foreach ($reverseZoneIds as $zoneId) {
            $stmt->bindValue($paramIndex, $zoneId, PDO::PARAM_INT);
            $paramIndex++;
        }
        $stmt->execute();
        $ptrRecords = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($ptrRecords)) {
            return [];
        }

        // Step 2: Extract all possible domain suffixes from PTR content
        $domainSuffixes = [];
        $ptrByContent = [];
        foreach ($ptrRecords as $ptr) {
            $content = rtrim($ptr['content'], '.');
            if (empty($content)) {
                continue;
            }

            $ptrByContent[$content][] = $ptr['domain_id'];

            // Generate all possible domain suffixes
            // e.g., "host.example.com" -> ["host.example.com", "example.com", "com"]
            $parts = explode('.', $content);
            for ($i = 0; $i < count($parts); $i++) {
                $suffix = implode('.', array_slice($parts, $i));
                if (!empty($suffix) && substr_count($suffix, '.') > 0) { // At least one dot (not a TLD)
                    $domainSuffixes[$suffix] = true;
                }
            }
        }

        if (empty($domainSuffixes)) {
            return [];
        }

        // Step 3: Look up forward zones with exact match (uses indexes)
        $suffixList = array_keys($domainSuffixes);
        $suffixPlaceholders = implode(',', array_fill(0, count($suffixList), '?'));

        $zoneQuery = "SELECT id, name FROM $domains_table
                      WHERE name IN ($suffixPlaceholders) AND name NOT LIKE '%.arpa'";

        $stmt = $this->db->prepare($zoneQuery);
        $paramIndex = 1;
        foreach ($suffixList as $suffix) {
            $stmt->bindValue($paramIndex, $suffix, PDO::PARAM_STR);
            $paramIndex++;
        }
        $stmt->execute();

        // Build lookup map of forward zones
        $forwardZones = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $forwardZones[$row['name']] = $row;
        }

        if (empty($forwardZones)) {
            return [];
        }

        // Build result by matching PTR content to forward zones
        $results = [];
        foreach ($ptrRecords as $ptr) {
            $content = rtrim($ptr['content'], '.');
            if (empty($content)) {
                continue;
            }

            // Find the longest matching forward zone for this PTR content
            $parts = explode('.', $content);
            for ($i = 0; $i < count($parts); $i++) {
                $suffix = implode('.', array_slice($parts, $i));
                if (isset($forwardZones[$suffix])) {
                    $results[] = [
                        'reverse_domain_id' => $ptr['domain_id'],
                        'forward_domain_id' => $forwardZones[$suffix]['id'],
                        'forward_domain_name' => $forwardZones[$suffix]['name'],
                        'ptr_content' => $ptr['content']
                    ];
                    break; // Use longest match only
                }
            }
        }

        return $results;
    }

    /**
     * Get zone comment by zone ID
     *
     * @param int $zoneId The zone ID
     * @return string|null The zone comment or null if not found
     */
    public function getZoneComment(int $zoneId): ?string
    {

        $query = "SELECT comment FROM zones WHERE domain_id = :id";
        $stmt = $this->db->prepare($query);
        $stmt->bindValue(':id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();

        $result = $stmt->fetchColumn();
        return $result ?: null;
    }

    public function createZoneShell(int $domainId, ?int $owner, int $templateId): int|string
    {
        // PowerDNS may hand out the id of a zone deleted outside Poweradmin, whose key scopes must not carry over
        SharedZoneIds::pointApiKeyScopesAtNoZone($this->db, $domainId);
        SharedZoneIds::detachZoneHistory($this->db, $domainId);
        // The same id also carries that zone's owners, group grants and template links
        foreach (['zones', 'zones_groups', 'records_zone_templ', 'records_zone_templ_api'] as $table) {
            $purge = $this->db->prepare("DELETE FROM $table WHERE domain_id = :domain_id");
            $purge->bindValue(':domain_id', $domainId, PDO::PARAM_INT);
            $purge->execute();
        }
        $stmt = $this->db->prepare("INSERT INTO zones (domain_id, owner, zone_templ_id) VALUES (:domain_id, :owner, :zone_template)");
        $stmt->bindValue(':domain_id', $domainId, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $owner, $owner !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':zone_template', $templateId, PDO::PARAM_INT);
        $stmt->execute();

        // Pass the Postgres sequence name explicitly; MySQL/SQLite ignore it.
        $rowId = $this->db->lastInsertId('zones_id_seq');
        $this->ensureNamed($domainId);

        return $rowId;
    }

    /** Keeps the zone findable by name should the database later move to the API backend. */
    private function ensureNamed(int $domainId): void
    {
        SqlZoneNames::ensureNamed($this->db, $this->tableNameService->getTable(PdnsTable::DOMAINS), $domainId);
    }

    public function deleteZoneShell(int $domainId): void
    {
        $stmt = $this->db->prepare("DELETE FROM zones WHERE domain_id = :did");
        $stmt->bindValue(':did', $domainId, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function saveZoneComment(int $zoneId, string $comment): void
    {
        if ($this->outbox?->subscribes('zone_comment_')) {
            $this->outbox->transaction(function () use ($zoneId, $comment): void {
                $this->saveZoneCommentRow($zoneId, $comment);
            });
            return;
        }
        $this->saveZoneCommentRow($zoneId, $comment);
    }

    private function saveZoneCommentRow(int $zoneId, string $comment): void
    {
        $subscribed = $this->outbox?->subscribes('zone_comment_edit');
        $before = $subscribed ? $this->getZoneComment($zoneId) : null;
        $query = "SELECT COUNT(*) FROM zones WHERE domain_id = :zone_id";
        $stmt = $this->db->prepare($query);
        $stmt->bindValue(':zone_id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();

        $count = $stmt->fetchColumn();

        if ($count > 0) {
            $query = "UPDATE zones SET comment = :comment WHERE domain_id = :zone_id";
        } else {
            $query = "INSERT INTO zones (domain_id, owner, comment, zone_templ_id) VALUES (:zone_id, NULL, :comment, 0)";
        }
        $stmt = $this->db->prepare($query);
        $stmt->bindValue(':zone_id', $zoneId, PDO::PARAM_INT);
        $stmt->bindValue(':comment', $comment, PDO::PARAM_STR);
        $stmt->execute();
        if ($count == 0) {
            $this->ensureNamed($zoneId);
        }
        if ($subscribed && $before !== $comment && $stmt->rowCount() > 0) {
            $this->outbox->enqueue('zone_comment_edit', ['comment' => $before], ['comment' => $comment], $zoneId);
        }
    }

    /**
     * Update zone comment
     *
     * @param int $zoneId The zone ID
     * @param string $comment The new comment
     * @return bool True if updated successfully
     */
    public function updateZoneComment(int $zoneId, string $comment): bool
    {
        if ($this->outbox?->subscribes('zone_comment_')) {
            return $this->outbox->transaction(fn() => $this->updateZoneCommentRow($zoneId, $comment));
        }
        return $this->updateZoneCommentRow($zoneId, $comment);
    }

    private function updateZoneCommentRow(int $zoneId, string $comment): bool
    {
        $subscribed = $this->outbox?->subscribes('zone_comment_edit');
        $before = $subscribed ? $this->getZoneComment($zoneId) : null;

        $query = "UPDATE zones SET comment = :comment WHERE domain_id = :id";
        $stmt = $this->db->prepare($query);
        $stmt->bindValue(':comment', $comment, PDO::PARAM_STR);
        $stmt->bindValue(':id', $zoneId, PDO::PARAM_INT);

        $written = $stmt->execute();
        if ($subscribed && $before !== $comment && $stmt->rowCount() > 0) {
            $this->outbox->enqueue('zone_comment_edit', ['comment' => $before], ['comment' => $comment], $zoneId);
        }
        return $written;
    }

    /**
     * Get users who own a zone
     *
     * @param int $zoneId The zone ID
     * @return array Array of user information
     */
    public function getZoneOwners(int $zoneId): array
    {

        $query = "SELECT u.id, u.username, u.fullname
                  FROM zones z
                  JOIN users u ON z.owner = u.id
                  WHERE z.domain_id = :id";
        $stmt = $this->db->prepare($query);
        $stmt->bindValue(':id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function zoneHasOwner(int $zoneId): bool
    {
        return (new DbZoneAccountOwnerRepository($this->db, $this->backendProvider?->allocatesZoneIdsLocally() ?? false))->hasOwner($zoneId);
    }

    public function lockZoneOwners(int $zoneId): void
    {
        $this->queueOwnershipWriters($zoneId);
        $stmt = $this->db->prepare("SELECT id FROM zones WHERE domain_id = :id" . DbCompat::rowLock($this->db_type));
        $stmt->bindValue(':id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();
        $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getOwnerIdsByZoneIds(array $zoneIds): array
    {
        if ($zoneIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($zoneIds), '?'));
        $stmt = $this->db->prepare("SELECT domain_id, owner FROM zones WHERE domain_id IN ($placeholders)");
        foreach (array_values($zoneIds) as $i => $zoneId) {
            $stmt->bindValue($i + 1, (int)$zoneId, PDO::PARAM_INT);
        }
        $stmt->execute();

        $owners = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $owners[(int)$row['domain_id']][] = (int)$row['owner'];
        }

        return $owners;
    }

    public function getOwnedZoneIds(int $userId): array
    {
        $stmt = $this->db->prepare(
            "SELECT DISTINCT z.domain_id AS zone_id FROM zones z WHERE z.owner = :uid
             UNION
             SELECT DISTINCT zg.domain_id AS zone_id
             FROM zones_groups zg
             INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
             INNER JOIN user_groups ugo ON ugo.id = zg.group_id
             WHERE ugm.user_id = :uid2"
        );
        $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':uid2', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Locks the zone's PowerDNS domains row, the one row every writer of the zone's ownership
     * queues on. It is a primary key lookup, so only that record is locked, and the locking
     * read leaves the MySQL snapshot unset: what the caller reads next includes whatever the
     * writer ahead of it committed. Locking the zones rows alone leaves two writers each
     * holding a gap the other must insert into, a deadlock on InnoDB. deleteZone() takes the
     * same lock first, so lock order is the same for every writer.
     *
     * @return bool False when the domains row does not exist, so there is nothing to own
     */
    private function queueOwnershipWriters(int $zoneId): bool
    {
        $domains = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $stmt = $this->db->prepare("SELECT id FROM $domains WHERE id = :id" . DbCompat::rowLock($this->db_type));
        $stmt->bindValue(':id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) !== [];
    }

    /**
     * Add owner to zone
     *
     * @param int $zoneId The zone ID
     * @param int $userId The user ID
     * @return bool True if added successfully
     */
    public function addOwnerToZone(int $zoneId, int $userId): bool
    {
        $transaction = $this->transaction();
        if ($transaction->inTransaction()) {
            return $this->insertOwnerRow($zoneId, $userId);
        }

        // A lost lock race rolls the whole transaction back, so it is replayed whole
        return DeadlockRetry::run(function () use ($transaction, $zoneId, $userId): bool {
            $transaction->begin();
            try {
                $added = $this->insertOwnerRow($zoneId, $userId);
                $transaction->commit();

                return $added;
            } catch (\Throwable $e) {
                if ($transaction->inTransaction()) {
                    $transaction->rollBack();
                }
                throw $e;
            }
        });
    }

    /**
     * Adds the owner row once the writers ahead have finished, so a concurrent request for the
     * same user cannot store a second row. A user who already owns the zone counts as added.
     */
    private function insertOwnerRow(int $zoneId, int $userId): bool
    {
        if (!$this->queueOwnershipWriters($zoneId)) {
            return false;
        }
        if ($this->isUserZoneOwner($zoneId, $userId)) {
            return true;
        }

        // Get the zone_templ_id from an existing zone record for this domain
        $getTemplateQuery = "SELECT zone_templ_id FROM zones WHERE domain_id = :domain_id LIMIT 1";
        $getStmt = $this->db->prepare($getTemplateQuery);
        $getStmt->bindValue(':domain_id', $zoneId, PDO::PARAM_INT);
        $getStmt->execute();
        $templateResult = $getStmt->fetch(PDO::FETCH_ASSOC);

        $zoneTemplId = $templateResult ? $templateResult['zone_templ_id'] : 0;

        // The check sits in the insert: its read is current even where the transaction's snapshot predates the owner row
        $query = "INSERT INTO zones (domain_id, owner, zone_templ_id)
                  SELECT :domain_id, :owner, :zone_templ_id
                  WHERE NOT EXISTS (SELECT 1 FROM zones WHERE domain_id = :existing_domain_id AND owner = :existing_owner)";
        $stmt = $this->db->prepare($query);
        $stmt->bindValue(':domain_id', $zoneId, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':zone_templ_id', $zoneTemplId, PDO::PARAM_INT);
        $stmt->bindValue(':existing_domain_id', $zoneId, PDO::PARAM_INT);
        $stmt->bindValue(':existing_owner', $userId, PDO::PARAM_INT);
        $stmt->execute();

        if ($stmt->rowCount() === 0) {
            // A concurrent request stored the owner first
            return true;
        }
        $this->ensureNamed($zoneId);
        $this->outbox?->enqueue('zone_owner_add', null, ['owner_id' => $userId], $zoneId);
        $this->syncZoneAccount($zoneId);
        return true;
    }

    /**
     * Remove owner from zone
     *
     * @param int $zoneId The zone ID
     * @param int $userId The user ID
     * @return bool True if removed successfully
     */
    public function removeOwnerFromZone(int $zoneId, int $userId): bool
    {

        $query = "DELETE FROM zones WHERE domain_id = :domain_id AND owner = :owner";
        $stmt = $this->db->prepare($query);
        $stmt->bindValue(':domain_id', $zoneId, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $userId, PDO::PARAM_INT);
        $stmt->execute();

        $removed = $stmt->rowCount() > 0;
        if ($removed) {
            // The removed row may have been the one carrying the zone name, or the last row
            SqlZoneNames::ensureNamedAfterOwnerRemoval($this->db, $this->tableNameService->getTable(PdnsTable::DOMAINS), $zoneId);
            $this->outbox?->enqueue('zone_owner_remove', ['owner_id' => $userId], null, $zoneId);
            $this->syncZoneAccount($zoneId);
        }
        return $removed;
    }

    public function isSharedZoneId(int $zoneId): bool
    {
        // SQL mode keys every zone by its unique domains.id
        return false;
    }

    public function handOverNamedZoneRow(int $zoneId, int $fromUserId, int $toUserId): ?bool
    {
        // SQL mode keeps the zone in the domains table, so an added owner is enough
        return null;
    }

    /**
     * Check if user is already an owner of the zone
     *
     * @param int $zoneId The zone ID
     * @param int $userId The user ID
     * @return bool True if user is already an owner
     */
    public function isUserZoneOwner(int $zoneId, int $userId): bool
    {

        $query = "SELECT COUNT(id) FROM zones WHERE owner = :user_id AND domain_id = :domain_id";
        $stmt = $this->db->prepare($query);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':domain_id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchColumn() > 0;
    }

    /**
     * Delete a zone by ID
     *
     * @param int $zoneId The zone ID
     * @return bool True if zone was deleted successfully
     */
    public function deleteZone(int $zoneId): bool
    {
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $domainmetadata_table = $this->tableNameService->getTable(PdnsTable::DOMAINMETADATA);
        $cryptokeys_table = $this->tableNameService->getTable(PdnsTable::CRYPTOKEYS);
        $comments_table = $this->tableNameService->getTable(PdnsTable::COMMENTS);

        // Wrap the dependent deletes in one transaction so a mid-sequence failure
        // rolls back instead of leaving a half-deleted zone.
        $ownsTransaction = !$this->transaction()->inTransaction();
        if ($ownsTransaction) {
            $this->transaction()->begin();
        }

        try {
            // First, so the lock order matches the owner writers' and they cannot deadlock with this delete
            $this->queueOwnershipWriters($zoneId);
            // A later zone can be given this id again (SQLite reuses the highest rowid), and a scope left on it would cover that zone
            SharedZoneIds::pointApiKeyScopesAtNoZone($this->db, $zoneId);
            SharedZoneIds::detachZoneHistory($this->db, $zoneId);
            $this->releaseCatalogMembers($zoneId);
            foreach (
                [
                    // Comment links are Poweradmin-native, so no cascade reaches them.
                    "DELETE FROM record_comment_links WHERE comment_id IN (SELECT id FROM $comments_table WHERE domain_id = :domain_id)",
                    "DELETE FROM $comments_table WHERE domain_id = :domain_id",
                    "DELETE FROM $records_table WHERE domain_id = :domain_id",
                    // Mapping tables cannot carry a foreign key: in API mode their domain_id
                    // is a canonical zone id, not a local domains.id. Delete them here.
                    "DELETE FROM records_zone_templ WHERE domain_id = :domain_id",
                    "DELETE FROM records_zone_templ_api WHERE domain_id = :domain_id",
                    "DELETE FROM zones_groups WHERE domain_id = :domain_id",
                    "DELETE FROM zones WHERE domain_id = :domain_id",
                    "DELETE FROM $domainmetadata_table WHERE domain_id = :domain_id",
                    "DELETE FROM $cryptokeys_table WHERE domain_id = :domain_id",
                    "DELETE FROM $domains_table WHERE id = :domain_id",
                ] as $query
            ) {
                $stmt = $this->db->prepare($query);
                $stmt->bindValue(':domain_id', $zoneId, PDO::PARAM_INT);
                $stmt->execute();
            }

            if ($ownsTransaction) {
                $this->transaction()->commit();
            }
            return true;
        } catch (\Throwable $e) {
            if (!$ownsTransaction) {
                throw $e;
            }
            if ($this->transaction()->inTransaction()) {
                $this->transaction()->rollBack();
            }
            return false;
        }
    }

    /**
     * Update zone metadata
     *
     * @param int $zoneId The zone ID
     * @param array $updates Array of field => value pairs to update
     * @return bool True if zone was updated successfully
     */
    public function updateZone(int $zoneId, array $updates): bool
    {
        // Renaming the zone would leave every records.name under the old name, so it is
        // refused here exactly as it already is in API backend mode. A name equal to the
        // current one is dropped so clients that PUT the whole zone object back still work.
        $nameWasNoOp = isset($updates['name']);
        if ($nameWasNoOp) {
            $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
            $stmt = $this->db->prepare("SELECT name FROM $domains_table WHERE id = :id");
            $stmt->bindValue(':id', $zoneId, PDO::PARAM_INT);
            $stmt->execute();
            $currentName = $stmt->fetchColumn();
            if ($currentName !== false && $updates['name'] !== $currentName) {
                throw new \InvalidArgumentException(
                    'Zone renaming is not supported. Delete the zone and recreate it under the new name.'
                );
            }
            unset($updates['name']);
        }

        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $allowedFields = ['type', 'master'];
        $setClause = [];
        $params = [':id' => $zoneId];

        foreach ($updates as $field => $value) {
            if (in_array($field, $allowedFields)) {
                $setClause[] = "$field = :$field";
                $params[":$field"] = $value;
            }
        }

        if (empty($setClause)) {
            return $nameWasNoOp;
        }

        // Read before the UPDATE, which changes the kind this depends on
        $producerName = isset($updates['type']) && strtoupper((string)$updates['type']) !== ZoneKind::PRODUCER->value
            ? $this->producerName($zoneId)
            : null;

        $query = "UPDATE $domains_table SET " . implode(', ', $setClause) . " WHERE id = :id";
        $stmt = $this->db->prepare($query);

        $updated = $stmt->execute($params);
        if ($updated && $producerName !== null) {
            $this->clearCatalogOf($producerName);
        }

        return $updated;
    }

    /**
     * Empties the catalog of every member when the zone is a producer, so a later zone
     * reusing the name does not publish them. Only runs for producers, which exist only
     * where the catalog column does.
     */
    private function releaseCatalogMembers(int $zoneId): void
    {
        $producerName = $this->producerName($zoneId);
        if ($producerName !== null) {
            $this->clearCatalogOf($producerName);
        }
    }

    private function producerName(int $zoneId): ?string
    {
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->prepare("SELECT name, type FROM $domains_table WHERE id = :id");
        $stmt->bindValue(':id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();
        $zone = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($zone) || strtoupper((string)$zone['type']) !== ZoneKind::PRODUCER->value) {
            return null;
        }

        return (string)$zone['name'];
    }

    private function clearCatalogOf(string $producerName): void
    {
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->prepare("UPDATE $domains_table SET catalog = '' WHERE LOWER(catalog) = :catalog");
        $stmt->bindValue(':catalog', DnsHelper::canonicalZoneName($producerName));
        $stmt->execute();
    }

    public function getZoneCount(): int
    {
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $query = "SELECT COUNT(*) FROM $domains_table";
        $stmt = $this->db->query($query);

        return (int)$stmt->fetchColumn();
    }

    /**
     * Get count of zones filtered by zone IDs (permission-aware)
     *
     * @param int[]|null $zoneIds Array of allowed zone IDs, or null for all zones
     * @return int Count of zones the user can access
     */
    public function getZoneCountFiltered(?array $zoneIds, ?int $userId = null, ?string $nameFilter = null, ?string $nameContains = null): int
    {

        // If empty array, user can't see any zones
        if ($zoneIds !== null && empty($zoneIds)) {
            return 0;
        }

        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        // Build the WHERE conditions: ownership (when a user is given) AND an explicit
        // zone-id allowlist (when provided). Both are optional and combine with AND.
        [$conditions, $params] = $this->buildZoneFilterConditions($zoneIds, $userId, $nameFilter, $nameContains);

        if ($conditions === []) {
            $query = "SELECT COUNT(*) FROM $domains_table d";
        } else {
            // The zones join is only needed when filtering by owner.
            $join = ($userId !== null) ? " LEFT JOIN zones z ON d.id = z.domain_id" : "";
            $query = "SELECT COUNT(DISTINCT d.id) FROM $domains_table d" . $join
                . " WHERE " . implode(' AND ', $conditions);
        }

        $stmt = $this->db->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        return (int)$stmt->fetchColumn();
    }

    /**
     * Build shared WHERE conditions for the permission-aware zone list/count queries.
     * Conditions reference `d` (domains) and, for ownership, `z` (zones).
     *
     * @param int[]|null $zoneIds Explicit zone-id allowlist, or null for no id restriction
     * @param int|null $userId Owner to filter by, or null for no ownership restriction
     * @param string|null $nameFilter Optional exact zone-name filter
     * @param string|null $nameContains Optional case-insensitive zone-name substring filter
     * @return array{0: string[], 1: array<string, mixed>} [conditions, bind params]
     */
    private function buildZoneFilterConditions(?array $zoneIds, ?int $userId, ?string $nameFilter, ?string $nameContains = null): array
    {
        $conditions = [];
        $params = [];

        if ($userId !== null) {
            // Include zones owned only via a group (no direct owner).
            $conditions[] = "(z.owner = :user_id OR EXISTS (
                          SELECT 1 FROM zones_groups zg
                          INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                          INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                          WHERE zg.domain_id = d.id AND ugm.user_id = :user_id_group
                      ))";
            $params[':user_id'] = $userId;
            $params[':user_id_group'] = $userId;
        }

        // Empty array is handled by callers (no results); here a non-empty list
        // restricts to exactly those zone IDs.
        if ($zoneIds !== null && $zoneIds !== []) {
            // Cast integer literals: one placeholder per id fails past the driver's bind limit
            $conditions[] = "d.id IN (" . implode(', ', array_unique(array_map('intval', $zoneIds))) . ")";
        }

        if ($nameFilter !== null && $nameFilter !== '') {
            // One scoped condition: a probe over the whole table would let another user's case twin decide
            $conditions[] = "LOWER(d.name) = :name_filter";
            $params[':name_filter'] = strtolower($nameFilter);
        }

        $nameContains = trim((string)$nameContains);
        if ($nameContains !== '') {
            // LOWER() on both sides because PostgreSQL LIKE is case-sensitive
            $conditions[] = "LOWER(d.name) LIKE LOWER(:name_contains) ESCAPE '!'";
            $params[':name_contains'] = '%' . DbCompat::escapeLike($nameContains) . '%';
        }

        return [$conditions, $params];
    }

    /**
     * ORDER BY for the zone list. The id tiebreaker keeps pages stable when sort
     * values repeat; no sort keeps the plain name order the list always had.
     *
     * @param list<array{field: string, desc: bool}> $sort
     */
    private function zoneListOrder(array $sort): string
    {
        return SortHelper::orderBy($sort, [
            'name' => fn(string $direction): string => SortHelper::getNaturalSortOrder('d', $this->db_type, $direction),
            'type' => 'd.type',
            'id' => 'd.id',
        ], 'd.id', 'd.name');
    }

    /**
     * Get all zones filtered by zone IDs (permission-aware)
     *
     * @param int[]|null $zoneIds Array of allowed zone IDs, or null for all zones
     * @param int|null $userId User ID for permission filtering (used when $zoneIds is array)
     * @param string|null $nameFilter Optional zone name filter (exact match)
     * @param int|null $offset Pagination offset
     * @param int|null $limit Pagination limit
     * @param string|null $nameContains Optional case-insensitive zone name substring filter
     * @param list<array{field: string, desc: bool}> $sort Sort keys (name, type or id); empty keeps the name order
     * @return array Array of zones the user can access
     */
    public function getAllZonesFiltered(?array $zoneIds, ?int $userId = null, ?string $nameFilter = null, ?int $offset = null, ?int $limit = null, ?string $nameContains = null, array $sort = []): array
    {

        // If empty array, user can't see any zones
        if ($zoneIds !== null && empty($zoneIds)) {
            return [];
        }

        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        // Ownership and explicit zone-id allowlist conditions (both optional).
        [$conditions, $params] = $this->buildZoneFilterConditions($zoneIds, $userId, $nameFilter, $nameContains);

        $query = "SELECT d.id, d.name, d.type, d.master,
                         COALESCE(MIN(z.owner), 0) as owner
                  FROM $domains_table d
                  LEFT JOIN zones z ON d.id = z.domain_id";

        if ($conditions !== []) {
            $query .= " WHERE " . implode(' AND ', $conditions);
        }

        // Add GROUP BY and ORDER BY
        // Group only by domain columns to avoid duplicates when zones have multiple owners
        $query .= " GROUP BY d.id, d.name, d.type, d.master
                    ORDER BY " . $this->zoneListOrder($sort);

        // Add pagination only if limit is specified
        if ($limit !== null && $limit > 0) {
            $query .= " LIMIT :limit OFFSET :offset";
        }

        $stmt = $this->db->prepare($query);

        // Bind parameters
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        // Bind pagination parameters if specified
        if ($limit !== null && $limit > 0) {
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset ?? 0, PDO::PARAM_INT);
        }

        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getZoneById(int $zoneId): ?array
    {

        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $cryptokeys_table = $this->tableNameService->getTable(PdnsTable::CRYPTOKEYS);
        $domainmetadata_table = $this->tableNameService->getTable(PdnsTable::DOMAINMETADATA);

        // Correlated probes instead of joins: the same record count rule as the zone
        // list (empty non-terminals excluded) and no fan-out on signed or shared zones.
        $query = "SELECT d.id, d.name, d.type, d.master, d.account,
                         COALESCE((SELECT MIN(z.owner) FROM zones z WHERE z.domain_id = d.id), 0) as owner,
                         COALESCE((SELECT MIN(z.comment) FROM zones z WHERE z.domain_id = d.id), '') as comment,
                         " . $this->recordCountSubquery('d', $records_table) . " as record_count,
                         " . $this->securedProbe('d', $cryptokeys_table, $domainmetadata_table) . " as secured
                  FROM $domains_table d
                  WHERE d.id = :id";

        $stmt = $this->db->prepare($query);
        $stmt->bindValue(':id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();

        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    /**
     * Correlated record count for the zone list, excluding the NULL-type ENT rows
     * PowerDNS keeps for empty non-terminals.
     */
    private function recordCountSubquery(string $domainsTable, string $recordsTable): string
    {
        return "(SELECT COUNT(*) FROM $recordsTable r WHERE r.domain_id = $domainsTable.id AND r.type IS NOT NULL)";
    }

    /**
     * 1 when the zone has an active cryptokey or is PRESIGNED, else 0.
     */
    private function securedProbe(string $domainsTable, string $cryptokeysTable, string $domainmetadataTable): string
    {
        return "CASE WHEN EXISTS (SELECT 1 FROM $cryptokeysTable c WHERE c.domain_id = $domainsTable.id AND c.active)"
            . " OR EXISTS (SELECT 1 FROM $domainmetadataTable m WHERE m.domain_id = $domainsTable.id AND m.kind = 'PRESIGNED')"
            . " THEN 1 ELSE 0 END";
    }

    private function syncZoneAccount(int $domainId): void
    {
        $owners = new DbZoneAccountOwnerRepository($this->db, $this->backendProvider?->allocatesZoneIdsLocally() ?? false);
        $accountSync = new ZoneAccountSyncService($owners, $this->config, $this->backendProvider);
        $accountSync->syncZoneAccount($domainId);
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
