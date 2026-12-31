<?php

namespace Poweradmin\Tests\Unit\Domain\Service;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\DnsRecord;
use Poweradmin\Domain\Service\ReverseRecordCreator;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use RuntimeException;

class ReverseRecordCreatorDeleteTest extends TestCase
{
    private function createService(PDO $db, DnsRecord $dnsRecord, ?DnsBackendProvider $backend = null): ReverseRecordCreator
    {
        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(fn($group, $key, $default = null) => $key === 'type' ? 'sqlite' : $default);

        return new ReverseRecordCreator($db, $config, $this->createMock(LegacyLogger::class), $dnsRecord, null, $backend);
    }

    public function testDeleteReverseRecordViaApiBackendLeavesALongerNameThatStartsTheSame(): void
    {
        $dnsRecord = $this->createMock(DnsRecord::class);
        $dnsRecord->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $dnsRecord->expects($this->once())->method('deleteRecord')->with(12)->willReturn(true);
        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('getRecordsByZoneId')->willReturn([
            ['id' => 11, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'example.com.au'],
            ['id' => 12, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'example.com.'],
        ]);

        $this->assertTrue($this->createService($this->createMock(PDO::class), $dnsRecord, $backend)->deleteReverseRecord('A', '192.0.2.10', 'example.com'));
    }

