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

namespace Poweradmin\Tests\Unit\Domain\Service\Dns;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Port\AuditLoggerInterface;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Port\TransactionInterface;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Domain\Service\Dns\RRSetReplaceService;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\Dns\DnsRecordValidationServiceInterface;
use Poweradmin\Domain\Service\Validation\ValidationResult;
use RuntimeException;
use Poweradmin\Domain\Service\Validation\Refusal;

class RRSetReplaceServiceTest extends TestCase
{
    private const ZONE_ID = 42;
    private const ZONE_NAME = 'example.com';

    private TransactionInterface&MockObject $transaction;
    private DnsBackendProviderInterface&MockObject $backend;
    private DnsRecordValidationServiceInterface&MockObject $validator;
    private RecordRepositoryInterface&MockObject $records;
    private RecordManagerInterface&MockObject $manager;
    private SOARecordManagerInterface&MockObject $soa;
    private AuditLoggerInterface&MockObject $audit;

    /** @var list<string> */
    private array $calls = [];
    private bool $bumpOnUnchangedSave = true;
    /** @var list<array<string, mixed>> Stored rows of the RRSet */
    private array $existing = [['id' => 5], ['id' => 6]];
    /** @var array{write: RecordWriteResult, content: ?string}|null What the manager's one-write replace answers */
    private ?array $replaceOutcome = null;

    protected function setUp(): void
    {
        $this->calls = [];

        $this->transaction = $this->createMock(TransactionInterface::class);
        foreach (['begin', 'commit', 'rollBack'] as $method) {
            $this->transaction->method($method)->willReturnCallback(function () use ($method): void {
                $this->calls[] = $method;
            });
        }

        $this->backend = $this->createMock(DnsBackendProviderInterface::class);
        $this->backend->method('supportsLocalWriteTransaction')->willReturn(true);

        $this->validator = $this->createMock(DnsRecordValidationServiceInterface::class);
        $this->validator->method('validateRecord')->willReturnCallback(
            function ($rid, $zid, $type, $content, $name, $prio, $ttl) {
                $this->calls[] = "validate:$content";
                return ValidationResult::success(['content' => $content, 'ttl' => $ttl, 'prio' => $prio]);
            }
        );

        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getRRSetRecords')->willReturnCallback(fn() => $this->existing);

        $this->manager = $this->createMock(RecordManagerInterface::class);
        $this->manager->method('deleteRecord')->willReturnCallback(function ($id) {
            $this->calls[] = "delete:$id";
            return RecordWriteResult::ok();
        });
        $this->manager->method('addRecordGetId')->willReturnCallback(function ($zoneId, $name, $type, $content) {
            $this->calls[] = "add:$content";
            return RecordWriteResult::ok(99);
        });
        $this->manager->method('replaceRRSet')->willReturnCallback(function ($zoneId, $name, $type, $ttl, $existing, $records) {
            $this->calls[] = 'replace:' . implode(',', array_column($existing, 'id')) . '>' . implode(',', array_column($records, 'content'));
            return $this->replaceOutcome ?? ['write' => RecordWriteResult::ok(), 'content' => null, 'ids' => [99]];
        });
        $this->manager->method('finalizeZone')->willReturnCallback(function (): void {
            $this->calls[] = 'finalizeZone';
        });

        $this->soa = $this->createMock(SOARecordManagerInterface::class);
        $this->soa->method('updateSOASerial')->willReturnCallback(function () {
            $this->calls[] = 'updateSOASerial';
            return true;
        });

        $this->audit = $this->createMock(AuditLoggerInterface::class);
    }

    private function service(): RRSetReplaceService
    {
        $config = $this->createMock(ConfigurationInterface::class);
        $config->method('get')->willReturnCallback(fn($group, $key) => match ($key) {
            'hostmaster' => 'hostmaster@example.com',
            'bump_serial_on_unchanged_save' => $this->bumpOnUnchangedSave,
            default => 86400,
        });

        return new RRSetReplaceService($this->transaction, $config, $this->backend, $this->validator, $this->records, $this->manager, $this->soa, $this->audit);
    }

