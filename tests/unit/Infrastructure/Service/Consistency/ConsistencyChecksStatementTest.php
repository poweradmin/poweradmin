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

namespace Poweradmin\Tests\Unit\Infrastructure\Service\Consistency;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Poweradmin\Domain\Port\ZoneReadBackendInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Infrastructure\Session\ApiStatusService;
use Poweradmin\Domain\Port\ApiStatusInterface;
use Poweradmin\Domain\Service\Consistency\ConsistencyCheckerInterface;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Service\Dns\DefaultSoaBuilder;
use Poweradmin\Domain\Database\TableNameService;
use Poweradmin\Infrastructure\Service\Consistency\ApiConsistencyChecks;
use Poweradmin\Infrastructure\Service\Consistency\SqlConsistencyChecks;
use Poweradmin\Infrastructure\Service\Consistency\ZoneOwnerRepair;
use Poweradmin\Infrastructure\Session\ArraySession;

/**
 * Runs the SQL-mode and API-mode owner checks against a real SQLite schema, plus the
 * API outage guards and too-large handling with a stubbed PowerDNS backend.
 */
#[CoversClass(SqlConsistencyChecks::class)]
#[CoversClass(ApiConsistencyChecks::class)]
class ConsistencyChecksStatementTest extends TestCase
{
    private ArraySession $session;

    private PDO $db;
    private ConfigurationInterface&MockObject $config;

    protected function setUp(): void
    {
        $this->session = new ArraySession();
        parent::setUp();
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec((string)file_get_contents(dirname(__DIR__, 5) . '/sql/poweradmin-sqlite-db-structure.sql'));
        $this->db->exec("CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT NOT NULL, type TEXT NOT NULL DEFAULT 'NATIVE')");
        $this->config = $this->createMock(ConfigurationInterface::class);
        // TableNameService asks the config for pdns_db_name; default to no prefix.
        $this->config->method('get')->willReturnCallback(
            fn(string $section, string $key, mixed $default = null) => $default
        );
        // ApiStatusService is session-backed; start each test with a clean slate.
        (new ApiStatusService($this->session))->clearError();
    }

    protected function tearDown(): void
    {
        (new ApiStatusService($this->session))->clearError();
        parent::tearDown();
    }

    private function apiBackend(array $zones): DnsBackendProviderInterface&MockObject
    {
        $backend = $this->createMock(DnsBackendProviderInterface::class);
        $backend->method('getZones')->willReturn($zones);
        $backend->method('allocatesZoneIdsLocally')->willReturn(true);
        return $backend;
    }

    /** A zones row of the API backend: the zone itself, keyed by its canonical id. */
    private function addApiZone(int $id, string $name, ?int $owner = 1): void
    {
        $stmt = $this->db->prepare('INSERT INTO zones (id, domain_id, owner, zone_name) VALUES (?, ?, ?, ?)');
        $stmt->execute([$id, $id, $owner, $name]);
    }

    private function zoneRowCount(): int
    {
        return (int)$this->db->query('SELECT COUNT(*) FROM zones')->fetchColumn();
    }

    private function sqlChecks(): ConsistencyCheckerInterface
    {
        return new SqlConsistencyChecks($this->db, new TableNameService($this->config), new ZoneOwnerRepair($this->db), new DefaultSoaBuilder($this->config));
    }

    private function apiChecks(DnsBackendProviderInterface $backend, ?ApiStatusInterface $apiStatus = null): ConsistencyCheckerInterface
    {
        return new ApiConsistencyChecks($this->db, $backend, $apiStatus ?? new ApiStatusService($this->session), new ZoneOwnerRepair($this->db), new DefaultSoaBuilder($this->config));
    }

    private function addDomain(int $id, string $name): void
    {
        $this->db->prepare('INSERT INTO domains (id, name) VALUES (?, ?)')->execute([$id, $name]);
    }

