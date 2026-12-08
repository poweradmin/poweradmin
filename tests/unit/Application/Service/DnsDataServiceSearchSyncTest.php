<?php

namespace Poweradmin\Tests\Unit\Application\Service;

use PDO;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\DnsDataService;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Infrastructure\Configuration\ConfigurationInterface;

/**
 * In API backend mode the search rows carry local zone ids, so a search run before the
 * first zone sync (empty zones table) must sync first or its Edit links get zone id 0.
 */
class DnsDataServiceSearchSyncTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_templ_id INTEGER, comment TEXT, zone_name TEXT, zone_type TEXT, zone_master TEXT)');
        $this->db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, fullname TEXT)');
        $this->db->exec('CREATE TABLE zones_groups (id INTEGER PRIMARY KEY, domain_id INTEGER, group_id INTEGER)');
        $this->db->exec('CREATE TABLE api_key_zones (id INTEGER PRIMARY KEY, api_key_id INTEGER, zone_id INTEGER)');
        $this->db->exec('CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL, value_type TEXT NOT NULL DEFAULT \'string\')');
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function service(int $expectedSyncs): DnsDataService
    {
        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->expects($this->exactly($expectedSyncs))->method('getZones')->willReturn([
            ['id' => 0, 'name' => 'example.com', 'type' => 'MASTER', 'master' => '', 'account' => ''],
        ]);
        // The rows only carry local zone ids when the zones table is filled before the search reads it
        $backend->method('searchDnsData')->willReturnCallback(function (): array {
            $this->assertSame(1, $this->zoneCount());
            return ['zones' => [], 'records' => [], 'comments' => []];
        });
        $config = $this->createMock(ConfigurationInterface::class);
        $config->method('get')->willReturnCallback(fn(string $group, string $key, mixed $default = null): mixed => $default);

        return new DnsDataService($backend, $this->db, $config);
    }

    private function zoneCount(): int
    {
        return (int)$this->db->query('SELECT COUNT(*) FROM zones')->fetchColumn();
    }

    public function testRecordSearchSyncsAnEmptyZonesTableFirst(): void
    {
        $this->service(1)->searchRecords(['query' => 'www', 'zones' => false, 'records' => true, 'type_filter' => '', 'content_filter' => ''], 'all', 'name', 'ASC', false, 10, false, 1);

        $this->assertSame(1, $this->zoneCount());
    }

    public function testZoneSearchSyncsAnEmptyZonesTableFirst(): void
    {
        $this->service(1)->searchZones(['query' => 'example', 'zones' => true, 'records' => false], 'all', 'name', 'ASC', 10, false, 1);

        $this->assertSame(1, $this->zoneCount());
    }

    public function testASecondSearchInTheSameSessionDoesNotSyncAgain(): void
    {
        $service = $this->service(1);
        $params = ['query' => 'www', 'zones' => false, 'records' => true, 'type_filter' => '', 'content_filter' => ''];
        $service->searchRecords($params, 'all', 'name', 'ASC', false, 10, false, 1);
        $service->searchRecords($params, 'all', 'name', 'ASC', false, 10, false, 1);

        $this->assertSame(1, $this->zoneCount());
    }
}
