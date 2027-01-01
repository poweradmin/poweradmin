<?php

namespace Poweradmin\Tests\Unit\Infrastructure\Service;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Error\ApiErrorException;
use Poweradmin\Domain\ValueObject\RecordIdentifier;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Psr\Log\NullLogger;
use Poweradmin\Infrastructure\Session\ApiStatusService;
use Poweradmin\Infrastructure\Session\ArraySession;
use PHPUnit\Framework\Attributes\BackupGlobals;

#[CoversClass(ApiDnsBackendProvider::class)]
class ApiDnsBackendProviderTest extends TestCase
{
    private $mockClient;
    private $mockDb;
    private $mockConfig;
    private ApiDnsBackendProvider $provider;

    protected function setUp(): void
    {
        $this->mockClient = $this->createMock(PowerdnsApiClient::class);
        $this->mockDb = $this->createMock(PDO::class);
        $this->mockConfig = $this->createMock(ConfigurationInterface::class);

        $this->provider = new ApiDnsBackendProvider(
            $this->mockClient,
            $this->mockDb,
            $this->mockConfig,
            new ApiStatusService(new ArraySession()),
            new NullLogger()
        );
    }

    public function testIsApiBackendReturnsTrue(): void
    {
        $this->assertTrue($this->provider->isApiBackend());
    }

    public function testApiBackendWritesCannotJoinTheLocalTransaction(): void
    {
        $this->assertFalse($this->provider->supportsLocalWriteTransaction());
    }

    public function testApiBackendRecordIdsAreEncoded(): void
    {
        $this->assertFalse($this->provider->recordIdsAreNumeric());
    }

    public function testApiBackendManagesTheSoaAndAllocatesZoneIds(): void
    {
        $this->assertTrue($this->provider->managesSoaRecord());
        $this->assertTrue($this->provider->allocatesZoneIdsLocally());
    }

    public function testApiBackendOffersServerSideFeaturesButCannotSortListsInTheQuery(): void
    {
        $this->assertTrue($this->provider->providesSignedSerial());
        $this->assertTrue($this->provider->supportsZoneRetrieve());
        $this->assertTrue($this->provider->supportsZoneNotify());
        $this->assertTrue($this->provider->syncsZoneListFromServer());
        $this->assertFalse($this->provider->supportsRecordCountSort());
        $this->assertFalse($this->provider->supportsGroupSort());
    }

    public function testDeleteZoneWithoutNameDeclinesInsteadOfTargetingTheRoot(): void
    {
        $this->mockClient->expects($this->never())->method('deleteZone');

        $this->assertFalse($this->provider->deleteZone(1, ''));
    }

    // ---------------------------------------------------------------
    // Cross-zone lookups and counts
    // ---------------------------------------------------------------

    /**
     * Wire searchData() to a fixed hit list and the local zones query to one zone; records
     * the queries it was asked, which must be exact (no wildcard) and use the large limit.
     *
     * @param list<string> $queries Filled with each query searchData() received
     */
    private function stubSearchHits(array $hits, array &$queries): void
    {
        $this->mockClient->method('trySearchData')
            ->willReturnCallback(function (string $query, string $type, int $max) use ($hits, &$queries): array {
                $this->assertSame('record', $type);
                $this->assertSame(10000, $max);
                $queries[] = $query;

                return $hits;
            });

        $stmtZones = $this->createMock(PDOStatement::class);
        $stmtZones->method('fetch')->willReturnOnConsecutiveCalls(
            ['id' => 1, 'domain_id' => 1, 'zone_name' => 'example.com'],
            false,
            ['id' => 1, 'domain_id' => 1, 'zone_name' => 'example.com'],
            false
        );
        $this->mockDb->method('query')->willReturn($stmtZones);
    }

    private static function searchHit(string $name, string $type, string $content, string $zone = 'example.com.'): array
    {
        return ['object_type' => 'record', 'name' => $name, 'type' => $type, 'content' => $content, 'ttl' => 3600, 'zone' => $zone];
    }

    public function testFindRecordsByContentMatchesTheDbFormattedContent(): void
    {
        $queries = [];
        $this->stubSearchHits([
            self::searchHit('mail.example.com.', 'MX', '10 www.example.com.'),
            self::searchHit('ns.example.com.', 'NS', 'www.example.com.'),
            self::searchHit('txt.example.com.', 'TXT', 'www.example.com'),
            self::searchHit('www.example.com.', 'A', '192.0.2.1'),
        ], $queries);

        $records = $this->provider->findRecordsByContent('www.example.com');

        // MX and NS lose the trailing dot (and MX its priority) like the SQL rows they mirror;
        // both stored forms are asked for and a record found by both is listed once
        $this->assertSame(['MX', 'NS', 'TXT'], array_column($records, 'type'));
        $this->assertSame(10, $records[0]['prio']);
        $this->assertSame(['www.example.com', 'www.example.com.'], $queries);
    }

    public function testGetZonesByIdsSortsByNameAndSkipsUnknownIds(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('bindValue');
        $stmt->method('execute');
        $stmt->method('fetch')->willReturnCallback(function () {
            static $rows = [
                ['id' => 2, 'zone_name' => 'other.org', 'zone_type' => 'NATIVE', 'zone_master' => ''],
                false,
                ['id' => 3, 'zone_name' => 'alpha.net', 'zone_type' => 'SLAVE', 'zone_master' => '192.0.2.1'],
            ];
            return array_shift($rows);
        });
        $this->mockDb->method('prepare')->willReturn($stmt);

        $this->mockClient->method('getZone')->willReturnCallback(fn(string $name) => match ($name) {
            'other.org.' => ['kind' => 'Native', 'masters' => []],
            'alpha.net.' => ['kind' => 'Slave', 'masters' => ['192.0.2.1']],
            default => null,
        });

        $this->assertSame([
            ['id' => 3, 'name' => 'alpha.net', 'type' => 'SLAVE'],
            ['id' => 2, 'name' => 'other.org', 'type' => 'NATIVE'],
        ], $this->provider->getZonesByIds([2, 99, 3]));
    }

    public function testCountZonesSkipsDnssecAndCountsTheApiList(): void
    {
        $zone = $this->createMock(\Poweradmin\Domain\Model\Zone::class);
        $zone->method('getName')->willReturn('example.com.');

        $this->mockClient->expects($this->once())->method('getAllZones')->with(false)->willReturn([$zone, $zone]);
        $this->mockClient->method('getAllZoneKinds')->willReturn([]);

        $stmtZones = $this->createMock(PDOStatement::class);
        $stmtZones->method('fetch')->willReturn(false);
        $this->mockDb->method('query')->willReturn($stmtZones);

        $this->assertSame(2, $this->provider->countZones());
    }

    public function testCountRecordsIsUnavailable(): void
    {
        $this->assertNull($this->provider->countRecords());
    }

    public function testRetrieveZoneTriggersAxfrForSlave(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')->willReturn(['zone_name' => 'example.com', 'zone_type' => 'SLAVE']);
        $this->mockDb->method('prepare')->willReturn($stmt);

        $this->mockClient->expects($this->once())
            ->method('retrieveZone')
            ->with('example.com.')
            ->willReturn(true);

        $this->assertTrue($this->provider->retrieveZone(42));
    }

    public function testRetrieveZoneAsksPowerDnsForTheKindOfAnUnsyncedRow(): void
    {
        $stmt = $this->stubCanonicalRowLookup(['zone_name' => 'example.com', 'zone_type' => null]);
        $this->mockDb->method('prepare')->willReturn($stmt);
        $this->mockClient->expects($this->once())->method('getZone')->with('example.com.', false)
            ->willReturn(['kind' => 'Slave', 'masters' => ['192.0.2.1']]);
        $this->mockClient->expects($this->once())->method('retrieveZone')->with('example.com.')->willReturn(true);

        $this->assertTrue($this->provider->retrieveZone(42));
    }

    public function testRetrieveZoneDoesNothingForNonSlave(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')->willReturn(['zone_name' => 'example.com', 'zone_type' => 'NATIVE']);
        $this->mockDb->method('prepare')->willReturn($stmt);

        $this->mockClient->expects($this->never())->method('retrieveZone');

        $this->assertFalse($this->provider->retrieveZone(42));
    }

    public function testNotifyZoneQueuesNotifyForPrimary(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')->willReturn(['zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $this->mockDb->method('prepare')->willReturn($stmt);

        $this->mockClient->expects($this->once())
            ->method('notifyZone')
            ->with('example.com.')
            ->willReturn(true);

        $this->assertTrue($this->provider->notifyZone(42));
    }

    public function testNotifyZoneAsksPowerDnsForTheKindOfAnUnsyncedRow(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')->willReturn(['zone_name' => 'example.com', 'zone_type' => null]);
        $this->mockDb->method('prepare')->willReturn($stmt);
        $this->mockClient->method('getZone')->with('example.com.', false)->willReturn(['kind' => 'Master', 'masters' => []]);

        $this->mockClient->expects($this->once())->method('notifyZone')->with('example.com.')->willReturn(true);

        $this->assertTrue($this->provider->notifyZone(42));
    }

    public function testNotifyZoneDoesNothingForAnUnknownZone(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')->willReturn(false);
        $this->mockDb->method('prepare')->willReturn($stmt);

        $this->mockClient->expects($this->never())->method('notifyZone');

        $this->assertFalse($this->provider->notifyZone(42));
    }

    public function testNotifyZoneDoesNothingForSecondary(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')->willReturn(['zone_name' => 'example.com', 'zone_type' => 'SLAVE']);
        $this->mockDb->method('prepare')->willReturn($stmt);

        $this->mockClient->expects($this->never())->method('notifyZone');

        $this->assertFalse($this->provider->notifyZone(42));
    }

    // ---------------------------------------------------------------
    // Zone operations
    // ---------------------------------------------------------------

    public function testCreateZoneCallsApiWithTrailingDot(): void
    {
        $this->mockClient->expects($this->once())
            ->method('createZoneWithData')
            ->with([
                'name' => 'example.com.',
                'kind' => 'NATIVE',
                'nameservers' => [],
            ])
            ->willReturn(['name' => 'example.com.']);

        // Mock: SELECT id FROM zones WHERE zone_name = :name -> returns existing id 42
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(['id' => 42, 'domain_id' => 42]);
        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->createZone('example.com', 'NATIVE');

        $this->assertEquals(42, $result);
    }

    public function testCreateSlaveZoneIncludesMasters(): void
    {
        $this->mockClient->expects($this->once())
            ->method('createZoneWithData')
            ->with([
                'name' => 'slave.example.com.',
                'kind' => 'SLAVE',
                'nameservers' => [],
                'masters' => ['192.168.1.1'],
            ])
            ->willReturn(['name' => 'slave.example.com.']);

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(['id' => 43, 'domain_id' => 43]);
        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->createZone('slave.example.com', 'SLAVE', '192.168.1.1');

        $this->assertEquals(43, $result);
    }

    public function testCreateConsumerZoneIncludesMasters(): void
    {
        $this->mockClient->expects($this->once())
            ->method('createZoneWithData')
            ->with([
                'name' => 'catalog.example.com.',
                'kind' => 'CONSUMER',
                'nameservers' => [],
                'masters' => ['192.0.2.42'],
            ])
            ->willReturn(['name' => 'catalog.example.com.']);

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(['id' => 44, 'domain_id' => 44]);
        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->createZone('catalog.example.com', 'CONSUMER', '192.0.2.42');

        $this->assertEquals(44, $result);
    }

    public function testCreateProducerZoneOmitsMasters(): void
    {
        $this->mockClient->expects($this->once())
            ->method('createZoneWithData')
            ->with([
                'name' => 'catalog.example.com.',
                'kind' => 'PRODUCER',
                'nameservers' => [],
            ])
            ->willReturn(['name' => 'catalog.example.com.']);

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(['id' => 45, 'domain_id' => 45]);
        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->createZone('catalog.example.com', 'PRODUCER', '');

        $this->assertEquals(45, $result);
    }

    public function testCreateSlaveZoneIncludesMultipleMasters(): void
    {
        $this->mockClient->expects($this->once())
            ->method('createZoneWithData')
            ->with([
                'name' => 'slave.example.com.',
                'kind' => 'SLAVE',
                'nameservers' => [],
                'masters' => ['192.0.2.1', '2001:db8::1'],
            ])
            ->willReturn(['name' => 'slave.example.com.']);

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(['id' => 43, 'domain_id' => 43]);
        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->createZone('slave.example.com', 'SLAVE', '192.0.2.1, 2001:db8::1');

        $this->assertEquals(43, $result);
    }

