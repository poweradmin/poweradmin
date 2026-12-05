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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Configuration\ConfigurationInterface;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Psr\Log\NullLogger;

/**
 * The escaping warning on record forms reads only a zone body the request already
 * holds, never downloads one (#1812).
 */
class ApiDnsBackendProviderHeldZoneTest extends TestCase
{
    private PowerdnsApiClient&MockObject $client;
    private ApiDnsBackendProvider $provider;

    protected function setUp(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_name VARCHAR(255), zone_type VARCHAR(8), zone_master VARCHAR(255))');
        $db->exec("INSERT INTO zones (id, domain_id, zone_name, zone_type) VALUES (1, 1, 'example.com', 'MASTER')");

        $this->client = $this->createMock(PowerdnsApiClient::class);
        $this->client->expects($this->never())->method('getZone');
        $this->provider = new ApiDnsBackendProvider(
            $this->client,
            $db,
            $this->createMock(ConfigurationInterface::class),
            new NullLogger()
        );
    }

    public function testNothingHeldMeansNoRecordsAndNoRead(): void
    {
        $this->client->method('getHeldZone')->with('example.com.')->willReturn(null);

        $this->assertSame([], $this->provider->getHeldZoneRecords(1, 'example.com'));
    }

    public function testAHeldZoneBodyIsFlattenedWithoutReading(): void
    {
        $this->client->method('getHeldZone')->with('example.com.')->willReturn(['name' => 'example.com.', 'rrsets' => [[
            'name' => 'www.example.com.',
            'type' => 'A',
            'ttl' => 300,
            'records' => [['content' => '192.0.2.1', 'disabled' => false]],
            'comments' => [],
        ]]]);

        $records = $this->provider->getHeldZoneRecords(1, 'example.com');

        $this->assertCount(1, $records);
        $this->assertSame('192.0.2.1', $records[0]['content']);
    }
}
