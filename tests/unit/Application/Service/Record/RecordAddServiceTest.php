<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2026 Poweradmin Development Team
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace Poweradmin\Tests\Unit\Application\Service\Record;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\Zone\ChangeApprovalContext;
use Poweradmin\Application\Service\Record\RecordAddAccess;
use Poweradmin\Application\Service\Record\RecordAddMessages;
use Poweradmin\Application\Service\Record\RecordAddResult;
use Poweradmin\Application\Service\Record\RecordAddService;
use Poweradmin\Application\Service\Record\RecordManagerService;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Zone\ChangeApprovalPolicy;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Domain\Service\Dns\DomainRecordCreator;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Dns\ReverseRecordCreator;
use Poweradmin\Domain\Service\Dns\ReverseTtlResolver;
use Poweradmin\Domain\Service\Validation\Refusal;
use Poweradmin\Domain\Service\Validation\RecordField;

/**
 * Every add-record entry point goes through one flow: open() gates the zone
 * in a fixed order, IDN input is stored as punycode, bare names get the zone
 * suffix, the type default fills a missing TTL, and the companion PTR or A
 * record is only attempted after the record itself is in.
 */
class RecordAddServiceTest extends TestCase
{
    public function testNormalisesNameAndContentBeforeWriting(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->expects($this->once())->method('createRecord')
            ->with(5, 'xn--bcher-kva.example.com', 'CNAME', 'xn--mnchen-3ya.example.com', 300, 0, 'note', 'alice')
            ->willReturn(RecordWriteResult::ok(1));
        $ttl = $this->createMock(ReverseTtlResolver::class);
        $ttl->method('resolveTtlForType')->with('CNAME', false)->willReturn(300);

        $result = $this->makeService($records, null, null, $ttl)
            ->add(5, 'example.com', 'bücher', 'CNAME', 'münchen.example.com', null, 0, 'note', 7, 'alice');

        $this->assertTrue($result->isOk());
        $this->assertNull($result->companion);
    }

    public function testRefusedWriteSkipsTheCompanion(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->method('createRecord')->willReturn(RecordWriteResult::failure('Invalid IP address'));
        $reverse = $this->createMock(ReverseRecordCreator::class);
        $reverse->expects($this->never())->method('createReverseRecord');

        $result = $this->makeService($records, $reverse)
            ->add(5, 'example.com', 'www', 'A', 'bad', 60, 0, '', 7, 'alice', RecordAddResult::COMPANION_PTR);

        $this->assertFalse($result->isOk());
        $this->assertSame('Invalid IP address', $result->record->message);
        $this->assertNull($result->record->field);
    }

    public function testPtrCompanionUsesTheReverseTtlAndReportsWarnings(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->method('createRecord')->willReturn(RecordWriteResult::ok(1));
        $ttl = $this->createMock(ReverseTtlResolver::class);
        $ttl->method('resolvePtrTtl')->with(60)->willReturn(900);
        $reverse = $this->createMock(ReverseRecordCreator::class);
        $reverse->expects($this->once())->method('createReverseRecord')
            ->with('www.example.com', 'A', '192.0.2.1', 5, 900, 0, '', 'alice')
            ->willReturn(['success' => true, 'type' => 'warning', 'message' => 'A PTR record already points elsewhere.']);

        $result = $this->makeService($records, $reverse, null, $ttl)
            ->add(5, 'example.com', 'www', 'A', '192.0.2.1', 60, 0, '', 7, 'alice', RecordAddResult::COMPANION_PTR);

        $this->assertTrue($result->companionCreated);
        $this->assertTrue($result->companionWarning);
        $this->assertSame(['warning', 'Record successfully added. A PTR record already points elsewhere.'], RecordAddMessages::forAdded($result));
    }

    public function testThePtrCompanionMayNotWriteToAReverseZoneUnderReviewOrOutsideTheCallersLimit(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->method('createRecord')->willReturn(RecordWriteResult::ok(1));
        $approval = $this->createMock(ChangeApprovalContext::class);
        $approval->method('modeForZone')->willReturnCallback(
            fn(?int $userId, int $zoneId): string => $zoneId === 30 ? ChangeApprovalPolicy::MODE_REQUEST : ChangeApprovalPolicy::MODE_DIRECT
        );
        $gate = null;
        $reverse = $this->createMock(ReverseRecordCreator::class);
        $reverse->method('createReverseRecord')->willReturnCallback(
            function (mixed ...$args) use (&$gate): array {
                $gate = $args['zoneAllowed'] ?? $args[11] ?? null;
                return ['success' => true, 'type' => 'success', 'message' => 'Reverse record added'];
            }
        );

        $this->makeService($records, $reverse, approval: $approval)->add(
            5,
            'example.com',
            'www',
            'A',
            '192.0.2.1',
            60,
            0,
            '',
            7,
            'alice',
            RecordAddResult::COMPANION_PTR,
            companionZoneAllowed: fn(int $zoneId): bool => $zoneId !== 40
        );

        $this->assertNotNull($gate);
        $this->assertTrue($gate(20));
        $this->assertFalse($gate(30), 'the user must file a change request there');
        $this->assertFalse($gate(40), 'outside the caller limit, such as an API key zone scope');
    }

