<?php

namespace Poweradmin\Tests\Unit\Domain\Service;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Utility\DomainUtility;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Service\BatchReverseRecordCreator;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\DnsValidation\IPAddressValidator;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use PDO;
use Poweradmin\Infrastructure\Logger\LegacyLogger;

class BatchReverseRecordCreatorTest extends TestCase
{
    private function createService(
        ?DomainRepositoryInterface $domainRepository = null,
        ?RecordManagerInterface $recordManager = null,
        ?ConfigurationManager $config = null,
        ?RecordRepositoryInterface $recordRepository = null,
        ?\Closure $zoneEditCheck = null
    ): BatchReverseRecordCreator {
        $db = $this->createMock(PDO::class);
        $logger = $this->createMock(LegacyLogger::class);

        if ($config === null) {
            $config = $this->createMock(ConfigurationManager::class);
            $config->method('get')->willReturnCallback(function ($group, $key, $default = null) {
                if ($group === 'interface' && $key === 'add_reverse_record') {
                    return true;
                }
                if ($group === 'dns' && $key === 'prevent_duplicate_ptr') {
                    return true;
                }
                return $default;
            });
        }

        if ($domainRepository === null) {
            $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        }

        if ($recordManager === null) {
            $recordManager = $this->createMock(RecordManagerInterface::class);
        }

        $ipValidator = new IPAddressValidator();

        return new BatchReverseRecordCreator($db, $config, $logger, $domainRepository, $recordManager, $ipValidator, $recordRepository, $zoneEditCheck);
    }

    public function testCreateIPv6NetworkGeneratesCorrectPtrNames(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);

        $createdRecords = [];

        $domainRepository->method('getBestMatchingZoneIdFromName')
            ->willReturn(42);

        $recordManager->method('addRecord')
            ->willReturnCallback(function ($zoneId, $name, $type, $content, $ttl, $prio) use (&$createdRecords) {
                $createdRecords[] = ['name' => $name, 'content' => $content];
                return true;
            });

        $recordRepo = $this->createMock(RecordRepositoryInterface::class);
        $recordRepo->method('hasPtrRecord')->willReturn(false);

        $service = $this->createService($domainRepository, $recordManager, null, $recordRepo);

        $result = $service->createIPv6Network(
            '2001:db8:1:1',
            'host-',
            'example.com',
            '1',
            3600,
            0,
            '',
            '',
            5,
            false
        );

        $this->assertTrue($result['success']);

        // Verify nibble expansion is correct for ::1
        $firstRecord = $createdRecords[0];
        $this->assertEquals(
            '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.1.0.0.0.1.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa',
            $firstRecord['name']
        );
        $this->assertEquals('host-1.example.com', $firstRecord['content']);