    private function addGroup(int $id): void
    {
        $this->db->exec("INSERT INTO user_groups (id, name, perm_templ) VALUES ($id, 'group$id', 1)");
    }

    #[Test]
    public function sqlBackendReportsZonesWithoutAnyDirectOwnerOrGroup(): void
    {
        $this->addGroup(50);
        $this->addDomain(1, 'owned.example.com');
        $this->addDomain(2, 'grouped.example.com');
        $this->addDomain(3, 'zero-owner.example.com');
        $this->addDomain(4, 'null-owner.example.com');
        $this->addDomain(5, 'deleted-group.example.com');
        $this->addDomain(6, 'no-zones-row.example.com');
        $this->db->exec('INSERT INTO zones (domain_id, owner) VALUES (1, 2), (2, NULL), (3, 0), (4, NULL), (5, NULL)');
        $this->db->exec('INSERT INTO zones_groups (domain_id, group_id) VALUES (2, 50), (5, 99)');

        $result = $this->sqlChecks()->checkZonesHaveOwners();

        $this->assertSame('warning', $result['status']);
        $names = array_column($result['data'], 'name');
        sort($names);
        $this->assertSame(['deleted-group.example.com', 'no-zones-row.example.com', 'null-owner.example.com', 'zero-owner.example.com'], $names);
        $byName = array_column($result['data'], null, 'name');
        $this->assertSame(3, $byName['zero-owner.example.com']['id']);
        $this->assertNull($byName['zero-owner.example.com']['owner']);
    }

    #[Test]
    public function sqlBackendReportsSuccessWhenEveryZoneHasAnOwnerOrGroup(): void
    {
        $this->addGroup(50);
        $this->addDomain(1, 'owned.example.com');
        $this->addDomain(2, 'grouped.example.com');
        $this->db->exec('INSERT INTO zones (domain_id, owner) VALUES (1, 2), (2, NULL)');
        $this->db->exec('INSERT INTO zones_groups (domain_id, group_id) VALUES (2, 50)');

        $result = $this->sqlChecks()->checkZonesHaveOwners();

        $this->assertSame('success', $result['status']);
        $this->assertSame([], $result['data']);
    }

    #[Test]
    public function apiBackendTreatsZoneWithGroupOwnershipAsHealthy(): void
    {
        $this->addGroup(50);
        $this->addApiZone(7, 'group-only.example.com', null);
        $this->db->exec('INSERT INTO zones_groups (domain_id, group_id) VALUES (7, 50)');

        $result = $this->apiChecks($this->apiBackend([['id' => 7, 'name' => 'group-only.example.com.']]))->checkZonesHaveOwners();

        $this->assertSame('success', $result['status']);
        $this->assertSame([], $result['data']);
    }

    #[Test]
    public function apiBackendTreatsZoneWithDirectOwnerAsHealthy(): void
    {
        // The zone row has no owner of its own; an extra ownership row keyed by its id does
        $this->addApiZone(11, 'user-owned.example.com', null);
        $this->db->exec('INSERT INTO zones (domain_id, owner, zone_name) VALUES (11, 2, NULL)');

        $result = $this->apiChecks($this->apiBackend([['id' => 11, 'name' => 'user-owned.example.com.']]))->checkZonesHaveOwners();

        $this->assertSame('success', $result['status']);
    }

    #[Test]
    public function apiBackendFlagsZoneWithNeitherOwnerNorGroup(): void
    {
        $this->addApiZone(99, 'orphan.example.com', null);
        $this->addApiZone(98, 'owned.example.com', 1);

        $result = $this->apiChecks($this->apiBackend([
            ['id' => 99, 'name' => 'orphan.example.com.'],
            ['id' => 98, 'name' => 'owned.example.com.'],
        ]))->checkZonesHaveOwners();

        $this->assertSame('warning', $result['status']);
        $this->assertCount(1, $result['data']);
        $this->assertSame(99, $result['data'][0]['id']);
        $this->assertSame('orphan.example.com', $result['data'][0]['name']);
    }