    public function testThePtrCompanionGateRefusesAReverseZoneTheUserCannotEdit(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->method('createRecord')->willReturn(RecordWriteResult::ok(1));
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('canEditZoneRecord')->willReturn(true);
        $permissions->method('canEditZoneContent')->willReturnCallback(fn(int $userId, int $zoneId): bool => $zoneId !== 50);
        $approval = $this->createMock(ChangeApprovalContext::class);
        $approval->method('modeForZone')->willReturn(ChangeApprovalPolicy::MODE_DIRECT);
        $gate = null;
        $reverse = $this->createMock(ReverseRecordCreator::class);
        $reverse->method('createReverseRecord')->willReturnCallback(
            function (mixed ...$args) use (&$gate): array {
                $gate = $args['zoneAllowed'] ?? $args[11] ?? null;
                return ['success' => true, 'type' => 'success', 'message' => 'Reverse record added'];
            }
        );

        $this->makeService($records, $reverse, permissions: $permissions, approval: $approval)
            ->add(5, 'example.com', 'www', 'A', '192.0.2.1', 60, 0, '', 7, 'alice', RecordAddResult::COMPANION_PTR);

        $this->assertNotNull($gate);
        $this->assertTrue($gate(20));
        $this->assertFalse($gate(50), 'the PTR zone must be one the user may edit, before any refusal names its records');
    }

    public function testFailedPtrCompanionKeepsTheRecordAndWordsTheFailure(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->method('createRecord')->willReturn(RecordWriteResult::ok(1));
        $reverse = $this->createMock(ReverseRecordCreator::class);
        $reverse->method('createReverseRecord')->willReturn(['success' => false, 'type' => 'error', 'message' => 'There is no matching reverse-zone for: 1.2.0.192.in-addr.arpa.']);

        $result = $this->makeService($records, $reverse)
            ->add(5, 'example.com', 'www', 'A', '192.0.2.1', 60, 0, '', 7, 'alice', RecordAddResult::COMPANION_PTR);

        $this->assertTrue($result->isOk());
        $this->assertFalse($result->companionCreated);
        $this->assertSame(
            ['warning', 'Record successfully added, but PTR record creation failed: There is no matching reverse-zone for: 1.2.0.192.in-addr.arpa.'],
            RecordAddMessages::forAdded($result)
        );
    }

    public function testAFailedACompanionKeepsTheRecordAndWordsTheFailure(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->method('createRecord')->willReturn(RecordWriteResult::ok(1));
        $domain = $this->createMock(DomainRecordCreator::class);
        $domain->method('addDomainRecord')->willReturn(['success' => false, 'type' => 'error', 'message' => 'no zone']);

        $result = $this->makeService($records, null, $domain)
            ->add(9, '2.0.192.in-addr.arpa', '1', 'PTR', 'www.example.com', 60, 0, '', 7, 'alice', RecordAddResult::COMPANION_A);

        $this->assertSame(RecordAddResult::COMPANION_A, $result->companion);
        $this->assertSame('no zone', $result->companionMessage);
        $this->assertSame(['warning', 'Record successfully added, but A record creation failed: no zone'], RecordAddMessages::forAdded($result));
    }

    public function testACompanionGetsTheCommentSyncedOnceItExists(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->method('createRecord')->willReturn(RecordWriteResult::ok(1));
        $records->expects($this->once())->method('syncCompanionComment')
            ->with(9, '1.2.0.192.in-addr.arpa', 'PTR', 'www.example.com', 'rack 4', 'alice');
        $domain = $this->createMock(DomainRecordCreator::class);
        $domain->method('addDomainRecord')->willReturn(['success' => true, 'type' => 'success', 'message' => 'ok']);

        $this->makeService($records, null, $domain)
            ->add(9, '2.0.192.in-addr.arpa', '1', 'PTR', 'www.example.com', 60, 0, 'rack 4', 7, 'alice', RecordAddResult::COMPANION_A);
    }

    public function testPtrCompanionGetsTheCommentSyncedOnceItExists(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->method('createRecord')->willReturn(RecordWriteResult::ok(1));
        $records->expects($this->once())->method('syncCompanionComment')
            ->with(5, 'www.example.com', 'A', '192.0.2.1', 'rack 4', 'alice');
        $reverse = $this->createMock(ReverseRecordCreator::class);
        $reverse->method('createReverseRecord')->willReturn(['success' => true, 'type' => 'success', 'message' => 'ok']);

        $this->makeService($records, $reverse)
            ->add(5, 'example.com', 'www', 'A', '192.0.2.1', 60, 0, 'rack 4', 7, 'alice', RecordAddResult::COMPANION_PTR);
    }

