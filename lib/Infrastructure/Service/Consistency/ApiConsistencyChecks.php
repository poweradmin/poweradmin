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

namespace Poweradmin\Infrastructure\Service\Consistency;

use Poweradmin\Infrastructure\Database\SharedZoneIds;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use Poweradmin\Domain\Port\TransactionInterface;
use Exception;
use PDO;
use Poweradmin\Domain\Port\ApiStatusInterface;
use Poweradmin\Domain\Service\Consistency\ConsistencyReport;
use Poweradmin\Domain\Service\Dns\DefaultSoaBuilder;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Port\ZoneReadBackendInterface;
use Poweradmin\Domain\Database\CanonicalZoneSql;
use Poweradmin\Domain\Repository\ZoneChangeRequestRepositoryInterface;
use Poweradmin\Infrastructure\Repository\AccountOwnerLookup;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Consistency checks for the API backend: zone and record state comes from the
 * PowerDNS API, ownership from the Poweradmin-native zones tables.
 *
 * Zones PowerDNS reports but Poweradmin has not synced yet carry id 0 and have no
 * local row; every per-zone check skips them until ZoneSyncService imports them.
 */
final class ApiConsistencyChecks extends AbstractConsistencyChecks
{
    private bool $recordReadFailed = false;

    /** @var array<string, true> Zones the current SOA report skipped because PowerDNS cannot deliver their body */
    private array $tooLargeToCheck = [];

    /** @var array<string, true> Zones skipped because their records could not be read */
    private array $unreadableToCheck = [];
    private ?TransactionInterface $transactionPort = null;
    /** @var array<int, string>|null */
    private ?array $zoneAccounts = null;

    public function __construct(
        private readonly PDO $db,
        private readonly DnsBackendProviderInterface $backend,
        private readonly ApiStatusInterface $apiStatus,
        ZoneOwnerRepair $ownerRepair,
        DefaultSoaBuilder $defaultSoa,
        ?AccountOwnerLookup $accountOwners = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        ?ZoneChangeRequestRepositoryInterface $changeRequests = null
    ) {
        parent::__construct($ownerRepair, $defaultSoa, $accountOwners, $changeRequests, $logger);
    }

    protected function nativeDb(): PDO
    {
        return $this->db;
    }

