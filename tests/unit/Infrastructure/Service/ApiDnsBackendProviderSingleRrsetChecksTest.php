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
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Repository\ApiRecordRepository;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Session\ApiStatusService;
use Poweradmin\Infrastructure\Session\ArraySession;
use Psr\Log\NullLogger;

/**
 * Duplicate and existence checks read the one RRset they are about, never the zone body (#1812),
 * and compare what they get exactly as the full read would have flattened it.
 */
class ApiDnsBackendProviderSingleRrsetChecksTest extends TestCase
{
    private PowerdnsApiClient&MockObject $client;
    private ApiDnsBackendProvider $provider;
    private ApiRecordRepository $records;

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
            new ApiStatusService(new ArraySession()),
            new NullLogger()
        );
        $this->records = new ApiRecordRepository($this->provider);
    }

    private function answer(string $name, string $type, array $contents): array
    {
        return ['name' => 'example.com.', 'rrsets' => [[
            'name' => $name,
            'type' => $type,
            'ttl' => 300,
            'records' => array_map(static fn(string $c): array => ['content' => $c, 'disabled' => false], $contents),
            'comments' => [],
        ]]];
    }

    public function testRecordExistsReadsOneRrsetAndMatchesTheFlattenedContent(): void
    {
        $this->client->expects($this->exactly(3))->method('getZoneRrset')
            ->with('example.com.', $this->callback(static fn(string $n): bool => strcasecmp($n, 'mail.example.com.') === 0), 'MX')
            ->willReturn($this->answer('mail.example.com.', 'MX', ['10 mx1.example.com.', '20 mx2.example.com.']));

        // Priority is split off and the trailing dot dropped, like getZoneRecords does
        $this->assertTrue($this->provider->recordExists(1, 'mail.example.com', 'MX', 'mx2.example.com'));
        $this->assertTrue($this->provider->recordExists(1, 'MAIL.example.com', 'MX', 'mx1.example.com'));
        $this->assertFalse($this->provider->recordExists(1, 'mail.example.com', 'MX', 'mx3.example.com'));
    }

    public function testRecordExistsIsFalseWhenTheNameHoldsNothing(): void
    {
        $this->client->method('getZoneRrset')->willReturn(['name' => 'example.com.', 'rrsets' => []]);

        $this->assertFalse($this->provider->recordExists(1, 'nothing.example.com', 'A', '192.0.2.1'));
    }

    public function testHasSimilarRecordsIgnoresTheRecordBeingEdited(): void
    {
        $this->client->expects($this->exactly(3))->method('getZoneRrset')
            ->with('example.com.', $this->callback(static fn(string $n): bool => strcasecmp($n, 'www.example.com.') === 0), 'CNAME')
            ->willReturn($this->answer('www.example.com.', 'CNAME', ['target.example.com.']));
        $own = $this->provider->getRecordsByName(1, 'www.example.com', 'CNAME')[0]['id'];

        $this->assertFalse($this->records->hasSimilarRecords(1, 'www.example.com', 'CNAME', $own));
        $this->assertTrue($this->records->hasSimilarRecords(1, 'WWW.example.com', 'CNAME', 'another-id'));
    }

    public function testHasPtrRecordReadsThePtrRrsetOfThatName(): void
    {
        $this->client->expects($this->exactly(2))->method('getZoneRrset')
            ->with('example.com.', '1.2.0.192.in-addr.arpa.', 'PTR')
            ->willReturnOnConsecutiveCalls(
                $this->answer('1.2.0.192.in-addr.arpa.', 'PTR', ['host.example.com.']),
                ['name' => 'example.com.', 'rrsets' => []]
            );

        $this->assertTrue($this->records->hasPtrRecord(1, '1.2.0.192.in-addr.arpa'));
        $this->assertFalse($this->records->hasPtrRecord(1, '1.2.0.192.in-addr.arpa'));
    }

    public function testAnUnreadableAnswerCountsAsNothingFound(): void
    {
        $this->client->method('getZoneRrset')->willReturn(null);

        $this->assertFalse($this->provider->recordExists(1, 'www.example.com', 'A', '192.0.2.1'));
        $this->assertFalse($this->records->hasPtrRecord(1, '1.2.0.192.in-addr.arpa'));
    }
}
