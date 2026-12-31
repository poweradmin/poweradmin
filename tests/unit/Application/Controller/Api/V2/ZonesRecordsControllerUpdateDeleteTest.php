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

namespace Poweradmin\Tests\Unit\Application\Controller\Api\V2;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\Zone\ChangeApprovalContext;
use Poweradmin\Application\Controller\Api\V2\ZonesRecordsController;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Application\Service\ControllerServiceFactory;
use Poweradmin\Application\Service\Record\RecordCommentService;
use Poweradmin\Application\Service\Record\RecordCommentSyncService;
use Poweradmin\Application\Service\Record\RecordEditService;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Model\RecordComment;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneReadRepositoryInterface;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Repository\UserRepositoryInterface;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Service\Zone\ChangeApprovalPolicy;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Domain\Service\Dns\ReverseRecordCreator;
use Poweradmin\Domain\Service\Dns\ReverseTtlResolver;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Poweradmin\Domain\Service\Validation\Refusal;
use PDO;
use Poweradmin\Domain\Port\BackendCapabilitiesInterface;
use Poweradmin\Domain\Port\RecordChangeWriterInterface;
use Poweradmin\Domain\Port\RecordWriteBackendInterface;
use Poweradmin\Domain\Repository\RepositoryFactoryInterface;
use Poweradmin\Domain\Repository\TemplateRecordLinkRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Dns\DnsRecordValidationServiceInterface;
use Poweradmin\Domain\Service\Dns\RecordManager;
use Poweradmin\Domain\Service\Validation\ValidationResult;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use TestHelpers\FakeConfiguration;
use TestHelpers\StubActor;

/**
 * Characterization of PUT and DELETE on /api/v2/zones/{id}/records/{record_id}:
 * malformed ids, the two record-type permission checks an update runs, and the
 * fallback the response takes when the row's id changed under it.
 */
class ZonesRecordsControllerUpdateDeleteTest extends V2ControllerTestCase
{

    private const USER_ID = 6;
    private const ZONE_ID = 31;
    private const ZONE_NAME = 'example.com';
    private const RECORD_ID = 55;

    private ApiPermissionService&MockObject $permissions;
    private ZoneReadRepositoryInterface&MockObject $zones;
    private RecordRepositoryInterface&MockObject $records;
    private RecordManagerInterface&MockObject $recordManager;
    /** A real manager over the same record doubles, for checks the manager itself makes */
    private ?RecordManager $realRecordManager = null;
    private ReverseRecordCreator&MockObject $reverseCreator;
    private RecordCommentService&MockObject $comments;
    private RecordCommentSyncService&MockObject $commentSync;
    private bool $commentsSync = false;
    private AuditService&MockObject $audit;

    /** @var array<string, mixed> */
    private array $zoneRow = ['id' => self::ZONE_ID, 'name' => self::ZONE_NAME, 'type' => 'MASTER'];
    private ApiKeyScope $scope;
    private int|string $recordIdParameter = self::RECORD_ID;
    private ?string $ifMatch = null;
    /** Canonical id the backend reports for the zone, as for a zone moved from SQL to API mode */
    private ?int $canonicalZoneId = null;

    protected function setUp(): void
    {
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->zones = $this->createMock(ZoneReadRepositoryInterface::class);
        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->recordManager = $this->createMock(RecordManagerInterface::class);
        $this->reverseCreator = $this->createMock(ReverseRecordCreator::class);
        $this->comments = $this->createMock(RecordCommentService::class);
        $this->commentSync = $this->createMock(RecordCommentSyncService::class);
        $this->audit = $this->createMock(AuditService::class);
        $this->scope = ApiKeyScope::unrestricted();

        $this->permissions->method('canEditZoneContent')->willReturn(true);
        $this->permissions->method('canEditZoneRecord')->willReturn(true);
        $this->permissions->method('getChangeApprovalMode')->willReturn(ChangeApprovalPolicy::MODE_DIRECT);
    }

    /**
     * @return array<string, array{int|string}>
     */
    public static function unusableRecordIdProvider(): array
    {
        return [
            'empty string' => [''],
            // "0" normalizes to int 0, which is falsy and so reads as no id at all.
            'zero' => [0],
            'string zero' => ['0'],
        ];
    }

