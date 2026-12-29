<?php

namespace Poweradmin\Tests\Unit\Domain\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\ReverseRecordCreator;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use TestHelpers\SqliteIntegrationTestCase;

class ReverseRecordCreatorCreateTest extends SqliteIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER, ordername TEXT, auth INTEGER)');
    }

    #[DataProvider('sameHostnames')]
    public function testAPtrToTheSameHostnameIsRefusedAsADuplicate(string $stored, string $name): void
    {
        $this->storePtr($stored);

        $result = $this->createPtr($name, false);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('already exists', $result['message']);
    }

    public static function sameHostnames(): array
    {
        return [
            'stored with capitals' => ['Host.Example.com', 'host'],
            'entered with capitals' => ['host.example.com', 'HOST'],
            'stored with a trailing dot' => ['host.example.com.', 'host'],
            'identical' => ['host.example.com', 'host'],
        ];
    }

    public function testAPtrToAnotherHostnameIsStillAddedWithAWarning(): void
    {
        $this->storePtr('Other.example.com');

        $result = $this->createPtr('host', true);

        $this->assertTrue($result['success']);
        $this->assertSame('warning', $result['type']);
        $this->assertStringContainsString('Other.example.com', $result['message']);
    }

    private function storePtr(string $content): void
    {
        $this->db->prepare("INSERT INTO records (domain_id, name, type, content) VALUES (42, '10.2.0.192.in-addr.arpa', 'PTR', ?)")->execute([$content]);
    }

    private function createPtr(string $name, bool $written): array
    {
        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(fn($group, $key, $default = null) => match ("$group.$key") {
            'interface.add_reverse_record' => true,
            'database.type' => 'sqlite',
            default => $default,
        });
        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $domains->method('getDomainNameById')->willReturn('example.com');
        $domains->method('getDomainType')->willReturn('MASTER');
        $records = $this->createMock(RecordManagerInterface::class);
        $records->expects($written ? $this->once() : $this->never())->method('addRecord')->willReturn(true);

        return (new ReverseRecordCreator($this->db, $config, $this->createMock(LegacyLogger::class), $domains, $records))
            ->createReverseRecord($name, 'A', '192.0.2.10', 1, 3600, 0);
    }
}