        // Verify multi-digit hex (::ff at index 255 would be tested with count 256+)
        // For now, verify ::2 has correct expansion
        $secondRecord = $createdRecords[1];
        $this->assertEquals(
            '2.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.1.0.0.0.1.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa',
            $secondRecord['name']
        );
    }

    public function testCreateIPv6NetworkRejectsInvalidPrefix(): void
    {
        $service = $this->createService();

        $result = $service->createIPv6Network(
            'invalid-prefix',
            '',
            'example.com',
            '1',
            3600
        );

        $this->assertFalse($result['success']);
    }

    public function testCreateIPv6NetworkReturnsErrorWhenNoReverseZone(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')
            ->willReturn(-1);

        $service = $this->createService($domainRepository);

        $result = $service->createIPv6Network(
            '2001:db8:1:1',
            '',
            'example.com',
            '1',
            3600
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('reverse zone', $result['message']);
    }

    public function testCreateIPv6NetworkSkipsNetworkAddress(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')
            ->willReturn(42);

        $addedNames = [];
        $recordManager->method('addRecord')
            ->willReturnCallback(function ($zoneId, $name, $type, $content, $ttl, $prio) use (&$addedNames) {
                $addedNames[] = $name;
                return true;
            });

        $recordRepo = $this->createMock(RecordRepositoryInterface::class);
        $recordRepo->method('hasPtrRecord')->willReturn(false);

        $service = $this->createService($domainRepository, $recordManager, null, $recordRepo);

        $result = $service->createIPv6Network(
            '2001:db8:1:1',
            '',
            'example.com',
            '1',
            3600,
            0,
            '',
            '',
            3,
            false
        );

        $this->assertTrue($result['success']);
        // Count 3 means indices 0,1,2 - but 0 is skipped, so 2 records created
        $this->assertCount(2, $addedNames);

        // Verify ::0 (network address) PTR is NOT in the created records
        $networkPtr = '0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.1.0.0.0.1.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa';
        $this->assertNotContains($networkPtr, $addedNames);
    }

    public function testCreateIPv6NetworkRespectsCountLimit(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')
            ->willReturn(42);

        $addCount = 0;
        $recordManager->method('addRecord')
            ->willReturnCallback(function () use (&$addCount) {
                $addCount++;
                return true;
            });

        $recordRepo = $this->createMock(RecordRepositoryInterface::class);
        $recordRepo->method('hasPtrRecord')->willReturn(false);

        $service = $this->createService($domainRepository, $recordManager, null, $recordRepo);

        $result = $service->createIPv6Network(
            '2001:db8:1:1',
            '',
            'example.com',
            '1',
            3600,
            0,
            '',
            '',
            5000, // Exceeds 1000 limit
            false
        );

        $this->assertTrue($result['success']);
        // Should be capped at 1000 minus 1 (skipped network address) = 999
        $this->assertEquals(999, $addCount);
    }

    public function testCreateIPv6NetworkMatchingModeCreatesPtrPerAaaaRecord(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $domainRepository->method('getDomainIdByName')->willReturn(7);

        $created = [];
        $recordManager->method('addRecord')
            ->willReturnCallback(function ($zoneId, $name, $type, $content, $ttl, $prio) use (&$created) {
                $created[] = ['name' => $name, 'content' => $content, 'ttl' => $ttl];
                return true;
            });

        $recordRepo = $this->createMock(RecordRepositoryInterface::class);
        $recordRepo->method('hasPtrRecord')->willReturn(false);
        // One AAAA inside the /64, one outside - only the first should yield a PTR.
        $recordRepo->method('getRecordsByDomainId')->willReturn([
            ['name' => 'host5.example.com', 'content' => '2001:db8:1:1::5', 'ttl' => 7200, 'prio' => 0],
            ['name' => 'other.example.com', 'content' => '2001:db8:2:2::9', 'ttl' => 7200, 'prio' => 0],
        ]);

        $service = $this->createService($domainRepository, $recordManager, null, $recordRepo);

        $result = $service->createIPv6Network(
            '2001:db8:1:1',
            'host-',
            'example.com',
            '1',
            3600,
            0,
            '',
            '',
            256,
            false,
            null,
            true // onlyMatchingRecords
        );

        $this->assertTrue($result['success']);
        $this->assertCount(1, $created);
        $this->assertEquals(
            '5.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.1.0.0.0.1.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa',
            $created[0]['name']
        );
        // PTR points back at the forward record's own hostname, not a generated host- name.
        $this->assertEquals('host5.example.com', $created[0]['content']);
    }

    public function testCreateIPv6NetworkMatchingModeReturnsErrorWhenNoMatches(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $domainRepository->method('getDomainIdByName')->willReturn(7);

        $addCount = 0;
        $recordManager->method('addRecord')->willReturnCallback(function () use (&$addCount) {
            $addCount++;
            return true;
        });

        $recordRepo = $this->createMock(RecordRepositoryInterface::class);
        // AAAA exists but lives in a different /64, so nothing matches.
        $recordRepo->method('getRecordsByDomainId')->willReturn([
            ['name' => 'other.example.com', 'content' => '2001:db8:2:2::9', 'ttl' => 7200, 'prio' => 0],
        ]);

        $service = $this->createService($domainRepository, $recordManager, null, $recordRepo);

        $result = $service->createIPv6Network(
            '2001:db8:1:1',
            '',
            'example.com',
            '1',
            3600,
            0,
            '',
            '',
            256,
            false,
            null,
            true
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('No AAAA records', $result['message']);
        $this->assertEquals(0, $addCount);
    }

    public function testCreateIPv6NetworkMatchingModeHonorsPtrTtlOverride(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $domainRepository->method('getDomainIdByName')->willReturn(7);

        $ttls = [];
        $recordManager->method('addRecord')
            ->willReturnCallback(function ($zoneId, $name, $type, $content, $ttl, $prio) use (&$ttls) {
                $ttls[] = $ttl;
                return true;
            });

        $recordRepo = $this->createMock(RecordRepositoryInterface::class);
        $recordRepo->method('hasPtrRecord')->willReturn(false);
        $recordRepo->method('getRecordsByDomainId')->willReturn([
            ['name' => 'host5.example.com', 'content' => '2001:db8:1:1::5', 'ttl' => 7200, 'prio' => 0],
        ]);

        $service = $this->createService($domainRepository, $recordManager, null, $recordRepo);

        $args = ['2001:db8:1:1', '', 'example.com', '1', 3600, 0, '', '', 256, false, null, true];

        // With an explicit matchingPtrTtl, the PTR uses it instead of the AAAA's TTL.
        $override = $service->createIPv6Network(...array_merge($args, [1800]));
        $this->assertTrue($override['success']);

        // With null, it falls back to the matched record's own TTL.
        $fallback = $service->createIPv6Network(...array_merge($args, [null]));
        $this->assertTrue($fallback['success']);

        $this->assertSame([1800, 7200], $ttls);
    }

    public function testCreateIPv6NetworkMatchingModeSkipsDuplicatePtr(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $domainRepository->method('getDomainIdByName')->willReturn(7);

        $addCount = 0;
        $recordManager->method('addRecord')->willReturnCallback(function () use (&$addCount) {
            $addCount++;
            return true;
        });

        $recordRepo = $this->createMock(RecordRepositoryInterface::class);
        $recordRepo->method('hasPtrRecord')->willReturn(true); // a PTR already exists
        $recordRepo->method('getRecordsByDomainId')->willReturn([
            ['name' => 'host5.example.com', 'content' => '2001:db8:1:1::5', 'ttl' => 7200, 'prio' => 0],
        ]);

        $service = $this->createService($domainRepository, $recordManager, null, $recordRepo);

        $result = $service->createIPv6Network(
            '2001:db8:1:1',
            '',
            'example.com',
            '1',
            3600,
            0,
            '',
            '',
            256,
            false,
            null,
            true
        );

        $this->assertTrue($result['success']);
        $this->assertEquals(0, $addCount);
        $this->assertStringContainsString('skipped', $result['message']);
    }

    public function testCreateIPv6NetworkReportsWhyPartOfTheBatchFailed(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')
            ->willReturn(42);

        $addCount = 0;
        $recordManager->method('addRecord')
            ->willReturnCallback(function () use (&$addCount) {
                $addCount++;
                if ($addCount === 2) {
                    throw new \Exception('You do not have the permission to add a record to this zone.');
                }
                return true;
            });

        $recordRepo = $this->createMock(RecordRepositoryInterface::class);
        $recordRepo->method('hasPtrRecord')->willReturn(false);

        $service = $this->createService($domainRepository, $recordManager, null, $recordRepo);

        $result = $service->createIPv6Network('2001:db8:1:1', '', 'example.com', '1', 3600, 0, '', '', 4, false);

        $this->assertTrue($result['success']);
        $this->assertSame('warning', $result['type']);
        $this->assertStringContainsString('(1 failed)', $result['message']);
        $this->assertStringContainsString('You do not have the permission to add a record to this zone.', $result['message']);
    }

    public function testIPv4PtrLookupsSkipReverseZonesTheCallerCannotEdit(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('addRecord');

        $recordRepo = $this->createMock(RecordRepositoryInterface::class);
        $recordRepo->expects($this->never())->method('hasPtrRecord');

        $service = $this->createService($domainRepository, $recordManager, null, $recordRepo, fn(int $zoneId): bool => false);

        $result = $service->createIPv4Network('192.0.2.0/30', 'h', 'example.com', '1', 3600);

        $this->assertStringContainsString('2 failed', $result['message'] ?? '');
    }

    public function testIPv6PtrLookupsSkipReverseZonesTheCallerCannotEdit(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('addRecord');

        $recordRepo = $this->createMock(RecordRepositoryInterface::class);
        $recordRepo->expects($this->never())->method('hasPtrRecord');

        $service = $this->createService($domainRepository, $recordManager, null, $recordRepo, fn(int $zoneId): bool => false);

        $service->createIPv6Network('2001:db8:1:1', 'h', 'example.com', '1', 3600, 0, '', '', 3);
    }

    public function testIPv6PtrChecksRunAgainstTheZoneEachHostIsWrittenInto(): void
    {
        // The /64 probe address (::1) lands in zone 42, ::10 - ::1f in the child /124 zone 77.
        $childZone = substr(DomainUtility::convertIPv6AddrToPtrRec('2001:db8:1:1::10'), 2);
        $resolver = fn(string $name): int => str_ends_with($name, '.' . $childZone) || $name === $childZone ? 77 : 42;
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturnCallback($resolver);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->method('addRecord')->willReturn(true);

        $checked = [];
        $editCheck = function (int $zoneId) use (&$checked): bool {
            $checked[$zoneId] = true;
            return $zoneId === 42;
        };
        $lookedUp = [];
        $recordRepo = $this->createMock(RecordRepositoryInterface::class);
        $recordRepo->method('hasPtrRecord')->willReturnCallback(function ($zoneId) use (&$lookedUp) {
            $lookedUp[$zoneId] = true;
            return false;
        });

        $service = $this->createService($domainRepository, $recordManager, null, $recordRepo, $editCheck);
        $result = $service->createIPv6Network('2001:db8:1:1', 'h', 'example.com', '1', 3600, 0, '', '', 0x12);

        $this->assertArrayHasKey(77, $checked);
        $this->assertArrayNotHasKey(77, $lookedUp, 'a zone the caller cannot edit is never looked up');
        $this->assertArrayHasKey(42, $lookedUp);
        $this->assertStringContainsString('2 failed', $result['message'] ?? '');
    }

    /**
     * Runs a batch with several PTRs per address allowed and returns the PTR names it added.
     *
     * @param array<string, string> $stored Existing PTR content by name
     * @param list<array{name: string, content: string, ttl: int, prio: int}> $forward
     * @return list<string>
     */
    private function ptrNamesAdded(array $stored, array $forward, \Closure $run): array
    {
        $added = [];
        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(fn($group, $key, $default = null) => match ("$group.$key") {
            'interface.add_reverse_record' => true,
            'dns.prevent_duplicate_ptr' => false,
            default => $default,
        });
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $domainRepository->method('getDomainIdByName')->willReturn(7);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->method('addRecord')->willReturnCallback(function ($zoneId, $name) use (&$added) {
            $added[] = $name;
            return true;
        });
        $recordRepo = $this->createMock(RecordRepositoryInterface::class);
        $recordRepo->method('getRecordsByDomainId')->willReturn($forward);
        $recordRepo->method('getRecordsByName')->willReturnCallback(
            fn($zoneId, $name) => isset($stored[$name]) ? [['content' => 'unrelated.example.net'], ['content' => $stored[$name]]] : []
        );

        $result = $run($this->createService($domainRepository, $recordManager, $config, $recordRepo));
        $this->assertTrue($result['success'], $result['message']);

        return $added;
    }

    public function testIPv4BatchSkipsAPtrThatDiffersOnlyInLetterCaseOrTrailingDot(): void
    {
        $stored = [
            '1.1.168.192.in-addr.arpa' => 'Host1.Example.com',
            '2.1.168.192.in-addr.arpa' => 'host2.example.com.',
            '3.1.168.192.in-addr.arpa' => 'host3.example.com.au',
        ];

        $generated = $this->ptrNamesAdded($stored, [], fn($service) => $service->createIPv4Network('192.168.1.0/29', 'host', 'example.com', '1', 3600));
        $this->assertSame(['3.1.168.192.in-addr.arpa', '4.1.168.192.in-addr.arpa', '5.1.168.192.in-addr.arpa', '6.1.168.192.in-addr.arpa'], $generated);

        $forward = array_map(fn(int $i): array => ['name' => "host$i.example.com", 'content' => "192.168.1.$i", 'ttl' => 3600, 'prio' => 0], [1, 2, 3]);
        $matching = $this->ptrNamesAdded($stored, $forward, fn($service) => $service->createIPv4Network('192.168.1.0/29', '', 'example.com', '1', 3600, onlyMatchingRecords: true));
        $this->assertSame(['3.1.168.192.in-addr.arpa'], $matching);
    }

    public function testIPv6BatchSkipsAPtrThatDiffersOnlyInLetterCaseOrTrailingDot(): void
    {
        $suffix = '.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.1.0.0.0.1.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa';
        $stored = ["1$suffix" => 'Host1.Example.com', "2$suffix" => 'host2.example.com.', "3$suffix" => 'host3.example.com.au'];

        $generated = $this->ptrNamesAdded($stored, [], fn($service) => $service->createIPv6Network('2001:db8:1:1', 'host', 'example.com', '1', 3600, count: 5));
        $this->assertSame(["3$suffix", "4$suffix"], $generated);

        $forward = array_map(fn(int $i): array => ['name' => "host$i.example.com", 'content' => "2001:db8:1:1::$i", 'ttl' => 3600, 'prio' => 0], [1, 2, 3]);
        $matching = $this->ptrNamesAdded($stored, $forward, fn($service) => $service->createIPv6Network('2001:db8:1:1', '', 'example.com', '1', 3600, onlyMatchingRecords: true));
        $this->assertSame(["3$suffix"], $matching);
    }
}
