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
            // A serial that is not a real date still runs through the date branch and
            // keeps growing; it must not leave the 32-bit unsigned range.
            'Wraps at the 32-bit ceiling' => [4294967295, 1],
        ];
    }

    #[DataProvider('largeSerialProvider')]
    public function testGetNextSerialStaysWithin32Bits($currentSerial): void
    {
        $next = $this->soaRecordManager->getNextSerial($currentSerial);

        $this->assertLessThanOrEqual(
            SOARecordManager::MAX_SERIAL,
            (float)$next,
            sprintf('serial %s produced %s, which exceeds the 32-bit unsigned range', $currentSerial, $next)
        );
    }

    public static function largeSerialProvider(): array
    {
        return [
            'signed 32-bit maximum' => [2147483647],
            'just below the ceiling' => [4294967290],
            'at the ceiling' => [4294967295],
            'plausible future date serial' => [4294123100],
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

    public function testExpandSerialPlaceholderUsesCurrentSerial(): void
    {
        $newContent = 'ns1.example.com hostmaster.example.com [SERIAL] 7200 1800 1209600 86400';
        $oldContent = 'ns1.example.com hostmaster.example.com 2026052405 7200 1800 1209600 86400';

        $result = SOARecordManager::expandSerialPlaceholder($newContent, $oldContent);

        // Substitute with the EXISTING serial so the post-write updateSOASerial() bump preserves monotonicity.
        $this->assertSame(
            'ns1.example.com hostmaster.example.com 2026052405 7200 1800 1209600 86400',
            $result
        );
    }

    public function testExpandSerialPlaceholderFallsBackWhenOldContentIsEmpty(): void
    {
        $newContent = 'ns1.example.com hostmaster.example.com [SERIAL] 7200 1800 1209600 86400';
        $expectedPrefix = date('Ymd');

        $result = SOARecordManager::expandSerialPlaceholder($newContent, '');

        $this->assertStringContainsString(' ' . $expectedPrefix . '00 ', $result);
        $this->assertStringNotContainsString('[SERIAL]', $result);
    }

    public function testExpandSerialPlaceholderFallsBackWhenOldSerialIsNonNumeric(): void
    {
        $newContent = 'ns1.example.com hostmaster.example.com [SERIAL] 7200 1800 1209600 86400';
        $oldContent = 'ns1.example.com hostmaster.example.com bogus 7200 1800 1209600 86400';
        $expectedPrefix = date('Ymd');

        $result = SOARecordManager::expandSerialPlaceholder($newContent, $oldContent);

        $this->assertStringContainsString(' ' . $expectedPrefix . '00 ', $result);
        $this->assertStringNotContainsString('[SERIAL]', $result);
    }

    public function testExpandSerialPlaceholderIsNoOpWhenSerialIsNotPlaceholder(): void
    {
        $newContent = 'ns1.example.com hostmaster.example.com 2026052410 7200 1800 1209600 86400';
        $oldContent = 'ns1.example.com hostmaster.example.com 2026052405 7200 1800 1209600 86400';

        $result = SOARecordManager::expandSerialPlaceholder($newContent, $oldContent);

        $this->assertSame($newContent, $result);
    }

    public static function unixtimeOldContentProvider(): array
    {
        return [
            'no old serial' => [''],
            'smaller old serial' => ['ns1.example.com hostmaster.example.com 5 7200 1800 1209600 86400'],
        ];
    }

    #[DataProvider('unixtimeOldContentProvider')]
    public function testExpandUnixtimePlaceholderResolvesToCurrentTime(string $oldContent): void
    {
        $newContent = 'ns1.example.com hostmaster.example.com [UNIXTIME] 7200 1800 1209600 86400';

        $before = time();
        $result = SOARecordManager::expandSerialPlaceholder($newContent, $oldContent);
        $after = time();

        $serial = (int)SOARecordManager::getSOASerial($result);
        $this->assertGreaterThanOrEqual($before, $serial);
        $this->assertLessThanOrEqual($after, $serial);
    }

    public function testExpandUnixtimePlaceholderNeverLowersDateBasedSerial(): void
    {
        // A YYYYMMDDNN serial is numerically larger than the current Unix time;
        // dropping to it would stop zone transfers (RFC 1982).
        $newContent = 'ns1.example.com hostmaster.example.com [UNIXTIME] 7200 1800 1209600 86400';
        $oldContent = 'ns1.example.com hostmaster.example.com 2026052405 7200 1800 1209600 86400';

        $result = SOARecordManager::expandSerialPlaceholder($newContent, $oldContent);

        $this->assertSame(
            'ns1.example.com hostmaster.example.com 2026052405 7200 1800 1209600 86400',
            $result
        );
    }

    public function testExpandCounterPlaceholderUsesCurrentSerial(): void
    {
        $newContent = 'ns1.example.com hostmaster.example.com [COUNTER] 7200 1800 1209600 86400';
        $oldContent = 'ns1.example.com hostmaster.example.com 41 7200 1800 1209600 86400';

        $result = SOARecordManager::expandSerialPlaceholder($newContent, $oldContent);

        // Like [SERIAL]: keep the existing value; the post-write updateSOASerial() bump adds one.
        $this->assertSame(
            'ns1.example.com hostmaster.example.com 41 7200 1800 1209600 86400',
            $result
        );
    }

    public function testExpandCounterPlaceholderStartsAtOneWithoutOldSerial(): void
    {
        $newContent = 'ns1.example.com hostmaster.example.com [COUNTER] 7200 1800 1209600 86400';

        $result = SOARecordManager::expandSerialPlaceholder($newContent, '');

        $this->assertSame(
            'ns1.example.com hostmaster.example.com 1 7200 1800 1209600 86400',
            $result
        );
    }

    public function testExpandSerialPlaceholderIgnoresLowercaseUnixtime(): void
    {
        $newContent = 'ns1.example.com hostmaster.example.com [unixtime] 7200 1800 1209600 86400';
        $oldContent = 'ns1.example.com hostmaster.example.com 2026052405 7200 1800 1209600 86400';

        $result = SOARecordManager::expandSerialPlaceholder($newContent, $oldContent);

        $this->assertSame($newContent, $result);
    }

    public function testExpandSerialPlaceholderOnlyReplacesSerialField(): void
    {
        // [SERIAL] appearing in primary NS / hostmaster is left alone here - the validator catches it.
        $newContent = '[NS1] hostmaster.example.com [SERIAL] 7200 1800 1209600 86400';
        $oldContent = 'ns1.example.com hostmaster.example.com 2026052405 7200 1800 1209600 86400';

        $result = SOARecordManager::expandSerialPlaceholder($newContent, $oldContent);

        $this->assertSame(
            '[NS1] hostmaster.example.com 2026052405 7200 1800 1209600 86400',
            $result
        );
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
