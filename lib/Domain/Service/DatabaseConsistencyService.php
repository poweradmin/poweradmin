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

namespace Poweradmin\Domain\Service;

use Exception;
use PDO;
use Poweradmin\Application\Service\ApiStatusService;
use Poweradmin\Application\Service\DnssecProviderFactory;
use Poweradmin\Domain\Service\Dns\RecordManager;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Database\TableNameService;
use Poweradmin\Infrastructure\Database\PdnsTable;
use Poweradmin\Infrastructure\Database\CanonicalZoneSql;
use Poweradmin\Infrastructure\Database\SharedZoneIds;
use Poweradmin\Infrastructure\Repository\DbRecordCommentRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class DatabaseConsistencyService
{
    private PDO $db;
    private TableNameService $tableNameService;
    private ?DnsBackendProvider $backendProvider;
    private bool $apiReadFailed = false;
    private LoggerInterface $logger;
    private ConfigurationManager $config;

    public function __construct(PDO $db, ConfigurationManager $config, ?DnsBackendProvider $backendProvider = null, ?LoggerInterface $logger = null)
    {
        $this->db = $db;
        $this->config = $config;
        $this->tableNameService = new TableNameService($config);
        $this->backendProvider = $backendProvider;
        $this->logger = $logger ?? new NullLogger();
    }

    private function isApiBackend(): bool
    {
        return $this->backendProvider !== null && $this->backendProvider->isApiBackend();
    }

    /**
     * Whether a fetched zone list reflects an API outage rather than an empty
     * backend. The provider swallows transport errors and returns an empty list,
     * which would otherwise read as "all checks passed"; an empty list paired
     * with a recorded API error means the API was unreachable.
     */
    private function apiZonesUnavailable(array $zones): bool
    {
        return empty($zones) && (new ApiStatusService())->getLastError() !== null;
    }

    /**
     * Fetch a zone's records, flagging the run if the read failed. The provider
     * swallows a failed per-zone read into an empty list; getZone() records the
     * failure and clears on success, so an error set right after this call means
     * this read failed and the empty result must not be trusted as "no records".
     */
    private function fetchRecordsTracked(int $zoneId, ?string $type = null): array
    {
        $records = $this->backendProvider->getRecordsByZoneId($zoneId, $type);
        if ((new ApiStatusService())->getLastError() !== null) {
            $this->apiReadFailed = true;
        }
        return $records;
    }

    /**
     * Check if all zones have an owner
     *
     * @return array{status: string, message: string, data: array}
     */
    public function checkZonesHaveOwners(?array $apiZones = null): array
    {
        if ($this->isApiBackend()) {
            $allZones = $apiZones ?? $this->backendProvider->getZones();
            $orphanedZones = [];
            foreach ($allZones as $z) {
                $zoneId = (int)($z['id'] ?? 0);
                $zoneName = $z['name'] ?? '';
                // A zone that PowerDNS reports but Poweradmin has not synced yet has
                // no local row to own (id 0); skip it rather than offer an owner fix
                // that would insert a dangling zones row keyed on domain_id 0.
                if ($zoneId <= 0) {
                    continue;
                }
                // A zone may have multiple `zones` rows (one per direct owner)
                // plus optional zones_groups entries; treat it as orphaned only
                // when no row carries a real owner and there is no group link.
                // Anchor on the canonical zones row (unique by zone_name). Extra
                // ownership rows and zones_groups are keyed by the canonical zone
                // id, which is domain_id where it diverges from the row's own id.
                $stmt = $this->db->prepare(
                    'SELECT
                        (SELECT COUNT(*) FROM zones z
                         WHERE (z.id = c.id OR z.domain_id = ' . CanonicalZoneSql::canonicalIdColumn('c') . ')
                           AND z.owner IS NOT NULL AND z.owner <> 0) AS owner_count,
                        (SELECT COUNT(*) FROM zones_groups zg
                         WHERE zg.domain_id = ' . CanonicalZoneSql::canonicalIdColumn('c') . ') AS group_count
                     FROM zones c
                     WHERE c.zone_name = ? AND c.zone_name IS NOT NULL
                     LIMIT 1'
                );
                $stmt->execute([rtrim($zoneName, '.')]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                $hasOwner = $row !== false && (int)($row['owner_count'] ?? 0) > 0;
                $hasGroups = $row !== false && (int)($row['group_count'] ?? 0) > 0;
                if (!$hasOwner && !$hasGroups) {
                    $orphanedZones[] = [
                        'id' => $zoneId,
                        'name' => rtrim($zoneName, '.'),
                        'owner' => null,
                    ];
                }
            }
        } else {
            $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

            $stmt = $this->db->query("
                SELECT d.id, d.name
                FROM $domains_table d
                WHERE NOT EXISTS (
                    SELECT 1 FROM zones z
                    WHERE z.domain_id = d.id AND z.owner IS NOT NULL AND z.owner <> 0
                )
                  AND NOT EXISTS (
                    SELECT 1 FROM zones_groups zg WHERE zg.domain_id = d.id
                )
            ");

            $orphanedZones = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $orphanedZones[] = [
                    'id' => $row['id'],
                    'name' => $row['name'],
                    'owner' => null,
                ];
            }
        }

        if (empty($orphanedZones)) {
            return [
                'status' => 'success',
                'message' => _('All zones have owners'),
                'data' => []
            ];
        }

        return [
            'status' => 'warning',
            'message' => sprintf(_('%d zones found without owners'), count($orphanedZones)),
            'data' => $orphanedZones
        ];
    }

    /**
     * Check if all slave zones have master IP addresses
     *
     * @return array{status: string, message: string, data: array}
     */
    public function checkSlaveZonesHaveMasters(?array $apiZones = null): array
    {
        if ($this->isApiBackend()) {
            $allZones = $apiZones ?? $this->backendProvider->getZones();
            $slavesWithoutMaster = [];
            foreach ($allZones as $z) {
                $kind = strtoupper($z['type'] ?? '');
                if ($kind === 'SLAVE') {
                    $master = $z['master'] ?? '';
                    if (empty($master) || $master === '0.0.0.0') {
                        $slavesWithoutMaster[] = [
                            'id' => (int)($z['id'] ?? 0),
                            'name' => rtrim($z['name'] ?? '', '.'),
                            'master' => $master
                        ];
                    }
                }
            }
        } else {
            $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

            $stmt = $this->db->query("
                SELECT d.id, d.name, d.master
                FROM $domains_table d
                WHERE d.type = 'SLAVE'
                AND (d.master IS NULL OR d.master = '' OR d.master = '0.0.0.0')
            ");

            $slavesWithoutMaster = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $slavesWithoutMaster[] = [
                    'id' => $row['id'],
                    'name' => $row['name'],
                    'master' => $row['master']
                ];
            }
        }

        if (empty($slavesWithoutMaster)) {
            return [
                'status' => 'success',
                'message' => _('All slave zones have master IP addresses'),
                'data' => []
            ];
        }

        return [
            'status' => 'warning',
            'message' => sprintf(_('%d slave zones found without master IP addresses'), count($slavesWithoutMaster)),
            'data' => $slavesWithoutMaster
        ];
    }

    /**
     * Check if all records belong to existing zones
     *
     * @return array{status: string, message: string, data: array}
     */
    public function checkRecordsBelongToZones(): array
    {
        if ($this->isApiBackend()) {
            // In API mode, PowerDNS manages record-zone integrity - orphaned records shouldn't exist
            return [
                'status' => 'success',
                'message' => _('All records belong to existing zones'),
                'data' => []
            ];
        }

        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->query("
            SELECT r.id, r.name, r.type, r.content, r.domain_id
            FROM $records_table r
            LEFT JOIN $domains_table d ON r.domain_id = d.id
            WHERE d.id IS NULL
        ");

        $orphanedRecords = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $orphanedRecords[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'type' => $row['type'],
                'content' => $row['content'],
                'domain_id' => $row['domain_id']
            ];
        }

        if (empty($orphanedRecords)) {
            return [
                'status' => 'success',
                'message' => _('All records belong to existing zones'),
                'data' => []
            ];
        }

        return [
            'status' => 'error',
            'message' => sprintf(_('%d orphaned records found'), count($orphanedRecords)),
            'data' => $orphanedRecords
        ];
    }

    /**
     * Check for duplicate SOA records
     *
     * @return array{status: string, message: string, data: array}
     */
    public function checkDuplicateSOARecords(?array $apiZones = null): array
    {
        if ($this->isApiBackend()) {
            $allZones = $apiZones ?? $this->backendProvider->getZones();
            $duplicateSOA = [];
            foreach ($allZones as $z) {
                $zoneId = (int)($z['id'] ?? 0);
                // Unsynced zones (id 0) have no local ID mapping yet; their SOA
                // lookup is meaningless, so skip until ZoneSyncService imports them.
                if ($zoneId <= 0) {
                    continue;
                }
                $records = $this->fetchRecordsTracked($zoneId, 'SOA');
                if (count($records) > 1) {
                    $duplicateSOA[] = [
                        'zone_id' => $zoneId,
                        'zone_name' => rtrim($z['name'] ?? '', '.'),
                        'soa_count' => count($records)
                    ];
                }
            }
        } else {
            $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
            $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

            $stmt = $this->db->query("
                SELECT domain_id, COUNT(*) as soa_count
                FROM $records_table
                WHERE type = 'SOA'
                GROUP BY domain_id
                HAVING COUNT(*) > 1
            ");

            $duplicateSOA = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $zoneStmt = $this->db->prepare("SELECT name FROM $domains_table WHERE id = :zone_id");
                $zoneStmt->execute(['zone_id' => $row['domain_id']]);
                $zoneName = $zoneStmt->fetchColumn();

                $duplicateSOA[] = [
                    'zone_id' => $row['domain_id'],
                    'zone_name' => $zoneName,
                    'soa_count' => $row['soa_count']
                ];
            }
        }

        if (empty($duplicateSOA)) {
            return [
                'status' => 'success',
                'message' => _('No duplicate SOA records found'),
                'data' => []
            ];
        }

        return [
            'status' => 'error',
            'message' => sprintf(_('%d zones have duplicate SOA records'), count($duplicateSOA)),
            'data' => $duplicateSOA
        ];
    }

    /**
     * Check for zones without SOA records
     *
     * @return array{status: string, message: string, data: array}
     */
    public function checkZonesWithoutSOA(?array $apiZones = null): array
    {
        if ($this->isApiBackend()) {
            $allZones = $apiZones ?? $this->backendProvider->getZones();
            $zonesWithoutSOA = [];
            foreach ($allZones as $z) {
                $kind = strtoupper($z['type'] ?? '');
                if ($kind === 'MASTER' || $kind === 'NATIVE') {
                    $zoneId = (int)($z['id'] ?? 0);
                    // Unsynced zones (id 0) have no local ID mapping, so the SOA
                    // lookup always comes back empty; skip to avoid a false
                    // "missing SOA" until ZoneSyncService imports the zone.
                    if ($zoneId <= 0) {
                        continue;
                    }
                    $soaRecords = $this->fetchRecordsTracked($zoneId, 'SOA');
                    if (empty($soaRecords)) {
                        $zonesWithoutSOA[] = [
                            'id' => $zoneId,
                            'name' => rtrim($z['name'] ?? '', '.'),
                            'type' => $kind
                        ];
                    }
                }
            }
        } else {
            $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
            $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

            $stmt = $this->db->query("
                SELECT d.id, d.name, d.type
                FROM $domains_table d
                LEFT JOIN $records_table r ON d.id = r.domain_id AND r.type = 'SOA'
                WHERE r.id IS NULL
                AND d.type IN ('MASTER', 'NATIVE')
            ");

            $zonesWithoutSOA = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $zonesWithoutSOA[] = [
                    'id' => $row['id'],
                    'name' => $row['name'],
                    'type' => $row['type']
                ];
            }
        }

        if (empty($zonesWithoutSOA)) {
            return [
                'status' => 'success',
                'message' => _('All zones have SOA records'),
                'data' => []
            ];
        }

        return [
            'status' => 'error',
            'message' => sprintf(_('%d zones found without SOA records'), count($zonesWithoutSOA)),
            'data' => $zonesWithoutSOA
        ];
    }

    /**
     * Run all consistency checks.
     *
     * In API mode the zone list is fetched once and reused across every check,
     * so a single transient failure can't make one check pass while another
     * fails. Returns null when that fetch reveals an API outage, letting the
     * caller surface one clear error instead of empty "all clear" results.
     *
     * @return array<string, array{status: string, message: string, data: array}>|null
     */
    public function runAllChecks(): ?array
    {
        $this->apiReadFailed = false;

        $apiZones = null;
        if ($this->isApiBackend()) {
            $apiZones = $this->backendProvider->getZones();
            if ($this->apiZonesUnavailable($apiZones)) {
                return null;
            }
        }

        // The SOA checks fetch each zone's records individually; fetchRecordsTracked
        // flags this when one of those reads fails, so a swallowed empty result
        // can't masquerade as "missing SOA". Discard the run if any read failed.
        $results = [
            'zones_have_owners' => $this->checkZonesHaveOwners($apiZones),
            'zones_have_canonical_ids' => $this->checkZonesHaveCanonicalIds(),
            'slave_zones_have_masters' => $this->checkSlaveZonesHaveMasters($apiZones),
            'records_belong_to_zones' => $this->checkRecordsBelongToZones(),
            'duplicate_soa_records' => $this->checkDuplicateSOARecords($apiZones),
            'zones_without_soa' => $this->checkZonesWithoutSOA($apiZones)
        ];

        return $this->apiReadFailed ? null : $results;
    }

    /**
     * Find zones rows whose domain_id never received the zone's canonical id.
     *
     * createZone() writes the row and backfills domain_id; interrupted between the two it
     * used to leave the row unresolvable, and nothing else repairs it.
     *
     * @return array{status: string, message: string, data: array}
     */
    public function checkZonesHaveCanonicalIds(): array
    {
        // SQL mode stores a domains foreign key here, where the row's own id is not a valid
        // substitute, so there is nothing this check may safely report or repair.
        if (!$this->isApiBackend()) {
            return [
                'status' => 'success',
                'message' => _('All zones have a canonical ID'),
                'data' => [],
            ];
        }

        $stmt = $this->db->query(
            "SELECT id, zone_name, domain_id FROM zones
             WHERE (domain_id IS NULL OR domain_id = 0) AND zone_name IS NOT NULL
             ORDER BY id"
        );

        $zones = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $zones[] = [
                'id' => (int)$row['id'],
                'name' => $row['zone_name'],
                'domain_id' => $row['domain_id'],
            ];
        }

        return [
            'status' => $zones === [] ? 'success' : 'warning',
            'message' => $zones === []
                ? _('All zones have a canonical ID')
                : sprintf(_('%d zones found without a canonical ID'), count($zones)),
            'data' => $zones,
        ];
    }

    /**
     * Point a stranded zones row's domain_id at its own id.
     *
     * $zoneId is the row's primary key, not a canonical id, because the row has none yet.
     *
     * @param int $zoneId The zones row ID to repair
     * @return bool Success status
     */
    public function fixZoneCanonicalId(int $zoneId): bool
    {
        if ($zoneId <= 0 || !$this->isApiBackend()) {
            return false;
        }

        // Predicated on the broken state so a repeated or stale submission cannot rewrite a
        // healthy row, and so placeholder ownership rows are never self-referenced.
        $stmt = $this->db->prepare(
            "UPDATE zones SET domain_id = :did
             WHERE id = :id AND (domain_id IS NULL OR domain_id = 0) AND zone_name IS NOT NULL"
        );
        $stmt->bindValue(':did', $zoneId, PDO::PARAM_INT);
        $stmt->bindValue(':id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    /**
     * Repair every zone returned by checkZonesHaveCanonicalIds().
     *
     * @return array{fixed: int, failed: int}
     */
    public function fixAllZonesWithCanonicalIdIssue(): array
    {
        $stranded = $this->checkZonesHaveCanonicalIds()['data'];

        $fixed = 0;
        $failed = 0;
        foreach ($stranded as $zone) {
            try {
                if ($this->fixZoneCanonicalId((int)$zone['id'])) {
                    $fixed++;
                } else {
                    $failed++;
                }
            } catch (Exception $e) {
                $failed++;
            }
        }

        return ['fixed' => $fixed, 'failed' => $failed];
    }

    /**
     * Fix zone without owner by assigning the current user as owner
     *
     * @param int $zoneId The zone ID to fix
     * @param int $currentUserId The current user ID from UserContextService
     * @return bool Success status
     */
    public function fixZoneWithoutOwner(int $zoneId, int $currentUserId): bool
    {
        // Guard against unsynced API zones (id 0): assigning an owner here would
        // insert a dangling zones row keyed on domain_id 0 with no zone_name.
        if ($zoneId <= 0) {
            return false;
        }

        // Check if zone entry exists
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM zones WHERE domain_id = :domain_id");
        $stmt->bindValue(':domain_id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();
        $exists = $stmt->fetchColumn() > 0;

        if ($exists) {
            // Update existing entry
            $stmt = $this->db->prepare("UPDATE zones SET owner = :owner WHERE domain_id = :domain_id");
        } else {
            // Insert new entry
            $stmt = $this->db->prepare("INSERT INTO zones (domain_id, owner, zone_templ_id) VALUES (:domain_id, :owner, 0)");
        }

        $stmt->bindValue(':domain_id', $zoneId, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $currentUserId, PDO::PARAM_INT);

        return $stmt->execute();
    }

    /**
     * Assign the current user as owner to every zone returned by
     * checkZonesHaveOwners().
     *
     * @param int $currentUserId The current user ID from UserContextService
     * @return array{assigned: int, failed: int}
     */
    public function fixAllZonesWithoutOwner(int $currentUserId): array
    {
        $orphans = $this->checkZonesHaveOwners()['data'];

        $assigned = 0;
        $failed = 0;
        foreach ($orphans as $zone) {
            $zoneId = (int)$zone['id'];
            try {
                if ($this->fixZoneWithoutOwner($zoneId, $currentUserId)) {
                    $assigned++;
                } else {
                    $failed++;
                }
            } catch (Exception $e) {
                $failed++;
            }
        }

        return ['assigned' => $assigned, 'failed' => $failed];
    }

    /**
     * Ask the report's own check again: the zone may have changed since the report was shown.
     */
    private function isStillSlaveWithoutMaster(int $zoneId): bool
    {
        if ($this->isApiBackend()) {
            // Read from PowerDNS, not the local mirror; a failed read is no match
            $zone = $this->backendProvider->getZoneById($zoneId);
            $report = $this->checkSlaveZonesHaveMasters($zone === null ? [] : [$zone]);
        } else {
            $report = $this->checkSlaveZonesHaveMasters();
        }

        return in_array($zoneId, array_map('intval', array_column($report['data'], 'id')), true);
    }

    /**
     * Delete a slave zone
     *
     * @param int $zoneId The zone ID to delete
     * @return bool Success status
     */
    public function deleteSlaveZone(int $zoneId): bool
    {
        if (!$this->isStillSlaveWithoutMaster($zoneId)) {
            return false;
        }

        if ($this->isApiBackend()) {
            // Delete DNS zone first, then metadata (so metadata survives if API fails)
            $zoneName = $this->backendProvider->getZoneNameById($zoneId) ?? '';
            if (!$this->backendProvider->deleteZone($zoneId, $zoneName)) {
                return false;
            }

            $this->db->beginTransaction();
            try {
                $stmt = $this->db->prepare("SELECT id FROM zones WHERE domain_id = :domain_id AND zone_name IS NOT NULL");
                $stmt->bindValue(':domain_id', $zoneId, PDO::PARAM_INT);
                $stmt->execute();
                SharedZoneIds::releaseIdsOpenedByRows($this->db, $stmt->fetchAll(PDO::FETCH_COLUMN), $this->logger);

                $stmt = $this->db->prepare("DELETE FROM zones_groups WHERE domain_id = :domain_id");
                $stmt->execute(['domain_id' => $zoneId]);

                foreach (['records_zone_templ', 'records_zone_templ_api'] as $table) {
                    $stmt = $this->db->prepare("DELETE FROM $table WHERE domain_id = :domain_id");
                    $stmt->execute(['domain_id' => $zoneId]);
                }

                SharedZoneIds::detachZoneHistory($this->db, $zoneId);

                $stmt = $this->db->prepare("DELETE FROM zones WHERE domain_id = :domain_id");
                $stmt->bindValue(':domain_id', $zoneId, PDO::PARAM_INT);
                $stmt->execute();

                $this->db->commit();
            } catch (Exception $e) {
                $this->db->rollBack();
                return false;
            }

            return true;
        }

        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $this->db->beginTransaction();
        try {
            SharedZoneIds::pointApiKeyScopesAtNoZone($this->db, $zoneId);

            DbRecordCommentRepository::purgeForZone($this->db, $this->tableNameService->getTable(PdnsTable::COMMENTS), $records_table, $zoneId);

            // Delete records
            $stmt = $this->db->prepare("DELETE FROM $records_table WHERE domain_id = :domain_id");
            $stmt->execute(['domain_id' => $zoneId]);

            // Delete group ownership associations
            $stmt = $this->db->prepare("DELETE FROM zones_groups WHERE domain_id = :domain_id");
            $stmt->execute(['domain_id' => $zoneId]);

            // Metadata and keys are keyed to the id, which SQLite reuses for the next zone
            $metadata_table = $this->tableNameService->getTable(PdnsTable::DOMAINMETADATA);
            $cryptokeys_table = $this->tableNameService->getTable(PdnsTable::CRYPTOKEYS);
            foreach ([$metadata_table, $cryptokeys_table, 'records_zone_templ', 'records_zone_templ_api'] as $table) {
                $stmt = $this->db->prepare("DELETE FROM $table WHERE domain_id = :domain_id");
                $stmt->execute(['domain_id' => $zoneId]);
            }

            SharedZoneIds::detachZoneHistory($this->db, $zoneId);

            // Delete zone ownership
            $stmt = $this->db->prepare("DELETE FROM zones WHERE domain_id = :domain_id");
            $stmt->bindValue(':domain_id', $zoneId, PDO::PARAM_INT);
            $stmt->execute();

            // Delete domain
            $stmt = $this->db->prepare("DELETE FROM $domains_table WHERE id = :id");
            $stmt->execute(['id' => $zoneId]);

            $this->db->commit();
            return true;
        } catch (Exception $e) {
            $this->db->rollBack();
            return false;
        }
    }

    /**
     * Delete an orphaned record
     *
     * @param int $recordId The record ID to delete
     * @return bool Success status
     */
    public function deleteOrphanedRecord(int $recordId): bool
    {
        // PowerDNS keeps every record in a zone in API mode, so a submitted id names a live record
        if ($this->isApiBackend()) {
            return false;
        }

        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        // Gate on the stored row: a stale or crafted id must not delete a record of a live zone
        $stmt = $this->db->prepare(
            "DELETE FROM $records_table WHERE id = :id
             AND NOT EXISTS (SELECT 1 FROM $domains_table d WHERE d.id = $records_table.domain_id)"
        );
        $stmt->bindValue(':id', $recordId, PDO::PARAM_INT);
        $stmt->execute();
        $deleted = $stmt->rowCount() > 0;

        if ($deleted) {
            $this->purgeComments([$recordId]);
            RecordManager::deleteRecordZoneTempl($this->db, $recordId);
        }

        return $deleted;
    }

    /** @param array<int|string> $recordIds */
    private function purgeComments(array $recordIds): void
    {
        DbRecordCommentRepository::purgeForRecords($this->db, $this->tableNameService->getTable(PdnsTable::COMMENTS), $recordIds);
    }

    /**
     * Fix duplicate SOA records by keeping only the first one
     *
     * @param int $zoneId The zone ID with duplicate SOA records
     * @return bool Success status
     */
    public function fixDuplicateSOA(int $zoneId): bool
    {
        if ($this->isApiBackend()) {
            $records = $this->backendProvider->getRecordsByZoneId($zoneId, 'SOA');
            if (count($records) <= 1) {
                return true;
            }
            // Keep the first, delete the rest
            array_shift($records);
            $fixed = true;
            foreach ($records as $r) {
                // API backend ids are encoded strings, which an int cast would turn into 0
                $recordId = $r['id'] ?? '';
                if ($recordId === '' || $recordId === 0) {
                    $fixed = false;
                    continue;
                }
                $fixed = $this->backendProvider->deleteRecord($recordId) && $fixed;
            }
            return $fixed;
        }

        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $zoneName = null;
        $this->db->beginTransaction();
        try {
            // Get all SOA records for this zone, ordered by ID
            $stmt = $this->db->prepare("SELECT id, name FROM $records_table WHERE domain_id = :zone_id AND type = 'SOA' ORDER BY id ASC");
            $stmt->execute(['zone_id' => $zoneId]);
            $soaRecords = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

            if (count($soaRecords) <= 1) {
                $this->db->commit();
                return true;
            }

            // Keep the lowest-id SOA at the apex; a stray one under another name is never the survivor
            $zoneName = $this->zoneNameById($zoneId);
            $apex = strtolower((string)$zoneName);
            $keep = array_key_first($soaRecords);
            foreach ($soaRecords as $id => $name) {
                if (strtolower((string)$name) === $apex) {
                    $keep = $id;
                    break;
                }
            }
            unset($soaRecords[$keep]);

            $ids = array_keys($soaRecords);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->db->prepare("DELETE FROM $records_table WHERE id IN ($placeholders)");
            $stmt->execute($ids);
            $this->purgeComments($ids);
            foreach ($ids as $id) {
                RecordManager::deleteRecordZoneTempl($this->db, $id);
            }

            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollBack();
            return false;
        }
        if ($zoneName !== null) {
            DnssecProviderFactory::rectifyAfterWrite($this->db, $this->config, $zoneName, null, $this->logger);
        }

        return true;
    }

    private function zoneNameById(int $zoneId): ?string
    {
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $stmt = $this->db->prepare("SELECT name FROM $domains_table WHERE id = :id");
        $stmt->bindValue(':id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();
        $name = $stmt->fetchColumn();

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * Create a default SOA record for a zone
     *
     * @param int $zoneId The zone ID to create SOA for
     * @return bool Success status
     */
    public function createDefaultSOA(int $zoneId): bool
    {
        if ($this->isApiBackend()) {
            $zoneName = $this->backendProvider->getZoneNameById($zoneId);
            if (!$zoneName) {
                return false;
            }

            $apex = DnsHelper::zoneApexName($zoneName);
            $primaryNs = 'ns1.' . $apex;
            $hostmaster = 'hostmaster.' . $apex;
            $serial = date('Ymd') . '01';

            $soaContent = sprintf(
                '%s %s %s 28800 7200 604800 86400',
                $primaryNs,
                $hostmaster,
                $serial
            );

            $recordId = $this->backendProvider->addRecordGetId($zoneId, $apex, 'SOA', $soaContent, 86400, 0);
            return $recordId !== null;
        }

        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        // Get zone name
        $stmt = $this->db->prepare("SELECT name FROM $domains_table WHERE id = :id");
        $stmt->execute(['id' => $zoneId]);
        $zoneName = $stmt->fetchColumn();

        if (!$zoneName) {
            return false;
        }

        // Get default nameservers from config or use defaults
        $primaryNs = 'ns1.' . $zoneName;
        $hostmaster = 'hostmaster.' . $zoneName;
        $serial = date('Ymd') . '01';

        // Create SOA content
        $soaContent = sprintf(
            '%s %s %s 28800 7200 604800 86400',
            $primaryNs,
            $hostmaster,
            $serial
        );

        // Insert SOA record
        $stmt = $this->db->prepare("
            INSERT INTO $records_table (domain_id, name, type, content, ttl, prio, disabled)
            VALUES (:domain_id, :name, 'SOA', :content, 86400, 0, 0)
        ");

        return $stmt->execute([
            'domain_id' => $zoneId,
            'name' => strtolower($zoneName),
            'content' => $soaContent
        ]);
    }
}