    public function testFailedCompanionSkipsTheCommentSync(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->method('createRecord')->willReturn(RecordWriteResult::ok(1));
        $records->expects($this->never())->method('syncCompanionComment');
        $domain = $this->createMock(DomainRecordCreator::class);
        $domain->method('addDomainRecord')->willReturn(['success' => false, 'type' => 'error', 'message' => 'no zone']);

        $this->makeService($records, null, $domain)
            ->add(9, '2.0.192.in-addr.arpa', '1', 'PTR', 'www.example.com', 60, 0, 'rack 4', 7, 'alice', RecordAddResult::COMPANION_A);
    }

    public function testPassesTheDisabledFlagThroughToTheWrite(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->expects($this->once())->method('createRecord')
            ->with(5, 'www.example.com', 'A', '192.0.2.1', 60, 0, '', 'alice', 1)
            ->willReturn(RecordWriteResult::ok(1));

        $result = $this->makeService($records)
            ->add(5, 'example.com', 'www', 'A', '192.0.2.1', 60, 0, '', 7, 'alice', '', 1);

        $this->assertTrue($result->isOk());
    }

    public function testRefusesACommentWithBytesThatAreNotUtf8(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->expects($this->never())->method('createRecord');

        $result = $this->makeService($records)
            ->add(5, 'example.com', 'www', 'A', '192.0.2.1', 60, 0, "caf\xE9", 7, 'alice');

        $this->assertFalse($result->isOk());
        $this->assertSame(Refusal::INVALID_INPUT, $result->record->refusal);
    }

    public function testRefusesACommentOverTheStorageLimitBeforeAnyWrite(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->expects($this->never())->method('createRecord');

        $result = $this->makeService($records)
            ->add(5, 'example.com', 'www', 'A', '192.0.2.1', 60, 0, str_repeat('a', 65536), 7, 'alice');

        $this->assertFalse($result->isOk());
        $this->assertSame('The comment field must be at most 65535 bytes.', $result->record->message);
    }

    public function testRefusesTheWriteWhenTheUserMayNotEditTheZone(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->expects($this->never())->method('createRecord');
        $reverse = $this->createMock(ReverseRecordCreator::class);
        $reverse->expects($this->never())->method('createReverseRecord');
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('canEditZoneRecord')->willReturn(false);

        $result = $this->makeService($records, $reverse, permissions: $permissions)
            ->add(5, 'example.com', 'www', 'A', '192.0.2.1', 60, 0, '', 7, 'alice', RecordAddResult::COMPANION_PTR);

        $this->assertFalse($result->isOk());
        $this->assertSame(Refusal::FORBIDDEN, $result->record->refusal);
    }

    public function testChecksThePermissionAgainstTheNormalisedNameAndZoneType(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->method('createRecord')->willReturn(RecordWriteResult::ok(1));
        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainType')->with(5)->willReturn('MASTER');
        $permissions = $this->createMock(PermissionService::class);
        $permissions->expects($this->once())->method('canEditZoneRecord')
            ->with(7, 5, 'A', 'MASTER', 'www.example.com', 'example.com')
            ->willReturn(true);

        $result = $this->makeService($records, permissions: $permissions, domains: $domains)
            ->add(5, 'example.com', 'www', 'A', '192.0.2.1', 60, 0, '', 7, 'alice');

        $this->assertTrue($result->isOk());
    }

    // ------------------------------------------------------------- open()

    public function testOpenRefusesAZoneThatDoesNotExist(): void
    {
        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainNameById')->with(5)->willReturn(null);
        $permissions = $this->createMock(PermissionService::class);
        $permissions->expects($this->never())->method('canEditZoneContent');

        $access = $this->makeService(
            $this->createMock(RecordManagerService::class),
            permissions: $permissions,
            domains: $domains,
            approval: $this->approvalAnswering(ChangeApprovalPolicy::MODE_DIRECT)
        )->open(5, 7);

        $this->assertSame(RecordAddAccess::ZONE_NOT_FOUND, $access->code);
        $this->assertFalse($access->isGranted());
    }

    public function testOpenRefusesAUserWithoutAccessBeforeLookingTheZoneUp(): void
    {
        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->expects($this->never())->method('getDomainNameById');

        $access = $this->makeService(
            $this->createMock(RecordManagerService::class),
            domains: $domains,
            approval: $this->approvalAnswering(ChangeApprovalPolicy::MODE_NONE)
        )->open(5, 7);

        $this->assertSame(RecordAddAccess::FORBIDDEN, $access->code);
        $this->assertSame('', $access->zoneName);
    }

