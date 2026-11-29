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
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\DnsRecord;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;

class DnsRecordForeignZoneTest extends TestCase
{
    private const USER_ID = 7;

    /**
     * @param array<string, int> $zones Existing zone name => id
     * @param ?list<int> $zonesWithOwner Zone ids that have a user or group owner; null = all
     * @param array<string, list<int>> $variantZoneIds Parent name => ids of its view variants
     */
    private function createDnsRecord(array $zones, bool $checkEnabled = true, ?array $zonesWithOwner = null, array $variantZoneIds = []): DnsRecord
    {
        $zonesWithOwner ??= array_values([...$zones, ...array_merge([], ...array_values($variantZoneIds))]);
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturnCallback(function (string $sql) use ($zones, $zonesWithOwner, $variantZoneIds) {
            $boundName = null;
            $boundZoneId = null;
            $likePattern = null;
            $stmt = $this->createMock(PDOStatement::class);
            $stmt->method('bindValue')->willReturnCallback(function ($param, $value) use (&$boundName, &$boundZoneId) {
                if ($param === ':name') {
                    $boundName = $value;
                }
                if ($param === ':zone_id') {
                    $boundZoneId = $value;
                }
                return true;
            });
            $stmt->method('execute')->willReturnCallback(function ($params = null) use (&$likePattern) {
                $likePattern = $params[':pattern'] ?? null;
                return true;
            });
            $stmt->method('fetchAll')->willReturnCallback(function () use ($sql, &$likePattern, $variantZoneIds) {
                if (!str_contains($sql, 'LIKE')) {
                    return [];
                }
                foreach ($variantZoneIds as $name => $ids) {
                    if ($likePattern === $name . '..%') {
                        return array_map(fn(int $id) => ['id' => $id], $ids);
                    }
                }
                return [];
            });
            $stmt->method('fetchColumn')->willReturnCallback(function () use (&$boundZoneId, $zonesWithOwner) {
                return in_array($boundZoneId, $zonesWithOwner, true) ? 1 : 0;
            });
            $stmt->method('fetch')->willReturnCallback(function () use (&$boundName, $zones) {
                return isset($zones[$boundName]) ? ['id' => $zones[$boundName]] : false;
            });
            return $stmt;
        });

        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(function ($group, $key, $default = null) use ($checkEnabled) {
            if ($group === 'dns' && $key === 'parent_zone_ownership_check') {
                return $checkEnabled;
            }
            if ($group === 'database' && $key === 'type') {
                return 'mysql';
            }
            return $default;
        });

        return new DnsRecord($db, $config);
    }

    /**
     * @param list<string> $permissions
     * @param list<int> $ownedZoneIds
     */
    private function permissions(array $permissions, array $ownedZoneIds): ApiPermissionService
    {
        $service = $this->createMock(ApiPermissionService::class);
        $service->method('userHasPermission')->willReturnCallback(
            fn(int $userId, string $name) => in_array($name, $permissions, true)
        );
        $service->method('userOwnsZone')->willReturnCallback(
            fn(int $userId, int $zoneId) => in_array($zoneId, $ownedZoneIds, true)
        );
        return $service;
    }

    public function testRefusesZoneInsideViewVariantOwnedByAnotherUser(): void
    {
        $dnsRecord = $this->createDnsRecord([], variantZoneIds: ['corp.example' => [20]]);

        $this->assertTrue($dnsRecord->isInsideForeignZone('host.corp.example', self::USER_ID, $this->permissions([], [])));
    }

    public function testAllowsZoneWhenTheUserOwnsTheParentAndItsViewVariant(): void
    {
        $dnsRecord = $this->createDnsRecord(['corp.example' => 10], variantZoneIds: ['corp.example' => [20]]);

        $this->assertFalse($dnsRecord->isInsideForeignZone('host.corp.example', self::USER_ID, $this->permissions([], [10, 20])));
    }

    public function testRefusesZoneWhenTheUserOwnsTheParentButNotItsViewVariant(): void
    {
        $dnsRecord = $this->createDnsRecord(['corp.example' => 10], variantZoneIds: ['corp.example' => [20]]);

        $this->assertTrue($dnsRecord->isInsideForeignZone('host.corp.example', self::USER_ID, $this->permissions([], [10])));
    }

    public function testOwnVariantDoesNotHideForeignGrandparent(): void
    {
        $dnsRecord = $this->createDnsRecord(['example' => 30], variantZoneIds: ['corp.example' => [20]]);

        $this->assertTrue($dnsRecord->isInsideForeignZone('host.corp.example', self::USER_ID, $this->permissions([], [20])));
    }

    public function testUnownedVariantDoesNotHideForeignGrandparent(): void
    {
        $dnsRecord = $this->createDnsRecord(['example' => 30], true, [30], ['corp.example' => [20]]);

        $this->assertTrue($dnsRecord->isInsideForeignZone('host.corp.example', self::USER_ID, $this->permissions([], [])));
    }

    public function testBaseOwnerIsNotBlockedByUnownedVariant(): void
    {
        $dnsRecord = $this->createDnsRecord(['corp.example' => 10], true, [10], ['corp.example' => [20]]);

        $this->assertFalse($dnsRecord->isInsideForeignZone('sub.corp.example', self::USER_ID, $this->permissions([], [10])));
    }

