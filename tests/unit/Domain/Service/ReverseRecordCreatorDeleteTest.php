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

class ReverseRecordCreatorDeleteTest extends TestCase
{
    private const PTR_NAME = '10.2.0.192.in-addr.arpa';

    private array $session = [];

    protected function setUp(): void
    {
        // Without a user the permission check runs no query of its own
        $this->session = $_SESSION ?? [];
        unset($_SESSION['userid']);
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session;
    }

    #[DataProvider('otherHosts')]
    public function testSqlReverseLookupLeavesAnotherHost(string $host, string $other): void
    {
        $rows = "(11, 1, '" . self::PTR_NAME . "', 'PTR', '$other')";

        $this->assertSame([], $this->attemptedDeletes($rows, 'deleteReverseRecord', 'A', '192.0.2.10', $host));
    }

    #[DataProvider('otherHosts')]
    public function testSqlForwardLookupLeavesAnotherHost(string $host, string $other): void
    {
        $rows = "(21, 2, '$other', 'A', '192.0.2.10')";

        $this->assertSame([], $this->attemptedDeletes($rows, 'deleteForwardRecord', self::PTR_NAME, $host));
    }

    public function testSqlReverseLookupPicksTheExactHost(): void
    {
        $rows = "(11, 1, '" . self::PTR_NAME . "', 'PTR', 'host.example.com.other.net'),"
            . " (12, 1, '" . self::PTR_NAME . "', 'PTR', 'host.example.com')";

        $this->assertSame([12], $this->attemptedDeletes($rows, 'deleteReverseRecord', 'A', '192.0.2.10', 'host.example.com'));
    }

    public function testSqlForwardLookupPicksTheExactHost(): void
    {
        $rows = "(21, 2, 'host.example.com.other.net', 'A', '192.0.2.10'), (22, 3, 'host.example.com', 'A', '192.0.2.10')";

        $this->assertSame([22], $this->attemptedDeletes($rows, 'deleteForwardRecord', self::PTR_NAME, 'host.example.com'));
    }

    #[DataProvider('sameHost')]
    public function testSqlReverseLookupFindsTheHostHoweverItIsWritten(string $stored, string $host): void
    {
        $rows = "(31, 1, '" . self::PTR_NAME . "', 'PTR', '$stored')";

        $this->assertSame([31], $this->attemptedDeletes($rows, 'deleteReverseRecord', 'A', '192.0.2.10', $host));
    }

    #[DataProvider('sameForwardHost')]
    public function testSqlForwardLookupFindsTheHostHoweverItIsWritten(string $stored, string $target): void
    {
        $rows = "(32, 2, '$stored', 'A', '192.0.2.10')";

        $this->assertSame([32], $this->attemptedDeletes($rows, 'deleteForwardRecord', self::PTR_NAME, $target));
    }