    public function testDeleteForwardRecordViaApiBackendLeavesALongerNameThatStartsTheSame(): void
    {
        $dnsRecord = $this->createMock(DnsRecord::class);
        $dnsRecord->expects($this->once())->method('deleteRecord')->with(22)->willReturn(true);
        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('searchDnsData')->willReturn(['records' => [
            ['id' => 21, 'type' => 'A', 'name' => 'example.com.au', 'content' => '192.0.2.10', 'domain_id' => 1],
            ['id' => 22, 'type' => 'A', 'name' => 'example.com', 'content' => '192.0.2.10', 'domain_id' => 2],
        ]]);

        $this->assertTrue($this->createService($this->createMock(PDO::class), $dnsRecord, $backend)->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'example.com.'));
    }

    public function testSqlLookupsLeaveALongerNameThatStartsTheSame(): void
    {
        $sqlite = $this->records("(11, 1, '10.2.0.192.in-addr.arpa', 'PTR', 'example.com.au'), (21, 2, 'example.com.au', 'A', '192.0.2.10')");
        $db = $this->createMock(PDO::class);
        // One lookup per call; a match would go on to delete and prepare more
        $db->expects($this->exactly(2))->method('prepare')->willReturnCallback(fn(string $sql): PDOStatement => $sqlite->prepare($sql));
        $service = $this->createService($db, $this->createMock(DnsRecord::class));

        $this->assertFalse($service->deleteReverseRecord('A', '192.0.2.10', 'example.com'));
        $this->assertFalse($service->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'example.com'));
    }

    public function testSqlLookupStillFindsTheExactNameWithATrailingDot(): void
    {
        $sqlite = $this->records("(12, 1, '10.2.0.192.in-addr.arpa', 'PTR', 'example.com.')");
        $db = $this->createMock(PDO::class);
        $lookups = 0;
        $db->method('prepare')->willReturnCallback(function (string $sql) use ($sqlite, &$lookups): PDOStatement {
            if (++$lookups > 1) {
                throw new RuntimeException('went on to delete');
            }
            return $sqlite->prepare($sql);
        });

        $this->expectExceptionMessage('went on to delete');
        $this->createService($db, $this->createMock(DnsRecord::class))->deleteReverseRecord('A', '192.0.2.10', 'example.com');
    }

    private function records(string $rows): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT)');
        $db->exec("INSERT INTO records (id, domain_id, name, type, content) VALUES $rows");

        return $db;
    }

    public function testApiLookupsIgnoreTheCaseOfTheHostname(): void
    {
        $deleted = [];
        $dnsRecord = $this->createMock(DnsRecord::class);
        $dnsRecord->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $dnsRecord->method('deleteRecord')->willReturnCallback(function ($id) use (&$deleted): bool {
            $deleted[] = (int)$id;
            return true;
        });
        $service = $this->createService($this->createMock(PDO::class), $dnsRecord, $this->mixedCaseBackend());

        $this->assertTrue($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com'));
        $this->assertTrue($service->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'Host.Example.com.'));
        $this->assertSame([31, 32], $deleted);
    }

    #[DataProvider('mixedCaseLookups')]
    public function testSqlLookupsIgnoreTheCaseOfTheHostname(string $row, string $method, string ...$arguments): void
    {
        $sqlite = $this->records($row);
        $db = $this->createMock(PDO::class);
        $lookups = 0;
        $db->method('prepare')->willReturnCallback(function (string $sql) use ($sqlite, &$lookups): PDOStatement {
            if (++$lookups > 1) {
                throw new RuntimeException('went on to delete');
            }
            return $sqlite->prepare($sql);
        });

        $this->expectExceptionMessage('went on to delete');
        $this->createService($db, $this->createMock(DnsRecord::class))->$method(...$arguments);
    }

    /**
     * @return array<string, list<string>>
     */
    public static function mixedCaseLookups(): array
    {
        return [
            'PTR target' => ["(31, 1, '10.2.0.192.in-addr.arpa', 'PTR', 'Host.Example.com')", 'deleteReverseRecord', 'A', '192.0.2.10', 'host.example.com'],
            'A record name' => ["(32, 2, 'host.example.com', 'A', '192.0.2.10')", 'deleteForwardRecord', '10.2.0.192.in-addr.arpa', 'Host.Example.com.'],
        ];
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
        $dnsRecord = $this->createMock(DnsRecord::class);
        $dnsRecord->expects($this->once())->method('deleteRecord')->with(78)->willReturn(true);

        $this->assertTrue($this->createService($this->createMock(PDO::class), $dnsRecord, $backend)->deleteForwardRecord(self::IPV6_PTR, 'Host6.Example.com.'));
    }

    #[DataProvider('ipv6Spellings')]
    public function testSqlLookupFindsTheAaaaRecordInAnySpelling(string $stored): void
    {
        $sqlite = $this->records("(76, 9, 'other.example.com', 'AAAA', '$stored'), (77, 9, 'host6.example.com', 'AAAA', '2001:db8::2'), (78, 9, 'host6.example.com', 'AAAA', '$stored')");
        $db = $this->createMock(PDO::class);
        $lookups = 0;
        $db->method('prepare')->willReturnCallback(function (string $sql) use ($sqlite, &$lookups): PDOStatement {
            if (++$lookups > 1) {
                throw new RuntimeException('went on to delete');
            }
            return $sqlite->prepare($sql);
        });

        $this->expectExceptionMessage('went on to delete');
        $this->createService($db, $this->createMock(DnsRecord::class))->deleteForwardRecord(self::IPV6_PTR, 'host6.example.com');
    }

    public function testSqlLookupLeavesAnotherIpv6AddressOfTheSameHost(): void
    {
        $sqlite = $this->records("(77, 9, 'host6.example.com', 'AAAA', '2001:db8::2')");
        $db = $this->createMock(PDO::class);
        $db->expects($this->once())->method('prepare')->willReturnCallback(fn(string $sql): PDOStatement => $sqlite->prepare($sql));

        $this->assertFalse($this->createService($db, $this->createMock(DnsRecord::class))->deleteForwardRecord(self::IPV6_PTR, 'host6.example.com'));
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
        $dnsRecord = $this->createMock(DnsRecord::class);
        $dnsRecord->method('deleteRecord')->willReturnCallback(function ($id) use (&$deleted): bool {
            $deleted[] = (int)$id;
            return true;
        });
        $service = $this->createService($this->createMock(PDO::class), $dnsRecord, $backend);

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
