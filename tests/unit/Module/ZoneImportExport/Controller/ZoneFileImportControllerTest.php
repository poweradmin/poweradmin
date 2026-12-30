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

namespace Poweradmin\Tests\Unit\Module\ZoneImportExport\Controller;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Poweradmin\Application\Service\Backend\DnssecProviderFactory;
use Poweradmin\Domain\Port\ActorInterface;
use Poweradmin\Infrastructure\Session\ArraySession;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Application\Service\Record\RecordManagerService;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Port\DnssecProviderInterface;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Repository\UserGroupRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Domain\Service\Zone\ZoneCreateOwnershipResolver;
use Poweradmin\Domain\Service\Zone\ZoneManagementService;
use Poweradmin\Domain\Service\Zone\ZoneOwnershipResolution;
use Poweradmin\Module\ZoneImportExport\Controller\ZoneFileImportController;
use Poweradmin\Application\Controller\RequestHalted;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;

/**
 * Characterizes the zone file import page: the target zone on GET, what an
 * upload previews and stashes in the session, and how the confirm step reads
 * that stash back before writing records.
 */
#[CoversClass(ZoneFileImportController::class)]
class ZoneFileImportControllerTest extends SeamControllerTestCase
{
    private const SESSION_KEY = 'zone_import_data';
    private const ZONE_ID = 7;

    private const ZONE_FILE = "\$ORIGIN example.com.\n\$TTL 3600\n@ IN SOA ns1.example.com. hostmaster.example.com. 1 7200 3600 1209600 3600\nwww IN A 192.0.2.1\nmail IN MX 10 mail.example.com.\n";

    private const SIGNED_ZONE_FILE = <<<'ZONE'
        $ORIGIN example.com.
        $TTL 3600
        @ IN SOA ns1.example.com. hostmaster.example.com. 1 7200 3600 1209600 3600
        @ IN DNSKEY 257 3 13 mdsswUyr3DPW132mOi8V9xESWE8jTo0dxCjjnopKl+GqJxpVXckHAeF+KkxLbxILfDLUT0rAK9iUzy1L53eKGQ==
        @ IN RRSIG DNSKEY 13 2 3600 20261101000000 20261011000000 12345 example.com. c2lnbmF0dXJl
        @ IN NSEC www.example.com. A NS SOA RRSIG NSEC DNSKEY
        @ IN NSEC3PARAM 1 0 0 -
        abc.example.com. IN NSEC3 1 0 0 - 2VPTU5TIMAMQTTGL4LUU9KG21E0AOR3S A RRSIG
        @ IN CDS 12345 13 2 3AA5AB37EFCE57F737FC1627013FEFC5CB7CD9C2D2E1F2F1A2B3C4D5E6F70809
        @ IN CDNSKEY 257 3 13 mdsswUyr3DPW132mOi8V9xESWE8jTo0dxCjjnopKl+GqJxpVXckHAeF+KkxLbxILfDLUT0rAK9iUzy1L53eKGQ==
        www IN A 192.0.2.1
        sub IN DS 54321 13 2 3AA5AB37EFCE57F737FC1627013FEFC5CB7CD9C2D2E1F2F1A2B3C4D5E6F70809
        ZONE;

    private string $editLevel = 'own';
    private ?string $zoneName = 'example.com';
    private bool $domainExists = false;
    private string $zoneType = 'MASTER';
    private bool $commentsEnabled = false;
    private int $maxRecords = 5000;

    /** @var list<array<int, mixed>> */
    private array $writes = [];

    /** @var list<array<int, mixed>> */
    private array $auditLogs = [];

    /** @var list<array<int, mixed>> */
    private array $finalizes = [];

    private bool $writesFail = false;

    /** @var array<string, list<array<string, mixed>>> Stored RRsets by "name|type" */
    private array $storedRrsets = [];

    /** Content the backend refuses to write although the dry run passed it */
    private ?string $writeRefusedContent = null;

    /** Record id whose delete fails */
    private ?int $undeletableId = null;

    /** Content the dry run of a replace refuses */
    private ?string $refusedContent = null;

    /** @var list<array<int, mixed>> */
    private array $dryRuns = [];

    /** @var list<int|string> */
    private array $deletes = [];

    /** @var list<array<int, mixed>> Rows written straight to the backend */
    private array $restores = [];

    private array $filesBackup = [];
    private ?string $uploadPath = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filesBackup = $_FILES;
        $_FILES = [];

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('hasPermission')->willReturn(true);
        $permissions->method('getEditPermissionLevel')->willReturnCallback(fn(): string => $this->editLevel);
        $permissions->method('getEditPermissionLevelForZone')->willReturnCallback(fn(): string => $this->editLevel);

        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainNameById')->willReturnCallback(fn(): ?string => $this->zoneName);
        $domains->method('domainExists')->willReturnCallback(fn(): bool => $this->domainExists);
        $domains->method('getDomainIdByName')->willReturn(self::ZONE_ID);
        $domains->method('getDomainType')->willReturnCallback(fn(): string => $this->zoneType);

        $records = $this->createMock(RecordManagerService::class);
        $records->method('createRecord')->willReturnCallback(function (...$args): RecordWriteResult {
            $this->writes[] = $args;
            return $this->writesFail || $args[3] === $this->writeRefusedContent
                ? RecordWriteResult::failure('refused')
                : RecordWriteResult::ok(count($this->writes));
        });

        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->method('finalizeZone')->willReturnCallback(function (...$args): void {
            $this->finalizes[] = $args;
        });
        $recordManager->method('addRecordGetId')->willReturnCallback(function (...$args): RecordWriteResult {
            $this->dryRuns[] = $args;
            return $args[3] === $this->refusedContent ? RecordWriteResult::failure('refused') : RecordWriteResult::ok();
        });
        $recordManager->method('deleteRecord')->willReturnCallback(function (int|string $id): RecordWriteResult {
            $this->deletes[] = $id;
            return $id === $this->undeletableId ? RecordWriteResult::failure('refused') : RecordWriteResult::ok();
        });

