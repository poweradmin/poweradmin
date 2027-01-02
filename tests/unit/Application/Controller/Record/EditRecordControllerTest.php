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

namespace Poweradmin\Tests\Unit\Application\Controller\Record;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Poweradmin\Application\Service\Zone\ChangeApprovalContext;
use Poweradmin\Application\Controller\Record\EditRecordController;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Application\Service\Record\RecordCommentService;
use Poweradmin\Application\Service\Record\RecordCommentSyncService;
use Poweradmin\Application\Service\Record\RecordEditService;
use Poweradmin\Domain\Model\RecordComment;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Service\Zone\ChangeApprovalPolicy;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Dns\ReverseRecordCreator;
use Poweradmin\Domain\Service\User\UserPreferenceService;
use Poweradmin\Domain\Service\Validation\RecordField;
use Poweradmin\Domain\Service\Validation\Refusal;
use Poweradmin\Domain\Service\Zone\ZoneChangeRequestResult;
use Poweradmin\Domain\Service\Zone\ZoneChangeRequestService;
use Poweradmin\Domain\Service\Zone\ZoneEditSubmission;
use Psr\Log\NullLogger;
use Poweradmin\Application\Controller\RequestHalted;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;

/**
 * Characterizes the edit-record page: the order in which it refuses a request,
 * how a save is normalised before it reaches the record manager, what each
 * outcome flashes, and when the change-request path takes over.
 */
#[CoversClass(EditRecordController::class)]
class EditRecordControllerTest extends SeamControllerTestCase
{
    private const ZONE_ID = 12;
    private const RECORD_ID = 34;

    private string $editLevel = 'all';
    private string $changeRequestLevel = 'none';
    private bool $ownsZone = true;
    private bool $canViewOthers = true;
    private bool $canPerformZoneAction = true;
    private string $zoneType = 'MASTER';
    private ?string $zoneName = 'example.com';
    private int $zoneIdOfRecord = self::ZONE_ID;

    /** @var array<string, mixed>|null */
    private ?array $storedRecord = [
        'id' => self::RECORD_ID,
        'name' => 'www.example.com',
        'type' => 'A',
        'content' => '192.0.2.1',
        'ttl' => 3600,
        'prio' => 0,
    ];

    private RecordWriteResult $editResult;

    /** @var array<string, mixed>|null The row handed to RecordManager::editRecord() */
    private ?array $editedRecord = null;

    /** @var array{content: string, account: string}|null The RRset comment handed to editRecord() */
    private ?array $editedComment = null;

    /** @var array<string, mixed>|null The stored row after a successful write, as a reread returns it */
    private ?array $savedRecord = null;

    private ZoneChangeRequestResult $fileResult;

    /** @var array{success: bool, message?: string} */
    private array $reverseResult = ['success' => true];

    /** @var PermissionService&MockObject */
    private PermissionService $permissions;

    /** @var RecordRepositoryInterface&MockObject */
    private RecordRepositoryInterface $records;

    /** @var DomainRepositoryInterface&MockObject */
    private DomainRepositoryInterface $domains;

    /** @var SOARecordManagerInterface&MockObject */
    private SOARecordManagerInterface $soa;

    /** @var ReverseRecordCreator&MockObject */
    private ReverseRecordCreator $reverseCreator;

    /** @var RecordCommentService&MockObject */
    private RecordCommentService $comments;

    /** @var RecordCommentSyncService&MockObject */
    private RecordCommentSyncService $commentSync;

    /** @var AuditService&MockObject */
    private AuditService $audit;

    /** @var ZoneChangeRequestService&MockObject */
    private ZoneChangeRequestService $changeRequests;

    protected function setUp(): void
    {
        parent::setUp();

        $this->editResult = RecordWriteResult::ok();
        $this->fileResult = ZoneChangeRequestResult::ok(9, 'filed');

        $this->permissions = $this->createMock(PermissionService::class);
        $this->permissions->method('hasPermission')->willReturnCallback(fn(): bool => $this->canViewOthers);
        $this->permissions->method('canPerformZoneAction')->willReturnCallback(fn(): bool => $this->canPerformZoneAction);
        $this->permissions->method('userOwnsZone')->willReturnCallback(fn(): bool => $this->ownsZone);
        $this->permissions->method('getEditPermissionLevelForZone')->willReturnCallback(fn(): string => $this->editLevel);
        $this->permissions->method('getChangeRequestPermissionLevelForZone')
            ->willReturnCallback(fn(): string => $this->changeRequestLevel);

        $this->records = $this->createMock(RecordRepositoryInterface::class);
        $this->records->method('getZoneIdFromRecordId')->willReturnCallback(fn(): int => $this->zoneIdOfRecord);
        // Before the write the stored row; after it the row the write left behind
        $this->records->method('getRecordFromId')->willReturnCallback(fn(): ?array => $this->savedRecord ?? $this->storedRecord);

        $this->domains = $this->createMock(DomainRepositoryInterface::class);
        $this->domains->method('getDomainType')->willReturnCallback(fn(): string => $this->zoneType);
        $this->domains->method('getDomainNameById')->willReturnCallback(fn(): ?string => $this->zoneName);

        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->method('editRecord')->willReturnCallback(function (array $record, bool $finalize = true, ?array $comment = null): RecordWriteResult {
            $this->editedRecord = $record;
            $this->editedComment = $comment;
            if ($this->editResult->success && $this->storedRecord !== null) {
                $this->savedRecord = array_merge(
                    $this->storedRecord,
                    array_intersect_key($record, array_flip(['name', 'type', 'content', 'ttl', 'prio', 'disabled']))
                );
            }
            return $this->editResult;
        });

        $this->audit = $this->createMock(AuditService::class);
        $this->soa = $this->createMock(SOARecordManagerInterface::class);
        $this->reverseCreator = $this->createMock(ReverseRecordCreator::class);
        $this->reverseCreator->method('updateReverseRecord')->willReturnCallback(fn(): array => $this->reverseResult);

        $this->comments = $this->createMock(RecordCommentService::class);
        $this->commentSync = $this->createMock(RecordCommentSyncService::class);

        $this->changeRequests = $this->createMock(ZoneChangeRequestService::class);
        $this->changeRequests->method('fileRecordEdits')->willReturnCallback(fn(): ZoneChangeRequestResult => $this->fileResult);

        $preferences = $this->createMock(UserPreferenceService::class);
        $preferences->method('getDisplayHostnameOnly')->willReturn(false);

        $this->factory->method('permissionService')->willReturn($this->permissions);
        $this->factory->method('recordRepository')->willReturn($this->records);
        $this->factory->method('domainRepository')->willReturn($this->domains);
        $this->factory->method('recordManager')->willReturn($recordManager);
        $this->factory->method('soaRecordManager')->willReturn($this->soa);
        $this->factory->method('reverseRecordCreator')->willReturn($this->reverseCreator);
        $this->factory->method('auditService')->willReturn($this->audit);
        $this->factory->method('userPreferenceService')->willReturn($preferences);
        $this->factory->method('zoneChangeRequestService')->willReturn($this->changeRequests);
        // The real edit flow over the same doubles, so the page is characterized end to end
        $this->factory->method('recordEditService')->willReturnCallback(fn(): RecordEditService => new RecordEditService(
            $recordManager,
            $this->records,
            $this->domains,
            $this->soa,
            $this->reverseCreator,
            $this->comments,
            $this->commentSync,
            $this->audit,
            $this->config,
            new NullLogger(),
            $this->createStub(ChangeApprovalContext::class),
            $this->createStub(\Poweradmin\Domain\Service\Auth\PermissionService::class)
        ));
    }

