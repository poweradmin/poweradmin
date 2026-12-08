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

namespace Poweradmin\Tests\Unit\Application\Service\Backend;

use PDO;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\Backend\DnsDataService;
use Poweradmin\Application\Service\Backend\RepositoryFactory;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Infrastructure\Session\ArraySession;
use Poweradmin\Infrastructure\Session\SessionActor;
use TestHelpers\FakeConfiguration;

/**
 * In API backend mode the search rows carry local zone ids, so a search run before the
 * first zone sync (empty zones table) must sync first or its Edit links get zone id 0.
 */
class DnsDataServiceSearchSyncTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_templ_id INTEGER, comment TEXT, zone_name TEXT, zone_type TEXT, zone_master TEXT)');
        $this->db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, fullname TEXT)');
        $this->db->exec('CREATE TABLE zones_groups (id INTEGER PRIMARY KEY, domain_id INTEGER, group_id INTEGER)');
        $this->db->exec('CREATE TABLE api_key_zones (id INTEGER PRIMARY KEY, api_key_id INTEGER, zone_id INTEGER)');
        $this->db->exec('CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL, value_type TEXT NOT NULL DEFAULT \'string\')');
    }

    private function service(int $expectedSyncs): DnsDataService
    {
        $backend = $this->createMock(DnsBackendProviderInterface::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->expects($this->exactly($expectedSyncs))->method('getZones')->willReturn([
            ['id' => 0, 'name' => 'example.com', 'type' => 'MASTER', 'master' => '', 'account' => ''],
        ]);
        // The rows only carry local zone ids when the zones table is filled before the search reads it
        $backend->method('searchDnsData')->willReturnCallback(function (): array {
            $this->assertSame(1, $this->zoneCount());
            return ['zones' => [], 'records' => [], 'comments' => []];
        });

        $config = new FakeConfiguration(['database' => ['type' => 'sqlite']]);
        $session = new ArraySession();

        return new DnsDataService(new RepositoryFactory($this->db, $config, $backend, $session), $backend, $this->db, new SessionActor($session), $session);
    }

    private function zoneCount(): int
    {
        return (int)$this->db->query('SELECT COUNT(*) FROM zones')->fetchColumn();
    }

    public function testRecordSearchSyncsAnEmptyZonesTableFirst(): void
    {
        $this->service(1)->searchRecords(['query' => 'www', 'zones' => false, 'records' => true], 'all', 'name', 'ASC', false, 10, false, 1);

        $this->assertSame(1, $this->zoneCount());
    }

    public function testZoneSearchSyncsAnEmptyZonesTableFirst(): void
    {
        $this->service(1)->searchZones(['query' => 'example', 'zones' => true, 'records' => false], 'all', 'name', 'ASC', 10, false, 1);

        $this->assertSame(1, $this->zoneCount());
    }

    public function testASecondSearchInTheSameSessionDoesNotSyncAgain(): void
    {
        $service = $this->service(1);
        $params = ['query' => 'www', 'zones' => false, 'records' => true];
        $service->searchRecords($params, 'all', 'name', 'ASC', false, 10, false, 1);
        $service->searchRecords($params, 'all', 'name', 'ASC', false, 10, false, 1);

        $this->assertSame(1, $this->zoneCount());
    }
}