    public function testCreateZoneReturnsFalseOnApiFailure(): void
    {
        $this->mockClient->expects($this->once())
            ->method('createZoneWithData')
            ->willReturn(null);

        $result = $this->provider->createZone('example.com', 'NATIVE');

        $this->assertFalse($result);
    }

    public function testCreateZoneInsertsNewEntryWhenNotExists(): void
    {
        $this->mockClient->expects($this->once())
            ->method('createZoneWithData')
            ->willReturn(['name' => 'newzone.com.']);

        // After the allocator's marker prepares: SELECT id FROM zones WHERE zone_name = :name -> false (not found)
        $stmtSelect = $this->createMock(PDOStatement::class);
        $stmtSelect->method('execute');
        $stmtSelect->method('fetch')->willReturn(false);

        // Second prepare: INSERT INTO zones
        $stmtInsert = $this->createMock(PDOStatement::class);
        $stmtInsert->method('bindValue');
        $stmtInsert->method('execute');

        // The allocator first records that the database now holds API-mode zone ids
        $stmtMarker = $this->createMock(PDOStatement::class);
        $stmtMarker->method('execute')->willReturn(true);

        // Next three prepares: the allocator reads zone ids, group assignments and key scopes (none)
        $stmtIds = $this->createMock(PDOStatement::class);
        $stmtIds->method('fetchAll')->willReturn([]);

        // Last prepare: UPDATE zones SET domain_id = :did WHERE id = :id
        $stmtUpdate = $this->createMock(PDOStatement::class);
        $stmtUpdate->method('bindValue');
        $stmtUpdate->method('execute');

        $this->mockDb->method('prepare')->willReturnOnConsecutiveCalls(
            $stmtMarker,
            $stmtMarker,
            $stmtSelect,
            $stmtInsert,
            $stmtIds,
            $stmtIds,
            $stmtIds,
            $stmtUpdate
        );

        $this->mockDb->method('lastInsertId')->willReturn('7');

        $result = $this->provider->createZone('newzone.com', 'NATIVE');

        $this->assertEquals(7, $result);
    }

    public function testDeleteZoneCallsApiWithTrailingDot(): void
    {
        $this->mockClient->method('getZone')->willReturn(['kind' => 'Native']);
        $this->mockClient->expects($this->once())
            ->method('deleteZone')
            ->willReturn(true);

        $result = $this->provider->deleteZone(1, 'example.com');

        $this->assertTrue($result);
    }

    public function testUpdateZoneTypeCallsApiWithCorrectData(): void
    {
        $this->mockClient->method('getZone')->willReturn(['kind' => 'Native']);
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmt->method('bindValue');

        $stmtUpdate = $this->createMock(PDOStatement::class);
        $stmtUpdate->method('bindValue');
        $stmtUpdate->method('execute');

        $this->mockDb->method('prepare')->willReturnOnConsecutiveCalls($stmt, $stmtUpdate);

        $this->mockClient->expects($this->once())
            ->method('updateZoneProperties')
            ->with('example.com.', ['kind' => 'MASTER', 'masters' => []])
            ->willReturn(true);

        $result = $this->provider->updateZoneType(1, 'MASTER');

        $this->assertTrue($result);
    }

    public function testUpdateZoneTypeSlaveKeepsMasters(): void
    {
        $this->mockClient->method('getZone')->willReturn(['kind' => 'Native']);
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmt->method('bindValue');

        $stmtUpdate = $this->createMock(PDOStatement::class);
        $stmtUpdate->method('bindValue');
        $stmtUpdate->method('execute');

        $this->mockDb->method('prepare')->willReturnOnConsecutiveCalls($stmt, $stmtUpdate);

        $this->mockClient->expects($this->once())
            ->method('updateZoneProperties')
            ->with('example.com.', ['kind' => 'SLAVE'])
            ->willReturn(true);

        $result = $this->provider->updateZoneType(1, 'SLAVE');

        $this->assertTrue($result);
    }

