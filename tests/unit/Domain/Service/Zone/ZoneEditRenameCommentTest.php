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

namespace Poweradmin\Tests\Unit\Domain\Service\Zone;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\Record\RecordCommentService;
use Poweradmin\Application\Service\Record\RecordCommentSyncService;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Domain\Enum\ZoneSaveOutcome;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\Zone\RecordCommentCarrier;
use Poweradmin\Domain\Service\Zone\ZoneEditRow;
use Poweradmin\Domain\Service\Zone\ZoneEditService;
use Poweradmin\Domain\Service\Zone\ZoneEditSubmission;
use Poweradmin\Domain\ValueObject\RecordIdentifier;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use Poweradmin\Infrastructure\Repository\ApiRecordCommentRepository;
use Poweradmin\Infrastructure\Repository\ApiRecordRepository;
use Poweradmin\Infrastructure\Repository\DbRecordCommentRepository;
use Poweradmin\Infrastructure\Repository\SqlRecordRepository;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Session\ApiStatusService;
use Poweradmin\Infrastructure\Session\ArraySession;
use Psr\Log\NullLogger;
use TestHelpers\FakeConfiguration;

/**
 * With record comments hidden the zone editor submits none, so a renamed record has to take
 * its comment along without taking or replacing another record's.
 */
#[CoversClass(ZoneEditService::class)]
#[CoversClass(RecordCommentCarrier::class)]
class ZoneEditRenameCommentTest extends TestCase
{
    private const ZONE_ID = 5;
    private const ZONE = 'example.com';

