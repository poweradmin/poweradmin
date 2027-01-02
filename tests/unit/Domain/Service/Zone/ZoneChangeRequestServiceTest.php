<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2027 Poweradmin Development Team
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

namespace Poweradmin\Tests\Unit\Domain\Service\Zone;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Application\Service\Record\RecordCommentService;
use Poweradmin\Application\Service\Record\RecordCommentSyncService;
use Poweradmin\Domain\Model\ZoneChangeRequest;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\RecordCommentRepositoryInterface;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Port\BackendCapabilitiesInterface;
use Poweradmin\Domain\Port\ChangeRequestNotifierInterface;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\Dns\DnsRecordValidationServiceInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Validation\ValidationResult;
use Poweradmin\Domain\Service\Zone\ZoneChangeRequestResult;
use Poweradmin\Domain\Service\Zone\ZoneChangeRequestService;
use Poweradmin\Domain\Service\Zone\ZoneEditRow;
use Poweradmin\Domain\Service\Zone\ZoneEditService;
use Poweradmin\Domain\Service\Zone\ZoneEditSubmission;
use Poweradmin\Domain\Service\Zone\ZoneManagementService;
use Poweradmin\Infrastructure\Repository\DbZoneChangeRequestRepository;
use TestHelpers\FakeConfiguration;
use Poweradmin\Domain\Service\Validation\Refusal;
use Poweradmin\Domain\ValueObject\RecordIdentifier;
use Poweradmin\Infrastructure\Database\PdoTransaction;

/**
 * Filing stores only the rows that differ and refuses invalid or oversized
 * ones; approval replays the actions in order with one serial bump and records
 * a refused write as a failure; reject and cancel move the state; staleness
 * flags records the zone has moved away from.
 */
class ZoneChangeRequestServiceTest extends TestCase
{
    private const ZONE_ID = 42;
    private const ZONE = 'example.com';
    private const REQUESTER = 7;
    private const REVIEWER = 9;
    private const SOA = 'ns1.example.com hostmaster.example.com 2024010101 10800 3600 604800 3600';

