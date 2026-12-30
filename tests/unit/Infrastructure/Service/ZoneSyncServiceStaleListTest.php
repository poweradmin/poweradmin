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

namespace Poweradmin\Tests\Unit\Infrastructure\Service;

use PDO;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Infrastructure\Api\HttpClient;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Service\ZoneSyncService;
use Poweradmin\Infrastructure\Session\ApiStatusService;
use Poweradmin\Infrastructure\Session\ArraySession;
use Psr\Log\NullLogger;

/**
 * The zone list page counts zones before it syncs, so the sync must not compare the local
 * rows with the list cached by that count.
 */
class ZoneSyncServiceStaleListTest extends TestCase
{
    public function testAZoneCreatedAfterTheListWasReadKeepsItsOwnerAndGrants(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_templ_id INTEGER, comment TEXT, zone_name TEXT, zone_type TEXT, zone_master TEXT)');
        $db->exec('CREATE TABLE zones_groups (id INTEGER PRIMARY KEY, domain_id INTEGER, group_id INTEGER)');
        $db->exec('CREATE TABLE api_key_zones (id INTEGER PRIMARY KEY, api_key_id INTEGER, zone_id INTEGER)');
        $db->exec('CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL, value_type TEXT NOT NULL DEFAULT \'string\')');
        $db->exec("INSERT INTO zones (id, domain_id, owner, zone_name, zone_type, zone_master) VALUES (1, 1, 4, 'a.example', 'NATIVE', ''), (2, 2, 4, 'b.example', 'NATIVE', '')");

        $names = ['a.example.', 'b.example.'];
        $requests = 0;
        $http = $this->createMock(HttpClient::class);
        $http->method('makeRequest')->willReturnCallback(function () use (&$names, &$requests): array {
            $requests++;
            return ['responseCode' => 200, 'data' => array_map(static fn(string $name): array => ['name' => $name, 'kind' => 'Native', 'masters' => []], $names)];
        });
        $session = new ArraySession();
        $client = new PowerdnsApiClient($http, 'localhost', new ApiStatusService($session), new NullLogger());
        $backend = new ApiDnsBackendProvider($client, $db, $this->createMock(ConfigurationInterface::class), new ApiStatusService($session), new NullLogger());

        $this->assertSame(2, $backend->countZones());
        $names[] = 'c.example.';
        $db->exec("INSERT INTO zones (id, domain_id, owner, zone_name, zone_type, zone_master) VALUES (3, 3, 4, 'c.example', 'NATIVE', '')");
        $db->exec('INSERT INTO zones_groups (domain_id, group_id) VALUES (3, 9)');

        $result = (new ZoneSyncService($db, $backend, $session))->syncIfStale();

        $this->assertSame(['added' => 0, 'removed' => 0, 'updated' => 0], $result);
        $this->assertSame(4, (int)$db->query('SELECT owner FROM zones WHERE id = 3')->fetchColumn());
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM zones_groups WHERE domain_id = 3')->fetchColumn());

        // The list the sync read serves the rest of the page
        $this->assertSame(3, $backend->countZones());
        $this->assertSame(2, $requests);
    }
}