    private PDO $db;
    private RecordCommentService $comments;
    /** @var array<string, array<string, mixed>> PowerDNS RRsets by "name type" */
    private array $rrsets = [];
    /** @var list<string> Names the record manager refuses to write */
    private array $refused = [];

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER, ordername TEXT, auth INTEGER)');
        $this->db->exec('CREATE TABLE comments (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, modified_at INTEGER, account TEXT, comment TEXT)');
        $this->db->exec('CREATE TABLE record_comment_links (record_id TEXT PRIMARY KEY, comment_id INTEGER UNIQUE)');
        $repository = new DbRecordCommentRepository($this->db, $this->config());
        $this->comments = new RecordCommentService($repository, $repository);
        $this->refused = [];
    }

    #[Test]
    public function aLoneRecordTakesItsCommentAlong(): void
    {
        $this->record(1, 'www', '192.0.2.1');
        $this->rrsetComment('www', 'web server');

        $this->assertSaved([$this->row(1, 'web', '192.0.2.1')]);

        $this->assertSame('web server', $this->commentOf(1));
        $this->assertNull($this->sharedComment('www'));
    }

    #[Test]
    public function aSiblingKeepsTheCommentAndTheRenamedRecordGetsACopy(): void
    {
        $this->record(1, 'www', '192.0.2.1');
        $this->record(2, 'www', '192.0.2.2');
        $this->rrsetComment('www', 'web server');

        $this->assertSaved([$this->row(1, 'web', '192.0.2.1')]);

        $this->assertSame('web server', $this->commentOf(1));
        $this->assertSame('web server', $this->sharedComment('www'));
    }

    #[Test]
    public function twoRowsRenamedFromOneNameBothKeepTheComment(): void
    {
        $this->record(1, 'www', '192.0.2.1');
        $this->record(2, 'www', '192.0.2.2');
        $this->rrsetComment('www', 'web server');

        $this->assertSaved([$this->row(1, 'web', '192.0.2.1'), $this->row(2, 'ftp', '192.0.2.2')]);

        $this->assertSame('web server', $this->commentOf(1));
        $this->assertSame('web server', $this->commentOf(2));
        $this->assertNull($this->sharedComment('www'));
    }

    #[Test]
    public function aRecordsOwnCommentIsNotReplaced(): void
    {
        $this->record(1, 'www', '192.0.2.1');
        $this->rrsetComment('www', 'shared');
        $this->comments->updateCommentForRecord(self::ZONE_ID, 'www.example.com', 'A', 'first host', 1);

        $this->assertSaved([$this->row(1, 'web', '192.0.2.1')]);

        $this->assertSame('first host', $this->commentOf(1));
    }

    #[Test]
    public function aSwapDoesNotHandTheCommentToTheRecordThatHadNone(): void
    {
        $this->record(1, 'www', '192.0.2.1');
        $this->record(2, 'web', '192.0.2.2');
        $this->rrsetComment('web', 'second');

        $this->assertSaved([$this->row(1, 'web', '192.0.2.1'), $this->row(2, 'www', '192.0.2.2')]);

        $this->assertSame('second', $this->commentOf(2));
        $this->assertNull($this->commentOf(1));
        $this->assertNull($this->sharedComment('web'));
    }

    #[Test]
    public function aSwapInTheOtherRowOrderDoesNotHandTheCommentOver(): void
    {
        $this->record(1, 'www', '192.0.2.1');
        $this->record(2, 'web', '192.0.2.2');
        $this->rrsetComment('web', 'second');

        $this->assertSaved([$this->row(2, 'www', '192.0.2.2'), $this->row(1, 'web', '192.0.2.1')]);

        $this->assertSame('second', $this->commentOf(2));
        $this->assertNull($this->commentOf(1));
        $this->assertNull($this->sharedComment('web'));
    }

    #[Test]
    public function aSwapOfTwoCommentedRecordsKeepsEachComment(): void
    {
        $this->record(1, 'www', '192.0.2.1');
        $this->record(2, 'web', '192.0.2.2');
        $this->rrsetComment('www', 'first');
        $this->rrsetComment('web', 'second');

        $this->assertSaved([$this->row(1, 'web', '192.0.2.1'), $this->row(2, 'www', '192.0.2.2')]);

        $this->assertSame('first', $this->commentOf(1));
        $this->assertSame('second', $this->commentOf(2));
        $this->assertNull($this->sharedComment('www'));
        $this->assertNull($this->sharedComment('web'));
    }

    #[Test]
    public function aRefusedSwapLeavesTheCommentsAsTheyWere(): void
    {
        $this->record(1, 'www', '192.0.2.1');
        $this->record(2, 'web', '192.0.2.2');
        $this->rrsetComment('www', 'first');
        $this->refused = ['www.example.com'];

        $result = $this->save([$this->row(1, 'web', '192.0.2.1'), $this->row(2, 'www', '192.0.2.2')]);

        $this->assertSame(ZoneSaveOutcome::WRITE_FAILED, $result);
        $this->assertSame('first', $this->sharedComment('www'));
        $this->assertNull($this->comments->findCommentByRecordId(1));
        $this->assertNull($this->commentOf(2));
    }

    #[Test]
    public function aReplayOfRowByRowWritesKeepsBothComments(): void
    {
        $this->record(1, 'www', '192.0.2.1');
        $this->record(2, 'web', '192.0.2.2');
        $this->rrsetComment('web', 'second');
        $service = $this->service(new SqlRecordRepository($this->db, $this->config()), $this->comments, $this->sqlManager());

        // As an approved change request does: one submission per row, outside save()
        $service->startSave();
        foreach ([$this->row(1, 'web', '192.0.2.1'), $this->row(2, 'www', '192.0.2.2')] as $row) {
            $submission = $this->submission([]);
            $change = $service->diffRow($submission, $row);
            $this->assertNotNull($change);
            $this->assertTrue($service->writeRow($submission, $change)->success);
        }

        $this->assertSame('second', $this->commentOf(2));
        $this->assertNull($this->commentOf(1));
    }

    #[Test]
    public function overTheApiARenamedRecordTakesItsCommentAlong(): void
    {
        $this->rrsets = ['www.example.com. A' => [
            'name' => 'www.example.com.',
            'type' => 'A',
            'ttl' => 3600,
            'records' => [['content' => '192.0.2.1', 'disabled' => false], ['content' => '192.0.2.2', 'disabled' => false]],
            'comments' => [['content' => 'web server', 'account' => 'bob', 'modified_at' => 1]],
        ]];
        $client = $this->apiClient();
        $zones = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $zones->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, zone_name TEXT, zone_type TEXT, zone_master TEXT)');
        $zones->exec("INSERT INTO zones VALUES (7, 5, 'example.com', 'NATIVE', '')");
        $backend = new ApiDnsBackendProvider($client, $zones, $this->config(), new ApiStatusService(new ArraySession()), new NullLogger());

        $manager = $this->manager(function (array $record) use ($backend): void {
            $this->assertTrue($backend->editRecord($record['rid'], $record['name'], $record['type'], $record['content'], $record['ttl'], $record['prio'], 0));
        });
        $service = $this->service(new ApiRecordRepository($backend), new RecordCommentService(new ApiRecordCommentRepository($client, $backend)), $manager);
        $id = fn(string $content): string => RecordIdentifier::encode(self::ZONE, 'www.example.com', 'A', $content, 0);

        $result = $service->save($this->submission([
            new ZoneEditRow($id('192.0.2.1'), 'web', 'A', '192.0.2.1', 3600, 0, false, null),
            new ZoneEditRow($id('192.0.2.2'), 'ftp', 'A', '192.0.2.2', 3600, 0, false, null),
        ]));

        $this->assertSame([], $result->errors);
        $this->assertSame('web server', $this->rrsets['web.example.com. A']['comments'][0]['content'] ?? null);
        $this->assertSame('web server', $this->rrsets['ftp.example.com. A']['comments'][0]['content'] ?? null);
    }

    private function apiClient(): PowerdnsApiClient
    {
        $client = $this->createMock(PowerdnsApiClient::class);
        $client->method('getZone')->willReturnCallback(fn(): array => ['rrsets' => array_values($this->rrsets)]);
        $client->method('getZoneRrset')->willReturnCallback(fn(string $zone, string $name, ?string $type = null): array => [
            'rrsets' => array_values(array_filter($this->rrsets, static fn(array $set): bool => strcasecmp($set['name'], $name) === 0 && ($type === null || $set['type'] === $type))),
        ]);
        $client->method('patchZoneRRsets')->willReturnCallback(function (string $zone, array $changes): bool {
            foreach ($changes as $change) {
                $key = strtolower($change['name']) . ' ' . $change['type'];
                if ($change['changetype'] === 'DELETE') {
                    unset($this->rrsets[$key]);
                    continue;
                }
                $this->rrsets[$key] = array_diff_key($change, ['changetype' => 1]) + ($this->rrsets[$key] ?? ['comments' => []]);
            }
            return true;
        });

        return $client;
    }

    private function record(int $id, string $label, string $content): void
    {
        $this->db->exec("INSERT INTO records (id, domain_id, name, type, content, ttl, prio, disabled) VALUES ($id, 5, '$label.example.com', 'A', '$content', 3600, 0, 0)");
    }

    private function rrsetComment(string $label, string $comment): void
    {
        $this->db->exec("INSERT INTO comments (domain_id, name, type, modified_at, comment) VALUES (5, '$label.example.com', 'A', 1, '$comment')");
    }

    /** The comment shown for a record: its own, else the one its RRset shares. */
    private function commentOf(int $id): ?string
    {
        $own = $this->comments->findCommentByRecordId($id);
        if ($own !== null) {
            return $own->getComment();
        }
        $name = (string)$this->db->query("SELECT name FROM records WHERE id = $id")->fetchColumn();

        return $this->comments->findComment(self::ZONE_ID, $name, 'A')?->getComment();
    }

    private function sharedComment(string $label): ?string
    {
        return $this->comments->findComment(self::ZONE_ID, $label . '.example.com', 'A')?->getComment();
    }

    private function row(int $id, string $label, string $content): ZoneEditRow
    {
        return new ZoneEditRow((string)$id, $label, 'A', $content, 3600, 0, false, null);
    }

    /** @param list<ZoneEditRow> $rows */
    private function submission(array $rows): ZoneEditSubmission
    {
        return new ZoneEditSubmission(self::ZONE_ID, self::ZONE, 7, 'alice', $rows, false, null, false, null);
    }

    /** @param list<ZoneEditRow> $rows */
    private function save(array $rows): ZoneSaveOutcome
    {
        return $this->service(new SqlRecordRepository($this->db, $this->config()), $this->comments, $this->sqlManager())->save($this->submission($rows))->outcome;
    }

    /** @param list<ZoneEditRow> $rows */
    private function assertSaved(array $rows): void
    {
        $this->assertSame(ZoneSaveOutcome::UPDATED, $this->save($rows));
    }

    private function sqlManager(): RecordManagerInterface
    {
        return $this->manager(function (array $record): void {
            $this->db->prepare('UPDATE records SET name = ? WHERE id = ?')->execute([strtolower($record['name']), $record['rid']]);
        });
    }

    /** @param callable(array<string, mixed>): void $write */
    private function manager(callable $write): RecordManagerInterface
    {
        $key = static fn(array $r): array => ['name' => strtolower((string)$r['name']), 'type' => (string)$r['type'], 'content' => (string)$r['content']];
        $manager = $this->createMock(RecordManagerInterface::class);
        $manager->method('previewEdit')->willReturnCallback(function (array $record) use ($key): RecordWriteResult {
            $stored = $this->db->query('SELECT name, type, content, prio FROM records WHERE id = ' . (int)$record['rid'])->fetch(PDO::FETCH_ASSOC);

            return RecordWriteResult::previewed($stored ?: null, $key($record));
        });
        $manager->method('editRecord')->willReturnCallback(function (array $record) use ($write, $key): RecordWriteResult {
            if (in_array($record['name'], $this->refused, true)) {
                return RecordWriteResult::failure('refused');
            }
            $write($record);

            return RecordWriteResult::saved($key($record));
        });

        return $manager;
    }

    private function service(RecordRepositoryInterface $records, RecordCommentService $comments, RecordManagerInterface $manager): ZoneEditService
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('getEditPermissionLevelForZone')->willReturn('all');
        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainType')->willReturn('MASTER');

        return new ZoneEditService(
            $this->config(),
            $permissions,
            $this->createMock(ZoneRepositoryInterface::class),
            $domains,
            $records,
            $manager,
            $this->createMock(SOARecordManagerInterface::class),
            $comments,
            $this->createMock(RecordCommentSyncService::class),
            $this->createMock(AuditService::class),
            false,
            false,
            new PdoTransaction($this->db)
        );
    }

    private function config(): FakeConfiguration
    {
        return new FakeConfiguration([
            'database' => ['type' => 'sqlite', 'pdns_db_name' => ''],
            'dns' => ['bump_serial_on_unchanged_save' => false],
        ]);
    }
}