    /**
     * @param list<string> $contents
     * @return list<array{content: string, priority: int, disabled: int}>
     */
    private static function input(array $contents): array
    {
        return array_map(fn(string $c) => ['content' => $c, 'priority' => 0, 'disabled' => 0], $contents);
    }

    public function testBumpsTheSerialInsideTheTransactionAndRectifiesAfterTheCommit(): void
    {
        $this->audit->expects($this->once())->method('logApiRrsetReplace')->with(self::ZONE_ID, 'www.example.com', 'A', 2);

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, self::input(['192.0.2.1', '192.0.2.2']));

        $this->assertSame([
            'begin',
            'validate:192.0.2.1',
            'validate:192.0.2.2',
            'delete:5',
            'delete:6',
            'add:192.0.2.1',
            'add:192.0.2.2',
            'updateSOASerial',
            'commit',
            'finalizeZone',
        ], $this->calls);
        $this->assertSame([
            'success' => true,
            'message' => 'RRSet replaced successfully',
            'name' => 'www.example.com',
            'records' => [
                ['content' => '192.0.2.1', 'ttl' => 300, 'priority' => 0, 'disabled' => 0],
                ['content' => '192.0.2.2', 'ttl' => 300, 'priority' => 0, 'disabled' => 0],
            ],
        ], $result);
    }

    public function testAnUnchangedReplaceWritesNothingWhenUnchangedSavesKeepTheSerial(): void
    {
        $this->bumpOnUnchangedSave = false;
        $this->existing = [
            ['id' => 6, 'content' => '192.0.2.2', 'ttl' => 300, 'prio' => 0, 'disabled' => 0],
            ['id' => 5, 'content' => '192.0.2.1', 'ttl' => 300, 'prio' => 0, 'disabled' => 0],
        ];
        $this->audit->expects($this->once())->method('logApiRrsetReplace')->with(self::ZONE_ID, 'www.example.com', 'A', 2);

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, self::input(['192.0.2.1', '192.0.2.2']));

        $this->assertSame(['begin', 'validate:192.0.2.1', 'validate:192.0.2.2', 'commit'], $this->calls);
        $this->assertTrue($result['success']);
        $this->assertSame('www.example.com', $result['name']);
        $this->assertCount(2, $result['records']);
    }

    /**
     * @return array<string, array{list<array<string, mixed>>}>
     */
    public static function changedSetProvider(): array
    {
        $row = ['content' => '192.0.2.1', 'ttl' => 300, 'prio' => 0, 'disabled' => 0];

        return [
            'ttl' => [[['id' => 5, 'ttl' => 60] + $row]],
            'disabled' => [[['id' => 5, 'disabled' => 1] + $row]],
            'content' => [[['id' => 5, 'content' => '192.0.2.9'] + $row]],
            'priority' => [[['id' => 5, 'prio' => 10] + $row]],
            'extra stored record' => [[['id' => 5] + $row, ['id' => 6, 'content' => '192.0.2.2'] + $row]],
            'new rrset' => [[]],
        ];
    }

    /**
     * @param list<array<string, mixed>> $existing
     */
    #[DataProvider('changedSetProvider')]
    public function testAChangedSetIsStillWrittenWhenUnchangedSavesKeepTheSerial(array $existing): void
    {
        $this->bumpOnUnchangedSave = false;
        $this->existing = $existing;

        $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, self::input(['192.0.2.1']));

        $this->assertContains('add:192.0.2.1', $this->calls);
        $this->assertContains('updateSOASerial', $this->calls);
    }

    public function testAnUnchangedReplaceIgnoresTheTargetDotOnlyOnTheApiBackend(): void
    {
        $this->bumpOnUnchangedSave = false;
        $this->existing = [
            ['id' => 5, 'content' => '10 a.example.com.', 'ttl' => 300, 'prio' => 0, 'disabled' => 0],
            ['id' => 6, 'content' => '20 b.example.com.', 'ttl' => 300, 'prio' => 0, 'disabled' => 0],
        ];
        $input = self::input(['20 b.example.com', '10 a.example.com']);

        // SQL mode stores the content as typed, so the dot is a change there
        $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'LP', 300, $input);
        $this->assertContains('add:10 a.example.com', $this->calls);

        $this->calls = [];
        $this->useApiBackend();
        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'LP', 300, $input);

        $this->assertTrue($result['success']);
        $this->assertSame(['validate:20 b.example.com', 'validate:10 a.example.com'], $this->calls);
    }

    public function testAnUnchangedReplaceIsStillWrittenByDefault(): void
    {
        $this->existing = [['id' => 5, 'content' => '192.0.2.1', 'ttl' => 300, 'prio' => 0, 'disabled' => 0]];

        $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, self::input(['192.0.2.1']));

        $this->assertSame(['begin', 'validate:192.0.2.1', 'delete:5', 'add:192.0.2.1', 'updateSOASerial', 'commit', 'finalizeZone'], $this->calls);
    }

    public function testASoaReplacementDoesNotBumpTheSerialSeparately(): void
    {
        $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'example.com', 'SOA', 300, self::input(['ns1.example.com hostmaster.example.com 1 2 3 4 5']));

        $this->assertNotContains('updateSOASerial', $this->calls);
        $this->assertContains('commit', $this->calls);
    }

    public function testNoTransactionIsOpenedWhenTheBackendCannotWrapWrites(): void
    {
        $this->backend = $this->createMock(DnsBackendProviderInterface::class);
        $this->backend->method('supportsLocalWriteTransaction')->willReturn(false);

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, self::input(['192.0.2.1']));

        $this->assertTrue($result['success']);
        $this->assertSame(['validate:192.0.2.1', 'replace:5,6>192.0.2.1', 'updateSOASerial', 'finalizeZone'], $this->calls);
    }

    public function testAnApiBackendRefusalOfTheWholeSetLeavesTheStoredSetAndTheSerialAlone(): void
    {
        $this->useApiBackend();
        $write = RecordWriteResult::backendRejected('Failed to add record to DNS backend.', 'Not in expected format');
        $this->replaceOutcome = ['write' => $write, 'content' => '10 1 "https://a.example/"'];
        $this->audit->expects($this->never())->method('logApiRrsetReplace');

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'URI', 300, self::input(['10 1 "https://a.example/"']));

        $this->assertSame(Refusal::BACKEND_REJECTED, $result['refusal']);
        $this->assertSame($write, $result['write']);
        $this->assertSame('10 1 "https://a.example/"', $result['content']);
        $this->assertSame(['validate:10 1 "https://a.example/"', 'replace:5,6>10 1 "https://a.example/"'], $this->calls);
    }

    public function testAStoredRecordTheUserMayNotDeleteIsReportedWithoutContent(): void
    {
        $this->useApiBackend();
        $this->replaceOutcome = ['write' => RecordWriteResult::forbidden('You do not have the permission to delete this record.'), 'content' => null];

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, self::input(['192.0.2.1']));

        $this->assertSame(Refusal::FORBIDDEN, $result['refusal']);
        $this->assertSame('', $result['content']);
        $this->assertNotContains('updateSOASerial', $this->calls);
    }

    public function testAValidatorRefusalRollsBackBeforeAnythingIsDeleted(): void
    {
        $this->validator = $this->createMock(DnsRecordValidationServiceInterface::class);
        $this->validator->method('validateRecord')->willReturnOnConsecutiveCalls(
            ValidationResult::success(['content' => '192.0.2.1']),
            ValidationResult::failure('Invalid IPv4 address')
        );

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, self::input(['192.0.2.1', 'nope']));

        $this->assertSame(['success' => false, 'message' => 'Invalid IPv4 address', 'refusal' => Refusal::INVALID_INPUT], $result);
        $this->assertSame(['begin', 'rollBack'], $this->calls);
    }

    public function testAnEmptySetIsRefused(): void
    {
        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, []);

        $this->assertSame(['success' => false, 'message' => 'No valid records to create', 'refusal' => Refusal::INVALID_INPUT], $result);
        $this->assertSame(['begin', 'rollBack'], $this->calls);
    }

    public function testARepeatedContentIsRefusedAsADuplicateBeforeTheOldSetIsDeleted(): void
    {
        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, self::input(['192.0.2.1', '192.0.2.1']));

        $this->assertSame(['success' => false, 'message' => 'A record with this hostname, type, and content already exists', 'refusal' => Refusal::CONFLICT], $result);
        $this->assertNotContains('delete:5', $this->calls);
        $this->assertSame('rollBack', end($this->calls));
    }

    public function testAnAddressWrittenTwoWaysIsRefusedBeforeTheApiBackendDeletesTheOldSet(): void
    {
        $this->useApiBackend();

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'AAAA', 300, self::input(['2001:db8::1', '2001:0db8::1']));

        $this->assertSame(Refusal::CONFLICT, $result['refusal']);
        $this->assertSame(['validate:2001:db8::1', 'validate:2001:0db8::1'], $this->calls);
    }

    public function testAnSvcbTargetWithAndWithoutItsDotIsRefusedBeforeTheApiBackendDeletesTheOldSet(): void
    {
        $this->useApiBackend();

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'SVCB', 300, self::input(['1 svc.example.com alpn=h2', '1 svc.example.com. alpn=h2']));

        $this->assertSame(Refusal::CONFLICT, $result['refusal']);
        $this->assertNotContains('delete:5', $this->calls);
    }

    public function testSqlModeStillStoresBothSpellingsOfAnSvcbTarget(): void
    {
        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'SVCB', 300, self::input(['1 svc.example.com alpn=h2', '1 svc.example.com. alpn=h2']));

        $this->assertTrue($result['success']);
        $this->assertContains('add:1 svc.example.com. alpn=h2', $this->calls);
    }

    public function testAnSrvTargetWithAndWithoutItsDotIsRefusedBeforeTheApiBackendDeletesTheOldSet(): void
    {
        $this->useApiBackend();

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, '_sip._udp.example.com', 'SRV', 300, self::input(['5 5060 sip.example.com', '5 5060 sip.example.com.']));

        $this->assertSame(Refusal::CONFLICT, $result['refusal']);
        $this->assertNotContains('delete:5', $this->calls);
    }

    public function testAnMxTargetAtTwoPrioritiesIsTwoRecordsInEitherMode(): void
    {
        $records = [['content' => 'mx.example.com', 'priority' => 10, 'disabled' => 0], ['content' => 'mx.example.com.', 'priority' => 20, 'disabled' => 0]];

        $this->assertTrue($this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'example.com', 'MX', 300, $records)['success']);
        $this->useApiBackend();
        $this->assertTrue($this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'example.com', 'MX', 300, $records)['success']);
    }

    public function testAnMxTargetListedTwiceAtOnePriorityIsRefused(): void
    {
        $this->useApiBackend();

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'example.com', 'MX', 300, [['content' => 'mx.example.com', 'priority' => 10, 'disabled' => 0], ['content' => 'mx.example.com.', 'priority' => 10, 'disabled' => 0]]);

        $this->assertSame(Refusal::CONFLICT, $result['refusal']);
    }

    public function testSqlModeStillStoresBothSpellingsOfAnSrvTarget(): void
    {
        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, '_sip._udp.example.com', 'SRV', 300, self::input(['5 5060 sip.example.com', '5 5060 sip.example.com.']));

        $this->assertTrue($result['success']);
    }

    public function testACnameSetOfTwoRecordsIsRefusedBeforeTheOldSetIsDeleted(): void
    {
        $this->useApiBackend();

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'CNAME', 300, self::input(['a.example.net', 'b.example.net']));

        $this->assertSame(['success' => false, 'message' => 'A CNAME RRSet holds exactly one record', 'refusal' => Refusal::INVALID_INPUT], $result);
        $this->assertNotContains('delete:5', $this->calls);
    }

    public function testADnameSetOfTwoRecordsIsRefusedOnlyWhereThePowerDnsApiWouldRefuseIt(): void
    {
        $this->assertTrue($this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'DNAME', 300, self::input(['a.example.net', 'b.example.net']))['success']);

        $this->calls = [];
        $this->useApiBackend();
        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'DNAME', 300, self::input(['a.example.net', 'b.example.net']));

        $this->assertSame(Refusal::INVALID_INPUT, $result['refusal']);
        $this->assertNotContains('delete:5', $this->calls);
    }

    private function useApiBackend(): void
    {
        $this->backend = $this->createMock(DnsBackendProviderInterface::class);
        $this->backend->method('supportsLocalWriteTransaction')->willReturn(false);
        $this->backend->method('isApiBackend')->willReturn(true);
    }

    public function testAFailedDeleteRollsBack(): void
    {
        $this->manager = $this->createMock(RecordManagerInterface::class);
        $this->manager->method('deleteRecord')->willReturn(RecordWriteResult::backendFailure('db down'));
        $this->manager->expects($this->never())->method('addRecordGetId');

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, self::input(['192.0.2.1']));

        $this->assertSame(['success' => false, 'message' => 'Failed to delete existing record with ID 5', 'refusal' => Refusal::BACKEND_FAILURE], $result);
        $this->assertSame(['begin', 'validate:192.0.2.1', 'rollBack'], $this->calls);
    }

    public function testADeletePowerDnsRefusesRollsBackWithTheReason(): void
    {
        $this->manager = $this->createMock(RecordManagerInterface::class);
        $this->manager->method('deleteRecord')->willReturn(RecordWriteResult::backendRejected('Failed to delete record: Not authoritative', 'Not authoritative'));
        $this->manager->expects($this->never())->method('addRecordGetId');

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, self::input(['192.0.2.1']));

        $this->assertSame(['success' => false, 'message' => 'Failed to delete record: Not authoritative', 'refusal' => Refusal::BACKEND_REJECTED], $result);
        $this->assertSame(['begin', 'validate:192.0.2.1', 'rollBack'], $this->calls);
    }

    public function testAFailedInsertRollsBackAndHandsBackTheWriteResult(): void
    {
        $refused = RecordWriteResult::failure('Content too long', Refusal::INVALID_INPUT);
        $this->manager = $this->createMock(RecordManagerInterface::class);
        $this->manager->method('deleteRecord')->willReturn(RecordWriteResult::ok());
        $this->manager->method('addRecordGetId')->willReturn($refused);
        $this->manager->expects($this->never())->method('finalizeZone');
        $this->soa->expects($this->never())->method('updateSOASerial');

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, self::input(['192.0.2.1']));

        $this->assertSame([
            'success' => false,
            'message' => 'Content too long',
            'refusal' => Refusal::INVALID_INPUT,
            'write' => $refused,
            'content' => '192.0.2.1',
        ], $result);
        $this->assertSame('rollBack', end($this->calls));
    }

    public function testAnUnexpectedFailureRollsBackAndPropagates(): void
    {
        $this->manager = $this->createMock(RecordManagerInterface::class);
        $this->manager->method('deleteRecord')->willReturn(RecordWriteResult::ok());
        $this->manager->method('addRecordGetId')->willThrowException(new RuntimeException('connection lost'));

        try {
            $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, self::input(['192.0.2.1']));
            $this->fail('expected the exception to propagate');
        } catch (RuntimeException $e) {
            $this->assertSame('connection lost', $e->getMessage());
        }

        $this->assertSame(['begin', 'validate:192.0.2.1', 'rollBack'], $this->calls);
    }

    public function testTheOldSetDoesNotConflictWithItsReplacement(): void
    {
        $this->existing = [
            ['id' => 7, 'name' => 'www.example.com', 'type' => 'CNAME', 'content' => 'old.example.net', 'ttl' => 300, 'prio' => 0, 'disabled' => 0],
        ];
        $vacated = null;
        $this->validator = $this->createMock(DnsRecordValidationServiceInterface::class);
        $this->validator->method('validateRecord')->willReturnCallback(
            function ($rid, $zid, $type, $content, $name, $prio, $ttl, $hostmaster, $defaultTtl, $vacatedIds = []) use (&$vacated) {
                $vacated = $vacatedIds;
                return ValidationResult::success(['content' => $content, 'ttl' => $ttl, 'prio' => $prio]);
            }
        );

        $this->assertTrue($this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'CNAME', 300, self::input(['new.example.net']))['success']);
        $this->assertSame(['7'], $vacated);
    }

    public function testTheStoredContentReachesTheRewriteSoAnUnlistedSetIsNotLostAfterTheDelete(): void
    {
        // The re-add validates again after the old set is gone; without the stored content an
        // unlisted type is refused there, and the API backend cannot roll the delete back.
        $this->existing = [['id' => 7, 'content' => '10 5060 sip.example.com']];
        $validated = [];
        $this->validator = $this->createMock(DnsRecordValidationServiceInterface::class);
        $this->validator->method('validateRecord')->willReturnCallback(function (...$args) use (&$validated) {
            $validated[] = $args[10] ?? null;
            return ValidationResult::success(['content' => $args[3], 'ttl' => $args[6], 'prio' => $args[5]]);
        });
        $stored = [];
        $this->manager = $this->createMock(RecordManagerInterface::class);
        $this->manager->method('deleteRecord')->willReturn(RecordWriteResult::ok());
        $this->manager->method('addRecordGetId')->willReturnCallback(function (...$args) use (&$stored) {
            $stored[] = $args[11] ?? null;
            return RecordWriteResult::ok(8);
        });

        $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, '_sip._tcp.example.com', 'SRV', 600, self::input(['10 5060 sip.example.com']));

        $this->assertSame([['10 5060 sip.example.com']], $validated);
        // The validated form joins the stored one, as a validator may normalise the content
        $this->assertSame([['10 5060 sip.example.com', '10 5060 sip.example.com']], $stored);
    }

    public function testTheValidatorsNormalisedValuesWinOverTheInput(): void
    {
        $this->validator = $this->createMock(DnsRecordValidationServiceInterface::class);
        $this->validator->method('validateRecord')->willReturn(ValidationResult::success(['content' => '"quoted"', 'ttl' => 60, 'prio' => 10]));

        $added = [];
        $this->manager = $this->createMock(RecordManagerInterface::class);
        $this->manager->method('deleteRecord')->willReturn(RecordWriteResult::ok());
        $this->manager->method('addRecordGetId')->willReturnCallback(function (...$args) use (&$added) {
            $added[] = $args;
            return RecordWriteResult::ok(1);
        });

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'txt.example.com', 'TXT', 300, [['content' => 'quoted', 'priority' => 0, 'disabled' => 1]]);

        $this->assertSame([[self::ZONE_ID, 'txt.example.com', 'TXT', '"quoted"', 60, 10, 1, false, null, false, [], ['', '', '"quoted"']]], $added);
        $this->assertSame([['content' => '"quoted"', 'ttl' => 60, 'priority' => 10, 'disabled' => 1]], $result['records']);
    }

    public function testTheRecordNameIsNormalisedAgainstTheZone(): void
    {
        $names = [];
        $this->manager = $this->createMock(RecordManagerInterface::class);
        $this->manager->method('deleteRecord')->willReturn(RecordWriteResult::ok());
        $this->manager->method('addRecordGetId')->willReturnCallback(function ($zoneId, $name) use (&$names) {
            $names[] = $name;
            return RecordWriteResult::ok(1);
        });

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com.', 'A', 300, self::input(['192.0.2.1']));

        $this->assertSame(['www.example.com'], $names);
        $this->assertSame('www.example.com', $result['name']);
    }

    public function testPreviewDiffsTheValidatedSetWithoutCommittingOrLogging(): void
    {
        $this->existing = [
            ['id' => 1, 'content' => '192.0.2.1', 'ttl' => 300],
            ['id' => 2, 'content' => '192.0.2.2', 'ttl' => 60],
            ['id' => 3, 'content' => '192.0.2.3', 'ttl' => 300, 'disabled' => 1],
        ];
        $this->audit->expects($this->never())->method('logApiRrsetReplace');
        $this->manager->expects($this->once())->method('replaceRRSet')->with(self::ZONE_ID, 'www.example.com', 'A', 300, $this->existing, $this->anything(), true);
        $input = self::input(['192.0.2.2', '192.0.2.1']);
        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, $input, true);

        $this->assertTrue($result['success']);
        $this->assertSame(['192.0.2.1'], array_column($result['changes']['unchanged'], 'content'));
        $this->assertSame([300], array_column($result['changes']['added'], 'ttl'));
        $this->assertSame([60, 300], array_column($result['changes']['removed'], 'ttl'));
        $this->assertTrue($result['changes']['removed'][1]['disabled']);
        $this->assertSame(['validate:192.0.2.2', 'validate:192.0.2.1', 'replace:1,2,3>192.0.2.2,192.0.2.1'], $this->calls);
    }

    public function testPreviewTreatsEquivalentApiBackendContentAsUnchanged(): void
    {
        $this->useApiBackend();
        $this->backend->method('readRecordsByName')->willReturn([
            ['id' => 5, 'content' => '10 a.example.com.', 'ttl' => 300, 'prio' => 0, 'disabled' => 0],
        ]);
        $this->records->expects($this->never())->method('getRRSetRecords');
        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'LP', 300, self::input(['10 a.example.com']), true);

        $this->assertTrue($result['success']);
        $this->assertSame([], $result['changes']['added']);
        $this->assertSame([], $result['changes']['removed']);
        $this->assertSame(['10 a.example.com.'], array_column($result['changes']['unchanged'], 'content'));
    }

    #[TestWith([true, '10 b.example.com.'])]
    #[TestWith([false, '10 b.example.com'])]
    public function testPreviewShowsAnAddedRecordAsTheBackendWillStoreIt(bool $apiBackend, string $expected): void
    {
        if ($apiBackend) {
            $this->useApiBackend();
            $this->backend->method('readRecordsByName')->willReturn([]);
        }
        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'LP', 300, self::input(['10 b.example.com']), true);

        $this->assertTrue($result['success']);
        $this->assertSame([$expected], array_column($result['changes']['added'], 'content'));
    }

    public function testPreviewTreatsAnSoaThatOnlyLacksItsNameDotsAsUnchangedOnTheApiBackend(): void
    {
        $this->useApiBackend();
        $this->backend->method('readRecordsByName')->willReturn([
            ['id' => 5, 'content' => 'ns1.example.com. hostmaster.example.com. 1 2 3 4 5', 'ttl' => 300, 'prio' => 0, 'disabled' => 0],
        ]);
        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'example.com', 'SOA', 300, self::input(['ns1.example.com hostmaster.example.com 1 2 3 4 5']), true);

        $this->assertTrue($result['success']);
        $this->assertSame([], $result['changes']['added']);
        $this->assertSame([], $result['changes']['removed']);
        $this->assertCount(1, $result['changes']['unchanged']);
    }

    public function testPreviewDoesNotReportAFailedBackendReadAsAnEmptySet(): void
    {
        $this->backend = $this->createMock(DnsBackendProviderInterface::class);
        $this->backend->method('isApiBackend')->willReturn(true);
        $this->backend->method('readRecordsByName')->willReturn(null);
        $this->manager->expects($this->never())->method('replaceRRSet');

        $result = $this->service()->replace(self::ZONE_ID, self::ZONE_NAME, 'www.example.com', 'A', 300, self::input(['192.0.2.1']), true);
        $this->assertFalse($result['success']);
        $this->assertSame(Refusal::BACKEND_FAILURE, $result['refusal']);
    }
}
