<?php

namespace Poweradmin\Tests\Unit\Application\Service\Backend;

use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\Backend\DnsDataService;
use Poweradmin\Application\Service\Backend\RepositoryFactory;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Config\ConfigurationInterface;
use PDO;
use Poweradmin\Infrastructure\Session\SessionActor;
use Poweradmin\Infrastructure\Session\ArraySession;

#[BackupGlobals(true)]
#[CoversClass(DnsDataService::class)]
class DnsDataServiceTest extends TestCase
{
    private $mockBackend;
    private $mockDb;
    private $mockConfig;

    protected function setUp(): void
    {
        $this->mockBackend = $this->createMock(DnsBackendProviderInterface::class);
        $this->mockDb = $this->createMock(PDO::class);
        $this->mockConfig = $this->createMock(ConfigurationInterface::class);
        $this->mockConfig->method('get')->willReturnCallback(function (string $section, string $key, $default = null) {
            if ($section === 'database' && $key === 'type') {
                return 'mysql';
            }
            if ($section === 'database' && $key === 'pdns_db_name') {
                return '';
            }
            return $default;
        });

        // Default PDO mock setup for API mode (ownership queries)
        $stmtMock = $this->createMock(\PDOStatement::class);
        $stmtMock->method('execute')->willReturn(true);
        $stmtMock->method('fetch')->willReturn(false);
        $stmtMock->method('fetchAll')->willReturn([]);
        $stmtMock->method('fetchColumn')->willReturn(false);
        $stmtMock->method('bindValue')->willReturn(true);
        $this->mockDb->method('prepare')->willReturn($stmtMock);
        $this->mockDb->method('query')->willReturn($stmtMock);
    }

    private function createService(): DnsDataService
    {
        return new DnsDataService(new RepositoryFactory($this->mockDb, $this->mockConfig, $this->mockBackend, new ArraySession()), $this->mockBackend, $this->mockDb, new SessionActor(new ArraySession()), new ArraySession());
    }

    // ---------------------------------------------------------------
    // isApiBackend()
    // ---------------------------------------------------------------

    public function testIsApiBackendDelegates(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $service = $this->createService();
        $this->assertTrue($service->isApiBackend());
    }

    public function testIsNotApiBackend(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(false);
        $service = $this->createService();
        $this->assertFalse($service->isApiBackend());
    }

    // ---------------------------------------------------------------
    // countZones() - API mode
    // ---------------------------------------------------------------

    public function testCountZonesApiModeForward(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('getZones')->willReturn([
            ['id' => 1, 'name' => 'example.com', 'type' => 'NATIVE', 'dnssec' => false],
            ['id' => 2, 'name' => 'test.com', 'type' => 'NATIVE', 'dnssec' => false],
            ['id' => 3, 'name' => '10.in-addr.arpa', 'type' => 'NATIVE', 'dnssec' => false],
        ]);

        $service = $this->createService();
        $count = $service->countZones('all', 'all', 'forward');

        $this->assertSame(2, $count);
    }

    public function testCountZonesApiModeReverse(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('getZones')->willReturn([
            ['id' => 1, 'name' => 'example.com', 'type' => 'NATIVE', 'dnssec' => false],
            ['id' => 2, 'name' => '10.in-addr.arpa', 'type' => 'NATIVE', 'dnssec' => false],
            ['id' => 3, 'name' => '8.b.d.0.1.0.0.2.ip6.arpa', 'type' => 'NATIVE', 'dnssec' => false],
        ]);

        $service = $this->createService();
        $count = $service->countZones('all', 'all', 'reverse');

        $this->assertSame(2, $count);
    }