    /** The API backend keeps no domains table; the zones sync stores each zone's name in zones.zone_name. */
    protected function zoneNames(array $zoneIds): array
    {
        if ($zoneIds === []) {
            return [];
        }
        $stmt = $this->db->prepare("SELECT domain_id, zone_name FROM zones WHERE zone_name IS NOT NULL AND zone_name <> '' AND domain_id IN (" . implode(',', array_fill(0, count($zoneIds), '?')) . ")");
        $stmt->execute($zoneIds);

        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'zone_name', 'domain_id');
    }

    /**
     * Read from the PowerDNS zone list once per run, since "fix all" repairs zone after zone.
     */
    protected function zoneAccount(int $zoneId): ?string
    {
        if ($this->zoneAccounts === null) {
            $this->zoneAccounts = [];
            foreach ($this->backend->getZones(false) as $zone) {
                $this->zoneAccounts[(int)($zone['id'] ?? 0)] = (string)($zone['account'] ?? '');
            }
        }

        return $this->zoneAccounts[$zoneId] ?? null;
    }

    public function checkZonesHaveOwners(): array
    {
        return $this->ownerReport($this->backend->getZones());
    }

    public function checkZonesHaveCanonicalIds(): array
    {
        $stmt = $this->db->query(
            "SELECT id, zone_name, domain_id FROM zones
             WHERE (domain_id IS NULL OR domain_id = 0) AND zone_name IS NOT NULL
             ORDER BY id"
        );

        $stranded = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $stranded[] = ['id' => (int)$row['id'], 'name' => $row['zone_name'], 'domain_id' => $row['domain_id']];
        }

        return ConsistencyReport::build($stranded, _('All zones have a canonical ID'), 'warning', _('%d zones found without a canonical ID'));
    }

    /**
     * Zone ids a zone created here and a migrated zone share (see SharedZoneIds). Their
     * extra owners and group grants are ignored until the zones are separated.
     */
    public function checkSharedZoneIds(): array
    {
        $canonicalId = CanonicalZoneSql::canonicalIdColumn('', true);
        $names = $this->db->prepare("SELECT zone_name FROM zones WHERE zone_name IS NOT NULL AND $canonicalId = :id ORDER BY zone_name");
        $owners = $this->db->prepare("SELECT COUNT(*) FROM zones WHERE zone_name IS NULL AND domain_id = :id");
        $groups = $this->db->prepare("SELECT COUNT(*) FROM zones_groups WHERE domain_id = :id");

        $shared = [];
        foreach (SharedZoneIds::all($this->db) as $zoneId) {
            foreach ([$names, $owners, $groups] as $stmt) {
                $stmt->bindValue(':id', $zoneId, PDO::PARAM_INT);
                $stmt->execute();
            }
            $shared[] = [
                'id' => $zoneId,
                'names' => implode(', ', $names->fetchAll(PDO::FETCH_COLUMN)),
                'ignored_owners' => (int)$owners->fetchColumn(),
                'ignored_groups' => (int)$groups->fetchColumn(),
            ];
        }

        return ConsistencyReport::build($shared, _('No zone ID is shared by two zones'), 'warning', _('%d zone IDs are shared by two zones'));
    }

    /**
     * Group assignments made through the API before 4.6.0 hold the row id the zone list
     * reported. Only those whose id is a migrated zone's row id and no zone's canonical id are
     * listed: they certainly reach nothing. One that is also a canonical id cannot be told
     * apart from a correct assignment, so it is left out.
     */
    public function checkGroupGrantsOnRowIds(): array
    {
        $canonical = CanonicalZoneSql::canonicalIdColumn('r', true);
        $canonicalOther = CanonicalZoneSql::canonicalIdColumn('x', true);
        $stmt = $this->db->prepare(
            "SELECT zg.domain_id AS stored_id, ug.name AS group_name, r.zone_name AS row_zone
             FROM zones_groups zg
             INNER JOIN user_groups ug ON ug.id = zg.group_id
             INNER JOIN zones r ON r.id = zg.domain_id AND r.zone_name IS NOT NULL AND $canonical <> r.id
             WHERE NOT EXISTS (SELECT 1 FROM zones x WHERE x.zone_name IS NOT NULL AND $canonicalOther = zg.domain_id)
             ORDER BY ug.name, zg.domain_id"
        );
        $stmt->execute();

        $grants = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grants[] = [
                'id' => (int)$row['stored_id'],
                'group' => $row['group_name'],
                'row_zone' => $row['row_zone'],
            ];
        }

        return ConsistencyReport::build($grants, _('All group assignments use canonical zone IDs'), 'warning', _('%d group assignments use a zone row ID'));
    }

    public function checkZoneNamesDifferingInCase(): array
    {
        return $this->caseReport($this->backend->getZones());
    }

    /** Records sit behind the PowerDNS API in this mode, which this check cannot read or rewrite. */
    public function checkRecordNamesInLowercase(): array
    {
        return ConsistencyReport::allClear(_('All record names are stored in lowercase'));
    }

    public function fixRecordNameCase(int $recordId): bool
    {
        return false;
    }

    public function fixAllRecordNamesCase(): array
    {
        return ['fixed' => 0, 'failed' => 0];
    }

    public function checkSlaveZonesHaveMasters(): array
    {
        return $this->masterReport($this->backend->getZones());
    }

    /** PowerDNS owns record-zone integrity in API mode, so orphaned records cannot exist. */
    public function checkRecordsBelongToZones(): array
    {
        return ConsistencyReport::allClear(_('All records belong to existing zones'));
    }

    public function checkDuplicateSOARecords(): array
    {
        return $this->duplicateSoaReport($this->backend->getZones());
    }

    public function checkZonesWithoutSOA(): array
    {
        return $this->missingSoaReport($this->backend->getZones());
    }

    /**
     * The zone list is fetched once and shared by every check, so one transient
     * failure cannot make one check pass while another fails. The provider swallows
     * transport errors into an empty list; an empty list paired with a recorded API
     * error means an outage, and so does a failed per-zone record read.
     */
    public function runAllChecks(): ?array
    {
        $zones = $this->backend->getZones();
        if ($zones === [] && $this->apiStatus->getLastError() !== null) {
            return null;
        }

        $this->recordReadFailed = false;
        $this->tooLargeToCheck = [];
        $this->unreadableToCheck = [];
        $results = [
            'zones_have_owners' => $this->ownerReport($zones),
            'zones_have_canonical_ids' => $this->checkZonesHaveCanonicalIds(),
            'zones_have_names' => $this->checkZonesHaveNames(),
            'shared_zone_ids' => $this->checkSharedZoneIds(),
            'group_grants_on_row_ids' => $this->checkGroupGrantsOnRowIds(),
            'api_key_scopes_name_zones' => $this->checkApiKeyScopesNameZones(),
            'group_rows_of_deleted_groups' => $this->checkGroupRowsOfDeletedGroups(),
            'zone_names_differing_in_case' => $this->caseReport($zones),
            'record_names_in_lowercase' => $this->checkRecordNamesInLowercase(),
            'slave_zones_have_masters' => $this->masterReport($zones),
            'records_belong_to_zones' => $this->checkRecordsBelongToZones(),
            'duplicate_soa_records' => $this->duplicateSoaReport($zones),
            'zones_without_soa' => $this->missingSoaReport($zones),
        ];

        return $this->unlessARecordReadFailed($results);
    }

    public function fixZoneCanonicalId(int $zoneId): bool
    {
        if ($zoneId <= 0) {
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

    /** The zone sync names every zone it keeps, so API mode has nothing to report. */
    public function checkZonesHaveNames(): array
    {
        return ConsistencyReport::allClear(_('All zones are ready for the API backend'));
    }

    public function fixZoneName(int $zoneId): bool
    {
        return false;
    }

    /** New zones never take an id an API key restriction names (CanonicalZoneIdAllocator), so API mode has nothing to report. */
    public function checkApiKeyScopesNameZones(): array
    {
        return ConsistencyReport::allClear(_('All API key zone restrictions name an existing zone'));
    }

    public function fixApiKeyScopesOnMissingZone(int $zoneId): bool
    {
        return false;
    }

    public function fixAllApiKeyScopesOnMissingZones(): array
    {
        return ['fixed' => 0, 'failed' => 0];
    }

    public function fixAllZonesWithoutName(): array
    {
        return ['fixed' => 0, 'failed' => 0];
    }

    public function fixAllZonesWithCanonicalIdIssue(): array
    {
        return ConsistencyReport::repairEach(
            ConsistencyReport::findingIds($this->checkZonesHaveCanonicalIds()),
            fn(int $zoneId): bool => $this->fixZoneCanonicalId($zoneId),
            'fixed'
        );
    }

    /** Deletes the DNS zone first so the ownership rows survive a failed API call. */
    public function deleteSlaveZone(int $zoneId): bool
    {
        // The report may be old, so PowerDNS is asked again; an unreadable zone stays
        $zone = $this->backend->getZoneById($zoneId);
        if ($zone === null || !self::isSlaveWithoutMaster($zone)) {
            return false;
        }

        $zoneName = $this->backend->getZoneNameById($zoneId) ?? '';
        if (!$this->backend->deleteZone($zoneId, $zoneName)) {
            return false;
        }

        $this->transaction()->begin();
        try {
            // A shared id still belongs to the zone that keeps it, history included
            $shared = SharedZoneIds::isShared($this->db, $zoneId);
            $stmt = $this->db->prepare("SELECT id FROM zones WHERE domain_id = :domain_id AND zone_name IS NOT NULL");
            $stmt->bindValue(':domain_id', $zoneId, PDO::PARAM_INT);
            $stmt->execute();
            SharedZoneIds::releaseIdsOpenedByRows($this->db, $stmt->fetchAll(PDO::FETCH_COLUMN), $this->logger);
            if (!$shared) {
                SharedZoneIds::detachZoneHistory($this->db, $zoneId);
            }

            if (!$shared) {
                foreach (["records_zone_templ", "records_zone_templ_api"] as $table) {
                    $stmt = $this->db->prepare("DELETE FROM $table WHERE domain_id = :domain_id");
                    $stmt->execute(['domain_id' => $zoneId]);
                }
            }

            $stmt = $this->db->prepare("DELETE FROM zones_groups WHERE domain_id = :domain_id");
            $stmt->execute(['domain_id' => $zoneId]);

            $stmt = $this->db->prepare("DELETE FROM zones WHERE domain_id = :domain_id");
            $stmt->bindValue(':domain_id', $zoneId, PDO::PARAM_INT);
            $stmt->execute();

            $this->transaction()->commit();
            return true;
        } catch (Exception $e) {
            $this->transaction()->rollBack();
            return false;
        }
    }

    /** Nothing is ever reported as orphaned in API mode, so any id submitted here names a live record. */
    public function deleteOrphanedRecord(int $recordId): bool
    {
        return false;
    }

    public function fixDuplicateSOA(int $zoneId): bool
    {
        if ($this->backend->isZoneTooLarge($zoneId)) {
            return false;
        }
        $records = $this->backend->getRecordsByZoneId($zoneId, 'SOA');
        // A read that failed returns nothing, which must not pass as "no duplicates"
        if ($records === [] && $this->apiStatus->getLastError() !== null) {
            return false;
        }
        if (count($records) <= 1) {
            return true;
        }

        array_shift($records);
        $fixed = true;
        foreach ($records as $record) {
            // API backend ids are encoded strings, which an int cast would turn into 0
            $recordId = $record['id'] ?? '';
            if ($recordId === '' || $recordId === 0) {
                $fixed = false;
                continue;
            }
            $fixed = $this->backend->deleteRecord($recordId) && $fixed;
        }

        return $fixed;
    }

    public function createDefaultSOA(int $zoneId): bool
    {
        $zoneName = $this->backend->getZoneNameById($zoneId);
        if ($zoneName === null || $zoneName === '') {
            return false;
        }

        $recordId = $this->backend->addRecordGetId($zoneId, DnsHelper::zoneApexName($zoneName), 'SOA', $this->defaultSoa->content(), $this->defaultSoa->ttl(), 0);

        return $recordId !== null;
    }

    /** @param list<array<string, mixed>> $zones */
    private function caseReport(array $zones): array
    {
        $rows = array_map(static fn(array $zone): array => ['id' => $zone['id'] ?? 0, 'name' => (string)($zone['name'] ?? '')], $zones);

        return ConsistencyReport::build(
            $this->groupByLowerName($rows),
            _('No two zones differ only in letter case'),
            'warning',
            _('%d zone names are used in more than one letter case')
        );
    }

    /** @param list<array<string, mixed>> $zones */
    private function ownerReport(array $zones): array
    {
        $orphanedZones = [];
        foreach ($zones as $zone) {
            $zoneId = (int)($zone['id'] ?? 0);
            $zoneName = rtrim($zone['name'] ?? '', '.');
            if ($zoneId > 0 && !$this->hasOwnerOrGroup($zoneName)) {
                $orphanedZones[] = ['id' => $zoneId, 'name' => $zoneName, 'owner' => null];
            }
        }

        return ConsistencyReport::build($orphanedZones, _('All zones have owners'), 'warning', _('%d zones found without owners'));
    }

    /**
     * A zone may have several zones rows (one per direct owner) plus zones_groups
     * entries, all keyed by the canonical id of the row unique by zone_name.
     */
    private function hasOwnerOrGroup(string $zoneName): bool
    {
        $canonicalId = CanonicalZoneSql::canonicalIdColumn('c', $this->backend->allocatesZoneIdsLocally());
        $stmt = $this->db->prepare(
            "SELECT
                (SELECT COUNT(*) FROM zones z
                 WHERE (z.id = c.id OR z.domain_id = $canonicalId)
                   AND z.owner IS NOT NULL AND z.owner <> 0) AS owner_count,
                (SELECT COUNT(*) FROM zones_groups zg
                 INNER JOIN user_groups ug ON ug.id = zg.group_id
                 WHERE zg.domain_id = $canonicalId) AS group_count
             FROM zones c
             WHERE c.zone_name = ? AND c.zone_name IS NOT NULL
             LIMIT 1"
        );
        $stmt->execute([$zoneName]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false && ((int)($row['owner_count'] ?? 0) > 0 || (int)($row['group_count'] ?? 0) > 0);
    }

    /** @param list<array<string, mixed>> $zones */
    private function masterReport(array $zones): array
    {
        $slavesWithoutMaster = [];
        foreach ($zones as $zone) {
            if (self::isSlaveWithoutMaster($zone)) {
                $slavesWithoutMaster[] = [
                    'id' => (int)($zone['id'] ?? 0),
                    'name' => rtrim($zone['name'] ?? '', '.'),
                    'master' => $zone['master'] ?? '',
                ];
            }
        }

        return ConsistencyReport::build(
            $slavesWithoutMaster,
            _('All slave zones have master IP addresses'),
            'warning',
            _('%d slave zones found without master IP addresses')
        );
    }

    /** @param array<string, mixed> $zone */
    private static function isSlaveWithoutMaster(array $zone): bool
    {
        $master = $zone['master'] ?? '';

        return strtoupper($zone['type'] ?? '') === 'SLAVE' && (empty($master) || $master === '0.0.0.0');
    }

    /** @param list<array<string, mixed>> $zones */
    private function duplicateSoaReport(array $zones): array
    {
        $this->tooLargeToCheck = [];
        $this->unreadableToCheck = [];
        $duplicateSOA = [];
        foreach ($zones as $zone) {
            $zoneId = (int)($zone['id'] ?? 0);
            if ($zoneId <= 0) {
                continue;
            }
            $soaCount = count($this->soaRecords($zoneId, (string)($zone['name'] ?? '')) ?? []);
            if ($soaCount > 1) {
                $duplicateSOA[] = ['zone_id' => $zoneId, 'zone_name' => rtrim($zone['name'] ?? '', '.'), 'soa_count' => $soaCount];
            }
        }

        return $this->withSkipped(ConsistencyReport::build($duplicateSOA, _('No duplicate SOA records found'), 'error', _('%d zones have duplicate SOA records')));
    }

    /** @param list<array<string, mixed>> $zones */
    private function missingSoaReport(array $zones): array
    {
        $this->tooLargeToCheck = [];
        $this->unreadableToCheck = [];
        $zonesWithoutSOA = [];
        foreach ($zones as $zone) {
            $kind = strtoupper($zone['type'] ?? '');
            $zoneId = (int)($zone['id'] ?? 0);
            if (($kind !== 'MASTER' && $kind !== 'NATIVE') || $zoneId <= 0) {
                continue;
            }
            if ($this->soaRecords($zoneId, (string)($zone['name'] ?? '')) === []) {
                $zonesWithoutSOA[] = ['id' => $zoneId, 'name' => rtrim($zone['name'] ?? '', '.'), 'type' => $kind];
            }
        }

        return $this->withSkipped(ConsistencyReport::build($zonesWithoutSOA, _('All zones have SOA records'), 'error', _('%d zones found without SOA records')));
    }

    /**
     * The provider swallows a failed per-zone read into an empty list, but records
     * the failure and clears it on success; an error right after the call means this
     * read failed and the empty result must not be trusted as "no records".
     * A zone PowerDNS cannot deliver (marked before, or timing out now) is skipped and listed.
     *
     * @return array|null Null when the zone was skipped
     */
    private function soaRecords(int $zoneId, string $zoneName): ?array
    {
        if ($this->backend->isZoneTooLarge($zoneId)) {
            $this->skipZone($zoneId, $zoneName);
            return null;
        }

        // A zone answered from a held body leaves an older error in place, so records found
        // outweigh an error that did not change; an empty result with any error is distrusted
        $before = $this->apiStatus->getLastError();
        $records = $this->backend->getRecordsByZoneId($zoneId, 'SOA');
        $after = $this->apiStatus->getLastError();
        if ($after !== null && ($after !== $before || $records === [])) {
            // The read itself may have marked the zone, so ask again
            if ($this->markedTooLarge($zoneId)) {
                $this->skipZone($zoneId, $zoneName);
                return null;
            }
            $this->recordReadFailed = true;
        }

        return $records;
    }

    /** Notes why a marked zone was not read: a confirmed size or time limit, or a read that failed. */
    private function skipZone(int $zoneId, string $zoneName): void
    {
        $name = rtrim($zoneName, '.');
        if ($this->backend->nameLookupReason($zoneId) === ZoneReadBackendInterface::LOOKUP_FAILED) {
            $this->unreadableToCheck[$name] = true;
        } else {
            $this->tooLargeToCheck[$name] = true;
        }
    }

    private function markedTooLarge(int $zoneId): bool
    {
        return $this->backend->isZoneTooLarge($zoneId);
    }

    /**
     * @param array{status: string, message: string, data: array} $report
     * @return array{status: string, message: string, data: array}
     */
    private function withSkipped(array $report): array
    {
        if ($this->tooLargeToCheck !== []) {
            $report['message'] .= ' - ' . sprintf(_('Skipped, too large to check: %s'), implode(', ', array_keys($this->tooLargeToCheck)));
        }

        if ($this->unreadableToCheck !== []) {
            $report['message'] .= ' - ' . sprintf(_('Skipped, records could not be read from the PowerDNS API: %s'), implode(', ', array_keys($this->unreadableToCheck)));
        }

        return $report;
    }

    /**
     * @param array<string, array{status: string, message: string, data: array}> $results
     * @return array<string, array{status: string, message: string, data: array}>|null
     */
    private function unlessARecordReadFailed(array $results): ?array
    {
        return $this->recordReadFailed ? null : $results;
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
