<?php

namespace Poweradmin\Tests\Unit\Infrastructure\Service;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use Psr\Log\NullLogger;

#[CoversClass(SqlDnsBackendProvider::class)]
class SqlDnsBackendProviderTest extends TestCase
{
    private $mockDb;
    private $mockConfig;
    private SqlDnsBackendProvider $provider;

    protected function setUp(): void
    {
        $this->mockDb = $this->createMock(PDO::class);
        $this->mockConfig = $this->createMock(ConfigurationInterface::class);
        $this->mockConfig->method('get')->willReturnMap([
            ['database', 'pdns_db_name', null, ''],
        ]);

        $this->provider = new SqlDnsBackendProvider($this->mockDb, $this->mockConfig, new NullLogger());
    }

    public function testIsApiBackendReturnsFalse(): void
    {
        $this->assertFalse($this->provider->isApiBackend());
    }

    public function testSqlBackendWritesJoinTheLocalTransaction(): void
    {
        $this->assertTrue($this->provider->supportsLocalWriteTransaction());
    }

    public function testSqlBackendRecordIdsAreNumeric(): void
    {
        $this->assertTrue($this->provider->recordIdsAreNumeric());
    }

    public function testSqlBackendLeavesSoaAndZoneIdsToPoweradmin(): void
    {
        $this->assertFalse($this->provider->managesSoaRecord());
        $this->assertFalse($this->provider->allocatesZoneIdsLocally());
    }

    public function testSqlBackendSortsListsInTheQueryButHasNoServerSideFeatures(): void
    {
        $this->assertTrue($this->provider->supportsRecordCountSort());
        $this->assertTrue($this->provider->supportsGroupSort());
        $this->assertFalse($this->provider->providesSignedSerial());
        $this->assertFalse($this->provider->supportsZoneRetrieve());
        $this->assertFalse($this->provider->supportsZoneNotify());
        $this->assertFalse($this->provider->syncsZoneListFromServer());
    }

    // ---------------------------------------------------------------
    // Send NOTIFY and retrieve from primary through a configured PowerDNS API
    // ---------------------------------------------------------------

