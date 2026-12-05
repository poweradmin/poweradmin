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
use Poweradmin\Application\Service\Web\DashboardStatsService;
use Poweradmin\Domain\Repository\UserAdminInterface;
use Poweradmin\Domain\Repository\UserGroupLookupInterface;
use Poweradmin\Domain\Repository\ZoneReadRepositoryInterface;
use Poweradmin\Infrastructure\Api\HttpClient;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Repository\ApiDomainRepository;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Session\ApiStatusService;
use Poweradmin\Infrastructure\Session\ArraySession;
use Poweradmin\Infrastructure\Session\LargeZoneRegistry;
use Poweradmin\Infrastructure\Session\ZoneRecordCountCache;
use Psr\Log\NullLogger;
use TestHelpers\FakeConfiguration;

/**
 * A zone with millions of records must never be downloaded by the pages that only list, count or
 * extend it (#1812): the zone list, the dashboard and the add-record path read narrow endpoints.
 */
class ApiLargeZoneNoFullReadTest extends TestCase
{
    private const ZONE_PATH = '/api/v1/servers/localhost/zones/rpz.example.';

    /** @var list<string> */
    private array $requests = [];

    private bool $serveFullZone = false;

    private int $listSerial = 5;

    private PDO $db;
    private ArraySession $session;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec(
            'CREATE TABLE zones (id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER, owner INTEGER, comment TEXT, '
            . 'zone_templ_id INTEGER, zone_name TEXT, zone_type TEXT, zone_master TEXT, is_disabled INTEGER NOT NULL DEFAULT 0, '
            . 'is_missing_soa INTEGER NOT NULL DEFAULT 0, last_synced_at INTEGER)'
        );
        $this->db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, fullname TEXT)');
        $this->db->exec("INSERT INTO users (id, username, fullname) VALUES (1, 'admin', 'Administrator')");
        $this->db->exec("INSERT INTO zones (id, domain_id, owner, comment, zone_templ_id, zone_name, zone_type) VALUES (1, 1, 1, '', 0, 'rpz.example', 'NATIVE')");
        // A fresh sync would call the zone list again; these tests count requests
        $this->session = new ArraySession(['zone_sync_last' => time()]);
    }

    private function provider(string $version): ApiDnsBackendProvider
    {
        $http = $this->createMock(HttpClient::class);
        $http->method('makeRequest')->willReturnCallback(function (string $method, string $endpoint): array {
            $this->requests[] = $method . ' ' . $endpoint;
            if ($method === 'PATCH') {
                return ['responseCode' => 204, 'data' => []];
            }
            if ($endpoint === self::ZONE_PATH) {
                $this->serveFullZone || $this->fail('The whole zone was downloaded');

                return ['responseCode' => 200, 'data' => ['name' => 'rpz.example.', 'serial' => 5, 'rrsets' => [
                    ['name' => 'rpz.example.', 'type' => 'NS', 'ttl' => 60, 'records' => [['content' => 'ns1.example.', 'disabled' => false], ['content' => 'ns2.example.', 'disabled' => false]], 'comments' => []],
                    ['name' => 'a.rpz.example.', 'type' => 'CNAME', 'ttl' => 60, 'records' => [['content' => '.', 'disabled' => false]], 'comments' => []],
                ]]];
            }
            if (str_contains($endpoint, 'record_count=true')) {
                return ['responseCode' => 200, 'data' => ['name' => 'rpz.example.', 'serial' => 5, 'record_count' => 1846862]];
            }
            if (str_contains($endpoint, '/zones/rpz.example.')) {
                return ['responseCode' => 200, 'data' => ['name' => 'rpz.example.', 'serial' => 5, 'kind' => 'Native', 'rrsets' => []]];
            }

            return ['responseCode' => 200, 'data' => [['id' => 'rpz.example.', 'name' => 'rpz.example.', 'kind' => 'Native', 'serial' => $this->listSerial, 'dnssec' => false]]];
        });
        $client = new PowerdnsApiClient($http, 'localhost', new ApiStatusService($this->session), null, $version, new LargeZoneRegistry($this->session), new ZoneRecordCountCache($this->session));

        return new ApiDnsBackendProvider($client, $this->db, new FakeConfiguration(), new ApiStatusService($this->session), new NullLogger());
    }

    public function testTheZoneListShowsNoCountBeforePowerDns52(): void
    {
        $zones = (new ApiDomainRepository($this->db, new FakeConfiguration(), $this->provider('5.1.7'), $this->session))
            ->getZones('all', 1);

        $this->assertNull($zones['rpz.example']['count_records']);
    }

    public function testTheZoneListUsesPowerDns52RecordCountWithoutRecords(): void
    {
        $zones = (new ApiDomainRepository($this->db, new FakeConfiguration(), $this->provider('5.2.0'), $this->session))
            ->getZones('all', 1);

        $this->assertSame(1846862, $zones['rpz.example']['count_records']);
        $this->assertContains('GET ' . self::ZONE_PATH . '?rrsets=false&record_count=true', $this->requests);
    }

    public function testTheDashboardCountsWithoutReadingAZone(): void
    {
        $stats = new DashboardStatsService(
            new NullLogger(),
            $this->createMock(UserAdminInterface::class),
            $this->createMock(UserGroupLookupInterface::class),
            $this->createMock(ZoneReadRepositoryInterface::class),
            $this->provider('5.1.7'),
            $this->session
        );

        $result = $stats->stats(1, true);

        $this->assertSame(1, $result['zones']);
        $this->assertNull($result['records']);
        $this->assertNotContains('GET ' . self::ZONE_PATH, $this->requests);
    }

    public function testAddingARecordReadsOneRrsetAndWritesIt(): void
    {
        $provider = $this->provider('5.1.7');

        $this->assertFalse($provider->recordExists(1, 'new.rpz.example', 'A', '192.0.2.1'));
        $this->assertNotNull($provider->createRecordAtomic(1, 'new.rpz.example', 'A', '192.0.2.1', 300, 0));

        $this->assertNotContains('GET ' . self::ZONE_PATH, $this->requests);
        $this->assertContains('PATCH ' . self::ZONE_PATH, $this->requests);
    }

    public function testCountsAreUnknownNotZeroBeforePowerDns52AndNeverReadTheZone(): void
    {
        $provider = $this->provider('4.9.12');

        $this->assertNull($provider->countZoneRecords(1));
        $this->assertSame([], $this->requests);
    }

    public function testABodyTheRequestAlreadyHoldsCountsForFree(): void
    {
        $this->serveFullZone = true;
        $provider = $this->provider('4.9.12');
        $provider->getZoneRecords(1, 'rpz.example');
        $before = count($this->requests);

        $this->assertSame(3, $provider->countZoneRecords(1));
        $this->assertCount($before, $this->requests);
    }

    public function testAZoneMarkedTooLargeHasNoCount(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->method('getTimeout')->willReturn(10);
        $http->method('makeRequest')->willReturnCallback(static function (string $method, string $endpoint): array {
            if ($endpoint === self::ZONE_PATH) {
                throw new \Poweradmin\Domain\Error\ApiErrorException('slow', 0, null, [HttpClient::DETAIL_TIMED_OUT => true]);
            }

            return ['responseCode' => 200, 'data' => ['name' => 'rpz.example.', 'serial' => 5, 'record_count' => 9]];
        });
        $client = new PowerdnsApiClient($http, 'localhost', new ApiStatusService($this->session), null, '5.2.0', new \Poweradmin\Infrastructure\Session\LargeZoneRegistry($this->session));
        $provider = new ApiDnsBackendProvider($client, $this->db, new FakeConfiguration(), new ApiStatusService($this->session), new NullLogger());

        $this->assertSame([], $provider->getZoneRecords(1, 'rpz.example'));

        $this->assertTrue($provider->isZoneTooLarge(1));
        $this->assertNull($provider->countZoneRecords(1));
        $this->assertTrue($provider->zoneHasRecords(1), 'A zone PowerDNS cannot deliver is not an empty one');
    }

    public function testZoneHasRecordsAsksForTheApexSoaWhenNoCountIsAvailable(): void
    {
        $provider = $this->provider('5.1.7');

        $this->assertFalse($provider->zoneHasRecords(1));
        $this->assertContains('GET ' . self::ZONE_PATH . '?rrset_name=rpz.example.&rrset_type=SOA', $this->requests);
    }

    public function testHeldRecordsNeverTriggerARead(): void
    {
        $provider = $this->provider('5.1.7');

        $this->assertSame([], $provider->getHeldZoneRecords(1, 'rpz.example'));
        $this->assertSame([], $this->requests);

        $this->serveFullZone = true;
        $provider->getZoneRecords(1, 'rpz.example');

        $this->assertCount(3, $provider->getHeldZoneRecords(1, 'rpz.example'));
    }

    public function testTheDnssecFlagIsReadWithoutTheRecords(): void
    {
        $this->assertFalse($this->provider('5.1.7')->getApiClient()->isZoneSecured(new \Poweradmin\Domain\Model\Zone('rpz.example.')));
        $this->assertNotContains('GET ' . self::ZONE_PATH, $this->requests);
    }

    public function testTheZoneListShowsTheCountRememberedFromTheEditPageWhileTheSerialMatches(): void
    {
        $this->serveFullZone = true;
        $this->provider('5.1.7')->getZoneRecords(1, 'rpz.example');
        $this->serveFullZone = false;
        $this->requests = [];

        $zones = (new ApiDomainRepository($this->db, new FakeConfiguration(), $this->provider('5.1.7'), $this->session))->getZones('all', 1);

        $this->assertSame(3, $zones['rpz.example']['count_records']);
        $this->assertNotContains('GET ' . self::ZONE_PATH, $this->requests);
    }

    public function testARememberedCountIsDroppedWhenTheSerialMoves(): void
    {
        $this->serveFullZone = true;
        $this->provider('5.1.7')->getZoneRecords(1, 'rpz.example');
        $this->serveFullZone = false;
        $this->listSerial = 6;

        $zones = (new ApiDomainRepository($this->db, new FakeConfiguration(), $this->provider('5.1.7'), $this->session))->getZones('all', 1);

        $this->assertNull($zones['rpz.example']['count_records']);
    }

    public function testPowerDns52CountBeatsTheRememberedOne(): void
    {
        $this->serveFullZone = true;
        $this->provider('5.2.0')->getZoneRecords(1, 'rpz.example');
        $this->serveFullZone = false;

        $zones = (new ApiDomainRepository($this->db, new FakeConfiguration(), $this->provider('5.2.0'), $this->session))->getZones('all', 1);

        $this->assertSame(1846862, $zones['rpz.example']['count_records']);
    }

    public function testARememberedCountNeverAnswersTheEmptinessGate(): void
    {
        $this->serveFullZone = true;
        $this->provider('5.1.7')->getZoneRecords(1, 'rpz.example');
        $this->serveFullZone = false;
        $provider = $this->provider('5.1.7');
        (new ApiDomainRepository($this->db, new FakeConfiguration(), $provider, $this->session))->getZones('all', 1);

        $this->assertSame(3, $provider->countZoneRecords(1));
        $this->assertFalse($provider->zoneHasRecords(1), 'only a held body or a live count may say a zone has records');
    }

    public function testSerialZeroIsNeverRemembered(): void
    {
        $cache = new ZoneRecordCountCache($this->session);
        $cache->remember('z.example.', 0, 9);

        $this->assertNull($cache->get('z.example.', 0));
    }

    public function testAWriteToTheZoneDropsItsRememberedCountEvenWhenTheSerialStaysPut(): void
    {
        $this->serveFullZone = true;
        $this->provider('5.1.7')->getZoneRecords(1, 'rpz.example');
        $this->serveFullZone = false;

        $this->assertNotNull($this->provider('5.1.7')->createRecordAtomic(1, 'new.rpz.example', 'A', '192.0.2.1', 300, 0));

        $zones = (new ApiDomainRepository($this->db, new FakeConfiguration(), $this->provider('5.1.7'), $this->session))->getZones('all', 1);
        $this->assertNull($zones['rpz.example']['count_records'], 'same serial, but a write happened');
    }

    public function testAWriteToAnotherZoneKeepsTheCount(): void
    {
        $cache = new ZoneRecordCountCache($this->session);
        $cache->remember('other.example.', 7, 12);
        $cache->forgetWhere(static fn(string $name): bool => $name === 'rpz.example.');

        $this->assertSame(12, $cache->get('other.example.', 7));
    }
}