    #[Test]
    public function apiBackendIgnoresAGroupWhoseGroupWasDeleted(): void
    {
        $this->addApiZone(7, 'stale-group.example.com', null);
        $this->db->exec('INSERT INTO zones_groups (domain_id, group_id) VALUES (7, 99)');

        $result = $this->apiChecks($this->apiBackend([['id' => 7, 'name' => 'stale-group.example.com.']]))->checkZonesHaveOwners();

        $this->assertSame('warning', $result['status']);
    }

    #[Test]
    public function apiBackendSkipsUnsyncedZoneInOwnerCheck(): void
    {
        // A zone PowerDNS reports but Poweradmin has not synced yet has id 0 and no
        // local row; it must not be flagged as an orphan.
        $backend = $this->apiBackend([['id' => 0, 'name' => 'unsynced.example.com.']]);

        $result = $this->apiChecks($backend)->checkZonesHaveOwners();

        $this->assertSame('success', $result['status']);
        $this->assertSame([], $result['data']);
    }

    #[Test]
    public function fixZoneWithoutOwnerRejectsUnsyncedZone(): void
    {
        // domain_id 0 would insert a dangling zones row; the guard must refuse it.
        $this->assertFalse($this->sqlChecks()->fixZoneWithoutOwner(0, 1));
        $this->assertSame(0, $this->zoneRowCount());
    }

    #[Test]
    public function runAllChecksReturnsNullWhenZoneListUnavailable(): void
    {
        // getZones() swallows an API outage into an empty list but records the error.
        $backend = $this->apiBackend([]);
        (new ApiStatusService($this->session))->recordError('connection refused', ['endpoint' => 'zones']);

        $service = $this->apiChecks($backend);

        $this->assertNull($service->runAllChecks());
    }

    #[Test]
    public function runAllChecksReturnsNullWhenPerZoneReadFails(): void
    {
        $backend = $this->apiBackend([['id' => 5, 'name' => 'z.example.com.', 'type' => 'NATIVE']]);
        // Zone has an owner, so the ownership check passes...
        $this->addApiZone(5, 'z.example.com');

        // ...but the per-zone SOA read fails and is swallowed into an empty list.
        $backend->method('getRecordsByZoneId')->willReturnCallback(function () {
            (new ApiStatusService($this->session))->recordError('502 Bad Gateway', ['endpoint' => 'zone']);
            return [];
        });

        $service = $this->apiChecks($backend);

        $this->assertNull($service->runAllChecks());
    }

    /** Every zone the backend lists has a direct owner, so only the SOA reads decide the report. */
    private function healthyDbStubs(): void
    {
        foreach ([[5, 'huge.example.com'], [6, 'normal.example.com'], [7, 'other.example.com']] as [$id, $name]) {
            $this->addApiZone($id, $name);
        }
    }

    #[Test]
    public function aZoneAlreadyMarkedTooLargeIsSkippedAndListedWhileOthersAreChecked(): void
    {
        $backend = $this->apiBackend([
            ['id' => 5, 'name' => 'huge.example.com.', 'type' => 'NATIVE'],
            ['id' => 6, 'name' => 'normal.example.com.', 'type' => 'NATIVE'],
        ]);
        $this->healthyDbStubs();
        $backend->method('isZoneTooLarge')->willReturnCallback(static fn(int $id): bool => $id === 5);
        $backend->expects($this->exactly(2))->method('getRecordsByZoneId')->with(6, 'SOA')->willReturn([
            ['id' => 'a', 'type' => 'SOA'],
            ['id' => 'b', 'type' => 'SOA'],
        ]);

        $results = $this->apiChecks($backend)->runAllChecks();

        $this->assertIsArray($results);
        $this->assertStringContainsString('Skipped, too large to check: huge.example.com', $results['zones_without_soa']['message']);
        $this->assertStringContainsString('Skipped, too large to check: huge.example.com', $results['duplicate_soa_records']['message']);
        $this->assertSame([], $results['zones_without_soa']['data']);
        $this->assertSame([6], array_column($results['duplicate_soa_records']['data'], 'zone_id'), 'a stray or duplicate SOA is found again in a normal zone');
    }

