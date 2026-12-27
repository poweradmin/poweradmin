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

namespace Unit\Domain\Service\Dns;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Port\BackendCapabilitiesInterface;
use Poweradmin\Domain\Port\RecordChangeWriterInterface;
use Poweradmin\Domain\Port\RecordWriteBackendInterface;
use Poweradmin\Domain\Port\ZoneRectifierInterface;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\RecordCommentRepositoryInterface;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Repository\RepositoryFactoryInterface;
use Poweradmin\Domain\Repository\TemplateRecordLinkRepositoryInterface;
use Poweradmin\Domain\Service\Dns\DnsRecordValidationServiceInterface;
use Poweradmin\Domain\Service\Dns\RecordManager;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\Validation\Refusal;
use Poweradmin\Domain\Service\Validation\ValidationResult;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use Poweradmin\Infrastructure\Repository\DbRecordCommentRepository;
use TestHelpers\FakeConfiguration;
use TestHelpers\PermissionServiceTestCase;
use TestHelpers\StubActor;

/**
 * An RRset replace writes the whole set in one backend call, after the delete checks of the
 * stored records and the add checks of the new ones, so a refusal leaves the stored set as it was.
 */
#[CoversClass(RecordManager::class)]
class RecordManagerReplaceRRSetTest extends PermissionServiceTestCase
{
    private const CALLER_ID = 7;
    private const ZONE_ID = 10;