    /** @param array<string, array<string, mixed>> $config */
    private function makeController(array $config = [], ?string $recordId = null): TestableEditRecordController
    {
        return new TestableEditRecordController(
            ['id' => $recordId ?? (string)self::RECORD_ID] + $this->requestData(),
            $this->environment($this->configure($config)),
            $this->comments
        );
    }

    private function haltOf(TestableEditRecordController $controller): RequestHalted
    {
        try {
            $controller->run();
        } catch (RequestHalted $halt) {
            return $halt;
        }

        $this->fail('Expected the request to end early.');
    }

    // ---------------------------------------------------------------- gates

    /** @return array<string, array{0: string}> */
    public static function badRecordIdProvider(): array
    {
        return [
            'empty' => [''],
            'zero is falsy' => ['0'],
            'not a number and not an encoded id' => ['abc'],
        ];
    }

    #[DataProvider('badRecordIdProvider')]
    public function testAnUnusableRecordIdIsRefusedBeforeAnyLookup(string $recordId): void
    {
        $this->records->expects($this->never())->method('getZoneIdFromRecordId');

        $halt = $this->haltOf($this->makeController([], $recordId));

        $this->assertSame(RequestHalted::KIND_ERROR, $halt->kind);
        $this->assertSame('Invalid record ID.', $halt->target);
    }

    public function testARecordWithoutAZoneIsRefusedWithTheSameMessage(): void
    {
        // The repository declares a non-nullable int, so the controller's
        // "no zone" branch is only ever reached with a zero id.
        $this->zoneIdOfRecord = 0;

        $this->assertSame('Invalid record ID.', $this->haltOf($this->makeController())->target);
    }

    public function testAMissingRecordAnswersAUserWithoutViewOthersLikeAForeignRecord(): void
    {
        $this->canViewOthers = false;
        $this->zoneIdOfRecord = 0;

        $this->assertSame('You do not have permission to view this record.', $this->haltOf($this->makeController())->target);
    }

    public function testViewingNeedsEitherTheZoneOrTheViewOthersPermission(): void
    {
        $this->canViewOthers = false;
        $this->canPerformZoneAction = false;

        $halt = $this->haltOf($this->makeController());

        $this->assertSame('You do not have permission to view this record.', $halt->target);
    }

    public function testZoneScopedViewPermissionIsEnoughWithoutViewOthers(): void
    {
        $this->canViewOthers = false;
        $this->canPerformZoneAction = true;

        $controller = $this->makeController();
        $controller->run();

        $this->assertSame('edit_record.html', $this->output->rendered[0][0]);
    }

    public function testASevenFieldSoaPassesItsPartsDurationsAndTheConfiguredDefaults(): void
    {
        $this->storedRecord['type'] = 'SOA';
        $this->storedRecord['content'] = 'ns1.example.com. hostmaster.example.com. 2026100501 28800 7200 604800 86400';

        $controller = $this->makeController(['dns' => ['soa_refresh' => 10800, 'soa_retry' => 900, 'soa_expire' => 1209600, 'soa_minimum' => 300]]);
        $controller->run();
        $params = $this->renderedParams();

        $this->assertSame('2026100501', $params['soa_fields']['serial']);
        $this->assertSame(['refresh' => '8h', 'retry' => '2h', 'expire' => '1w', 'minimum' => '1d'], $params['soa_durations']);
        $this->assertSame(['refresh' => 10800, 'retry' => 900, 'expire' => 1209600, 'minimum' => 300], $params['soa_defaults']);
    }

    public function testAnNidWithItsPreferenceOnlyInPrioShowsItInTheContent(): void
    {
        $this->storedRecord['type'] = 'nid';
        $this->storedRecord['content'] = '1000:0000:0000:0001';
        $this->storedRecord['prio'] = 10;

        $controller = $this->makeController();
        $controller->run();

        $this->assertSame('10 1000:0000:0000:0001', $this->renderedParams()['record']['content']);
    }

    public function testAnNidWithThePreferenceInTheContentIsShownAsStored(): void
    {
        $this->storedRecord['type'] = 'NID';
        $this->storedRecord['content'] = '10 1000:0000:0000:0001';
        $this->storedRecord['prio'] = 0;

        $controller = $this->makeController();
        $controller->run();

        $this->assertSame('10 1000:0000:0000:0001', $this->renderedParams()['record']['content']);
    }

    public function testANonSoaRecordHasNoSoaPartsButStillCarriesTheDefaults(): void
    {
        $controller = $this->makeController();
        $controller->run();
        $params = $this->renderedParams();

        $this->assertNull($params['soa_fields']);
        $this->assertSame([], $params['soa_durations']);
        $this->assertSame(['refresh' => 28800, 'retry' => 7200, 'expire' => 604800, 'minimum' => 86400], $params['soa_defaults']);
    }

    public function testAReadOnlyZoneIsRefusedBeforeTheEditPermissionIsResolved(): void
    {
        $this->zoneType = 'SLAVE';
        $this->editLevel = 'none';

        $halt = $this->haltOf($this->makeController());

        $this->assertSame('You cannot edit records in a read-only zone.', $halt->target);
    }

