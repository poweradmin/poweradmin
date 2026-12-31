<?php

namespace Poweradmin\Tests\Unit\Domain\Service\Dns;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Domain\Port\RecordReadBackendInterface;
use Poweradmin\Domain\Service\Dns\ReverseRecordCreator;
use Poweradmin\Application\Service\Web\AuditService;

/**
 * Direct coverage for the cascade-delete paths exercised when an A/AAAA
 * record is removed with the "also remove PTR" checkbox ticked
 * (and the inverse direction when a PTR is removed).
 */
class ReverseRecordCreatorDeleteTest extends TestCase
{
    private function createService(?DomainRepositoryInterface $domainRepository, ?RecordManagerInterface $recordManager, ?RecordReadBackendInterface $backend = null): ReverseRecordCreator
    {
        return new ReverseRecordCreator(
            true,
            $this->createMock(AuditService::class),
            $domainRepository ?? $this->createMock(DomainRepositoryInterface::class),
            $recordManager ?? $this->createMock(RecordManagerInterface::class),
            $backend ?? $this->createMock(RecordReadBackendInterface::class)
        );
    }

    public function testDeleteReverseRecordIgnoresNonAddressTypes(): void
    {
        // CNAME/MX/etc never have a reverse mapping, so the helper must short-circuit
        // before any DB lookup runs.
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');
        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->expects($this->never())->method('findRecordsByName');

        $service = $this->createService($domainRepository, $recordManager, $backend);

        $this->assertFalse($service->deleteReverseRecord('CNAME', 'other.example.com', 'alias.example.com'));
        $this->assertFalse($service->deleteReverseRecord('MX', 'mail.example.com', 'mx.example.com'));
        $this->assertFalse($service->deleteReverseRecord('TXT', 'v=spf1', 'spf.example.com'));
    }

