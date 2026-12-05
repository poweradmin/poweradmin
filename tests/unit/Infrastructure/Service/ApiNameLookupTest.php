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
use Poweradmin\Application\Service\Backend\DnsDataService;
use Poweradmin\Application\Service\Backend\RepositoryFactory;
use Poweradmin\Domain\Port\ZoneReadBackendInterface;
use Poweradmin\Infrastructure\Api\HttpClient;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use Poweradmin\Infrastructure\Session\ApiStatusService;
use Poweradmin\Infrastructure\Session\ArraySession;
use Poweradmin\Infrastructure\Session\LargeZoneRegistry;
use Poweradmin\Infrastructure\Session\SessionActor;
use Poweradmin\Infrastructure\Session\ZoneRecordCountCache;
use Psr\Log\NullLogger;
use TestHelpers\FakeConfiguration;

/**
 * A zone listed by name only (#1812) is looked up one RRset at a time: deciding that, and every
 * lookup, never reads the zone body, which on a multi-million record zone is gigabytes in PowerDNS.
 */
class ApiNameLookupTest extends TestCase
{
    private const ZONE_PATH = '/api/v1/servers/localhost/zones/rpz.example.';

    /** @var list<string> */
    private array $requests = [];

    private bool $serveFullZone = false;
    private bool $serverErrorOnFullRead = false;
    private bool $emptyZone = false;
    private bool $searchFails = false;

