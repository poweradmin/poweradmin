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

namespace Poweradmin\Tests\Unit\Domain\Service;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\ZoneOverlapService;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;

#[CoversClass(ZoneOverlapService::class)]
class ZoneOverlapServiceTest extends TestCase
{
    private const USER_ID = 2;

    /**
     * @param array<array{id:int,name:string}> $ancestorRows zones matched by the ancestor IN lookup
     * @param array<array{id:int,name:string}> $descendantRows zones matched by the descendant LIKE lookup
     * @param list<int> $ownedZoneIds domain ids the user owns
     */
    /** @var list<string> SQL strings prepared during the last makeService() run */
    private array $preparedSql = [];

    private function makeService(
        array $ancestorRows = [],
        array $descendantRows = [],
        array $ownedZoneIds = [],
        bool $isAdmin = false,
        bool $checkEnabled = true,
        string $backend = 'sql',
        array $unownedZoneIds = []
    ): ZoneOverlapService {
        $this->preparedSql = [];

        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(
            function (string $group, string $key, $default = null) use ($checkEnabled, $backend) {
                if ($group === 'dns' && $key === 'parent_zone_ownership_check') {
                    return $checkEnabled;
                }
                if ($group === 'dns' && $key === 'backend') {
                    return $backend;
                }
                if ($group === 'database' && $key === 'pdns_db_name') {
                    return null;
                }
                return $default;
            }
        );

        $permission = $this->createMock(ApiPermissionService::class);
        $permission->method('userHasPermission')->willReturn($isAdmin);
        $permission->method('userOwnsZone')->willReturnCallback(
            fn(int $userId, int $zoneId): bool => in_array($zoneId, $ownedZoneIds, true)
        );

        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturnCallback(function (string $sql) use ($ancestorRows, $descendantRows, $unownedZoneIds) {
            $this->preparedSql[] = $sql;
            if (str_contains($sql, 'zones_groups.domain_id')) {
                $zoneId = 0;
                $stmt = $this->createMock(PDOStatement::class);
                $stmt->method('bindValue')->willReturnCallback(function ($param, $value) use (&$zoneId) {
                    $zoneId = (int)$value;
                    return true;
                });
                $stmt->method('execute')->willReturn(true);
                $stmt->method('fetchColumn')->willReturnCallback(
                    function () use (&$zoneId, $unownedZoneIds) {
                        return in_array($zoneId, $unownedZoneIds, true) ? 0 : 1;
                    }
                );
                return $stmt;
            }
            if (str_contains($sql, ' IN (')) {
                return $this->statementReturning($ancestorRows);
            }
            if (str_contains($sql, 'LIKE')) {
                return $this->statementReturning($descendantRows);
            }
            return $this->statementReturning([]);
        });

        return new ZoneOverlapService($db, $config, $permission);
    }

