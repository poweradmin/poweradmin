<?php

namespace Poweradmin\Tests\Unit\Domain\Service\Dns;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Port\RecordReadBackendInterface;
use Poweradmin\Domain\Service\Dns\ReverseRecordCreator;
use Poweradmin\Application\Service\Web\AuditService;

class ReverseRecordCreatorUpdateTest extends TestCase
{
    /**
     * @param array<int,array<string,mixed>>|null $deleteLookupRows PTR records the backend
     *        answers to the lookup inside deleteReverseRecord. Null means the test does not
     *        expect deleteReverseRecord to run at all.
     */
    private function createService(?DomainRepositoryInterface $domainRepository = null, ?RecordManagerInterface $recordManager = null, ?array $deleteLookupRows = null): ReverseRecordCreator
    {
        $backend = $this->createMock(RecordReadBackendInterface::class);
        if ($deleteLookupRows === null) {
            $backend->expects($this->never())->method('findRecordsByName');
        } else {
            $backend->method('findRecordsByName')->willReturn($deleteLookupRows);
        }

        $audit = $this->createMock(AuditService::class);
        $domainRepository ??= $this->createMock(DomainRepositoryInterface::class);
        $recordManager ??= $this->createMock(RecordManagerInterface::class);

        return new ReverseRecordCreator(true, $audit, $domainRepository, $recordManager, $backend);
    }

    public function testUpdateReverseRecordSkipsWhenBothTypesAreNonAddress(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->expects($this->never())->method('getBestMatchingZoneIdFromName');
        $recordManager->expects($this->never())->method('addRecord');
        $recordManager->expects($this->never())->method('deleteRecord');

        $service = $this->createService($domainRepository, $recordManager);

        $result = $service->updateReverseRecord(
            'CNAME',
            'old.example.com',
            'alias.example.com',
            'CNAME',
            'new.example.com',
            'alias.example.com',
            1,
            3600,
            0
        );

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('not A or AAAA', $result['message']);
    }

    public function testUpdateReverseRecordReSyncsPtrEvenWhenAddressUnchanged(): void
    {
        // TTL/priority-only edits must propagate to the PTR, so the service
        // always runs delete-then-recreate when newIsAddress is true.
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->expects($this->atLeastOnce())->method('getBestMatchingZoneIdFromName')->willReturn(-1);
        $recordManager->expects($this->never())->method('addRecord');

        $service = $this->createService($domainRepository, $recordManager, []);

        $result = $service->updateReverseRecord(
            'A',
            '192.0.2.10',
            'host.example.com',
            'A',
            '192.0.2.10',
            'host.example.com',
            1,
            7200,
            0
        );

        // With no reverse zone in the mock, createReverseRecord returns an error.
        // The point of the assertion is that the delete-then-create path RAN
        // rather than being short-circuited.
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('no matching reverse-zone', $result['message']);
    }

    public function testUpdateReverseRecordReportsMissingReverseZoneOnNewContent(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        // Simulate "no matching reverse zone" for the new IP.
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturn(-1);
        $recordManager->expects($this->never())->method('addRecord');

        // Old PTR lookup returns no rows - that's fine, delete is best-effort.
        $service = $this->createService($domainRepository, $recordManager, []);

        $result = $service->updateReverseRecord(
            'A',
            '192.0.2.10',
            'host.example.com',
            'A',
            '198.51.100.20',
            'host.example.com',
            1,
            3600,
            0
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('no matching reverse-zone', $result['message']);
    }

    public function testUpdateReverseRecordOnlyDeletesWhenNewTypeIsNotAddress(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $domainRepository->expects($this->never())->method('getBestMatchingZoneIdFromName');
        $recordManager->expects($this->never())->method('addRecord');

        // Old PTR lookup returns no rows - delete is best-effort.
        $service = $this->createService($domainRepository, $recordManager, []);

        $result = $service->updateReverseRecord(
            'A',
            '192.0.2.10',
            'host.example.com',
            'CNAME',
            'target.example.com',
            'host.example.com',
            1,
            3600,
            0
        );

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('removed', strtolower($result['message']));
    }

    public function testARefusedNewReverseZoneKeepsTheOldPtr(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturn(42);
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');
        $recordManager->expects($this->never())->method('addRecordGetId');

        $service = $this->createService($domainRepository, $recordManager);

        $result = $service->updateReverseRecord(
            'A',
            '192.0.2.10',
            'host.example.com',
            'A',
            '192.0.2.11',
            'host.example.com',
            1,
            3600,
            0,
            zoneAllowed: fn(int $zoneId): bool => $zoneId !== 42
        );

        $this->assertFalse($result['success']);
        $this->assertSame('You do not have the permission to add a record to this zone.', $result['message']);
    }

    public function testAnOldReverseZoneTheUserCannotEditDoesNotBlockThePtrInTheNewOne(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturnCallback(
            fn(string $name): int => str_ends_with($name, '2.0.192.in-addr.arpa') ? 42 : 43
        );
        $domainRepository->method('getDomainNameById')->willReturn('example.com');
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');
        $recordManager->method('addRecordGetId')->willReturn(\Poweradmin\Domain\Service\Dns\RecordWriteResult::ok(1));

        $seen = [];
        $result = $this->createService($domainRepository, $recordManager, [])->updateReverseRecord(
            'A',
            '198.51.100.5',
            'host.example.com',
            'A',
            '192.0.2.5',
            'host.example.com',
            1,
            3600,
            0,
            zoneAllowed: fn(int $zoneId): bool => true,
            createZoneAllowed: function (int $zoneId) use (&$seen): bool {
                $seen[] = $zoneId;
                return $zoneId !== 43;
            }
        );

        $this->assertSame([42], array_values(array_unique($seen)), 'edit rights are asked for the new PTR zone only');
        $this->assertNotSame('You do not have the permission to add a record to this zone.', $result['message'] ?? '');
    }

    public function testARefusedOldReverseZoneKeepsTheOldPtrAndWritesNoNewOne(): void
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $domainRepository->method('getBestMatchingZoneIdFromName')->willReturnCallback(
            fn(string $name): int => str_ends_with($name, '2.0.192.in-addr.arpa') ? 42 : 43
        );
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->never())->method('deleteRecord');
        $recordManager->expects($this->never())->method('addRecordGetId');

        $service = $this->createService($domainRepository, $recordManager);

        $result = $service->updateReverseRecord(
            'A',
            '192.0.2.10',
            'host.example.com',
            'A',
            '198.51.100.10',
            'host.example.com',
            1,
            3600,
            0,
            zoneAllowed: fn(int $zoneId): bool => $zoneId !== 42
        );

        $this->assertFalse($result['success']);
    }
}