    public function testCountZonesApiModeWithLetterFilter(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('getZones')->willReturn([
            ['id' => 1, 'name' => 'alpha.com', 'type' => 'NATIVE', 'dnssec' => false],
            ['id' => 2, 'name' => 'bravo.com', 'type' => 'NATIVE', 'dnssec' => false],
            ['id' => 3, 'name' => 'another.com', 'type' => 'NATIVE', 'dnssec' => false],
        ]);

        $service = $this->createService();
        $count = $service->countZones('all', 'a', 'forward');

        $this->assertSame(2, $count);
    }

    // ---------------------------------------------------------------
    // getReverseZoneCounts() - API mode
    // ---------------------------------------------------------------

    public function testGetReverseZoneCountsApiMode(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);

        $service = $this->createService();
        $counts = $service->getReverseZoneCounts('all', 1);

        // API mode now delegates to ApiZoneRepository which queries local zones table
        $this->assertArrayHasKey('count_all', $counts);
        $this->assertArrayHasKey('count_ipv4', $counts);
        $this->assertArrayHasKey('count_ipv6', $counts);
    }

    // ---------------------------------------------------------------
    // getDistinctStartingLetters() - API mode
    // ---------------------------------------------------------------

    public function testGetDistinctStartingLettersApiMode(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);

        // The repository drops non-alphanumerics, de-duplicates and sorts the letters.
        $this->mockDb = $this->createMock(PDO::class);
        $this->mockDb->method('prepare')->willReturnCallback(function (string $sql) {
            $stmt = $this->createMock(\PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            $stmt->method('fetchAll')->willReturn(str_contains($sql, 'AS letter') ? ['b', 'a', '3', '_', 'a'] : []);

            return $stmt;
        });

        $service = $this->createService();
        $letters = $service->getDistinctStartingLetters(1, true);

        // API mode now delegates to ApiZoneRepository which queries local zones table
        $this->assertSame(['3', 'a', 'b'], $letters);
    }

    // ---------------------------------------------------------------
    // searchZones() - API mode
    // ---------------------------------------------------------------

    public function testSearchZonesApiMode(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('searchDnsData')->willReturn([
            'zones' => [
                ['id' => 1, 'name' => 'example.com', 'type' => 'NATIVE'],
            ],
            'records' => [],
        ]);

        // Mock the DB: query() for ownership, prepare() for record counts
        $mockStmt = $this->createMock(\PDOStatement::class);
        $mockStmt->method('fetch')->willReturn(false);
        $mockStmt->method('execute')->willReturn(true);
        $this->mockDb->method('query')->willReturn($mockStmt);
        $this->mockDb->method('prepare')->willReturn($mockStmt);
        $this->mockConfig->method('get')->willReturn('');

        $parameters = ['query' => 'example', 'zones' => true, 'records' => false];
        $service = $this->createService();
        $result = $service->searchZones($parameters, 'all', 'name', 'ASC', 10, false, 1);

        $this->assertCount(1, $result);
        $this->assertSame('example.com', $result[0]['name']);
        $this->assertArrayHasKey('user_id', $result[0]);
        $this->assertArrayHasKey('owner_fullnames', $result[0]);
    }

    // ---------------------------------------------------------------
    // searchRecords() - API mode
    // ---------------------------------------------------------------

    public function testSearchRecordsApiMode(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('searchDnsData')->willReturn([
            'zones' => [],
            'records' => [
                ['id' => 10, 'domain_id' => 1, 'name' => 'www.example.com', 'type' => 'A', 'content' => '1.2.3.4', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0, 'zone_name' => 'example.com'],
            ],
        ]);

        // Mock the DB: query() for ownership, prepare() for zone ownership enrichment
        $mockStmt = $this->createMock(\PDOStatement::class);
        $mockStmt->method('fetch')->willReturn(false);
        $mockStmt->method('execute')->willReturn(true);
        $this->mockDb->method('query')->willReturn($mockStmt);
        $this->mockDb->method('prepare')->willReturn($mockStmt);
        $this->mockConfig->method('get')->willReturn('');

        $parameters = ['query' => 'example', 'zones' => false, 'records' => true, 'type_filter' => '', 'content_filter' => ''];
        $service = $this->createService();
        $result = $service->searchRecords($parameters, 'all', 'name', 'ASC', false, 10, false, 1);

        $this->assertCount(1, $result);
        $this->assertSame('www.example.com', $result[0]['name']);
        $this->assertSame('A', $result[0]['type']);
        $this->assertFalse($result[0]['disabled']);
        $this->assertArrayHasKey('user_id', $result[0]);
        $this->assertArrayHasKey('domain_id', $result[0]);
    }

    public function testSearchZonesApiModeReturnsEmptyWhenNoMatch(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('searchDnsData')->willReturn([
            'zones' => [],
            'records' => [],
        ]);

        $mockStmt = $this->createMock(\PDOStatement::class);
        $mockStmt->method('fetch')->willReturn(false);
        $mockStmt->method('execute')->willReturn(true);
        $this->mockDb->method('query')->willReturn($mockStmt);
        $this->mockDb->method('prepare')->willReturn($mockStmt);
        $this->mockConfig->method('get')->willReturn('');

        $parameters = ['query' => 'nonexistent', 'zones' => true, 'records' => false];
        $service = $this->createService();
        $result = $service->searchZones($parameters, 'all', 'name', 'ASC', 10, false, 1);

        $this->assertCount(0, $result);
    }

    public function testSearchZonesTotalCountApiMode(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('searchDnsData')->willReturn([
            'zones' => [
                ['id' => 1, 'name' => 'example.com', 'type' => 'NATIVE'],
                ['id' => 2, 'name' => 'test.com', 'type' => 'NATIVE'],
            ],
            'records' => [],
        ]);

        $mockStmt = $this->createMock(\PDOStatement::class);
        $mockStmt->method('fetch')->willReturn(false);
        $mockStmt->method('execute')->willReturn(true);
        $this->mockDb->method('query')->willReturn($mockStmt);
        $this->mockDb->method('prepare')->willReturn($mockStmt);
        $this->mockConfig->method('get')->willReturn('');

        $parameters = ['query' => 'example', 'zones' => true, 'records' => false];
        $service = $this->createService();
        $total = $service->searchZonesTotalCount($parameters, 'all');

        $this->assertSame(2, $total);
    }

    // ---------------------------------------------------------------
    // batchCountZoneRecords() - API mode N+1 regression (#1178)
    // ---------------------------------------------------------------

    public function testApiRecordCountsAreFetchedPerZoneWithoutBulkStatsCall(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('searchDnsData')->willReturn([
            'zones' => [
                ['id' => 1, 'name' => 'one.example.com', 'type' => 'NATIVE'],
                ['id' => 2, 'name' => 'two.example.com', 'type' => 'NATIVE'],
                ['id' => 3, 'name' => 'three.example.com', 'type' => 'NATIVE'],
            ],
            'records' => [],
        ]);

        // PowerDNS's zone list carries no record count, so getZoneStats() is of
        // no use here and each count costs its own call.
        $this->mockBackend->expects($this->never())->method('getZoneStats');
        $this->mockBackend->expects($this->exactly(3))
            ->method('countZoneRecords')
            ->willReturnMap([[1, 5], [2, 9], [3, 2]]);

        $mockStmt = $this->createMock(\PDOStatement::class);
        $mockStmt->method('fetch')->willReturn(false);
        $mockStmt->method('execute')->willReturn(true);
        $this->mockDb->method('query')->willReturn($mockStmt);
        $this->mockDb->method('prepare')->willReturn($mockStmt);

        $parameters = ['query' => 'example', 'zones' => true, 'records' => false];
        $service = $this->createService();
        $result = $service->searchZones($parameters, 'all', 'name', 'ASC', 10, false, 1);

        $byName = [];
        foreach ($result as $zone) {
            $byName[$zone['name']] = $zone['count_records'];
        }
        $this->assertSame(5, $byName['one.example.com']);
        $this->assertSame(9, $byName['two.example.com']);
        $this->assertSame(2, $byName['three.example.com']);
    }

    public function testApiRecordCountsOnlyFetchedForZonesOnTheCurrentPage(): void
    {
        // Regression for #1387: counting every matched zone instead of just the
        // visible page turned a large result set into hundreds of API calls.
        $zones = [];
        for ($i = 1; $i <= 30; $i++) {
            $zones[] = ['id' => $i, 'name' => sprintf('zone%02d.example.com', $i), 'type' => 'NATIVE'];
        }

        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('searchDnsData')->willReturn(['zones' => $zones, 'records' => []]);

        $counted = [];
        $this->mockBackend->expects($this->exactly(10))
            ->method('countZoneRecords')
            ->willReturnCallback(function (int $id) use (&$counted): int {
                $counted[] = $id;
                return $id;
            });

        $mockStmt = $this->createMock(\PDOStatement::class);
        $mockStmt->method('fetch')->willReturn(false);
        $mockStmt->method('execute')->willReturn(true);
        $this->mockDb->method('query')->willReturn($mockStmt);
        $this->mockDb->method('prepare')->willReturn($mockStmt);

        $parameters = ['query' => 'example', 'zones' => true, 'records' => false];
        $service = $this->createService();
        $result = $service->searchZones($parameters, 'all', 'name', 'ASC', 10, false, 1);

        $this->assertCount(10, $result);
        sort($counted);
        $this->assertSame(range(1, 10), $counted, 'only the first page may be counted');
    }

    public function testSearchRecordsApiModeWithTypeFilter(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('searchDnsData')->willReturn([
            'zones' => [],
            'records' => [
                ['id' => 10, 'domain_id' => 1, 'name' => 'www.example.com', 'type' => 'A', 'content' => '1.2.3.4', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0, 'zone_name' => 'example.com'],
                ['id' => 11, 'domain_id' => 1, 'name' => 'example.com', 'type' => 'MX', 'content' => 'mail.example.com', 'ttl' => 3600, 'prio' => 10, 'disabled' => 0, 'zone_name' => 'example.com'],
            ],
        ]);

        $mockStmt = $this->createMock(\PDOStatement::class);
        $mockStmt->method('fetch')->willReturn(false);
        $mockStmt->method('execute')->willReturn(true);
        $this->mockDb->method('query')->willReturn($mockStmt);
        $this->mockDb->method('prepare')->willReturn($mockStmt);
        $this->mockConfig->method('get')->willReturn('');

        $parameters = ['query' => 'example', 'zones' => false, 'records' => true, 'type_filter' => 'A', 'content_filter' => ''];
        $service = $this->createService();
        $result = $service->searchRecords($parameters, 'all', 'name', 'ASC', false, 10, false, 1);

        $this->assertCount(1, $result);
        $this->assertSame('A', $result[0]['type']);
    }

    public function testSearchRecordsTotalCountApiMode(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('searchDnsData')->willReturn([
            'zones' => [],
            'records' => [
                ['id' => 10, 'domain_id' => 1, 'name' => 'www.example.com', 'type' => 'A', 'content' => '1.2.3.4', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0, 'zone_name' => 'example.com'],
                ['id' => 11, 'domain_id' => 1, 'name' => 'mail.example.com', 'type' => 'A', 'content' => '5.6.7.8', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0, 'zone_name' => 'example.com'],
            ],
        ]);

        $mockStmt = $this->createMock(\PDOStatement::class);
        $mockStmt->method('fetch')->willReturn(false);
        $mockStmt->method('execute')->willReturn(true);
        $this->mockDb->method('query')->willReturn($mockStmt);
        $this->mockDb->method('prepare')->willReturn($mockStmt);
        $this->mockConfig->method('get')->willReturn('');

        $parameters = ['query' => 'example', 'zones' => false, 'records' => true, 'type_filter' => '', 'content_filter' => ''];
        $service = $this->createService();
        $total = $service->searchRecordsTotalCount($parameters, 'all', false);

        $this->assertSame(2, $total);
    }

    // ---------------------------------------------------------------
    // searchZones() - API mode: preprocessing
    // ---------------------------------------------------------------

    public function testSearchZonesApiModeExactMatchWhenWildcardOff(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('searchDnsData')->willReturn([
            'zones' => [
                ['id' => 1, 'name' => 'example.com', 'type' => 'NATIVE'],
                ['id' => 2, 'name' => 'sub.example.com', 'type' => 'NATIVE'],
            ],
            'records' => [],
        ]);

        $mockStmt = $this->createMock(\PDOStatement::class);
        $mockStmt->method('fetch')->willReturn(false);
        $mockStmt->method('execute')->willReturn(true);
        $this->mockDb->method('query')->willReturn($mockStmt);
        $this->mockDb->method('prepare')->willReturn($mockStmt);
        $this->mockConfig->method('get')->willReturn('');

        $parameters = ['query' => 'example.com', 'zones' => true, 'records' => false, 'wildcard' => false, 'reverse' => false];
        $service = $this->createService();
        $result = $service->searchZones($parameters, 'all', 'name', 'ASC', 10, false, 1);

        // Only exact match should remain
        $this->assertCount(1, $result);
        $this->assertSame('example.com', $result[0]['name']);
    }

    public function testSearchRecordsApiModeExactMatchWhenWildcardOff(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('searchDnsData')->willReturn([
            'zones' => [],
            'records' => [
                ['id' => 10, 'domain_id' => 1, 'name' => 'www.example.com', 'type' => 'A', 'content' => '1.2.3.4', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0, 'zone_name' => 'example.com'],
                ['id' => 11, 'domain_id' => 1, 'name' => 'example.com', 'type' => 'A', 'content' => '5.6.7.8', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0, 'zone_name' => 'example.com'],
            ],
        ]);

        $mockStmt = $this->createMock(\PDOStatement::class);
        $mockStmt->method('fetch')->willReturn(false);
        $mockStmt->method('execute')->willReturn(true);
        $this->mockDb->method('query')->willReturn($mockStmt);
        $this->mockDb->method('prepare')->willReturn($mockStmt);
        $this->mockConfig->method('get')->willReturn('');

        $parameters = ['query' => 'www.example.com', 'zones' => false, 'records' => true, 'wildcard' => false, 'reverse' => false, 'type_filter' => '', 'content_filter' => ''];
        $service = $this->createService();
        $result = $service->searchRecords($parameters, 'all', 'name', 'ASC', false, 10, false, 1);

        // Only exact name match should remain
        $this->assertCount(1, $result);
        $this->assertSame('www.example.com', $result[0]['name']);
    }

    public function testSearchZonesApiModeReverseIpExpansion(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);

        // First call: direct query "192.168.1" - no results
        // Second call: reverse query "1.168.192" - finds the arpa zone
        $this->mockBackend->method('searchDnsData')->willReturnCallback(
            function (string $query, string $objectType) {
                if ($query === '192.168.1.0') {
                    return ['zones' => [], 'records' => []];
                }
                if ($query === '0.1.168.192') {
                    return [
                        'zones' => [
                            ['id' => 5, 'name' => '1.168.192.in-addr.arpa', 'type' => 'NATIVE'],
                        ],
                        'records' => [],
                    ];
                }
                return ['zones' => [], 'records' => []];
            }
        );

        $mockStmt = $this->createMock(\PDOStatement::class);
        $mockStmt->method('fetch')->willReturn(false);
        $mockStmt->method('execute')->willReturn(true);
        $this->mockDb->method('query')->willReturn($mockStmt);
        $this->mockDb->method('prepare')->willReturn($mockStmt);
        $this->mockConfig->method('get')->willReturn('');

        $parameters = ['query' => '192.168.1.0', 'zones' => true, 'records' => false, 'wildcard' => true, 'reverse' => true];
        $service = $this->createService();
        $result = $service->searchZones($parameters, 'all', 'name', 'ASC', 10, false, 1);

        $this->assertCount(1, $result);
        $this->assertSame('1.168.192.in-addr.arpa', $result[0]['name']);
    }

    // ---------------------------------------------------------------
    // getZoneRecords() - API mode
    // ---------------------------------------------------------------

    public function testGetZoneRecordsApiMode(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $records = [
            ['id' => 1, 'domain_id' => 1, 'name' => 'example.com', 'type' => 'SOA', 'content' => 'ns1.example.com admin.example.com 2024010101 3600 600 86400 3600', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0],
            ['id' => 2, 'domain_id' => 1, 'name' => 'example.com', 'type' => 'NS', 'content' => 'ns1.example.com', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0],
            ['id' => 3, 'domain_id' => 1, 'name' => 'www.example.com', 'type' => 'A', 'content' => '1.2.3.4', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0],
            ['id' => 4, 'domain_id' => 1, 'name' => 'mail.example.com', 'type' => 'MX', 'content' => 'mail.example.com', 'ttl' => 3600, 'prio' => 10, 'disabled' => 0],
        ];
        $this->mockBackend->method('getZoneNameById')->willReturn('example.com');
        $this->mockBackend->method('getZoneRecords')->willReturn($records);
        $this->mockBackend->method('countZoneRecords')->willReturn(4);

        $service = $this->createService();
        $result = $service->getZoneRecords(1, 'example.com', 0, 10, 'name', 'ASC');

        $this->assertArrayHasKey('records', $result);
        $this->assertArrayHasKey('total', $result);
        $this->assertSame(4, $result['total']);
        $this->assertCount(4, $result['records']);
    }

    public function testAFailedFullReadIsReportedInsteadOfACountOverNoRows(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('getZoneNameById')->willReturn('example.com');
        $this->mockBackend->method('getZoneRecords')->willReturn([]);
        // PowerDNS 5.2 counts without a body, so the count survives the failed read
        $this->mockBackend->method('countZoneRecords')->willReturn(1846862);
        $this->mockBackend->method('zoneHasRecords')->willReturn(true);

        $result = $this->createService()->getZoneRecords(1, 'example.com', 0, 10, 'name', 'ASC');

        $this->assertSame([], $result['records']);
        $this->assertSame(0, $result['total']);
        $this->assertTrue($result['failed']);
    }

    public function testAFailedFullReadOnALaterPageIsReportedToo(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('getZoneNameById')->willReturn('example.com');
        $this->mockBackend->method('getZoneRecords')->willReturn([]);
        $this->mockBackend->method('countZoneRecords')->willReturn(1846862);
        $this->mockBackend->method('zoneHasRecords')->willReturn(true);

        $this->assertTrue($this->createService()->getZoneRecords(1, 'example.com', 20, 10, 'name', 'ASC')['failed']);
    }

    public function testAFailedFullReadOnALaterPageIsReportedBeforePowerDns52TooWhereNothingCountsTheZone(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('getZoneNameById')->willReturn('example.com');
        $this->mockBackend->method('getZoneRecords')->willReturn([]);
        $this->mockBackend->method('countZoneRecords')->willReturn(null);
        $this->mockBackend->method('zoneHasRecords')->willReturn(true);

        $this->assertTrue($this->createService()->getZoneRecords(1, 'example.com', 20, 10, 'name', 'ASC')['failed']);
    }

    public function testAnEmptyZoneIsNotAFailedRead(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('getZoneNameById')->willReturn('example.com');
        $this->mockBackend->method('getZoneRecords')->willReturn([]);
        $this->mockBackend->method('countZoneRecords')->willReturn(0);
        $this->mockBackend->method('zoneHasRecords')->willReturn(false);

        $result = $this->createService()->getZoneRecords(1, 'example.com', 0, 10, 'name', 'ASC');

        $this->assertSame(0, $result['total']);
        $this->assertFalse($result['failed']);
    }

    public function testAnEmptyLaterPageIsNotAFailedRead(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('getZoneNameById')->willReturn('example.com');
        $this->mockBackend->method('getZoneRecords')->willReturn([
            ['id' => 1, 'domain_id' => 1, 'name' => 'example.com', 'type' => 'SOA', 'content' => 'x', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0],
        ]);
        $this->mockBackend->method('countZoneRecords')->willReturn(1);
        $this->mockBackend->method('zoneHasRecords')->willReturn(true);

        $result = $this->createService()->getZoneRecords(1, 'example.com', 50, 10, 'name', 'ASC');

        $this->assertSame([], $result['records']);
        $this->assertFalse($result['failed']);
        $this->assertSame(1, $result['total']);
    }

    public function testGetZoneRecordsApiModeWithTypeFilter(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('getRecordsByZoneId')->willReturnCallback(function ($zoneId, $type = null) {
            $records = [
                ['id' => 1, 'domain_id' => 1, 'name' => 'example.com', 'type' => 'SOA', 'content' => 'test', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0],
                ['id' => 2, 'domain_id' => 1, 'name' => 'example.com', 'type' => 'NS', 'content' => 'ns1.example.com', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0],
                ['id' => 3, 'domain_id' => 1, 'name' => 'www.example.com', 'type' => 'A', 'content' => '1.2.3.4', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0],
            ];
            if ($type !== null) {
                return array_values(array_filter($records, fn($r): bool => $r['type'] === $type));
            }
            return $records;
        });

        $service = $this->createService();
        $result = $service->getZoneRecords(1, 'example.com', 0, 10, 'name', 'ASC', false, '', 'A');

        $this->assertSame(1, $result['total']);
        $this->assertCount(1, $result['records']);
        $this->assertSame('A', $result['records'][0]['type']);
    }

    public function testGetZoneRecordsApiModeWithPagination(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);

        $records = [];
        for ($i = 1; $i <= 20; $i++) {
            $records[] = [
                'id' => $i, 'domain_id' => 1, 'name' => "host{$i}.example.com",
                'type' => 'A', 'content' => "10.0.0.{$i}", 'ttl' => 3600, 'prio' => 0, 'disabled' => 0,
            ];
        }
        $this->mockBackend->method('getZoneNameById')->willReturn('example.com');
        $this->mockBackend->method('getZoneRecords')->willReturn($records);
        $this->mockBackend->method('countZoneRecords')->willReturn(20);

        $service = $this->createService();
        $result = $service->getZoneRecords(1, 'example.com', 5, 10, 'name', 'ASC');

        $this->assertSame(20, $result['total']);
        $this->assertCount(10, $result['records']);
    }

    public function testGetZoneRecordsApiModeWithSearch(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('getRecordsByZoneId')->willReturn([
            ['id' => 1, 'domain_id' => 1, 'name' => 'www.example.com', 'type' => 'A', 'content' => '1.2.3.4', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0],
            ['id' => 2, 'domain_id' => 1, 'name' => 'mail.example.com', 'type' => 'A', 'content' => '5.6.7.8', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0],
            ['id' => 3, 'domain_id' => 1, 'name' => 'ftp.example.com', 'type' => 'A', 'content' => '1.2.3.5', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0],
        ]);

        $service = $this->createService();
        $result = $service->getZoneRecords(1, 'example.com', 0, 10, 'name', 'ASC', false, 'mail');

        $this->assertSame(1, $result['total']);
        $this->assertSame('mail.example.com', $result['records'][0]['name']);
    }

    public function testSearchRecordsApiModeCarriesZoneOwnershipIntoTheResult(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('searchDnsData')->willReturn([
            'zones' => [],
            'records' => [
                ['id' => 10, 'domain_id' => 1, 'name' => 'www.example.com', 'type' => 'A', 'content' => '1.2.3.4', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0, 'zone_name' => 'example.com'],
                ['id' => 11, 'domain_id' => 2, 'name' => 'www.other.com', 'type' => 'A', 'content' => '1.2.3.5', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0, 'zone_name' => 'other.com'],
            ],
        ]);

        $ownerRows = [
            ['domain_id' => 1, 'owner' => 7, 'user_id' => 7, 'username' => 'alice', 'fullname' => 'Alice A'],
        ];
        $mockStmt = $this->createMock(\PDOStatement::class);
        $mockStmt->method('execute')->willReturn(true);
        $mockStmt->method('bindValue')->willReturn(true);
        $mockStmt->method('fetch')->willReturnCallback(function () use (&$ownerRows) {
            return array_shift($ownerRows) ?? false;
        });
        // setUp's prepare() stub would win over a second one on the same mock
        $this->mockDb = $this->createMock(PDO::class);
        $this->mockDb->method('prepare')->willReturn($mockStmt);

        $parameters = ['query' => 'www', 'zones' => false, 'records' => true, 'type_filter' => '', 'content_filter' => ''];
        $result = $this->createService()->searchRecords($parameters, 'all', 'name', 'ASC', false, 10, false, 1);

        $byId = array_column($result, null, 'id');
        $this->assertSame(7, $byId[10]['user_id']);
        $this->assertSame('Alice A', $byId[10]['fullname']);
        $this->assertSame(0, $byId[11]['user_id']);
        $this->assertSame('', $byId[11]['fullname']);
    }

    public function testSearchRecordsApiModeFillsCommentsFromTheZoneRrsets(): void
    {
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('searchDnsData')->willReturn([
            'zones' => [],
            'records' => [
                ['id' => 10, 'domain_id' => 1, 'name' => 'www.example.com', 'type' => 'A', 'content' => '1.2.3.4', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0, 'zone_name' => 'example.com'],
                ['id' => 11, 'domain_id' => 1, 'name' => 'mail.example.com', 'type' => 'A', 'content' => '1.2.3.5', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0, 'zone_name' => 'example.com'],
            ],
        ]);
        $this->mockBackend->expects($this->once())->method('getZoneRecords')->with(1, 'example.com')->willReturn([
            ['name' => 'www.example.com', 'type' => 'A', 'api_comment' => 'web box'],
            ['name' => 'mail.example.com', 'type' => 'A'],
        ]);

        $parameters = ['query' => 'example', 'zones' => false, 'records' => true, 'type_filter' => '', 'content_filter' => ''];
        $result = $this->createService()->searchRecords($parameters, 'all', 'name', 'ASC', false, 10, true, 1);

        $byId = array_column($result, null, 'id');
        $this->assertSame('web box', $byId[10]['comment']);
        $this->assertSame('', $byId[11]['comment']);
    }

    public function testApiModeKeepsTheZoneSyncThrottleInTheInjectedSession(): void
    {
        $_SESSION = [];
        $session = new ArraySession();
        $this->mockBackend->method('isApiBackend')->willReturn(true);
        $this->mockBackend->method('getZones')->willReturn([]);
        // The repository's own sync stays throttled so only the service's sync can write
        $repositories = new RepositoryFactory($this->mockDb, $this->mockConfig, $this->mockBackend, new ArraySession(['zone_sync_last' => time()]));
        $service = new DnsDataService($repositories, $this->mockBackend, $this->mockDb, new SessionActor(new ArraySession()), $session);

        $service->getReverseZoneCounts('all', 1);

        $this->assertIsInt($session->get('zone_sync_last'));
        $this->assertSame([], $_SESSION);
    }
}