    public function testVariantLookupMatchesOnlyTheNamedZoneAgainstARealDatabase(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT, type TEXT)');
        $db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_name TEXT)');
        $db->exec('CREATE TABLE zones_groups (id INTEGER PRIMARY KEY, domain_id INTEGER, group_id INTEGER)');
        $db->exec("INSERT INTO domains (id, name, type) VALUES (1, 'example', 'NATIVE'), (2, 'a_b.example..internal', 'NATIVE'),"
            . " (3, 'axb.example..internal', 'NATIVE')");
        $db->exec('INSERT INTO zones (domain_id, owner) VALUES (1, 30), (2, 20), (3, 99)');

        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(function ($group, $key, $default = null) {
            if ($group === 'dns' && $key === 'parent_zone_ownership_check') {
                return true;
            }
            if ($group === 'database' && $key === 'type') {
                return 'sqlite';
            }
            return $default;
        });
        $dnsRecord = new DnsRecord($db, $config);

        // The actor owns example and the a_b variant; the axb lookalike belongs to someone else
        // and is only a variant of a_b.example if the underscore is left unescaped in the LIKE.
        $this->assertFalse($dnsRecord->isInsideForeignZone('host.a_b.example', self::USER_ID, $this->permissions([], [1, 2])));
        // Someone else's variant of the named zone still refuses.
        $this->assertTrue($dnsRecord->isInsideForeignZone('host.a_b.example', self::USER_ID, $this->permissions([], [1])));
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
            if ($group === 'database' && $key === 'type') {
                return 'sqlite';
            }
            return $default;
        });
        $dnsRecord = new DnsRecord($db, $config);

        $this->assertFalse($dnsRecord->isInsideForeignZone('sub.corp.example', self::USER_ID, $this->permissions([], [1])));
    }

    public function testPlainParentWithOwnerZeroStillRefusesAgainstARealDatabase(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT, type TEXT)');
        $db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_name TEXT)');
        $db->exec('CREATE TABLE zones_groups (id INTEGER PRIMARY KEY, domain_id INTEGER, group_id INTEGER)');
        $db->exec("INSERT INTO domains (id, name, type) VALUES (1, 'corp.example', 'NATIVE')");
        $db->exec('INSERT INTO zones (domain_id, owner) VALUES (1, 0)');

        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(function ($group, $key, $default = null) {
            if ($group === 'dns' && $key === 'parent_zone_ownership_check') {
                return true;
            }
            if ($group === 'database' && $key === 'type') {
                return 'sqlite';
            }
            return $default;
        });
        $dnsRecord = new DnsRecord($db, $config);

        $this->assertTrue($dnsRecord->isInsideForeignZone('sub.corp.example', self::USER_ID, $this->permissions([], [])));
    }

    public function testRefusesZoneInsideZoneOwnedByAnotherUser(): void
    {
        $dnsRecord = $this->createDnsRecord(['example.com' => 10]);

        $this->assertTrue($dnsRecord->isInsideForeignZone('Shop.Example.com.', self::USER_ID, $this->permissions([], [])));
    }

    public function testAllowsZoneInsideOwnZone(): void
    {
        $dnsRecord = $this->createDnsRecord(['example.com' => 10]);

        $this->assertFalse($dnsRecord->isInsideForeignZone('shop.example.com', self::USER_ID, $this->permissions([], [10])));
    }

    public function testClosestOwnedParentAllowsEvenUnderAForeignZone(): void
    {
        // Admin owns corp, the user owns eng.corp: lab.eng.corp is the user's own sub-delegation.
        $dnsRecord = $this->createDnsRecord(['corp' => 10, 'eng.corp' => 11]);

        $this->assertFalse($dnsRecord->isInsideForeignZone('lab.eng.corp', self::USER_ID, $this->permissions([], [11])));
    }

    public function testClosestForeignParentRefusesEvenUnderAnOwnedZone(): void
    {
        $dnsRecord = $this->createDnsRecord(['corp' => 10, 'eng.corp' => 11]);

        $this->assertTrue($dnsRecord->isInsideForeignZone('lab.eng.corp', self::USER_ID, $this->permissions([], [10])));
    }

    public function testAllowsZoneInsideAParentNobodyOwns(): void
    {
        $dnsRecord = $this->createDnsRecord(['example.com' => 10], true, []);

        $this->assertFalse($dnsRecord->isInsideForeignZone('shop.example.com', self::USER_ID, $this->permissions([], [])));
    }

    public function testRefusesZoneInsideAParentOwnedByAnotherUserOrGroup(): void
    {
        $dnsRecord = $this->createDnsRecord(['example.com' => 10], true, [10]);

        $this->assertTrue($dnsRecord->isInsideForeignZone('shop.example.com', self::USER_ID, $this->permissions([], [])));
    }

    public function testAllowsWhenNoEnclosingZoneExists(): void
    {
        $dnsRecord = $this->createDnsRecord([]);

        $this->assertFalse($dnsRecord->isInsideForeignZone('shop.example.com', self::USER_ID, $this->permissions([], [])));
    }

    public function testSuperuserAndEditOthersAreExempt(): void
    {
        $dnsRecord = $this->createDnsRecord(['example.com' => 10]);

        $this->assertFalse($dnsRecord->isInsideForeignZone('shop.example.com', self::USER_ID, $this->permissions(['user_is_ueberuser'], [])));
        $this->assertFalse($dnsRecord->isInsideForeignZone('shop.example.com', self::USER_ID, $this->permissions(['zone_content_edit_others'], [])));
    }

    public function testSettingDisablesTheCheck(): void
    {
        $dnsRecord = $this->createDnsRecord(['example.com' => 10], false);

        $this->assertFalse($dnsRecord->isInsideForeignZone('shop.example.com', self::USER_ID, $this->permissions([], [])));
    }
}