    private PDO $db;
    private DbZoneChangeRequestRepository $repository;
    private RecordRepositoryInterface&MockObject $records;
    private DomainRepositoryInterface&MockObject $domains;
    private ZoneRepositoryInterface&MockObject $zones;
    private RecordManagerInterface&MockObject $recordManager;
    private SOARecordManagerInterface&MockObject $soa;
    private DnsRecordValidationServiceInterface&MockObject $validator;
    private ZoneManagementService&MockObject $zoneManagement;
    private BackendCapabilitiesInterface&MockObject $backend;
    private ?AuditService $audit = null;
    /** @var array<int|string, array<string, mixed>> Stored rows keyed by id */
    private array $stored = [];
    /** @var list<string> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('CREATE TABLE zone_change_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, zone_id INTEGER NOT NULL,
            zone_name VARCHAR(255) NOT NULL, kind VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, requester_id INTEGER NULL,
            requester_name VARCHAR(64) NOT NULL, request_comment TEXT NULL, base_serial VARCHAR(32) NULL, payload TEXT NOT NULL,
            reviewer_id INTEGER NULL, reviewer_name VARCHAR(64) NULL, review_comment TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, reviewed_at TIMESTAMP NULL, applied_at TIMESTAMP NULL, error TEXT NULL, snapshot TEXT NULL)');
        $this->repository = new DbZoneChangeRequestRepository($this->db);

        $this->stored = [
            '5' => $this->stored('5', 'www', '192.0.2.1'),
            '6' => $this->stored('6', 'mail', '192.0.2.2'),
        ];
        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getRecordFromId')->willReturnCallback(fn(int|string $id): ?array => $this->stored[(string)$id] ?? null);
        $this->records->method('getRecordsByName')->willReturn([]);
        $this->records->method('recordExists')->willReturn(false);
        $this->domains = $this->createMock(DomainRepositoryInterface::class);
        $this->domains->method('getDomainType')->willReturn('MASTER');
        $this->domains->method('getDomainNameById')->willReturn(self::ZONE);
        $this->zones = $this->createMock(ZoneRepositoryInterface::class);
        $this->zones->method('getZoneComment')->willReturn('old comment');
        $this->recordManager = $this->createMock(RecordManagerInterface::class);
        // A record moves away when its content changes, as the real preview reports
        $this->recordManager->method('previewEdit')->willReturnCallback(function (array $record): RecordWriteResult {
            $stored = $this->stored[(string)$record['rid']] ?? null;
            $key = ['name' => strtolower((string)$record['name']), 'type' => (string)$record['type'], 'content' => (string)$record['content']];
            $moves = $stored !== null && $stored['content'] !== $record['content'];

            return RecordWriteResult::previewed($moves ? ['name' => $stored['name'], 'type' => $stored['type'], 'content' => $stored['content']] : null, $key);
        });
        $this->soa = $this->createMock(SOARecordManagerInterface::class);
        $this->soa->method('getSOARecord')->willReturn(self::SOA);
        $this->validator = $this->createMock(DnsRecordValidationServiceInterface::class);
        $this->validator->method('validateRecord')->willReturn(ValidationResult::success([]));
        $this->zoneManagement = $this->createMock(ZoneManagementService::class);
        $this->backend = $this->createMock(BackendCapabilitiesInterface::class);
        $this->backend->method('supportsLocalWriteTransaction')->willReturn(false);
    }

    public function testFilingStoresOnlyTheRowsThatDiffer(): void
    {
        $this->recordManager->expects($this->never())->method('editRecord');
        $this->recordManager->expects($this->never())->method('finalizeZone');

        $result = $this->makeService()->fileRecordEdits($this->submission([
            $this->row('5', 'www', '192.0.2.9'),
            $this->row('6', 'mail', '192.0.2.2'),
        ], serial: '2024010101', zoneComment: 'old comment'), 'please apply');

        $this->assertTrue($result->success);
        $this->assertSame(ZoneChangeRequestResult::CODE_OK, $result->code);
        $request = $this->repository->find($result->requestId);
        $this->assertSame(ZoneChangeRequest::KIND_RECORDS, $request->kind);
        $this->assertSame('2024010101', $request->baseSerial);
        $this->assertSame('please apply', $request->requestComment);
        $this->assertNull($request->zoneComment);
        $this->assertCount(1, $request->actions);
        $action = $request->actions[0];
        $this->assertSame('edit', $action['op']);
        $this->assertSame('5', $action['record_id']);
        $this->assertSame('192.0.2.1', $action['before']['content']);
        $this->assertSame('5', $action['before']['id']);
        $this->assertSame(self::ZONE, $action['before']['zone_name']);
        $this->assertSame(['id', 'name', 'type', 'content', 'ttl', 'prio', 'disabled', 'comment', 'zone_name'], array_keys($action['before']));
        $this->assertSame('192.0.2.9', $action['after']['content']);
        $this->assertSame('www.example.com', $action['after']['name']);
        $this->assertSame(3600, $action['after']['ttl']);
    }

    public function testAChangedZoneCommentIsFiledOnItsOwn(): void
    {
        $result = $this->makeService()->fileRecordEdits($this->submission([$this->row('5', 'www', '192.0.2.1')], zoneComment: 'new comment'));

        $this->assertTrue($result->success);
        $this->assertSame('new comment', $this->repository->find($result->requestId)->zoneComment);
        $this->assertSame([], $this->repository->find($result->requestId)->actions);
    }

    public function testNothingDifferentFilesNothing(): void
    {
        $result = $this->makeService()->fileRecordEdits($this->submission([$this->row('5', 'www', '192.0.2.1')], zoneComment: 'old comment'));

        $this->assertFalse($result->success);
        $this->assertSame(ZoneChangeRequestResult::CODE_NO_CHANGES, $result->code);
        $this->assertSame(0, $this->repository->count([]));
    }

    #[TestWith(['CNAME', 'www.example.net', 'www.example.net.'])]
    #[TestWith(['MX', 'mail.example.net', 'mail.example.net.'])]
    #[TestWith(['HTTPS', '1 svc.example.net.', '1 svc.example.net'])]
    #[TestWith(['MINFO', 'a.example.net. b.example.net.', 'a.example.net b.example.net'])]
    #[TestWith(['SOA', 'ns1.example.com. hostmaster.example.com. 2024010101 10800 3600 604800 3600', 'ns1.example.com hostmaster.example.com 2024010101 10800 3600 604800 3600'])]
    #[TestWith(['SOA', 'ns1.example.com. hostmaster.example.com. 2024010101 10800 3600 604800 3600', 'ns1.example.com. hostmaster.example.com 2024010101 10800 3600 604800 3600'])]
    #[TestWith(['SOA', 'ns1.example.com. hostmaster.example.com. 2024010101 10800 3600 604800 3600', 'ns1.example.com hostmaster.example.com. 2024010101 10800 3600 604800 3600'])]
    public function testAnEditOfOnlyTheTrailingDotFilesNothingOnTheApiBackend(string $type, string $stored, string $typed): void
    {
        $this->backend->method('isApiBackend')->willReturn(true);
        $this->stored['5'] = ['type' => $type, 'content' => $stored] + $this->stored['5'];

        $result = $this->makeService()->fileRecordEdits($this->submission([new ZoneEditRow('5', 'www', $type, $typed, 3600, 0, false, null)]));
        $this->assertSame(ZoneChangeRequestResult::CODE_NO_CHANGES, $result->code);
        $this->assertSame(0, $this->repository->count([]));

        // A real edit in the same save is filed without the dot-only row
        $mixed = $this->makeService()->fileRecordEdits($this->submission([new ZoneEditRow('5', 'www', $type, $typed, 3600, 0, false, null), $this->row('6', 'mail', '192.0.2.9')]));
        $this->assertSame(['6'], array_column($this->repository->find($mixed->requestId)->actions, 'record_id'));
    }

    #[TestWith([true, 300, 0, null])]
    #[TestWith([true, 3600, 20, null])]
    #[TestWith([true, 3600, 0, 'new note'])]
    #[TestWith([false, 3600, 0, null])]
    public function testATrailingDotEditThatChangesMoreOrIsStoredAsTypedIsFiled(bool $apiBackend, int $ttl, int $prio, ?string $comment): void
    {
        $this->backend->method('isApiBackend')->willReturn($apiBackend);
        $this->stored['5'] = ['type' => 'MX', 'content' => 'www.example.net'] + $this->stored['5'];

        $result = $this->makeService()->fileRecordEdits($this->submission([new ZoneEditRow('5', 'www', 'MX', 'www.example.net.', $ttl, $prio, false, $comment)]));

        $this->assertTrue($result->success);
        $this->assertCount(1, $this->repository->find($result->requestId)->actions);
    }

    public function testANameWithTwoTrailingDotsStillReachesValidationOnTheApiBackend(): void
    {
        $this->backend->method('isApiBackend')->willReturn(true);
        $this->stored['5'] = ['type' => 'CNAME', 'content' => 'www.example.net'] + $this->stored['5'];
        $this->validator = $this->createMock(DnsRecordValidationServiceInterface::class);
        $this->validator->expects($this->once())->method('validateRecord')->willReturn(ValidationResult::failure('Invalid hostname.'));

        $result = $this->makeService()->fileRecordEdits($this->submission([new ZoneEditRow('5', 'www', 'CNAME', 'www.example.net..', 3600, 0, false, null)]));

        $this->assertSame(ZoneChangeRequestResult::CODE_VALIDATION, $result->code);
    }

    #[TestWith(['ns2.example.com hostmaster.example.com 2024010101 10800 3600 604800 3600'])]
    #[TestWith(['ns1.example.com hostmaster.example.com 2024010102 10800 3600 604800 3600'])]
    #[TestWith(['ns1.example.com.. hostmaster.example.com. 2024010101 10800 3600 604800 3600'])]
    #[TestWith(['ns1.example.com. hostmaster.example.com.. 2024010101 10800 3600 604800 3600'])]
    #[TestWith(['ns1.example.com hostmaster.example.com 2024010101 10800 3600 604800'])]
    public function testAnSoaEditOfMoreThanTheNameDotsIsStillValidatedOnTheApiBackend(string $typed): void
    {
        $this->backend->method('isApiBackend')->willReturn(true);
        $this->stored['5'] = ['type' => 'SOA', 'content' => 'ns1.example.com. hostmaster.example.com. 2024010101 10800 3600 604800 3600'] + $this->stored['5'];
        $this->validator = $this->createMock(DnsRecordValidationServiceInterface::class);
        $this->validator->expects($this->once())->method('validateRecord')->willReturn(ValidationResult::failure('Invalid SOA.'));

        $result = $this->makeService()->fileRecordEdits($this->submission([new ZoneEditRow('5', 'www', 'SOA', $typed, 3600, 0, false, null)]));

        $this->assertSame(ZoneChangeRequestResult::CODE_VALIDATION, $result->code);
    }

    public function testAnEditOfALowercaseStoredRowIsValidatedAndFiledUppercase(): void
    {
        $this->stored['5']['type'] = 'a';
        $this->validator = $this->createMock(DnsRecordValidationServiceInterface::class);
        $this->validator->expects($this->once())->method('validateRecord')
            ->with($this->anything(), self::ZONE_ID, 'A')
            ->willReturn(ValidationResult::success([]));

        $result = $this->makeService()->fileRecordEdits($this->submission([new ZoneEditRow('5', 'www', 'a', '192.0.2.9', 3600, 0, false, null)]));

        $this->assertTrue($result->success);
        $this->assertSame('A', $this->repository->find($result->requestId)->actions[0]['after']['type']);
    }

    public function testAnUntouchedLowercaseStoredRowFilesNothing(): void
    {
        $this->stored['5']['type'] = 'a';

        $result = $this->makeService()->fileRecordEdits($this->submission([new ZoneEditRow('5', 'www', 'a', '192.0.2.1', 3600, 0, false, null)], zoneComment: 'old comment'));

        $this->assertSame(ZoneChangeRequestResult::CODE_NO_CHANGES, $result->code);
    }

    public function testValidationFailureRefusesFiling(): void
    {
        $this->validator = $this->createMock(DnsRecordValidationServiceInterface::class);
        $this->validator->method('validateRecord')->willReturn(ValidationResult::failure('Invalid IP address'));

        $result = $this->makeService()->fileRecordEdits($this->submission([$this->row('5', 'www', 'nope')]));

        $this->assertFalse($result->success);
        $this->assertSame(ZoneChangeRequestResult::CODE_VALIDATION, $result->code);
        $this->assertSame(['Invalid IP address'], $result->errors);
        $this->assertSame(0, $this->repository->count([]));
    }

    private function permissionsDenyingRestrictedTypes(): PermissionService
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('canRequestZoneRecord')->willReturn(false);

        return $permissions;
    }

    public function testFilingAnNsRecordIsRefusedWhenTheRestrictedTypeRuleDenies(): void
    {
        $service = $this->makeService(null, $this->permissionsDenyingRestrictedTypes());

        $added = $service->fileRecordAdd(self::ZONE_ID, self::ZONE, ['name' => 'sub', 'type' => 'ns', 'content' => 'ns1.example.net.', 'ttl' => 300, 'prio' => 0], self::REQUESTER, 'alice');
        $this->assertFalse($added->success);
        $this->assertSame(ZoneChangeRequestResult::CODE_FORBIDDEN, $added->code);
        $this->assertSame(Refusal::FORBIDDEN, $added->refusal);

        // The submitted type is checked: an A row turned into NS is refused
        $edited = $service->fileRecordEdits($this->submission([new ZoneEditRow('5', 'www', 'NS', 'ns1.example.net.', 3600, 0, false, null)]));
        $this->assertSame(ZoneChangeRequestResult::CODE_FORBIDDEN, $edited->code);
    }

    public function testEditingOrDeletingAStoredNsRecordIsRefusedWhenTheRuleDenies(): void
    {
        $this->stored['6']['type'] = 'NS';
        $service = $this->makeService(null, $this->permissionsDenyingRestrictedTypes());

        // The stored type is checked: an NS row submitted as A is still an NS edit
        $edited = $service->fileRecordEdits($this->submission([new ZoneEditRow('6', 'mail', 'A', '192.0.2.9', 3600, 0, false, null)]));
        $this->assertSame(ZoneChangeRequestResult::CODE_FORBIDDEN, $edited->code);

        $deleted = $service->fileRecordDelete(self::ZONE_ID, '6', self::REQUESTER, 'alice');
        $this->assertSame(ZoneChangeRequestResult::CODE_FORBIDDEN, $deleted->code);
    }

    public function testFilingProceedsWhenTheRestrictedTypeRuleAllows(): void
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('canRequestZoneRecord')->willReturn(true);

        $result = $this->makeService(null, $permissions)->fileRecordAdd(self::ZONE_ID, self::ZONE, ['name' => 'sub', 'type' => 'NS', 'content' => 'ns1.example.net.', 'ttl' => 300, 'prio' => 0], self::REQUESTER, 'alice');

        $this->assertTrue($result->success);
    }

    public function testReadOnlyZonesRefuseFiling(): void
    {
        $this->domains = $this->createMock(DomainRepositoryInterface::class);
        $this->domains->method('getDomainType')->willReturn('SLAVE');

        $result = $this->makeService()->fileRecordAdd(self::ZONE_ID, self::ZONE, ['name' => 'x', 'type' => 'A', 'content' => '192.0.2.5', 'ttl' => 300, 'prio' => 0], self::REQUESTER, 'alice');

        $this->assertSame(ZoneChangeRequestResult::CODE_READ_ONLY_ZONE, $result->code);
        $this->assertSame(Refusal::FORBIDDEN, $result->refusal);
    }

    public function testATruncatedSubmissionFilesNothing(): void
    {
        $this->recordManager->expects($this->never())->method('editRecord');

        $result = $this->makeService()->fileRecordEdits($this->submission([$this->row('5', 'www', '192.0.2.9')], truncated: true));

        $this->assertFalse($result->success);
        $this->assertSame(ZoneChangeRequestResult::CODE_TRUNCATED, $result->code);
        $this->assertSame('The form was truncated by the server, so nothing was filed. Submit fewer changes at once.', $result->message);
        $this->assertSame(0, $this->repository->countPending(null));
    }

    public function testOversizedPayloadIsRefusedNotTruncated(): void
    {
        $record = ['name' => 'big', 'type' => 'TXT', 'content' => str_repeat('x', 100), 'ttl' => 300, 'prio' => 0, 'comment' => str_repeat('c', ZoneChangeRequestService::MAX_PAYLOAD_BYTES)];

        $result = $this->makeService()->fileRecordAdd(self::ZONE_ID, self::ZONE, $record, self::REQUESTER, 'alice');

        $this->assertFalse($result->success);
        $this->assertSame(ZoneChangeRequestResult::CODE_PAYLOAD_TOO_LARGE, $result->code);
        $this->assertSame(Refusal::PAYLOAD_TOO_LARGE, $result->refusal);
        $this->assertSame(0, $this->repository->count([]));
    }

    public function testARequestCommentOverTheCapIsRefusedOnEveryFilingPath(): void
    {
        $long = str_repeat('é', ZoneChangeRequestService::MAX_COMMENT_LENGTH + 1);
        $service = $this->makeService();

        $result = $service->fileZoneDelete(self::ZONE_ID, self::REQUESTER, 'alice', $long);
        $this->assertFalse($result->success);
        $this->assertSame(ZoneChangeRequestResult::CODE_VALIDATION, $result->code);
        $this->assertSame(Refusal::INVALID_INPUT, $result->refusal);
        $this->assertSame('The comment field must be at most 2000 characters.', $result->message);

        $record = ['name' => 'big', 'type' => 'TXT', 'content' => 'x', 'ttl' => 300, 'prio' => 0];
        $this->assertSame(ZoneChangeRequestResult::CODE_VALIDATION, $service->fileRecordAdd(self::ZONE_ID, self::ZONE, $record, self::REQUESTER, 'alice', $long)->code);
        $this->assertSame(0, $this->repository->count([]));
    }

    public function testACommentWithBytesThatAreNotUtf8IsRefusedOnEveryFilingPath(): void
    {
        $service = $this->makeService();
        $bad = "caf\xE9";

        $result = $service->fileZoneDelete(self::ZONE_ID, self::REQUESTER, 'alice', $bad);
        $this->assertFalse($result->success);
        $this->assertSame(ZoneChangeRequestResult::CODE_VALIDATION, $result->code);
        $this->assertSame('The comment field contains invalid characters.', $result->message);

        $record = ['name' => 'new', 'type' => 'TXT', 'content' => 'x', 'ttl' => 300, 'prio' => 0, 'comment' => $bad];
        $this->assertSame(ZoneChangeRequestResult::CODE_VALIDATION, $service->fileRecordAdd(self::ZONE_ID, self::ZONE, $record, self::REQUESTER, 'alice')->code);
        $this->assertSame(0, $this->repository->count([]));

        $record['comment'] = 'ok';
        $record['content'] = "caf\xE9";
        $result = $service->fileRecordAdd(self::ZONE_ID, self::ZONE, $record, self::REQUESTER, 'alice');
        $this->assertFalse($result->success);
        $this->assertSame('The record field contains invalid characters.', $result->message);
    }

    public function testARequestCommentAtTheCapIsFiled(): void
    {
        $comment = str_repeat('é', ZoneChangeRequestService::MAX_COMMENT_LENGTH);

        $result = $this->makeService()->fileZoneDelete(self::ZONE_ID, self::REQUESTER, 'alice', $comment);

        $this->assertTrue($result->success);
        $this->assertSame($comment, $this->repository->find($result->requestId)->requestComment);
    }

    public function testAPaddedReviewCommentIsStoredTrimmedAndMeasuredTrimmed(): void
    {
        $padded = str_repeat("\n", 3000) . str_repeat('x', ZoneChangeRequestService::MAX_COMMENT_LENGTH) . '  ';
        $id = $this->makeService()->fileZoneDelete(self::ZONE_ID, self::REQUESTER, 'alice')->requestId;

        $result = $this->makeService()->reject($id, self::REVIEWER, 'bob', $padded);

        $this->assertTrue($result->success);
        $this->assertSame(str_repeat('x', ZoneChangeRequestService::MAX_COMMENT_LENGTH), $this->repository->find($id)->reviewComment);
    }

    public function testAReviewCommentOverTheCapIsRefusedAndTheRequestStaysPending(): void
    {
        $id = $this->makeService()->fileZoneDelete(self::ZONE_ID, self::REQUESTER, 'alice')->requestId;
        $long = str_repeat('x', ZoneChangeRequestService::MAX_COMMENT_LENGTH + 1);

        foreach (['approve', 'reject'] as $decision) {
            $result = $this->makeService()->{$decision}($id, self::REVIEWER, 'bob', $long);

            $this->assertFalse($result->success, $decision);
            $this->assertSame(ZoneChangeRequestResult::CODE_VALIDATION, $result->code, $decision);
        }
        $this->assertSame(ZoneChangeRequest::STATUS_PENDING, $this->repository->find($id)->status);
    }

    public function testFilingAnAddRestoresTheZoneSuffixAndRefusesDuplicates(): void
    {
        $result = $this->makeService()->fileRecordAdd(self::ZONE_ID, self::ZONE, ['name' => 'new', 'type' => 'A', 'content' => '192.0.2.5', 'ttl' => '300', 'prio' => '0', 'comment' => 'why'], self::REQUESTER, 'alice');
        $this->assertTrue($result->success);
        $action = $this->repository->find($result->requestId)->actions[0];
        $this->assertSame('add', $action['op']);
        $this->assertSame(['name' => 'new.example.com', 'type' => 'A', 'content' => '192.0.2.5', 'ttl' => 300, 'prio' => 0, 'disabled' => 0, 'comment' => 'why'], $action['after']);

        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getRecordsByName')->with(self::ZONE_ID, 'new.example.com', 'A')->willReturn([['id' => '9', 'content' => '192.0.2.5']]);
        $duplicate = $this->makeService()->fileRecordAdd(self::ZONE_ID, self::ZONE, ['name' => 'new', 'type' => 'A', 'content' => '192.0.2.5', 'ttl' => 300, 'prio' => 0], self::REQUESTER, 'alice');
        $this->assertSame(ZoneChangeRequestResult::CODE_VALIDATION, $duplicate->code);
        $this->assertSame(Refusal::CONFLICT, $duplicate->refusal);
    }

    public function testFilingAnMxTargetTheZoneHoldsAtAnotherPriorityIsNotADuplicate(): void
    {
        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getRecordsByName')->willReturn([['id' => '9', 'content' => 'mail.example.com', 'prio' => 10]]);

        $added = $this->makeService()->fileRecordAdd(self::ZONE_ID, self::ZONE, ['name' => '', 'type' => 'MX', 'content' => 'mail.example.com', 'ttl' => 300, 'prio' => 20], self::REQUESTER, 'alice');
        $this->assertTrue($added->success);
        $this->assertSame([], $this->makeService()->staleActions($this->repository->find($added->requestId)));

        $duplicate = $this->makeService()->fileRecordAdd(self::ZONE_ID, self::ZONE, ['name' => '', 'type' => 'MX', 'content' => 'mail.example.com', 'ttl' => 300, 'prio' => 10], self::REQUESTER, 'alice');
        $this->assertSame(Refusal::CONFLICT, $duplicate->refusal);
    }

    public function testFilingAKxAnOlderRowHoldsWithItsPreferenceInPrioIsADuplicate(): void
    {
        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getRecordsByName')->willReturn([['id' => '9', 'content' => 'kx.example.com', 'prio' => 20]]);

        $duplicate = $this->makeService()->fileRecordAdd(self::ZONE_ID, self::ZONE, ['name' => '', 'type' => 'KX', 'content' => '20 kx.example.com', 'ttl' => 300, 'prio' => 0], self::REQUESTER, 'alice');
        $this->assertSame(Refusal::CONFLICT, $duplicate->refusal);

        $added = $this->makeService()->fileRecordAdd(self::ZONE_ID, self::ZONE, ['name' => '', 'type' => 'KX', 'content' => '30 kx.example.com', 'ttl' => 300, 'prio' => 0], self::REQUESTER, 'alice');
        $this->assertTrue($added->success);
    }

    public function testAFiledAddKeepsTheValidatedContentAndMatchesItAgainstTheZone(): void
    {
        $this->validator = $this->createMock(DnsRecordValidationServiceInterface::class);
        $this->validator->method('validateRecord')->willReturn(ValidationResult::success(['content' => 'abcd']));

        $result = $this->makeService()->fileRecordAdd(self::ZONE_ID, self::ZONE, ['name' => 'new', 'type' => 'CUSTOM', 'content' => "abcd ", 'ttl' => 300, 'prio' => 0], self::REQUESTER, 'alice');
        $this->assertTrue($result->success);
        $this->assertSame('abcd', $this->repository->find($result->requestId)->actions[0]['after']['content']);

        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getRecordsByName')->willReturn([['id' => '9', 'content' => 'abcd']]);
        $duplicate = $this->makeService()->fileRecordAdd(self::ZONE_ID, self::ZONE, ['name' => 'new', 'type' => 'CUSTOM', 'content' => "abcd ", 'ttl' => 300, 'prio' => 0], self::REQUESTER, 'alice');
        $this->assertSame(Refusal::CONFLICT, $duplicate->refusal);
    }

    public function testFilingAnAddComparesContentLikeTheRecordEditor(): void
    {
        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getRecordsByName')->willReturnCallback(fn(int $zoneId, string $name, string $type): array => match ($type) {
            'TXT' => [['id' => '9', 'content' => '"Hello"']],
            'CNAME' => [['id' => '10', 'content' => 'Target.Example.NET']],
            'AAAA' => [['id' => '11', 'content' => '2001:db8::1']],
            default => [],
        });
        $service = $this->makeService();
        $file = fn(string $type, string $content): ZoneChangeRequestResult => $service->fileRecordAdd(self::ZONE_ID, self::ZONE, ['name' => 'new', 'type' => $type, 'content' => $content, 'ttl' => 300, 'prio' => 0], self::REQUESTER, 'alice');

        $this->assertTrue($file('TXT', '"hello"')->success, 'TXT text differing in case is not a copy');
        $this->assertSame(Refusal::CONFLICT, $file('CNAME', 'target.example.net')->refusal);
        $this->assertSame(Refusal::CONFLICT, $file('AAAA', '2001:0db8:0:0::1')->refusal);
    }

    public function testFilingAnHttpsAddRefusesARowStoredWithAnUnquotedEch(): void
    {
        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getRecordsByName')->willReturn([['id' => '9', 'content' => '1 . alpn=h2 ech=AAAA']]);

        $duplicate = $this->makeService()->fileRecordAdd(self::ZONE_ID, self::ZONE, ['name' => 'new', 'type' => 'HTTPS', 'content' => '1 . alpn=h2 ech=AAAA', 'ttl' => 300, 'prio' => 0], self::REQUESTER, 'alice');

        $this->assertSame(Refusal::CONFLICT, $duplicate->refusal);
    }

    public function testFilingADeleteSnapshotsTheStoredRowAndRefusesOtherZones(): void
    {
        $result = $this->makeService()->fileRecordDelete(self::ZONE_ID, '6', self::REQUESTER, 'alice');
        $this->assertTrue($result->success);
        $action = $this->repository->find($result->requestId)->actions[0];
        $this->assertSame('delete', $action['op']);
        $this->assertSame('6', $action['record_id']);
        $this->assertSame('mail.example.com', $action['before']['name']);

        $this->stored['8'] = ['id' => '8', 'domain_id' => 99, 'name' => 'x.other.test', 'type' => 'A', 'content' => '192.0.2.8', 'ttl' => 60, 'prio' => 0, 'disabled' => 0];
        $foreign = $this->makeService()->fileRecordDelete(self::ZONE_ID, 8, self::REQUESTER, 'alice');
        $this->assertSame(ZoneChangeRequestResult::CODE_RECORD_NOT_FOUND, $foreign->code);
        $this->assertSame(Refusal::NOT_FOUND, $foreign->refusal);
    }

    public function testApproveReplaysAddEditAndDeleteInOrderAndFinalizesOnce(): void
    {
        $this->recordManager->method('addRecordGetId')->willReturnCallback(function (int $zoneId, string $name, string $type, string $content, int $ttl, mixed $prio, int $disabled, bool $finalize): RecordWriteResult {
            $this->calls[] = "add:$name:$content:" . ($finalize ? 'finalize' : 'batch');
            return RecordWriteResult::ok(77);
        });
        $this->recordManager->method('editRecord')->willReturnCallback(function (array $record, bool $finalize): RecordWriteResult {
            $this->calls[] = "edit:{$record['rid']}:{$record['content']}:" . ($finalize ? 'finalize' : 'batch');
            return RecordWriteResult::ok();
        });
        $this->recordManager->method('deleteRecord')->willReturnCallback(function (int|string $rid, bool $finalize): RecordWriteResult {
            $this->calls[] = "delete:$rid:" . ($finalize ? 'finalize' : 'batch');
            return RecordWriteResult::ok();
        });
        $this->recordManager->method('editZoneComment')->willReturnCallback(function (int $zoneId, string $comment): RecordWriteResult {
            $this->calls[] = "zone_comment:$comment";
            return RecordWriteResult::ok();
        });
        $this->recordManager->expects($this->once())->method('finalizeZone')->with(self::ZONE_ID, true, false)->willReturnCallback(function (): void {
            $this->calls[] = 'finalize';
        });
        $id = $this->fileThreeActions(zoneComment: 'approved comment');
        $scoped = [];
        $changeset = function (?int $zoneId, ?string $comment, callable $work) use (&$scoped): mixed {
            $scoped[] = [$zoneId, $comment];
            return $work();
        };

        $result = $this->makeService($changeset)->approve($id, self::REVIEWER, 'bob', 'ok by me');

        $this->assertTrue($result->success, $result->message);
        $this->assertSame([
            'add:new.example.com:192.0.2.5:batch',
            'edit:5:192.0.2.9:batch',
            'delete:6:batch',
            'zone_comment:approved comment',
            'finalize',
        ], $this->calls);
        $this->assertSame([[self::ZONE_ID, 'Change request #' . $id . ' from alice: reason given']], $scoped);
        $request = $this->repository->find($id);
        $this->assertSame(ZoneChangeRequest::STATUS_APPROVED, $request->status);
        $this->assertSame(self::REVIEWER, $request->reviewerId);
        $this->assertSame('ok by me', $request->reviewComment);
        $this->assertNotNull($request->appliedAt);
        $this->assertNull($request->error);
    }

    public function testApproveWritesAnAuditLineForAnAddedAndADeletedRecord(): void
    {
        $this->recordManager->method('addRecordGetId')->willReturn(RecordWriteResult::ok(77));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->recordManager->method('deleteRecord')->willReturn(RecordWriteResult::ok());
        $this->audit = $this->createMock(AuditService::class);
        $this->audit->expects($this->once())->method('logRecordAdd')->with(self::ZONE_ID, 'A', 'new.example.com', '192.0.2.5', 300, 0);
        $this->audit->expects($this->once())->method('logRecordDelete')->with(self::ZONE_ID, 'A', 'mail.example.com', '192.0.2.2', $this->anything(), $this->anything());
        $id = $this->fileThreeActions();

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertTrue($result->success, (string)$result->message);
    }

    public function testAnApprovalThatIsRolledBackLogsNoAddOrDelete(): void
    {
        $this->backend = $this->createMock(BackendCapabilitiesInterface::class);
        $this->backend->method('supportsLocalWriteTransaction')->willReturn(true);
        $this->recordManager->method('addRecordGetId')->willReturn(RecordWriteResult::ok(77));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::failure('Invalid IP address'));
        $this->audit = $this->createMock(AuditService::class);
        $this->audit->expects($this->never())->method('logRecordAdd');
        $this->audit->expects($this->never())->method('logRecordDelete');
        $id = $this->fileThreeActions();

        $this->assertFalse($this->makeService()->approve($id, self::REVIEWER, 'bob')->success);
    }

    public function testApproveOnATransactionalBackendBumpsInsideAndRectifiesAfterTheCommit(): void
    {
        $this->backend = $this->createMock(BackendCapabilitiesInterface::class);
        $this->backend->method('supportsLocalWriteTransaction')->willReturn(true);
        $this->recordManager->method('addRecordGetId')->willReturnCallback(function (): RecordWriteResult {
            $this->assertTrue((new PdoTransaction($this->db))->inTransaction());
            return RecordWriteResult::ok(77);
        });
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->recordManager->method('deleteRecord')->willReturn(RecordWriteResult::ok());
        $this->soa->expects($this->once())->method('updateSOASerial')->with(self::ZONE_ID)->willReturnCallback(function (): bool {
            $this->assertTrue((new PdoTransaction($this->db))->inTransaction());
            return true;
        });
        $this->recordManager->expects($this->once())->method('finalizeZone')->with(self::ZONE_ID, false)->willReturnCallback(function (): void {
            $this->assertFalse((new PdoTransaction($this->db))->inTransaction());
        });
        $id = $this->fileThreeActions();

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertTrue($result->success, $result->message);
        $this->assertFalse((new PdoTransaction($this->db))->inTransaction());
        $this->assertSame(ZoneChangeRequest::STATUS_APPROVED, $this->repository->find($id)->status);
    }

    public function testAnApprovedSwapReplaysOnATransactionalBackend(): void
    {
        $this->backend = $this->createMock(BackendCapabilitiesInterface::class);
        $this->backend->method('supportsLocalWriteTransaction')->willReturn(true);
        $this->stored['7'] = $this->stored('7', 'www', '192.0.2.2');
        // The record manager's duplicate check: another row holding the content is a copy unless it moves away
        $this->recordManager->method('editRecord')->willReturnCallback(function (array $record, bool $finalize, ?array $comment, bool $dryRun, array $vacated): RecordWriteResult {
            foreach ($this->stored as $id => $row) {
                if ((string)$id !== (string)$record['rid'] && $row['name'] === $record['name'] && $row['content'] === $record['content'] && ($vacated[$id] ?? null) !== $row['content']) {
                    return RecordWriteResult::failure('A record with this hostname, type, and content already exists.', Refusal::CONFLICT);
                }
            }
            $this->stored[(string)$record['rid']]['content'] = $record['content'];

            return RecordWriteResult::ok();
        });
        $id = $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', 'swap', '2024010101', [
            $this->swapEdit('5', '192.0.2.1', '192.0.2.2'),
            $this->swapEdit('7', '192.0.2.2', '192.0.2.1'),
        ], null);
        $this->audit = $this->createMock(AuditService::class);
        $this->audit->expects($this->exactly(2))->method('logRecordEdit')->willReturnCallback(function (): void {
            $this->assertFalse((new PdoTransaction($this->db))->inTransaction(), 'An audit line is written only after the commit');
        });

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertTrue($result->success, (string)$result->message);
        $this->assertSame('192.0.2.2', $this->stored['5']['content']);
        $this->assertSame('192.0.2.1', $this->stored['7']['content']);
    }

    public function testAnApprovalThatIsRolledBackLogsNoEdit(): void
    {
        $this->backend = $this->createMock(BackendCapabilitiesInterface::class);
        $this->backend->method('supportsLocalWriteTransaction')->willReturn(true);
        $this->stored['7'] = $this->stored('7', 'www', '192.0.2.2');
        $this->recordManager->method('editRecord')->willReturnCallback(fn(array $record): RecordWriteResult => (string)$record['rid'] === '7'
            ? RecordWriteResult::failure('Invalid IP address')
            : RecordWriteResult::ok());
        $id = $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', 'swap', '2024010101', [
            $this->swapEdit('5', '192.0.2.1', '192.0.2.9'),
            $this->swapEdit('7', '192.0.2.2', '192.0.2.8'),
        ], null);
        $this->audit = $this->createMock(AuditService::class);
        $this->audit->expects($this->never())->method('logRecordEdit');

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertFalse($result->success);
        $this->assertSame('Action 2 (edit) failed: Invalid IP address. Nothing was applied.', $this->repository->find($id)->error);
    }

    public function testAnApprovedSwapIsRectifiedBeforeItsAuditLinesAreWritten(): void
    {
        $order = [];
        $this->backend = $this->createMock(BackendCapabilitiesInterface::class);
        $this->backend->method('supportsLocalWriteTransaction')->willReturn(true);
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->recordManager->method('finalizeZone')->willReturnCallback(function () use (&$order): void {
            $order[] = 'rectify';
        });
        $id = $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', null, '2024010101', [
            $this->swapEdit('5', '192.0.2.1', '192.0.2.9'),
        ], null);
        $this->audit = $this->createMock(AuditService::class);
        $this->audit->method('logRecordEdit')->willReturnCallback(function () use (&$order): void {
            $order[] = 'audit';
        });

        $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertSame(['rectify', 'audit'], $order);
    }

    /** @return array<string, mixed> */
    private function swapEdit(string $recordId, string $before, string $after): array
    {
        return [
            'op' => 'edit',
            'record_id' => $recordId,
            'before' => ['name' => 'www.example.com', 'type' => 'A', 'content' => $before],
            'after' => ['name' => 'www.example.com', 'type' => 'A', 'content' => $after, 'ttl' => 3600, 'prio' => 0, 'disabled' => 0, 'comment' => ''],
        ];
    }

