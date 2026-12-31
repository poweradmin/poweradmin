<?php

namespace Poweradmin\Tests\Unit\Domain\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\ReverseRecordCreator;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use PDO;
use PDOStatement;

/**
 * Direct coverage for the cascade-delete paths exercised when an A/AAAA
 * record is removed with the "also remove PTR" checkbox ticked
 * (and the inverse direction when a PTR is removed).
 */
class ReverseRecordCreatorDeleteTest extends TestCase
{
    private function createConfig(): ConfigurationManager
    {
        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(function ($group, $key, $default = null) {
            if ($group === 'interface' && $key === 'add_reverse_record') {
                return true;
            }
            return $default;
        });
        return $config;
    }

    private function createSqlService(?DomainRepositoryInterface $domainRepository, ?RecordManagerInterface $recordManager, ?array $lookupRow): ReverseRecordCreator
    {
        $db = $this->createMock(PDO::class);

        if ($lookupRow !== null) {
            $stmt = $this->createMock(PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            $stmt->method('fetch')->willReturn($lookupRow);
            $db->method('prepare')->willReturn($stmt);
        }

        return new ReverseRecordCreator(
            $db,
            $this->createConfig(),
            $this->createMock(LegacyLogger::class),
            $domainRepository ?? $this->createMock(DomainRepositoryInterface::class),
            $recordManager ?? $this->createMock(RecordManagerInterface::class)
        );
    }

    private function createApiService(DomainRepositoryInterface $domainRepository, RecordManagerInterface $recordManager, DnsBackendProvider $backendProvider): ReverseRecordCreator
    {
        return new ReverseRecordCreator(
            $this->createMock(PDO::class),
            $this->createConfig(),
            $this->createMock(LegacyLogger::class),
            $domainRepository,
            $recordManager,
            null,
            $backendProvider
        );
    }

    public function testDeleteReverseRecordIgnoresNonAddressTypes(): void
    {
        // CNAME/MX/etc never have a reverse mapping, so the helper must short-circuit
        // before any DB lookup runs.
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');

        $service = $this->createSqlService($domainRepository, $recordManager, null);

        $this->assertFalse($service->deleteReverseRecord('CNAME', 'other.example.com', 'alias.example.com'));
        $this->assertFalse($service->deleteReverseRecord('MX', 'mail.example.com', 'mx.example.com'));
        $this->assertFalse($service->deleteReverseRecord('TXT', 'v=spf1', 'spf.example.com'));
    }

    public function testDeleteReverseRecordReturnsFalseWhenNoPtrFound(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');

        // Empty fetch() result simulates "no PTR row matched".
        $service = $this->createSqlService($domainRepository, $recordManager, []);

        $this->assertFalse($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com'));
    }

    public function testDeleteReverseRecordViaApiBackendDeletesMatchingPtr(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')
            ->with('10.2.0.192.in-addr.arpa')
            ->willReturn(42);
        $recordManager->expects($this->once())
            ->method('deleteRecord')
            ->with(7)
            ->willReturn(true);

        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('getRecordsByZoneId')
            ->with(42, 'PTR')
            ->willReturn([
                ['id' => 6, 'name' => '11.2.0.192.in-addr.arpa', 'content' => 'other.example.com.'],
                ['id' => 7, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'host.example.com'],
            ]);

        $service = $this->createApiService($domainRepository, $recordManager, $backend);

        $this->assertTrue($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com'));
    }

    public function testDeleteReverseRecordViaApiBackendMatchesTrailingDotContent(): void
    {
        // The backend may hand PTR content back with a trailing dot
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $recordManager->expects($this->once())
            ->method('deleteRecord')
            ->with(99)
            ->willReturn(true);

        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('getRecordsByZoneId')->willReturn([
            ['id' => 99, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'host.example.com.'],
        ]);

        $service = $this->createApiService($domainRepository, $recordManager, $backend);

        $this->assertTrue($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com'));
    }

    public function testDeleteReverseRecordViaApiBackendReturnsFalseWhenNoMatch(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $recordManager->expects($this->never())->method('deleteRecord');

        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('getRecordsByZoneId')->willReturn([
            ['id' => 1, 'name' => '99.2.0.192.in-addr.arpa', 'content' => 'unrelated.example.com.'],
        ]);

        $service = $this->createApiService($domainRepository, $recordManager, $backend);

        $this->assertFalse($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com'));
    }

    public function testDeleteReverseRecordViaApiBackendReturnsFalseWhenReverseZoneMissing(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturn(-1);
        $recordManager->expects($this->never())->method('deleteRecord');

        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->expects($this->never())->method('getRecordsByZoneId');

        $service = $this->createApiService($domainRepository, $recordManager, $backend);

        $this->assertFalse($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com'));
    }

    public function testDeleteReverseRecordViaApiBackendHandlesAaaa(): void
    {
        $expectedReverse = '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa';

        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')
            ->with($expectedReverse)
            ->willReturn(7);
        $recordManager->expects($this->once())
            ->method('deleteRecord')
            ->with(123)
            ->willReturn(true);

        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('getRecordsByZoneId')->willReturn([
            ['id' => 123, 'name' => $expectedReverse, 'content' => 'host6.example.com'],
        ]);

        $service = $this->createApiService($domainRepository, $recordManager, $backend);

        $this->assertTrue($service->deleteReverseRecord('AAAA', '2001:db8::1', 'host6.example.com'));
    }

    public function testDeleteForwardRecordReturnsFalseForInvalidPtrName(): void
    {
        $service = $this->createSqlService(null, null, null);

        // Neither in-addr.arpa nor ip6.arpa: extractIpFromPtrName returns null.
        $this->assertFalse($service->deleteForwardRecord('host.example.com', 'something.example.com'));
        // Wrong octet count for in-addr.arpa.
        $this->assertFalse($service->deleteForwardRecord('1.2.in-addr.arpa', 'host.example.com'));
        // Wrong nibble count for ip6.arpa.
        $this->assertFalse($service->deleteForwardRecord('a.b.c.ip6.arpa', 'host6.example.com'));
    }

    public function testDeleteForwardRecordReturnsFalseWhenNoForwardRowFound(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');

        $service = $this->createSqlService($domainRepository, $recordManager, []);

        $this->assertFalse($service->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'host.example.com'));
    }

    public function testDeleteForwardRecordViaApiBackendDeletesMatchingARecord(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())
            ->method('deleteRecord')
            ->with(55)
            ->willReturn(true);

        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('searchDnsData')
            ->with('192.0.2.10', 'record', 10000, true)
            ->willReturn([
                'records' => [
                    ['id' => 50, 'type' => 'A', 'name' => 'host.example.com', 'content' => '192.0.2.99', 'domain_id' => 1],
                    ['id' => 55, 'type' => 'A', 'name' => 'host.example.com', 'content' => '192.0.2.10', 'domain_id' => 1],
                ],
            ]);

        $service = $this->createApiService($domainRepository, $recordManager, $backend);

        $this->assertTrue($service->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'host.example.com.'));
    }

    public function testDeleteForwardRecordViaApiBackendReturnsFalseWhenNoMatch(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');

        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('searchDnsData')->willReturn([
            'records' => [
                ['id' => 1, 'type' => 'A', 'name' => 'host.example.com', 'content' => '192.0.2.99', 'domain_id' => 1],
            ],
        ]);

        $service = $this->createApiService($domainRepository, $recordManager, $backend);

        $this->assertFalse($service->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'host.example.com'));
    }

    public function testDeleteForwardRecordViaApiBackendHandlesIpv6(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())
            ->method('deleteRecord')
            ->with(77)
            ->willReturn(true);

        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('searchDnsData')->willReturn([
            'records' => [
                ['id' => 77, 'type' => 'AAAA', 'name' => 'host6.example.com', 'content' => '2001:0db8:0000:0000:0000:0000:0000:0001', 'domain_id' => 9],
            ],
        ]);

        $service = $this->createApiService($domainRepository, $recordManager, $backend);

        $ptrName = '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa';
        $this->assertTrue($service->deleteForwardRecord($ptrName, 'host6.example.com'));
    }

    public function testAPtrFoundInAZoneTheCallerMayNotWriteToIsLeftInPlace(): void
    {
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');

        $service = $this->createSqlService(null, $recordManager, ['id' => 7, 'domain_id' => 5]);

        $this->assertFalse($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com', fn(int $zoneId): bool => $zoneId !== 5));
    }

    public function testDeleteReverseRecordViaApiBackendLeavesALongerNameThatStartsTheSame(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())->method('deleteRecord')->with(12)->willReturn(true);
        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('getRecordsByZoneId')->willReturn([
            ['id' => 11, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'example.com.au'],
            ['id' => 12, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'example.com'],
        ]);

        $this->assertTrue($this->createApiService($domainRepository, $recordManager, $backend)->deleteReverseRecord('A', '192.0.2.10', 'example.com'));
    }

    public function testDeleteForwardRecordViaApiBackendLeavesALongerNameThatStartsTheSame(): void
    {
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())->method('deleteRecord')->with(22)->willReturn(true);
        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('searchDnsData')->willReturn(['records' => [
            ['id' => 21, 'type' => 'A', 'name' => 'example.com.au', 'content' => '192.0.2.10', 'domain_id' => 1],
            ['id' => 22, 'type' => 'A', 'name' => 'example.com', 'content' => '192.0.2.10', 'domain_id' => 2],
        ]]);
        $service = $this->createApiService($this->createMock(DomainRepositoryInterface::class), $recordManager, $backend);

        $this->assertTrue($service->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'example.com.'));
    }

    public function testSqlLookupsLeaveALongerNameThatStartsTheSame(): void
    {
        $deleted = [];
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->method('deleteRecord')->willReturnCallback(function ($id) use (&$deleted): bool {
            $deleted[] = (int)$id;
            return true;
        });
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT)');
        $db->exec("INSERT INTO records (id, domain_id, name, type, content) VALUES
            (11, 1, '10.2.0.192.in-addr.arpa', 'PTR', 'example.com.au'), (21, 2, 'example.com.au', 'A', '192.0.2.10')");
        $service = new ReverseRecordCreator($db, $this->createConfig(), $this->createMock(LegacyLogger::class), $this->createMock(DomainRepositoryInterface::class), $recordManager);

        $this->assertFalse($service->deleteReverseRecord('A', '192.0.2.10', 'example.com'));
        $this->assertFalse($service->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'example.com'));

        $db->exec("INSERT INTO records (id, domain_id, name, type, content) VALUES
            (12, 1, '10.2.0.192.in-addr.arpa', 'PTR', 'example.com.'), (22, 2, 'example.com', 'A', '192.0.2.10')");

        $this->assertTrue($service->deleteReverseRecord('A', '192.0.2.10', 'example.com'));
        $this->assertTrue($service->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'example.com.'));
        $this->assertSame([12, 22], $deleted);
    }

    public function testApiLookupsIgnoreTheCaseOfTheHostname(): void
    {
        $deleted = [];
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $service = $this->createApiService($domainRepository, $this->recordingManager($deleted), $this->mixedCaseBackend());

        $this->assertTrue($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com'));
        $this->assertTrue($service->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'Host.Example.com.'));
        $this->assertSame([31, 32], $deleted);
    }

    public function testSqlLookupsIgnoreTheCaseOfTheHostname(): void
    {
        $deleted = [];
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT)');
        $db->exec("INSERT INTO records (id, domain_id, name, type, content) VALUES
            (31, 1, '10.2.0.192.in-addr.arpa', 'PTR', 'Host.Example.com'), (32, 2, 'host.example.com', 'A', '192.0.2.10')");
        $service = new ReverseRecordCreator($db, $this->createConfig(), $this->createMock(LegacyLogger::class), $this->createMock(DomainRepositoryInterface::class), $this->recordingManager($deleted));

        $this->assertTrue($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com'));
        $this->assertTrue($service->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'Host.Example.com.'));
        $this->assertSame([31, 32], $deleted);
    }

    /**
     * @param list<int> $deleted
     */
    private function recordingManager(array &$deleted): RecordManagerInterface
    {
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->method('deleteRecord')->willReturnCallback(function ($id) use (&$deleted): bool {
            $deleted[] = (int)$id;
            return true;
        });

        return $recordManager;
    }

    private function mixedCaseBackend(): DnsBackendProvider
    {
        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('getRecordsByZoneId')->willReturn([
            ['id' => 31, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'Host.Example.com.'],
        ]);
        $backend->method('searchDnsData')->willReturn(['records' => [
            ['id' => 32, 'type' => 'A', 'name' => 'host.example.com', 'content' => '192.0.2.10', 'domain_id' => 2],
        ]]);

        return $backend;
    }

    private const IPV6_PTR = '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa';

    #[DataProvider('ipv6Spellings')]
    public function testApiLookupFindsTheAaaaRecordInAnySpelling(string $stored): void
    {
        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('searchDnsData')->with('host6.example.com', 'record', 10000, true)->willReturn(['records' => [
            ['id' => 75, 'type' => 'TXT', 'name' => 'host6.example.com', 'content' => $stored, 'domain_id' => 9],
            ['id' => 77, 'type' => 'AAAA', 'name' => 'host6.example.com', 'content' => '2001:db8::2', 'domain_id' => 9],
            ['id' => 78, 'type' => 'AAAA', 'name' => 'host6.example.com', 'content' => $stored, 'domain_id' => 9],
        ]]);
        $deleted = [];
        $service = $this->createApiService($this->createMock(DomainRepositoryInterface::class), $this->recordingManager($deleted), $backend);

        $this->assertTrue($service->deleteForwardRecord(self::IPV6_PTR, 'Host6.Example.com.'));
        $this->assertSame([78], $deleted);
    }

    #[DataProvider('ipv6Spellings')]
    public function testSqlLookupFindsTheAaaaRecordInAnySpelling(string $stored): void
    {
        $deleted = [];
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT)');
        $db->exec("INSERT INTO records (id, domain_id, name, type, content) VALUES
            (76, 9, 'other.example.com', 'AAAA', '$stored'), (77, 9, 'host6.example.com', 'AAAA', '2001:db8::2'), (78, 9, 'host6.example.com', 'AAAA', '$stored')");
        $service = new ReverseRecordCreator($db, $this->createConfig(), $this->createMock(LegacyLogger::class), $this->createMock(DomainRepositoryInterface::class), $this->recordingManager($deleted));

        $this->assertTrue($service->deleteForwardRecord(self::IPV6_PTR, 'host6.example.com'));
        $this->assertSame([78], $deleted);
    }

    public function testSqlLookupLeavesAnotherIpv6AddressOfTheSameHost(): void
    {
        $deleted = [];
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT)');
        $db->exec("INSERT INTO records (id, domain_id, name, type, content) VALUES (77, 9, 'host6.example.com', 'AAAA', '2001:db8::2')");
        $service = new ReverseRecordCreator($db, $this->createConfig(), $this->createMock(LegacyLogger::class), $this->createMock(DomainRepositoryInterface::class), $this->recordingManager($deleted));

        $this->assertFalse($service->deleteForwardRecord(self::IPV6_PTR, 'host6.example.com'));
        $this->assertSame([], $deleted);
    }

    public function testDeleteForwardRecordReadsAPtrNameInCapitals(): void
    {
        $deleted = [];
        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('searchDnsData')->willReturn(['records' => [
            ['id' => 55, 'type' => 'A', 'name' => 'host.example.com', 'content' => '192.0.2.10', 'domain_id' => 1],
            ['id' => 79, 'type' => 'AAAA', 'name' => 'host.example.com', 'content' => '2001:db8::2', 'domain_id' => 1],
            ['id' => 78, 'type' => 'AAAA', 'name' => 'host.example.com', 'content' => '2001:db8::1', 'domain_id' => 1],
        ]]);
        $service = $this->createApiService($this->createMock(DomainRepositoryInterface::class), $this->recordingManager($deleted), $backend);

        $this->assertTrue($service->deleteForwardRecord('10.2.0.192.IN-ADDR.ARPA', 'host.example.com'));
        $this->assertTrue($service->deleteForwardRecord('1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.B.D.0.1.0.0.2.IP6.ARPA', 'host.example.com'));
        $this->assertSame([55, 78], $deleted);
    }

    /**
     * @return array<string, list<string>>
     */
    public static function ipv6Spellings(): array
    {
        return [
            'short' => ['2001:db8::1'],
            'capitals' => ['2001:DB8::1'],
            'partly shortened' => ['2001:0db8:0:0::1'],
            'full' => ['2001:0db8:0000:0000:0000:0000:0000:0001'],
        ];
    }
}