        $recordRepository = $this->createMock(RecordRepositoryInterface::class);
        // Only rows this import wrote exist; the stored RRsets are replaced, never matched
        $recordRepository->method('recordExists')->willReturnCallback(
            fn(int $zoneId, string $name, string $type, string $content, ?int $prio = null): bool => array_filter(
                $this->writes,
                fn(array $args): bool => [$args[1], $args[2], $args[3]] === [$name, $type, $content] && ($prio === null || (int)$args[5] === $prio)
            ) !== []
        );
        $recordRepository->method('getRRSetRecords')->willReturnCallback(
            // Both backends look names up case-insensitively
            fn(int $zoneId, string $name, string $type): array => $this->storedRrsets[strtolower($name) . '|' . $type] ?? []
        );

        $audit = $this->createMock(AuditService::class);
        $audit->method('logZoneImport')->willReturnCallback(function (...$args): void {
            $this->auditLogs[] = $args;
        });

        $groups = $this->createMock(UserGroupRepositoryInterface::class);
        $groups->method('findAll')->willReturn([['id' => 1, 'name' => 'ops']]);
        $groups->method('findByUserId')->willReturn([['id' => 1, 'name' => 'ops']]);

        $this->factory->method('permissionService')->willReturn($permissions);
        $this->factory->method('domainRepository')->willReturn($domains);
        $this->factory->method('recordManagerService')->willReturn($records);
        $this->factory->method('recordManager')->willReturn($recordManager);
        $this->factory->method('recordRepository')->willReturn($recordRepository);
        $this->factory->method('auditService')->willReturn($audit);
        $this->factory->method('userGroupRepository')->willReturn($groups);