    public function testUpdateZoneTypeConsumerKeepsMasters(): void
    {
        $this->mockClient->method('getZone')->willReturn(['kind' => 'Native']);
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'SLAVE']);
        $stmt->method('bindValue');

        $stmtUpdate = $this->createMock(PDOStatement::class);
        $stmtUpdate->method('bindValue');
        $stmtUpdate->method('execute');

        $this->mockDb->method('prepare')->willReturnOnConsecutiveCalls($stmt, $stmtUpdate);

        // A consumer AXFRs its catalog from a primary; clearing masters would break replication.
        $this->mockClient->expects($this->once())
            ->method('updateZoneProperties')
            ->with('example.com.', ['kind' => 'CONSUMER'])
            ->willReturn(true);

        $result = $this->provider->updateZoneType(1, 'CONSUMER');

        $this->assertTrue($result);
    }

    public function testUpdateZoneTypeProducerClearsMasters(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmt->method('bindValue');

        $stmtUpdate = $this->createMock(PDOStatement::class);
        $stmtUpdate->method('bindValue');
        $stmtUpdate->method('execute');

        $this->mockDb->method('prepare')->willReturnOnConsecutiveCalls($stmt, $stmtUpdate);

        $this->mockClient->expects($this->once())
            ->method('updateZoneProperties')
            ->with('example.com.', ['kind' => 'PRODUCER', 'masters' => []])
            ->willReturn(true);

        $result = $this->provider->updateZoneType(1, 'PRODUCER');

        $this->assertTrue($result);
    }

    public function testUpdateZoneCatalogSendsTheDottedName(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('bindValue');
        $stmt->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $this->mockDb->method('prepare')->willReturn($stmt);

        $this->mockClient->expects($this->once())
            ->method('updateZoneProperties')
            ->with('example.com.', ['catalog' => 'producer.example.com.'])
            ->willReturn(true);

        $this->assertTrue($this->provider->updateZoneCatalog(1, 'producer.example.com'));
    }

    public function testUpdateZoneCatalogClearsWithEmptyStringNotNull(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('bindValue');
        $stmt->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $this->mockDb->method('prepare')->willReturn($stmt);

        // PowerDNS reads this field only when it is a JSON string. A null is
        // silently ignored, leaving the zone in its catalog while reporting success.
        $this->mockClient->expects($this->once())
            ->method('updateZoneProperties')
            ->with('example.com.', $this->callback(function ($data) {
                $this->assertArrayHasKey('catalog', $data);
                $this->assertNotNull($data['catalog']);
                return $data['catalog'] === '';
            }))
            ->willReturn(true);

        $this->assertTrue($this->provider->updateZoneCatalog(1, ''));
    }

    public function testGetCatalogMembersUsesTheBulkListAndNeverReadsZonesIndividually(): void
    {
        // Reading catalog per zone would reintroduce the N+1 that #1387 removed.
        $this->mockClient->expects($this->once())
            ->method('getAllZoneKinds')
            ->willReturn([
                'member.example.com.' => ['kind' => 'MASTER', 'masters' => [], 'catalog' => 'producer.example.com'],
                'other.example.com.' => ['kind' => 'MASTER', 'masters' => [], 'catalog' => 'elsewhere.example.com'],
                'loose.example.com.' => ['kind' => 'NATIVE', 'masters' => [], 'catalog' => ''],
            ]);
        $this->mockClient->expects($this->never())->method('getZone');

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')->willReturnOnConsecutiveCalls(
            ['id' => 4, 'domain_id' => 4, 'zone_name' => 'member.example.com'],
            false
        );
        $this->mockDb->method('query')->willReturn($stmt);

        $members = $this->provider->getCatalogMembers('producer.example.com');

        $this->assertSame([['id' => 4, 'name' => 'member.example.com', 'kind' => 'MASTER']], $members);
    }

    public function testGetCatalogMembersReadsEachZoneWhenTheListOmitsCatalog(): void
    {
        // PowerDNS 4.7 and 4.8 leave catalog empty in the zone list
        $this->mockClient->method('getAllZoneKinds')->willReturn([
            'member.example.com.' => ['kind' => 'MASTER', 'masters' => [], 'catalog' => ''],
            'loose.example.com.' => ['kind' => 'NATIVE', 'masters' => [], 'catalog' => ''],
            'producer.example.com.' => ['kind' => 'PRODUCER', 'masters' => [], 'catalog' => ''],
        ]);
        $this->mockClient->method('zoneListOmitsCatalog')->willReturn(true);
        $this->mockClient->expects($this->exactly(2))
            ->method('getZoneCatalogName')
            ->willReturnCallback(fn(string $name): string => $name === 'member.example.com.' ? 'producer.example.com' : '');

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')->willReturnOnConsecutiveCalls(
            ['id' => 4, 'domain_id' => 4, 'zone_name' => 'member.example.com'],
            false
        );
        $this->mockDb->method('query')->willReturn($stmt);

        $members = $this->provider->getCatalogMembers('producer.example.com');

        $this->assertSame([['id' => 4, 'name' => 'member.example.com', 'kind' => 'MASTER']], $members);
    }

    public function testGetZonesByKindReadsNoZoneWhenLookingUpProducers(): void
    {
        // The zone edit page looks up producers on every render; it never needs a catalog
        $this->mockClient->method('getAllZoneKinds')->willReturn([
            'member.example.com.' => ['kind' => 'MASTER', 'masters' => [], 'catalog' => ''],
            'producer.example.com.' => ['kind' => 'PRODUCER', 'masters' => [], 'catalog' => ''],
        ]);
        $this->mockClient->expects($this->never())->method('zoneListOmitsCatalog');
        $this->mockClient->expects($this->never())->method('getZoneCatalogName');

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')->willReturnOnConsecutiveCalls(
            ['id' => 7, 'domain_id' => 7, 'zone_name' => 'producer.example.com'],
            false
        );
        $this->mockDb->method('query')->willReturn($stmt);

        $producers = $this->provider->getZonesByKind('PRODUCER');

        $this->assertSame([['id' => 7, 'name' => 'producer.example.com', 'catalog' => '']], $producers);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function cachedMasterOnTypeChangeProvider(): array
    {
        return [
            'leaving SLAVE for MASTER clears it' => ['MASTER', true],
            'NATIVE clears it' => ['NATIVE', true],
            'staying SLAVE keeps it' => ['SLAVE', false],
            'CONSUMER keeps it' => ['CONSUMER', false],
        ];
    }

    /**
     * The cache must not keep reporting a master PowerDNS was told to drop.
     */
    #[DataProvider('cachedMasterOnTypeChangeProvider')]
    public function testUpdateZoneTypeClearsTheCachedMasterOnlyWhenPowerDnsDropsIt(string $type, bool $clears): void
    {
        $this->mockClient->method('getZone')->willReturn(['kind' => 'Native']);
        $updateSql = null;
        $update = $this->createMock(PDOStatement::class);
        $this->mockDb->method('prepare')->willReturnCallback(
            function (string $sql) use (&$updateSql, $update) {
                if (str_starts_with($sql, 'UPDATE zones')) {
                    $updateSql = $sql;
                    return $update;
                }
                return $this->stubCanonicalRowLookup(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'SLAVE']);
            }
        );
        $this->mockClient->method('updateZoneProperties')->willReturn(true);

        $this->assertTrue($this->provider->updateZoneType(1, $type));
        $this->assertNotNull($updateSql);
        $this->assertSame($clears, str_contains($updateSql, "zone_master = ''"), $updateSql);
    }

    public function testUpdateZoneTypeReturnsFalseWhenZoneNotFound(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(false);
        $stmt->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->updateZoneType(999, 'MASTER');

        $this->assertFalse($result);
    }

    public function testUpdateZoneMasterCallsApiWithMasterIp(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'slave.example.com', 'zone_type' => 'SLAVE']);
        $stmt->method('bindValue');

        $stmtUpdate = $this->createMock(PDOStatement::class);
        $stmtUpdate->method('bindValue');
        $stmtUpdate->method('execute');

        $this->mockDb->method('prepare')->willReturnOnConsecutiveCalls($stmt, $stmtUpdate);

        $this->mockClient->expects($this->once())
            ->method('updateZoneProperties')
            ->with('slave.example.com.', ['masters' => ['192.168.1.100']])
            ->willReturn(true);

        $result = $this->provider->updateZoneMaster(1, '192.168.1.100');

        $this->assertTrue($result);
    }

    public function testUpdateZoneMasterSplitsCommaSeparatedMasters(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'slave.example.com', 'zone_type' => 'SLAVE']);
        $stmt->method('bindValue');

        $stmtUpdate = $this->createMock(PDOStatement::class);
        $stmtUpdate->method('bindValue');
        $stmtUpdate->method('execute');

        $this->mockDb->method('prepare')->willReturnOnConsecutiveCalls($stmt, $stmtUpdate);

        $this->mockClient->expects($this->once())
            ->method('updateZoneProperties')
            ->with('slave.example.com.', ['masters' => ['192.0.2.1', '2001:db8::1']])
            ->willReturn(true);

        $this->assertTrue($this->provider->updateZoneMaster(1, '192.0.2.1, 2001:db8::1'));
    }

    public function testUpdateZoneMasterCachesAgainstTheCanonicalRowNotThePassedId(): void
    {
        // API mode hands out domain_id, so the passed 10 must resolve to zones.id 1
        // before the cache write - otherwise it lands on an unrelated zone's row.
        $boundIds = [];
        $this->mockDb->method('prepare')->willReturnOnConsecutiveCalls(
            $this->stubCanonicalRowLookup(['id' => 1, 'zone_name' => 'slave.example.com', 'zone_type' => 'SLAVE']),
            $this->captureBoundIds($boundIds)
        );

        $this->mockClient->method('updateZoneProperties')->willReturn(true);

        $this->assertTrue($this->provider->updateZoneMaster(10, '192.0.2.1'));
        $this->assertSame([1], $boundIds);
    }

    public function testUpdateZoneTypeCachesAgainstTheCanonicalRowNotThePassedId(): void
    {
        $this->mockClient->method('getZone')->willReturn(['kind' => 'Native']);
        $boundIds = [];
        $this->mockDb->method('prepare')->willReturnOnConsecutiveCalls(
            $this->stubCanonicalRowLookup(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']),
            $this->captureBoundIds($boundIds)
        );

        $this->mockClient->method('updateZoneProperties')->willReturn(true);

        $this->assertTrue($this->provider->updateZoneType(10, 'NATIVE'));
        $this->assertSame([1], $boundIds);
    }

    public function testGetZoneByIdSurvivesAMastersFieldThatIsNotAnArray(): void
    {
        // The raw zone read is not shape-normalized the way getAllZoneKinds is, so a
        // proxy flattening masters to a scalar used to be a TypeError inside implode().
        $this->mockClient->expects($this->once())->method('getZone')
            ->with('slave.example.com.', false)
            ->willReturn(['kind' => 'SLAVE', 'masters' => '192.0.2.1']);

        $this->mockDb->method('prepare')->willReturn(
            $this->stubCanonicalRowLookup(['id' => 1, 'zone_name' => 'slave.example.com', 'zone_type' => 'SLAVE'])
        );

        $result = $this->provider->getZoneById(1);

        $this->assertSame(1, $result['id']);
        $this->assertSame('slave.example.com', $result['name']);
        $this->assertSame('SLAVE', $result['type']);
        $this->assertSame('', $result['master']);
    }

    private function stubCanonicalRowLookup(array $row): PDOStatement
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('bindValue');
        $stmt->method('fetch')->willReturn($row);

        return $stmt;
    }

    /**
     * @param list<mixed> $boundIds filled with every value bound to :id
     */
    private function captureBoundIds(array &$boundIds): PDOStatement
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('bindValue')->willReturnCallback(
            function (string|int $param, mixed $value) use (&$boundIds): bool {
                if ($param === ':id') {
                    $boundIds[] = $value;
                }
                return true;
            }
        );

        return $stmt;
    }

    // ---------------------------------------------------------------
    // Record operations
    // ---------------------------------------------------------------

    public function testAddRecordBuildsReplaceRRset(): void
    {
        // Mock getZoneNameByLocalId
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        // Pin all three arguments here: the filter only matches when the names
        // carry a trailing dot, and a silent mismatch returns zero rrsets.
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.', 'www.example.com.', 'A')
            ->willReturn(['rrsets' => []]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [
                [
                    'name' => 'www.example.com.',
                    'type' => 'A',
                    'ttl' => 3600,
                    'changetype' => 'REPLACE',
                    'records' => [
                        ['content' => '192.168.1.1', 'disabled' => false],
                    ],
                ],
            ])
            ->willReturn(true);

        $result = $this->provider->addRecord(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0);

        $this->assertTrue($result);
    }

    public function testViewVariantKeepsItsZoneIdAndAddsRecordsUnderItsApex(): void
    {
        $this->stubZoneNameLookup('example.com..internal');

        // The variant id goes to the API as stored (the client drops a trailing dot);
        // the record itself lives under the apex name, not under the variant id.
        $this->mockClient->method('getZoneRrset')
            ->with('example.com..internal.', 'www.example.com.', 'A')
            ->willReturn(['rrsets' => []]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com..internal.', $this->callback(fn(array $rrsets): bool => $rrsets[0]['name'] === 'www.example.com.'))
            ->willReturn(true);

        $this->assertTrue($this->provider->addRecord(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0));
    }

    public function testViewVariantSoaIsLookedUpAtTheApex(): void
    {
        $this->stubZoneNameLookup('example.com..internal');

        $this->mockClient->expects($this->once())
            ->method('getZoneRrset')
            ->with('example.com..internal.', 'example.com.', 'SOA')
            ->willReturn(['rrsets' => [$this->rrset('example.com.', 'SOA', [['content' => 'ns1.example.com. hostmaster.example.com. 1 10800 3600 604800 3600']])]]);

        $this->assertSame('ns1.example.com hostmaster.example.com 1 10800 3600 604800 3600', $this->provider->getSOARecord(1));
    }

    public function testGetZoneSoaHealthOfAViewVariantFindsTheApexSoa(): void
    {
        $this->mockClient->expects($this->once())
            ->method('getZoneRrset')
            ->with('example.com..internal.', 'example.com.', 'SOA')
            ->willReturn(['kind' => 'Native', 'rrsets' => [
                $this->rrset('example.com.', 'SOA', [['content' => 'ns1.example.com. hostmaster.example.com. 1 10800 3600 604800 3600', 'disabled' => false]]),
            ]]);

        $this->assertSame(
            ['is_disabled' => false, 'is_missing_soa' => false],
            $this->provider->getZoneSoaHealth('example.com..internal', 'MASTER')
        );
    }

    public function testReplaceSoaContentOfAViewVariantWritesTheApexRrsetToTheVariantZone(): void
    {
        $this->stubZoneNameLookup('example.com..internal');

        $this->mockClient->method('getZoneRrset')
            ->with('example.com..internal.', 'example.com.', 'SOA')
            ->willReturn(['rrsets' => []]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com..internal.', $this->callback(fn(array $rrsets): bool => $rrsets[0]['name'] === 'example.com.' && $rrsets[0]['type'] === 'SOA'))
            ->willReturn(true);

        $this->assertTrue($this->provider->replaceSoaContent(1, 'ns1.example.com hostmaster.example.com 2 10800 3600 604800 3600'));
    }

    public function testAddRecordAppendsToExistingRRset(): void
    {
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        // Mock getRRsetFromApi - one existing A record
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn([
                'rrsets' => [
                    [
                        'name' => 'www.example.com.',
                        'type' => 'A',
                        'records' => [
                            ['content' => '192.168.1.1', 'disabled' => false],
                        ],
                    ],
                ],
            ]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [
                [
                    'name' => 'www.example.com.',
                    'type' => 'A',
                    'ttl' => 3600,
                    'changetype' => 'REPLACE',
                    'records' => [
                        ['content' => '192.168.1.1', 'disabled' => false],
                        ['content' => '192.168.1.2', 'disabled' => false],
                    ],
                ],
            ])
            ->willReturn(true);

        $result = $this->provider->addRecord(1, 'www.example.com', 'A', '192.168.1.2', 3600, 0);

        $this->assertTrue($result);
    }

    public function testAddMxRecordPrependsPriority(): void
    {
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(['rrsets' => []]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [
                [
                    'name' => 'example.com.',
                    'type' => 'MX',
                    'ttl' => 3600,
                    'changetype' => 'REPLACE',
                    'records' => [
                        ['content' => '10 mail.example.com.', 'disabled' => false],
                    ],
                ],
            ])
            ->willReturn(true);

        $result = $this->provider->addRecord(1, 'example.com', 'MX', 'mail.example.com.', 3600, 10);

        $this->assertTrue($result);
    }

    public function testAddKxRecordWritesThePreferenceInFrontOfTheExchanger(): void
    {
        // PowerDNS reads the KX preference from the content, so a caller that still
        // sends it as prio gets it written in front of the exchanger.
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(['rrsets' => []]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [
                [
                    'name' => 'example.com.',
                    'type' => 'KX',
                    'ttl' => 3600,
                    'changetype' => 'REPLACE',
                    'records' => [
                        ['content' => '20 kx.example.com.', 'disabled' => false],
                    ],
                ],
            ])
            ->willReturn(true);

        $this->assertTrue($this->provider->addRecord(1, 'example.com', 'KX', 'kx.example.com.', 3600, 20));
    }

    public function testAddKxRecordInTheValidatedFormIsNotPrefixedTwice(): void
    {
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);
        $this->mockClient->method('getZoneRrset')->willReturn(['rrsets' => []]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [[
                'name' => 'example.com.',
                'type' => 'KX',
                'ttl' => 3600,
                'changetype' => 'REPLACE',
                'records' => [['content' => '20 kx.example.com.', 'disabled' => false]],
            ]])
            ->willReturn(true);

        $this->assertTrue($this->provider->addRecord(1, 'example.com', 'KX', '20 kx.example.com', 3600, 0));
    }

    public function testAnIdMadeWhileTheKxPreferenceSatInPrioStillFindsAPreferenceZero(): void
    {
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('fetchColumn')->willReturn(1);
        $this->mockDb->method('prepare')->willReturn($stmtZone);
        $this->mockClient->method('getZoneRrset')->willReturn(['rrsets' => [[
            'name' => 'example.com.', 'type' => 'KX', 'ttl' => 3600,
            'records' => [['content' => '0 kx.example.com.', 'disabled' => false]],
        ]]]);

        $oldId = \Poweradmin\Domain\ValueObject\RecordIdentifier::encode('example.com', 'example.com', 'KX', 'kx.example.com', 0);

        $this->assertNotNull($this->provider->getRecordById($oldId));
    }

    public function testAddMxRecordWithZeroPriority(): void
    {
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(['rrsets' => []]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [
                [
                    'name' => 'example.com.',
                    'type' => 'MX',
                    'ttl' => 3600,
                    'changetype' => 'REPLACE',
                    'records' => [
                        ['content' => '0 mail.example.com.', 'disabled' => false],
                    ],
                ],
            ])
            ->willReturn(true);

        $result = $this->provider->addRecord(1, 'example.com', 'MX', 'mail.example.com.', 3600, 0);

        $this->assertTrue($result);
    }

    public function testAddSrvRecordPrependsPriority(): void
    {
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(['rrsets' => []]);

        // SRV content in Poweradmin is "weight port target", prio is separate
        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [
                [
                    'name' => '_sip._tcp.example.com.',
                    'type' => 'SRV',
                    'ttl' => 3600,
                    'changetype' => 'REPLACE',
                    'records' => [
                        ['content' => '10 0 5060 sip.example.com.', 'disabled' => false],
                    ],
                ],
            ])
            ->willReturn(true);

        $result = $this->provider->addRecord(1, '_sip._tcp.example.com', 'SRV', '0 5060 sip.example.com.', 3600, 10);

        $this->assertTrue($result);
    }

    public function testAddRecordAbortsWhenApiFetchFails(): void
    {
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        // getZone returns null (API failure)
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(null);

        // patchZoneRRsets should never be called
        $this->mockClient->expects($this->never())
            ->method('patchZoneRRsets');

        $result = $this->provider->addRecord(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0);

        $this->assertFalse($result);
    }

    public function testAddRecordReturnsFalseWhenZoneNotFound(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(false);
        $stmt->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->addRecord(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0);

        $this->assertFalse($result);
    }

    public function testDeleteRecordRemovesLastRecordInRRset(): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        // Mock getZoneIdByName for internal lookups
        $stmtZoneId = $this->createMock(PDOStatement::class);
        $stmtZoneId->method('execute');
        $stmtZoneId->method('fetchColumn')->willReturn(1);
        $this->mockDb->method('prepare')->willReturn($stmtZoneId);

        // Mock getRRsetFromApi - only this one record
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn([
                'rrsets' => [
                    [
                        'name' => 'www.example.com.',
                        'type' => 'A',
                        'ttl' => 3600,
                        'records' => [
                            ['content' => '192.168.1.1', 'disabled' => false],
                        ],
                    ],
                ],
            ]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [
                [
                    'name' => 'www.example.com.',
                    'type' => 'A',
                    'changetype' => 'DELETE',
                ],
            ])
            ->willReturn(true);

        $result = $this->provider->deleteRecord($encodedId);

        $this->assertTrue($result);
    }

    private function stubSingleRecordRRset(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetchColumn')->willReturn(1);
        $this->mockDb->method('prepare')->willReturn($stmt);

        $this->mockClient->method('getZoneRrset')->willReturn([
            'rrsets' => [[
                'name' => 'www.example.com.',
                'type' => 'A',
                'ttl' => 3600,
                'records' => [['content' => '192.168.1.1', 'disabled' => false]],
            ]],
        ]);
    }

    public function testRejectedDeleteReportsPowerDnsReason(): void
    {
        $this->stubSingleRecordRRset();
        $this->mockClient->method('patchZoneRRsets')->willReturn(false);
        $this->mockClient->method('getLastWriteRejection')->willReturn('Zone is read-only');

        $result = $this->provider->deleteRecord(RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0));

        $this->assertFalse($result);
        $this->assertSame('Zone is read-only', $this->provider->lastWriteRejection());
    }

    public function testSuccessfulDeleteClearsAStaleRejection(): void
    {
        $this->stubSingleRecordRRset();
        $this->mockClient->method('patchZoneRRsets')->willReturnOnConsecutiveCalls(false, true);
        $this->mockClient->method('getLastWriteRejection')->willReturn('Not in expected format');
        $id = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        $this->assertFalse($this->provider->deleteRecord($id));
        $this->assertSame('Not in expected format', $this->provider->lastWriteRejection());

        $this->assertTrue($this->provider->deleteRecord($id));
        $this->assertNull($this->provider->lastWriteRejection());
    }

    public function testDeleteFailingBeforeThePatchDropsAStaleRejection(): void
    {
        $this->stubSingleRecordRRset();
        $this->mockClient->method('patchZoneRRsets')->willReturn(false);
        $this->mockClient->method('getLastWriteRejection')->willReturn('old reason');
        $this->provider->deleteRecord(RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0));

        $this->assertFalse($this->provider->deleteRecord('not-an-encoded-id!'));
        $this->assertNull($this->provider->lastWriteRejection());
    }

    public function testWriteRejectionStatusIsClearedByASuccessfulWriteAndAnEarlyFailure(): void
    {
        $this->stubSingleRecordRRset();
        $this->mockClient->method('patchZoneRRsets')->willReturnOnConsecutiveCalls(false, true);
        $this->mockClient->method('getLastWriteRejection')->willReturn('Not in expected format');
        $this->mockClient->method('getLastWriteRejectionStatus')->willReturn(422);
        $id = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        $this->assertFalse($this->provider->deleteRecord($id));
        $this->assertSame(422, $this->provider->lastWriteRejectionStatus());

        $this->assertTrue($this->provider->deleteRecord($id));
        $this->assertNull($this->provider->lastWriteRejectionStatus());

        $this->assertFalse($this->provider->deleteRecord('not-an-encoded-id!'));
        $this->assertNull($this->provider->lastWriteRejectionStatus());
    }

    public function testDeleteRecordReplacesRRsetWithRemainingRecords(): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        $stmtZoneId = $this->createMock(PDOStatement::class);
        $stmtZoneId->method('execute');
        $stmtZoneId->method('fetchColumn')->willReturn(1);
        $this->mockDb->method('prepare')->willReturn($stmtZoneId);

        // Mock getRRsetFromApi - two records in the RRset
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn([
                'rrsets' => [
                    [
                        'name' => 'www.example.com.',
                        'type' => 'A',
                        'ttl' => 3600,
                        'records' => [
                            ['content' => '192.168.1.1', 'disabled' => false],
                            ['content' => '192.168.1.2', 'disabled' => false],
                        ],
                    ],
                ],
            ]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [
                [
                    'name' => 'www.example.com.',
                    'type' => 'A',
                    'ttl' => 3600,
                    'changetype' => 'REPLACE',
                    'records' => [
                        ['content' => '192.168.1.2', 'disabled' => false],
                    ],
                ],
            ])
            ->willReturn(true);

        $result = $this->provider->deleteRecord($encodedId);

        $this->assertTrue($result);
    }

    public function testDeleteRecordReturnsFalseForNonEncodedId(): void
    {
        // Non-encoded integer ID should return false in API mode
        $result = $this->provider->deleteRecord(999);

        $this->assertFalse($result);
    }

    public function testDeleteRecordAbortsWhenApiFetchFails(): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(null);

        $this->mockClient->expects($this->never())
            ->method('patchZoneRRsets');

        $result = $this->provider->deleteRecord($encodedId);

        $this->assertFalse($result);
    }

    public function testEditRecordSameRRsetRebuilds(): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        // Mock getRRsetFromApi
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn([
                'rrsets' => [
                    [
                        'name' => 'www.example.com.',
                        'type' => 'A',
                        'ttl' => 3600,
                        'records' => [
                            ['content' => '192.168.1.1', 'disabled' => false],
                        ],
                    ],
                ],
            ]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [
                [
                    'name' => 'www.example.com.',
                    'type' => 'A',
                    'ttl' => 7200,
                    'changetype' => 'REPLACE',
                    'records' => [
                        ['content' => '10.0.0.1', 'disabled' => false],
                    ],
                ],
            ])
            ->willReturn(true);

        $result = $this->provider->editRecord($encodedId, 'www.example.com', 'A', '10.0.0.1', 7200, 0, 0);

        $this->assertTrue($result);
    }

    public function testEditRecordOfAMixedCaseRrsetSwapsTheRecordInPlace(): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'WWW.example.com', 'A', '192.0.2.1', 0);

        $this->mockClient->method('getZoneRrset')->willReturn(['rrsets' => [[
            'name' => 'WWW.example.com.',
            'type' => 'A',
            'ttl' => 3600,
            'records' => [
                ['content' => '192.0.2.1', 'disabled' => false],
                ['content' => '192.0.2.2', 'disabled' => false],
            ],
        ]]]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [[
                'name' => 'WWW.example.com.',
                'type' => 'A',
                'ttl' => 3600,
                'changetype' => 'REPLACE',
                'records' => [
                    ['content' => '192.0.2.9', 'disabled' => false],
                    ['content' => '192.0.2.2', 'disabled' => false],
                ],
            ]])
            ->willReturn(true);

        $this->assertTrue($this->provider->editRecord($encodedId, 'www.example.com', 'A', '192.0.2.9', 3600, 0, 0));
    }

    public function testEditRecordRenamedOntoAMixedCaseRrsetJoinsIt(): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'foo.example.com', 'A', '192.0.2.5', 0);

        $this->mockClient->method('getZoneRrset')->willReturnCallback(
            fn(string $zone, string $name): array => ['rrsets' => [$name === 'foo.example.com.'
                ? ['name' => 'foo.example.com.', 'type' => 'A', 'ttl' => 3600, 'records' => [['content' => '192.0.2.5', 'disabled' => false]]]
                : ['name' => 'WWW2.example.com.', 'type' => 'A', 'ttl' => 3600, 'records' => [['content' => '192.0.2.1', 'disabled' => false]]]]]
        );

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [
                ['name' => 'foo.example.com.', 'type' => 'A', 'changetype' => 'DELETE'],
                [
                    'name' => 'WWW2.example.com.',
                    'type' => 'A',
                    'ttl' => 3600,
                    'changetype' => 'REPLACE',
                    'records' => [
                        ['content' => '192.0.2.1', 'disabled' => false],
                        ['content' => '192.0.2.5', 'disabled' => false],
                    ],
                ],
            ])
            ->willReturn(true);

        $this->assertTrue($this->provider->editRecord($encodedId, 'www2.example.com', 'A', '192.0.2.5', 3600, 0, 0));
    }

    public function testEditRecordReturnsFalseForNonEncodedId(): void
    {
        $result = $this->provider->editRecord(5, 'www.example.com', 'A', '10.0.0.1', 7200, 0, 0);

        $this->assertFalse($result);
    }

    public function testEditRecordAbortsWhenApiFetchFails(): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(null);

        $this->mockClient->expects($this->never())
            ->method('patchZoneRRsets');

        $result = $this->provider->editRecord($encodedId, 'www.example.com', 'A', '10.0.0.1', 7200, 0, 0);

        $this->assertFalse($result);
    }

    public function testEditRecordNameChangeMovesAcrossRRsets(): void
    {
        // Old record at www.example.com A, moving to web.example.com A
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        // getZone returns both old and new RRsets
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn([
                'rrsets' => [
                    [
                        'name' => 'www.example.com.',
                        'type' => 'A',
                        'ttl' => 3600,
                        'records' => [
                            ['content' => '192.168.1.1', 'disabled' => false],
                        ],
                    ],
                    // No existing web.example.com RRset
                ],
            ]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [
                // Delete old RRset (was the only record)
                [
                    'name' => 'www.example.com.',
                    'type' => 'A',
                    'changetype' => 'DELETE',
                ],
                // Create new RRset
                [
                    'name' => 'web.example.com.',
                    'type' => 'A',
                    'ttl' => 3600,
                    'changetype' => 'REPLACE',
                    'records' => [
                        ['content' => '192.168.1.1', 'disabled' => false],
                    ],
                ],
            ])
            ->willReturn(true);

        $result = $this->provider->editRecord($encodedId, 'web.example.com', 'A', '192.168.1.1', 3600, 0, 0);

        $this->assertTrue($result);
    }

    public function testEditRecordFailsWhenOldRecordNotFoundInApi(): void
    {
        // The encoded ID references a record, but API RRset doesn't contain it (stale state)
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        // API returns an RRset with a different record (old record not present)
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn([
                'rrsets' => [
                    [
                        'name' => 'www.example.com.',
                        'type' => 'A',
                        'ttl' => 3600,
                        'records' => [
                            ['content' => '10.0.0.99', 'disabled' => false],
                        ],
                    ],
                ],
            ]);

        // Should NOT call patchZoneRRsets since the old record wasn't found
        $this->mockClient->expects($this->never())
            ->method('patchZoneRRsets');

        $result = $this->provider->editRecord($encodedId, 'www.example.com', 'A', '10.0.0.1', 7200, 0, 0);

        $this->assertFalse($result, 'editRecord should return false when encoded record content is not found in RRset');
    }

    /**
     * A rename moves the record between RRsets. If the encoded record is absent from the
     * old RRset the remainder is empty, which previously emitted a DELETE for the whole
     * old name/type RRset instead of failing.
     */
    #[DataProvider('staleRenameRRsetProvider')]
    public function testEditRecordRenameFailsWhenEncodedRecordIsAbsent(array $rrsets): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(['rrsets' => $rrsets]);

        $this->mockClient->expects($this->never())
            ->method('patchZoneRRsets');

        $result = $this->provider->editRecord($encodedId, 'web.example.com', 'A', '10.0.0.1', 3600, 0, 0);

        $this->assertFalse($result);
    }

    public static function staleRenameRRsetProvider(): array
    {
        return [
            'old RRset holds different content' => [[
                [
                    'name' => 'www.example.com.',
                    'type' => 'A',
                    'ttl' => 3600,
                    'records' => [['content' => '10.0.0.99', 'disabled' => false]],
                ],
            ]],
            'old RRset absent entirely' => [[]],
        ];
    }

    public function testEditRecordWithDisabledFlag(): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn([
                'rrsets' => [
                    [
                        'name' => 'www.example.com.',
                        'type' => 'A',
                        'ttl' => 3600,
                        'records' => [
                            ['content' => '192.168.1.1', 'disabled' => false],
                        ],
                    ],
                ],
            ]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [
                [
                    'name' => 'www.example.com.',
                    'type' => 'A',
                    'ttl' => 3600,
                    'changetype' => 'REPLACE',
                    'records' => [
                        ['content' => '192.168.1.1', 'disabled' => true],
                    ],
                ],
            ])
            ->willReturn(true);

        // Edit with disabled=1, same content
        $result = $this->provider->editRecord($encodedId, 'www.example.com', 'A', '192.168.1.1', 3600, 0, 1);

        $this->assertTrue($result);
    }

    public function testEditRecordNameChangeWithNewRRsetApiFetchFailure(): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);

        $callCount = 0;
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturnCallback(function () use (&$callCount) {
                $callCount++;
                if ($callCount === 1) {
                    // First call (old RRset) succeeds
                    return [
                        'rrsets' => [
                            [
                                'name' => 'www.example.com.',
                                'type' => 'A',
                                'ttl' => 3600,
                                'records' => [
                                    ['content' => '192.168.1.1', 'disabled' => false],
                                ],
                            ],
                        ],
                    ];
                }
                // Second call (new RRset) fails
                return null;
            });

        $this->mockClient->expects($this->never())
            ->method('patchZoneRRsets');

        // Name change: www -> web, second getZone fails
        $result = $this->provider->editRecord($encodedId, 'web.example.com', 'A', '192.168.1.1', 3600, 0, 0);

        $this->assertFalse($result);
    }

    // Issue #1556: the comment rides along in the record PATCH so PowerDNS bumps
    // the SOA serial once under SOA-EDIT-API instead of once per PATCH.
    public function testEditRecordWritesCommentInTheSamePatch(): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(['rrsets' => [$this->rrset('www.example.com.', 'A', [['content' => '192.168.1.1', 'disabled' => false]])]]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', $this->callback(function (array $rrsets): bool {
                $this->assertCount(1, $rrsets);
                $this->assertSame([['content' => '192.168.1.1', 'disabled' => false]], $rrsets[0]['records']);
                $this->assertCount(1, $rrsets[0]['comments']);
                $this->assertSame('mail server', $rrsets[0]['comments'][0]['content']);
                $this->assertSame('admin', $rrsets[0]['comments'][0]['account']);
                $this->assertIsInt($rrsets[0]['comments'][0]['modified_at']);
                return true;
            }))
            ->willReturn(true);

        $result = $this->provider->editRecord($encodedId, 'www.example.com', 'A', '192.168.1.1', 3600, 0, 0, [
            'content' => 'mail server',
            'account' => 'admin',
        ]);

        $this->assertTrue($result);
    }

    public function testEditRecordWithEmptyCommentClearsRRsetComments(): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);
        $stored = $this->rrset('www.example.com.', 'A', [['content' => '192.168.1.1', 'disabled' => false]]);
        $stored['comments'] = [['content' => 'old note', 'account' => 'admin', 'modified_at' => 1]];
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(['rrsets' => [$stored]]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', $this->callback(function (array $rrsets): bool {
                $this->assertSame([], $rrsets[0]['comments']);
                return true;
            }))
            ->willReturn(true);

        $this->assertTrue($this->provider->editRecord($encodedId, 'www.example.com', 'A', '192.168.1.1', 3600, 0, 0, [
            'content' => '',
            'account' => 'admin',
        ]));
    }

    // Any comments key makes PowerDNS edit comments, which a backend without comment
    // support refuses, so an empty comment with nothing stored to clear sends no key
    public function testEditRecordWithEmptyCommentAndNoStoredCommentSendsNoCommentsKey(): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(['rrsets' => [$this->rrset('www.example.com.', 'A', [['content' => '192.168.1.1', 'disabled' => false]])]]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', $this->callback(function (array $rrsets): bool {
                $this->assertArrayNotHasKey('comments', $rrsets[0]);
                return true;
            }))
            ->willReturn(true);

        $this->assertTrue($this->provider->editRecord($encodedId, 'www.example.com', 'A', '10.0.0.1', 3600, 0, 0, [
            'content' => '',
            'account' => 'admin',
        ]));
    }

    public function testEditRecordWithoutCommentLeavesRRsetCommentsAlone(): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(['rrsets' => [$this->rrset('www.example.com.', 'A', [['content' => '192.168.1.1', 'disabled' => false]])]]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', $this->callback(function (array $rrsets): bool {
                $this->assertArrayNotHasKey('comments', $rrsets[0]);
                return true;
            }))
            ->willReturn(true);

        $this->assertTrue($this->provider->editRecord($encodedId, 'www.example.com', 'A', '10.0.0.1', 3600, 0, 0));
    }

    public function testEditRecordNameChangeAttachesCommentToNewRRsetOnly(): void
    {
        $encodedId = RecordIdentifier::encode('example.com', 'www.example.com', 'A', '192.168.1.1', 0);
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturnCallback(function (string $zone, string $name) {
                if ($name === 'www.example.com.') {
                    return ['rrsets' => [$this->rrset('www.example.com.', 'A', [['content' => '192.168.1.1', 'disabled' => false]])]];
                }
                return ['rrsets' => []];
            });

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', $this->callback(function (array $rrsets): bool {
                $this->assertCount(2, $rrsets);
                $this->assertSame('DELETE', $rrsets[0]['changetype']);
                $this->assertArrayNotHasKey('comments', $rrsets[0]);
                $this->assertSame('web.example.com.', $rrsets[1]['name']);
                $this->assertSame('moved', $rrsets[1]['comments'][0]['content']);
                return true;
            }))
            ->willReturn(true);

        $this->assertTrue($this->provider->editRecord($encodedId, 'web.example.com', 'A', '192.168.1.1', 3600, 0, 0, [
            'content' => 'moved',
            'account' => 'admin',
        ]));
    }

    private function rrset(string $name, string $type, array $records, int $ttl = 3600): array
    {
        return ['name' => $name, 'type' => $type, 'ttl' => $ttl, 'records' => $records];
    }

    // ---------------------------------------------------------------
    // addRecordGetId operations
    // ---------------------------------------------------------------

    public function testAddRecordGetIdReturnsEncodedIdOnSuccess(): void
    {
        // Mock getZoneNameByLocalId
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(['rrsets' => []]);

        $this->mockClient->method('patchZoneRRsets')->willReturn(true);

        $result = $this->provider->addRecordGetId(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0);

        // Should return an encoded string, not an integer
        $this->assertIsString($result);
        $this->assertTrue(RecordIdentifier::isEncoded($result));

        // Decode and verify the contents
        $decoded = RecordIdentifier::decode($result);
        $this->assertEquals('example.com', $decoded['zone_name']);
        $this->assertEquals('www.example.com', $decoded['name']);
        $this->assertEquals('A', $decoded['type']);
        $this->assertEquals('192.168.1.1', $decoded['content']);
        $this->assertEquals(0, $decoded['prio']);
    }

    // A MySQL backend matches the rrset filter case-insensitively and returns the stored case
    public function testAddRecordKeepsSiblingsOfAMixedCaseRrset(): void
    {
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        $this->mockClient->method('getZoneRrset')->willReturn(['rrsets' => [[
            'name' => 'WWW.example.com.',
            'type' => 'A',
            'ttl' => 3600,
            'records' => [
                ['content' => '192.0.2.1', 'disabled' => false],
                ['content' => '192.0.2.2', 'disabled' => false],
            ],
        ]]]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', $this->callback(function (array $rrsets): bool {
                $contents = array_column($rrsets[0]['records'], 'content');
                return $rrsets[0]['name'] === 'WWW.example.com.'
                    && $contents === ['192.0.2.1', '192.0.2.2', '192.0.2.3'];
            }))
            ->willReturn(true);

        $id = $this->provider->addRecordGetId(1, 'www.example.com', 'A', '192.0.2.3', 3600, 0);
        $this->assertNotNull($id);
        // PowerDNS rewrites the RRset in lowercase, which is the spelling the listing then encodes
        $this->assertSame('www.example.com', RecordIdentifier::decode($id)['name']);
    }

    public function testAddRecordGetIdReturnsNullWhenAddRecordFails(): void
    {
        // Mock getZoneNameByLocalId
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        // API fetch fails -> addRecord returns false
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(null);

        $result = $this->provider->addRecordGetId(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0);

        $this->assertNull($result);
    }

    // ---------------------------------------------------------------
    // createRecordAtomic
    // ---------------------------------------------------------------

    // Issue #1556: a new record's comment rides along in the same PATCH
    public function testAddRecordGetIdWritesCommentInTheSamePatch(): void
    {
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(['rrsets' => [$this->rrset('www.example.com.', 'A', [['content' => '10.0.0.1', 'disabled' => false]])]]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', $this->callback(function (array $rrsets): bool {
                $this->assertCount(1, $rrsets);
                $this->assertSame([
                    ['content' => '10.0.0.1', 'disabled' => false],
                    ['content' => '192.168.1.1', 'disabled' => false],
                ], $rrsets[0]['records']);
                $this->assertSame('new host', $rrsets[0]['comments'][0]['content']);
                $this->assertSame('admin', $rrsets[0]['comments'][0]['account']);
                return true;
            }))
            ->willReturn(true);

        $result = $this->provider->addRecordGetId(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0, [
            'content' => 'new host',
            'account' => 'admin',
        ]);

        $this->assertTrue(RecordIdentifier::isEncoded($result));
    }

    public function testAddRecordGetIdWithoutCommentLeavesRRsetCommentsAlone(): void
    {
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        $this->mockClient->method('getZoneRrset')->with('example.com.')->willReturn(['rrsets' => []]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', $this->callback(function (array $rrsets): bool {
                $this->assertArrayNotHasKey('comments', $rrsets[0]);
                return true;
            }))
            ->willReturn(true);

        $this->provider->addRecordGetId(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0);
    }

    public function testCreateRecordAtomicWritesCommentWithDisabledRecord(): void
    {
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        $this->mockClient->method('getZoneRrset')->with('example.com.')->willReturn(['rrsets' => []]);

        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', $this->callback(function (array $rrsets): bool {
                $this->assertSame([['content' => '192.168.1.1', 'disabled' => true]], $rrsets[0]['records']);
                $this->assertSame('parked', $rrsets[0]['comments'][0]['content']);
                return true;
            }))
            ->willReturn(true);

        $result = $this->provider->createRecordAtomic(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0, 1, [
            'content' => 'parked',
            'account' => 'admin',
        ]);

        $this->assertTrue(RecordIdentifier::isEncoded($result));
    }

    public function testCreateRecordAtomicReturnsEncodedIdOnSuccess(): void
    {
        // Mock getZoneNameByLocalId
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(['rrsets' => []]);

        $this->mockClient->method('patchZoneRRsets')->willReturn(true);

        $result = $this->provider->createRecordAtomic(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0, 0);

        $this->assertIsString($result);
        $this->assertTrue(RecordIdentifier::isEncoded($result));

        $decoded = RecordIdentifier::decode($result);
        $this->assertEquals('example.com', $decoded['zone_name']);
        $this->assertEquals('www.example.com', $decoded['name']);
        $this->assertEquals('A', $decoded['type']);
    }

    public function testCreateRecordAtomicReturnsNullWhenApiFails(): void
    {
        // Mock getZoneNameByLocalId
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        // API fetch fails
        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(null);

        $result = $this->provider->createRecordAtomic(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0);

        $this->assertNull($result);
    }

    public function testCreateRecordAtomicReturnsNullWhenPatchFails(): void
    {
        // Mock getZoneNameByLocalId
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(['rrsets' => []]);

        $this->mockClient->method('patchZoneRRsets')->willReturn(false);

        $result = $this->provider->createRecordAtomic(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0, 0);

        $this->assertNull($result);
    }

    public function testCreateRecordAtomicWithDisabledFlag(): void
    {
        // Mock getZoneNameByLocalId
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('execute');
        $stmtZone->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $stmtZone->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmtZone);

        $this->mockClient->method('getZoneRrset')
            ->with('example.com.')
            ->willReturn(['rrsets' => []]);

        // Should include disabled=true in the record
        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [
                [
                    'name' => 'www.example.com.',
                    'type' => 'A',
                    'ttl' => 3600,
                    'changetype' => 'REPLACE',
                    'records' => [
                        ['content' => '192.168.1.1', 'disabled' => true],
                    ],
                ],
            ])
            ->willReturn(true);

        $result = $this->provider->createRecordAtomic(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0, 1);

        $this->assertIsString($result);
        $this->assertTrue(RecordIdentifier::isEncoded($result));
    }

    // ---------------------------------------------------------------
    // Supermaster operations
    // ---------------------------------------------------------------

    public function testAddSupermasterDelegatesToAutoprimary(): void
    {
        $this->mockClient->expects($this->once())
            ->method('addAutoprimary')
            ->with('192.168.1.1', 'ns1.example.com', 'admin')
            ->willReturn(true);

        $result = $this->provider->addSupermaster('192.168.1.1', 'ns1.example.com', 'admin');

        $this->assertTrue($result);
    }

    public function testDeleteSupermasterDelegatesToAutoprimary(): void
    {
        $this->mockClient->expects($this->once())
            ->method('deleteAutoprimary')
            ->with('192.168.1.1', 'ns1.example.com')
            ->willReturn(true);

        $result = $this->provider->deleteSupermaster('192.168.1.1', 'ns1.example.com');

        $this->assertTrue($result);
    }

    public function testGetSupermastersTransformsApiResponse(): void
    {
        $this->mockClient->expects($this->once())
            ->method('getAutoprimaries')
            ->willReturn([
                ['ip' => '192.168.1.1', 'nameserver' => 'ns1.example.com', 'account' => 'admin'],
                ['ip' => '10.0.0.1', 'nameserver' => 'ns2.example.com', 'account' => 'user1'],
            ]);

        $result = $this->provider->getSupermasters();

        $this->assertCount(2, $result);
        $this->assertEquals('192.168.1.1', $result[0]['master_ip']);
        $this->assertEquals('ns1.example.com', $result[0]['ns_name']);
        $this->assertEquals('admin', $result[0]['account']);
    }

    public function testUpdateSupermasterAddsThenDeletesWhenDifferent(): void
    {
        // When IP or nameserver changes: add new first, then delete old
        $this->mockClient->expects($this->once())
            ->method('addAutoprimary')
            ->with('10.0.0.1', 'ns2.example.com', 'admin')
            ->willReturn(true);

        $this->mockClient->expects($this->once())
            ->method('deleteAutoprimary')
            ->with('192.168.1.1', 'ns1.example.com')
            ->willReturn(true);

        $result = $this->provider->updateSupermaster(
            '192.168.1.1',
            'ns1.example.com',
            '10.0.0.1',
            'ns2.example.com',
            'admin'
        );

        $this->assertTrue($result);
    }

    public function testUpdateSupermasterReturnsFalseIfAddFails(): void
    {
        // When add fails, delete should not be called
        $this->mockClient->expects($this->once())
            ->method('addAutoprimary')
            ->willReturn(false);

        $this->mockClient->expects($this->never())
            ->method('deleteAutoprimary');

        $result = $this->provider->updateSupermaster(
            '192.168.1.1',
            'ns1.example.com',
            '10.0.0.1',
            'ns2.example.com',
            'admin'
        );

        $this->assertFalse($result);
    }

    public function testUpdateSupermasterSameEntryDeletesThenAdds(): void
    {
        // When only account changes (same IP+NS): fetch old account, delete, re-add
        $this->mockClient->expects($this->once())
            ->method('getAutoprimaries')
            ->willReturn([
                ['ip' => '192.168.1.1', 'nameserver' => 'ns1.example.com', 'account' => 'oldaccount'],
            ]);

        $this->mockClient->expects($this->once())
            ->method('deleteAutoprimary')
            ->with('192.168.1.1', 'ns1.example.com')
            ->willReturn(true);

        $this->mockClient->expects($this->once())
            ->method('addAutoprimary')
            ->with('192.168.1.1', 'ns1.example.com', 'newaccount')
            ->willReturn(true);

        $result = $this->provider->updateSupermaster(
            '192.168.1.1',
            'ns1.example.com',
            '192.168.1.1',
            'ns1.example.com',
            'newaccount'
        );

        $this->assertTrue($result);
    }

    public function testUpdateSupermasterSameEntryRecoveryUsesOldAccount(): void
    {
        // When add fails after delete, recovery should restore original account
        $this->mockClient->expects($this->once())
            ->method('getAutoprimaries')
            ->willReturn([
                ['ip' => '192.168.1.1', 'nameserver' => 'ns1.example.com', 'account' => 'oldaccount'],
            ]);

        $this->mockClient->expects($this->once())
            ->method('deleteAutoprimary')
            ->with('192.168.1.1', 'ns1.example.com')
            ->willReturn(true);

        $this->mockClient->expects($this->exactly(2))
            ->method('addAutoprimary')
            ->willReturnCallback(function (string $ip, string $ns, string $account): bool {
                if ($account === 'newaccount') {
                    return false; // New account add fails
                }
                // Recovery call should use old account
                $this->assertEquals('oldaccount', $account);
                return true;
            });

        $result = $this->provider->updateSupermaster(
            '192.168.1.1',
            'ns1.example.com',
            '192.168.1.1',
            'ns1.example.com',
            'newaccount'
        );

        $this->assertFalse($result);
    }

    // ---------------------------------------------------------------
    // Zone records with encoded IDs
    // ---------------------------------------------------------------

    public function testGetZoneRecordsReturnsEncodedIds(): void
    {
        $this->mockClient->method('getZone')
            ->with('example.com.')
            ->willReturn([
                'rrsets' => [
                    [
                        'name' => 'www.example.com.',
                        'type' => 'A',
                        'ttl' => 3600,
                        'records' => [
                            ['content' => '192.168.1.1', 'disabled' => false],
                            ['content' => '192.168.1.2', 'disabled' => false],
                        ],
                    ],
                ],
            ]);

        $records = $this->provider->getZoneRecords(1, 'example.com');

        $this->assertCount(2, $records);

        // Each record should have an encoded string ID
        foreach ($records as $record) {
            $this->assertIsString($record['id']);
            $this->assertTrue(RecordIdentifier::isEncoded($record['id']));
            $this->assertEquals(1, $record['domain_id']);
            $this->assertEquals('www.example.com', $record['name']);
            $this->assertEquals('A', $record['type']);
        }

        $this->assertEquals('192.168.1.1', $records[0]['content']);
        $this->assertEquals('192.168.1.2', $records[1]['content']);

        // IDs should be different (different content)
        $this->assertNotEquals($records[0]['id'], $records[1]['id']);
    }

    public function testGetZoneRecordsExtractsMxPriority(): void
    {
        $this->mockClient->method('getZone')
            ->with('example.com.')
            ->willReturn([
                'rrsets' => [
                    [
                        'name' => 'example.com.',
                        'type' => 'MX',
                        'ttl' => 3600,
                        'records' => [
                            ['content' => '10 mail.example.com.', 'disabled' => false],
                        ],
                    ],
                ],
            ]);

        $records = $this->provider->getZoneRecords(1, 'example.com');

        $this->assertCount(1, $records);
        $this->assertEquals(10, $records[0]['prio']);
        // MX content should have trailing dot stripped
        $this->assertEquals('mail.example.com', $records[0]['content']);
    }

    public function testGetZoneRecordsKeepsTheKxPreferenceInTheContent(): void
    {
        // KX carries its preference in the content, as the validator stores it, so the
        // read side encodes the same record id the write side did.
        $this->mockClient->method('getZone')
            ->with('example.com.')
            ->willReturn([
                'rrsets' => [
                    [
                        'name' => 'example.com.',
                        'type' => 'KX',
                        'ttl' => 3600,
                        'records' => [
                            ['content' => '20 kx.example.com.', 'disabled' => false],
                        ],
                    ],
                ],
            ]);

        $records = $this->provider->getZoneRecords(1, 'example.com');

        $this->assertCount(1, $records);
        $this->assertEquals(0, $records[0]['prio']);
        $this->assertEquals('20 kx.example.com', $records[0]['content']);
    }

    // ---------------------------------------------------------------
    // searchDnsData uses local zones table
    // ---------------------------------------------------------------

    public function testSearchDnsDataUsesLocalZonesTable(): void
    {
        $this->mockClient->method('searchData')
            ->willReturn([
                [
                    'object_type' => 'zone',
                    'name' => 'example.com.',
                    'kind' => 'NATIVE',
                ],
                [
                    'object_type' => 'record',
                    'name' => 'www.example.com.',
                    'type' => 'A',
                    'content' => '192.168.1.1',
                    'ttl' => 3600,
                    'zone' => 'example.com.',
                    'disabled' => false,
                ],
            ]);

        // Mock local zones query
        $stmtZones = $this->createMock(PDOStatement::class);
        $stmtZones->method('fetch')->willReturnOnConsecutiveCalls(
            ['id' => 1, 'domain_id' => 1, 'zone_name' => 'example.com'],
            false
        );
        $this->mockDb->method('query')->willReturn($stmtZones);

        $result = $this->provider->searchDnsData('example');

        $this->assertCount(1, $result['zones']);
        $this->assertEquals(1, $result['zones'][0]['id']);
        $this->assertEquals('example.com', $result['zones'][0]['name']);

        $this->assertCount(1, $result['records']);
        $this->assertEquals(1, $result['records'][0]['domain_id']);
        $this->assertEquals('www.example.com', $result['records'][0]['name']);
        // Record ID should be encoded
        $this->assertIsString($result['records'][0]['id']);
        $this->assertTrue(RecordIdentifier::isEncoded($result['records'][0]['id']));
    }

    public function testSearchDnsDataMapsCommentHitsWithTheCanonicalZoneId(): void
    {
        $this->mockClient->method('searchData')->willReturn([
            ['object_type' => 'comment', 'name' => 'www.example.com.', 'type' => 'A', 'content' => 'rotate in march', 'zone' => 'example.com.'],
            ['object_type' => 'comment', 'name' => 'mail.local.org.', 'type' => 'MX', 'content' => 'legacy', 'zone' => 'local.org.'],
            ['object_type' => 'comment', 'name' => 'x.unknown.net.', 'type' => 'TXT', 'content' => 'orphan', 'zone' => 'unknown.net.'],
        ]);

        $stmtZones = $this->createMock(PDOStatement::class);
        $stmtZones->method('fetch')->willReturnOnConsecutiveCalls(
            ['id' => 5, 'domain_id' => 42, 'zone_name' => 'example.com'],
            ['id' => 9, 'domain_id' => null, 'zone_name' => 'local.org'],
            false
        );
        $this->mockDb->method('query')->willReturn($stmtZones);

        $result = $this->provider->searchDnsData('march', 'comment');

        $this->assertSame([], $result['records']);
        $this->assertSame([
            ['domain_id' => 42, 'zone_name' => 'example.com', 'name' => 'www.example.com', 'type' => 'A', 'comment' => 'rotate in march'],
            ['domain_id' => 9, 'zone_name' => 'local.org', 'name' => 'mail.local.org', 'type' => 'MX', 'comment' => 'legacy'],
            ['domain_id' => 0, 'zone_name' => 'unknown.net', 'name' => 'x.unknown.net', 'type' => 'TXT', 'comment' => 'orphan'],
        ], $result['comments']);
    }

    // ---------------------------------------------------------------
    // getZones returns API kind regardless of local cache
    // ---------------------------------------------------------------

    public function testGetZonesUsesApiKindAndMapsLocalId(): void
    {
        $mockZone = $this->createMock(\Poweradmin\Domain\Model\Zone::class);
        $mockZone->method('getName')->willReturn('example.com.');
        $mockZone->method('isSecured')->willReturn(false);

        $this->mockClient->method('getAllZones')->willReturn([$mockZone]);
        $this->mockClient->method('getAllZoneKinds')->willReturn([
            'example.com.' => ['kind' => 'NATIVE', 'masters' => []],
        ]);

        $stmtZones = $this->createMock(PDOStatement::class);
        $stmtZones->method('fetch')->willReturnOnConsecutiveCalls(
            ['id' => 5, 'domain_id' => 5, 'zone_name' => 'example.com'],
            false
        );
        $this->mockDb->method('query')->willReturn($stmtZones);

        $result = $this->provider->getZones();

        $this->assertCount(1, $result);
        $this->assertEquals(5, $result[0]['id']);
        $this->assertEquals('example.com', $result[0]['name']);
        $this->assertEquals('NATIVE', $result[0]['type']);
    }

    /**
     * Both list reads must hit the same endpoint, otherwise the client's
     * per-request cache cannot collapse them into one HTTP request.
     */
    #[DataProvider('zoneListDnssecProvider')]
    public function testGetZonesReadsTheListUnderOneEndpoint(bool $withDnssec): void
    {
        $mockZone = $this->createMock(\Poweradmin\Domain\Model\Zone::class);
        $mockZone->method('getName')->willReturn('example.com.');
        $mockZone->method('isSecured')->willReturn(false);

        $this->mockClient->expects($this->once())
            ->method('getAllZones')->with($withDnssec)->willReturn([$mockZone]);
        $this->mockClient->expects($this->once())
            ->method('getAllZoneKinds')->with($withDnssec)->willReturn([
                'example.com.' => ['kind' => 'NATIVE', 'masters' => []],
            ]);

        $stmtZones = $this->createMock(PDOStatement::class);
        $stmtZones->method('fetch')->willReturn(false);
        $this->mockDb->method('query')->willReturn($stmtZones);

        $this->provider->getZones($withDnssec);
    }

    public static function zoneListDnssecProvider(): array
    {
        return ['with dnssec' => [true], 'without dnssec' => [false]];
    }

    // ---------------------------------------------------------------
    // SOA health (disabled / missing) - issue #805
    // ---------------------------------------------------------------

    public function testGetZoneSoaHealthSlaveZonesAreNeverFlagged(): void
    {
        // SLAVE zones receive records via AXFR; absent local SOA is normal,
        // and we must not waste an API call to verify that.
        $this->mockClient->expects($this->never())->method('getZoneRrset');

        $result = $this->provider->getZoneSoaHealth('slave.example.com', 'SLAVE');

        $this->assertSame(['is_disabled' => false, 'is_missing_soa' => false], $result);
    }

    public function testGetZoneSoaHealthReportsDisabledWhenSoaRecordHasDisabledFlag(): void
    {
        $this->mockClient->expects($this->once())
            ->method('getZoneRrset')
            ->with('disabled.example.com.')
            ->willReturn([
                'name' => 'disabled.example.com.',
                'rrsets' => [
                    [
                        'name' => 'disabled.example.com.',
                        'type' => 'SOA',
                        'records' => [
                            ['content' => 'ns1 hostmaster 1 10800 3600 604800 86400', 'disabled' => true],
                        ],
                    ],
                    ['name' => 'disabled.example.com.', 'type' => 'NS', 'records' => [['content' => 'ns1.', 'disabled' => false]]],
                ],
            ]);

        $result = $this->provider->getZoneSoaHealth('disabled.example.com', 'MASTER');

        $this->assertSame(['is_disabled' => true, 'is_missing_soa' => false], $result);
    }

    public function testGetZoneSoaHealthReportsMissingSoaWhenZoneHasNoSoaRrset(): void
    {
        $this->mockClient->expects($this->once())
            ->method('getZoneRrset')
            ->with('broken.example.com.')
            ->willReturn([
                'name' => 'broken.example.com.',
                'rrsets' => [
                    ['type' => 'NS', 'records' => [['content' => 'ns1.', 'disabled' => false]]],
                ],
            ]);

        $result = $this->provider->getZoneSoaHealth('broken.example.com', 'MASTER');

        $this->assertSame(['is_disabled' => false, 'is_missing_soa' => true], $result);
    }

    public function testGetZoneSoaHealthHealthyZoneReturnsBothFalse(): void
    {
        $this->mockClient->expects($this->once())
            ->method('getZoneRrset')
            ->with('healthy.example.com.')
            ->willReturn([
                'name' => 'healthy.example.com.',
                'rrsets' => [
                    [
                        'name' => 'healthy.example.com.',
                        'type' => 'SOA',
                        'records' => [
                            ['content' => 'ns1 hostmaster 1 10800 3600 604800 86400', 'disabled' => false],
                        ],
                    ],
                ],
            ]);

        $result = $this->provider->getZoneSoaHealth('healthy.example.com', 'MASTER');

        $this->assertSame(['is_disabled' => false, 'is_missing_soa' => false], $result);
    }

    public function testGetZoneSoaHealthAsksPowerdnsForOnlyTheApexSoaRrset(): void
    {
        // Downloading the whole zone body to read one flag is what made large
        // zone lists slow (#1387)
        $this->mockClient->expects($this->once())
            ->method('getZoneRrset')
            ->with('healthy.example.com.', 'healthy.example.com.', 'SOA')
            ->willReturn([
                'name' => 'healthy.example.com.',
                'kind' => 'Master',
                'rrsets' => [
                    [
                        'name' => 'healthy.example.com.',
                        'type' => 'SOA',
                        'records' => [
                            ['content' => 'ns1 hostmaster 1 10800 3600 604800 86400', 'disabled' => false],
                        ],
                    ],
                ],
            ]);

        $result = $this->provider->getZoneSoaHealth('healthy.example.com', 'MASTER');

        $this->assertSame(['is_disabled' => false, 'is_missing_soa' => false], $result);
    }

    public function testGetZoneSoaHealthStillWorksWhenServerIgnoresTheRrsetFilter(): void
    {
        // PowerDNS below 4.7 does not know rrset_name and returns the whole
        // zone; the scan must still find the apex SOA among the other RRsets.
        $this->mockClient->expects($this->once())
            ->method('getZoneRrset')
            ->willReturn([
                'name' => 'legacy.example.com.',
                'kind' => 'Master',
                'rrsets' => [
                    ['name' => 'legacy.example.com.', 'type' => 'NS', 'records' => [['content' => 'ns1.', 'disabled' => false]]],
                    ['name' => 'www.legacy.example.com.', 'type' => 'A', 'records' => [['content' => '192.0.2.1', 'disabled' => false]]],
                    [
                        'name' => 'legacy.example.com.',
                        'type' => 'SOA',
                        'records' => [
                            ['content' => 'ns1 hostmaster 1 10800 3600 604800 86400', 'disabled' => true],
                        ],
                    ],
                ],
            ]);

        $result = $this->provider->getZoneSoaHealth('legacy.example.com', 'MASTER');

        $this->assertSame(['is_disabled' => true, 'is_missing_soa' => false], $result);
    }

    public function testGetZoneSoaHealthReportsMissingSoaWhenFilteredResponseIsEmpty(): void
    {
        // On 4.7+ a zone with no apex SOA comes back with an empty rrsets array
        $this->mockClient->expects($this->once())
            ->method('getZoneRrset')
            ->willReturn(['name' => 'empty.example.com.', 'kind' => 'Master', 'rrsets' => []]);

        $result = $this->provider->getZoneSoaHealth('empty.example.com', 'MASTER');

        $this->assertSame(['is_disabled' => false, 'is_missing_soa' => true], $result);
    }

    public function testGetZoneSoaHealthRespectsAuthoritativeApiKindOverStaleCallerHint(): void
    {
        // Caller's local cache says MASTER, but PowerDNS reports SLAVE - we must
        // not flag a legitimate SLAVE as "No SOA" just because the caller's
        // syncIfStale() window hasn't refreshed yet.
        $this->mockClient->method('getZoneRrset')
            ->willReturn(['kind' => 'Slave', 'rrsets' => []]);

        $result = $this->provider->getZoneSoaHealth('reverse.example.com', 'MASTER');

        $this->assertSame(['is_disabled' => false, 'is_missing_soa' => false], $result);
    }

    public function testGetZoneSoaHealthIgnoresSoaRrsetsAtNonApexNames(): void
    {
        // A stray SOA at sub.example.com. doesn't make example.com. authoritative,
        // and a disabled SOA there shouldn't disable the parent zone either.
        $this->mockClient->method('getZoneRrset')
            ->willReturn([
                'rrsets' => [
                    [
                        'name' => 'sub.example.com.',
                        'type' => 'SOA',
                        'records' => [['content' => 'ns1 host 1 1 1 1 1', 'disabled' => true]],
                    ],
                ],
            ]);

        $result = $this->provider->getZoneSoaHealth('example.com', 'MASTER');

        $this->assertSame(['is_disabled' => false, 'is_missing_soa' => true], $result);
    }

    public function testGetZoneSoaHealthFlagsZoneAsDisabledWhenAnyOfMultipleApexSoaRowsIsDisabled(): void
    {
        // PowerDNS rrsets normally hold one SOA, but malformed/imported zones
        // can have multiples. Mirror the SQL backend: any disabled SOA at the
        // apex disables the zone, regardless of which record appears first.
        $this->mockClient->method('getZoneRrset')
            ->willReturn([
                'rrsets' => [
                    [
                        'name' => 'example.com.',
                        'type' => 'SOA',
                        'records' => [
                            ['content' => 'ns1 host 1 1 1 1 1', 'disabled' => false],
                            ['content' => 'ns2 host 2 2 2 2 2', 'disabled' => true],
                        ],
                    ],
                ],
            ]);

        $result = $this->provider->getZoneSoaHealth('example.com', 'MASTER');

        $this->assertSame(['is_disabled' => true, 'is_missing_soa' => false], $result);
    }

    public function testGetZoneSoaHealthReturnsNullOnApiFailureSoCallersPreserveCache(): void
    {
        // null signals the caller (sync, refreshZoneSoaCache) to leave the
        // existing cached flags alone - clobbering them would clear a real
        // Disabled / No SOA badge until a later sync recovers.
        $this->mockClient->method('getZoneRrset')->willReturn(null);

        $result = $this->provider->getZoneSoaHealth('unreachable.example.com', 'MASTER');

        $this->assertNull($result);
    }

    public function testGetZonesPrefersApiKindOverStaleLocalCache(): void
    {
        // Regression for #1208: pdnsutil set-kind changes domains.type but the
        // local zones.zone_type cache stays NATIVE. getZones() must surface the
        // API value so ZoneSyncService can detect the drift.
        $mockZone = $this->createMock(\Poweradmin\Domain\Model\Zone::class);
        $mockZone->method('getName')->willReturn('example.com.');
        $mockZone->method('isSecured')->willReturn(false);

        $this->mockClient->method('getAllZones')->willReturn([$mockZone]);
        $this->mockClient->method('getAllZoneKinds')->willReturn([
            'example.com.' => ['kind' => 'MASTER', 'masters' => []],
        ]);

        $stmtZones = $this->createMock(PDOStatement::class);
        $stmtZones->method('fetch')->willReturnOnConsecutiveCalls(
            ['id' => 5, 'domain_id' => 5, 'zone_name' => 'example.com'],
            false
        );
        $this->mockDb->method('query')->willReturn($stmtZones);

        $result = $this->provider->getZones();

        $this->assertEquals('MASTER', $result[0]['type']);
    }

    public function testGetZonesFallsBackToLocalCacheWhenKindLookupFails(): void
    {
        // Transient failure on the second /zones call must not propagate empty
        // type/master values - those would feed back through ZoneSyncService
        // and wipe the local cache.
        $mockZone = $this->createMock(\Poweradmin\Domain\Model\Zone::class);
        $mockZone->method('getName')->willReturn('example.com.');
        $mockZone->method('isSecured')->willReturn(false);

        $this->mockClient->method('getAllZones')->willReturn([$mockZone]);
        $this->mockClient->method('getAllZoneKinds')->willThrowException(
            new ApiErrorException('boom')
        );

        $stmtZones = $this->createMock(PDOStatement::class);
        $stmtZones->method('fetch')->willReturnOnConsecutiveCalls(
            ['id' => 5, 'domain_id' => 5, 'zone_name' => 'example.com', 'zone_type' => 'MASTER', 'zone_master' => '10.0.0.1'],
            false
        );
        $this->mockDb->method('query')->willReturn($stmtZones);

        $result = $this->provider->getZones();

        $this->assertEquals('MASTER', $result[0]['type']);
        $this->assertEquals('10.0.0.1', $result[0]['master']);
    }

    public function testGetZonesPopulatesTypeWhenLocalCacheIsEmpty(): void
    {
        // Test fixtures (and pre-sync installs) inserted rows with NULL
        // zone_type. Without API kind enrichment those rows render with an
        // empty Type column in the zone list.
        $mockZone = $this->createMock(\Poweradmin\Domain\Model\Zone::class);
        $mockZone->method('getName')->willReturn('legacy.example.');
        $mockZone->method('isSecured')->willReturn(false);

        $this->mockClient->method('getAllZones')->willReturn([$mockZone]);
        $this->mockClient->method('getAllZoneKinds')->willReturn([
            'legacy.example.' => ['kind' => 'SLAVE', 'masters' => ['10.0.0.1', '10.0.0.2']],
        ]);

        $stmtZones = $this->createMock(PDOStatement::class);
        $stmtZones->method('fetch')->willReturnOnConsecutiveCalls(
            ['id' => 7, 'domain_id' => 7, 'zone_name' => 'legacy.example'],
            false
        );
        $this->mockDb->method('query')->willReturn($stmtZones);

        $result = $this->provider->getZones();

        $this->assertEquals('SLAVE', $result[0]['type']);
        $this->assertEquals('10.0.0.1,10.0.0.2', $result[0]['master']);
    }

    // ---------------------------------------------------------------
    // getRecordsByName
    // ---------------------------------------------------------------

    private function stubZoneNameLookup(string $zoneName = 'example.com', int $rowId = 1): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(['id' => $rowId, 'zone_name' => $zoneName, 'zone_type' => 'MASTER']);
        $stmt->method('bindValue');
        $this->mockDb->method('prepare')->willReturn($stmt);
    }

    public function testGetRecordsByNameAsksForOnlyThatRrset(): void
    {
        $this->stubZoneNameLookup();

        $this->mockClient->expects($this->once())
            ->method('getZoneRrset')
            ->with('example.com.', 'www.example.com.', 'A')
            ->willReturn(['rrsets' => [
                ['name' => 'www.example.com.', 'type' => 'A', 'ttl' => 300,
                 'records' => [['content' => '192.0.2.1', 'disabled' => false]]],
            ]]);

        $result = $this->provider->getRecordsByName(1, 'www.example.com', 'A');

        $this->assertCount(1, $result);
        $this->assertSame('www.example.com', $result[0]['name']);
        $this->assertSame('192.0.2.1', $result[0]['content']);
    }

    public function testGetRecordsByNameWithoutTypeAsksForEveryTypeAtTheName(): void
    {
        $this->stubZoneNameLookup();

        $this->mockClient->expects($this->once())
            ->method('getZoneRrset')
            ->with('example.com.', 'example.com.', null)
            ->willReturn(['rrsets' => [
                ['name' => 'example.com.', 'type' => 'NS', 'ttl' => 300,
                 'records' => [['content' => 'ns1.example.com.', 'disabled' => false]]],
                ['name' => 'example.com.', 'type' => 'MX', 'ttl' => 300,
                 'records' => [['content' => '10 mail.example.com.', 'disabled' => false]]],
            ]]);

        $result = $this->provider->getRecordsByName(1, 'example.com');

        $this->assertCount(2, $result);
        $this->assertSame(['NS', 'MX'], array_column($result, 'type'));
    }

    public function testGetRecordsByNameNarrowsWhatAnOlderServerReturnsUnfiltered(): void
    {
        // PowerDNS below 4.7 ignores the filter and hands back the whole zone
        $this->stubZoneNameLookup();

        $this->mockClient->method('getZoneRrset')->willReturn(['rrsets' => [
            ['name' => 'www.example.com.', 'type' => 'A', 'ttl' => 300,
             'records' => [['content' => '192.0.2.1', 'disabled' => false]]],
            ['name' => 'other.example.com.', 'type' => 'A', 'ttl' => 300,
             'records' => [['content' => '192.0.2.9', 'disabled' => false]]],
            ['name' => 'www.example.com.', 'type' => 'TXT', 'ttl' => 300,
             'records' => [['content' => '"v=spf1"', 'disabled' => false]]],
        ]]);

        $result = $this->provider->getRecordsByName(1, 'www.example.com', 'A');

        $this->assertCount(1, $result);
        $this->assertSame('www.example.com', $result[0]['name']);
        $this->assertSame('A', $result[0]['type']);
    }

    public function testGetRecordsByNameMatchesTheNameCaseInsensitively(): void
    {
        // RFC 4343: a differently-cased owner name is the same name
        $this->stubZoneNameLookup();

        $this->mockClient->method('getZoneRrset')->willReturn(['rrsets' => [
            ['name' => 'WWW.example.com.', 'type' => 'A', 'ttl' => 300,
             'records' => [['content' => '192.0.2.1', 'disabled' => false]]],
        ]]);

        $result = $this->provider->getRecordsByName(1, 'www.example.com', 'A');

        $this->assertCount(1, $result);
    }

    public function testGetRecordsByNameReturnsEmptyWhenTheApiFails(): void
    {
        $this->stubZoneNameLookup();
        $this->mockClient->method('getZoneRrset')->willReturn(null);

        $this->assertSame([], $this->provider->getRecordsByName(1, 'www.example.com', 'A'));
    }

    public function testReplaceSoaContentKeepsTheTtlTheSoaAlreadyHas(): void
    {
        $content = 'ns2.example.com. admin.example.com. 2024010101 7200 3600 1209600 300';
        $this->replaceSoaWithStored(['ttl' => 900, 'records' => [['content' => 'ns1.example.com. admin.example.com. 1 1 1 1 1', 'disabled' => false]]], 900, $content);
    }

    public function testReplaceSoaContentUsesTheConfiguredTtlWhenThereIsNoSoaYet(): void
    {
        $content = 'ns2.example.com. admin.example.com. 2024010101 7200 3600 1209600 300';
        $this->replaceSoaWithStored(['records' => []], 600, $content);
    }

    /**
     * @param array<string, mixed> $stored
     */
    private function replaceSoaWithStored(array $stored, int $expectedTtl, string $content): void
    {
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('fetch')->willReturn(['id' => 7, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $this->mockDb->method('prepare')->willReturn($stmtZone);
        $this->mockConfig->method('get')->willReturnCallback(fn($group, $key, $default = null) => $group === 'dns' && $key === 'ttl' ? 600 : $default);

        $this->mockClient->method('getZoneRrset')
            ->with('example.com.', 'example.com.', 'SOA')
            ->willReturn(['rrsets' => [['name' => 'example.com.', 'type' => 'SOA'] + $stored]]);
        $this->mockClient->expects($this->once())
            ->method('patchZoneRRsets')
            ->with('example.com.', [
                [
                    'name' => 'example.com.',
                    'type' => 'SOA',
                    'ttl' => $expectedTtl,
                    'changetype' => 'REPLACE',
                    'records' => [['content' => $content, 'disabled' => false]],
                ],
            ])
            ->willReturn(true);

        $this->assertTrue($this->provider->replaceSoaContent(7, $content));
    }

    /**
     * @return array<string, array{0: array<string, mixed>|null, 1: bool}>
     */
    public static function soaEditApiProvider(): array
    {
        return [
            'unset' => [['kind' => 'Master'], false],
            'empty' => [['soa_edit_api' => ''], false],
            'OFF' => [['soa_edit_api' => 'OFF'], false],
            'lowercase off' => [['soa_edit_api' => 'off'], false],
            'DEFAULT' => [['soa_edit_api' => 'DEFAULT'], true],
            'INCREASE' => [['soa_edit_api' => 'INCREASE'], true],
            'EPOCH' => [['soa_edit_api' => 'EPOCH'], true],
            'zone not found' => [null, false],
        ];
    }

    /**
     * @param array<string, mixed>|null $zoneData
     */
    #[DataProvider('soaEditApiProvider')]
    public function testHasSoaEditApiIsTrueOnlyWhenPowerDnsEditsTheSerial(?array $zoneData, bool $expected): void
    {
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('fetch')->willReturn(['id' => 7, 'zone_name' => 'example.com', 'zone_type' => 'MASTER']);
        $this->mockDb->method('prepare')->willReturn($stmtZone);
        $this->mockClient->method('getZone')->with('example.com.', false)->willReturn($zoneData);

        $this->assertSame($expected, $this->provider->hasSoaEditApi(7));
    }

    public function testReplaceSoaContentFailsForUnknownZone(): void
    {
        $stmtZone = $this->createMock(PDOStatement::class);
        $stmtZone->method('fetch')->willReturn(false);
        $this->mockDb->method('prepare')->willReturn($stmtZone);
        $this->mockClient->expects($this->never())->method('patchZoneRRsets');

        $this->assertFalse($this->provider->replaceSoaContent(7, 'ns1.example.com. hostmaster.example.com. 1 1 1 1 1'));
    }

    #[BackupGlobals(true)]
    public function testAFailedZoneListIsRecordedInTheInjectedStatusNotTheGlobalSession(): void
    {
        $_SESSION = [];
        $session = new ArraySession();
        $this->mockClient->method('getAllZones')
            ->willThrowException(new ApiErrorException('down', 500, null, ['http_code' => 500]));
        $provider = new ApiDnsBackendProvider($this->mockClient, $this->mockDb, $this->mockConfig, new ApiStatusService($session), new NullLogger());

        $this->assertSame([], $provider->getZones());

        $this->assertSame('zones', $session->get('pdns_api_last_error')['context']['endpoint']);
        $this->assertSame([], $_SESSION);
    }

    // ---- members of a producer that goes away or changes kind ----

    /**
     * @param list<array<string, mixed>> $rowLookups rows returned by successive canonical zone lookups
     */
    private function stubProducerWithOneMember(array $rowLookups): void
    {
        $this->mockClient->method('getAllZoneKinds')->willReturn([
            'member.example.com.' => ['kind' => 'MASTER', 'masters' => [], 'catalog' => 'producer.example.com'],
            'producer.example.com.' => ['kind' => 'PRODUCER', 'masters' => [], 'catalog' => ''],
        ]);

        $ids = $this->createMock(PDOStatement::class);
        $ids->method('fetch')->willReturnOnConsecutiveCalls(
            ['id' => 4, 'domain_id' => 4, 'zone_name' => 'member.example.com'],
            ['id' => 7, 'domain_id' => 7, 'zone_name' => 'producer.example.com'],
            false
        );
        $this->mockDb->method('query')->willReturn($ids);

        $lookup = $this->createMock(PDOStatement::class);
        $lookup->method('fetch')->willReturnOnConsecutiveCalls(...$rowLookups);
        $this->mockDb->method('prepare')->willReturn($lookup);
    }

    public function testDeletingAProducerEmptiesTheCatalogOfItsMembers(): void
    {
        $this->mockClient->method('getZone')->willReturn(['kind' => 'Producer']);
        $this->mockClient->method('deleteZone')->willReturn(true);
        $this->stubProducerWithOneMember([['id' => 4, 'zone_name' => 'member.example.com', 'zone_type' => 'MASTER']]);

        $this->mockClient->expects($this->once())
            ->method('updateZoneProperties')
            ->with('member.example.com.', ['catalog' => ''])
            ->willReturn(true);

        $this->assertTrue($this->provider->deleteZone(7, 'producer.example.com'));
    }

    public function testAMemberMissingFromTheLocalZonesTableIsStillReleasedByName(): void
    {
        $this->mockClient->method('getZone')->willReturn(['kind' => 'Producer']);
        $this->mockClient->method('deleteZone')->willReturn(true);
        $this->mockClient->method('getAllZoneKinds')->willReturn([
            'orphan.example.com.' => ['kind' => 'MASTER', 'masters' => [], 'catalog' => 'producer.example.com'],
        ]);
        $ids = $this->createMock(PDOStatement::class);
        $ids->method('fetch')->willReturn(false);
        $this->mockDb->method('query')->willReturn($ids);

        $this->mockClient->expects($this->once())
            ->method('updateZoneProperties')
            ->with('orphan.example.com.', ['catalog' => ''])
            ->willReturn(true);

        $this->assertTrue($this->provider->deleteZone(7, 'producer.example.com'));
    }

    public function testADeleteIsRefusedWhenTheZoneKindCannotBeRead(): void
    {
        $this->mockClient->method('getZone')->willReturn(null);
        $this->mockClient->expects($this->never())->method('deleteZone');

        $this->assertFalse($this->provider->deleteZone(7, 'producer.example.com'));
    }

    public function testDeletingANonProducerLeavesCatalogsAlone(): void
    {
        $this->mockClient->method('getZone')->willReturn(['kind' => 'Master']);
        $this->mockClient->method('deleteZone')->willReturn(true);
        $this->mockClient->expects($this->never())->method('updateZoneProperties');

        $this->assertTrue($this->provider->deleteZone(7, 'plain.example.com'));
    }

    public function testChangingAProducerToAnotherKindEmptiesTheCatalogOfItsMembers(): void
    {
        $this->mockClient->method('getZone')->willReturn(['kind' => 'Producer']);
        $this->stubProducerWithOneMember([
            ['id' => 7, 'zone_name' => 'producer.example.com', 'zone_type' => 'PRODUCER', 'zone_master' => ''],
            ['id' => 4, 'zone_name' => 'member.example.com', 'zone_type' => 'MASTER', 'zone_master' => ''],
        ]);

        $calls = [];
        $this->mockClient->method('updateZoneProperties')->willReturnCallback(
            function (string $name, array $data) use (&$calls): bool {
                $calls[] = [$name, $data];
                return true;
            }
        );

        $this->assertTrue($this->provider->updateZoneType(7, 'NATIVE'));
        $this->assertContains(['member.example.com.', ['catalog' => '']], $calls);
    }

    public function testAKindChangeIsRefusedWhenTheZoneKindCannotBeRead(): void
    {
        $this->mockClient->method('getZone')->willReturn(null);
        $this->stubProducerWithOneMember([['id' => 7, 'zone_name' => 'producer.example.com', 'zone_type' => 'PRODUCER', 'zone_master' => '']]);
        $this->mockClient->expects($this->never())->method('updateZoneProperties');

        $this->assertFalse($this->provider->updateZoneType(7, 'NATIVE'));
    }

    public function testKeepingAProducerAProducerLeavesItsMembers(): void
    {
        $this->mockClient->method('getZone')->willReturn(['kind' => 'Producer']);
        $this->stubProducerWithOneMember([['id' => 7, 'zone_name' => 'producer.example.com', 'zone_type' => 'PRODUCER', 'zone_master' => '']]);

        $this->mockClient->expects($this->once())->method('updateZoneProperties')->willReturn(true);

        $this->assertTrue($this->provider->updateZoneType(7, 'PRODUCER'));
    }
}