    public function testDeleteReverseRecordReturnsFalseWhenNoPtrFound(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');

        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByName')->with('10.2.0.192.in-addr.arpa', 'PTR')->willReturn([]);
        $service = $this->createService($domainRepository, $recordManager, $backend);

        $this->assertFalse($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com'));
    }

    public function testDeleteReverseRecordDeletesMatchingPtr(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())
            ->method('deleteRecord')
            ->with(7)
            ->willReturn(RecordWriteResult::ok());

        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByName')
            ->with('10.2.0.192.in-addr.arpa', 'PTR')
            ->willReturn([
                ['id' => 6, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'other.example.com.'],
                ['id' => 7, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'host.example.com'],
            ]);

        $service = $this->createService($domainRepository, $recordManager, $backend);

        $this->assertTrue($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com'));
    }

    public function testDeleteReverseRecordMatchesTrailingDotContent(): void
    {
        // The backend may hand PTR content back with a trailing dot
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())
            ->method('deleteRecord')
            ->with(99)
            ->willReturn(RecordWriteResult::ok());

        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByName')->willReturn([
            ['id' => 99, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'host.example.com.'],
        ]);

        $service = $this->createService($domainRepository, $recordManager, $backend);

        $this->assertTrue($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com'));
    }

    public function testDeleteReverseRecordIgnoresTheCaseOfTheHostname(): void
    {
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())->method('deleteRecord')->with(99)->willReturn(RecordWriteResult::ok());
        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByName')->willReturn([
            ['id' => 99, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'Host.Example.com.'],
        ]);

        $this->assertTrue($this->createService(null, $recordManager, $backend)->deleteReverseRecord('A', '192.0.2.10', 'host.example.com'));
    }

    public function testDeleteForwardRecordIgnoresTheCaseOfTheHostname(): void
    {
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())->method('deleteRecord')->with(55)->willReturn(RecordWriteResult::ok());
        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByContent')->willReturn([
            ['id' => 55, 'type' => 'A', 'name' => 'host.example.com', 'content' => '192.0.2.10', 'domain_id' => 1],
        ]);

        $this->assertTrue($this->createService(null, $recordManager, $backend)->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'Host.Example.com.'));
    }

    public function testDeleteReverseRecordReturnsFalseWhenPtrPointsElsewhere(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');

        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByName')->willReturn([
            ['id' => 1, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'unrelated.example.com.'],
        ]);

        $service = $this->createService($domainRepository, $recordManager, $backend);

        $this->assertFalse($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com'));
    }

    public function testDeleteReverseRecordSkipsRecordsWithoutId(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');

        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByName')->willReturn([
            ['name' => '10.2.0.192.in-addr.arpa', 'content' => 'host.example.com'],
        ]);

        $service = $this->createService($domainRepository, $recordManager, $backend);

        $this->assertFalse($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com'));
    }

    public function testDeleteReverseRecordHandlesAaaa(): void
    {
        $expectedReverse = '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa';

        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())
            ->method('deleteRecord')
            ->with(123)
            ->willReturn(RecordWriteResult::ok());

        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByName')
            ->with($expectedReverse, 'PTR')
            ->willReturn([
                ['id' => 123, 'name' => $expectedReverse, 'content' => 'host6.example.com'],
            ]);

        $service = $this->createService($domainRepository, $recordManager, $backend);

        $this->assertTrue($service->deleteReverseRecord('AAAA', '2001:db8::1', 'host6.example.com'));
    }

    public function testDeleteForwardRecordReturnsFalseForInvalidPtrName(): void
    {
        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->expects($this->never())->method('findRecordsByContent');
        $service = $this->createService(null, null, $backend);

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

        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByContent')->with('192.0.2.10', 'A')->willReturn([]);
        $service = $this->createService($domainRepository, $recordManager, $backend);

        $this->assertFalse($service->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'host.example.com'));
    }

    public function testDeleteForwardRecordDeletesMatchingARecord(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())
            ->method('deleteRecord')
            ->with(55)
            ->willReturn(RecordWriteResult::ok());

        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByContent')
            ->with('192.0.2.10', 'A')
            ->willReturn([
                ['id' => 50, 'type' => 'A', 'name' => 'other.example.com', 'content' => '192.0.2.10', 'domain_id' => 1],
                ['id' => 55, 'type' => 'A', 'name' => 'host.example.com', 'content' => '192.0.2.10', 'domain_id' => 1],
            ]);

        $service = $this->createService($domainRepository, $recordManager, $backend);

        $this->assertTrue($service->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'host.example.com.'));
    }

    public function testDeleteForwardRecordReturnsFalseWhenHostnameDiffers(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');

        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByContent')->willReturn([
            ['id' => 1, 'type' => 'A', 'name' => 'other.example.com', 'content' => '192.0.2.10', 'domain_id' => 1],
        ]);

        $service = $this->createService($domainRepository, $recordManager, $backend);

        $this->assertFalse($service->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'host.example.com'));
    }

    public function testDeleteForwardRecordHandlesIpv6(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())
            ->method('deleteRecord')
            ->with(77)
            ->willReturn(RecordWriteResult::ok());

        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByName')
            ->with('host6.example.com', 'AAAA')
            ->willReturn([
                ['id' => 77, 'type' => 'AAAA', 'name' => 'host6.example.com', 'content' => '2001:0db8:0000:0000:0000:0000:0000:0001', 'domain_id' => 9],
            ]);

        $service = $this->createService($domainRepository, $recordManager, $backend);

        $ptrName = '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa';
        $this->assertTrue($service->deleteForwardRecord($ptrName, 'host6.example.com'));
    }

    public function testDeleteForwardRecordMatchesTheAaaaAddressInAnySpelling(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())
            ->method('deleteRecord')
            ->with(78)
            ->willReturn(RecordWriteResult::ok());

        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByName')->with('host6.example.com', 'AAAA')->willReturn([
            ['id' => 79, 'type' => 'AAAA', 'name' => 'host6.example.com', 'content' => '2001:db8::2', 'domain_id' => 9],
            ['id' => 78, 'type' => 'AAAA', 'name' => 'host6.example.com', 'content' => '2001:0db8:0:0::1', 'domain_id' => 9],
        ]);

        $service = $this->createService($domainRepository, $recordManager, $backend);

        $ptrName = '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa';
        $this->assertTrue($service->deleteForwardRecord($ptrName, 'host6.example.com'));
    }

    public function testDeleteForwardRecordReadsAPtrNameInCapitals(): void
    {
        $deleted = [];
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->method('deleteRecord')->willReturnCallback(function ($id) use (&$deleted): RecordWriteResult {
            $deleted[] = $id;
            return RecordWriteResult::ok();
        });
        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByContent')->with('192.0.2.10', 'A')->willReturn([
            ['id' => 55, 'type' => 'A', 'name' => 'host.example.com', 'content' => '192.0.2.10', 'domain_id' => 1],
        ]);
        $backend->method('findRecordsByName')->with('host.example.com', 'AAAA')->willReturn([
            ['id' => 79, 'type' => 'AAAA', 'name' => 'host.example.com', 'content' => '2001:db8::2', 'domain_id' => 1],
            ['id' => 78, 'type' => 'AAAA', 'name' => 'host.example.com', 'content' => '2001:db8::1', 'domain_id' => 1],
        ]);
        $service = $this->createService(null, $recordManager, $backend);

        $this->assertTrue($service->deleteForwardRecord('10.2.0.192.IN-ADDR.ARPA', 'host.example.com'));
        $this->assertTrue($service->deleteForwardRecord('1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.B.D.0.1.0.0.2.IP6.ARPA', 'host.example.com'));
        $this->assertSame([55, 78], $deleted);
    }

    public function testAPtrInAZoneTheCallerMayNotWriteToIsLeftInPlace(): void
    {
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');
        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByName')->willReturn([
            ['id' => 7, 'domain_id' => 42, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'host.example.com'],
        ]);

        $service = $this->createService(null, $recordManager, $backend);

        $this->assertFalse($service->deleteReverseRecord('A', '192.0.2.10', 'host.example.com', fn(int $zoneId): bool => $zoneId !== 42));
    }

    public function testAForwardRecordInAZoneTheCallerMayNotWriteToIsLeftInPlace(): void
    {
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');
        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByContent')->willReturn([
            ['id' => 55, 'type' => 'A', 'name' => 'host.example.com', 'content' => '192.0.2.10', 'domain_id' => 1],
        ]);

        $service = $this->createService(null, $recordManager, $backend);

        $this->assertFalse($service->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'host.example.com', fn(int $zoneId): bool => $zoneId !== 1));
    }

    public function testDeleteReverseRecordLeavesALongerNameThatStartsTheSame(): void
    {
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())->method('deleteRecord')->with(12)->willReturn(RecordWriteResult::ok());
        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByName')->willReturn([
            ['id' => 11, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'example.com.au'],
            ['id' => 12, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'example.com'],
        ]);

        $this->assertTrue($this->createService(null, $recordManager, $backend)->deleteReverseRecord('A', '192.0.2.10', 'example.com'));
    }

    public function testDeleteReverseRecordDeletesNothingWhenOnlyALongerNameExists(): void
    {
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');
        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByName')->willReturn([
            ['id' => 11, 'name' => '10.2.0.192.in-addr.arpa', 'content' => 'example.com.au.'],
        ]);

        $this->assertFalse($this->createService(null, $recordManager, $backend)->deleteReverseRecord('A', '192.0.2.10', 'example.com'));
    }

    public function testDeleteForwardRecordLeavesALongerNameThatStartsTheSame(): void
    {
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())->method('deleteRecord')->with(22)->willReturn(RecordWriteResult::ok());
        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByContent')->willReturn([
            ['id' => 21, 'type' => 'A', 'name' => 'example.com.au', 'content' => '192.0.2.10', 'domain_id' => 1],
            ['id' => 22, 'type' => 'A', 'name' => 'example.com.', 'content' => '192.0.2.10', 'domain_id' => 2],
        ]);

        $this->assertTrue($this->createService(null, $recordManager, $backend)->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'example.com.'));
    }

    public function testDeleteForwardRecordDeletesNothingWhenOnlyALongerNameExists(): void
    {
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');
        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('findRecordsByContent')->willReturn([
            ['id' => 21, 'type' => 'A', 'name' => 'example.com.au', 'content' => '192.0.2.10', 'domain_id' => 1],
        ]);

        $this->assertFalse($this->createService(null, $recordManager, $backend)->deleteForwardRecord('10.2.0.192.in-addr.arpa', 'example.com'));
    }
}