    #[Test]
    public function aZoneMarkedAfterAFailedReadIsListedAsUnreadableNotAsTooLarge(): void
    {
        $backend = $this->apiBackend([
            ['id' => 5, 'name' => 'broken.example.com.', 'type' => 'NATIVE'],
            ['id' => 6, 'name' => 'huge.example.com.', 'type' => 'NATIVE'],
        ]);
        $this->healthyDbStubs();
        $backend->method('isZoneTooLarge')->willReturnCallback(static fn(int $id): bool => in_array($id, [5, 6], true));
        $backend->method('nameLookupReason')->willReturnCallback(
            static fn(int $id): string => $id === 5 ? ZoneReadBackendInterface::LOOKUP_FAILED : ZoneReadBackendInterface::LOOKUP_TOO_LARGE
        );

        $results = $this->apiChecks($backend)->runAllChecks();

        $this->assertIsArray($results);
        $message = $results['duplicate_soa_records']['message'];
        $this->assertStringContainsString('Skipped, records could not be read from the PowerDNS API: broken.example.com', $message);
        $this->assertStringContainsString('Skipped, too large to check: huge.example.com', $message);
        $this->assertStringNotContainsString('too large to check: broken', $message);
    }

    #[Test]
    public function eachSoaReportListsOnlyTheZonesItSkipped(): void
    {
        // The missing-SOA report never looks at secondary zones, so it must not list one
        $backend = $this->apiBackend([
            ['id' => 5, 'name' => 'huge-secondary.example.com.', 'type' => 'SLAVE'],
            ['id' => 6, 'name' => 'normal.example.com.', 'type' => 'NATIVE'],
        ]);
        $this->healthyDbStubs();
        $backend->method('isZoneTooLarge')->willReturnCallback(static fn(int $id): bool => $id === 5);
        $backend->method('getRecordsByZoneId')->willReturn([['id' => 'a', 'type' => 'SOA']]);
        $service = $this->apiChecks($backend);

        $results = $service->runAllChecks();

        $this->assertIsArray($results);
        $this->assertStringContainsString('Skipped, too large to check: huge-secondary.example.com', $results['duplicate_soa_records']['message']);
        $this->assertStringNotContainsString('Skipped', $results['zones_without_soa']['message']);
        $this->assertStringNotContainsString('Skipped', $service->checkZonesWithoutSOA()['message'], 'a single check does not inherit an earlier run');
    }

    #[Test]
    public function aZoneThatTimesOutDuringTheRunIsSkippedInsteadOfFailingTheRun(): void
    {
        $backend = $this->apiBackend([['id' => 5, 'name' => 'slow.example.com.', 'type' => 'NATIVE']]);
        $this->healthyDbStubs();
        $marked = false;
        $backend->method('isZoneTooLarge')->willReturnCallback(function () use (&$marked): bool {
            return $marked;
        });
        $backend->method('getRecordsByZoneId')->willReturnCallback(function () use (&$marked): array {
            $marked = true;
            (new ApiStatusService($this->session))->recordError('PowerDNS API request timed out', ['endpoint' => 'zone']);
            return [];
        });

        $results = $this->apiChecks($backend)->runAllChecks();

        $this->assertIsArray($results);
        $this->assertStringContainsString('slow.example.com', $results['zones_without_soa']['message']);
        $this->assertSame([], $results['zones_without_soa']['data'], 'no "without SOA" finding for a zone that was not read');
    }

