<?php

namespace Poweradmin\Tests\Unit\Dns;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\Dns\SOARecordManager;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use PDO;
use TestHelpers\FakeConfiguration;
use TestHelpers\SqliteDnsBackendTestCase;

class SOARecordManagerTest extends SqliteDnsBackendTestCase
{

    private PDO $db;
    private SqlDnsBackendProvider $backendProvider;
    private $soaRecordManager;

    protected function setUp(): void
    {
        $this->db = $this->sqliteRecordsDb([
            [1, 1, 'example.com', 'SOA', 'ns1.example.com. hostmaster.example.com. 2023060100 28800 7200 604800 86400'],
        ]);
        $this->backendProvider = new SqlDnsBackendProvider($this->db, new FakeConfiguration());
        $this->soaRecordManager = new SOARecordManager($this->backendProvider);
    }

    public function testGetSOARecordReadsThroughTheBackend(): void
    {
        $this->assertSame(
            'ns1.example.com. hostmaster.example.com. 2023060100 28800 7200 604800 86400',
            $this->soaRecordManager->getSOARecord(1)
        );
        $this->assertSame('', $this->soaRecordManager->getSOARecord(2));
    }

    public function testUpdateSOASerialBumpsTheStoredRecord(): void
    {
        $this->assertTrue($this->soaRecordManager->updateSOASerial(1));

        $serial = SOARecordManager::getSOASerial($this->backendProvider->getSOARecord(1));
        $this->assertNotSame('2023060100', $serial);
        $this->assertGreaterThan(2023060100, (int)$serial);
    }

    #[TestWith(['  '])]
    #[TestWith(["\t"])]
    public function testUpdateSOASerialRaisesOnlyTheSerialWhateverTheSpacing(string $separator): void
    {
        $fields = ['ns1.example.com.', 'hostmaster.example.com.', '2023060100', '28800', '7200', '604800', '86400'];
        $this->db->prepare("UPDATE records SET content = ? WHERE domain_id = 1 AND type = 'SOA'")->execute([implode($separator, $fields)]);

        $previous = 2023060100;
        for ($bump = 0; $bump < 2; $bump++) {
            $this->assertTrue($this->soaRecordManager->updateSOASerial(1));

            $stored = explode(' ', $this->backendProvider->getSOARecord(1));
            $this->assertCount(7, $stored);
            $this->assertGreaterThan($previous, (int)$stored[2]);
            $previous = (int)$stored[2];
            $this->assertSame(array_replace($fields, [2 => $stored[2]]), $stored);
        }
    }

    public function testUpdateSOASerialFailsWithoutSoaRecord(): void
    {
        $this->assertFalse($this->soaRecordManager->updateSOASerial(2));
    }

    public function testUpdateSOARecordRewritesContentAndKeepsStoredTtl(): void
    {
        $content = 'ns2.example.com. admin.example.com. 2024010101 7200 3600 1209600 300';

        $this->assertTrue($this->soaRecordManager->updateSOARecord(1, $content));

        $row = $this->db->query("SELECT content, ttl FROM records WHERE domain_id = 1 AND type = 'SOA'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($content, $row['content']);
        $this->assertSame(3600, (int)$row['ttl']);
    }

    public function testUpdateSOARecordDelegatesToTheBackend(): void
    {
        $content = 'ns2.example.com. admin.example.com. 2024010101 7200 3600 1209600 300';

        $backend = $this->createMock(DnsBackendProviderInterface::class);
        $backend->expects($this->once())
            ->method('replaceSoaContent')
            ->with(7, $content)
            ->willReturn(false);

        $manager = new SOARecordManager($backend);

        $this->assertFalse($manager->updateSOARecord(7, $content));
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

    #[DataProvider('unparseableDateSerialProvider')]
    public function testGetNextSerialNeverGoesBackwardsForASerialWithoutARealDate(int $currentSerial): void
    {
        $next = (int)$this->soaRecordManager->getNextSerial($currentSerial);

        // RFC 1982: greater than the input whatever today's date is
        $diff = ($next - $currentSerial) & 0xFFFFFFFF;
        $this->assertTrue($diff > 0 && $diff < 0x80000000, sprintf('serial %d produced %d', $currentSerial, $next));
    }

    public static function unparseableDateSerialProvider(): array
    {
        return [
            'month 11, day 99' => [2026119999],
            'invalid month' => [2026139999],
            'future date past the signed range' => [2147483699],
        ];
    }

    #[DataProvider('futureUnparseableSerialProvider')]
    public function testGetNextSerialBumpsAFutureSerialWithoutARealDateByOne(int $currentSerial): void
    {
        $this->assertSame($currentSerial + 1, (int)$this->soaRecordManager->getNextSerial($currentSerial));
    }

    public static function futureUnparseableSerialProvider(): array
    {
        return [
            'month 13 far in the future' => [4000139999],
            'future date past the signed range' => [2147483699],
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
            ->setConstructorArgs([$this->backendProvider])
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
        // A zone whose calendar date differs from UTC; the threshold of 11 leaves an hour of margin
        $now = time();
        $tz = (int)gmdate('G', $now) >= 11 ? 'Etc/GMT-14' : 'Etc/GMT+12';

        try {
            date_default_timezone_set($tz);
            $before = (new \DateTimeImmutable('now', new \DateTimeZone($tz)))->format('Ymd');
            $result = (string)$this->soaRecordManager->getNextSerial('2020010100');
            $after = (new \DateTimeImmutable('now', new \DateTimeZone($tz)))->format('Ymd');

            $this->assertMatchesRegularExpression('/^20\d{6}00$/', $result);
            $this->assertContains(substr($result, 0, 8), [$before, $after]);
            $this->assertNotSame(gmdate('Ymd', $now), substr($result, 0, 8));
            $this->assertSame('2099010101', $this->soaRecordManager->getNextSerial('2099010100'));
        } finally {
            date_default_timezone_set($originalTz);
        }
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

        $dateBefore = (new \DateTimeImmutable())->format('Ymd');
        $result = SOARecordManager::expandSerialPlaceholder($newContent, '');

        $this->assertMatchesRegularExpression('/ 20\d{6}00 7200 /', $result);
        $this->assertContains(substr($result, strpos($result, ' 20') + 1, 8), [$dateBefore, (new \DateTimeImmutable())->format('Ymd')]);
        $this->assertStringNotContainsString('[SERIAL]', $result);
    }

    public function testExpandSerialPlaceholderFallsBackWhenOldSerialIsNonNumeric(): void
    {
        $newContent = 'ns1.example.com hostmaster.example.com [SERIAL] 7200 1800 1209600 86400';
        $oldContent = 'ns1.example.com hostmaster.example.com bogus 7200 1800 1209600 86400';

        $dateBefore = (new \DateTimeImmutable())->format('Ymd');
        $result = SOARecordManager::expandSerialPlaceholder($newContent, $oldContent);

        $this->assertMatchesRegularExpression('/ 20\d{6}00 7200 /', $result);
        $this->assertContains(substr($result, strpos($result, ' 20') + 1, 8), [$dateBefore, (new \DateTimeImmutable())->format('Ymd')]);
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
}