    public function testARefusedWriteMarksTheRequestFailedAndStops(): void
    {
        $this->recordManager->method('addRecordGetId')->willReturn(RecordWriteResult::ok(77));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::forbidden('You do not have permission to edit this record.'));
        $this->recordManager->expects($this->never())->method('deleteRecord');
        $this->recordManager->expects($this->never())->method('finalizeZone');
        $id = $this->fileThreeActions();

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertFalse($result->success);
        $this->assertSame(ZoneChangeRequestResult::CODE_APPLY_FAILED, $result->code);
        $this->assertSame(Refusal::FORBIDDEN, $result->refusal);
        $this->assertSame($id, $result->requestId);
        $request = $this->repository->find($id);
        $this->assertSame(ZoneChangeRequest::STATUS_FAILED, $request->status);
        $this->assertSame('Action 2 (edit) failed: You do not have permission to edit this record. Applied before the failure: 1.', $request->error);
        $this->assertSame(self::REVIEWER, $request->reviewerId);
    }

    public function testARefusedZoneCommentMarksTheRequestFailedAfterTheRecords(): void
    {
        $this->recordManager->method('addRecordGetId')->willReturn(RecordWriteResult::ok(77));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->recordManager->method('deleteRecord')->willReturn(RecordWriteResult::ok());
        $this->recordManager->method('editZoneComment')->willReturn(RecordWriteResult::forbidden('You do not have the permission to edit this comment.'));
        $this->recordManager->expects($this->never())->method('finalizeZone');
        $id = $this->fileThreeActions(zoneComment: 'approved comment');

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertFalse($result->success);
        $this->assertSame(ZoneChangeRequestResult::CODE_APPLY_FAILED, $result->code);
        $this->assertSame(Refusal::FORBIDDEN, $result->refusal);
        $this->assertSame(
            'Action 4 (zone_comment) failed: You do not have the permission to edit this comment. Applied before the failure: 1, 2, 3.',
            $this->repository->find($id)->error
        );
    }

    public function testARefusedWriteOnATransactionalBackendRollsBack(): void
    {
        $this->backend = $this->createMock(BackendCapabilitiesInterface::class);
        $this->backend->method('supportsLocalWriteTransaction')->willReturn(true);
        $this->recordManager->method('addRecordGetId')->willReturn(RecordWriteResult::ok(77));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::failure('Invalid IP address'));
        $this->soa->expects($this->never())->method('updateSOASerial');
        $id = $this->fileThreeActions();

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertFalse($result->success);
        $this->assertFalse((new PdoTransaction($this->db))->inTransaction());
        $this->assertSame('Action 2 (edit) failed: Invalid IP address. Nothing was applied.', $this->repository->find($id)->error);
    }

    public function testAnEditWhoseRecordVanishedFailsAndADeleteWhoseRecordVanishedIsSatisfied(): void
    {
        unset($this->stored['5'], $this->stored['6']);
        $this->recordManager->method('addRecordGetId')->willReturn(RecordWriteResult::ok(77));
        $this->recordManager->expects($this->never())->method('deleteRecord');
        $id = $this->fileThreeActions();

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertSame(Refusal::NOT_FOUND, $result->refusal);
        $this->assertStringStartsWith('Action 2 (edit) failed: Record not found.', $this->repository->find($id)->error);

        $deleteOnly = $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', null, null, [
            ['op' => 'delete', 'record_id' => '6', 'before' => ['name' => 'mail.example.com', 'type' => 'A', 'content' => '192.0.2.2']],
        ], null);
        $this->assertTrue($this->makeService()->approve($deleteOnly, self::REVIEWER, 'bob')->success);
    }

    private function fileDeleteOnly(): int
    {
        return $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', null, null, [
            ['op' => 'delete', 'record_id' => '6', 'before' => ['name' => 'mail.example.com', 'type' => 'A', 'content' => '192.0.2.2']],
        ], null);
    }

    public function testRequesterApproveIsRefusedWhenSelfApprovalIsOff(): void
    {
        $this->recordManager->expects($this->never())->method('deleteRecord');
        $id = $this->fileDeleteOnly();

        $result = $this->makeService(allowSelfApproval: false)->approve($id, self::REQUESTER, 'alice');

        $this->assertFalse($result->success);
        $this->assertSame(ZoneChangeRequestResult::CODE_SELF_APPROVAL, $result->code);
        $this->assertSame(Refusal::FORBIDDEN, $result->refusal);
        $this->assertSame(ZoneChangeRequest::STATUS_PENDING, $this->repository->find($id)->status);
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function zoneNoLongerThere(): array
    {
        return [
            'zone deleted' => [null],
            'id reused by another zone' => ['other.example.com'],
        ];
    }

    #[DataProvider('zoneNoLongerThere')]
    public function testApproveIsRefusedOnceTheZoneIdNoLongerNamesTheRequestedZone(?string $currentName): void
    {
        $this->recordManager->expects($this->never())->method('deleteRecord');
        $id = $this->fileDeleteOnly();
        $this->domains = $this->createMock(DomainRepositoryInterface::class);
        $this->domains->method('getDomainType')->willReturn('MASTER');
        $this->domains->method('getDomainNameById')->willReturn($currentName);

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertFalse($result->success);
        $this->assertSame(ZoneChangeRequestResult::CODE_ZONE_GONE, $result->code);
        $this->assertSame(Refusal::CONFLICT, $result->refusal);
        $this->assertSame(ZoneChangeRequest::STATUS_PENDING, $this->repository->find($id)->status);
    }

    public function testRequesterApproveIsAllowedWhenSelfApprovalIsOn(): void
    {
        unset($this->stored['6']);
        $id = $this->fileDeleteOnly();

        $this->assertTrue($this->makeService(allowSelfApproval: true)->approve($id, self::REQUESTER, 'alice')->success);
    }

    public function testAnotherReviewerStillApprovesWhenSelfApprovalIsOff(): void
    {
        unset($this->stored['6']);
        $id = $this->fileDeleteOnly();

        $this->assertTrue($this->makeService(allowSelfApproval: false)->approve($id, self::REVIEWER, 'bob')->success);
    }

    public function testARequestFromADeletedRequesterIsApprovedWhenSelfApprovalIsOff(): void
    {
        unset($this->stored['6']);
        $id = $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, null, 'gone', null, null, [[
            'op' => 'delete',
            'record_id' => '6',
            'before' => ['name' => 'old.example.com', 'type' => 'A', 'content' => '192.0.2.6'],
        ]], null);

        $this->assertTrue($this->makeService(allowSelfApproval: false)->approve($id, self::REVIEWER, 'bob')->success);
    }

    public function testRequesterMayStillRejectWhenSelfApprovalIsOff(): void
    {
        $id = $this->fileDeleteOnly();

        $result = $this->makeService(allowSelfApproval: false)->reject($id, self::REQUESTER, 'alice');

        $this->assertTrue($result->success);
        $this->assertSame(ZoneChangeRequest::STATUS_REJECTED, $this->repository->find($id)->status);
    }

    public function testApprovingAZoneDeleteRequestDeletesTheZone(): void
    {
        $this->zoneManagement->expects($this->once())->method('deleteZone')->with(self::ZONE_ID)->willReturn(['success' => true, 'message' => 'Zone deleted successfully']);
        $this->recordManager->expects($this->never())->method('finalizeZone');
        $id = $this->makeService()->fileZoneDelete(self::ZONE_ID, self::REQUESTER, 'alice', 'retire it')->requestId;
        $this->assertSame(ZoneChangeRequest::KIND_ZONE_DELETE, $this->repository->find($id)->kind);

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertTrue($result->success);
        $this->assertSame(ZoneChangeRequest::STATUS_APPROVED, $this->repository->find($id)->status);
    }

    public function testAnApprovedZoneDeleteKeepsAZoneFileSnapshot(): void
    {
        $order = [];
        $this->zoneManagement->method('deleteZone')->willReturnCallback(function () use (&$order): array {
            $order[] = 'delete';
            return ['success' => true, 'message' => 'Zone deleted successfully'];
        });
        $snapshot = function (int $zoneId, string $zoneName) use (&$order): string {
            $order[] = 'snapshot';
            return "\$ORIGIN $zoneName.\n";
        };
        $id = $this->makeService()->fileZoneDelete(self::ZONE_ID, self::REQUESTER, 'alice')->requestId;

        $this->assertTrue($this->makeService(zoneSnapshot: $snapshot)->approve($id, self::REVIEWER, 'bob')->success);

        $this->assertSame(['snapshot', 'delete'], $order);
        $this->assertSame("\$ORIGIN example.com.\n", $this->repository->find($id)->snapshot);
    }

    public function testAnOversizedSnapshotIsNotKept(): void
    {
        $this->zoneManagement->method('deleteZone')->willReturn(['success' => true, 'message' => 'Zone deleted successfully']);
        $id = $this->makeService()->fileZoneDelete(self::ZONE_ID, self::REQUESTER, 'alice')->requestId;

        $this->assertTrue($this->makeService(zoneSnapshot: fn(): string => str_repeat('x', ZoneChangeRequestService::MAX_PAYLOAD_BYTES + 1))->approve($id, self::REVIEWER, 'bob')->success);

        $this->assertNull($this->repository->find($id)->snapshot);
    }

    public function testAFailedZoneDeleteMarksTheRequestFailed(): void
    {
        $this->zoneManagement->method('deleteZone')->willReturn(['success' => false, 'message' => 'Zone not found', 'refusal' => Refusal::NOT_FOUND]);
        $id = $this->makeService()->fileZoneDelete(self::ZONE_ID, self::REQUESTER, 'alice')->requestId;

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertSame(Refusal::NOT_FOUND, $result->refusal);
        $this->assertSame('Zone not found', $this->repository->find($id)->error);
        $this->assertSame(ZoneChangeRequest::STATUS_FAILED, $this->repository->find($id)->status);
    }

    public function testAZoneDeleteNeedsTheReviewersDeletePermission(): void
    {
        $this->zoneManagement->expects($this->never())->method('deleteZone');
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('canPerformZoneAction')->willReturn(false);
        $permissions->method('hasPermission')->willReturn(false);
        $id = $this->makeService()->fileZoneDelete(self::ZONE_ID, self::REQUESTER, 'alice')->requestId;

        $result = $this->makeService(null, $permissions)->approve($id, self::REVIEWER, 'bob');

        $this->assertFalse($result->success);
        $this->assertSame(Refusal::FORBIDDEN, $result->refusal);
        $this->assertSame(ZoneChangeRequest::STATUS_FAILED, $this->repository->find($id)->status);
    }

    public function testAZoneDeleteRunsWhenTheReviewerMayDeleteOwnZones(): void
    {
        $this->zoneManagement->expects($this->once())->method('deleteZone')->willReturn(['success' => true, 'message' => 'Zone deleted successfully']);
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('canPerformZoneAction')->with(self::REVIEWER, self::ZONE_ID, 'zone_delete_own')->willReturn(true);
        $id = $this->makeService()->fileZoneDelete(self::ZONE_ID, self::REQUESTER, 'alice')->requestId;

        $this->assertTrue($this->makeService(null, $permissions)->approve($id, self::REVIEWER, 'bob')->success);
    }

    public function testADecisionAlreadyTakenElsewhereIsReportedNotApplied(): void
    {
        $this->recordManager->expects($this->never())->method('editRecord');
        $id = $this->makeService()->fileRecordEdits($this->submission([$this->row('5', 'www', '192.0.2.9')]))->requestId;
        // Another reviewer decided between the pending check and the claim
        $this->repository->markReviewed($id, ZoneChangeRequest::STATUS_REJECTED, 11, 'carol', null);

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertSame(ZoneChangeRequestResult::CODE_NOT_PENDING, $result->code);
        $this->assertSame(ZoneChangeRequest::STATUS_REJECTED, $this->repository->find($id)->status);
        $this->assertSame('carol', $this->repository->find($id)->reviewerName);
    }

    public function testFilingRefusesARowFromAnotherZone(): void
    {
        $this->stored['77'] = ['id' => '77', 'domain_id' => 99, 'name' => 'secret.other.test', 'type' => 'A', 'content' => '198.51.100.1', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0];

        $result = $this->makeService()->fileRecordEdits($this->submission([$this->row('77', 'secret', '198.51.100.2')]));

        $this->assertFalse($result->success);
        $this->assertSame(ZoneChangeRequestResult::CODE_VALIDATION, $result->code);
        $this->assertSame(['Record 77 was not found in this zone.'], $result->errors);
        $this->assertSame(0, $this->repository->countPending(null));
    }

    public function testTheNotifierHearsAboutFilingAndEveryDecision(): void
    {
        $heard = [];
        $notifier = $this->createMock(ChangeRequestNotifierInterface::class);
        $notifier->method('requestFiled')->willReturnCallback(function (ZoneChangeRequest $r) use (&$heard): void {
            $heard[] = 'filed:' . $r->status;
        });
        $notifier->method('requestDecided')->willReturnCallback(function (ZoneChangeRequest $r) use (&$heard): void {
            $heard[] = 'decided:' . $r->status;
        });
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $service = $this->makeService(null, null, $notifier);

        $approved = $service->fileRecordEdits($this->submission([$this->row('5', 'www', '192.0.2.9')]))->requestId;
        $service->approve($approved, self::REVIEWER, 'bob');
        $rejected = $service->fileRecordEdits($this->submission([$this->row('6', 'mail', '192.0.2.3')]))->requestId;
        $service->reject($rejected, self::REVIEWER, 'bob', 'no');
        $this->zoneManagement->method('deleteZone')->willReturn(['success' => false, 'message' => 'Zone not found', 'refusal' => Refusal::NOT_FOUND]);
        $failed = $service->fileZoneDelete(self::ZONE_ID, self::REQUESTER, 'alice')->requestId;
        $service->approve($failed, self::REVIEWER, 'bob');

        $this->assertSame(['filed:pending', 'decided:approved', 'filed:pending', 'decided:rejected', 'filed:pending', 'decided:failed'], $heard);
    }

    public function testARequiredReasonIsCheckedWhenFiling(): void
    {
        $service = $this->makeService(requireComment: true);

        $refused = $service->fileRecordEdits($this->submission([$this->row('5', 'www', '192.0.2.9')]));
        $this->assertFalse($refused->success);
        $this->assertSame(ZoneChangeRequestResult::CODE_VALIDATION, $refused->code);
        $this->assertSame(0, $this->repository->countPending(null));

        $this->assertTrue($service->fileRecordEdits($this->submission([$this->row('5', 'www', '192.0.2.9')]), 'because')->success);
    }

    public function testCancellingTellsTheNotifier(): void
    {
        $notifier = $this->createMock(ChangeRequestNotifierInterface::class);
        $notifier->expects($this->once())->method('requestCancelled')
            ->with($this->callback(fn(ZoneChangeRequest $r): bool => $r->status === ZoneChangeRequest::STATUS_CANCELLED));
        $service = $this->makeService(null, null, $notifier);
        $id = $service->fileRecordEdits($this->submission([$this->row('5', 'www', '192.0.2.9')]))->requestId;

        $this->assertTrue($service->cancel($id, self::REQUESTER)->success);
    }

    public function testAFailedRequestCanBeTriedAgainAndSkipsWhatAlreadyLanded(): void
    {
        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getRecordFromId')->willReturnCallback(fn(int|string $id): ?array => $this->stored[(string)$id] ?? null);
        // The add of the first attempt landed in full before the edit failed
        $this->records->method('getRecordsByName')->willReturnCallback(fn(int $z, string $name): array => $name === 'new.example.com'
            ? [['id' => '9', 'domain_id' => self::ZONE_ID, 'name' => 'new.example.com', 'type' => 'A', 'content' => '192.0.2.5', 'ttl' => 300, 'prio' => 0, 'disabled' => 0]]
            : []);
        $this->records->method('recordExists')->willReturn(false);
        $this->recordManager->expects($this->never())->method('addRecordGetId');
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->recordManager->method('deleteRecord')->willReturn(RecordWriteResult::ok());
        $id = $this->fileThreeActions();
        $this->repository->markReviewed($id, ZoneChangeRequest::STATUS_APPROVED, self::REVIEWER, 'bob', null);
        $this->repository->markFailed($id, 'Action 2 (edit) failed: boom. Applied before the failure: 1.');

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob', 'fixed');

        $this->assertTrue($result->success, $result->message);
        $request = $this->repository->find($id);
        $this->assertSame(ZoneChangeRequest::STATUS_APPROVED, $request->status);
        $this->assertNull($request->error);
        $this->assertNotNull($request->appliedAt);
    }

    public function testAnAddTheApiBackendHoldsWithItsTargetDottedIsADuplicate(): void
    {
        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getRecordsByName')->willReturn([['id' => '9', 'content' => 'admin.example.com. errors.example.com.', 'prio' => 0]]);
        $row = ['name' => 'new.example.com', 'type' => 'MINFO', 'content' => 'admin.example.com errors.example.com', 'ttl' => 300, 'prio' => 0];
        $id = $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', null, null, [['op' => 'add', 'after' => $row]], null);
        $request = $this->repository->find($id);

        // SQL mode stores the content as typed, so there the two are different records
        $this->assertSame([], $this->makeService()->staleActions($request));
        $this->assertTrue($this->makeService()->fileRecordAdd(self::ZONE_ID, self::ZONE, $row, self::REQUESTER, 'alice')->success);

        $this->backend->method('isApiBackend')->willReturn(true);
        $this->assertSame([0], $this->makeService()->staleActions($request));
        $this->assertSame(Refusal::CONFLICT, $this->makeService()->fileRecordAdd(self::ZONE_ID, self::ZONE, $row, self::REQUESTER, 'alice')->refusal);
    }

    public function testARetrySkipsWhatTheApiBackendAlreadyHoldsWithItsTargetDotted(): void
    {
        $this->backend->method('isApiBackend')->willReturn(true);
        $row = fn(string $id, string $name, string $content): array => ['id' => $id, 'domain_id' => self::ZONE_ID, 'name' => $name, 'type' => 'LP', 'content' => $content, 'ttl' => 300, 'prio' => 0, 'disabled' => 0];
        $this->records = $this->createMock(RecordRepositoryInterface::class);
        // The edited record's old id no longer resolves, as its content is part of the id
        $this->records->method('getRecordFromId')->willReturn(null);
        $this->records->method('getRecordsByName')->willReturnCallback(fn(int $zoneId, string $name): array => match ($name) {
            'new.example.com' => [$row('added', $name, '10 a.example.com.')],
            'www.example.com' => [$row('edited', $name, '10 c.example.com.')],
            default => [],
        });
        $this->recordManager->expects($this->never())->method('addRecordGetId');
        $this->recordManager->expects($this->never())->method('editRecord');
        $filed = fn(string $name, string $content): array => ['name' => $name, 'type' => 'LP', 'content' => $content, 'ttl' => 300, 'prio' => 0, 'disabled' => false];
        $id = $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', null, null, [
            ['op' => 'add', 'after' => $filed('new.example.com', '10 a.example.com')],
            ['op' => 'edit', 'record_id' => 'old-encoded-id', 'before' => $filed('www.example.com', '10 b.example.com.'), 'after' => $filed('www.example.com', '10 c.example.com')],
        ], null);
        $this->repository->markReviewed($id, ZoneChangeRequest::STATUS_APPROVED, self::REVIEWER, 'bob', null);
        $this->repository->markFailed($id, 'Action 3 failed: boom. Applied before the failure: 1, 2.');

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertTrue($result->success, (string)$result->message);
    }

    #[TestWith([false, '2027010101', '2027010101', '2027010101', '2027010109'])]
    #[TestWith([false, null, '2027010101', '2027010101', '2027010109'])]
    #[TestWith([false, '2027010101', '2027010103', '2027010101', '2027010109'])]
    #[TestWith([false, '2027010101', '2027010101', '2027020200', '2027020200'])]
    #[TestWith([true, '2027010101', '2027010101', '2027010101', '2027010109'])]
    #[TestWith([true, '2027010101', '2027010101', '2027020200', '2027020200'])]
    public function testAnApprovedSoaEditFollowsTheLiveSoa(bool $apiBackend, ?string $baseSerial, string $storedSerial, string $filedSerial, string $writtenSerial): void
    {
        $writes = $this->liveSoaZone($apiBackend);
        $filedId = $this->putSoa($apiBackend, $this->soaContent('ns1', $storedSerial));
        $id = $this->fileSoaEdit($filedId, $this->soaContent('ns1', $storedSerial), $this->soaContent('ns2', $filedSerial), $baseSerial);
        $liveId = $this->putSoa($apiBackend, $this->soaContent('ns1', '2027010109'));

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertTrue($result->success, (string)$result->message);
        $this->assertSame([[$liveId, $this->soaContent('ns2', $writtenSerial)]], array_map(fn(array $r): array => [(string)$r['rid'], $r['content']], $writes->getArrayCopy()));
    }

    public function testTheSerialIsBumpedFromTheLiveOneOnATransactionalBackend(): void
    {
        $this->backend = $this->createMock(BackendCapabilitiesInterface::class);
        $this->backend->method('supportsLocalWriteTransaction')->willReturn(true);
        $this->liveSoaZone(false, fn(array $record): string => $this->putSoa(false, $record['content']));
        $filedId = $this->putSoa(false, $this->soaContent('ns1', '2027010101'));
        $id = $this->fileSoaEdit($filedId, $this->soaContent('ns1', '2027010101'), $this->soaContent('ns2', '2027010101'), '2027010101');
        $this->putSoa(false, $this->soaContent('ns1', '2027010109'));
        $bumpedFrom = [];
        $this->soa->method('updateSOASerial')->willReturnCallback(function () use (&$bumpedFrom): bool {
            $bumpedFrom[] = $this->stored['1']['content'];
            return true;
        });

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertTrue($result->success, (string)$result->message);
        $this->assertSame([$this->soaContent('ns2', '2027010109')], $bumpedFrom);
    }

    public function testAnSoaEditAfterAnotherEditOfTheSameRequestIsApplied(): void
    {
        $this->stored = ['5' => $this->stored('5', 'www', '192.0.2.1')];
        $writes = $this->liveSoaZone(true, function (array $record): void {
            // PowerDNS raises the serial for the first write, which changes the id of the SOA
            if ($record['type'] === 'A') {
                $this->putSoa(true, $this->soaContent('ns1', '2027010102'));
            }
        });
        $soaId = $this->putSoa(true, $this->soaContent('ns1', '2027010101'));
        $www = ['name' => 'www.example.com', 'type' => 'A', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0];
        $id = $this->fileSoaEdit($soaId, $this->soaContent('ns1', '2027010101'), $this->soaContent('ns2', '2027010101'), '2027010101', [
            ['op' => 'edit', 'record_id' => '5', 'before' => $www + ['content' => '192.0.2.1'], 'after' => $www + ['content' => '192.0.2.9']],
        ]);

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertTrue($result->success, (string)$result->message);
        $this->assertSame(['192.0.2.9', $this->soaContent('ns2', '2027010102')], array_column($writes->getArrayCopy(), 'content'));
    }

    public function testARetryAcceptsAnSoaEditThatLandedBeforeTheSerialMovedOn(): void
    {
        $this->liveSoaZone(true);
        $filedId = $this->putSoa(true, $this->soaContent('ns1', '2027010101'));
        $id = $this->fileSoaEdit($filedId, $this->soaContent('ns1', '2027010101'), 'ns2.example.com hostmaster.example.com 2027010101 10800 3600 604800 3600', '2027010101');
        $this->putSoa(true, $this->soaContent('ns2', '2027010102'));
        $this->repository->markReviewed($id, ZoneChangeRequest::STATUS_APPROVED, self::REVIEWER, 'bob', null);
        $this->repository->markFailed($id, 'Action 2 (edit) failed: boom. Applied before the failure: 1.');

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertTrue($result->success, (string)$result->message);
    }

    #[TestWith([false, '2027010101', '2027010101', '2027010109', '2027010120'])]
    #[TestWith([true, '2027010101', '2027010101', '2027010109', '2027010120'])]
    #[TestWith([true, null, '2027010101', '2027010109', '2027010120'])]
    #[TestWith([false, '2027010101', '2027020200', '2027020200', '2027020200'])]
    #[TestWith([true, '2027010101', '2027020200', '2027020200', '2027020200'])]
    #[TestWith([true, null, '2027020200', '2027020200', '2027020200'])]
    public function testAnSoaEditFromAnOutdatedFormIsFiledAgainstTheLiveSoa(bool $apiBackend, ?string $formSerial, string $typedSerial, string $filedSerial, string $writtenSerial): void
    {
        $writes = $this->liveSoaZone($apiBackend);
        $formId = $this->putSoa($apiBackend, $this->soaContent('ns1', '2027010101'));
        $liveId = $this->putSoa($apiBackend, $this->soaContent('ns1', '2027010109'));

        $filed = $this->makeService()->fileRecordEdits($this->submission([$this->soaRow($formId, $this->soaContent('ns2', $typedSerial))], $formSerial));

        $this->assertTrue($filed->success, implode(' ', $filed->errors));
        $request = $this->repository->find($filed->requestId);
        $this->assertSame($formSerial, $request->baseSerial);
        $this->assertCount(1, $request->actions);
        $this->assertSame($liveId, $request->actions[0]['record_id']);
        $this->assertSame($this->soaContent('ns1', '2027010109'), $request->actions[0]['before']['content']);
        $this->assertSame($this->soaContent('ns2', $filedSerial), $request->actions[0]['after']['content']);

        $this->putSoa($apiBackend, $this->soaContent('ns1', '2027010120'));
        $this->assertTrue($this->makeService()->approve($filed->requestId, self::REVIEWER, 'bob')->success);
        $this->assertSame([$this->soaContent('ns2', $writtenSerial)], array_column($writes->getArrayCopy(), 'content'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnUntouchedSoaOfAnOutdatedFormIsNotFiled(bool $apiBackend): void
    {
        $this->liveSoaZone($apiBackend);
        $formId = $this->putSoa($apiBackend, $this->soaContent('ns1', '2027010101'));
        $this->putSoa($apiBackend, $this->soaContent('ns1', '2027010109'));
        $untouched = $this->soaRow($formId, $this->soaContent('ns1', '2027010101'));

        $alone = $this->makeService()->fileRecordEdits($this->submission([$untouched], '2027010101'));
        $withAnother = $this->makeService()->fileRecordEdits($this->submission([$untouched, $this->row('5', 'www', '192.0.2.9')], '2027010101'));

        $this->assertSame(ZoneChangeRequestResult::CODE_NO_CHANGES, $alone->code);
        $this->assertTrue($withAnother->success, implode(' ', $withAnother->errors));
        $this->assertSame(['5'], array_column($this->repository->find($withAnother->requestId)->actions, 'record_id'));
    }

    #[TestWith(['A'])]
    #[TestWith(['SOA'])]
    public function testAnEditOfAnotherVanishedRecordIsNotFiledAgainstTheLiveSoa(string $postedType): void
    {
        $this->liveSoaZone(true);
        $this->putSoa(true, $this->soaContent('ns1', '2027010109'));
        $goneId = RecordIdentifier::encode(self::ZONE, self::ZONE, 'A', '192.0.2.1', 0);
        $content = $postedType === 'SOA' ? $this->soaContent('ns2', '2027010101') : '192.0.2.9';

        $result = $this->makeService()->fileRecordEdits($this->submission([new ZoneEditRow($goneId, self::ZONE, $postedType, $content, 3600, 0, false, null)], '2027010101'));

        $this->assertSame(ZoneChangeRequestResult::CODE_VALIDATION, $result->code);
        $this->assertSame(["Record $goneId was not found in this zone."], $result->errors);
    }

    public function testAVanishedRecordRetypedToSoaDoesNotLandOnTheLiveSoa(): void
    {
        $writes = $this->liveSoaZone(true);
        $this->putSoa(true, $this->soaContent('ns1', '2027010101'));
        $goneId = RecordIdentifier::encode(self::ZONE, self::ZONE, 'A', '192.0.2.1', 0);
        $id = $this->fileSoaEdit($goneId, '192.0.2.1', $this->soaContent('ns2', '2027010101'), '2027010101', [], 'A');

        $result = $this->makeService()->approve($id, self::REVIEWER, 'bob');

        $this->assertSame(Refusal::NOT_FOUND, $result->refusal);
        $this->assertCount(0, $writes);
    }

    public function testADeleteOfAnSoaThatChangedDoesNotDeleteTheLiveOne(): void
    {
        $this->liveSoaZone(true);
        $filedId = $this->putSoa(true, $this->soaContent('ns1', '2027010101'));
        $before = ['id' => $filedId, 'name' => self::ZONE, 'type' => 'SOA', 'content' => $this->soaContent('ns1', '2027010101'), 'ttl' => 3600, 'prio' => 0, 'disabled' => false];
        $id = $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', null, null, [['op' => 'delete', 'record_id' => $filedId, 'before' => $before]], null);
        $this->putSoa(true, $this->soaContent('ns1', '2027010109'));
        $this->recordManager->expects($this->never())->method('deleteRecord');

        $this->assertTrue($this->makeService()->approve($id, self::REVIEWER, 'bob')->success);
    }

    public function testAnAddIsAppliedWhenTheStoredRowDiffersInTtl(): void
    {
        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getRecordFromId')->willReturnCallback(fn(int|string $id): ?array => $this->stored[(string)$id] ?? null);
        $this->records->method('getRecordsByName')->willReturn([['id' => '9', 'domain_id' => self::ZONE_ID, 'name' => 'new.example.com', 'type' => 'A', 'content' => '192.0.2.5', 'ttl' => 60, 'prio' => 0, 'disabled' => 0]]);
        $this->records->method('recordExists')->willReturn(false);
        $this->recordManager->expects($this->once())->method('addRecordGetId')->willReturn(RecordWriteResult::ok(9));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->recordManager->method('deleteRecord')->willReturn(RecordWriteResult::ok());
        $id = $this->fileThreeActions();

        $this->assertTrue($this->makeService()->approve($id, self::REVIEWER, 'bob')->success);
    }

    public function testAStoredEditWithDisabledAndACommentStillAppliesWithCommentsHidden(): void
    {
        $written = null;
        $this->recordManager->expects($this->once())->method('editRecord')
            ->willReturnCallback(function (array $record, bool $finalize, ?array $comment) use (&$written): RecordWriteResult {
                $written = [$record, $finalize, $comment];
                return RecordWriteResult::ok();
            });
        $this->recordManager->expects($this->once())->method('finalizeZone');
        $recordComments = $this->createMock(RecordCommentRepositoryInterface::class);
        $recordComments->expects($this->never())->method('addForRecord');
        $id = $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', null, null, [[
            'op' => 'edit',
            'record_id' => '5',
            'before' => ['id' => '5', 'name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 3600, 'prio' => 0, 'disabled' => false, 'comment' => null, 'zone_name' => self::ZONE],
            'after' => ['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 300, 'prio' => 0, 'disabled' => 1, 'comment' => 'kept in the request'],
        ]], null);

        $result = $this->makeService(recordComments: $recordComments)->approve($id, self::REVIEWER, 'bob');

        $this->assertTrue($result->success, (string)$result->message);
        $this->assertSame('5', (string)$written[0]['rid']);
        $this->assertSame(self::ZONE_ID, (int)$written[0]['zid']);
        $this->assertSame('www.example.com', $written[0]['name']);
        $this->assertSame(300, (int)$written[0]['ttl']);
        $this->assertSame(1, $written[0]['disabled']);
        $this->assertFalse($written[1]);
        $this->assertNull($written[2], 'the display switch is off, so the write carries no comment');
    }

    public function testAStoredAddWithACommentIsAppliedButItsCommentIsNotStoredWithCommentsHidden(): void
    {
        $passed = null;
        $this->recordManager->expects($this->once())->method('addRecordGetId')
            ->willReturnCallback(function (int $zoneId, string $name, string $type, string $content, int $ttl, mixed $prio, int $disabled, bool $finalize, ?array $comment) use (&$passed): RecordWriteResult {
                $passed = $comment;
                return RecordWriteResult::ok(77);
            });
        $recordComments = $this->createMock(RecordCommentRepositoryInterface::class);
        $recordComments->expects($this->never())->method('addForRecord');
        $id = $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', null, null, [
            ['op' => 'add', 'after' => ['name' => 'new.example.com', 'type' => 'A', 'content' => '192.0.2.5', 'ttl' => 300, 'prio' => 0, 'disabled' => 0, 'comment' => 'why']],
        ], null);

        $this->assertTrue($this->makeService(recordComments: $recordComments)->approve($id, self::REVIEWER, 'bob')->success);
        $this->assertSame(['content' => 'why', 'account' => 'bob'], $passed);
    }

    public function testAStoredAddCommentIsStoredWhenCommentsAreShown(): void
    {
        $this->recordManager->method('addRecordGetId')->willReturn(RecordWriteResult::ok(77));
        $recordComments = $this->createMock(RecordCommentRepositoryInterface::class);
        $recordComments->expects($this->once())->method('addForRecord')->with(77, $this->anything());
        $id = $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', null, null, [
            ['op' => 'add', 'after' => ['name' => 'new.example.com', 'type' => 'A', 'content' => '192.0.2.5', 'ttl' => 300, 'prio' => 0, 'disabled' => 0, 'comment' => 'why']],
        ], null);

        $this->assertTrue($this->makeService(recordComments: $recordComments, showComments: true)->approve($id, self::REVIEWER, 'bob')->success);
    }

    public function testRejectAndCancelStillRefuseAFailedRequest(): void
    {
        $id = $this->makeService()->fileRecordEdits($this->submission([$this->row('5', 'www', '192.0.2.9')]))->requestId;
        $this->repository->markFailed($id, 'boom');

        $this->assertSame(ZoneChangeRequestResult::CODE_NOT_PENDING, $this->makeService()->reject($id, self::REVIEWER, 'bob')->code);
        $this->assertSame(ZoneChangeRequestResult::CODE_NOT_PENDING, $this->makeService()->cancel($id, self::REQUESTER)->code);
    }

    public function testAThrowingNotifierDoesNotUndoTheEvent(): void
    {
        $notifier = $this->createMock(ChangeRequestNotifierInterface::class);
        $notifier->method('requestFiled')->willThrowException(new \RuntimeException('smtp down'));
        $notifier->method('requestDecided')->willThrowException(new \RuntimeException('smtp down'));
        $service = $this->makeService(null, null, $notifier);

        $filed = $service->fileRecordEdits($this->submission([$this->row('5', 'www', '192.0.2.9')]));
        $this->assertTrue($filed->success);
        $this->assertTrue($service->reject($filed->requestId, self::REVIEWER, 'bob')->success);
        $this->assertSame(ZoneChangeRequest::STATUS_REJECTED, $this->repository->find($filed->requestId)->status);
    }

    public function testRejectRecordsTheDecisionWithoutWriting(): void
    {
        $this->recordManager->expects($this->never())->method('addRecordGetId');
        $this->recordManager->expects($this->never())->method('finalizeZone');
        $id = $this->fileThreeActions();

        $result = $this->makeService()->reject($id, self::REVIEWER, 'bob', 'not now');

        $this->assertTrue($result->success);
        $request = $this->repository->find($id);
        $this->assertSame(ZoneChangeRequest::STATUS_REJECTED, $request->status);
        $this->assertSame('not now', $request->reviewComment);
        $this->assertSame(ZoneChangeRequestResult::CODE_NOT_PENDING, $this->makeService()->approve($id, self::REVIEWER, 'bob')->code);
    }

    public function testCancelIsForTheRequesterOnly(): void
    {
        $id = $this->fileThreeActions();

        $refused = $this->makeService()->cancel($id, self::REVIEWER);
        $this->assertSame(ZoneChangeRequestResult::CODE_NOT_REQUESTER, $refused->code);
        $this->assertSame(Refusal::FORBIDDEN, $refused->refusal);
        $this->assertSame(ZoneChangeRequest::STATUS_PENDING, $this->repository->find($id)->status);

        $this->assertTrue($this->makeService()->cancel($id, self::REQUESTER)->success);
        $this->assertSame(ZoneChangeRequest::STATUS_CANCELLED, $this->repository->find($id)->status);
        $this->assertSame(ZoneChangeRequestResult::CODE_NOT_PENDING, $this->makeService()->cancel($id, self::REQUESTER)->code);
        $this->assertSame(ZoneChangeRequestResult::CODE_NOT_FOUND, $this->makeService()->cancel(999, self::REQUESTER)->code);
    }

    public function testStaleActionsFlagChangedMissingAndAlreadyPresentRecords(): void
    {
        $id = $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', null, '2024010101', [
            ['op' => 'edit', 'record_id' => '5', 'before' => ['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 3600, 'prio' => 0, 'disabled' => false], 'after' => []],
            ['op' => 'delete', 'record_id' => '6', 'before' => ['name' => 'mail.example.com', 'type' => 'A', 'content' => '192.0.2.2', 'ttl' => 3600, 'prio' => 0, 'disabled' => false]],
            ['op' => 'delete', 'record_id' => '7', 'before' => ['name' => 'gone.example.com', 'type' => 'A', 'content' => '192.0.2.3', 'ttl' => 3600, 'prio' => 0, 'disabled' => false]],
            ['op' => 'add', 'after' => ['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1']],
            ['op' => 'add', 'after' => ['name' => 'fresh.example.com', 'type' => 'A', 'content' => '192.0.2.4']],
        ], null);
        $this->stored['5']['content'] = '192.0.2.99';
        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getRecordFromId')->willReturnCallback(fn(int|string $rid): ?array => $this->stored[(string)$rid] ?? null);
        $this->records->method('getRecordsByName')->willReturnCallback(fn(int $zone, string $name): array => $name === 'www.example.com' ? [['id' => '5', 'content' => '192.0.2.1']] : []);
        $service = $this->makeService();
        $request = $this->repository->find($id);

        $this->assertSame([0, 2, 3], $service->staleActions($request));
        $this->assertFalse($service->baseSerialMismatch($request));

        $this->soa = $this->createMock(SOARecordManagerInterface::class);
        $this->soa->method('getSOARecord')->willReturn(str_replace('2024010101', '2024010102', self::SOA));
        $this->assertTrue($this->makeService()->baseSerialMismatch($request));
    }

    public function testStalenessFallsBackToNameTypeAndContentWhenTheIdNoLongerResolves(): void
    {
        $id = $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', null, null, [
            ['op' => 'delete', 'record_id' => 'old-encoded-id', 'before' => ['name' => 'mail.example.com', 'type' => 'A', 'content' => '192.0.2.2', 'ttl' => 3600, 'prio' => 0, 'disabled' => false]],
        ], null);
        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getRecordFromId')->willReturn(null);
        $this->records->method('getRecordsByName')->with(self::ZONE_ID, 'mail.example.com', 'A')->willReturn([$this->stored['6']]);
        $this->recordManager->expects($this->once())->method('deleteRecord')->with(6, false)->willReturn(RecordWriteResult::ok());

        $service = $this->makeService();
        $this->assertSame([], $service->staleActions($this->repository->find($id)));
        $this->assertTrue($service->approve($id, self::REVIEWER, 'bob')->success);
    }

    public function testAnApprovedEditThatWritesNoRecordKeepsTheSerialWhenUnchangedSavesKeepIt(): void
    {
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::unchanged());
        $this->soa->expects($this->never())->method('updateSOASerial');
        $this->recordManager->expects($this->never())->method('finalizeZone');
        $id = $this->fileOneEdit();

        $result = $this->makeService(bumpOnUnchangedSave: false)->approve($id, self::REVIEWER, 'bob');

        $this->assertTrue($result->success, $result->message);
    }

    public function testAnApprovedEditThatWritesARecordStillBumpsWhenUnchangedSavesKeepTheSerial(): void
    {
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->recordManager->expects($this->once())->method('finalizeZone');
        $id = $this->fileOneEdit();

        $result = $this->makeService(bumpOnUnchangedSave: false)->approve($id, self::REVIEWER, 'bob');

        $this->assertTrue($result->success, $result->message);
    }

    private function fileOneEdit(): int
    {
        return $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', 'reason given', '2024010101', [[
            'op' => 'edit',
            'record_id' => '5',
            'before' => ['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1'],
            'after' => ['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.9', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0, 'comment' => ''],
        ]], null);
    }

    private function fileThreeActions(?string $zoneComment = null): int
    {
        return $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', 'reason given', '2024010101', [
            ['op' => 'add', 'after' => ['name' => 'new.example.com', 'type' => 'A', 'content' => '192.0.2.5', 'ttl' => 300, 'prio' => 0, 'disabled' => 0, 'comment' => '']],
            [
                'op' => 'edit',
                'record_id' => '5',
                'before' => ['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1'],
                'after' => ['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.9', 'ttl' => 3600, 'prio' => 0, 'disabled' => 0, 'comment' => ''],
            ],
            ['op' => 'delete', 'record_id' => '6', 'before' => ['name' => 'mail.example.com', 'type' => 'A', 'content' => '192.0.2.2']],
        ], $zoneComment);
    }

    private function soaContent(string $primary, string $serial): string
    {
        return "$primary.example.com. hostmaster.example.com. $serial 10800 3600 604800 3600";
    }

    /** Stores the zone's only SOA and returns its id, which encodes the content on the API backend. */
    private function putSoa(bool $apiBackend, string $content): string
    {
        $id = $apiBackend ? RecordIdentifier::encode(self::ZONE, self::ZONE, 'SOA', $content, 0) : '1';
        $this->stored = array_filter($this->stored, fn(array $row): bool => $row['type'] !== 'SOA');
        $this->stored[$id] = ['id' => $id, 'domain_id' => self::ZONE_ID, 'name' => self::ZONE, 'type' => 'SOA', 'content' => $content, 'ttl' => 3600, 'prio' => 0, 'disabled' => 0];

        return $id;
    }

    /**
     * Makes every read come from the stored rows, so a changed SOA is seen everywhere.
     *
     * @return \ArrayObject<int, array<string, mixed>> The records written
     */
    private function liveSoaZone(bool $apiBackend, ?\Closure $afterWrite = null): \ArrayObject
    {
        $this->backend->method('isApiBackend')->willReturn($apiBackend);
        $find = fn(int|string $id): ?array => $this->stored[(string)$id] ?? null;
        $named = fn(int $zoneId, string $name, ?string $type = null): array => array_values(array_filter(
            $this->stored,
            fn(array $row): bool => $row['name'] === $name && ($type === null || $row['type'] === $type)
        ));
        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getRecordFromId')->willReturnCallback($find);
        $this->records->method('getRecordById')->willReturnCallback($find);
        $this->records->method('getRecordsByName')->willReturnCallback($named);
        $this->soa = $this->createMock(SOARecordManagerInterface::class);
        $this->soa->method('getSOARecord')->willReturnCallback(fn(): string => (string)($named(self::ZONE_ID, self::ZONE, 'SOA')[0]['content'] ?? ''));
        $writes = new \ArrayObject();
        $this->recordManager->method('editRecord')->willReturnCallback(function (array $record) use ($writes, $afterWrite): RecordWriteResult {
            $writes->append($record);
            $afterWrite === null || $afterWrite($record);

            return RecordWriteResult::ok($record['rid']);
        });

        return $writes;
    }

    /** @param list<array<string, mixed>> $earlier Actions applied before the SOA edit */
    private function fileSoaEdit(string $recordId, string $before, string $after, ?string $baseSerial, array $earlier = [], string $beforeType = 'SOA'): int
    {
        $row = ['name' => self::ZONE, 'ttl' => 3600, 'prio' => 0, 'disabled' => 0];
        $edit = [
            'op' => 'edit',
            'record_id' => $recordId,
            'before' => $row + ['type' => $beforeType, 'content' => $before],
            'after' => $row + ['type' => 'SOA', 'content' => $after],
        ];

        return $this->repository->create(self::ZONE_ID, self::ZONE, ZoneChangeRequest::KIND_RECORDS, self::REQUESTER, 'alice', null, $baseSerial, [...$earlier, $edit], null);
    }

    private function makeService(
        ?\Closure $changeset = null,
        ?PermissionService $reviewerPermissions = null,
        ?ChangeRequestNotifierInterface $notifier = null,
        bool $requireComment = false,
        ?\Closure $zoneSnapshot = null,
        ?RecordCommentRepositoryInterface $recordComments = null,
        bool $showComments = false,
        bool $bumpOnUnchangedSave = true,
        bool $allowSelfApproval = true
    ): ZoneChangeRequestService {
        $config = new FakeConfiguration([
            'interface' => ['show_record_comments' => $showComments, 'show_zone_comments' => true],
            'logging' => ['require_change_comment' => $requireComment],
            'approval' => ['allow_self_approval' => $allowSelfApproval],
            'misc' => ['edit_conflict_resolution' => 'last_writer_wins', 'record_comments_sync' => false],
            'dns' => ['bump_serial_on_unchanged_save' => $bumpOnUnchangedSave, 'hostmaster' => 'hostmaster.example.com', 'ttl' => 86400, 'txt_auto_quote' => false],
        ]);
        $permissions = $this->createMock(PermissionService::class);
        $zoneEdit = new ZoneEditService(
            $config,
            $permissions,
            $this->zones,
            $this->domains,
            $this->records,
            $this->recordManager,
            $this->soa,
            $this->createMock(RecordCommentService::class),
            $this->createMock(RecordCommentSyncService::class),
            $this->audit ?? $this->createMock(AuditService::class),
            $showComments,
            true
        );

        return new ZoneChangeRequestService(
            $this->repository,
            $zoneEdit,
            $this->validator,
            $this->records,
            $this->domains,
            $this->zones,
            $this->recordManager,
            $this->soa,
            $this->zoneManagement,
            $this->backend,
            new PdoTransaction($this->db),
            $config,
            $showComments,
            true,
            $recordComments,
            $changeset,
            $reviewerPermissions,
            $notifier,
            $zoneSnapshot
        );
    }

    /** @param list<ZoneEditRow> $rows */
    private function submission(array $rows = [], ?string $serial = null, ?string $zoneComment = null, bool $truncated = false): ZoneEditSubmission
    {
        return new ZoneEditSubmission(self::ZONE_ID, self::ZONE, self::REQUESTER, 'alice', $rows, $truncated, $serial, true, $zoneComment);
    }

    private function row(string $rid, string $name, string $content): ZoneEditRow
    {
        return new ZoneEditRow($rid, $name, 'A', $content, 3600, 0, false, null);
    }

    private function soaRow(string $rid, string $content): ZoneEditRow
    {
        return new ZoneEditRow($rid, self::ZONE, 'SOA', $content, 3600, 0, false, null);
    }

    /** @return array<string, mixed> The stored row RecordLog compares against */
    private function stored(string $id, string $name, string $content): array
    {
        return ['id' => $id, 'domain_id' => self::ZONE_ID, 'name' => $name . '.example.com', 'type' => 'A', 'content' => $content, 'ttl' => 3600, 'prio' => 0, 'disabled' => 0];
    }
}