    #[DataProvider('unusableRecordIdProvider')]
    public function testAnUnusableRecordIdIs400OnUpdate(int|string $recordId): void
    {
        $this->recordIdParameter = $recordId;
        $this->zones->expects($this->never())->method('getZoneById');

        $response = $this->update(['content' => '192.0.2.9']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Valid zone ID and record ID are required', $this->messageOf($response));
    }

    #[DataProvider('unusableRecordIdProvider')]
    public function testAnUnusableRecordIdIs400OnDelete(int|string $recordId): void
    {
        $this->recordIdParameter = $recordId;

        $response = $this->delete();

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Valid zone ID and record ID are required', $this->messageOf($response));
    }

    public function testANonNumericRecordIdIsPassedThroughAsAString(): void
    {
        // API-backend ids are opaque strings; they must reach the repository intact.
        $this->recordIdParameter = 'abc123';
        $this->records->expects($this->once())->method('getRecordById')->with('abc123')->willReturn(null);

        $response = $this->delete();

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Record not found in this zone', $this->messageOf($response));
    }

    public function testARecordBelongingToAnotherZoneIs404(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord(['domain_id' => 999]));

        $response = $this->update(['content' => '192.0.2.9']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Record not found in this zone', $this->messageOf($response));
    }

    public function testAZoneAddressedByItsRowIdFindsRecordsCarryingItsCanonicalId(): void
    {
        $this->canonicalZoneId = 14;
        $this->records->method('getRecordById')->willReturn($this->existingRecord(['domain_id' => 14]));
        $this->recordManager->method('deleteRecord')->willReturn(RecordWriteResult::ok());

        $this->assertSame(204, $this->delete()->getStatusCode());
    }

    public function testAnUpdateThroughTheRowIdReachesARecordCarryingTheCanonicalId(): void
    {
        $this->canonicalZoneId = 14;
        $this->records->method('getRecordById')->willReturn($this->existingRecord(['domain_id' => 14]));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());

        $this->assertSame(200, $this->update(['content' => '192.0.2.9'])->getStatusCode());
    }

    public function testARecordOfAnotherZoneStays404WhenTheZoneHasACanonicalId(): void
    {
        $this->canonicalZoneId = 14;
        $this->records->method('getRecordById')->willReturn($this->existingRecord(['domain_id' => 999]));
        $this->recordManager->expects($this->never())->method('deleteRecord');

        $response = $this->delete();

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Record not found in this zone', $this->messageOf($response));
    }

    public function testTheRecordIsResolvedBeforeTheBodyIsEvenParsed(): void
    {
        // A malformed body on a record that does not exist answers 404, not 400.
        $this->records->method('getRecordById')->willReturn(null);

        $response = $this->updateRaw('"nonsense"');

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testAMalformedBodyOnAnExistingRecordIs400(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());

        $response = $this->updateRaw('"nonsense"');

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Invalid JSON in request body', $this->messageOf($response));
    }

    public function testTheStoredRecordTypeIsCheckedBeforeTheSubmittedOne(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord(['type' => 'SOA']));
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canEditZoneContent')->willReturn(true);
        $this->permissions->method('getChangeApprovalMode')->willReturn(ChangeApprovalPolicy::MODE_DIRECT);
        $this->permissions->expects($this->once())
            ->method('canEditZoneRecord')
            ->with(self::USER_ID, self::ZONE_ID, 'SOA', 'MASTER', 'www.example.com', self::ZONE_NAME)
            ->willReturn(false);

        $response = $this->update(['content' => '192.0.2.9']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('You do not have permission to edit this record type', $this->messageOf($response));
    }

    public function testRetypingIntoAForbiddenTypeIsRefusedBySecondCheck(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canEditZoneContent')->willReturn(true);
        $this->permissions->method('getChangeApprovalMode')->willReturn(ChangeApprovalPolicy::MODE_DIRECT);
        $this->permissions->method('canEditZoneRecord')->willReturnCallback(
            static fn(int $u, int $z, string $type): bool => $type !== 'NS'
        );

        $response = $this->update(['type' => 'ns', 'content' => 'ns1.example.net']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('You do not have permission to edit this record type', $this->messageOf($response));
    }

    /** The real permission rules for a user who owns the zone and holds only own_as_client content editing */
    private function useRealClientPermissions(): void
    {
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('getUserPermissions')->willReturn([Permission::PERM_ZONE_CONTENT_EDIT_OWN_AS_CLIENT]);
        $users->method('hasAdminPermission')->willReturn(false);
        $users->method('userOwnsZone')->willReturn(true);
        $users->method('getUserOwnedZoneIds')->willReturn([self::ZONE_ID]);
        $users->method('getUserGroupIds')->willReturn([]);
        $users->method('getUserById')->willReturn(['id' => self::USER_ID, 'perm_templ' => 1]);
        $users->method('templateGrantsUberuser')->willReturn(false);
        $users->method('getTemplatePermissionNames')->willReturn([]);

        $real = new ApiPermissionService($users, new PermissionService($users));
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canEditZoneContent')->willReturnCallback($real->canEditZoneContent(...));
        $this->permissions->method('canEditZoneRecord')->willReturnCallback($real->canEditZoneRecord(...));
        $this->permissions->method('getChangeApprovalMode')->willReturn(ChangeApprovalPolicy::MODE_DIRECT);
        $this->recordManager->expects($this->never())->method('editRecord');
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}> stored record overrides, request body
     */
    public static function luaEditProvider(): array
    {
        return [
            'content of a stored LUA record' => [['type' => 'LUA', 'content' => 'A "return ifportup(80)"'], ['content' => 'A "return \'192.0.2.9\'"']],
            'rename of a stored LUA record' => [['type' => 'LUA', 'content' => 'A "return \'192.0.2.9\'"'], ['name' => 'moved.example.com']],
            'another type turned into LUA' => [[], ['type' => 'LUA', 'content' => 'A "return \'192.0.2.9\'"']],
        ];
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $body
     */
    #[DataProvider('luaEditProvider')]
    public function testAnOwnAsClientKeyCannotTouchOrCreateALuaRecordThroughAPut(array $stored, array $body): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord($stored));
        $this->useRealClientPermissions();

        $response = $this->update($body);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('You do not have permission to edit this record type', $this->messageOf($response));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function malformedUpdateFieldProvider(): array
    {
        return [
            'integer type' => [['type' => 7]],
            'array content' => [['content' => []]],
            'non-numeric ttl' => [['ttl' => 'soon']],
            'non-numeric priority' => [['priority' => 'high']],
            'unparseable disabled' => [['disabled' => 'perhaps']],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('malformedUpdateFieldProvider')]
    public function testAMalformedFieldIs400WithOneSharedMessage(array $body): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());

        $response = $this->update($body);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Invalid field types in request body', $this->messageOf($response));
    }