    /**
     * @param array<array{id:int,name:string}> $rows
     */
    private function statementReturning(array $rows): PDOStatement
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturnOnConsecutiveCalls(...[...$rows, false]);
        return $stmt;
    }

    public function testBlocksChildZoneUnderParentOwnedByAnother(): void
    {
        $service = $this->makeService(ancestorRows: [['id' => 14, 'name' => 'a.com']]);

        $this->assertSame('a.com', $service->findConflictingZone('b.a.com', self::USER_ID));
    }

    public function testAllowsChildZoneUnderParentOwnedBySelf(): void
    {
        $service = $this->makeService(
            ancestorRows: [['id' => 14, 'name' => 'a.com']],
            ownedZoneIds: [14]
        );

        $this->assertNull($service->findConflictingZone('b.a.com', self::USER_ID));
    }

    public function testAllowsZoneWithNoOverlap(): void
    {
        $service = $this->makeService();

        $this->assertNull($service->findConflictingZone('standalone.com', self::USER_ID));
    }

    public function testClosestParentDecides(): void
    {
        // Both ancestors exist; the more-specific one owned by another user wins.
        $service = $this->makeService(
            ancestorRows: [['id' => 99, 'name' => 'com'], ['id' => 14, 'name' => 'a.com']],
            ownedZoneIds: [99]
        );

        $this->assertSame('a.com', $service->findConflictingZone('b.a.com', self::USER_ID));
    }

    public function testAncestorMatchIsCaseInsensitive(): void
    {
        // A case-insensitive collation can return a mixed-case row for the
        // lowercased lookup; it must still be detected.
        $service = $this->makeService(ancestorRows: [['id' => 14, 'name' => 'A.CoM']]);

        $this->assertSame('a.com', $service->findConflictingZone('b.a.com', self::USER_ID));
    }

    public function testViewVariantOfAParentCountsAsThatParent(): void
    {
        $service = $this->makeService(ancestorRows: [['id' => 14, 'name' => 'corp.example..internal']]);

        $this->assertSame('corp.example', $service->findConflictingZone('host.corp.example', self::USER_ID));
    }

    public function testParentWithVariantOwnedByAnotherUserIsRefused(): void
    {
        $service = $this->makeService(
            ancestorRows: [['id' => 14, 'name' => 'corp.example'], ['id' => 15, 'name' => 'corp.example..internal']],
            ownedZoneIds: [14]
        );

        $this->assertSame('corp.example', $service->findConflictingZone('host.corp.example', self::USER_ID));
    }

    public function testParentWithAllVariantsOwnedIsAllowed(): void
    {
        $service = $this->makeService(
            ancestorRows: [['id' => 14, 'name' => 'corp.example'], ['id' => 15, 'name' => 'corp.example..internal']],
            ownedZoneIds: [14, 15]
        );

        $this->assertNull($service->findConflictingZone('host.corp.example', self::USER_ID));
    }

    public function testOwnVariantDoesNotHideForeignGrandparent(): void
    {
        $service = $this->makeService(
            ancestorRows: [['id' => 15, 'name' => 'corp.example..internal'], ['id' => 20, 'name' => 'example']],
            ownedZoneIds: [15]
        );

        $this->assertSame('example', $service->findConflictingZone('host.corp.example', self::USER_ID));
    }

    public function testUnownedVariantDoesNotHideForeignGrandparent(): void
    {
        $service = $this->makeService(
            ancestorRows: [['id' => 15, 'name' => 'corp.example..internal'], ['id' => 20, 'name' => 'example']],
            unownedZoneIds: [15]
        );

        $this->assertSame('example', $service->findConflictingZone('host.corp.example', self::USER_ID));
    }

    public function testBaseOwnerIsNotBlockedByUnownedVariant(): void
    {
        $service = $this->makeService(
            ancestorRows: [['id' => 14, 'name' => 'corp.example'], ['id' => 15, 'name' => 'corp.example..internal']],
            ownedZoneIds: [14],
            unownedZoneIds: [15]
        );

        $this->assertNull($service->findConflictingZone('sub.corp.example', self::USER_ID));
    }

    public function testVariantSyncedWithOwnerZeroDoesNotBlockTheBaseOwnerAgainstARealDatabase(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT, type TEXT)');
        $db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_name TEXT)');
        $db->exec('CREATE TABLE zones_groups (id INTEGER PRIMARY KEY, domain_id INTEGER, group_id INTEGER)');
        $db->exec("INSERT INTO domains (id, name, type) VALUES (1, 'corp.example', 'NATIVE'), (2, 'corp.example..internal', 'NATIVE')");
        // Zone sync stores zones it finds in PowerDNS with owner 0, meaning nobody owns them.
        $db->exec('INSERT INTO zones (domain_id, owner) VALUES (1, 20), (2, 0)');

        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(function ($group, $key, $default = null) {
            if ($group === 'dns' && $key === 'parent_zone_ownership_check') {
                return true;
            }
            if ($group === 'dns' && $key === 'backend') {
                return 'sql';
            }
            if ($group === 'database' && $key === 'type') {
                return 'sqlite';
            }
            if ($group === 'database' && $key === 'pdns_db_name') {
                return null;
            }
            return $default;
        });
        $permission = $this->createMock(ApiPermissionService::class);
        $permission->method('userHasPermission')->willReturn(false);
        $permission->method('userOwnsZone')->willReturnCallback(fn(int $userId, int $zoneId): bool => $zoneId === 1);

        $service = new ZoneOverlapService($db, $config, $permission);

        $this->assertNull($service->findConflictingZone('sub.corp.example', 20));
    }

    public function testDescendantLookupAlsoMatchesViewVariants(): void
    {
        $service = $this->makeService(descendantRows: [['id' => 15, 'name' => 'sub.corp.example..internal']]);

        $this->assertSame('sub.corp.example..internal', $service->findConflictingZone('corp.example', self::USER_ID));
        $this->assertStringContainsString(':variant_pattern', implode("\n", $this->preparedSql));
    }

    public function testBlocksParentZoneOverChildOwnedByAnother(): void
    {
        $service = $this->makeService(descendantRows: [['id' => 15, 'name' => 'b.a.com']]);

        $this->assertSame('b.a.com', $service->findConflictingZone('a.com', self::USER_ID));
    }

    public function testAllowsParentZoneOverAnUnownedViewVariantChild(): void
    {
        $service = $this->makeService(
            descendantRows: [['id' => 15, 'name' => 'dev.corp.example..internal']],
            unownedZoneIds: [15]
        );

        $this->assertNull($service->findConflictingZone('corp.example', self::USER_ID));
    }

    public function testBlocksParentZoneOverAViewVariantChildOwnedByAnother(): void
    {
        $service = $this->makeService(descendantRows: [['id' => 15, 'name' => 'dev.corp.example..internal']]);

        $this->assertSame('dev.corp.example..internal', $service->findConflictingZone('corp.example', self::USER_ID));
    }

    public function testAllowsParentZoneOverOwnChild(): void
    {
        $service = $this->makeService(
            descendantRows: [['id' => 15, 'name' => 'b.a.com']],
            ownedZoneIds: [15]
        );

        $this->assertNull($service->findConflictingZone('a.com', self::USER_ID));
    }

    public function testCoversReverseZones(): void
    {
        // A /24 nested under a /16 owned by another user is blocked too.
        $service = $this->makeService(ancestorRows: [['id' => 20, 'name' => '10.in-addr.arpa']]);

        $this->assertSame('10.in-addr.arpa', $service->findConflictingZone('1.10.in-addr.arpa', self::USER_ID));
    }

    public function testApiBackendMatchesAgainstZonesTable(): void
    {
        $service = $this->makeService(ancestorRows: [['id' => 14, 'name' => 'a.com']], backend: 'api');

        $this->assertSame('a.com', $service->findConflictingZone('b.a.com', self::USER_ID));
        // The lookup must read the API-mode source (zones.zone_name), not domains.
        $this->assertNotEmpty(array_filter($this->preparedSql, fn(string $s): bool => str_contains($s, 'zone_name')));
        $this->assertEmpty(array_filter($this->preparedSql, fn(string $s): bool => str_contains($s, ' domains ')));
    }

    public function testUeberuserBypassesCheck(): void
    {
        $service = $this->makeService(
            ancestorRows: [['id' => 14, 'name' => 'a.com']],
            isAdmin: true
        );

        $this->assertNull($service->findConflictingZone('b.a.com', self::USER_ID));
    }

    public function testDisabledCheckAllowsEverything(): void
    {
        $service = $this->makeService(
            ancestorRows: [['id' => 14, 'name' => 'a.com']],
            checkEnabled: false
        );

        $this->assertNull($service->findConflictingZone('b.a.com', self::USER_ID));
    }
}