    public function testWithoutAnyEditLevelTheRecordCannotBeOpened(): void
    {
        $this->editLevel = 'none';

        $halt = $this->haltOf($this->makeController());

        $this->assertSame('You do not have permission to edit this record.', $halt->target);
    }

    public function testARequesterGetsTheEditorFormInRequestMode(): void
    {
        // No edit rights, but a change-request level: the form opens and the
        // save files a request instead of writing.
        $this->editLevel = 'none';
        $this->changeRequestLevel = 'all';

        $controller = $this->makeController(['approval' => ['enabled' => true]]);
        $controller->run();
        $params = $this->renderedParams();

        $this->assertSame(ChangeApprovalPolicy::MODE_REQUEST, $params['edit_mode']);
        $this->assertSame('all', $params['perm_edit'], 'the change-request level stands in for the edit level');
        // Because the change-request level is passed on as perm_edit, the
        // template is told the zone is editable even in request mode. As-is.
        $this->assertTrue($params['zone_is_editable']);
    }

    public function testAMissingRecordRowIsReportedByTheForm(): void
    {
        $this->storedRecord = null;

        $this->assertSame('Record not found.', $this->haltOf($this->makeController())->target);
    }

    // ------------------------------------------------------------ direct save

    public function testASuccessfulSaveFlashesAndRedirectsToTheZone(): void
    {
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9', 'ttl' => '300']);

        $halt = $this->haltOf($this->makeController());

        $this->assertSame(RequestHalted::KIND_REDIRECT, $halt->kind);
        $this->assertSame('/zones/12/edit', $halt->target);
        $this->assertSame([['success', 'The record has been updated successfully.']], $this->messagesFor('edit'));
    }

    public function testASaveFromAZoneListPageReturnsToThatPage(): void
    {
        $this->post([
            'rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9',
            'list_return' => ['start' => '2', 'record_sort_by' => 'ttl', 'sort_direction' => 'desc', 'evil' => '//x'],
        ]);

        $halt = $this->haltOf($this->makeController());

        $this->assertSame('/zones/12/edit?start=2&record_sort_by=ttl&sort_direction=DESC', $halt->target);
        $this->assertSame([['success', 'The record has been updated successfully.']], $this->messagesFor('edit'));
    }

    public function testTheSearchReturnWinsOverTheZoneListReturn(): void
    {
        $this->post([
            'rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9',
            'search_return' => ['query' => 'www'], 'list_return' => ['start' => '2'],
        ]);

        $this->assertSame('/search?query=www', $this->haltOf($this->makeController())->target);
    }

    public function testTheFormCarriesTheZoneListItWasOpenedFrom(): void
    {
        $this->query(['list_return' => ['start' => '3', 'content' => '192.0.2.1', 'bogus' => 'x']]);

        $this->makeController()->run();

        $this->assertSame(['start' => '3', 'content' => '192.0.2.1'], $this->renderedParams()['list_return']);
    }

    // ------------------------------------------------- return to the search

    public function testASaveFromTheSearchResultsReturnsToTheSameSearch(): void
    {
        $this->post([
            'rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9',
            'search_return' => ['query' => 'www type:a', 'records' => 'true', 'records_page' => '2'],
        ]);

        $halt = $this->haltOf($this->makeController());

        $this->assertSame(RequestHalted::KIND_REDIRECT, $halt->kind);
        $this->assertSame('/search?query=www+type%3Aa&records=true&records_page=2', $halt->target);
        $this->assertSame([['success', 'The record has been updated successfully.']], $this->messagesFor('search'));
        $this->assertSame([], $this->messagesFor('edit'));
    }

    /** @return array<string, array{0: mixed}> */
    public static function hostileReturnProvider(): array
    {
        return [
            'a URL as the query' => [['query' => 'https://evil.example/', 'next' => '//evil.example']],
            'a header break in a filter' => [['query' => 'www', 'content_filter' => "x\r\nLocation: //evil.example"]],
            'arrays for values' => [['query' => 'www', 'records' => ['x'], 'type_filter' => ['A'], 'records_page' => ['2']]],
            'unknown keys only' => [['url' => '//evil.example', 'redirect' => 'https://evil.example/']],
            'not an array' => ['//evil.example'],
        ];
    }

    #[DataProvider('hostileReturnProvider')]
    public function testAReturnTargetIsRebuiltFromWhitelistedArgumentsOnly(mixed $searchReturn): void
    {
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9', 'search_return' => $searchReturn]);

        $target = $this->haltOf($this->makeController())->target;

        // Whatever arrives, the path is fixed and every value sits urlencoded in the query
        $this->assertMatchesRegularExpression('#^/(search\?query=[A-Za-z0-9%+._-]*(&(zones|records|wildcard|reverse|comments|type_filter|content_filter|zones_page|records_page)=[A-Za-z0-9%+._-]*)*|zones/12/edit)$#', $target);
        $this->assertStringNotContainsString('evil.example/', $target);
    }

    public function testWithoutAQueryTheReturnTargetIsIgnored(): void
    {
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9', 'search_return' => ['records' => 'true']]);

        $this->assertSame('/zones/12/edit', $this->haltOf($this->makeController())->target);
    }

    public function testTheFormCarriesTheSearchItWasOpenedFrom(): void
    {
        $this->query(['search_return' => ['query' => 'www', 'zones' => 'true', 'evil' => '//x']]);

        $this->makeController()->run();

        $this->assertSame(['query' => 'www', 'zones' => 'true'], $this->renderedParams()['search_return']);
    }

