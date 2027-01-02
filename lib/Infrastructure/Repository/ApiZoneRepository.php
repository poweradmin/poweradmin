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
use Poweradmin\Infrastructure\Database\BackendModeMarker;
use Poweradmin\Infrastructure\Database\DeadlockRetry;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use Poweradmin\Infrastructure\Database\SharedZoneIds;
use PDO;
use Poweradmin\Infrastructure\Service\ZoneSyncService;
use Poweradmin\Domain\Model\ZoneStartingLetter;
use Poweradmin\Domain\Model\ZoneDetail;
use Poweradmin\Domain\Model\ZoneSummary;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Port\SessionInterface;
use Poweradmin\Domain\Utility\DnsIdnService;
use Poweradmin\Domain\Service\Zone\ZoneAccountSyncService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Database\CanonicalZoneSql;
use Poweradmin\Domain\Database\DbCompat;
use Poweradmin\Domain\Database\TableNameService;
use Poweradmin\Domain\Enum\ReverseZoneFilter;
use Poweradmin\Domain\Enum\ZoneKind;
use Poweradmin\Domain\Enum\ZoneSoaHealth;
use Poweradmin\Infrastructure\Utility\SortHelper;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * API-backend zone repository; reads zone state through PowerDNS and ownership from zones and zones_groups.
 */