    /** @var list<array<string, mixed>> */
    private array $stored = [];
    /** @var list<string> */
    private array $calls = [];
    /** @var list<int|string>|null What the backend's replace answers */
    private ?array $backendIds = ['id-a', 'id-b'];
    private bool $apiBackend = true;
    /** @var list<string> */
    private array $permissions = [Permission::PERM_ZONE_CONTENT_EDIT_OTHERS];
    /** @var list<string> Content the validator refuses */
    private array $invalid = [];
    private ?DbRecordCommentRepository $realComments = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stored = [$this->row('5', '192.0.2.1'), $this->row('6', '192.0.2.2')];
        $this->calls = [];
    }

    #[Test]
    public function theWholeSetGoesInOneWriteAndIsLoggedAsDeletesAndCreates(): void
    {
        $outcome = $this->manager()->replaceRRSet(self::ZONE_ID, 'www.example.test', 'A', 300, $this->stored, self::input(['192.0.2.1', '192.0.2.9']));

        $this->assertTrue($outcome['write']->success);
        $this->assertSame(['id-a', 'id-b'], $outcome['ids']);
        $this->assertSame([
            'backend:www.example.test A 300 192.0.2.1/0/0,192.0.2.9/0/0',
            'logDelete:5', 'unlink:5', 'logDelete:6', 'unlink:6',
            'logCreate:id-a:192.0.2.1', 'logCreate:id-b:192.0.2.9',
        ], $this->calls);
    }

    #[Test]
    public function aStoredRecordTheUserMayNotDeleteStopsTheWrite(): void
    {
        $this->permissions = [];

        $outcome = $this->manager()->replaceRRSet(self::ZONE_ID, 'www.example.test', 'A', 300, $this->stored, self::input(['192.0.2.9']));

        $this->assertSame(Refusal::FORBIDDEN, $outcome['write']->refusal);
        $this->assertNull($outcome['content']);
        $this->assertSame([], $this->calls);
    }

    #[Test]
    public function aRefusedNewRecordStopsTheWriteAndNamesTheRecord(): void
    {
        $this->invalid = ['nope'];

        $outcome = $this->manager()->replaceRRSet(self::ZONE_ID, 'www.example.test', 'A', 300, $this->stored, self::input(['192.0.2.9', 'nope']));

        $this->assertSame(Refusal::INVALID_INPUT, $outcome['write']->refusal);
        $this->assertSame('nope', $outcome['content']);
        $this->assertSame([], $this->calls);
    }

    #[Test]
    public function aRecordTheStoredSetHoldsIsNotACopyOfItself(): void
    {
        $outcome = $this->manager()->replaceRRSet(self::ZONE_ID, 'www.example.test', 'A', 300, $this->stored, self::input(['192.0.2.2']));

        $this->assertTrue($outcome['write']->success);
    }

    #[Test]
    public function anMxSetSentAgainIsNotACopyOfItself(): void
    {
        $this->stored = [['type' => 'MX', 'prio' => 10] + $this->row('5', 'mail.example.test'), ['type' => 'MX', 'prio' => 20] + $this->row('6', 'mail.example.test')];
        $this->backendIds = ['id-a', 'id-b'];

        $outcome = $this->manager()->replaceRRSet(self::ZONE_ID, 'www.example.test', 'MX', 300, $this->stored, [
            ['content' => 'mail.example.test', 'priority' => 10, 'disabled' => 0],
            ['content' => 'mail.example.test', 'priority' => 20, 'disabled' => 0],
        ]);

        $this->assertTrue($outcome['write']->success, (string)$outcome['write']->message);
    }

    #[Test]
    public function aBackendRefusalLogsNothingAndKeepsTheTemplateLinks(): void
    {
        $this->backendIds = null;

        $outcome = $this->manager()->replaceRRSet(self::ZONE_ID, 'www.example.test', 'A', 300, $this->stored, self::input(['192.0.2.9']));

        $this->assertFalse($outcome['write']->success);
        $this->assertSame(Refusal::BACKEND_FAILURE, $outcome['write']->refusal);
        $this->assertSame('192.0.2.9', $outcome['content']);
        $this->assertSame(['backend:www.example.test A 300 192.0.2.9/0/0'], $this->calls);
    }

    #[Test]
    public function anSvcbTargetIsLoggedDottedAsTheApiBackendStoresIt(): void
    {
        $this->stored = [];
        $this->backendIds = ['id-a'];

        $this->manager()->replaceRRSet(self::ZONE_ID, 'www.example.test', 'SVCB', 300, [], self::input(['1 svc.example.test alpn=h2']));

        $this->assertContains('logCreate:id-a:1 svc.example.test. alpn=h2', $this->calls);
    }

    #[Test]
    public function sqlModeLogsAnSvcbTargetAsWritten(): void
    {
        $this->apiBackend = false;
        $this->stored = [];
        $this->backendIds = [11];

        $this->manager()->replaceRRSet(self::ZONE_ID, 'www.example.test', 'SVCB', 300, [], self::input(['1 svc.example.test alpn=h2']));

        $this->assertContains('logCreate:11:1 svc.example.test alpn=h2', $this->calls);
    }

    #[Test]
    public function theSqlBackendDropsTheRRsetCommentAsTheLastDeleteDid(): void
    {
        $this->apiBackend = false;
        $this->backendIds = [11];

        $this->manager()->replaceRRSet(self::ZONE_ID, 'www.example.test', 'A', 300, $this->stored, self::input(['192.0.2.9']));

        $this->assertContains('commentDelete:www.example.test A', $this->calls);
    }

    #[Test]
    public function theApiBackendLeavesTheCommentToItsOwnWrite(): void
    {
        $this->manager()->replaceRRSet(self::ZONE_ID, 'www.example.test', 'A', 300, $this->stored, self::input(['192.0.2.9']));

        $this->assertNotContains('commentDelete:www.example.test A', $this->calls);
    }

    #[Test]
    public function deletingTheLastRecordKeepsTheCommentOfOneRenamedAway(): void
    {
        $this->apiBackend = false;
        $this->stored = [$this->row('5', '192.0.2.1')];
        $comments = $this->commentsWithRenamedRecord();

        $this->assertTrue($this->manager()->deleteRecord('5')->success);

        $this->assertSame('renamed away', $comments->findByRecordId(9)?->getComment());
        $this->assertNull($comments->findByRecordId(5));
        $this->assertNull($comments->find(self::ZONE_ID, 'www.example.test', 'A'));
    }

    #[Test]
    public function replacingTheSetKeepsTheCommentOfARecordRenamedAway(): void
    {
        $this->apiBackend = false;
        $this->backendIds = [11];
        $this->stored = [$this->row('5', '192.0.2.1')];
        $comments = $this->commentsWithRenamedRecord();

        $this->manager()->replaceRRSet(self::ZONE_ID, 'www.example.test', 'A', 300, $this->stored, self::input(['192.0.2.9']));

        $this->assertSame('renamed away', $comments->findByRecordId(9)?->getComment());
        $this->assertNull($comments->findByRecordId(5));
        $this->assertNull($comments->find(self::ZONE_ID, 'www.example.test', 'A'));
    }

    /** Record 5 is at www with its own and a shared comment; record 9 was renamed away from there. */
    private function commentsWithRenamedRecord(): DbRecordCommentRepository
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE comments (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, modified_at INTEGER, account TEXT, comment TEXT)');
        $db->exec('CREATE TABLE record_comment_links (record_id TEXT PRIMARY KEY, comment_id INTEGER UNIQUE)');
        foreach ([1 => 'shared', 2 => 'own', 3 => 'renamed away'] as $id => $comment) {
            $db->exec("INSERT INTO comments (id, domain_id, name, type, modified_at, comment) VALUES ($id, 10, 'www.example.test', 'A', 1, '$comment')");
        }
        $db->exec("INSERT INTO record_comment_links (record_id, comment_id) VALUES ('5', 2), ('9', 3)");

        return $this->realComments = new DbRecordCommentRepository($db, new FakeConfiguration(['database' => ['type' => 'sqlite', 'pdns_db_name' => '']]));
    }

    /**
     * @param list<string> $contents
     * @return list<array{content: string, priority: int, disabled: int}>
     */
    private static function input(array $contents): array
    {
        return array_map(static fn(string $c): array => ['content' => $c, 'priority' => 0, 'disabled' => 0], $contents);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $id, string $content): array
    {
        return ['id' => $id, 'zid' => self::ZONE_ID, 'domain_id' => self::ZONE_ID, 'name' => 'www.example.test', 'type' => 'A', 'content' => $content, 'ttl' => 300, 'prio' => 0, 'disabled' => 0];
    }

    private function manager(): RecordManager
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $config = new FakeConfiguration([
            'database' => ['type' => 'sqlite', 'pdns_db_name' => ''],
            'dns' => ['ttl' => 3600, 'hostmaster' => 'hostmaster.example.test'],
        ]);

        $validation = $this->createMock(DnsRecordValidationServiceInterface::class);
        $validation->method('validateRecord')->willReturnCallback(
            fn(int|string $rid, int $zid, string $type, string $content, string $name, ?int $prio, ?int $ttl): ValidationResult => in_array($content, $this->invalid, true)
                ? ValidationResult::failure('Invalid IPv4 address')
                : ValidationResult::success(['content' => $content, 'name' => $name, 'ttl' => $ttl, 'prio' => $prio])
        );

        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $domainRepository->method('getDomainType')->willReturn('MASTER');
        $domainRepository->method('getDomainNameById')->willReturn('example.test');

        $recordRepository = $this->createMock(RecordRepositoryInterface::class);
        $recordRepository->method('getRRSetRecords')->willReturnCallback(fn(): array => $this->stored);
        $recordRepository->method('getRecordDetailsFromRecordId')->willReturnCallback(
            fn(int|string $rid): array => array_values(array_filter($this->stored, static fn(array $r): bool => $r['id'] === (string)$rid))[0] ?? []
        );
        $comments = $this->createMock(RecordCommentRepositoryInterface::class);
        $comments->method('deleteLegacyComment')->willReturnCallback(function (int $zoneId, string $name, string $type): bool {
            $this->calls[] = "commentDelete:$name $type";
            return true;
        });
        $repositoryFactory = $this->createMock(RepositoryFactoryInterface::class);
        $repositoryFactory->method('createRecordRepository')->willReturn($recordRepository);
        $repositoryFactory->method('createRecordCommentRepository')->willReturn($this->realComments ?? $comments);
        $repositoryFactory->method('createRecordLinkedCommentRepository')->willReturn($this->realComments);

        $backend = $this->createMockForIntersectionOfInterfaces([RecordWriteBackendInterface::class, BackendCapabilitiesInterface::class]);
        $this->assertInstanceOf(RecordWriteBackendInterface::class, $backend);
        $this->assertInstanceOf(BackendCapabilitiesInterface::class, $backend);
        $backend->method('isApiBackend')->willReturnCallback(fn(): bool => $this->apiBackend);
        $backend->method('supportsLocalWriteTransaction')->willReturnCallback(fn(): bool => !$this->apiBackend);
        $backend->method('replaceRRSet')->willReturnCallback(function (int $domainId, string $name, string $type, int $ttl, array $records): ?array {
            $this->calls[] = "backend:$name $type $ttl " . implode(',', array_map(static fn(array $r): string => $r['content'] . '/' . $r['prio'] . '/' . $r['disabled'], $records));
            return $this->backendIds;
        });

        $backend->method('deleteRecord')->willReturn(true);

        $changes = $this->createMock(RecordChangeWriterInterface::class);
        $changes->method('logRecordDelete')->willReturnCallback(function (array $before): void {
            $this->calls[] = 'logDelete:' . $before['id'];
        });
        $changes->method('logRecordCreate')->willReturnCallback(function (array $after): void {
            $this->calls[] = 'logCreate:' . $after['id'] . ':' . $after['content'];
        });

        $links = $this->createMock(TemplateRecordLinkRepositoryInterface::class);
        $links->method('unlinkRecord')->willReturnCallback(function (int|string $rid): void {
            $this->calls[] = "unlink:$rid";
        });

        return new RecordManager(
            new PdoTransaction($db),
            $config,
            $validation,
            $this->createMock(SOARecordManagerInterface::class),
            $domainRepository,
            $repositoryFactory,
            fn() => $this->createMock(ZoneRectifierInterface::class),
            $backend,
            $this->buildPermissionService(permissionsByUser: [self::CALLER_ID => $this->permissions]),
            $changes,
            $links,
            new StubActor(self::CALLER_ID)
        );
    }

    #[Test]
    public function aPreviewChecksBothSidesWithoutWritingOrLogging(): void
    {
        foreach ([true, false] as $apiBackend) {
            $this->apiBackend = $apiBackend;
            $input = self::input(['192.0.2.1', '192.0.2.9']);
            $outcome = $this->manager()->replaceRRSet(self::ZONE_ID, 'www.example.test', 'A', 300, $this->stored, $input, true);
            $this->assertTrue($outcome['write']->success);
            $this->assertSame([], $this->calls);
        }

        $this->permissions = [];
        $outcome = $this->manager()->replaceRRSet(self::ZONE_ID, 'www.example.test', 'A', 300, $this->stored, self::input(['192.0.2.9']), true);
        $this->assertSame(Refusal::FORBIDDEN, $outcome['write']->refusal);
        $this->assertSame([], $this->calls);
    }
}
