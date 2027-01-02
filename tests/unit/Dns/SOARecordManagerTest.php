<?php

namespace Poweradmin\Tests\Unit\Dns;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\Dns\SOARecordManager;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use PDO;

class SOARecordManagerTest extends TestCase
{
    private $dbMock;
    private $configMock;
    private $soaRecordManager;

    protected function setUp(): void
    {
        $this->dbMock = $this->createMock(PDO::class);
        $this->configMock = $this->createMock(ConfigurationManager::class);
        $this->soaRecordManager = new SOARecordManager($this->dbMock, $this->configMock);
    }

    #[TestWith(['  '])]
    #[TestWith(["\t"])]
    public function testUpdateSOASerialRaisesOnlyTheSerialWhateverTheSpacing(string $separator): void
    {
        $fields = ['ns1.example.com.', 'hostmaster.example.com.', '2023060100', '28800', '7200', '604800', '86400'];
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT)');
        $db->prepare("INSERT INTO records (domain_id, name, type, content) VALUES (1, 'example.com', 'SOA', ?)")->execute([implode($separator, $fields)]);
        $manager = new SOARecordManager($db, $this->configMock);

        $previous = 2023060100;
        for ($bump = 0; $bump < 2; $bump++) {
            $this->assertTrue($manager->updateSOASerial(1));

            $stored = explode(' ', $manager->getSOARecord(1));
            $this->assertCount(7, $stored);
            $this->assertGreaterThan($previous, (int)$stored[2]);
            $previous = (int)$stored[2];
            $this->assertSame(array_replace($fields, [2 => $stored[2]]), $stored);
        }
    }

    #[DataProvider('soaSerialProvider')]
    public function testGetSOASerial(string $soaRec, ?string $expected): void
    {
        $this->assertEquals($expected, SOARecordManager::getSOASerial($soaRec));
    }

    public static function soaSerialProvider(): array
    {
        return [
            'Valid SOA record' => ['ns1.example.com. hostmaster.example.com. 2023060100 28800 7200 604800 86400', '2023060100'],
            'SOA record with missing parts' => ['ns1.example.com. hostmaster.example.com.', null],
            'Empty SOA record' => ['', null],
            'Double spaces' => ['ns1.example.com.  hostmaster.example.com.  2023060100 28800 7200 604800 86400', '2023060100'],
            'Tabs' => ["ns1.example.com.\thostmaster.example.com.\t2023060100\t28800 7200 604800 86400", '2023060100'],
            'Leading and trailing spaces' => [' ns1.example.com. hostmaster.example.com. 2023060100 28800 7200 604800 86400 ', '2023060100'],
        ];
    }

    #[DataProvider('setSOASerialProvider')]
    public function testSetSOASerial(string $soaRec, string $serial, string $expected): void
    {
        $this->assertEquals($expected, SOARecordManager::setSOASerial($soaRec, $serial));
    }

    public static function setSOASerialProvider(): array
    {
        return [
            'Set new serial' => [
                'ns1.example.com. hostmaster.example.com. 2023060100 28800 7200 604800 86400',
                '2023060101',
                'ns1.example.com. hostmaster.example.com. 2023060101 28800 7200 604800 86400'
            ],
            'Set same serial' => [
                'ns1.example.com. hostmaster.example.com. 2023060100 28800 7200 604800 86400',
                '2023060100',
                'ns1.example.com. hostmaster.example.com. 2023060100 28800 7200 604800 86400'
            ],
            'Double spaces' => [
                'ns1.example.com.  hostmaster.example.com.  2023060100 28800 7200 604800 86400',
                '2023060101',
                'ns1.example.com. hostmaster.example.com. 2023060101 28800 7200 604800 86400'
            ],
            'Tabs' => [
                "ns1.example.com.\thostmaster.example.com.\t2023060100\t28800 7200 604800 86400",
                '2023060101',
                'ns1.example.com. hostmaster.example.com. 2023060101 28800 7200 604800 86400'
            ],
            'Missing serial' => ['ns1.example.com. hostmaster.example.com.', '2023060101', 'ns1.example.com. hostmaster.example.com. 2023060101'],
        ];
    }

    #[DataProvider('nextDateProvider')]
    public function testGetNextDate(string $currentDate, string $expected): void
    {
        $this->assertEquals($expected, SOARecordManager::getNextDate($currentDate));
    }

    public static function nextDateProvider(): array
    {
        return [
            'Normal date' => ['20230601', '20230602'],
            'Month end' => ['20230630', '20230701'],
            'Year end' => ['20231231', '20240101'],
        ];
    }

    #[DataProvider('nextSerialProvider')]
    public function testGetNextSerial($currentSerial, $expected): void
    {
        $this->assertEquals($expected, $this->soaRecordManager->getNextSerial($currentSerial));
    }

    public static function nextSerialProvider(): array
    {
        return [
            'Autoserial' => [0, 0],
            'Not date based serial' => [123456, 123457],
            'Reset serial at limit' => [1979999999, 1],
        ];
    }

    public function testGetUpdatedSOARecord(): void
    {
        $soaRec = 'ns1.example.com. hostmaster.example.com. 2023060100 28800 7200 604800 86400';
        $expectedNewRec = 'ns1.example.com. hostmaster.example.com. 2023060101 28800 7200 604800 86400';

        // Mock getNextSerial to return a specific value
        $soaManagerMock = $this->getMockBuilder(SOARecordManager::class)
            ->setConstructorArgs([$this->dbMock, $this->configMock])
            ->onlyMethods(['getNextSerial'])
            ->getMock();

        $soaManagerMock->expects($this->once())
            ->method('getNextSerial')
            ->with('2023060100')
            ->willReturn('2023060101');

        $this->assertEquals($expectedNewRec, $soaManagerMock->getUpdatedSOARecord($soaRec));
    }

    public function testGetUpdatedSOARecordWithEmptyInput(): void
    {
        $this->assertEquals('', $this->soaRecordManager->getUpdatedSOARecord(''));
    }

    public function testGetNextSerialUsesBootstrapTimezone(): void
    {
        $originalTz = date_default_timezone_get();

        // Simulate bootstrap setting the timezone before getNextSerial is called
        date_default_timezone_set('Pacific/Auckland');
        $expectedDate = date('Ymd');

        // getNextSerial relies on the globally set timezone (set at bootstrap)
        $result = $this->soaRecordManager->getNextSerial('2020010100');

        $this->assertStringStartsWith($expectedDate, (string)$result);

        date_default_timezone_set($originalTz);
    }

    public function testUpdateSoaRecordOfAViewVariantWritesTheSoaUnderTheApexName(): void
    {
        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(true);
        $backend->method('getZoneNameById')->willReturn('example.com..internal');
        $this->configMock->method('get')->willReturn(86400);

        $content = 'ns1.example.com. hostmaster.example.com. 2026102301 28800 7200 604800 86400';
        $backend->expects($this->once())
            ->method('addRecord')
            ->with(1, 'example.com', 'SOA', $content, 86400, 0)
            ->willReturn(true);

        $manager = new SOARecordManager($this->dbMock, $this->configMock, $backend);
        $this->assertTrue($manager->updateSOARecord(1, $content));
    }
}