    public function testOpenSendsAReviewedZoneToTheChangeRequestFlowBeforeTheEditCheck(): void
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->expects($this->never())->method('canEditZoneContent');

        $access = $this->makeService(
            $this->createMock(RecordManagerService::class),
            permissions: $permissions,
            domains: $this->knownZone(),
            approval: $this->approvalAnswering(ChangeApprovalPolicy::MODE_REQUEST)
        )->open(5, 7);

        $this->assertSame(RecordAddAccess::REQUIRES_APPROVAL, $access->code);
        $this->assertSame('example.com', $access->zoneName);
    }

    public function testOpenRefusesAZoneTheUserMayNotWrite(): void
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->expects($this->once())->method('canEditZoneContent')->with(7, 5, 'SLAVE')->willReturn(false);

        $access = $this->makeService(
            $this->createMock(RecordManagerService::class),
            permissions: $permissions,
            domains: $this->knownZone('SLAVE'),
            approval: $this->approvalAnswering(ChangeApprovalPolicy::MODE_DIRECT)
        )->open(5, 7);

        $this->assertSame(RecordAddAccess::FORBIDDEN, $access->code);
        $this->assertSame('SLAVE', $access->zoneType);
    }

    public function testOpenGrantsAWritableZoneAndCarriesItsNameAndType(): void
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('canEditZoneContent')->willReturn(true);

        $access = $this->makeService(
            $this->createMock(RecordManagerService::class),
            permissions: $permissions,
            domains: $this->knownZone(),
            approval: $this->approvalAnswering(ChangeApprovalPolicy::MODE_DIRECT)
        )->open(5, 7);

        $this->assertTrue($access->isGranted());
        $this->assertSame(RecordAddAccess::OK, $access->code);
        $this->assertSame('example.com', $access->zoneName);
        $this->assertSame('MASTER', $access->zoneType);
    }

    public function testTheFormsTakeAnAddressAsTheNameInAReverseZone(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->expects($this->once())->method('createRecord')
            ->with(9, '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa', 'PTR', 'host.example.com')
            ->willReturn(RecordWriteResult::ok(1));

        $result = $this->makeService($records)
            ->addFromForm(9, '8.b.d.0.1.0.0.2.ip6.arpa', '2001:db8::1', 'PTR', 'host.example.com', 60, 0, '', 7, 'alice');

        $this->assertTrue($result->isOk());
    }

    public function testTheFormsRefuseAnAddressOutsideTheZoneOnTheNameField(): void
    {
        $records = $this->createMock(RecordManagerService::class);
        $records->expects($this->never())->method('createRecord');

        $result = $this->makeService($records)
            ->addFromForm(9, '8.b.d.0.1.0.0.2.ip6.arpa', '2001:db9::1', 'PTR', 'host.example.com', 60, 0, '', 7, 'alice');

        $this->assertFalse($result->isOk());
        $this->assertSame('The address 2001:db9::1 is outside the zone 8.b.d.0.1.0.0.2.ip6.arpa.', $result->record->message);
        $this->assertSame(RecordField::NAME, $result->record->field);
        $this->assertSame(Refusal::INVALID_INPUT, $result->record->refusal);
    }

    /** @return DomainRepositoryInterface&MockObject */
    private function knownZone(string $type = 'MASTER'): DomainRepositoryInterface
    {
        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainNameById')->with(5)->willReturn('example.com');
        $domains->method('getDomainType')->with(5)->willReturn($type);

        return $domains;
    }

    /** @return ChangeApprovalContext&MockObject */
    private function approvalAnswering(string $mode): ChangeApprovalContext
    {
        $approval = $this->createMock(ChangeApprovalContext::class);
        $approval->method('modeForZone')->with(7, 5)->willReturn($mode);

        return $approval;
    }

    private function makeService(
        RecordManagerService $records,
        ?ReverseRecordCreator $reverse = null,
        ?DomainRecordCreator $domain = null,
        ?ReverseTtlResolver $ttl = null,
        ?PermissionService $permissions = null,
        ?DomainRepositoryInterface $domains = null,
        ?ChangeApprovalContext $approval = null
    ): RecordAddService {
        if ($permissions === null) {
            $permissions = $this->createMock(PermissionService::class);
            $permissions->method('canEditZoneRecord')->willReturn(true);
            $permissions->method('canEditZoneContent')->willReturn(true);
        }

        return new RecordAddService(
            $records,
            $reverse ?? $this->createMock(ReverseRecordCreator::class),
            $domain ?? $this->createMock(DomainRecordCreator::class),
            $ttl ?? $this->createMock(ReverseTtlResolver::class),
            $permissions,
            $domains ?? $this->createMock(DomainRepositoryInterface::class),
            $approval ?? $this->createMock(ChangeApprovalContext::class)
        );
    }
}