        $backend = $this->createMock(DnsBackendProviderInterface::class);
        $backend->method('createRecordAtomic')->willReturnCallback(function (...$args): int {
            $this->restores[] = $args;
            return 100 + count($this->restores);
        });
        $this->factory->method('dnsBackendProvider')->willReturn($backend);
    }

    protected function tearDown(): void
    {
        $_FILES = $this->filesBackup;
        if ($this->uploadPath !== null && file_exists($this->uploadPath)) {
            unlink($this->uploadPath);
        }

        parent::tearDown();
    }

    private function makeController(): ZoneFileImportController
    {
        $request = $this->requestData();

        return new ZoneFileImportController($request, true, $this->environment($this->configure([
            'modules' => ['zone_import_export.max_file_size' => 1048576, 'zone_import_export.auto_ttl_value' => 300, 'zone_import_export.max_records' => $this->maxRecords],
            'interface' => ['show_record_comments' => $this->commentsEnabled],
        ])));
    }

    private function upload(string $content): void
    {
        $this->uploadPath = tempnam(sys_get_temp_dir(), 'zone');
        file_put_contents($this->uploadPath, $content);
        $_FILES['zone_file'] = [
            'name' => 'example.com.zone',
            'tmp_name' => $this->uploadPath,
            'error' => UPLOAD_ERR_OK,
            'size' => strlen($content),
        ];
    }

    private function haltOf(callable $action): RequestHalted
    {
        try {
            $action();
        } catch (RequestHalted $halt) {
            return $halt;
        }

        $this->fail('Expected the request to end early.');
    }

    public function testGetWithZoneIdPreselectsAnEditableTargetZone(): void
    {
        $this->query(['zone_id' => (string)self::ZONE_ID]);

        $controller = $this->makeController();
        $controller->run();

        $params = $this->renderedParams();
        $this->assertSame('@zone_import_export/import.html', $this->output->rendered[0][0]);
        $this->assertSame(self::ZONE_ID, $params['target_zone_id']);
        $this->assertSame('example.com', $params['target_zone_name']);
        $this->assertSame(1048576, $params['max_file_size']);
        $this->assertSame('1 MB', $params['max_file_size_human']);
    }

    public function testGetWithZoneIdTheUserCannotEditFallsBackToNoTarget(): void
    {
        $this->editLevel = 'none';
        $this->query(['zone_id' => (string)self::ZONE_ID]);

        $controller = $this->makeController();
        $controller->run();

        $params = $this->renderedParams();
        $this->assertSame(0, $params['target_zone_id']);
        $this->assertSame('', $params['target_zone_name']);
    }

    public function testGetWithoutZoneIdRendersNoTarget(): void
    {
        $controller = $this->makeController();
        $controller->run();

        $params = $this->renderedParams();
        $this->assertSame(0, $params['target_zone_id']);
        $this->assertSame('', $params['target_zone_name']);
        $this->assertArrayNotHasKey('preview', $params);
    }

    public function testUploadWithMoreRecordsThanTheCapIsRefusedAndNothingIsStashed(): void
    {
        $this->maxRecords = 1;
        $this->post(['import_mode' => 'new']);
        $this->upload(self::ZONE_FILE);

        $controller = $this->makeController();
        $halt = $this->haltOf(fn() => $controller->run());

        $this->assertStringContainsString('maximum allowed per import of 1', $halt->getMessage());
        $this->assertNull($this->session->get(self::SESSION_KEY));
    }

    public function testUploadWithAnOverlongOriginIsRefusedAndNothingIsStashed(): void
    {
        $this->post(['import_mode' => 'new']);
        $this->upload('$ORIGIN ' . str_repeat('a.', 126) . "aa.\n@ IN A 192.0.2.1\n");

        $controller = $this->makeController();
        $halt = $this->haltOf(fn() => $controller->run());

        $this->assertStringContainsString('This is an invalid zone name.', $halt->getMessage());
        $this->assertNull($this->session->get(self::SESSION_KEY));
    }

    public function testExecuteWithMoreRecordsThanTheCapWritesNothing(): void
    {
        $this->post(['import_mode' => 'new']);
        $this->upload(self::ZONE_FILE);
        $this->makeController()->run();
        $this->assertNotNull($this->session->get(self::SESSION_KEY));

        $this->maxRecords = 1;
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'add_all']);
        $_FILES = [];
        $controller = $this->makeController();
        $halt = $this->haltOf(fn() => $controller->execute());

        $this->assertStringContainsString('maximum allowed per import of 1', $halt->getMessage());
        $this->assertSame([], $this->writes);
        $this->assertSame([], $this->auditLogs);
    }

    public function testUploadAsNewZonePreviewsRecordsAndStashesThemInTheSession(): void
    {
        $this->post(['import_mode' => 'new']);
        $this->upload(self::ZONE_FILE);

        $controller = $this->makeController();
        $controller->run();

        $params = $this->renderedParams();
        $this->assertTrue($params['preview']);
        $this->assertSame('new', $params['import_mode']);
        $this->assertSame(0, $params['existing_zone_id']);
        $this->assertSame('example.com', $params['origin']);
        $this->assertSame('example.com.zone', $params['filename']);
        $this->assertSame(2, $params['record_count']);
        $this->assertSame(['www.example.com', 'mail.example.com'], array_column($params['records'], 'name'));
        $this->assertSame(['A', 'MX'], array_column($params['records'], 'type'));
        $this->assertTrue($params['user_owner_allowed']);
        $this->assertTrue($params['group_owner_allowed']);
        $this->assertSame([['id' => 1, 'name' => 'ops']], $params['available_groups']);

        $stash = $this->session->get(self::SESSION_KEY);
        $this->assertSame(['origin', 'records', 'warnings', 'filename', 'dnssec_skipped', 'presigned_zone_id'], array_keys($stash));
        $this->assertSame(0, $stash['dnssec_skipped']);
        $this->assertSame(0, $stash['presigned_zone_id']);
        $this->assertSame('example.com', $stash['origin']);
        $this->assertSame('example.com.zone', $stash['filename']);
        $this->assertSame([], $stash['warnings']);
        $this->assertIsString($stash['records']);
        $this->assertSame($params['records'], json_decode($stash['records'], true));
    }

    public function testUploadSkipsTheDnssecRecordsPowerDnsGeneratesAndKeepsDs(): void
    {
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload(self::SIGNED_ZONE_FILE);

        $controller = $this->makeController();
        $controller->run();

        $params = $this->renderedParams();
        $this->assertSame(['www.example.com', 'sub.example.com'], array_column($params['records'], 'name'));
        $this->assertSame(['A', 'DS'], array_column($params['records'], 'type'));
        $this->assertSame(2, $params['record_count']);
        $notice = sprintf(_('DNSSEC records skipped: %d. PowerDNS creates RRSIG, NSEC, NSEC3, NSEC3PARAM, DNSKEY, CDS and CDNSKEY records itself when it signs the zone.'), 7);
        $this->assertSame([$notice], $params['warnings']);

        $stash = $this->session->get(self::SESSION_KEY);
        $this->assertSame(['A', 'DS'], array_column(json_decode($stash['records'], true), 'type'));
        $this->assertSame(7, $stash['dnssec_skipped']);

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'add_all']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertSame(['A', 'DS'], array_column($this->writes, 2));
        $this->assertSame([['info', $notice]], $this->messagesFor('system'));
    }

    public function testUploadIntoAPresignedZoneKeepsTheDnssecRecordsAndChecksOnce(): void
    {
        $dnssec = $this->createMock(DnssecProviderInterface::class);
        $dnssec->expects($this->once())->method('isZonePresigned')->with('example.com')->willReturn(true);
        $this->factory->method('dnssecProvider')->willReturn($dnssec);
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload(self::SIGNED_ZONE_FILE);

        $this->makeController()->run();

        $params = $this->renderedParams();
        $this->assertSame(['DNSKEY', 'RRSIG', 'NSEC', 'NSEC3PARAM', 'NSEC3', 'CDS', 'CDNSKEY', 'A', 'DS'], array_column($params['records'], 'type'));
        $this->assertSame([], $params['warnings']);
        $stash = $this->session->get(self::SESSION_KEY);
        $this->assertSame(0, $stash['dnssec_skipped']);
        $this->assertSame(self::ZONE_ID, $stash['presigned_zone_id']);

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'add_all']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertCount(9, $this->writes);
        $this->assertSame([], $this->messagesFor('system'));
    }

    public function testSqlBackendWithoutTheApiKeepsTheDnssecRecordsOfAPresignedZone(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT)');
        $db->exec('CREATE TABLE domainmetadata (id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER, kind TEXT, content TEXT)');
        $db->exec("INSERT INTO domains (id, name) VALUES (" . self::ZONE_ID . ", 'example.com')");
        $db->exec("INSERT INTO domainmetadata (domain_id, kind, content) VALUES (" . self::ZONE_ID . ", 'PRESIGNED', '1')");
        $config = $this->configure(['dns' => ['backend' => 'sql'], 'pdns_api' => ['url' => '', 'key' => '']]);
        $this->factory->method('dnssecProvider')->willReturn(DnssecProviderFactory::create($db, $config, $this->createMock(ActorInterface::class), new ArraySession()));
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload(self::SIGNED_ZONE_FILE);

        $this->makeController()->run();

        $this->assertCount(9, $this->renderedParams()['records']);
        $this->assertSame(self::ZONE_ID, $this->session->get(self::SESSION_KEY)['presigned_zone_id']);

        $db->exec("DELETE FROM domainmetadata");
        $this->makeController()->run();

        $this->assertSame(['A', 'DS'], array_column($this->renderedParams()['records'], 'type'));
    }

    public function testConfirmIntoAnotherZoneDropsTheDnssecRecordsKeptForAPresignedOne(): void
    {
        $dnssec = $this->createMock(DnssecProviderInterface::class);
        $dnssec->expects($this->once())->method('isZonePresigned')->willReturn(true);
        $this->factory->method('dnssecProvider')->willReturn($dnssec);
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload(self::SIGNED_ZONE_FILE);
        $this->makeController()->run();

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)(self::ZONE_ID + 1), 'conflict_strategy' => 'add_all']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertSame(['A', 'DS'], array_column($this->writes, 2));
        $notice = sprintf(_('DNSSEC records skipped: %d. PowerDNS creates RRSIG, NSEC, NSEC3, NSEC3PARAM, DNSKEY, CDS and CDNSKEY records itself when it signs the zone.'), 7);
        $this->assertSame([['info', $notice]], $this->messagesFor('system'));
    }

    public function testUploadSkipsTheDnssecRecordsWhenThePresignedStateCannotBeRead(): void
    {
        $dnssec = $this->createMock(DnssecProviderInterface::class);
        $dnssec->method('isZonePresigned')->willThrowException(new \RuntimeException('API down'));
        $this->factory->method('dnssecProvider')->willReturn($dnssec);
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload(self::SIGNED_ZONE_FILE);

        $this->makeController()->run();

        $this->assertSame(['A', 'DS'], array_column($this->renderedParams()['records'], 'type'));
        $this->assertSame(0, $this->session->get(self::SESSION_KEY)['presigned_zone_id']);
    }

    public function testUploadAsNewZoneNeverAsksWhetherAZoneIsPresigned(): void
    {
        $dnssec = $this->createMock(DnssecProviderInterface::class);
        $dnssec->expects($this->never())->method('isZonePresigned');
        $this->factory->method('dnssecProvider')->willReturn($dnssec);
        $this->post(['import_mode' => 'new']);
        $this->upload(self::SIGNED_ZONE_FILE);

        $this->makeController()->run();

        $this->assertSame(['A', 'DS'], array_column($this->renderedParams()['records'], 'type'));
    }

    public function testUploadWithNothingImportableAfterFilteringIsRefused(): void
    {
        $this->post(['import_mode' => 'new']);
        $this->upload(
            "\$ORIGIN example.com.\n\$TTL 3600\n"
            . "@ IN SOA ns1.example.com. hostmaster.example.com. 1 7200 3600 1209600 3600\n"
            . "@ IN DNSKEY 257 3 13 mdsswUyr3DPW132mOi8V9xESWE8jTo0dxCjjnopKl+GqJxpVXckHAeF+KkxLbxILfDLUT0rAK9iUzy1L53eKGQ==\n"
            . "@ IN RRSIG DNSKEY 13 2 3600 20261101000000 20261011000000 12345 example.com. c2lnbmF0dXJl\n"
        );

        $controller = $this->makeController();
        $halt = $this->haltOf(fn() => $controller->run());

        $this->assertSame(RequestHalted::KIND_ERROR, $halt->kind);
        $notice = sprintf(_('DNSSEC records skipped: %d. PowerDNS creates RRSIG, NSEC, NSEC3, NSEC3PARAM, DNSKEY, CDS and CDNSKEY records itself when it signs the zone.'), 2);
        $this->assertSame(_('No valid records found in the uploaded file.') . ' ' . $notice, $halt->target);
        $this->assertFalse($this->session->has(self::SESSION_KEY));
    }

    public function testUploadOfOnlyAnSoaIsRefused(): void
    {
        $this->post(['import_mode' => 'new']);
        $this->upload("\$ORIGIN example.com.\n@ 3600 IN SOA ns1.example.com. hostmaster.example.com. 1 7200 3600 1209600 3600\n");

        $controller = $this->makeController();
        $halt = $this->haltOf(fn() => $controller->run());

        $this->assertSame(_('No valid records found in the uploaded file.'), $halt->target);
    }

    public function testUploadAsNewZoneSwitchesToExistingWhenTheOriginAlreadyExists(): void
    {
        $this->domainExists = true;
        $this->post(['import_mode' => 'new']);
        $this->upload(self::ZONE_FILE);

        $controller = $this->makeController();
        $controller->run();

        $params = $this->renderedParams();
        $this->assertSame('existing', $params['import_mode']);
        $this->assertSame(self::ZONE_ID, $params['existing_zone_id']);
        $this->assertSame('example.com', $params['existing_zone_name']);
        $this->assertArrayNotHasKey('available_groups', $params);
    }

    public function testUploadIntoExistingZonePreviewsAgainstThatZone(): void
    {
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload(self::ZONE_FILE);

        $controller = $this->makeController();
        $controller->run();

        $params = $this->renderedParams();
        $this->assertSame('existing', $params['import_mode']);
        $this->assertSame(self::ZONE_ID, $params['existing_zone_id']);
        $this->assertSame('example.com', $params['existing_zone_name']);
        $this->assertSame('example.com', $this->session->get(self::SESSION_KEY)['origin']);
    }

    public function testUploadIntoExistingZoneWithoutEditRightsIsRefused(): void
    {
        $this->editLevel = 'none';
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload(self::ZONE_FILE);

        $controller = $this->makeController();
        $halt = $this->haltOf(fn() => $controller->run());

        $this->assertSame(_('You do not have permission to modify this zone.'), $halt->target);
        $this->assertFalse($this->session->has(self::SESSION_KEY));
    }

    public function testUploadWithoutAFileIsRefused(): void
    {
        $this->post(['import_mode' => 'new']);

        $controller = $this->makeController();
        $halt = $this->haltOf(fn() => $controller->run());

        $this->assertSame(RequestHalted::KIND_ERROR, $halt->kind);
        $this->assertSame(_('Please select a valid zone file to upload.'), $halt->target);
    }

    public function testConfirmWithoutAStashReportsAnExpiredSession(): void
    {
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);

        $controller = $this->makeController();
        $halt = $this->haltOf(fn() => $controller->execute());

        $this->assertSame(_('Import session expired. Please upload the file again.'), $halt->target);
    }

    public function testConfirmWithACorruptStashIsRefused(): void
    {
        $this->session->set(self::SESSION_KEY, ['origin' => 'example.com', 'records' => 'not json', 'warnings' => [], 'filename' => 'x']);
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);

        $controller = $this->makeController();
        $halt = $this->haltOf(fn() => $controller->execute());

        $this->assertSame(_('Invalid import data. Please upload the file again.'), $halt->target);
    }

    public function testPreviewThenConfirmWritesTheStashedRecordsIntoTheExistingZone(): void
    {
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload(self::ZONE_FILE);
        $this->makeController()->run();
        $this->assertTrue($this->session->has(self::SESSION_KEY));

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'add_all']);
        $_FILES = [];
        $controller = $this->makeController();
        $controller->execute();

        $this->assertCount(2, $this->writes);
        $this->assertSame([self::ZONE_ID, 'www.example.com', 'A', '192.0.2.1', 3600, 0, '', self::USERNAME, 0, 'web', null, false, null], $this->writes[0]);
        $this->assertSame([self::ZONE_ID, 'mail.example.com', 'MX', 'mail.example.com', 3600, 10, '', self::USERNAME, 0, 'web', null, false, null], $this->writes[1]);
        $this->assertSame([[self::ZONE_ID, 'example.com', true]], $this->auditLogs);
        $this->assertSame([[self::ZONE_ID, true, true]], $this->finalizes, 'one serial bump and rectify for the whole import');

        $params = $this->renderedParams();
        $this->assertTrue($params['result']);
        $this->assertSame(2, $params['success_count']);
        $this->assertSame(0, $params['fail_count']);
        $this->assertSame(0, $params['skip_count']);
        $this->assertSame(self::ZONE_ID, $params['zone_id']);
        $this->assertSame('example.com', $params['zone_name']);
        $this->assertFalse($this->session->has(self::SESSION_KEY));
    }

    private const REPLACE_FILE = "\$ORIGIN example.com.\n\$TTL 3600\nwww IN A 192.0.2.1\nwww IN A 192.0.2.99\nmail IN MX 10 mail.example.com.\n";

    private function importWithReplace(): void
    {
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload(self::REPLACE_FILE);
        $this->makeController()->run();

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'replace']);
        $_FILES = [];
        $this->makeController()->execute();
    }

    public function testAReplaceKeepsTheStoredRrsetWhenOneOfItsNewRecordsIsRefused(): void
    {
        $this->storedRrsets['www.example.com|A'] = [['id' => 10, 'content' => '192.0.2.1'], ['id' => 11, 'content' => '192.0.2.2']];
        $this->refusedContent = '192.0.2.99';

        $this->importWithReplace();

        $this->assertSame([], $this->deletes, 'the stored www A records are kept');
        $this->assertSame(['mail.example.com'], array_column($this->writes, 1), 'only the RRset that passed is written');
        $this->assertSame(2, $this->renderedParams()['fail_count']);
        $this->assertSame(1, $this->renderedParams()['success_count']);
    }

    public function testAReplaceChecksTheNewRecordsWithTheStoredOnesAlreadyGone(): void
    {
        $this->storedRrsets['www.example.com|A'] = [['id' => 10, 'content' => '192.0.2.1'], ['id' => 11, 'content' => '192.0.2.2']];

        $this->importWithReplace();

        $wwwChecks = array_values(array_filter($this->dryRuns, fn(array $args): bool => $args[1] === 'www.example.com'));
        $this->assertCount(2, $wwwChecks);
        foreach ($wwwChecks as $args) {
            $this->assertTrue($args[9], 'a dry run');
            $this->assertSame(['10' => '192.0.2.1', '11' => '192.0.2.2'], $args[10]);
        }
        $this->assertSame([10, 11], $this->deletes);
        $this->assertSame(['www.example.com', 'www.example.com', 'mail.example.com'], array_column($this->writes, 1));
    }

    public function testAReplaceVacatesAStoredMxAtItsPriority(): void
    {
        // The duplicate check compares a vacated MX as "prio content"; plain content would read it as a copy
        $this->storedRrsets['example.com|MX'] = [['id' => 12, 'content' => 'mail.example.com', 'prio' => 10]];
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload("\$ORIGIN example.com.\n\$TTL 3600\n@ IN MX 10 mail.example.com.\n");
        $this->makeController()->run();

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'replace']);
        $_FILES = [];
        $this->makeController()->execute();

        $mxChecks = array_values(array_filter($this->dryRuns, fn(array $args): bool => $args[2] === 'MX'));
        $this->assertCount(1, $mxChecks);
        $this->assertSame(['12' => '10 mail.example.com'], $mxChecks[0][10]);
    }

    public function testARelativeNameFromAFileWithoutAnOriginReplacesTheStoredRrset(): void
    {
        $this->storedRrsets['www.example.com|A'] = [['id' => 10, 'content' => '192.0.2.1']];
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload("\$TTL 3600\nwww IN A 192.0.2.5\n");
        $this->makeController()->run();

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'replace']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertSame([10], $this->deletes, 'the stored www.example.com A RRset is the one replaced');
        $this->assertSame(['www.example.com'], array_column($this->writes, 1));
    }

    public function testSkipKeepsAnMxTargetTheFileListsAtTwoPriorities(): void
    {
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload("\$ORIGIN example.com.\n\$TTL 3600\n@ IN MX 10 mail.example.com.\n@ IN MX 20 mail.example.com.\n@ IN MX 20 mail.example.com.\n");
        $this->makeController()->run();

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'skip']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertSame([10, 20], array_map('intval', array_column($this->writes, 5)));
        $this->assertSame(1, $this->renderedParams()['skip_count']);
    }

    public function testAReplaceSkipsALineTheFileListsTwice(): void
    {
        $this->storedRrsets['www.example.com|A'] = [['id' => 10, 'content' => '192.0.2.1']];
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload("\$ORIGIN example.com.\n\$TTL 3600\nwww IN A 192.0.2.5\nwww IN A 192.0.2.5\n");
        $this->makeController()->run();

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'replace']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertSame([10], $this->deletes);
        $this->assertCount(1, $this->writes, 'the repeated line is not written again');
        $this->assertSame(1, $this->renderedParams()['skip_count']);
        $this->assertSame(0, $this->renderedParams()['fail_count']);
    }

    public function testAReplacePutsTheStoredRrsetBackWhenTheBackendRefusesANewRecord(): void
    {
        $this->storedRrsets['www.example.com|A'] = [
            ['id' => 10, 'name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 600, 'prio' => 0, 'disabled' => 0],
            ['id' => 11, 'name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.2', 'ttl' => 600, 'prio' => 0, 'disabled' => 1],
        ];
        $this->writeRefusedContent = '192.0.2.99';

        $this->importWithReplace();

        $this->assertSame(
            [['192.0.2.1', 600, 0], ['192.0.2.2', 600, 1]],
            array_map(fn(array $args): array => [$args[3], $args[4], $args[6]], $this->restores),
            'the stored rows are written back with their TTL and disabled flag'
        );
        $this->assertSame([], array_filter($this->dryRuns, fn(array $args): bool => empty($args[9])), 'not through the checks');
        $this->assertSame(1, $this->renderedParams()['success_count'], 'only the MX RRset counts');
        $this->assertSame(2, $this->renderedParams()['fail_count'], 'both www lines failed');
    }

    public function testARestoreLeavesAStoredRecordItCouldNotDeleteAlone(): void
    {
        $this->storedRrsets['www.example.com|A'] = [
            ['id' => 10, 'name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 600, 'prio' => 0, 'disabled' => 0],
            ['id' => 11, 'name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.2', 'ttl' => 600, 'prio' => 0, 'disabled' => 0],
        ];
        $this->undeletableId = 10;
        $this->writeRefusedContent = '192.0.2.99';

        $this->importWithReplace();

        $this->assertSame([10, 11, 11], $this->deletes, 'the restore deletes again only what the replace removed');
        $this->assertSame(['192.0.2.2'], array_column($this->restores, 3), 'and writes back only the record it deleted');
    }

    public function testAReplaceSkipsTheSameAddressWrittenAnotherWay(): void
    {
        $this->storedRrsets['www.example.com|AAAA'] = [['id' => 10, 'content' => '2001:db8::5']];
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload("\$ORIGIN example.com.\n\$TTL 3600\nwww IN AAAA 2001:db8::1\nwww IN AAAA 2001:DB8:0::1\n");
        $this->makeController()->run();

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'replace']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertCount(1, $this->writes);
        $this->assertSame([], $this->restores, 'a copy is no reason to put the stored RRset back');
        $this->assertSame(1, $this->renderedParams()['skip_count']);
    }

    public function testARecordStoredWithoutTheDotsIsWrittenInItsStoredFormSoTheDuplicateCheckSeesIt(): void
    {
        $this->storedRrsets['example.com|HTTPS'] = [['id' => 10, 'content' => '1 svc.example.com alpn=h2']];
        $this->storedRrsets['host.example.com|RP'] = [['id' => 11, 'content' => 'admin.example.com. .']];
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload("\$ORIGIN example.com.\n\$TTL 3600\n@ IN HTTPS 1 svc alpn=h2\n@ IN HTTPS 1 other alpn=h2\nhost IN RP admin .\n");
        $this->makeController()->run();

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'add_all']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertSame(['1 svc.example.com alpn=h2', '1 other.example.com. alpn=h2', 'admin.example.com. .'], array_column($this->writes, 3));
    }

    public function testAReplaceWritesTheFileFormOverARecordStoredWithoutTheDots(): void
    {
        $this->storedRrsets['host.example.com|RP'] = [['id' => 11, 'content' => 'admin.example.com info.example.com']];
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload("\$ORIGIN example.com.\n\$TTL 3600\nhost IN RP admin info\n");
        $this->makeController()->run();

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'replace']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertSame(['admin.example.com. info.example.com.'], array_column($this->writes, 3));
        $this->assertSame([11], $this->deletes);
    }

    public function testAReplaceDeletesTheStoredRecordsByTheirApiBackendIds(): void
    {
        $this->storedRrsets['www.example.com|A'] = [['id' => 'ZXhhbXBsZS5jb20', 'content' => '192.0.2.1'], ['id' => '12', 'content' => '192.0.2.2']];
        $this->refusedContent = null;

        $this->importWithReplace();

        $this->assertSame(['ZXhhbXBsZS5jb20', 12], $this->deletes);
    }

    public function testAnImportWhereEveryRecordFailsLeavesTheZoneUnfinalized(): void
    {
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload(self::ZONE_FILE);
        $this->makeController()->run();

        $this->writesFail = true;
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'add_all']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertCount(2, $this->writes);
        $this->assertSame([], $this->finalizes);
        $this->assertSame(2, $this->renderedParams()['fail_count']);
    }

    public function testAtInRecordDataFromAFileWithoutAnOriginBecomesTheZoneName(): void
    {
        $this->zoneName = 'example.org';
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload("\$TTL 3600\n@ IN MX 10 @\nwww IN CNAME @\n@ IN TXT \"@\"\n");
        $this->makeController()->run();

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'add_all']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertSame(
            [['example.org', 'MX', 'example.org'], ['www.example.org', 'CNAME', 'example.org'], ['example.org', 'TXT', '"@"']],
            array_map(fn(array $w): array => [$w[1], $w[2], $w[3]], $this->writes)
        );
        $this->assertSame(0, $this->renderedParams()['fail_count']);
    }

    public function testRelativeNamesFromAFileWithoutAnOriginAreQualifiedWithTheZoneName(): void
    {
        $this->zoneName = 'example.org';
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload("\$TTL 3600\n@ IN NS ns1\n IN NS ns2.example.net.\n IN MX 10 mail\nwww IN CNAME web\n_sip._tcp IN SRV 10 5 5060 sip\n");
        $this->makeController()->run();

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'add_all']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertSame(
            [
                ['example.org', 'NS', 'ns1.example.org'],
                ['example.org', 'NS', 'ns2.example.net'],
                ['example.org', 'MX', 'mail.example.org'],
                ['www.example.org', 'CNAME', 'web.example.org'],
                ['_sip._tcp.example.org', 'SRV', '5 5060 sip.example.org'],
            ],
            array_map(fn(array $w): array => [$w[1], $w[2], $w[3]], $this->writes)
        );
        $this->assertSame(5, $this->renderedParams()['success_count']);
        $this->assertSame(0, $this->renderedParams()['fail_count']);
    }

    public function testFullNamesWithoutTheTrailingDotAreNotQualifiedTwiceAndThePreviewShowsStoredNames(): void
    {
        $this->zoneName = 'example.org';
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload("\$TTL 3600
example.org IN MX 10 mail.example.org
www.example.org IN CNAME web
");
        $this->makeController()->run();

        $preview = $this->renderedParams()['records'];
        $this->assertSame([['example.org', 'mail.example.org'], ['www.example.org', 'web.example.org']], array_map(fn(array $r): array => [$r['name'], $r['content']], $preview));

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'add_all']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertSame(
            [['example.org', 'MX', 'mail.example.org'], ['www.example.org', 'CNAME', 'web.example.org']],
            array_map(fn(array $w): array => [$w[1], $w[2], $w[3]], $this->writes)
        );
        $this->assertSame(2, $this->renderedParams()['success_count']);
    }

    public function testThePreviewShowsTheApexForAnOwnerTheFileLeftAsAt(): void
    {
        $this->zoneName = 'example.org';
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload("\$TTL 3600\n@ IN MX 10 mail\n");
        $this->makeController()->run();

        $this->assertSame([['example.org', 'mail.example.org']], array_map(fn(array $r): array => [$r['name'], $r['content']], $this->renderedParams()['records']));
    }

    public function testANewZonePreviewWarnsWhenOnlyRecordContentWasLeftRelative(): void
    {
        $this->post(['import_mode' => 'new']);
        $this->upload("\$TTL 3600\n@ IN NS ns1\n");
        $this->makeController()->run();

        $this->assertContains('Names ending in @ are completed with the zone name when the zone is created.', $this->renderedParams()['warnings']);
    }

    public function testConfirmAsNewZoneCreatesTheZoneFromTheSubmittedNameTypeAndGroups(): void
    {
        $resolver = $this->createMock(ZoneCreateOwnershipResolver::class);
        $resolver->method('resolveOwnership')->willReturnCallback(
            fn(?int $owner, array $groupIds): ZoneOwnershipResolution => ZoneOwnershipResolution::success($owner, $groupIds)
        );
        $this->factory->method('zoneCreateOwnershipResolver')->willReturn($resolver);

        $creates = [];
        $zones = $this->createMock(ZoneManagementService::class);
        $zones->method('createZone')->willReturnCallback(function (...$args) use (&$creates): array {
            $creates[] = $args;
            return ['success' => true, 'zone_id' => 31, 'domain' => $args[0], 'type' => $args[1], 'dnssec' => null, 'shadowed' => null];
        });
        $this->factory->method('zoneManagementService')->willReturn($zones);

        $this->session->set(self::SESSION_KEY, [
            'origin' => 'example.com',
            'records' => json_encode([['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 3600, 'priority' => 0]]),
            'warnings' => [],
            'filename' => 'example.com.zone',
        ]);
        $this->post(['import_mode' => 'new', 'zone_name' => 'Example.com', 'zone_type' => 'native', 'groups' => ['1', '2'], 'no_user_owner' => '1']);

        $controller = $this->makeController();
        $controller->execute();

        // toPunycode() lowercases the submitted name before it reaches the create
        $this->assertSame([['example.com', 'NATIVE', null, '', 'none', false, [1, 2], self::USER_ID, null]], $creates);
        $this->assertSame([[31, 'example.com', false]], $this->auditLogs);
        $this->assertCount(1, $this->writes);
        $this->assertSame(31, $this->writes[0][0]);

        $params = $this->renderedParams();
        $this->assertSame(31, $params['zone_id']);
        $this->assertSame('example.com', $params['zone_name']);
        $this->assertSame(1, $params['success_count']);
        $this->assertFalse($this->session->has(self::SESSION_KEY));
    }

    public function testConfirmAsNewZoneWithAnUnknownTypeIsRefused(): void
    {
        $this->session->set(self::SESSION_KEY, ['origin' => 'example.com', 'records' => '[]', 'warnings' => [], 'filename' => 'x']);
        $this->post(['import_mode' => 'new', 'zone_type' => 'bogus']);

        $controller = $this->makeController();
        $halt = $this->haltOf(fn() => $controller->execute());

        $this->assertSame(_('Invalid zone type.'), $halt->target);
    }

    /** @return array<string, array{string, string}> */
    public static function missingTargetZones(): array
    {
        return [
            'no edit level for the id' => ['none', 'You do not have permission to modify this zone.'],
            'all level' => ['all', 'The selected zone does not exist.'],
        ];
    }

    #[DataProvider('missingTargetZones')]
    public function testConfirmIntoAMissingZoneOnlyTellsAUserWhoMayEditEveryZone(string $editLevel, string $expected): void
    {
        $this->editLevel = $editLevel;
        $this->zoneName = null;
        $this->session->set(self::SESSION_KEY, [
            'origin' => 'example.com',
            'records' => json_encode([['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 3600, 'priority' => 0]]),
            'warnings' => [],
            'filename' => 'example.com.zone',
        ]);
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => '404']);

        $controller = $this->makeController();
        $halt = $this->haltOf(fn() => $controller->execute());

        $this->assertSame(_($expected), $halt->target);
        $this->assertSame([], $this->writes);
    }

    public function testConfirmIntoAReadOnlyZoneIsRefusedAndKeepsTheStash(): void
    {
        $this->zoneType = 'SLAVE';
        $this->session->set(self::SESSION_KEY, [
            'origin' => 'example.com',
            'records' => json_encode([['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 3600, 'priority' => 0]]),
            'warnings' => [],
            'filename' => 'example.com.zone',
        ]);
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);

        $controller = $this->makeController();
        $halt = $this->haltOf(fn() => $controller->execute());

        $this->assertSame(_('You cannot import records into a read-only zone.'), $halt->target);
        $this->assertSame([], $this->writes);
        $this->assertTrue($this->session->has(self::SESSION_KEY));
    }

    private const COMMENTED_ZONE_FILE = "\$ORIGIN example.com.\n\$TTL 3600\n"
        . "; poweradmin-comment: apex SOA\n"
        . "@ IN SOA ns1.example.com. hostmaster.example.com. 1 7200 3600 1209600 3600\n"
        . "; ordinary comment\n"
        . "; poweradmin-comment: web server\n"
        . "; poweradmin-comment: second line\n"
        . "www IN A 192.0.2.1\n"
        . "mail IN MX 10 mail.example.com.\n";

    public function testPreviewCountsTheCommentsAndConfirmStoresThemWithTheirRecords(): void
    {
        $this->commentsEnabled = true;
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload(self::COMMENTED_ZONE_FILE);

        $this->makeController()->run();

        $params = $this->renderedParams();
        $this->assertSame(1, $params['comment_count']);
        $this->assertSame(["web server\nsecond line", ''], array_column($params['records'], 'comment'));
        $this->assertSame([], $params['warnings']);
        $this->assertSame(["web server\nsecond line", ''], array_column(json_decode($this->session->get(self::SESSION_KEY)['records'], true), 'comment'));

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'add_all']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertSame(["web server\nsecond line", ''], array_column($this->writes, 6));
    }

    public function testDisabledRecordCommentsAreDroppedAndTheUserIsTold(): void
    {
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload(self::COMMENTED_ZONE_FILE);

        $this->makeController()->run();

        $params = $this->renderedParams();
        $this->assertSame(0, $params['comment_count']);
        $this->assertSame([sprintf(_('Record comments skipped: %d. Record comments are disabled in the configuration.'), 1)], $params['warnings']);
        $this->assertSame(['', ''], array_column($params['records'], 'comment'));
        $this->assertSame(['', ''], array_column(json_decode($this->session->get(self::SESSION_KEY)['records'], true), 'comment'));
    }

    public function testConfirmIgnoresStashedCommentsOnceRecordCommentsAreDisabled(): void
    {
        $this->session->set(self::SESSION_KEY, [
            'origin' => 'example.com',
            'records' => json_encode([['name' => 'www.example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 3600, 'priority' => 0, 'comment' => 'web server']]),
            'warnings' => [],
            'filename' => 'example.com.zone',
        ]);
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'add_all']);

        $this->makeController()->execute();

        $this->assertSame([''], array_column($this->writes, 6));
    }

    public function testPreviewCountsTheDisabledRecordsAndConfirmCreatesThemDisabled(): void
    {
        $this->commentsEnabled = true;
        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID]);
        $this->upload("\$ORIGIN example.com.\n\$TTL 3600\n"
            . "; poweradmin-disabled: example.com. 3600 IN SOA ns1.example.com. hostmaster.example.com. 1 7200 3600 1209600 3600\n"
            . "www IN A 192.0.2.1\n"
            . "; poweradmin-comment: parked\n"
            . "; poweradmin-disabled: off.example.com. 300 IN A 192.0.2.2\n");

        $this->makeController()->run();

        $params = $this->renderedParams();
        $this->assertSame(2, $params['record_count']);
        $this->assertSame(1, $params['disabled_count']);
        $this->assertSame([false, true], array_column($params['records'], 'disabled'));
        $this->assertSame(['', 'parked'], array_column($params['records'], 'comment'));
        $this->assertSame([false, true], array_column(json_decode($this->session->get(self::SESSION_KEY)['records'], true), 'disabled'));

        $this->post(['import_mode' => 'existing', 'existing_zone_id' => (string)self::ZONE_ID, 'conflict_strategy' => 'add_all']);
        $_FILES = [];
        $this->makeController()->execute();

        $this->assertSame([self::ZONE_ID, 'www.example.com', 'A', '192.0.2.1', 3600, 0, '', self::USERNAME, 0, 'web', null, false, null], $this->writes[0]);
        $this->assertSame([self::ZONE_ID, 'off.example.com', 'A', '192.0.2.2', 300, 0, 'parked', self::USERNAME, 1, 'web', null, false, null], $this->writes[1]);
    }
}