    /**
     * Pinned as-is, and it looks wrong: an array 'name' reaches the (string) cast
     * at ZonesRecordsController.php:681, so PHP emits "Array to string conversion"
     * and the record-type permission check is run against the literal "Array"
     * before the type guard below finally answers 400. The refusal is correct; the
     * warning and the bogus permission subject are not.
     */
    public function testAnArrayNameIs400BeforeThePermissionCheckSeesIt(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canEditZoneContent')->willReturn(true);
        $this->permissions->method('getChangeApprovalMode')->willReturn(ChangeApprovalPolicy::MODE_DIRECT);
        $subjects = [];
        $this->permissions->method('canEditZoneRecord')->willReturnCallback(
            static function (int $u, int $z, string $type, ?string $zt, ?string $name) use (&$subjects): bool {
                $subjects[] = $name;
                return true;
            }
        );

        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            $response = $this->update(['name' => ['www']]);
        } finally {
            restore_error_handler();
        }

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Invalid field types in request body', $this->messageOf($response));
        $this->assertSame([], $warnings);
        // The record-type check ran once on the stored record, never on the bogus name
        $this->assertNotContains('Array.example.com', $subjects);
    }

    public function testANegativeTtlIs400OnUpdate(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());

        $response = $this->update(['ttl' => -1]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('TTL must not be negative', $this->messageOf($response));
    }

    public function testAZeroTtlIsAcceptedOnUpdate(): void
    {
        // TTLValidator allows 0, so the API must not refuse it either; assert the
        // value reaches the write rather than merely that the request is not a 400
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->expects($this->once())
            ->method('editRecord')
            ->with($this->callback(static fn(array $record): bool => $record['ttl'] === 0))
            ->willReturn(RecordWriteResult::ok());

        $response = $this->update(['ttl' => 0]);

        $this->assertNotSame(400, $response->getStatusCode());
    }

    public function testADisabledValueOtherThanZeroOrOneIs400OnUpdate(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());

        $response = $this->update(['disabled' => 3]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Disabled field must be 0 or 1', $this->messageOf($response));
    }

    public function testOmittedFieldsKeepTheStoredValues(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->expects($this->once())
            ->method('editRecord')
            ->with([
                'rid' => self::RECORD_ID,
                'zid' => self::ZONE_ID,
                'name' => 'www.example.com',
                'type' => 'A',
                'content' => '192.0.2.9',
                'ttl' => 3600,
                'prio' => 0,
                'disabled' => 0,
            ])
            ->willReturn(RecordWriteResult::ok());

        $response = $this->update(['content' => '192.0.2.9']);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testALonePriorityOrBareValueUpdatesTheKxPreferenceInTheContent(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord(['type' => 'KX', 'content' => '10 kx.example.com']));
        $sent = [];
        $this->recordManager->method('editRecord')->willReturnCallback(function (array $record) use (&$sent): RecordWriteResult {
            $sent[] = [$record['content'], $record['prio']];
            return RecordWriteResult::ok();
        });

        $this->assertSame(200, $this->update(['priority' => 20])->getStatusCode());
        $this->assertSame(200, $this->update(['content' => 'kx.other.com'])->getStatusCode());

        $this->assertSame([['20 kx.example.com', 0], ['10 kx.other.com', 0]], $sent);
    }

    public function testStoredContentWithControlCharactersIsHealedWhenTheBodyOmitsContent(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord(['content' => "192.0.2.1\r"]));
        $this->recordManager->expects($this->once())
            ->method('editRecord')
            ->with($this->callback(static fn(array $record): bool => $record['content'] === '192.0.2.1' && $record['ttl'] === 300))
            ->willReturn(RecordWriteResult::ok());

        $response = $this->update(['ttl' => 300]);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSubmittedContentIsTrimmedOnUpdate(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->expects($this->once())
            ->method('editRecord')
            ->with($this->callback(static fn(array $record): bool => $record['content'] === '192.0.2.9'))
            ->willReturn(RecordWriteResult::ok());

        $response = $this->update(['content' => "192.0.2.9\n"]);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testAFailedEditKeepsTheManagersStatusAndReason(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::failure('Invalid IPv4 address', Refusal::INVALID_INPUT));

        $response = $this->update(['content' => 'not-an-ip']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Invalid IPv4 address', $this->messageOf($response));
    }

    public function testABackendFaultOnEditIsGenericised(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::backendFailure('boom'));

        $response = $this->update(['content' => '192.0.2.9']);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('Failed to update record', $this->messageOf($response));
    }

    public function testABackendVerdictOnEditIs422WithThePowerDnsReason(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::backendRejected('Failed to update record in DNS backend: nope', 'nope'));

        $response = $this->update(['content' => '192.0.2.9']);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Failed to update record: nope', $this->messageOf($response));
    }

    public function testASuccessfulUpdateReturnsTheRereadRow(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordFromId')->willReturn($this->existingRecord(['content' => '192.0.2.9', 'ttl' => 60]));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());

        $response = $this->update(['content' => '192.0.2.9']);
        $record = $this->decode($response)['data']['record'];

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Record updated successfully', $this->messageOf($response));
        $this->assertSame('www', $record['name']);
        $this->assertSame('192.0.2.9', $record['content']);
        $this->assertSame(60, $record['ttl']);
        $this->assertFalse($record['ptr_updated']);
    }

    public function testASuccessfulUpdateReturnsTheStoredComment(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordFromId')->willReturn($this->existingRecord(['content' => '192.0.2.9']));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->records->expects($this->once())->method('getCommentForRecord')->willReturn('web server');

        $record = $this->decode($this->update(['content' => '192.0.2.9']))['data']['record'];

        $this->assertSame('web server', $record['comment']);
    }

    /**
     * The edit flow writes the one api_edit_record line for an API caller, with
     * the row before the edit and the stored row after it (#1655).
     */
    public function testASuccessfulUpdateIsAuditedOnceAsAnApiEdit(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordFromId')->willReturn($this->existingRecord(['content' => '192.0.2.9']));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->audit->expects($this->never())->method('logRecordEdit');
        $this->audit->expects($this->once())->method('logApiRecordEdit')->with(
            self::ZONE_ID,
            $this->callback(fn(array $before): bool => $before['content'] === '192.0.2.1'),
            $this->callback(fn(array $after): bool => $after['name'] === 'www.example.com' && $after['content'] === '192.0.2.9')
        );

        $this->assertSame(200, $this->update(['content' => '192.0.2.9'])->getStatusCode());
    }

    public function testARefusedUpdateIsNotAudited(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::forbidden('no'));
        $this->audit->expects($this->never())->method('logRecordEdit');
        $this->audit->expects($this->never())->method('logApiRecordEdit');

        $this->assertSame(403, $this->update(['content' => '192.0.2.9'])->getStatusCode());
    }

    public function testTheUpdateResponseBodyIsTheDocumentedEnvelope(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordFromId')->willReturn($this->existingRecord(['content' => '192.0.2.9', 'ttl' => 60, 'disabled' => true, 'auth' => true]));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());

        $response = $this->update(['content' => '192.0.2.9', 'ttl' => 60, 'disabled' => true]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'success' => true,
            'data' => [
                'record' => [
                    'id' => self::RECORD_ID,
                    'zone_id' => self::ZONE_ID,
                    'name' => 'www',
                    'type' => 'A',
                    'content' => '192.0.2.9',
                    'ttl' => 60,
                    'priority' => 0,
                    'disabled' => true,
                    'auth' => true,
                    'comment' => null,
                    'ptr_updated' => false,
                ],
            ],
            'message' => 'Record updated successfully',
        ], $this->decode($response));
    }

    public function testTheFallbackResponseBodyMatchesTheRereadOne(): void
    {
        // The API backend re-keys a record on content change; the body is then built
        // from the submitted values and must carry the same keys in the same order
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordFromId')->willReturn(null);
        $this->records->method('getNewRecordId')->willReturn(4242);
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());

        $response = $this->update(['content' => '192.0.2.9', 'ttl' => 60, 'priority' => 5, 'disabled' => true]);

        $this->assertSame([
            'success' => true,
            'data' => [
                'record' => [
                    'id' => 4242,
                    'zone_id' => self::ZONE_ID,
                    'name' => 'www',
                    'type' => 'A',
                    'content' => '192.0.2.9',
                    'ttl' => 60,
                    'priority' => 5,
                    'disabled' => true,
                    'auth' => true,
                    'comment' => null,
                    'ptr_updated' => false,
                ],
            ],
            'message' => 'Record updated successfully',
        ], $this->decode($response));
    }

    public function testUpdatePtrSyncsTheReverseRecordWithTheRereadValuesAndReportsIt(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordFromId')->willReturn($this->existingRecord(['content' => '192.0.2.9', 'ttl' => 60]));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->reverseCreator->expects($this->once())->method('updateReverseRecord')
            ->with('A', '192.0.2.1', 'www.example.com', 'A', '192.0.2.9', 'www.example.com', self::ZONE_ID, 60, 0)
            ->willReturn(['success' => true, 'message' => 'PTR record updated']);

        $response = $this->update(['content' => '192.0.2.9', 'update_ptr' => true]);
        $body = $this->decode($response);

        $this->assertSame('Record updated successfully PTR record updated', $body['message']);
        $this->assertTrue($body['data']['record']['ptr_updated']);
    }

    public function testAZoneScopedKeyCannotMoveThePtrIntoAReverseZoneOutsideItsScope(): void
    {
        $this->scope = new ApiKeyScope([self::ZONE_ID], null, false);
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $gate = null;
        $this->reverseCreator->method('updateReverseRecord')->willReturnCallback(
            function (mixed ...$args) use (&$gate): array {
                $gate = $args['zoneAllowed'] ?? $args[11] ?? null;
                return ['success' => true, 'message' => 'PTR record updated'];
            }
        );

        $this->update(['content' => '192.0.2.9', 'update_ptr' => true]);

        $this->assertNotNull($gate);
        $this->assertTrue($gate(self::ZONE_ID));
        $this->assertFalse($gate(self::ZONE_ID + 100));
    }

    public function testAFailedPtrSyncKeepsTheUpdateAndReportsTheFailureInTheMessage(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->reverseCreator->method('updateReverseRecord')->willReturn(['success' => false, 'message' => 'no reverse zone']);

        $response = $this->update(['content' => '192.0.2.9', 'update_ptr' => true]);
        $body = $this->decode($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Record updated successfully PTR record update failed: no reverse zone', $body['message']);
        $this->assertFalse($body['data']['record']['ptr_updated']);
    }

    public function testAThrowingPtrSyncIsReportedTheSameWay(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->reverseCreator->method('updateReverseRecord')->willThrowException(new \RuntimeException('backend down'));

        $response = $this->update(['content' => '192.0.2.9', 'update_ptr' => true]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Record updated successfully PTR record update failed: backend down', $this->messageOf($response));
    }

    public function testUpdatePtrOnANonAddressRecordNeverTouchesTheReverseCreator(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord(['type' => 'TXT', 'content' => '"x"']));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->reverseCreator->expects($this->never())->method('updateReverseRecord');

        $response = $this->update(['content' => 'y', 'update_ptr' => true]);

        $this->assertSame('Record updated successfully', $this->messageOf($response));
    }

    public function testWhenTheOldIdNoLongerResolvesTheNewOneIsLookedUp(): void
    {
        // The API backend re-keys a record when its content changes; returning the
        // stale id would hand the caller an identifier that 404s next request.
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordFromId')->willReturn(null);
        $this->records->expects($this->once())
            ->method('getNewRecordId')
            ->with(self::ZONE_ID, 'www.example.com', 'A', '192.0.2.9')
            ->willReturn(4242);
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());

        $record = $this->decode($this->update(['content' => '192.0.2.9']))['data']['record'];

        $this->assertSame(4242, $record['id']);
        $this->assertSame('192.0.2.9', $record['content']);
    }

    public function testTheSubmittedRecordIdSurvivesWhenNoNewIdIsFound(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordFromId')->willReturn(null);
        $this->records->method('getNewRecordId')->willReturn(null);
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());

        $record = $this->decode($this->update(['content' => '192.0.2.9']))['data']['record'];

        $this->assertSame(self::RECORD_ID, $record['id']);
    }

    public function testATxtUpdateReQuotesOnTheWayInAndUnquotesOnTheWayOut(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord(['type' => 'TXT', 'content' => '"old"']));
        $this->records->method('getRecordFromId')->willReturn($this->existingRecord(['type' => 'TXT', 'content' => '"new value"']));
        $this->recordManager->expects($this->once())
            ->method('editRecord')
            ->with($this->callback(static fn(array $data): bool => $data['content'] === '"new value"'))
            ->willReturn(RecordWriteResult::ok());

        $record = $this->decode($this->update(['content' => 'new value']))['data']['record'];

        $this->assertSame('new value', $record['content']);
    }

    public function testEditingARecordIntoACopyOfAnotherRecordIs409WithTheContractWording(): void
    {
        $sibling = $this->existingRecord(['id' => self::RECORD_ID + 1, 'content' => '192.0.2.2']);
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordDetailsFromRecordId')->willReturn(['zid' => self::ZONE_ID] + $this->existingRecord());
        $this->records->method('getRRSetRecords')->willReturn([$this->existingRecord(), $sibling]);
        $backend = $this->createMockForIntersectionOfInterfaces([RecordWriteBackendInterface::class, BackendCapabilitiesInterface::class]);
        $backend->expects($this->never())->method('editRecord');
        $this->useRealRecordManager($backend);

        $response = $this->update(['content' => '192.0.2.2']);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('A record with this hostname, type, and content already exists', $this->messageOf($response));
    }

    public function testACommentInTheBodyIsStoredWithTheWriteAndAgainstTheRecord(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordFromId')->willReturn($this->existingRecord(['content' => '192.0.2.9']));
        $this->recordManager->expects($this->once())->method('editRecord')
            ->with($this->anything(), true, ['content' => 'Web server', 'account' => 'apiuser'])
            ->willReturn(RecordWriteResult::ok());
        $this->comments->expects($this->once())->method('updateCommentForRecord')
            ->with(self::ZONE_ID, 'www.example.com', 'A', 'Web server', self::RECORD_ID, 'apiuser');

        $response = $this->update(['content' => '192.0.2.9', 'comment' => 'Web server']);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testTheUpdateCommentIsTrimmedAsOnCreate(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordFromId')->willReturn($this->existingRecord());
        $this->recordManager->expects($this->once())->method('editRecord')
            ->with($this->anything(), true, ['content' => 'web', 'account' => 'apiuser'])
            ->willReturn(RecordWriteResult::ok());
        $this->comments->expects($this->once())->method('updateCommentForRecord')
            ->with(self::ZONE_ID, 'www.example.com', 'A', 'web', self::RECORD_ID, 'apiuser');

        $this->assertSame(200, $this->update(['comment' => '  web  '])->getStatusCode());
    }

    public function testAWhitespaceOnlyUpdateCommentClearsIt(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordFromId')->willReturn($this->existingRecord());
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->comments->expects($this->once())->method('updateCommentForRecord')
            ->with(self::ZONE_ID, 'www.example.com', 'A', '', self::RECORD_ID, 'apiuser');

        $this->assertSame(200, $this->update(['comment' => '   '])->getStatusCode());
    }

    public function testASyncedCommentIsCheckedAgainstTheKeyOwner(): void
    {
        $this->commentsSync = true;
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordFromId')->willReturn($this->existingRecord(['content' => '192.0.2.9']));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->commentSync->expects($this->once())->method('updateRelatedRecordComments')
            ->with($this->anything(), $this->anything(), 'Web server', 'apiuser', self::USER_ID);

        $this->update(['content' => '192.0.2.9', 'comment' => 'Web server']);
    }

    public function testWithoutACommentInTheBodyTheWriteCarriesNoneAndTheRecordCommentIsLeftAlone(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordFromId')->willReturn($this->existingRecord(['content' => '192.0.2.9']));
        $this->recordManager->expects($this->once())->method('editRecord')
            ->with($this->anything(), true, null)
            ->willReturn(RecordWriteResult::ok());
        $this->comments->expects($this->never())->method('updateCommentForRecord');
        $this->comments->expects($this->never())->method('updateComment');

        $this->update(['content' => '192.0.2.9']);
    }

    public function testARenameWithoutACommentCarriesTheExistingCommentAlong(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->records->method('getRecordFromId')->willReturn($this->existingRecord(['name' => 'web.example.com']));
        $this->recordManager->method('editRecord')->willReturn(RecordWriteResult::ok());
        $this->comments->method('findComment')->willReturnCallback(
            static fn(int $zoneId, string $name): ?RecordComment => $name === 'www.example.com'
                ? RecordComment::create($zoneId, $name, 'A', 'keep me', 'someone')
                : null
        );
        $this->records->method('readRecordsByName')->willReturn([]);
        $this->comments->expects($this->once())->method('updateComment')
            ->with(self::ZONE_ID, 'www.example.com', 'A', 'web.example.com', 'A', 'keep me', 'apiuser');

        $response = $this->update(['name' => 'web']);

        $this->assertSame('web', $this->decode($response)['data']['record']['name']);
    }

    public function testANonStringCommentIs400WithTheSharedMessage(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->expects($this->never())->method('editRecord');

        $response = $this->update(['comment' => 7]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Invalid field types in request body', $this->messageOf($response));
    }

    public function testDeletingARecordFromAnotherZoneIs404(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord(['domain_id' => 4]));
        $this->recordManager->expects($this->never())->method('deleteRecord');

        $response = $this->delete();

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testDeletingAProtectedRecordTypeIs403WithTheDeleteWording(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord(['type' => 'NS']));
        $this->permissions = $this->createMock(ApiPermissionService::class);
        $this->permissions->method('canEditZoneContent')->willReturn(true);
        $this->permissions->method('getChangeApprovalMode')->willReturn(ChangeApprovalPolicy::MODE_DIRECT);
        $this->permissions->method('canEditZoneRecord')->willReturn(false);

        $response = $this->delete();

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('You do not have permission to delete this record type', $this->messageOf($response));
    }

    public function testASuccessfulDeleteIs204WithAnEmptyBody(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->method('deleteRecord')->willReturn(RecordWriteResult::ok());

        $response = $this->delete();

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('', (string)$response->getContent());
    }

    /**
     * The API delete goes straight to the record manager, which writes no audit
     * line of its own, so the controller's api_delete_record line is the only one.
     */
    public function testASuccessfulDeleteIsAuditedOnceByTheController(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->method('deleteRecord')->willReturn(RecordWriteResult::ok());
        $this->audit->expects($this->once())->method('logApiRecordDelete')->with(self::ZONE_ID, 'www.example.com', 'A', '192.0.2.1');
        $this->audit->expects($this->never())->method('logRecordDelete');

        $this->assertSame(204, $this->delete()->getStatusCode());
    }

    public function testAFailedDeleteIsNotAudited(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->method('deleteRecord')->willReturn(RecordWriteResult::forbidden('no'));
        $this->audit->expects($this->never())->method('logApiRecordDelete');

        $this->assertSame(403, $this->delete()->getStatusCode());
    }

    public function testAFailedDeleteKeepsTheRefusalReasonButHidesBackendFaults(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->method('deleteRecord')->willReturn(RecordWriteResult::forbidden('SOA records cannot be deleted'));

        $response = $this->delete();

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('SOA records cannot be deleted', $this->messageOf($response));
    }

    public function testABackendFaultOnDeleteIsGenericised(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->method('deleteRecord')->willReturn(RecordWriteResult::backendFailure('boom'));

        $response = $this->delete();

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('Failed to delete record', $this->messageOf($response));
    }

    public function testABackendVerdictOnDeleteIs422WithThePowerDnsReason(): void
    {
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->method('deleteRecord')->willReturn(RecordWriteResult::backendRejected('Failed to delete record from DNS backend: nope', 'nope'));

        $response = $this->delete();

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Failed to delete record: nope', $this->messageOf($response));
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function existingRecord(array $overrides = []): array
    {
        return array_merge([
            'id' => self::RECORD_ID,
            'domain_id' => self::ZONE_ID,
            'name' => 'www.example.com',
            'type' => 'A',
            'content' => '192.0.2.1',
            'ttl' => 3600,
            'prio' => 0,
            'disabled' => 0,
        ], $overrides);
    }

    private function useRealRecordManager(RecordWriteBackendInterface&BackendCapabilitiesInterface $backend): void
    {
        $config = new FakeConfiguration(['dns' => ['ttl' => 3600, 'hostmaster' => 'hostmaster.example.com']]);
        $validation = $this->createMock(DnsRecordValidationServiceInterface::class);
        $validation->method('validateRecord')->willReturnCallback(
            static fn(int|string $rid, int $zid, string $type, string $content, string $name, ?int $prio, ?int $ttl): ValidationResult => ValidationResult::success(['content' => $content, 'name' => $name, 'ttl' => $ttl, 'prio' => $prio])
        );
        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainType')->willReturn('MASTER');
        $domains->method('getDomainNameById')->willReturn(self::ZONE_NAME);
        $repositories = $this->createMock(RepositoryFactoryInterface::class);
        $repositories->method('createRecordRepository')->willReturn($this->records);
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('getEditPermissionLevel')->willReturn('all');
        $permissions->method('userOwnsZone')->willReturn(true);

        $this->realRecordManager = new RecordManager(
            new PdoTransaction(new PDO('sqlite::memory:')),
            $config,
            $validation,
            $this->createMock(SOARecordManagerInterface::class),
            $domains,
            $repositories,
            fn() => null,
            $backend,
            $permissions,
            $this->createMock(RecordChangeWriterInterface::class),
            $this->createMock(TemplateRecordLinkRepositoryInterface::class),
            new StubActor(self::USER_ID)
        );
    }

    private function editConfig(): ConfigurationInterface
    {
        $config = $this->createMock(ConfigurationInterface::class);
        $config->method('get')->willReturnCallback(
            fn(string $group, string $key): ?bool => $group === 'misc' && $key === 'record_comments_sync' ? $this->commentsSync : null
        );

        return $config;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function update(array $body): JsonResponse
    {
        return $this->updateRaw((string)json_encode($body));
    }

    private function updateRaw(string $rawBody): JsonResponse
    {
        return $this->invokeHandler('updateRecord', 'PUT', $rawBody);
    }

    private function delete(): JsonResponse
    {
        return $this->invokeHandler('deleteRecord', 'DELETE', '');
    }

    private function invokeHandler(string $handler, string $method, string $rawBody): JsonResponse
    {
        $controller = $this->bareController(ZonesRecordsController::class);
        $this->injectBaseCollaborators($controller, $method);
        $this->inject($controller, 'request', Request::create(
            '/api/v2/zones/' . self::ZONE_ID . '/records/' . self::RECORD_ID,
            $method,
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'] + ($this->ifMatch === null ? [] : ['HTTP_IF_MATCH' => $this->ifMatch]),
            $rawBody
        ));

        $this->zones->method('getZoneById')->willReturn($this->zoneRow);

        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainNameById')->willReturn(self::ZONE_NAME);

        $backend = $this->createMock(DnsBackendProviderInterface::class);
        $backend->method('getZoneIdByName')->willReturnCallback(
            fn(string $name): ?int => $name === self::ZONE_NAME ? $this->canonicalZoneId : null
        );

        $factory = $this->createMock(ControllerServiceFactory::class);
        $factory->method('domainRepository')->willReturn($domains);
        $factory->method('dnsBackendProvider')->willReturn($backend);
        $factory->method('auditService')->willReturn($this->audit);
        $factory->method('reverseRecordCreator')->willReturn($this->reverseCreator);
        $factory->method('userRepository')->willReturn($this->stubUsers());
        // The real edit flow over the same doubles, so the PUT is characterized end to end
        $factory->method('recordEditService')->willReturn(new RecordEditService(
            $this->realRecordManager ?? $this->recordManager,
            $this->records,
            $domains,
            $this->createMock(SOARecordManagerInterface::class),
            $this->reverseCreator,
            $this->comments,
            $this->commentSync,
            $this->audit,
            $this->editConfig(),
            new NullLogger(),
            $this->createStub(ChangeApprovalContext::class),
            $this->createStub(\Poweradmin\Domain\Service\Auth\PermissionService::class)
        ));

        $ttlResolver = $this->createMock(ReverseTtlResolver::class);
        $ttlResolver->method('resolveTtlForType')->willReturn(3600);

        $this->inject($controller, 'serviceFactory', $factory);
        $this->inject($controller, 'zoneRepository', $this->zones);
        $this->inject($controller, 'recordRepository', $this->records);
        $this->inject($controller, 'recordManager', $this->realRecordManager ?? $this->recordManager);
        $this->inject($controller, 'apiPermissionService', $this->permissions);
        $this->inject($controller, 'reverseTtlResolver', $ttlResolver);
        $this->inject($controller, 'authenticatedUserId', self::USER_ID);
        $this->inject($controller, 'apiKeyScope', $this->scope);
        $this->inject($controller, 'pathParameters', ['id' => self::ZONE_ID, 'record_id' => $this->recordIdParameter]);

        return $this->callHandler($controller, $handler);
    }
    public function testAnOutOfScopeStoredTypeCannotBeUpdatedOrDeleted(): void
    {
        $this->scope = new ApiKeyScope(null, null, false, null, false, ['A']);
        $this->records->method('getRecordById')->willReturn($this->existingRecord(['type' => 'TXT']));
        $this->recordManager->expects($this->never())->method('editRecord');
        $this->recordManager->expects($this->never())->method('deleteRecord');

        $updated = $this->update(['type' => 'A', 'content' => '192.0.2.1']);
        $deleted = $this->delete();
        $this->assertSame(404, $updated->getStatusCode());
        $this->assertSame(404, $deleted->getStatusCode());
        $this->assertSame('Record not found in this zone', $this->messageOf($updated));
        $this->assertSame($this->messageOf($updated), $this->messageOf($deleted));
    }

    public function testIfMatchDoesNotTellAnOutOfScopeRecordFromAMissingOne(): void
    {
        $this->scope = new ApiKeyScope(null, null, false, null, false, ['A']);
        $this->ifMatch = '"x"';
        $stored = $this->existingRecord(['type' => 'TXT']);
        $this->records->method('getRecordById')->willReturnOnConsecutiveCalls(null, $stored, null, $stored);
        $this->recordManager->expects($this->never())->method('editRecord');
        $this->recordManager->expects($this->never())->method('deleteRecord');

        foreach ([fn() => $this->update(['content' => 'test']), fn() => $this->delete()] as $request) {
            $missing = $request();
            $outOfScope = $request();
            $this->assertSame(412, $missing->getStatusCode());
            $this->assertSame($missing->getStatusCode(), $outOfScope->getStatusCode());
            $this->assertSame($this->messageOf($missing), $this->messageOf($outOfScope));
        }
    }

    public function testAnAllowedRecordCannotBeChangedToAnOutOfScopeType(): void
    {
        $this->scope = new ApiKeyScope(null, null, false, null, false, ['A']);
        $this->records->method('getRecordById')->willReturn($this->existingRecord());
        $this->recordManager->expects($this->never())->method('editRecord');
        $this->assertSame(403, $this->update(['type' => 'TXT', 'content' => 'test'])->getStatusCode());
    }
}