    /** @var list<array<string, mixed>> */
    private array $searchResults = [];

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
        $this->db->exec("INSERT INTO zones (id, domain_id, owner, comment, zone_templ_id, zone_name, zone_type) VALUES (1, 1, 1, '', 0, 'rpz.example', 'NATIVE')");
        $this->session = new ArraySession(['zone_sync_last' => time()]);
    }

    private function config(array $pdnsApi = []): FakeConfiguration
    {
        return new FakeConfiguration(['pdns_api' => $pdnsApi, 'dns' => ['backend' => 'api'], 'database' => ['type' => 'sqlite']]);
    }

    private function provider(string $version, array $pdnsApi = [], bool $timeoutOnFullRead = false): ApiDnsBackendProvider
    {
        $http = $this->createMock(HttpClient::class);
        $http->method('getTimeout')->willReturn(10);
        $http->method('makeRequest')->willReturnCallback(function (string $method, string $endpoint) use ($timeoutOnFullRead): array {
            $this->requests[] = $method . ' ' . $endpoint;
            if ($method === 'PATCH') {
                return ['responseCode' => 204, 'data' => []];
            }
            if (str_contains($endpoint, '/search-data')) {
                if ($this->searchFails) {
                    throw new \Poweradmin\Domain\Error\ApiErrorException('down', 0, null, ['http_code' => 503]);
                }

                return ['responseCode' => 200, 'data' => $this->searchResults];
            }
            if ($endpoint === self::ZONE_PATH) {
                if ($timeoutOnFullRead) {
                    throw new \Poweradmin\Domain\Error\ApiErrorException('slow', 0, null, [HttpClient::DETAIL_TIMED_OUT => true]);
                }
                if ($this->serverErrorOnFullRead) {
                    throw new \Poweradmin\Domain\Error\ApiErrorException('boom', 0, null, ['http_code' => 500]);
                }
                $this->serveFullZone || $this->fail('The whole zone was downloaded');

                return ['responseCode' => 200, 'data' => ['name' => 'rpz.example.', 'serial' => 5, 'rrsets' => $this->emptyZone ? [] : [
                    ['name' => 'a.rpz.example.', 'type' => 'CNAME', 'ttl' => 60, 'records' => [['content' => '.', 'disabled' => false]], 'comments' => []],
                    ['name' => 'rpz.example.', 'type' => 'NS', 'ttl' => 60, 'records' => [['content' => 'ns1.example.', 'disabled' => false], ['content' => 'ns2.example.', 'disabled' => false]], 'comments' => []],
                ]]];
            }
            if (str_contains($endpoint, 'record_count=true')) {
                return ['responseCode' => 200, 'data' => ['name' => 'rpz.example.', 'serial' => 5, 'record_count' => 1846862]];
            }
            if (str_contains($endpoint, 'rrset_name=')) {
                parse_str((string)parse_url($endpoint, PHP_URL_QUERY), $query);
                $name = (string)$query['rrset_name'];
                if (str_contains($name, 'boom')) {
                    throw new \Poweradmin\Domain\Error\ApiErrorException('down', 0, null, [HttpClient::DETAIL_TIMED_OUT => true]);
                }
                $known = ['bad1.com.rpz.example.' => 'CNAME', '*.bad1.com.rpz.example.' => 'CNAME', 'rpz.example.' => 'SOA'];
                if (!isset($known[$name]) || (isset($query['rrset_type']) && $query['rrset_type'] !== $known[$name])) {
                    return ['responseCode' => 200, 'data' => ['name' => 'rpz.example.', 'serial' => 5, 'rrsets' => []]];
                }

                return ['responseCode' => 200, 'data' => ['name' => 'rpz.example.', 'serial' => 5, 'rrsets' => [
                    ['name' => $name, 'type' => $known[$name], 'ttl' => 60, 'records' => [['content' => $known[$name] === 'SOA' ? 'ns.example. h.example. 5 1 1 1 1' : '.', 'disabled' => false]], 'comments' => []],
                ]]];
            }
            if (str_contains($endpoint, '/zones/rpz.example.')) {
                return ['responseCode' => 200, 'data' => ['name' => 'rpz.example.', 'serial' => 5, 'kind' => 'Native', 'rrsets' => []]];
            }

            return ['responseCode' => 200, 'data' => [['id' => 'rpz.example.', 'name' => 'rpz.example.', 'kind' => 'Native', 'serial' => 5, 'dnssec' => false]]];
        });
        $client = new PowerdnsApiClient($http, 'localhost', new ApiStatusService($this->session), null, $version, new LargeZoneRegistry($this->session), new ZoneRecordCountCache($this->session));

        return new ApiDnsBackendProvider($client, $this->db, $this->config($pdnsApi), new ApiStatusService($this->session), new NullLogger());
    }

    private function service(ApiDnsBackendProvider $provider, array $pdnsApi = []): DnsDataService
    {
        $config = $this->config($pdnsApi);

        return new DnsDataService(new RepositoryFactory($this->db, $config, $provider, $this->session), $provider, $this->db, new SessionActor($this->session), $this->session);
    }

    public function testNothingIsLookedUpByNameWithoutTheSettingEvenWhenPowerDnsCanCount(): void
    {
        $provider = $this->provider('5.2.0');

        $this->assertNull($provider->nameLookupReason(1));
        $this->assertSame([], $this->requests);
    }

    public function testAZoneAboveTheThresholdIsLookedUpByNameFromPowerDns52Count(): void
    {
        $provider = $this->provider('5.2.0', ['large_zone_threshold' => 100000]);

        $this->assertSame(ZoneReadBackendInterface::LOOKUP_CONFIGURED, $provider->nameLookupReason(1));
        $this->assertNotContains('GET ' . self::ZONE_PATH, $this->requests);
    }

    public function testAZoneBelowTheThresholdIsListed(): void
    {
        $this->assertNull($this->provider('5.2.0', ['large_zone_threshold' => 5000000])->nameLookupReason(1));
    }

    public function testBeforePowerDns52TheThresholdHasNoCountToCompareAndDownloadsNothing(): void
    {
        $provider = $this->provider('5.1.7', ['large_zone_threshold' => 10]);

        $this->assertNull($provider->nameLookupReason(1));
        $this->assertNotContains('GET ' . self::ZONE_PATH, $this->requests);
    }

    public function testBeforePowerDns52TheCountRememberedForTheSerialIsUsed(): void
    {
        $this->serveFullZone = true;
        $this->provider('5.1.7')->getZoneRecords(1, 'rpz.example');
        $this->serveFullZone = false;
        $this->requests = [];

        $this->assertSame(ZoneReadBackendInterface::LOOKUP_CONFIGURED, $this->provider('5.1.7', ['large_zone_threshold' => 2])->nameLookupReason(1));
        $this->assertNull($this->provider('5.1.7', ['large_zone_threshold' => 5])->nameLookupReason(1));
        $this->assertNotContains('GET ' . self::ZONE_PATH, $this->requests);
    }

    public function testAZoneNamedInTheSettingIsLookedUpByNameWithoutAnyRequest(): void
    {
        $provider = $this->provider('5.1.7', ['large_zones' => ['Other.example', 'RPZ.example.']]);

        $this->assertSame(ZoneReadBackendInterface::LOOKUP_CONFIGURED, $provider->nameLookupReason(1));
        $this->assertSame([], $this->requests);
    }

    public function testAZoneThatFailedToLoadIsLookedUpByNameWhateverTheSetting(): void
    {
        $this->provider('5.1.7', [], true)->getZoneRecords(1, 'rpz.example');

        $this->assertSame(ZoneReadBackendInterface::LOOKUP_TOO_LARGE, $this->provider('5.1.7')->nameLookupReason(1));
    }

    public function testASqlBackendNeverLooksUpByName(): void
    {
        $this->assertNull((new SqlDnsBackendProvider($this->db, $this->config(), new NullLogger()))->nameLookupReason(1));
    }

    public function testALookupReadsOneRrsetAndNeverTheZone(): void
    {
        $provider = $this->provider('5.2.0');

        $result = $this->service($provider)->lookupZoneRecords(1, 'rpz.example', 'bad1.com', '', false, 'name', 'ASC', 0, 10);

        $this->assertSame('bad1.com.rpz.example', $result['name']);
        $this->assertSame(1, $result['total']);
        $this->assertSame('bad1.com.rpz.example', $result['records'][0]->name);
        $this->assertSame('CNAME', $result['records'][0]->type);
        $this->assertSame(['GET ' . self::ZONE_PATH . '?rrset_name=bad1.com.rpz.example.'], $this->requests);
    }

    public function testACompleteNameAndARelativeOneReadTheSameRrset(): void
    {
        $service = $this->service($this->provider('5.2.0'));

        $relative = $service->lookupZoneRecords(1, 'rpz.example', 'bad1.com', 'CNAME', false, 'name', 'ASC', 0, 10);
        $complete = $service->lookupZoneRecords(1, 'rpz.example', 'bad1.com.rpz.example.', 'CNAME', false, 'name', 'ASC', 0, 10);

        $this->assertSame($relative['name'], $complete['name']);
        $this->assertSame(1, $complete['total']);
        $this->assertContains('GET ' . self::ZONE_PATH . '?rrset_name=bad1.com.rpz.example.&rrset_type=CNAME', $this->requests);
    }

    public function testAWildcardOwnerIsAnOrdinaryNameAndMatchesOnlyItself(): void
    {
        $service = $this->service($this->provider('5.2.0'));

        $result = $service->lookupZoneRecords(1, 'rpz.example', '*.bad1.com', '', false, 'name', 'ASC', 0, 10);

        $this->assertSame('*.bad1.com.rpz.example', $result['name']);
        $this->assertSame(1, $result['total']);
        $this->assertContains('GET ' . self::ZONE_PATH . '?rrset_name=%2A.bad1.com.rpz.example.', $this->requests);
    }

    public function testTheApexIsTypedAsAtOrByItsOwnName(): void
    {
        $service = $this->service($this->provider('5.2.0'));

        $this->assertSame('rpz.example', $service->lookupZoneRecords(1, 'rpz.example', '@', 'SOA', false, 'name', 'ASC', 0, 10)['name']);
        $this->assertSame(1, $service->lookupZoneRecords(1, 'rpz.example', 'rpz.example', 'SOA', false, 'name', 'ASC', 0, 10)['total']);
    }

    public function testAMissIsEmptyNotAnError(): void
    {
        $result = $this->service($this->provider('5.2.0'))->lookupZoneRecords(1, 'rpz.example', 'nope', '', false, 'name', 'ASC', 0, 10);

        $this->assertSame([], $result['records']);
        $this->assertSame(0, $result['total']);
    }

    public function testATypeThatIsNotAtTheNameIsAMiss(): void
    {
        $result = $this->service($this->provider('5.2.0'))->lookupZoneRecords(1, 'rpz.example', 'bad1.com', 'TXT', false, 'name', 'ASC', 0, 10);

        $this->assertSame([], $result['records']);
    }

    public function testAddingARecordInALookupZoneStillReadsOneRrset(): void
    {
        $provider = $this->provider('5.2.0');

        $this->assertFalse($provider->recordExists(1, 'new.rpz.example', 'A', '192.0.2.1'));
        $this->assertNotNull($provider->createRecordAtomic(1, 'new.rpz.example', 'A', '192.0.2.1', 300, 0));

        $this->assertNotContains('GET ' . self::ZONE_PATH, $this->requests);
    }

    public function testBeforePowerDns5NoLookupIsOfferedBecauseItWouldDownloadTheZone(): void
    {
        $provider = $this->provider('4.9.12', ['large_zones' => ['rpz.example']]);
        $this->assertNull($provider->nameLookupReason(1));
        $this->assertNull($provider->nameLookupReason(1, true));

        $this->provider('4.9.12', [], true)->getZoneRecords(1, 'rpz.example');
        $this->assertNull($this->provider('4.9.12')->nameLookupReason(1));
    }

    public function testAFailedFullReadOffersTheLookupForThatViewOnly(): void
    {
        $provider = $this->provider('5.1.7');

        $this->assertNull($provider->nameLookupReason(1));
        $this->assertSame(ZoneReadBackendInterface::LOOKUP_FAILED, $provider->nameLookupReason(1, true));
    }

    public function testALookupThatPowerDnsCouldNotAnswerIsAFailureNotAMiss(): void
    {
        $result = $this->service($this->provider('5.2.0'))->lookupZoneRecords(1, 'rpz.example', 'boom', '', false, 'name', 'ASC', 0, 10);

        $this->assertTrue($result['failed']);
        $this->assertSame([], $result['records']);
    }

    public function testANameThatCannotExistIsAMissWithoutAskingPowerDns(): void
    {
        $service = $this->service($this->provider('5.2.0'));

        $this->assertFalse($service->lookupZoneRecords(1, 'rpz.example', 'a..b', '', false, 'name', 'ASC', 0, 10)['failed']);
        $this->assertFalse($service->lookupZoneRecords(1, 'rpz.example', '.a', '', false, 'name', 'ASC', 0, 10)['failed']);
        $this->assertFalse($service->lookupZoneRecords(1, 'rpz.example', str_repeat('a', 64), '', false, 'name', 'ASC', 0, 10)['failed']);
        $this->assertFalse($service->lookupZoneRecords(1, 'rpz.example', 'a b', '', false, 'name', 'ASC', 0, 10)['failed']);
        $this->assertSame([], $this->requests);
    }

    public function testTheLookedUpNameIsLowerCasedSoTheRecordIdsMatchTheListing(): void
    {
        $result = $this->service($this->provider('5.2.0'))->lookupZoneRecords(1, 'rpz.example', 'BAD1.COM', '', false, 'name', 'ASC', 0, 10);

        $this->assertSame('bad1.com.rpz.example', $result['name']);
        $this->assertSame(1, $result['total']);
    }

    private function cappedSearch(): void
    {
        $this->searchResults = array_fill(0, 10000, [
            'object_type' => 'record', 'zone_id' => 'rpz.example.', 'name' => 'x.rpz.example.', 'type' => 'A',
            'content' => '192.0.2.1', 'disabled' => false, 'ttl' => 60,
        ]);
    }

    public function testACnameCheckInAZoneListedByNameSaysItCannotBeCompletedInsteadOfReadingTheZone(): void
    {
        $this->cappedSearch();
        $provider = $this->provider('5.2.0', ['large_zones' => ['rpz.example']]);

        $this->assertNull($provider->findZoneRecordsByContent(1, 'target.example'));
        $this->assertNotContains('GET ' . self::ZONE_PATH, $this->requests);
    }

    public function testACnameCheckInAMarkedZoneSaysItCannotBeCompletedEvenBeforePowerDns5(): void
    {
        $this->cappedSearch();
        $this->provider('4.9.12', [], true)->getZoneRecords(1, 'rpz.example');

        $this->assertNull($this->provider('4.9.12')->findZoneRecordsByContent(1, 'target.example'));
    }

    public function testACnameCheckInAnOrdinaryZoneStillFallsBackToTheZone(): void
    {
        $this->cappedSearch();
        $this->serveFullZone = true;

        $this->assertSame([], $this->provider('5.2.0')->findZoneRecordsByContent(1, 'target.example'));
        $this->assertContains('GET ' . self::ZONE_PATH, $this->requests);
    }

    public function testAFailedListingIsRememberedSoTheNextViewsSkipTheFullRead(): void
    {
        $this->provider('5.2.0')->rememberUnlistable(1);
        $this->requests = [];

        $next = $this->provider('5.2.0');

        $this->assertSame(ZoneReadBackendInterface::LOOKUP_FAILED, $next->nameLookupReason(1));
        $this->assertSame([], $next->getZoneRecords(1, 'rpz.example'));
        $this->assertNotContains('GET ' . self::ZONE_PATH, $this->requests);
    }

    public function testACnameCheckWhoseZoneReadJustTimedOutIsNotAPass(): void
    {
        $this->cappedSearch();

        $this->assertNull($this->provider('5.2.0', [], true)->findZoneRecordsByContent(1, 'target.example'));
    }

    public function testATimedOutReadKeepsTheTooLargeReason(): void
    {
        $this->provider('5.2.0', [], true)->getZoneRecords(1, 'rpz.example');

        $this->assertSame(ZoneReadBackendInterface::LOOKUP_TOO_LARGE, $this->provider('5.2.0')->nameLookupReason(1));
    }

    public function testACnameCheckWhoseZoneReadFailedWithAServerErrorIsNotAPass(): void
    {
        $this->cappedSearch();
        $this->serverErrorOnFullRead = true;

        $this->assertNull($this->provider('5.2.0')->findZoneRecordsByContent(1, 'target.example'));
    }

    public function testAFilteredViewWhoseFullReadFailedIsAFailedReadNotNoMatch(): void
    {
        $this->serverErrorOnFullRead = true;
        $provider = $this->provider('5.2.0');

        $result = $this->service($provider)->getZoneRecords(1, 'rpz.example', 0, 10, 'name', 'ASC', false, 'bad');

        $this->assertTrue($result['failed']);
    }

    public function testAFilterThatMatchesNothingInAReadableZoneIsNotAFailedRead(): void
    {
        $this->serveFullZone = true;

        $result = $this->service($this->provider('5.2.0'))->getZoneRecords(1, 'rpz.example', 0, 10, 'name', 'ASC', false, 'nomatch');

        $this->assertFalse($result['failed']);
    }

    public function testAFilterOverAReadableZoneWithoutRecordsIsNotAFailedRead(): void
    {
        $this->serveFullZone = true;
        $this->emptyZone = true;

        $result = $this->service($this->provider('4.9.12'))->getZoneRecords(1, 'rpz.example', 0, 10, 'name', 'ASC', false, 'x');

        $this->assertFalse($result['failed']);
    }

    public function testAFailedSearchIsNotAPassForTheCnameCheckAndTheZoneIsNotReadInstead(): void
    {
        $this->searchFails = true;
        $provider = $this->provider('5.2.0');

        $this->assertNull($provider->findZoneRecordsByContent(1, 'target.example'));
        $this->assertTrue($provider->lastContentSearchFailed());
        $this->assertNull($provider->findAllRecordsByContent('target.example'));
        $this->assertTrue($provider->lastContentSearchFailed());
        $this->assertNotContains('GET ' . self::ZONE_PATH, $this->requests);
    }

    public function testACappedSearchIsNotReportedAsAFailedRead(): void
    {
        $this->cappedSearch();
        $provider = $this->provider('5.2.0', ['large_zones' => ['rpz.example']]);

        $this->assertNull($provider->findZoneRecordsByContent(1, 'target.example'));
        $this->assertFalse($provider->lastContentSearchFailed());
    }

    public function testAZoneMarkedAfterAFailedReadReportsAFailedContentSearch(): void
    {
        $this->cappedSearch();
        $this->provider('5.2.0')->rememberUnlistable(1);
        $provider = $this->provider('5.2.0');

        $this->assertNull($provider->findZoneRecordsByContent(1, 'target.example'));
        $this->assertTrue($provider->lastContentSearchFailed());
    }

    public function testAFailedZoneReadBehindACappedSearchReportsAFailedContentSearch(): void
    {
        $this->cappedSearch();
        $this->serverErrorOnFullRead = true;
        $provider = $this->provider('5.2.0');

        $this->assertNull($provider->findZoneRecordsByContent(1, 'target.example'));
        $this->assertTrue($provider->lastContentSearchFailed());
    }
}