    private function providerWithApi(?PowerdnsApiClient $client): SqlDnsBackendProvider
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT, type TEXT, master TEXT)");
        $db->exec("INSERT INTO domains (id, name, type) VALUES (1, 'example.com', 'MASTER'), (2, 'other.org', 'NATIVE'), (3, 'alpha.net', 'SLAVE'), (4, 'dotted.net.', 'PRODUCER')");

        return new SqlDnsBackendProvider($db, $this->mockConfig, new NullLogger(), null, $client);
    }

    public function testZoneKickCapabilitiesFollowTheApiClient(): void
    {
        $with = $this->providerWithApi($this->createMock(PowerdnsApiClient::class));
        $this->assertTrue($with->supportsZoneRetrieve());
        $this->assertTrue($with->supportsZoneNotify());

        $without = $this->providerWithApi(null);
        $this->assertFalse($without->supportsZoneRetrieve());
        $this->assertFalse($without->supportsZoneNotify());
    }

    public function testNotifyZoneAsksTheApiWithTheTrailingDotName(): void
    {
        $client = $this->createMock(PowerdnsApiClient::class);
        $client->expects($this->exactly(2))->method('notifyZone')
            ->willReturnCallback(fn(string $name): bool => in_array($name, ['example.com.', 'dotted.net.'], true));
        $provider = $this->providerWithApi($client);

        $this->assertTrue($provider->notifyZone(1));
        $this->assertTrue($provider->notifyZone(4));
    }

    public function testNotifyZoneDoesNothingForWrongKindUnknownZoneOrNoClient(): void
    {
        $client = $this->createMock(PowerdnsApiClient::class);
        $client->expects($this->never())->method('notifyZone');
        $provider = $this->providerWithApi($client);

        $this->assertFalse($provider->notifyZone(2));
        $this->assertFalse($provider->notifyZone(3));
        $this->assertFalse($provider->notifyZone(99));

        $this->assertFalse($this->providerWithApi(null)->notifyZone(1));
    }

    public function testRetrieveZoneAsksTheApiForASecondaryOnly(): void
    {
        $client = $this->createMock(PowerdnsApiClient::class);
        $client->expects($this->once())->method('retrieveZone')->with('alpha.net.')->willReturn(true);
        $provider = $this->providerWithApi($client);

        $this->assertTrue($provider->retrieveZone(3));
        $this->assertFalse($provider->retrieveZone(1));
        $this->assertFalse($provider->retrieveZone(99));
    }

    public function testRetrieveZoneReturnsFalseWithoutAnApiClient(): void
    {
        $this->assertFalse($this->providerWithApi(null)->retrieveZone(3));
    }

    // ---------------------------------------------------------------
    // Cross-zone lookups and counts (sqlite in-memory)
    // ---------------------------------------------------------------

    /** @param-out PDO $db The provider's database, for tests that inspect it */
    private function sqliteProvider(?PDO &$db = null): SqlDnsBackendProvider
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT, type TEXT, master TEXT)");
        $db->exec("CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER DEFAULT 0)");
        $db->exec("INSERT INTO domains (id, name, type) VALUES (1, 'example.com', 'MASTER'), (2, 'other.org', 'NATIVE'), (3, 'alpha.net', 'SLAVE')");
        $db->exec("INSERT INTO records (id, domain_id, name, type, content, ttl, prio) VALUES
            (10, 1, 'www.example.com', 'A', '192.0.2.1', 3600, 0),
            (11, 1, 'www.example.com', 'TXT', 'hello', 3600, 0),
            (12, 1, 'mail.example.com', 'MX', 'www.example.com', 3600, 10),
            (13, 2, 'www.example.com', 'CNAME', 'other.org', 3600, 0),
            (14, 2, 'ent.other.org', NULL, '', 0, 0),
            (15, 2, 'empty.other.org', '', '', 0, 0)");

        return new SqlDnsBackendProvider($db, $this->mockConfig, new NullLogger());
    }

    public function testFindRecordsByNameMatchesAcrossZonesCaseInsensitively(): void
    {
        $ids = array_map('intval', array_column($this->sqliteProvider()->findRecordsByName('www.EXAMPLE.com.'), 'id'));

        $this->assertSame([10, 11, 13], $ids);
    }

    public function testFindRecordsByNameFiltersByType(): void
    {
        $records = $this->sqliteProvider()->findRecordsByName('www.example.com', 'CNAME');

        $this->assertCount(1, $records);
        $this->assertSame(2, (int)$records[0]['domain_id']);
    }

    public function testFindZoneRecordsByContentStaysInOneZone(): void
    {
        $provider = $this->sqliteProvider();

        $this->assertSame([12], array_map('intval', array_column($provider->findZoneRecordsByContent(1, 'www.example.com'), 'id')));
        $this->assertSame([], $provider->findZoneRecordsByContent(2, 'www.example.com'));
    }

    public function testFindRecordsByContentIsExactAndSkipsEnts(): void
    {
        $provider = $this->sqliteProvider();

        $this->assertSame([12], array_map('intval', array_column($provider->findRecordsByContent('www.example.com'), 'id')));
        $this->assertSame([], $provider->findRecordsByContent('www.example.co'));
        $this->assertSame([], $provider->findRecordsByContent(''));
        $this->assertSame([], $provider->findRecordsByContent('www.example.com', 'NS'));
    }

    public function testGetZonesByIdsSortsByNameAndSkipsUnknownIds(): void
    {
        $zones = $this->sqliteProvider()->getZonesByIds([2, 99, 3, 3]);

        $this->assertSame([
            ['id' => 3, 'name' => 'alpha.net', 'type' => 'SLAVE'],
            ['id' => 2, 'name' => 'other.org', 'type' => 'NATIVE'],
        ], $zones);
        $this->assertSame([], $this->sqliteProvider()->getZonesByIds([]));
    }

    public function testCountZonesAndRecordsCountEveryRow(): void
    {
        $provider = $this->sqliteProvider();

        $this->assertSame(3, $provider->countZones());
        // ENT rows count too: the dashboard reports table size, not served records
        $this->assertSame(6, $provider->countRecords());
    }

    public function testReplaceSoaContentRewritesOnlyTheSoaRowAndKeepsItsTtl(): void
    {
        $provider = $this->sqliteProvider();
        $provider->addRecord(1, 'example.com', 'SOA', 'ns1.example.com. hostmaster.example.com. 1 1 1 1 1', 86400, 0);
        $content = 'ns2.example.com. admin.example.com. 2024010101 7200 3600 1209600 300';

        $this->assertTrue($provider->replaceSoaContent(1, $content));

        $soa = $provider->getRecordsByZoneId(1, 'SOA');
        $this->assertCount(1, $soa);
        $this->assertSame($content, $soa[0]['content']);
        $this->assertSame(86400, (int)$soa[0]['ttl']);
        $this->assertSame('192.0.2.1', $provider->getRecordsByZoneId(1, 'A')[0]['content']);
    }

    public function testRewriteSoaContentCommitsItsOwnTransaction(): void
    {
        $provider = $this->sqliteProvider($db);
        $provider->addRecord(1, 'example.com', 'SOA', 'ns1.example.com. hostmaster.example.com. 1 1 1 1 1', 86400, 0);

        $this->assertTrue($provider->rewriteSoaContent(1, static fn(string $soa): string => str_replace(' 1 1 1 1 1', ' 2 1 1 1 1', $soa)));

        $this->assertFalse($db->inTransaction());
        $this->assertSame('ns1.example.com. hostmaster.example.com. 2 1 1 1 1', $provider->getSOARecord(1));
        $this->assertSame('192.0.2.1', $provider->getRecordsByZoneId(1, 'A')[0]['content']);
    }

    public function testRewriteSoaContentJoinsAnOpenTransaction(): void
    {
        $provider = $this->sqliteProvider($db);
        $provider->addRecord(1, 'example.com', 'SOA', 'ns1.example.com. hostmaster.example.com. 1 1 1 1 1', 86400, 0);
        $db->beginTransaction();

        $provider->rewriteSoaContent(1, static fn(string $soa): string => str_replace(' 1 1 1 1 1', ' 2 1 1 1 1', $soa));
        $this->assertTrue($db->inTransaction(), 'The caller still owns the transaction');
        $db->rollBack();

        $this->assertSame('ns1.example.com. hostmaster.example.com. 1 1 1 1 1', $provider->getSOARecord(1));
    }

    public function testRewriteSoaContentWritesEverySoaRowOfTheZone(): void
    {
        $provider = $this->sqliteProvider($db);
        $provider->addRecord(1, 'example.com', 'SOA', 'ns1.example.com. hostmaster.example.com. 1 1 1 1 1', 86400, 0);
        $provider->addRecord(1, 'example.com', 'SOA', 'ns1.example.com. hostmaster.example.com. 1 1 1 1 1', 86400, 0);
        $provider->addRecord(2, 'other.org', 'SOA', 'ns1.other.org. hostmaster.other.org. 1 1 1 1 1', 86400, 0);

        $provider->rewriteSoaContent(1, static fn(string $soa): string => str_replace(' 1 1 1 1 1', ' 2 1 1 1 1', $soa));

        $this->assertSame(
            ['ns1.example.com. hostmaster.example.com. 2 1 1 1 1', 'ns1.example.com. hostmaster.example.com. 2 1 1 1 1'],
            $db->query("SELECT content FROM records WHERE domain_id = 1 AND type = 'SOA'")->fetchAll(PDO::FETCH_COLUMN)
        );
        $this->assertSame('ns1.other.org. hostmaster.other.org. 1 1 1 1 1', $provider->getSOARecord(2));
    }

    public function testRewriteSoaContentWithoutASoaRecordFails(): void
    {
        $called = false;

        $this->assertFalse($this->sqliteProvider()->rewriteSoaContent(1, function () use (&$called): ?string {
            $called = true;
            return null;
        }));
        $this->assertFalse($called);
    }

    public function testRetrieveZoneReturnsFalse(): void
    {
        // SQL backend cannot trigger an immediate transfer; PowerDNS handles it.
        $this->assertFalse($this->provider->retrieveZone(1));
    }

    public function testNotifyZoneReturnsFalse(): void
    {
        $this->assertFalse($this->provider->notifyZone(1));
    }

    // ---------------------------------------------------------------
    // Zone operations
    // ---------------------------------------------------------------

    public function testCreateZoneInsertsAndReturnsId(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())->method('execute');
        $stmt->method('bindValue');

        $this->mockDb->method('prepare')->willReturn($stmt);
        $this->mockDb->method('lastInsertId')->willReturn('42');

        $result = $this->provider->createZone('example.com', 'NATIVE');

        $this->assertEquals(42, $result);
    }

    public function testCreateZoneWritesTheSecondaryPrimaryInTheSameRow(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT, type TEXT, master TEXT)");
        $provider = new SqlDnsBackendProvider($db, $this->mockConfig, new NullLogger());

        $secondary = $provider->createZone('slave.example', 'SLAVE', '192.0.2.1');
        $native = $provider->createZone('native.example', 'NATIVE', '192.0.2.1');

        $rows = $db->query('SELECT id, type, master FROM domains ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([
            ['id' => $secondary, 'type' => 'SLAVE', 'master' => '192.0.2.1'],
            ['id' => $native, 'type' => 'NATIVE', 'master' => null],
        ], $rows);
    }

    public function testSetZoneSerialPolicyReplacesMetadataRows(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('bindValue');
        $stmt->method('execute')->willReturn(true);

        $preparedSql = [];
        $this->mockDb->method('prepare')->willReturnCallback(function (string $sql) use (&$preparedSql, $stmt) {
            $preparedSql[] = $sql;
            return $stmt;
        });

        $this->assertTrue($this->provider->setZoneSerialPolicy(42, 'example.com', [
            'soa_edit_api' => 'EPOCH',
            'soa_edit' => '',
        ]));

        // Set value: DELETE then INSERT; empty value: DELETE only
        $this->assertCount(2, $preparedSql);
        $this->assertStringContainsString('DELETE FROM domainmetadata', $preparedSql[0]);
        $this->assertStringContainsString('INSERT INTO domainmetadata', $preparedSql[1]);
    }

    public function testSetZoneSerialPolicyIgnoresUnknownProperties(): void
    {
        $this->mockDb->expects($this->never())->method('prepare');

        $this->assertTrue($this->provider->setZoneSerialPolicy(42, 'example.com', ['account' => 'evil']));
    }

    #[DataProvider('replicatingZoneProvider')]
    public function testReplicatingZoneSetsMasterInTheSingleInsert(string $type, string $master): void
    {
        $bound = [];
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())->method('execute');
        $stmt->method('bindValue')->willReturnCallback(function (string $param, mixed $value) use (&$bound): bool {
            $bound[$param] = $value;
            return true;
        });

        $this->mockDb->expects($this->once())->method('prepare')->willReturn($stmt);
        $this->mockDb->method('lastInsertId')->willReturn('43');

        $this->assertSame(43, $this->provider->createZone('zone.example.com', $type, $master));
        $this->assertSame($master, $bound[':master']);
    }

    public static function replicatingZoneProvider(): array
    {
        return [
            'slave' => ['SLAVE', '192.168.1.1'],
            'consumer' => ['CONSUMER', '192.0.2.42'],
        ];
    }

    public function testCreateProducerZoneDoesNotSetMaster(): void
    {
        $bound = [];
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())->method('execute');
        $stmt->method('bindValue')->willReturnCallback(function (string $param, mixed $value) use (&$bound): bool {
            $bound[$param] = $value;
            return true;
        });

        $this->mockDb->expects($this->once())->method('prepare')->willReturn($stmt);
        $this->mockDb->method('lastInsertId')->willReturn('45');

        $this->assertSame(45, $this->provider->createZone('catalog.example.com', 'PRODUCER', '192.0.2.42'));
        $this->assertArrayHasKey(':master', $bound);
        $this->assertNull($bound[':master']);
    }

    public function testDeleteZoneDeletesAllRelatedTables(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        // The API key scope lookup, the producer check, then the six deletes
        $stmt->expects($this->exactly(8))->method('execute');

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->deleteZone(1, 'example.com');

        $this->assertTrue($result);
    }

    public function testUpdateZoneTypeNonSlaveClearsMaster(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->exactly(2))
            ->method('execute')
            ->with($this->callback(function ($params) {
                return !isset($params[':type']) || ($params[':type'] === 'MASTER'
                    && $params[':master'] === ''
                    && $params[':id'] === 1);
            }))
            ->willReturn(true);

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->updateZoneType(1, 'MASTER');

        $this->assertTrue($result);
    }

    public function testUpdateZoneTypeSlaveDoesNotClearMaster(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->exactly(2))
            ->method('execute')
            ->with($this->callback(function ($params) {
                return !isset($params[':type']) || ($params[':type'] === 'SLAVE'
                    && !array_key_exists(':master', $params));
            }))
            ->willReturn(true);

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->updateZoneType(1, 'SLAVE');

        $this->assertTrue($result);
    }

    public function testUpdateZoneTypeConsumerDoesNotClearMaster(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->exactly(2))
            ->method('execute')
            ->with($this->callback(function ($params) {
                return !isset($params[':type']) || ($params[':type'] === 'CONSUMER'
                    && !array_key_exists(':master', $params));
            }))
            ->willReturn(true);

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->updateZoneType(1, 'CONSUMER');

        $this->assertTrue($result);
    }

    public function testUpdateZoneTypeProducerClearsMaster(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())
            ->method('execute')
            ->with($this->callback(function ($params) {
                return $params[':type'] === 'PRODUCER'
                    && $params[':master'] === '';
            }))
            ->willReturn(true);

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->updateZoneType(1, 'PRODUCER');

        $this->assertTrue($result);
    }

    public function testUpdateZoneCatalogNormalizesToPowerdnsStoredForm(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())
            ->method('execute')
            ->with([':catalog' => 'producer.example.com', ':id' => 1]);

        $this->mockDb->method('prepare')->willReturn($stmt);

        $this->assertTrue($this->provider->updateZoneCatalog(1, 'producer.example.com'));
    }

    public function testUpdateZoneCatalogClearsWithEmptyStringNotNull(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())
            ->method('execute')
            ->with($this->callback(function ($params) {
                // NULL would leave a row PowerDNS still treats as unset differently
                // from how its own tooling writes it.
                $this->assertNotNull($params[':catalog']);
                return $params[':catalog'] === '' && $params[':id'] === 1;
            }));

        $this->mockDb->method('prepare')->willReturn($stmt);

        $this->assertTrue($this->provider->updateZoneCatalog(1, ''));
    }

    public function testGetCatalogMembersRunsOneQuery(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetchAll')->willReturn([
            ['id' => '7', 'name' => 'member.example.com', 'type' => 'master'],
        ]);

        $this->mockDb->expects($this->once())->method('prepare')->willReturn($stmt);

        $members = $this->provider->getCatalogMembers('producer.example.com');

        $this->assertSame([['id' => 7, 'name' => 'member.example.com', 'kind' => 'MASTER']], $members);
    }

    public function testGetZoneCatalogNormalizesStoredValue(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetchColumn')->willReturn('Producer.Example.COM.');

        $this->mockDb->method('prepare')->willReturn($stmt);

        $this->assertSame('producer.example.com', $this->provider->getZoneCatalog(1));
    }

    public function testCatalogReadsDegradeOnPreCatalogSchema(): void
    {
        // domains.catalog only exists from PowerDNS 4.7; an older schema must not
        // take the page down.
        $this->mockDb->method('prepare')->willThrowException(new \PDOException('Unknown column'));

        $this->assertSame([], $this->provider->getCatalogMembers('producer.example.com'));
        $this->assertSame('', $this->provider->getZoneCatalog(1));
        $this->assertFalse($this->provider->updateZoneCatalog(1, 'producer.example.com'));
    }

    public function testUpdateZoneMasterSetsNewMaster(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())
            ->method('execute')
            ->with([':master' => '10.0.0.1', ':id' => 1]);

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->updateZoneMaster(1, '10.0.0.1');

        $this->assertTrue($result);
    }

    // ---------------------------------------------------------------
    // Record operations
    // ---------------------------------------------------------------

    public function testAddRecordInsertsRecord(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())->method('execute');
        $stmt->method('bindValue');

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->addRecord(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0);

        $this->assertTrue($result);
    }

    public function testAddRecordGetIdReturnsNewId(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())->method('execute');
        $stmt->method('bindValue');

        $this->mockDb->method('prepare')->willReturn($stmt);
        $this->mockDb->method('lastInsertId')->willReturn('100');

        $result = $this->provider->addRecordGetId(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0);

        $this->assertEquals(100, $result);
    }

    public function testEditRecordUpdatesRecord(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())
            ->method('execute')
            ->with(['www.example.com', 'A', '10.0.0.1', 7200, 0, 0, 5]);

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->editRecord(5, 'www.example.com', 'A', '10.0.0.1', 7200, 0, 0);

        $this->assertTrue($result);
    }

    public function testDeleteRecordDeletesById(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->exactly(4))->method('execute')->willReturnCallback(
            static fn(array $params): bool => in_array($params, [[5], ['5']], true)
        );

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->deleteRecord(5);

        $this->assertTrue($result);
    }

    // ---------------------------------------------------------------
    // createRecordAtomic
    // ---------------------------------------------------------------

    public function testCreateRecordAtomicInsertsWithTransaction(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())->method('execute');
        $stmt->method('bindValue');

        $this->mockDb->method('prepare')->willReturn($stmt);
        $this->mockDb->method('lastInsertId')->willReturn('200');
        $this->mockDb->expects($this->once())->method('beginTransaction');
        $this->mockDb->expects($this->once())->method('commit');

        $result = $this->provider->createRecordAtomic(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0);

        $this->assertEquals(200, $result);
    }

    public function testCreateRecordAtomicIncludesDisabledColumn(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())->method('execute');

        // Verify disabled=1 is bound
        $boundValues = [];
        $stmt->method('bindValue')->willReturnCallback(function ($param, $value) use (&$boundValues) {
            $boundValues[$param] = $value;
            return true;
        });

        $this->mockDb->method('prepare')->willReturn($stmt);
        $this->mockDb->method('lastInsertId')->willReturn('201');
        $this->mockDb->method('beginTransaction');
        $this->mockDb->method('commit');

        $result = $this->provider->createRecordAtomic(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0, 1);

        $this->assertEquals(201, $result);
        $this->assertEquals(1, $boundValues[':disabled']);
    }

    public function testCreateRecordAtomicRetriesOnDeadlock(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('bindValue');

        // First call throws deadlock, second call succeeds
        $callCount = 0;
        $stmt->method('execute')->willReturnCallback(function () use (&$callCount) {
            $callCount++;
            if ($callCount === 1) {
                throw new \PDOException('Deadlock found when trying to get lock', 1213);
            }
            return true;
        });

        $this->mockDb->method('prepare')->willReturn($stmt);
        $this->mockDb->method('lastInsertId')->willReturn('202');
        $this->mockDb->method('beginTransaction');
        $this->mockDb->method('commit');
        // First call: ownership check (false = not in transaction, so we own it)
        // Second call: in catch block to check before rollBack (true = still in transaction)
        $this->mockDb->method('inTransaction')->willReturnOnConsecutiveCalls(false, true);
        $this->mockDb->method('rollBack');

        $result = $this->provider->createRecordAtomic(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0);

        $this->assertEquals(202, $result);
        $this->assertEquals(2, $callCount);
    }

    public function testCreateRecordAtomicRollsBackOnNonDeadlockError(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('bindValue');
        $stmt->method('execute')->willThrowException(new \PDOException('Syntax error', 42000));

        $this->mockDb->method('prepare')->willReturn($stmt);
        $this->mockDb->method('beginTransaction');
        // First call: ownership check (false = not in transaction, so we own it)
        // Second call: in catch block to check before rollBack (true = still in transaction)
        $this->mockDb->method('inTransaction')->willReturnOnConsecutiveCalls(false, true);
        $this->mockDb->expects($this->once())->method('rollBack');

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('Syntax error');

        $this->provider->createRecordAtomic(1, 'www.example.com', 'A', '192.168.1.1', 3600, 0);
    }

    // ---------------------------------------------------------------
    // Supermaster operations
    // ---------------------------------------------------------------

    public function testAddSupermasterInserts(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())
            ->method('execute')
            ->with([':ip' => '192.168.1.1', ':ns' => 'ns1.example.com', ':account' => 'admin']);

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->addSupermaster('192.168.1.1', 'ns1.example.com', 'admin');

        $this->assertTrue($result);
    }

    public function testDeleteSupermasterDeletes(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())
            ->method('execute')
            ->with([':ip' => '192.168.1.1', ':ns' => 'ns1.example.com']);

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->deleteSupermaster('192.168.1.1', 'ns1.example.com');

        $this->assertTrue($result);
    }

    public function testGetSupermastersReturnsFormattedArray(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')
            ->willReturnOnConsecutiveCalls(
                ['ip' => '192.168.1.1', 'nameserver' => 'ns1.example.com', 'account' => 'admin'],
                false
            );

        $this->mockDb->method('query')->willReturn($stmt);

        $result = $this->provider->getSupermasters();

        $this->assertCount(1, $result);
        $this->assertEquals('192.168.1.1', $result[0]['master_ip']);
        $this->assertEquals('ns1.example.com', $result[0]['ns_name']);
        $this->assertEquals('admin', $result[0]['account']);
    }

    public function testUpdateSupermasterExecutesUpdate(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())
            ->method('execute')
            ->with([
                ':new_ip' => '10.0.0.1',
                ':new_ns' => 'ns2.example.com',
                ':account' => 'admin',
                ':old_ip' => '192.168.1.1',
                ':old_ns' => 'ns1.example.com',
            ]);

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->updateSupermaster(
            '192.168.1.1',
            'ns1.example.com',
            '10.0.0.1',
            'ns2.example.com',
            'admin'
        );

        $this->assertTrue($result);
    }

    // ---------------------------------------------------------------
    // SOA health (disabled / missing) - issue #805
    // ---------------------------------------------------------------

    public function testGetZoneSoaHealthSlaveZonesShortCircuit(): void
    {
        // No prepare() call - SLAVE zones legitimately lack SOA, no need to query.
        $this->mockDb->expects($this->never())->method('prepare');

        $result = $this->provider->getZoneSoaHealth('slave.example.com', 'SLAVE');

        $this->assertSame(['is_disabled' => false, 'is_missing_soa' => false], $result);
    }

    public function testGetZoneSoaHealthReportsDisabledWhenAnySoaRowIsDisabled(): void
    {
        // EXISTS predicate aggregates across SOA rows: any disabled SOA disables
        // the zone, matching the inline subquery used in zone-list queries.
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())
            ->method('execute')
            ->with([':name' => 'disabled.example.com', ':name2' => 'disabled.example.com']);
        $stmt->method('fetch')->willReturn(['has_soa' => 1, 'soa_disabled' => 1]);

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->getZoneSoaHealth('disabled.example.com', 'MASTER');

        $this->assertSame(['is_disabled' => true, 'is_missing_soa' => false], $result);
    }

    public function testGetZoneSoaHealthReportsMissingSoaWhenZoneHasNoSoa(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(['has_soa' => 0, 'soa_disabled' => 0]);

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->getZoneSoaHealth('broken.example.com', 'MASTER');

        $this->assertSame(['is_disabled' => false, 'is_missing_soa' => true], $result);
    }

    public function testGetZoneSoaHealthHealthyZoneReturnsBothFalse(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute');
        $stmt->method('fetch')->willReturn(['has_soa' => 1, 'soa_disabled' => 0]);

        $this->mockDb->method('prepare')->willReturn($stmt);

        $result = $this->provider->getZoneSoaHealth('healthy.example.com', 'MASTER');

        $this->assertSame(['is_disabled' => false, 'is_missing_soa' => false], $result);
    }

    public function testGetZoneIdsByAccountMatchesTheExactValue(): void
    {
        $provider = $this->sqliteProvider($db);
        $db->exec("ALTER TABLE domains ADD COLUMN account TEXT");
        $db->exec("UPDATE domains SET account = 'alice' WHERE id IN (1, 3)");
        $db->exec("UPDATE domains SET account = 'alice2' WHERE id = 2");

        $this->assertSame([1, 3], $provider->getZoneIdsByAccount('alice'));
        $this->assertSame([], $provider->getZoneIdsByAccount('bob'));
    }
}