    #[Test]
    public function aSkippedZonesLeftoverErrorDoesNotFailTheNextNormalZone(): void
    {
        $backend = $this->apiBackend([
            ['id' => 6, 'name' => 'normal.example.com.', 'type' => 'NATIVE'],
            ['id' => 5, 'name' => 'slow.example.com.', 'type' => 'NATIVE'],
        ]);
        $this->healthyDbStubs();
        $state = new class {
            public bool $marked = false;
        };
        $backend->method('isZoneTooLarge')->willReturnCallback(function (int $id) use ($state): bool {
            return $id === 5 && $state->marked;
        });
        // The normal zone is answered from a held body, so its read never clears an old error
        $backend->method('getRecordsByZoneId')->willReturnCallback(function (int $id) use ($state): array {
            if ($id === 5) {
                $state->marked = true;
                (new ApiStatusService($this->session))->recordError('PowerDNS API request timed out', ['endpoint' => 'zone']);
                return [];
            }
            return [['id' => 'enc', 'type' => 'SOA']];
        });

        $results = $this->apiChecks($backend)->runAllChecks();

        $this->assertIsArray($results);
        $this->assertSame([], $results['zones_without_soa']['data']);
        $this->assertStringContainsString('slow.example.com', $results['zones_without_soa']['message']);
    }

    #[Test]
    public function fixDuplicateSoaRefusesATooLargeZoneWithoutReadingIt(): void
    {
        $backend = $this->apiBackend([]);
        $backend->method('isZoneTooLarge')->willReturn(true);
        $backend->expects($this->never())->method('getRecordsByZoneId');

        $this->assertFalse($this->apiChecks($backend)->fixDuplicateSOA(5));
    }

    #[Test]
    public function fixDuplicateSoaDoesNotReportSuccessWhenItsOwnReadFailed(): void
    {
        $backend = $this->apiBackend([]);
        $backend->method('getRecordsByZoneId')->willReturnCallback(function (): array {
            (new ApiStatusService($this->session))->recordError('PowerDNS API request timed out', ['endpoint' => 'zone']);
            return [];
        });

        $this->assertFalse($this->apiChecks($backend)->fixDuplicateSOA(5));
    }

    #[Test]
    public function runAllChecksReturnsResultsWhenApiHealthy(): void
    {
        $backend = $this->apiBackend([['id' => 5, 'name' => 'z.example.com.', 'type' => 'NATIVE']]);
        $this->addApiZone(5, 'z.example.com');

        // SOA read succeeds (one SOA record), leaving no recorded API error.
        $backend->method('getRecordsByZoneId')->willReturn([
            ['id' => 'enc', 'type' => 'SOA'],
        ]);

        $service = $this->apiChecks($backend);
        $results = $service->runAllChecks();

        $this->assertIsArray($results);
        $this->assertArrayHasKey('zones_have_owners', $results);
        $this->assertArrayHasKey('zones_have_canonical_ids', $results);
        $this->assertArrayHasKey('zones_without_soa', $results);
    }

    #[Test]
    public function injectedApiStatusPortDecidesZoneListOutage(): void
    {
        $backend = $this->apiBackend([]);
        $apiStatus = $this->createMock(ApiStatusInterface::class);
        $apiStatus->method('getLastError')->willReturn(['message' => 'down', 'context' => [], 'timestamp' => 1]);

        $service = $this->apiChecks($backend, $apiStatus);

        // The session holds no error; only the injected port reports the outage.
        $this->assertNull($service->runAllChecks());
    }

    #[Test]
    public function injectedApiStatusPortDecidesPerZoneReadFailure(): void
    {
        $backend = $this->apiBackend([['id' => 5, 'name' => 'z.example.com.', 'type' => 'NATIVE']]);
        $this->addApiZone(5, 'z.example.com');
        $backend->method('getRecordsByZoneId')->willReturn([]);

        // The zone list is non-empty so the outage guard never asks; the per-zone read does.
        $apiStatus = $this->createMock(ApiStatusInterface::class);
        $apiStatus->method('getLastError')->willReturn(['message' => '502 Bad Gateway', 'context' => [], 'timestamp' => 1]);

        $service = $this->apiChecks($backend, $apiStatus);

        $this->assertNull($service->runAllChecks());
    }
}