    public function testARefusedSaveKeepsTheSearchToReturnTo(): void
    {
        $this->editResult = RecordWriteResult::failure('Invalid IPv4 address.');
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => 'nope', 'search_return' => ['query' => 'www']]);

        $this->makeController()->run();

        $this->assertSame('edit_record.html', $this->renderedTemplate());
        $this->assertSame(['query' => 'www'], $this->renderedParams()['search_return']);
        $this->assertSame('nope', $this->renderedParams()['record']['content'], 'the form keeps what was typed');
    }

    public function testAChangeRequestFromTheSearchResultsReturnsToTheSearch(): void
    {
        $this->editLevel = 'none';
        $this->changeRequestLevel = 'all';
        $this->post([
            'rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9',
            'search_return' => ['query' => 'www'],
        ]);

        $halt = $this->haltOf($this->makeController(['approval' => ['enabled' => true]]));

        $this->assertSame('/search?query=www', $halt->target);
        $this->assertCount(1, $this->messagesFor('search'));
    }

    public function testAPostedRowOtherThanTheRecordInTheUrlIsRefused(): void
    {
        $this->post(['rid' => (string)(self::RECORD_ID + 1), 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9', 'ttl' => '300']);

        $halt = $this->haltOf($this->makeController());

        $this->assertSame(RequestHalted::KIND_ERROR, $halt->kind);
        $this->assertSame('Invalid record ID.', $halt->target);
        $this->assertNull($this->editedRecord, 'nothing is written');
    }

    public function testTheSavedRowIsNormalisedBeforeItReachesTheRecordManager(): void
    {
        $this->post([
            'rid' => (string)self::RECORD_ID,
            'name' => 'wWw',
            'type' => 'A',
            'content' => '192.0.2.9',
            'ttl' => '300',
        ]);

        $this->haltOf($this->makeController());

        // toPunycode() also lowercases, so the submitted casing is not kept
        $this->assertSame('www.example.com', $this->editedRecord['name'], 'the zone suffix is restored');
        $this->assertSame(0, $this->editedRecord['disabled'], 'an absent checkbox means enabled');
    }

    public function testAnIdnRecordNameIsConvertedToPunycode(): void
    {
        $this->zoneName = 'exämple.com';
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'wüw.exämple.com', 'type' => 'A', 'content' => '192.0.2.9']);

        $this->haltOf($this->makeController());

        $this->assertStringStartsWith('xn--', $this->editedRecord['name']);
    }

    public function testTheDisabledCheckboxBecomesAFlag(): void
    {
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9', 'disabled' => 'on']);

        $this->haltOf($this->makeController());

        $this->assertSame(1, $this->editedRecord['disabled']);
    }

    public function testARefusedWriteKeepsTheUserOnTheFormWithoutARedirect(): void
    {
        $this->editResult = RecordWriteResult::failure('Invalid IPv4 address.');
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => 'nope']);

        $controller = $this->makeController();
        $controller->run();

        $this->assertSame('edit_record.html', $this->output->rendered[0][0]);
        $this->assertSame([['error', 'Invalid IPv4 address.']], $this->messagesFor('system'));
    }

    public function testARefusedSaveKeepsTheTypedFieldsAndTheStoredIdentity(): void
    {
        $this->editResult = RecordWriteResult::failure('Invalid IPv4 address.');
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'mail', 'type' => 'MX', 'content' => 'nope', 'ttl' => '120', 'prio' => '7', 'disabled' => 'on', 'update_ptr' => 'on', 'request_comment' => 'move the mail host']);

        $this->makeController()->run();

        $params = $this->renderedParams();
        $this->assertSame('move the mail host', $params['request_comment'], 'the typed reason is kept');
        $this->assertTrue($params['update_ptr'], 'the PTR tick is kept');
        $record = $params['record'];
        $this->assertSame(1, $record['disabled'], 'the Disabled tick is kept too');
        $this->assertSame('mail', $record['name']);
        $this->assertSame('MX', $record['type']);
        $this->assertSame('nope', $record['content']);
        $this->assertSame('120', $record['ttl']);
        $this->assertSame('7', $record['prio']);
        $this->assertSame(self::RECORD_ID, $record['id']);
        $this->assertSame(self::RECORD_ID, $this->renderedParams()['record_id']);
    }

    public function testARefusedSaveKeepsTheStoredTypeWhenThePostedOneIsNotOffered(): void
    {
        $this->editResult = RecordWriteResult::failure('Invalid.');
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'BOGUS', 'content' => 'nope']);

        $this->makeController()->run();

        $this->assertSame('A', $this->renderedParams()['record']['type']);
    }

    public function testADuplicateRefusalMarksTheNameAndContentOfTheStoredRow(): void
    {
        $this->editResult = RecordWriteResult::failure('A record with this hostname, type, and content already exists.', Refusal::CONFLICT, RecordField::DUPLICATE);
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9']);

        $this->makeController()->run();

        $this->assertSame('name-content-duplicate', $this->renderedParams()['field_error']);
        $this->assertSame('192.0.2.9', $this->renderedParams()['record']['content'], 'the form keeps what was typed');
        $this->assertSame([['error', 'A record with this hostname, type, and content already exists.']], $this->messagesFor('system'));
    }

    public function testAFormThatWasNotRefusedMarksNoField(): void
    {
        $this->makeController()->run();

        $params = $this->renderedParams();
        $this->assertSame('', $params['field_error']);
        $this->assertSame('', $params['request_comment']);
        $this->assertFalse($params['update_ptr']);
    }

    public function testAMissingRowStopsTheSaveWithAMessageAndStillRendersTheForm(): void
    {
        $this->storedRecord = null;
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9']);

        // The form stops on the missing row with its own error page
        $halt = $this->haltOf($this->makeController());

        $this->assertSame('Record not found.', $halt->target);
        // No flash message is left behind to pop up later on an unrelated page
        $this->assertSame([], $this->messagesFor('edit'));
        $this->assertSame([], $this->messagesFor('edit_record'));
    }

    public function testAMissingZoneNameStopsTheSaveAndTheForm(): void
    {
        // saveRecord() reports "Zone not found." and returns false; the form it
        // falls through to must stop on the same null instead of rendering
        $this->zoneName = null;
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9']);

        $controller = $this->makeController();
        $halt = $this->haltOf($controller);

        $this->assertSame(RequestHalted::KIND_ERROR, $halt->kind);
        $this->assertSame('Zone not found.', $halt->target);
        // No flash message is left behind to pop up later on an unrelated page
        $this->assertSame([], $this->messagesFor('edit'));
        $this->assertSame([], $this->messagesFor('edit_record'));
    }

    // -------------------------------------------------------------- SOA serial

    public function testEditingAnSoaBumpsTheSerial(): void
    {
        $this->storedRecord = [
            'id' => self::RECORD_ID,
            'name' => 'example.com',
            'type' => 'SOA',
            'content' => 'ns1.example.com hostmaster.example.com 2026010101 10800 3600 604800 3600',
            'ttl' => 3600,
            'prio' => 0,
        ];
        $this->soa->expects($this->once())->method('updateSOASerial')->with(self::ZONE_ID);
        $this->post([
            'rid' => (string)self::RECORD_ID,
            'name' => 'example.com',
            'type' => 'SOA',
            'content' => 'ns1.example.com hostmaster.example.com [SERIAL] 10800 3600 604800 3600',
            'ttl' => '3600',
        ]);

        $this->haltOf($this->makeController());

        $this->assertStringContainsString(
            '2026010101',
            $this->editedRecord['content'],
            'the [SERIAL] placeholder is expanded from the stored value'
        );
    }

    public function testALowercaseStoredSoaIsSavedAsSoaWithItsSerialHandling(): void
    {
        $this->storedRecord = [
            'id' => self::RECORD_ID,
            'name' => 'example.com',
            'type' => 'soa',
            'content' => 'ns1.example.com hostmaster.example.com 2026010101 10800 3600 604800 3600',
            'ttl' => 3600,
            'prio' => 0,
        ];
        $this->soa->expects($this->once())->method('updateSOASerial')->with(self::ZONE_ID);
        $this->post([
            'rid' => (string)self::RECORD_ID,
            'name' => 'example.com',
            'type' => 'soa',
            'content' => 'ns1.example.com hostmaster.example.com [SERIAL] 10800 3600 604800 3600',
            'ttl' => '3600',
        ]);

        $this->haltOf($this->makeController());

        $this->assertSame('SOA', $this->editedRecord['type']);
        $this->assertStringContainsString('2026010101', $this->editedRecord['content']);
    }

    public function testAnUnchangedSoaSaveIsNotBumpedWhenTheInstallOptedOut(): void
    {
        $content = 'ns1.example.com hostmaster.example.com 2026010101 10800 3600 604800 3600';
        $this->storedRecord = ['id' => self::RECORD_ID, 'name' => 'example.com', 'type' => 'SOA', 'content' => $content, 'ttl' => 3600, 'prio' => 0];
        $this->soa->expects($this->never())->method('updateSOASerial');
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'example.com', 'type' => 'SOA', 'content' => $content, 'ttl' => '3600', 'prio' => '0']);

        $this->haltOf($this->makeController(['dns' => ['bump_serial_on_unchanged_save' => false]]));
    }

    public function testAChangedSoaSaveIsStillBumpedWhenTheInstallOptedOut(): void
    {
        $content = 'ns1.example.com hostmaster.example.com 2026010101 10800 3600 604800 3600';
        $this->storedRecord = ['id' => self::RECORD_ID, 'name' => 'example.com', 'type' => 'SOA', 'content' => $content, 'ttl' => 3600, 'prio' => 0];
        $this->soa->expects($this->once())->method('updateSOASerial')->with(self::ZONE_ID);
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'example.com', 'type' => 'SOA', 'content' => str_replace('10800', '7200', $content), 'ttl' => '3600', 'prio' => '0']);

        $this->haltOf($this->makeController(['dns' => ['bump_serial_on_unchanged_save' => false]]));
    }

    public function testTheEditIsAuditedWithTheRowBeforeAndAfter(): void
    {
        $this->audit->expects($this->once())->method('logRecordEdit')
            ->with(
                self::ZONE_ID,
                $this->callback(static fn(array $before): bool => $before['content'] === '192.0.2.1'),
                $this->callback(static fn(array $after): bool => $after['content'] === '192.0.2.9' && $after['name'] === 'www.example.com')
            );
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9']);

        $this->haltOf($this->makeController());
    }

    public function testARefusedWriteIsNeitherAuditedNorSynced(): void
    {
        $this->editResult = RecordWriteResult::failure('Invalid IPv4 address.');
        $this->audit->expects($this->never())->method('logRecordEdit');
        $this->reverseCreator->expects($this->never())->method('updateReverseRecord');
        $this->comments->expects($this->never())->method('updateCommentForRecord');
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => 'nope', 'update_ptr' => '1', 'comment' => 'x']);

        $this->makeController(['interface' => ['show_record_comments' => true]])->run();
    }

    public function testANonSoaEditNeverBumpsTheSerialItself(): void
    {
        $this->soa->expects($this->never())->method('updateSOASerial');
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9']);

        $this->haltOf($this->makeController());
    }

    // ------------------------------------------------------------ PTR syncing

    public function testThePtrIsLeftAloneUnlessTheBoxIsTicked(): void
    {
        $this->reverseCreator->expects($this->never())->method('updateReverseRecord');
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9']);

        $this->haltOf($this->makeController());
    }

    public function testTickingUpdatePtrOnANonAddressRecordDoesNothing(): void
    {
        $this->storedRecord = [
            'id' => self::RECORD_ID,
            'name' => 'www.example.com',
            'type' => 'TXT',
            'content' => 'hello',
            'ttl' => 3600,
            'prio' => 0,
        ];
        $this->reverseCreator->expects($this->never())->method('updateReverseRecord');
        $this->post([
            'rid' => (string)self::RECORD_ID,
            'name' => 'www',
            'type' => 'TXT',
            'content' => 'bye',
            'update_ptr' => '1',
        ]);

        $this->haltOf($this->makeController());
    }

    public function testAFailedPtrUpdateDowngradesTheOutcomeToAWarning(): void
    {
        $this->reverseResult = ['success' => false, 'message' => 'no reverse zone'];
        $this->post([
            'rid' => (string)self::RECORD_ID,
            'name' => 'www',
            'type' => 'A',
            'content' => '192.0.2.9',
            'update_ptr' => '1',
        ]);

        $halt = $this->haltOf($this->makeController());

        $this->assertSame('/zones/12/edit', $halt->target, 'the record itself was still saved');
        $this->assertSame([
            ['warning', 'The record was updated, but the PTR record could not be updated: no reverse zone'],
            ['success', 'The record has been updated successfully.'],
        ], $this->messagesFor('edit'));
    }

    public function testTickingUpdatePtrHandsTheOldAndTheSavedValuesToTheReverseCreator(): void
    {
        $this->reverseCreator->expects($this->once())->method('updateReverseRecord')
            ->with('A', '192.0.2.1', 'www.example.com', 'A', '192.0.2.9', 'www.example.com', self::ZONE_ID, 300, 0)
            ->willReturn(['success' => true, 'message' => 'PTR record updated']);
        $this->post([
            'rid' => (string)self::RECORD_ID,
            'name' => 'www',
            'type' => 'A',
            'content' => '192.0.2.9',
            'ttl' => '300',
            'update_ptr' => '1',
        ]);

        $halt = $this->haltOf($this->makeController());

        $this->assertSame('/zones/12/edit', $halt->target);
        $this->assertSame([['success', 'The record has been updated successfully.']], $this->messagesFor('edit'));
    }

    public function testATypeChangeAwayFromAnAddressStillSyncsThePtr(): void
    {
        $this->reverseCreator->expects($this->once())->method('updateReverseRecord')
            ->with('A', '192.0.2.1', 'www.example.com', 'TXT');
        $this->post([
            'rid' => (string)self::RECORD_ID,
            'name' => 'www',
            'type' => 'TXT',
            'content' => 'hello',
            'update_ptr' => '1',
        ]);

        $this->haltOf($this->makeController());
    }

    // ------------------------------------------------------------- comments

    public function testWithCommentsHiddenARenameMigratesTheExistingComment(): void
    {
        $this->storedRecord = [
            'id' => self::RECORD_ID,
            'name' => 'old.example.com',
            'type' => 'A',
            'content' => '192.0.2.1',
            'ttl' => 3600,
            'prio' => 0,
        ];
        $this->comments->expects($this->once())->method('findComment')
            ->with(self::ZONE_ID, 'old.example.com', 'A')
            ->willReturn(null);
        $this->comments->expects($this->never())->method('updateCommentForRecord');

        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'new', 'type' => 'A', 'content' => '192.0.2.1']);

        $this->haltOf($this->makeController());
    }

    public function testWithCommentsHiddenAFoundCommentFollowsTheRecordToItsNewName(): void
    {
        $this->storedRecord = [
            'id' => self::RECORD_ID,
            'name' => 'old.example.com',
            'type' => 'A',
            'content' => '192.0.2.1',
            'ttl' => 3600,
            'prio' => 0,
        ];
        $this->comments->method('findComment')->willReturnCallback(
            static fn(int $zoneId, string $name): ?RecordComment => $name === 'old.example.com'
                ? RecordComment::create($zoneId, $name, 'A', 'keep me', 'someone')
                : null
        );
        $this->records->method('readRecordsByName')->willReturn([]);
        $this->comments->expects($this->once())->method('updateComment')
            ->with(self::ZONE_ID, 'old.example.com', 'A', 'new.example.com', 'A', 'keep me', self::USERNAME);

        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'new', 'type' => 'A', 'content' => '192.0.2.1']);

        $this->haltOf($this->makeController());
    }

    public function testWithCommentsHiddenAnUnrenamedEditLeavesCommentsAlone(): void
    {
        $this->comments->expects($this->never())->method('findComment');
        $this->comments->expects($this->never())->method('updateComment');
        $this->comments->expects($this->never())->method('updateCommentForRecord');

        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9']);

        $this->haltOf($this->makeController());
    }

    public function testWithCommentsVisibleARenameWritesTheCommentUnderTheNewName(): void
    {
        $this->storedRecord = [
            'id' => self::RECORD_ID,
            'name' => 'old.example.com',
            'type' => 'A',
            'content' => '192.0.2.1',
            'ttl' => 3600,
            'prio' => 0,
        ];
        $this->comments->expects($this->once())->method('updateCommentForRecord')
            ->with(self::ZONE_ID, 'new.example.com', 'A', 'a note', self::RECORD_ID, self::USERNAME);
        $this->comments->expects($this->never())->method('updateComment');
        $this->commentSync->expects($this->never())->method('updateRelatedRecordComments');

        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'new', 'type' => 'A', 'content' => '192.0.2.1', 'comment' => 'a note']);

        $this->haltOf($this->makeController(['interface' => ['show_record_comments' => true]]));

        $this->assertSame(['content' => 'a note', 'account' => self::USERNAME], $this->editedComment, 'the write itself carries the RRset comment');
    }

    public function testWithCommentsVisibleRelatedRecordsAreSyncedWhenTheInstallAsksForIt(): void
    {
        $this->commentSync->expects($this->once())->method('updateRelatedRecordComments')
            ->with(
                $this->domains,
                $this->callback(static fn(array $row): bool => $row['name'] === 'www.example.com' && $row['content'] === '192.0.2.9'),
                'a note',
                self::USERNAME,
                self::USER_ID
            );

        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9', 'comment' => 'a note']);

        $this->haltOf($this->makeController([
            'interface' => ['show_record_comments' => true],
            'misc' => ['record_comments_sync' => true],
        ]));
    }

    public function testWithCommentsHiddenTheWriteCarriesNoRrsetComment(): void
    {
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9', 'comment' => 'ignored']);

        $this->haltOf($this->makeController());

        $this->assertNull($this->editedComment);
    }

    public function testWithCommentsVisibleTheCommentIsWrittenPerRecord(): void
    {
        $this->comments->expects($this->once())->method('updateCommentForRecord')
            ->with(self::ZONE_ID, 'www.example.com', 'A', 'a note', self::RECORD_ID, self::USERNAME);
        $this->post([
            'rid' => (string)self::RECORD_ID,
            'name' => 'www',
            'type' => 'A',
            'content' => '192.0.2.1',
            'comment' => 'a note',
        ]);

        $this->haltOf($this->makeController(['interface' => ['show_record_comments' => true]]));
    }

    public function testTheFormShowsTheLegacyRrsetCommentWhenNoPerRecordOneExists(): void
    {
        $this->comments->method('findCommentByRecordId')->willReturn(null);
        $this->comments->expects($this->once())->method('findComment')
            ->with(self::ZONE_ID, 'www.example.com', 'A')
            ->willReturn(null);

        $controller = $this->makeController();
        $controller->run();

        $this->assertSame('', $this->renderedParams()['comment']);
    }

    private function storePtrIn(string $zoneName, string $name): void
    {
        $this->zoneName = $zoneName;
        $this->storedRecord = ['id' => self::RECORD_ID, 'name' => $name, 'type' => 'PTR', 'content' => 'host.example.com', 'ttl' => 3600, 'prio' => 0];
    }

    public function testAnAddressTypedAsTheNameIsSavedAsItsNibbleName(): void
    {
        $this->storePtrIn('8.b.d.0.1.0.0.2.ip6.arpa', '2.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa');
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => '2001:db8::1', 'type' => 'PTR', 'content' => 'host.example.com', 'ttl' => '300']);

        $halt = $this->haltOf($this->makeController());

        $this->assertSame('/zones/12/edit', $halt->target);
        $this->assertSame('1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa', $this->editedRecord['name']);
    }

    public function testAnAddressOutsideTheZoneIsRefusedAndTheFormKeepsWhatWasTyped(): void
    {
        $this->storePtrIn('2.0.192.in-addr.arpa', '5.2.0.192.in-addr.arpa');
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => '198.51.100.5', 'type' => 'PTR', 'content' => 'host.example.com', 'ttl' => '300']);

        $controller = $this->makeController();
        $controller->run();

        $this->assertNull($this->editedRecord, 'nothing is written');
        $this->assertSame([['error', 'The address 198.51.100.5 is outside the zone 2.0.192.in-addr.arpa.']], $this->messagesFor('system'));
        $params = $this->renderedParams();
        $this->assertSame('198.51.100.5', $params['record']['name']);
        $this->assertSame('192.0.2.5', $params['record_address']);
    }

    public function testTheFormShowsNoAddressForAForwardRecord(): void
    {
        $controller = $this->makeController();
        $controller->run();

        $this->assertNull($this->renderedParams()['record_address']);
    }

    // --------------------------------------------------------- request mode

    public function testInRequestModeThePostFilesAChangeRequest(): void
    {
        $this->editLevel = 'none';
        $this->changeRequestLevel = 'all';
        $this->changeRequests->expects($this->once())->method('fileRecordEdits')
            ->willReturnCallback(fn(): ZoneChangeRequestResult => $this->fileResult);
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9']);

        $halt = $this->haltOf($this->makeController(['approval' => ['enabled' => true]]));

        $this->assertSame('/zones/12/edit', $halt->target);
        $this->assertNotSame([], $this->messagesFor('edit'));
    }

    public function testInRequestModeThePostedRowIsHandedToTheEditorAsOneSubmission(): void
    {
        $this->editLevel = 'none';
        $this->changeRequestLevel = 'all';
        $submission = null;
        $this->changeRequests->expects($this->once())->method('fileRecordEdits')
            ->willReturnCallback(function (ZoneEditSubmission $s, ?string $comment) use (&$submission): ZoneChangeRequestResult {
                $submission = [$s, $comment];
                return $this->fileResult;
            });
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'wWw', 'type' => 'A', 'content' => '192.0.2.9', 'ttl' => '300', 'prio' => '', 'comment' => 'note', 'disabled' => 'on', 'request_comment' => ' why ']);

        $this->haltOf($this->makeController(['approval' => ['enabled' => true]]));

        $this->assertSame('why', $submission[1]);
        $this->assertSame(self::ZONE_ID, $submission[0]->zoneId);
        $this->assertSame('example.com', $submission[0]->zoneName);
        $this->assertFalse($submission[0]->truncated);
        $this->assertNull($submission[0]->serial);
        $this->assertFalse($submission[0]->changedRowsOnly);
        $this->assertNull($submission[0]->zoneComment);
        $row = $submission[0]->rows[0];
        $this->assertSame((string)self::RECORD_ID, $row->rid);
        $this->assertSame('www', $row->name, 'toPunycode lowercases; the zone suffix is restored by the editor');
        $this->assertSame('A', $row->type);
        $this->assertSame('192.0.2.9', $row->content);
        $this->assertSame(300, $row->ttl);
        $this->assertSame(0, $row->prio);
        $this->assertSame('note', $row->comment);
        $this->assertTrue($row->disabled);
    }

    /** @param array<string, mixed> $config */
    private function saveSoaDirectly(string $content, mixed $serial, array $config = []): void
    {
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'example.com', 'type' => 'SOA', 'content' => $content, 'ttl' => '3600', 'prio' => '0', 'serial' => $serial]);
        $this->haltOf($this->makeController($config));
    }

    #[TestWith(['2027010101', '2027010101', '2027010109'], 'an unedited serial follows the zone')]
    #[TestWith(['2027010150', '2027010101', '2027010150'], 'a typed serial is kept')]
    #[TestWith(['[SERIAL]', '2027010101', '2027010109'], 'a placeholder still expands')]
    #[TestWith(['2027010101', '', '2027010101'], 'a form without a serial is saved as posted')]
    #[TestWith(['2027010101', ['2027010101'], '2027010101'], 'a malformed serial is ignored')]
    public function testADirectSoaSaveFromAnOutdatedForm(string $typed, mixed $rendered, string $written): void
    {
        $this->storeSoa('2027010109');
        $this->soa->expects($this->once())->method('updateSOASerial')->with(self::ZONE_ID);

        $this->saveSoaDirectly($this->soaContent('ns2', $typed), $rendered);

        $this->assertSame($this->soaContent('ns2', $written), $this->editedRecord['content']);
    }

    public function testAnUntouchedOutdatedSoaIsNotBumpedWhenTheInstallOptedOut(): void
    {
        $this->storeSoa('2027010109');
        $this->soa->expects($this->never())->method('updateSOASerial');

        $this->saveSoaDirectly($this->soaContent('ns1', '2027010101'), '2027010101', ['dns' => ['bump_serial_on_unchanged_save' => false]]);

        $this->assertSame($this->storedRecord['content'], $this->editedRecord['content']);
    }

    public function testASerialIsNotTakenFromAStoredRowOfAnotherType(): void
    {
        $this->storedRecord = ['id' => self::RECORD_ID, 'name' => 'example.com', 'type' => 'TXT', 'content' => '"one two three"', 'ttl' => 3600, 'prio' => 0];

        $this->saveSoaDirectly($this->soaContent('ns1', '2027010101'), '2027010101');

        $this->assertSame($this->soaContent('ns1', '2027010101'), $this->editedRecord['content']);
    }

    public function testADirectSoaFormCarriesItsSerial(): void
    {
        $this->storeSoa('2027010101');

        $this->makeController()->run();

        $this->assertSame('2027010101', $this->renderedParams()['rendered_serial']);
    }

    public function testARefusedDirectSoaSaveKeepsTheSerialTheFormWasOpenedWith(): void
    {
        $this->storeSoa('2027010109');
        $this->editResult = RecordWriteResult::failure('refused');
        $content = $this->soaContent('ns2', '2027010101');
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'example.com', 'type' => 'SOA', 'content' => $content, 'ttl' => '3600', 'prio' => '0', 'serial' => '2027010101']);

        $this->makeController()->run();

        $this->assertSame($content, $this->renderedParams()['record']['content']);
        $this->assertSame('2027010101', $this->renderedParams()['rendered_serial']);
    }

    public function testADirectFormOfAnotherRecordCarriesNoSerial(): void
    {
        $this->makeController()->run();

        $this->assertNull($this->renderedParams()['rendered_serial']);
    }

    private function storeSoa(string $serial): void
    {
        $this->storedRecord = ['id' => self::RECORD_ID, 'name' => 'example.com', 'type' => 'SOA', 'content' => $this->soaContent('ns1', $serial), 'ttl' => 3600, 'prio' => 0];
    }

    private function soaContent(string $primary, string $serial): string
    {
        return "$primary.example.com. hostmaster.example.com. $serial 10800 3600 604800 3600";
    }

    public function testInRequestModeAnSoaFormCarriesItsSerial(): void
    {
        $this->editLevel = 'none';
        $this->changeRequestLevel = 'all';
        $this->storeSoa('2027010101');

        $this->makeController(['approval' => ['enabled' => true]])->run();

        $this->assertSame('2027010101', $this->renderedParams()['rendered_serial']);
    }

    public function testInRequestModeAnotherRecordsFormCarriesNoSerial(): void
    {
        $this->editLevel = 'none';
        $this->changeRequestLevel = 'all';

        $this->makeController(['approval' => ['enabled' => true]])->run();

        $this->assertNull($this->renderedParams()['rendered_serial']);
    }

    #[TestWith(['2027010101', '2027010101'])]
    #[TestWith(['', null])]
    #[TestWith(['1 or 2', null])]
    #[TestWith([['2027010101'], null])]
    public function testInRequestModeTheSerialOfTheFormIsFiled(mixed $posted, ?string $filed): void
    {
        $this->editLevel = 'none';
        $this->changeRequestLevel = 'all';
        $this->storeSoa('2027010109');
        $submission = null;
        $this->changeRequests->expects($this->once())->method('fileRecordEdits')
            ->willReturnCallback(function (ZoneEditSubmission $s) use (&$submission): ZoneChangeRequestResult {
                $submission = $s;
                return $this->fileResult;
            });
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'example.com', 'type' => 'SOA', 'content' => $this->soaContent('ns2', '2027010101'), 'ttl' => '3600', 'prio' => '0', 'serial' => $posted]);

        $this->haltOf($this->makeController(['approval' => ['enabled' => true]]));

        $this->assertSame($filed, $submission->serial);
    }

    public function testARefusedSoaRequestKeepsTheSerialTheFormWasOpenedWith(): void
    {
        $this->editLevel = 'none';
        $this->changeRequestLevel = 'all';
        $this->storeSoa('2027010109');
        $this->fileResult = ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_VALIDATION, 'refused', Refusal::INVALID_INPUT, ['content is invalid']);
        $content = $this->soaContent('ns2', '2027010101');
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'example.com', 'type' => 'SOA', 'content' => $content, 'ttl' => '3600', 'prio' => '0', 'serial' => '2027010101']);

        $this->makeController(['approval' => ['enabled' => true]])->run();

        $this->assertSame($content, $this->renderedParams()['record']['content']);
        $this->assertSame('2027010101', $this->renderedParams()['rendered_serial']);
    }

    public function testInRequestModeAnAddressNameIsFiledAsItsNibbleName(): void
    {
        $this->editLevel = 'none';
        $this->changeRequestLevel = 'all';
        $this->storePtrIn('8.b.d.0.1.0.0.2.ip6.arpa', '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa');
        $submission = null;
        $this->changeRequests->method('fileRecordEdits')
            ->willReturnCallback(function (ZoneEditSubmission $s) use (&$submission): ZoneChangeRequestResult {
                $submission = $s;
                return $this->fileResult;
            });
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => '2001:db8::2', 'type' => 'PTR', 'content' => 'host.example.com', 'ttl' => '300']);

        $this->haltOf($this->makeController(['approval' => ['enabled' => true]]));

        $this->assertSame('2.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa', $submission->rows[0]->name);
    }

    public function testInRequestModeAnAddressOutsideTheZoneIsNotFiled(): void
    {
        $this->editLevel = 'none';
        $this->changeRequestLevel = 'all';
        $this->storePtrIn('8.b.d.0.1.0.0.2.ip6.arpa', '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa');
        $this->changeRequests->expects($this->never())->method('fileRecordEdits');
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => '2001:db9::1', 'type' => 'PTR', 'content' => 'host.example.com', 'ttl' => '300']);

        $controller = $this->makeController(['approval' => ['enabled' => true]]);
        $controller->run();

        $this->assertSame([['error', 'The address 2001:db9::1 is outside the zone 8.b.d.0.1.0.0.2.ip6.arpa.']], $this->messagesFor('system'));
        $this->assertSame('edit_record.html', $this->output->rendered[0][0]);
    }

    public function testARefusedFilingKeepsTheFormAndReportsEveryRowError(): void
    {
        $this->editLevel = 'none';
        $this->changeRequestLevel = 'all';
        $this->fileResult = ZoneChangeRequestResult::failure(
            ZoneChangeRequestResult::CODE_VALIDATION,
            'refused',
            Refusal::INVALID_INPUT,
            ['content is invalid']
        );
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => 'nope']);

        $controller = $this->makeController(['approval' => ['enabled' => true]]);
        $controller->run();

        $this->assertSame([['error', 'content is invalid']], $this->messagesFor('system'));
        $this->assertSame([['error', 'refused']], $this->messagesFor('edit_record'));
    }

    public function testFilingNothingIsReportedAsInformationNotAnError(): void
    {
        $this->editLevel = 'none';
        $this->changeRequestLevel = 'all';
        $this->fileResult = ZoneChangeRequestResult::failure(
            ZoneChangeRequestResult::CODE_NO_CHANGES,
            'nothing changed'
        );
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.1']);

        $controller = $this->makeController(['approval' => ['enabled' => true]]);
        $controller->run();

        $this->assertSame(
            [['info', 'Nothing differs from the zone, so no request was filed.']],
            $this->messagesFor('edit_record')
        );
    }

    public function testAUserWhoMayEditDirectlyNeverEntersRequestMode(): void
    {
        $this->changeRequestLevel = 'all';
        $this->changeRequests->expects($this->never())->method('fileRecordEdits');
        $this->post(['rid' => (string)self::RECORD_ID, 'name' => 'www', 'type' => 'A', 'content' => '192.0.2.9']);

        $this->haltOf($this->makeController(['approval' => ['enabled' => true]]));
    }
}