final readonly class ApiZoneRepository implements ZoneRepositoryInterface
{
    // Failing beats returning an empty set that reads as "this zone has none".

    private TableNameService $tableNameService;

    public function __construct(
        private PDO $db,
        private DnsBackendProviderInterface $backendProvider,
        private string $dbType,
        private ConfigurationInterface $config,
        private SessionInterface $session,
        private ?LoggerInterface $logger = null,
        private ?WebhookOutbox $outbox = null
    ) {
        $this->tableNameService = new TableNameService($config);
    }

    private function canonicalId(string $alias = ''): string
    {
        return CanonicalZoneSql::canonicalIdColumn($alias, $this->backendProvider->allocatesZoneIdsLocally());
    }

    /**
     * SQL keeping zones row $alias to the zones the user owns: their owned ids, and for
     * an id two zones share only the row they own directly (see SharedZoneIds).
     */
    private function ownedZonesCondition(string $alias, int $userId): string
    {
        $owned = $this->getOwnedZoneIds($userId);
        if ($owned === []) {
            return '1 = 0';
        }

        $canonicalId = $this->canonicalId($alias);
        $condition = "$canonicalId IN (" . implode(',', $owned) . ")";
        $shared = SharedZoneIds::sharedAmong($this->db, $owned);
        if ($shared !== []) {
            $condition .= " AND ($canonicalId NOT IN (" . implode(',', $shared) . ") OR $alias.owner = $userId)";
        }

        return "($condition)";
    }

    public function getDistinctStartingLetters(int $userId, bool $viewOthers): array
    {
        if (!$viewOthers) {
            $where = " WHERE " . $this->ownedZonesCondition('z', $userId) . "
            AND (z.zone_name NOT LIKE '%.in-addr.arpa' AND z.zone_name NOT LIKE '%.in-addr.arpa..%')
            AND (z.zone_name NOT LIKE '%.ip6.arpa' AND z.zone_name NOT LIKE '%.ip6.arpa..%')
            AND z.zone_name IS NOT NULL";
        } else {
            $where = " WHERE (z.zone_name NOT LIKE '%.in-addr.arpa' AND z.zone_name NOT LIKE '%.in-addr.arpa..%')
                         AND (z.zone_name NOT LIKE '%.ip6.arpa' AND z.zone_name NOT LIKE '%.ip6.arpa..%')
                         AND z.zone_name IS NOT NULL";
        }
        $unreachable = $this->unreachableSharedRowsCondition('z');
        $where .= $unreachable === null ? '' : " AND $unreachable";


        // Punycode zones are listed under one IDN entry, so they do not register as "x".
        $query = "SELECT DISTINCT LOWER(" . DbCompat::substr($this->dbType) . "(z.zone_name, 1, 1)) AS letter
                  FROM zones z" . $where . " AND z.zone_name NOT LIKE 'xn--%' ORDER BY letter";
        $stmt = $this->db->prepare($query);
        $stmt->execute();

        $letters = array_values(array_unique(array_filter($stmt->fetchAll(PDO::FETCH_COLUMN, 0), function ($letter) {
            return ctype_alpha($letter) || is_numeric($letter);
        })));
        sort($letters, SORT_STRING);

        $idnStmt = $this->db->prepare("SELECT 1 FROM zones z" . $where . " AND z.zone_name LIKE 'xn--%' LIMIT 1");
        $idnStmt->execute();
        if ($idnStmt->fetchColumn()) {
            $letters[] = ZoneStartingLetter::IDN;
        }

        return $letters;
    }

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
        $showSignedSerial = $this->config->get('interface', 'display_signed_serial_in_zone_list', false);
        // DNSSEC state costs a per-zone lookup on the PowerDNS side, so only ask
        // for it when a column actually renders it
        $needsDnssec = (bool)$this->config->get('dnssec', 'enabled', false) || $showSignedSerial;

        // Sync local zones table with PowerDNS API before listing so reverse
        // zones are visible on a fresh install without the user having to open
        // the Forward Zones page first. Throttled to once per 5 minutes. Reads
        // the same zone-list variant as the stats call below so both share one
        // response.
        (new ZoneSyncService($this->db, $this->backendProvider, $this->session, 300, $this->logger, accountOwners: AccountOwnerLookup::forConfig($this->db, $this->config)))->syncIfStale($needsDnssec);

        // Build base query from local zones table
        if ($countOnly) {
            $query = "SELECT COUNT(*) as count FROM (
                SELECT DISTINCT z.id FROM zones z
                WHERE z.zone_name IS NOT NULL";

            if ($permType == 'own') {
                $query .= " AND " . $this->ownedZonesCondition('z', $userId);
            }

            // Built from the enum so an unknown filter cannot emit an empty AND ()
            $query .= ($unreachable = $this->unreachableSharedRowsCondition('z')) === null ? '' : " AND $unreachable";
            $query .= " AND (" . $this->reverseZoneClause($reverseType) . ")) AS distinct_zones";

            $stmt = $this->db->prepare($query);
            $stmt->execute();
            return (int)$stmt->fetchColumn();
        }

        // Owners are filled in by enrichZonesWithOwnership() so every assigned user
        // appears in the list, not just the primary owner.
        // Listed under the canonical id, the identifier the rest of the application
        // (links, ownership, zones_groups) uses; the row id only serves the template lookup
        $query = "SELECT z.id, " . $this->canonicalId('z') . " AS canonical_id,
                         z.zone_name as name, z.zone_type as type, z.comment
                  FROM zones z
                  LEFT JOIN users u ON z.owner = u.id
                  WHERE z.zone_name IS NOT NULL";

        if ($permType == 'own') {
            $query .= " AND " . $this->ownedZonesCondition('z', $userId);
        }

        // Built from the enum so an unknown filter cannot emit an empty AND ()
        $query .= ($unreachable = $this->unreachableSharedRowsCondition('z')) === null ? '' : " AND $unreachable";
        $query .= " AND (" . $this->reverseZoneClause($reverseType) . ")";

        // Sorting. The Type column is offered as sortable, so it needs its own
        // arm - without one it fell to the default and quietly sorted by name.
        $sortCol = match ($sortBy) {
            'owner' => 'u.username',
            'type' => 'z.zone_type',
            default => "z.zone_name",
        };
        $sortDirection = $this->tableNameService->validateDirection($sortDirection);
        $query .= " ORDER BY $sortCol $sortDirection";
        $query .= " LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($query);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $zoneStats = $this->backendProvider->getZoneStats($needsDnssec);
        $zones = [];
        foreach ($results as $row) {
            $name = (string)$row['name'];
            if (!isset($zones[$name])) {
                $apiName = $name . '.';
                $stats = $zoneStats[$apiName] ?? [];
                $kind = $row['type'] ?? 'NATIVE';
                // Health first: below PowerDNS 5.0 it downloads the zone, which the count then reuses.
                // The count is null when it would need a download; skipped when nothing renders it.
                $soaHealth = $includeHealth
                    ? $this->backendProvider->getZoneSoaHealth($name, $kind)
                    : null;
                $countRecords = $includeRecordCount ? $this->backendProvider->countZoneRecords((int)$row['canonical_id']) : 0;

                $zones[$name] = [
                    'id' => (int)$row['canonical_id'],
                    'name' => $name,
                    'utf8_name' => DnsIdnService::toUtf8($name),
                    'type' => $kind,
                    'count_records' => $countRecords,
                    // A failed lookup is UNKNOWN, not healthy; ?? false used to
                    // render an outage as a green badge.
                    ...ZoneSoaHealth::fromBackend($soaHealth)->toZoneFields(),
                    'comment' => $row['comment'] ?? '',
                    'secured' => $stats['dnssec'] ?? false,
                    'owners' => [],
                    'full_names' => [],
                    'users' => []
                ];
                if ($showSerial) {
                    $serial = (int)($stats['serial'] ?? 0);
                    $zones[$name]['serial'] = $serial > 0 ? (string)$serial : '';
                }
                if ($showSignedSerial) {
                    // Unsigned zones serve the plain serial, so the column stays blank for them
                    $signedSerial = $zones[$name]['secured'] ? ($stats['edited_serial'] ?? null) : null;
                    $zones[$name]['signed_serial'] = $signedSerial > 0 ? (string)$signedSerial : '';
                }
                if ($showTemplate) {
                    $zones[$name]['template'] = $this->resolveTemplateName((int)$row['id']);
                }

                // Pending-NOTIFY state, only meaningful for zones that notify, have
                // a published serial, and run on a server that reports notified_serial
                if (ZoneType::notifies($kind)) {
                    $notifiedSerial = $stats['notified_serial'] ?? null;
                    $currentSerial = (int)($stats['serial'] ?? 0);
                    if ($notifiedSerial !== null && $currentSerial > 0) {
                        $zones[$name]['notified_serial'] = $notifiedSerial;
                        $zones[$name]['notify_pending'] = $currentSerial !== $notifiedSerial;
                    }
                }
            }
        }

        $zones = $this->enrichZonesWithOwnership($zones, true);

        return array_map(ZoneSummary::fromRow(...), $zones);
    }

    /**
     * Look up the template name applied to the canonical zones row identified
     * by $zoneId. Returns an empty string when the zone has no template.
     */
    private function resolveTemplateName(int $zoneId): string
    {
        $stmt = $this->db->prepare(
            "SELECT zt.name
             FROM zones z
             JOIN zone_templ zt ON zt.id = z.zone_templ_id
             WHERE z.id = :zone_id AND z.zone_name IS NOT NULL"
        );
        $stmt->bindValue(':zone_id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetchColumn();
        return $result !== false ? (string)$result : '';
    }

    /**
     * Locate the canonical row for the requested zone, even when a different
     * zone happens to share the same identifier value. Returns null when no
     * zone matches.
     */
    /**
     * The canonical zone id: what API mode hands to callers, and the value extra
     * ownership rows and zones_groups are keyed by. Not the canonical row's own id.
     */
    private static function canonicalIdOf(array $canonical): int
    {
        return (int)($canonical['domain_id'] ?: $canonical['id']);
    }

    private function resolveCanonicalRow(int $zoneId): ?array
    {
        $stmt = $this->db->prepare(CanonicalZoneSql::selectByZoneId(
            'id, domain_id, zone_name, zone_type, zone_master, comment, owner, zone_templ_id'
        ));
        CanonicalZoneSql::bindZoneId($stmt, $zoneId);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * The identifier the rest of the application uses for a resolved row, matching what
     * ApiDnsBackendProvider::getZones() emits. Handing this to the backend provider makes
     * its own resolution land on the row this repository already picked.
     */
    private static function externalZoneId(array $canonical): int
    {
        return (int)($canonical['domain_id'] ?: $canonical['id']);
    }

    /**
     * Fill in every assigned user as an owner for each zone, including
     * additional users beyond the primary owner.
     *
     * @param bool $canonicalIds Whether $zones carry canonical ids rather than zones.id
     */
    private function enrichZonesWithOwnership(array $zones, bool $canonicalIds = false): array
    {
        if (empty($zones)) {
            return $zones;
        }

        $zoneIds = array_values(array_unique(array_map(fn($z) => (int)$z['id'], $zones)));
        $placeholders = implode(',', array_fill(0, count($zoneIds), '?'));

        $stmt = $this->db->prepare(
            "SELECT z.id, z.domain_id, z.zone_name, u.username, u.fullname
             FROM zones z
             LEFT JOIN users u ON z.owner = u.id
             WHERE z.id IN ($placeholders) OR z.domain_id IN ($placeholders)"
        );
        $params = array_merge($zoneIds, $zoneIds);
        foreach ($params as $i => $value) {
            $stmt->bindValue($i + 1, $value, PDO::PARAM_INT);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $shared = SharedZoneIds::sharedAmong($this->db, array_map(self::canonicalIdOf(...), $rows));
        $resolvedRows = [];
        foreach ($shared as $sharedId) {
            $resolvedRows[$sharedId] = (int)($this->resolveCanonicalRow($sharedId)['id'] ?? 0);
        }

        $ownership = [];
        foreach ($rows as $row) {
            $canonicalId = self::canonicalIdOf($row);
            // For a shared id only the resolved zone's own row names an owner (see SharedZoneIds)
            if (isset($resolvedRows[$canonicalId]) && ($row['zone_name'] === null || ($canonicalIds && (int)$row['id'] !== $resolvedRows[$canonicalId]))) {
                continue;
            }
            // Extra ownership rows (no zone_name) always point at the canonical id
            $key = $row['zone_name'] !== null && !$canonicalIds ? (int)$row['id'] : $canonicalId;
            if (!isset($ownership[$key])) {
                $ownership[$key] = ['owners' => [], 'full_names' => []];
            }
            if ($row['username'] !== null) {
                $ownership[$key]['owners'][] = $row['username'];
                $ownership[$key]['full_names'][] = $row['fullname'] ?: '';
            }
        }

        foreach ($zones as &$zone) {
            $key = (int)$zone['id'];
            if (isset($ownership[$key])) {
                $zone['owners'] = $ownership[$key]['owners'];
                $zone['full_names'] = $ownership[$key]['full_names'];
                $zone['users'] = $ownership[$key]['owners'];
            }
        }
        unset($zone);

        return $zones;
    }

    public function countZones(string $permType, ?int $userId, string $letterStart = 'all', string $zoneType = 'forward'): int
    {
        if ($permType !== 'own' && $permType !== 'all') {
            return 0;
        }

        // Only names and ids are counted, so skip the DNSSEC lookup
        $zones = $this->backendProvider->getZones(false);

        if ($permType === 'own') {
            if (!$userId) {
                return 0;
            }
            $ownedIds = $this->getOwnedZoneIds($userId);
            $zones = array_filter($zones, fn($z) => in_array((int)($z['id'] ?? 0), $ownedIds, true));
        }

        // As in the lists: a shared id counts only the zone it opens (see SharedZoneIds)
        $openedNames = SharedZoneIds::openedNames($this->db);
        if ($openedNames !== []) {
            $zones = array_filter($zones, fn(array $zone): bool => SharedZoneIds::isOpenedZone($openedNames, $zone));
        }

        if ($letterStart !== ZoneStartingLetter::ALL) {
            $zones = array_filter($zones, fn($z) => ZoneStartingLetter::matches(rtrim($z['name'] ?? '', '.'), $letterStart));
        }

        if ($zoneType === 'forward') {
            $zones = array_filter($zones, fn($z) => !DnsHelper::isReverseZoneName($z['name'] ?? ''));
        } elseif ($zoneType === 'reverse') {
            $zones = array_filter($zones, fn($z) => DnsHelper::isReverseZoneName($z['name'] ?? ''));
        }

        return count($zones);
    }

    public function getReverseZoneCounts(string $permType, int $userId): array
    {
        $query = "SELECT
                    COUNT(DISTINCT z.id) AS count_all,
                    COUNT(DISTINCT CASE WHEN (z.zone_name LIKE '%.in-addr.arpa' OR z.zone_name LIKE '%.in-addr.arpa..%') THEN z.id END) AS count_ipv4,
                    COUNT(DISTINCT CASE WHEN (z.zone_name LIKE '%.ip6.arpa' OR z.zone_name LIKE '%.ip6.arpa..%') THEN z.id END) AS count_ipv6
                  FROM zones z";
        $query .= " WHERE z.zone_name IS NOT NULL AND ((z.zone_name LIKE '%.in-addr.arpa' OR z.zone_name LIKE '%.in-addr.arpa..%') OR (z.zone_name LIKE '%.ip6.arpa' OR z.zone_name LIKE '%.ip6.arpa..%'))";
        $query .= ($unreachable = $this->unreachableSharedRowsCondition('z')) === null ? '' : " AND $unreachable";
        if ($permType === 'own') {
            $query .= " AND " . $this->ownedZonesCondition('z', $userId);
        }
        $stmt = $this->db->prepare($query);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return [
            'count_all' => (int)($result['count_all'] ?? 0),
            'count_ipv4' => (int)($result['count_ipv4'] ?? 0),
            'count_ipv6' => (int)($result['count_ipv6'] ?? 0),
        ];
    }

    public function listZones(?int $userId = null, bool $viewOthers = false, array $filters = [], int $offset = 0, int $limit = 100): array
    {
        // Owners are filled in by enrichZonesWithOwnership() so every assigned user
        // appears in the list, not just the primary owner.
        $query = "SELECT z.id, " . $this->canonicalId('z') . " AS canonical_id,
                         z.zone_name as name, z.zone_type as type, z.comment
                  FROM zones z
                  LEFT JOIN users u ON z.owner = u.id
                  WHERE z.zone_name IS NOT NULL";
        $params = [];
        if ($userId !== null && !$viewOthers) {
            $query .= " AND " . $this->ownedZonesCondition('z', $userId);
        }
        $query .= ($unreachable = $this->unreachableSharedRowsCondition('z')) === null ? '' : " AND $unreachable";
        if (isset($filters['type']) && in_array($filters['type'], ZoneKind::basicValues(), true)) {
            $query .= " AND z.zone_type = :type";
            $params[':type'] = $filters['type'];
        }
        if (isset($filters['search']) && !empty($filters['search'])) {
            $query .= " AND z.zone_name LIKE :search";
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        $query .= " ORDER BY z.zone_name ASC LIMIT :limit OFFSET :offset";
        $stmt = $this->db->prepare($query);
        foreach ($params as $param => $value) {
            $stmt->bindValue($param, $value, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $zoneStats = $this->backendProvider->getZoneStats();
        $zones = [];
        foreach ($results as $row) {
            $name = (string)$row['name'];
            if (!isset($zones[$name])) {
                $apiName = $name . '.';
                $stats = $zoneStats[$apiName] ?? [];
                $zones[$name] = [
                    'id' => (int)$row['canonical_id'],
                    'canonical_id' => (int)$row['canonical_id'],
                    'name' => $name,
                    'utf8_name' => DnsIdnService::toUtf8($name),
                    'type' => $row['type'],
                    // Null when counting would mean downloading the zone; the query above is paged
                    'count_records' => $this->backendProvider->countZoneRecords((int)$row['canonical_id']),
                    'comment' => $row['comment'] ?? '',
                    'secured' => $stats['dnssec'] ?? false,
                    'owners' => [],
                    'full_names' => [],
                    'users' => []
                ];
            }
        }

        $zones = $this->enrichZonesWithOwnership($zones, true);

        return array_values(array_map(ZoneSummary::fromRow(...), $zones));
    }

    public function getZone(int $zoneId): ?ZoneDetail
    {
        $canonical = $this->resolveCanonicalRow($zoneId);
        if ($canonical === null) {
            return null;
        }
        $zoneInfo = $this->backendProvider->getZoneById($zoneId);

        return ZoneDetail::fromRow(
            $this->coreRow($canonical, $zoneId) + [
                'comment' => $canonical['comment'] ?? '',
                'secured' => $zoneInfo['dnssec'] ?? false,
            ],
            $this->getZoneOwners($zoneId)
        );
    }

    public function findForwardZonesByPtrRecords(array $reverseZoneIds): array
    {
        // Fetch PTR records from API for each reverse zone
        $ptrRecords = [];
        foreach ($reverseZoneIds as $zoneId) {
            $records = $this->backendProvider->getRecordsByZoneId($zoneId, 'PTR');
            foreach ($records as $record) {
                $ptrRecords[] = [
                    'domain_id' => $zoneId,
                    'content' => $record['content'] ?? ''
                ];
            }
        }
        if (empty($ptrRecords)) {
            return [];
        }
        // Extract domain suffixes from PTR content
        $domainSuffixes = [];
        foreach ($ptrRecords as $ptr) {
            $content = rtrim($ptr['content'], '.');
            if (empty($content)) {
                continue;
            }
            $parts = explode('.', $content);
            for ($i = 0; $i < count($parts); $i++) {
                $suffix = implode('.', array_slice($parts, $i));
                if (!empty($suffix) && substr_count($suffix, '.') > 0) {
                    $domainSuffixes[$suffix] = true;
                }
            }
        }
        if (empty($domainSuffixes)) {
            return [];
        }
        // Look up forward zones in local zones table
        $suffixList = array_keys($domainSuffixes);
        $placeholders = implode(',', array_fill(0, count($suffixList), '?'));
        $query = "SELECT " . $this->canonicalId('z') . " AS id, z.zone_name as name FROM zones z WHERE z.zone_name IN ($placeholders) AND z.zone_name NOT LIKE '%.arpa'";
        $query .= ($unreachable = $this->unreachableSharedRowsCondition('z')) === null ? '' : " AND $unreachable";
        $stmt = $this->db->prepare($query);
        $paramIndex = 1;
        foreach ($suffixList as $suffix) {
            $stmt->bindValue($paramIndex, $suffix, PDO::PARAM_STR);
            $paramIndex++;
        }
        $stmt->execute();
        $forwardZones = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $forwardZones[$row['name']] = $row;
        }
        if (empty($forwardZones)) {
            return [];
        }
        // Match PTR content to forward zones
        $results = [];
        foreach ($ptrRecords as $ptr) {
            $content = rtrim($ptr['content'], '.');
            if (empty($content)) {
                continue;
            }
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
                    break;
                }
            }
        }
        return $results;
    }

    public function getZoneComment(int $zoneId): ?string
    {
        $canonical = $this->resolveCanonicalRow($zoneId);
        return $canonical['comment'] ?? null;
    }

    public function createZoneShell(int $domainId, ?int $owner, int $templateId): int
    {
        // createZone() already inserted the row; fill in owner and template
        // instead of duplicating it.
        $stmt = $this->db->prepare("UPDATE zones SET owner = :owner, zone_templ_id = :zone_template WHERE domain_id = :domain_id");
        $stmt->bindValue(':domain_id', $domainId, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $owner, $owner !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':zone_template', $templateId, PDO::PARAM_INT);
        $stmt->execute();

        return $domainId;
    }

    public function deleteZoneShell(int $domainId): void
    {
        // A creation that reused a row may be undone here; an id it opens may open another zone once it goes
        $stmt = $this->db->prepare("SELECT id FROM zones WHERE domain_id = :did AND zone_name IS NOT NULL");
        $stmt->bindValue(':did', $domainId, PDO::PARAM_INT);
        $stmt->execute();
        SharedZoneIds::releaseIdsOpenedByRows($this->db, $stmt->fetchAll(PDO::FETCH_COLUMN), $this->logger ?? new NullLogger());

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
        if ($subscribed && $before !== $comment && $stmt->rowCount() > 0) {
            $this->outbox->enqueue('zone_comment_edit', ['comment' => $before], ['comment' => $comment], $zoneId);
        }
    }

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
        $canonical = $this->resolveCanonicalRow($zoneId);
        if ($canonical === null) {
            return false;
        }
        $stmt = $this->db->prepare("UPDATE zones SET comment = :comment WHERE id = :id");
        $stmt->bindValue(':comment', $comment, PDO::PARAM_STR);
        $stmt->bindValue(':id', (int)$canonical['id'], PDO::PARAM_INT);
        $written = $stmt->execute();
        if ($subscribed && $before !== $comment && $stmt->rowCount() > 0) {
            $this->outbox->enqueue('zone_comment_edit', ['comment' => $before], ['comment' => $comment], $zoneId);
        }
        return $written;
    }

    public function getOwnerIdsByZoneIds(array $zoneIds): array
    {
        if ($zoneIds === []) {
            return [];
        }

        $canonicalId = $this->canonicalId();
        $placeholders = implode(',', array_fill(0, count($zoneIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT $canonicalId AS domain_id, owner FROM zones WHERE $canonicalId IN ($placeholders)"
        );
        // The canonical id is an expression with no column affinity, so the ids go in as
        // integers or SQLite compares them as text and matches none
        foreach (array_values($zoneIds) as $i => $zoneId) {
            $stmt->bindValue($i + 1, (int)$zoneId, PDO::PARAM_INT);
        }
        $stmt->execute();

        $owners = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $owners[(int)$row['domain_id']][] = (int)$row['owner'];
        }
        // For a shared id only the resolved zone's direct owner counts (see SharedZoneIds)
        foreach (SharedZoneIds::sharedAmong($this->db, array_map('intval', $zoneIds)) as $sharedId) {
            $owner = SharedZoneIds::resolvedOwner($this->db, $sharedId);
            $owners[$sharedId] = $owner === null ? [] : [$owner];
        }

        return $owners;
    }

    public function getOwnedZoneIds(int $userId): array
    {
        // API-mode zones with no domain_id are keyed by zones.id, which the canonical
        // expression resolves; zones_groups already stores that same value
        $stmt = $this->db->prepare(
            "SELECT DISTINCT " . $this->canonicalId('z') . " AS zone_id FROM zones z WHERE z.owner = :uid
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

        return SharedZoneIds::filterOwned($this->db, $userId, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function getZoneOwners(int $zoneId): array
    {
        $canonical = $this->resolveCanonicalRow($zoneId);
        if ($canonical === null) {
            return [];
        }
        if ($this->isSharedZoneId($zoneId)) {
            // Only the resolved zone's own row names an owner (see SharedZoneIds)
            $stmt = $this->db->prepare("SELECT u.id, u.username, u.fullname FROM users u WHERE u.id = :owner");
            $stmt->bindValue(':owner', (int)$canonical['owner'], PDO::PARAM_INT);
            $stmt->execute();

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        return $this->ownersOfCanonical((int)$canonical['id'], self::canonicalIdOf($canonical));
    }

    public function isSharedZoneId(int $zoneId): bool
    {
        // A zone may also be addressed by its row id, so test the id it resolves to
        $canonical = $this->resolveCanonicalRow($zoneId);

        return $canonical !== null && SharedZoneIds::isShared($this->db, self::canonicalIdOf($canonical));
    }

    /**
     * Users owning the canonical row or any extra ownership row keyed by the canonical id.
     *
     * @return array<int, array{id: int|string, username: string, fullname: string|null}>
     */
    private function ownersOfCanonical(int $canonicalRowId, int $canonicalId): array
    {
        $stmt = $this->db->prepare(
            "SELECT DISTINCT u.id, u.username, u.fullname
             FROM zones z
             JOIN users u ON z.owner = u.id
             WHERE z.id = :cid
                OR (z.zone_name IS NULL AND z.domain_id = :cid_e)"
        );
        $stmt->bindValue(':cid', $canonicalRowId, PDO::PARAM_INT);
        $stmt->bindValue(':cid_e', $canonicalId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function zoneHasOwner(int $zoneId): bool
    {
        return (new DbZoneAccountOwnerRepository($this->db, $this->backendProvider->allocatesZoneIdsLocally()))->hasOwner($zoneId);
    }

    public function lockZoneOwners(int $zoneId): void
    {
        $this->queueOwnershipWriters();
        $canonical = $this->resolveCanonicalRow($zoneId);
        if ($canonical === null) {
            return;
        }

        $stmt = $this->db->prepare(
            "SELECT z.id FROM zones z
             WHERE z.id = :cid
                OR (z.zone_name IS NULL AND z.domain_id = :cid_e)" . DbCompat::rowLock($this->dbType)
        );
        $stmt->bindValue(':cid', (int)$canonical['id'], PDO::PARAM_INT);
        $stmt->bindValue(':cid_e', self::canonicalIdOf($canonical), PDO::PARAM_INT);
        $stmt->execute();
        $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Locks the backend marker row, the one row every writer of zone ownership queues on. The
     * locking read leaves the MySQL snapshot unset, so what the caller reads after it includes
     * whatever the writer ahead of it committed. Locking the zones rows instead leaves two
     * writers each holding a gap the other must insert into, a deadlock on InnoDB.
     */
    private function queueOwnershipWriters(): void
    {
        BackendModeMarker::markApi($this->db);
    }

    public function addOwnerToZone(int $zoneId, int $userId): bool
    {
        $transaction = new PdoTransaction($this->db);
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

    public function handOverNamedZoneRow(int $zoneId, int $fromUserId, int $toUserId): ?bool
    {
        if ($fromUserId === $toUserId) {
            return null;
        }
        $transaction = new PdoTransaction($this->db);
        if ($transaction->inTransaction()) {
            return $this->moveNamedRow($zoneId, $fromUserId, $toUserId);
        }

        return DeadlockRetry::run(function () use ($transaction, $zoneId, $fromUserId, $toUserId): ?bool {
            $transaction->begin();
            try {
                $moved = $this->moveNamedRow($zoneId, $fromUserId, $toUserId);
                $transaction->commit();

                return $moved;
            } catch (\Throwable $e) {
                if ($transaction->inTransaction()) {
                    $transaction->rollBack();
                }
                throw $e;
            }
        });
    }

    private function moveNamedRow(int $zoneId, int $fromUserId, int $toUserId): ?bool
    {
        $this->queueOwnershipWriters();
        $stmt = $this->db->prepare("SELECT id FROM zones WHERE owner = :owner AND zone_name IS NOT NULL AND " . $this->canonicalId() . " = :zone_id");
        $stmt->bindValue(':owner', $fromUserId, PDO::PARAM_INT);
        $stmt->bindValue(':zone_id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();
        $namedRows = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if ($namedRows === []) {
            return null;
        }
        if (SharedZoneIds::isShared($this->db, $zoneId)) {
            // Ownership of a shared id is checked on the row it opens, so only that row may move
            $stmt = $this->db->prepare(CanonicalZoneSql::selectByZoneId('id, owner'));
            CanonicalZoneSql::bindZoneId($stmt, $zoneId);
            $stmt->execute();
            $opened = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($opened) || (int)$opened['owner'] !== $fromUserId) {
                return false;
            }
            $namedRows = [(int)$opened['id']];
        }

        // Conditioned on the owner: the UPDATE reads the current row even where the snapshot predates a change
        $stmt = $this->db->prepare("UPDATE zones SET owner = :owner WHERE id = :id AND owner = :from_owner");
        $moved = false;
        foreach ($namedRows as $rowId) {
            $stmt->bindValue(':owner', $toUserId, PDO::PARAM_INT);
            $stmt->bindValue(':id', $rowId, PDO::PARAM_INT);
            $stmt->bindValue(':from_owner', $fromUserId, PDO::PARAM_INT);
            $stmt->execute();
            if ($stmt->rowCount() > 0) {
                $moved = true;
                $this->syncZoneAccountAfterCommit($rowId);
            }
        }
        if (!$moved) {
            return null;
        }

        // The new owner's unnamed row would duplicate the named row it now holds
        $stmt = $this->db->prepare("DELETE FROM zones WHERE zone_name IS NULL AND domain_id = :zone_id AND owner = :owner");
        $stmt->bindValue(':zone_id', $zoneId, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $toUserId, PDO::PARAM_INT);
        $stmt->execute();

        $this->outbox?->enqueue('zone_owner_remove', ['owner_id' => $fromUserId], null, $zoneId);
        $this->outbox?->enqueue('zone_owner_add', null, ['owner_id' => $toUserId], $zoneId);
        return true;
    }

    /**
     * Adds the owner row once the writers ahead have finished, so a concurrent request for the
     * same user cannot store a second row. A user who already owns the zone counts as added.
     */
    private function insertOwnerRow(int $zoneId, int $userId): bool
    {
        $this->queueOwnershipWriters();
        $canonical = $this->resolveCanonicalRow($zoneId);
        // An owner row keyed by a shared id would grant nothing (see SharedZoneIds)
        if ($canonical === null || $this->isSharedZoneId($zoneId)) {
            return false;
        }
        $cid = (int)$canonical['id'];
        // A joined transaction may hold a snapshot taken before the marker lock was granted
        if (!$this->zoneRowStillExists($cid)) {
            return false;
        }
        if ($this->isUserZoneOwner($zoneId, $userId)) {
            return true;
        }
        $canonicalId = self::canonicalIdOf($canonical);

        // The check sits in the insert: its read is current even where the transaction's snapshot predates the owner row
        $stmt = $this->db->prepare(
            "INSERT INTO zones (domain_id, owner, zone_templ_id)
             SELECT :domain_id, :owner, :zone_templ_id
             WHERE NOT EXISTS (
                 SELECT 1 FROM zones z
                 WHERE z.owner = :existing_owner
                   AND (z.id = :cid OR (z.zone_name IS NULL AND z.domain_id = :cid_e))
             )"
        );
        $stmt->bindValue(':domain_id', $canonicalId, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':zone_templ_id', (int)($canonical['zone_templ_id'] ?? 0), PDO::PARAM_INT);
        $stmt->bindValue(':existing_owner', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $cid, PDO::PARAM_INT);
        $stmt->bindValue(':cid_e', $canonicalId, PDO::PARAM_INT);
        $stmt->execute();

        if ($stmt->rowCount() > 0) {
            $this->outbox?->enqueue('zone_owner_add', null, ['owner_id' => $userId], $zoneId);
            $this->syncZoneAccountAfterCommit($cid);
        }

        return true;
    }

    /**
     * A locking primary key read, which sees the latest committed row even where the
     * transaction's snapshot predates a delete.
     */
    private function zoneRowStillExists(int $rowId): bool
    {
        $stmt = $this->db->prepare("SELECT id FROM zones WHERE id = :id" . DbCompat::rowLock($this->dbType));
        $stmt->bindValue(':id', $rowId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) !== [];
    }

    public function removeOwnerFromZone(int $zoneId, int $userId): bool
    {
        $canonical = $this->resolveCanonicalRow($zoneId);
        if ($canonical === null) {
            return false;
        }
        $cid = (int)$canonical['id'];
        $canonicalId = self::canonicalIdOf($canonical);

        // First try to delete extra ownership rows (zone_name IS NULL) to preserve the canonical row
        $stmt = $this->db->prepare(
            "DELETE FROM zones
             WHERE zone_name IS NULL AND domain_id = :cid_e AND owner = :owner"
        );
        $stmt->bindValue(':cid_e', $canonicalId, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $userId, PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->rowCount() > 0) {
            $this->outbox?->enqueue('zone_owner_remove', ['owner_id' => $userId], null, $zoneId);
            $this->syncZoneAccountAfterCommit($cid);
            return true;
        }

        // If the user is on the canonical row, clear the owner instead of deleting the row
        $stmt = $this->db->prepare(
            "UPDATE zones SET owner = 0 WHERE id = :id AND owner = :owner AND zone_name IS NOT NULL"
        );
        $stmt->bindValue(':id', $cid, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $userId, PDO::PARAM_INT);
        $stmt->execute();

        $removed = $stmt->rowCount() > 0;
        if ($removed) {
            $this->outbox?->enqueue('zone_owner_remove', ['owner_id' => $userId], null, $zoneId);
            $this->syncZoneAccountAfterCommit($cid);
        }
        return $removed;
    }

    public function isUserZoneOwner(int $zoneId, int $userId): bool
    {
        $canonical = $this->resolveCanonicalRow($zoneId);
        if ($canonical === null) {
            return false;
        }
        $cid = (int)$canonical['id'];
        $canonicalId = self::canonicalIdOf($canonical);
        $stmt = $this->db->prepare(
            "SELECT 1 FROM zones z
             WHERE z.owner = :user_id
               AND (z.id = :cid
                    OR (z.zone_name IS NULL AND z.domain_id = :cid_e))
             LIMIT 1"
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $cid, PDO::PARAM_INT);
        $stmt->bindValue(':cid_e', $canonicalId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchColumn() !== false;
    }

    public function deleteZone(int $zoneId): bool
    {
        $canonical = $this->resolveCanonicalRow($zoneId);
        if ($canonical === null) {
            return false;
        }
        SharedZoneIds::forget($this->db);
        $cid = (int)$canonical['id'];
        $canonicalId = self::canonicalIdOf($canonical);
        $zoneName = $canonical['zone_name'] ?? null;

        if ($zoneName) {
            $result = $this->backendProvider->deleteZone($zoneId, $zoneName);
            if (!$result) {
                return false;
            }
        }
        $shared = $this->isSharedZoneId($zoneId);
        $transaction = new PdoTransaction($this->db);
        if ($transaction->inTransaction()) {
            $this->queueOwnershipWriters();

            return $this->deleteLocalZoneRows($cid, $canonicalId, $shared);
        }

        // Queued on the marker lock first, so an owner add that ran ahead has committed its rows
        // before they are deleted and one that follows finds no zone to key a row by
        return DeadlockRetry::run(function () use ($transaction, $cid, $canonicalId, $shared): bool {
            $transaction->begin();
            try {
                $this->queueOwnershipWriters();
                $deleted = $this->deleteLocalZoneRows($cid, $canonicalId, $shared);
                $transaction->commit();

                return $deleted;
            } catch (\Throwable $e) {
                if ($transaction->inTransaction()) {
                    $transaction->rollBack();
                }
                throw $e;
            }
        });
    }

    private function deleteLocalZoneRows(int $cid, int $canonicalId, bool $shared): bool
    {
        SharedZoneIds::unscopeApiKeysFromOpenedRow($this->db, $canonicalId, $cid, $this->logger ?? new NullLogger());
        if (!$shared) {
            // A later zone can be given this id again (SQLite reuses the highest rowid); a shared id stays with the other zone
            SharedZoneIds::detachZoneHistory($this->db, $canonicalId);
        }
        if ($shared) {
            // Grants keyed by a shared id cannot be attributed, so they go too rather than
            // falling to the surviving zone; its template links stay, being data, not access
            $stmt = $this->db->prepare("DELETE FROM zones_groups WHERE domain_id = :domain_id");
            $stmt->bindValue(':domain_id', $canonicalId, PDO::PARAM_INT);
            $stmt->execute();
            $stmt = $this->db->prepare("DELETE FROM zones WHERE id = :cid OR (zone_name IS NULL AND domain_id = :cid_e)");
            $stmt->bindValue(':cid', $cid, PDO::PARAM_INT);
            $stmt->bindValue(':cid_e', $canonicalId, PDO::PARAM_INT);
            return $stmt->execute();
        }
        // Group ownership is keyed by the canonical zone id, like the extra ownership
        // rows below - matching on the row's own id leaves the rows behind.
        $stmt = $this->db->prepare("DELETE FROM zones_groups WHERE domain_id = :domain_id");
        $stmt->bindValue(':domain_id', $canonicalId, PDO::PARAM_INT);
        $stmt->execute();
        // Template mappings key on the canonical zone id too. They cannot carry a foreign
        // key because in API mode that id is not a local domains.id, so delete them here.
        $stmt = $this->db->prepare("DELETE FROM records_zone_templ WHERE domain_id = :domain_id");
        $stmt->bindValue(':domain_id', $canonicalId, PDO::PARAM_INT);
        $stmt->execute();
        $stmt = $this->db->prepare("DELETE FROM records_zone_templ_api WHERE domain_id = :domain_id");
        $stmt->bindValue(':domain_id', $canonicalId, PDO::PARAM_INT);
        $stmt->execute();
        // Delete the canonical row plus any extra ownership rows linked to it
        $stmt = $this->db->prepare(
            "DELETE FROM zones
             WHERE id = :cid
                OR (zone_name IS NULL AND domain_id = :cid_e)"
        );
        $stmt->bindValue(':cid', $cid, PDO::PARAM_INT);
        $stmt->bindValue(':cid_e', $canonicalId, PDO::PARAM_INT);
        return $stmt->execute();
    }

    public function updateZone(int $zoneId, array $updates): bool
    {
        $canonical = $this->resolveCanonicalRow($zoneId);

        if (isset($updates['name'])) {
            $currentName = $canonical['zone_name'] ?? null;
            if ($currentName !== null && $updates['name'] !== $currentName) {
                throw new \InvalidArgumentException(
                    'Zone renaming is not supported in API backend mode. PowerDNS API does not support zone rename operations.'
                );
            }
            unset($updates['name']);
        }

        if ($canonical === null) {
            return false;
        }

        // Resolve here and pass the resolved identifier down, so the provider's own lookup
        // lands on this row. The provider mirrors the change into the local zones cache
        // itself once PowerDNS accepts it, so this only relays the call and reports failure.
        $externalId = self::externalZoneId($canonical);

        $success = true;
        if (isset($updates['type'])) {
            $success = $this->backendProvider->updateZoneType($externalId, $updates['type']);
        }
        if ($success && isset($updates['master'])) {
            $success = $this->backendProvider->updateZoneMaster($externalId, $updates['master']);
        }
        return $success;
    }

    public function getZoneCount(): int
    {
        $query = "SELECT COUNT(*) FROM zones WHERE zone_name IS NOT NULL";
        $stmt = $this->db->query($query);
        return (int)$stmt->fetchColumn();
    }

    public function getZoneCountFiltered(?array $zoneIds, ?int $userId = null, ?string $nameFilter = null, ?string $nameContains = null): int
    {
        if ($zoneIds !== null && empty($zoneIds)) {
            return 0;
        }

        [$conditions, $params] = $this->buildZoneFilterConditions($zoneIds, $userId, $nameFilter, $nameContains);
        $query = "SELECT COUNT(DISTINCT z.id) FROM zones z WHERE z.zone_name IS NOT NULL"
            . ($conditions === [] ? '' : ' AND ' . implode(' AND ', $conditions));

        $stmt = $this->db->prepare($query);
        // Integer binding matters: a text-bound id never equals the COALESCE canonical id.
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }

    /**
     * Build shared WHERE conditions for the API-backed zone list/count queries.
     * Conditions reference `z` (the Poweradmin-native zones table).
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
            $conditions[] = "(z.owner = :user_id
                OR EXISTS (SELECT 1 FROM zones z_own WHERE z_own.domain_id IN (z.id, z.domain_id) AND z_own.owner = :user_id_own AND z_own.zone_name IS NULL)
                OR EXISTS (
                    SELECT 1 FROM zones_groups zg
                    INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                    INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                    WHERE zg.domain_id = " . $this->canonicalId('z') . " AND ugm.user_id = :user_id_group
                ))";
            $params[':user_id'] = $userId;
            $params[':user_id_own'] = $userId;
            $params[':user_id_group'] = $userId;
        }

        if ($zoneIds !== null && $zoneIds !== []) {
            // Canonical ids, as API key scopes and visible-zone ids both are
            // Cast integer literals: one placeholder per id fails past the driver's bind limit
            $conditions[] = $this->canonicalId('z') . " IN (" . implode(', ', array_unique(array_map('intval', $zoneIds))) . ")";
        }

        $unreachable = $this->unreachableSharedRowsCondition('z');
        if ($unreachable !== null) {
            $conditions[] = $unreachable;
        }

        if ($nameFilter !== null && $nameFilter !== '') {
            $conditions[] = "LOWER(z.zone_name) = :name_filter";
            $params[':name_filter'] = strtolower($nameFilter);
        }

        $nameContains = trim((string)$nameContains);
        if ($nameContains !== '') {
            // LOWER() on both sides because PostgreSQL LIKE is case-sensitive
            $conditions[] = "LOWER(z.zone_name) LIKE LOWER(:name_contains) ESCAPE '!'";
            $params[':name_contains'] = '%' . DbCompat::escapeLike($nameContains) . '%';
        }

        return [$conditions, $params];
    }

    /**
     * ORDER BY for the zone list. The row id tiebreaker keeps pages stable when
     * sort values repeat; no sort keeps the plain name order the list always had.
     *
     * @param list<array{field: string, desc: bool}> $sort
     */
    private function zoneListOrder(array $sort): string
    {
        return SortHelper::orderBy($sort, [
            'name' => fn(string $direction): string => SortHelper::naturalSortOrder('z.zone_name', $this->dbType, $direction),
            'type' => 'z.zone_type',
            'id' => $this->canonicalId('z'),
        ], 'z.id', 'z.zone_name');
    }

    /**
     * SQL leaving out the zone of a shared id that the id does not open (see SharedZoneIds):
     * listed under that id it would link to the other zone. Null when no id is shared.
     */
    private function unreachableSharedRowsCondition(string $alias): ?string
    {
        $resolvedRows = [];
        foreach (SharedZoneIds::all($this->db) as $sharedId) {
            $resolvedRows[$sharedId] = (int)($this->resolveCanonicalRow($sharedId)['id'] ?? 0);
        }
        if ($resolvedRows === []) {
            return null;
        }

        return "(" . $this->canonicalId($alias) . " NOT IN (" . implode(', ', array_keys($resolvedRows)) . ")"
            . " OR $alias.id IN (" . implode(', ', $resolvedRows) . "))";
    }

    public function getAllZonesFiltered(?array $zoneIds, ?int $userId = null, ?string $nameFilter = null, ?int $offset = null, ?int $limit = null, ?string $nameContains = null, array $sort = []): array
    {
        if ($zoneIds !== null && empty($zoneIds)) {
            return [];
        }

        [$conditions, $params] = $this->buildZoneFilterConditions($zoneIds, $userId, $nameFilter, $nameContains);
        // id is the canonical id every endpoint keys on; canonical_id stays for clients that read it
        $query = "SELECT " . $this->canonicalId('z') . " AS id, " . $this->canonicalId('z') . " AS canonical_id,
                         z.zone_name as name, z.zone_type as type, z.zone_master as master,
                         COALESCE(z.owner, 0) as owner
                  FROM zones z
                  WHERE z.zone_name IS NOT NULL"
            . ($conditions === [] ? '' : ' AND ' . implode(' AND ', $conditions));
        $query .= " ORDER BY " . $this->zoneListOrder($sort);
        if ($limit !== null && $limit > 0) {
            $query .= " LIMIT :limit OFFSET :offset";
        }
        $stmt = $this->db->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        if ($limit !== null && $limit > 0) {
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset ?? 0, PDO::PARAM_INT);
        }
        $stmt->execute();
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($results as &$row) {
            $row['id'] = (int)$row['id'];
            $row['canonical_id'] = (int)$row['canonical_id'];
        }
        return $results;
    }

    public function getZoneById(int $zoneId): ?array
    {
        $canonical = $this->resolveCanonicalRow($zoneId);
        return $canonical === null ? null : $this->coreRow($canonical, $zoneId);
    }

    /**
     * The getZoneById() key set, built from a canonical row already in hand.
     */
    private function coreRow(array $canonical, int $zoneId): array
    {
        return [
            'id' => self::canonicalIdOf($canonical),
            'name' => $canonical['zone_name'],
            'type' => $canonical['zone_type'],
            'master' => $canonical['zone_master'],
            'owner' => (int)($canonical['owner'] ?? 0),
            'account' => '',
            'record_count' => $this->backendProvider->countZoneRecords($zoneId),
        ];
    }

    /**
     * PowerDNS is told only after the surrounding transaction commits, so no HTTP call waits
     * on the ownership locks it holds; nothing is sent if it rolls back.
     */
    private function syncZoneAccountAfterCommit(int $cid): void
    {
        (new PdoTransaction($this->db))->afterCommit('zone-account:' . $cid, function () use ($cid): void {
            // The owner change is already committed; a failed push must not report it as failed or replay it
            try {
                $this->syncZoneAccount($cid);
            } catch (\Throwable $e) {
                error_log(sprintf('Zone account sync for zone %d failed after the owner change: %s', $cid, $e->getMessage()));
            }
        });
    }

    private function syncZoneAccount(int $cid): void
    {
        $owners = new DbZoneAccountOwnerRepository($this->db, $this->backendProvider->allocatesZoneIdsLocally());
        $accountSync = new ZoneAccountSyncService($owners, $this->config, $this->backendProvider);
        if (!$accountSync->isEnabled()) {
            return;
        }
        $canonical = $this->resolveCanonicalRow($cid);
        $accountSync->pushZoneAccount($cid, $canonical === null
            ? null
            : $this->getOldestOwnerUsername((int)$canonical['id'], self::canonicalIdOf($canonical)));
    }

    /**
     * Oldest owner across the canonical zone row and extra ownership rows.
     *
     * Matches the canonical row by primary key: the id spaces overlap (CanonicalZoneSql),
     * so an unrelated native row sharing the canonical id would win the ORDER BY and be
     * pushed as this zone's account. Extra owners stay keyed by canonical id.
     */
    private function getOldestOwnerUsername(int $canonicalRowId, int $canonicalId): ?string
    {
        $stmt = $this->db->prepare(
            "SELECT u.username
             FROM zones z
             INNER JOIN users u ON z.owner = u.id
             WHERE z.id = :row_id
                OR (z.zone_name IS NULL AND z.domain_id = :canonical_id)
             ORDER BY z.id
             LIMIT 1"
        );
        $stmt->bindValue(':row_id', $canonicalRowId, PDO::PARAM_INT);
        $stmt->bindValue(':canonical_id', $canonicalId, PDO::PARAM_INT);
        $stmt->execute();
        $username = $stmt->fetchColumn();
        return $username === false ? null : (string)$username;
    }

    /**
     * OR-joined name predicates for the requested address family. Never empty:
     * an unrecognised filter degrades to ALL rather than producing `AND ()`.
     */
    private function reverseZoneClause(string $reverseType): string
    {
        $filter = ReverseZoneFilter::fromRequest($reverseType);

        $clauses = [];
        if ($filter->includesIpv4()) {
            $clauses[] = "(z.zone_name LIKE '%.in-addr.arpa' OR z.zone_name LIKE '%.in-addr.arpa..%')";
        }
        if ($filter->includesIpv6()) {
            $clauses[] = "(z.zone_name LIKE '%.ip6.arpa' OR z.zone_name LIKE '%.ip6.arpa..%')";
        }

        return implode(' OR ', $clauses);
    }
}
