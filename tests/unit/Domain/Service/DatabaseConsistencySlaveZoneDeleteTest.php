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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\DatabaseConsistencyService;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;

/**
 * The repair that deletes a slave zone without masters asks again before deleting,
 * as the zone may have changed since the report was shown.
 */
class DatabaseConsistencySlaveZoneDeleteTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (
            [
                "CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT, type TEXT, master TEXT)",
                "CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT)",
                "CREATE TABLE comments (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, comment TEXT)",
                "CREATE TABLE record_comment_links (record_id TEXT PRIMARY KEY, comment_id INTEGER UNIQUE)",
                "CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_name TEXT)",
                "CREATE TABLE zones_groups (id INTEGER PRIMARY KEY, domain_id INTEGER, group_id INTEGER)",
                "CREATE TABLE domainmetadata (id INTEGER PRIMARY KEY, domain_id INTEGER)",
                "CREATE TABLE cryptokeys (id INTEGER PRIMARY KEY, domain_id INTEGER)",
                "CREATE TABLE records_zone_templ (id INTEGER PRIMARY KEY, domain_id INTEGER)",
                "CREATE TABLE log_zones (id INTEGER PRIMARY KEY, zone_id INTEGER)",
                "INSERT INTO domains VALUES (3, 'slave.example', 'SLAVE', ''), (4, 'other.example', 'MASTER', NULL)",
                "INSERT INTO zones (domain_id, owner) VALUES (3, 1), (4, 1)",
            ] as $sql
        ) {
            $this->db->exec($sql);
        }
    }

    public function testAZoneThatGotAMasterSinceTheReportIsNotDeleted(): void
    {
        $this->db->exec("UPDATE domains SET master = '192.0.2.1' WHERE id = 3");

        $this->assertFalse($this->sqlService()->deleteSlaveZone(3));
        $this->assertFalse($this->sqlService()->deleteSlaveZone(4));

        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM domains")->fetchColumn());
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM zones")->fetchColumn());
    }

    /** @return array<string, array{array<string, mixed>|null}> */
    public static function zonesThatMustStay(): array
    {
        return [
            'has a master now' => [['id' => 3, 'name' => 'slave.example', 'type' => 'SLAVE', 'master' => '192.0.2.1']],
            'is a master zone now' => [['id' => 3, 'name' => 'slave.example', 'type' => 'MASTER', 'master' => '']],
            'cannot be read' => [null],
        ];
    }

    /** @param array<string, mixed>|null $zone */
    #[DataProvider('zonesThatMustStay')]
    public function testInApiModePowerDnsIsAskedAgainBeforeDeleting(?array $zone): void
    {
        $provider = $this->createMock(DnsBackendProvider::class);
        $provider->method('isApiBackend')->willReturn(true);
        $provider->method('getZoneById')->willReturn($zone);
        $provider->expects($this->never())->method('deleteZone');
        $this->assertFalse((new DatabaseConsistencyService($this->db, $this->config(), $provider))->deleteSlaveZone(3));
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM zones")->fetchColumn());
    }

    public function testInApiModeAZoneStillWithoutAMasterIsDeleted(): void
    {
        $provider = $this->createMock(DnsBackendProvider::class);
        $provider->method('isApiBackend')->willReturn(true);
        $provider->method('getZoneById')->willReturn(['id' => 3, 'name' => 'slave.example', 'type' => 'SLAVE', 'master' => '']);
        $provider->expects($this->once())->method('deleteZone')->willReturn(true);
        $this->assertTrue((new DatabaseConsistencyService($this->db, $this->config(), $provider))->deleteSlaveZone(3));
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM zones")->fetchColumn());
    }

    private function sqlService(): DatabaseConsistencyService
    {
        $provider = $this->createStub(DnsBackendProvider::class);
        $provider->method('isApiBackend')->willReturn(false);

        return new DatabaseConsistencyService($this->db, $this->config(), $provider);
    }

    private function config(): ConfigurationManager
    {
        $config = $this->createStub(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(fn(string $section, string $key, mixed $default = null) => $key === 'type' ? 'sqlite' : $default);

        return $config;
    }
}