    /**
     * @return array<string, list<string>>
     */
    public static function otherHosts(): array
    {
        return [
            'longer name' => ['host.example.com', 'host.example.com.other.net'],
            'underscore' => ['my_host.example.com', 'myxhost.example.com.'],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function sameHost(): array
    {
        return [
            'trailing dot stored' => ['host.example.com.', 'host.example.com'],
            'trailing dot given' => ['host.example.com', 'host.example.com.'],
            'capitals stored' => ['Host.Example.com', 'host.example.com'],
            'capitals given' => ['host.example.com', 'Host.Example.com'],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function sameForwardHost(): array
    {
        return [
            'trailing dot stored' => ['host.example.com.', 'host.example.com'],
            'trailing dot given' => ['host.example.com', 'host.example.com.'],
            'capitals given' => ['host.example.com', 'Host.Example.com.'],
        ];
    }

    public function testApiReverseLookupLeavesALongerName(): void
    {
        $records = [
            ['id' => 41, 'name' => self::PTR_NAME, 'content' => 'host.example.com.other.net'],
            ['id' => 42, 'name' => self::PTR_NAME, 'content' => 'host.example.com'],
        ];

        $this->assertSame([42], $this->apiDeletes($records, [], 'deleteReverseRecord', 'A', '192.0.2.10', 'host.example.com'));
    }

    public function testApiForwardLookupLeavesALongerName(): void
    {
        $records = [
            ['id' => 51, 'type' => 'A', 'name' => 'host.example.com.other.net', 'content' => '192.0.2.10', 'domain_id' => 1],
            ['id' => 52, 'type' => 'A', 'name' => 'host.example.com', 'content' => '192.0.2.10', 'domain_id' => 2],
        ];

        $this->assertSame([52], $this->apiDeletes([], $records, 'deleteForwardRecord', self::PTR_NAME, 'host.example.com'));
    }

    #[DataProvider('sameHost')]
    public function testApiReverseLookupFindsTheHostHoweverItIsWritten(string $stored, string $host): void
    {
        $records = [['id' => 61, 'name' => self::PTR_NAME, 'content' => $stored]];

        $this->assertSame([61], $this->apiDeletes($records, [], 'deleteReverseRecord', 'A', '192.0.2.10', $host));
    }

    #[DataProvider('sameHost')]
    public function testApiForwardLookupFindsTheHostHoweverItIsWritten(string $stored, string $target): void
    {
        $records = [['id' => 62, 'type' => 'A', 'name' => $stored, 'content' => '192.0.2.10', 'domain_id' => 2]];

        $this->assertSame([62], $this->apiDeletes([], $records, 'deleteForwardRecord', self::PTR_NAME, $target));
    }

    /**
     * @return list<int>
     */
    private function apiDeletes(array $zoneRecords, array $searchRecords, string $method, string ...$arguments): array
    {
        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('getRecordsByZoneId')->willReturn($zoneRecords);
        // PowerDNS holds names in lower case and some of its backends search them case-sensitively
        $backend->method('searchDnsData')->willReturnCallback(
            fn(string $query): array => ['records' => $query === strtolower($query) ? $searchRecords : []]
        );

        $attempted = [];
        $dnsRecord = $this->createMock(DnsRecord::class);
        $dnsRecord->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $dnsRecord->method('deleteRecord')->willReturnCallback(function ($id) use (&$attempted): bool {
            $attempted[] = (int)$id;
            return true;
        });

        $this->createService($this->createMock(PDO::class), $dnsRecord, $backend)->$method(...$arguments);

        return $attempted;
    }

    private function createConfig(): ConfigurationManager
    {
        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(fn($group, $key, $default = null) => $key === 'type' ? 'sqlite' : $default);

        return $config;
    }

    private function createService(PDO $db, DnsRecord $dnsRecord, ?DnsBackendProvider $backend = null): ReverseRecordCreator
    {
        return new ReverseRecordCreator($db, $this->createConfig(), $this->createMock(LegacyLogger::class), $dnsRecord, null, $backend);
    }

    /**
     * Runs the lookup against SQLite and returns the ids it went on to delete
     *
     * @return list<int>
     */
    private function attemptedDeletes(string $rows, string $method, string ...$arguments): array
    {
        $sqlite = new PDO('sqlite::memory:');
        $sqlite->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT)');
        $sqlite->exec("INSERT INTO records (id, domain_id, name, type, content) VALUES $rows");

        $attempted = [];
        $details = $this->createMock(PDOStatement::class);
        $details->method('execute')->willReturnCallback(function (array $params) use (&$attempted): bool {
            $attempted[] = (int)$params[':id'];
            return true;
        });
        $details->method('fetch')->willReturn(false);

        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturnCallback(
            fn(string $sql): PDOStatement => str_contains($sql, 'WHERE id = :id') ? $details : $sqlite->prepare($sql)
        );

        $this->createService($db, $this->createMock(DnsRecord::class))->$method(...$arguments);

        return $attempted;
    }
}
