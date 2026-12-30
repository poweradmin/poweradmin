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

namespace Unit\Application\Service\Record;

use PDO;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\Record\RecordCommentService;
use Poweradmin\Application\Service\Record\RecordCommentSyncService;
use Poweradmin\Application\Service\Record\RecordEditRequest;
use Poweradmin\Application\Service\Record\RecordEditService;
use Poweradmin\Application\Service\Zone\ChangeApprovalContext;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Port\AuditLoggerInterface;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Domain\Service\Dns\ReverseRecordCreator;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\ValueObject\RecordIdentifier;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Repository\ApiRecordCommentRepository;
use Poweradmin\Infrastructure\Repository\ApiRecordRepository;
use Poweradmin\Infrastructure\Repository\DbRecordCommentRepository;
use Poweradmin\Infrastructure\Repository\SqlRecordRepository;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Session\ApiStatusService;
use Poweradmin\Infrastructure\Session\ArraySession;
use Psr\Log\NullLogger;

/**
 * Renaming a record without submitting a comment must not take the comment away from
 * the records left behind, or replace one the new name already has.
 */
class RecordEditRenameCommentTest extends TestCase
{
    private const ZONE_ID = 5;

    /** @var array<string, array<string, mixed>> PowerDNS RRsets by "name type" */
    private array $rrsets = [];

    public function testApiLoneRecordKeepsItsCommentUnderTheNewName(): void
    {
        $this->rrset('www', ['192.0.2.1'], 'web server');

        $this->renameOverApi('www', 'web');

        $this->assertSame('web server', $this->comment('web'));
    }

    public function testApiSiblingsKeepTheCommentAndTheRenamedRecordGetsACopy(): void
    {
        $this->rrset('www', ['192.0.2.1', '192.0.2.2'], 'web server');

        $this->renameOverApi('www', 'web');

        $this->assertSame('web server', $this->comment('www'));
        $this->assertSame('web server', $this->comment('web'));
    }

    public function testApiCommentAlreadyAtTheNewNameIsKept(): void
    {
        $this->rrset('www', ['192.0.2.1', '192.0.2.2'], 'web server');
        $this->rrset('web', ['192.0.2.7'], 'load balancer');

        $this->renameOverApi('www', 'web');

        $this->assertSame('load balancer', $this->comment('web'));
    }

    public function testApiCaseOnlyRenameKeepsTheComment(): void
    {
        $this->rrset('WWW', ['192.0.2.1'], 'web server');

        $this->renameOverApi('WWW', 'www');

        $this->assertSame('web server', $this->comment('WWW'));
    }

    public function testSqlSiblingsKeepTheirCommentsWhenALegacyCommentIsCarried(): void
    {
        $db = $this->sqlZone();
        // Record 1 is renamed, record 2 has its own comment, and the RRset has an older shared one
        $db->exec("INSERT INTO comments (id, domain_id, name, type, modified_at, comment) VALUES (1, 5, 'www.example.com', 'A', 1, 'shared'), (2, 5, 'www.example.com', 'A', 1, 'second host')");
        $db->exec("INSERT INTO record_comment_links (record_id, comment_id) VALUES ('2', 2)");

        $comments = $this->renameOverSql($db);

        $this->assertSame('second host', $comments->findCommentByRecordId(2)?->getComment());
        $this->assertSame('shared', $comments->findComment(self::ZONE_ID, 'www.example.com', 'A')?->getComment());
        $this->assertSame('shared', $comments->findCommentByRecordId(1)?->getComment());
    }

    public function testSqlRenamedRecordKeepsItsOwnComment(): void
    {
        $db = $this->sqlZone();
        $db->exec("INSERT INTO comments (id, domain_id, name, type, modified_at, comment) VALUES (1, 5, 'www.example.com', 'A', 1, 'shared'), (2, 5, 'www.example.com', 'A', 1, 'first host')");
        $db->exec("INSERT INTO record_comment_links (record_id, comment_id) VALUES ('1', 2)");

        $comments = $this->renameOverSql($db);

        $this->assertSame('first host', $comments->findCommentByRecordId(1)?->getComment());
        $this->assertSame('shared', $comments->findComment(self::ZONE_ID, 'www.example.com', 'A')?->getComment());
    }

    public function testSqlLoneRecordLeavesNoCommentBehindWhenTheNewNameHasOne(): void
    {
        $db = $this->sqlZone();
        $db->exec('DELETE FROM records WHERE id = 2');
        $db->exec("INSERT INTO comments (id, domain_id, name, type, modified_at, comment) VALUES (1, 5, 'www.example.com', 'A', 1, 'web server'), (2, 5, 'web.example.com', 'A', 1, 'load balancer')");

        $comments = $this->renameOverSql($db);

        $this->assertNull($comments->findComment(self::ZONE_ID, 'www.example.com', 'A'));
        $this->assertSame('load balancer', $comments->findComment(self::ZONE_ID, 'web.example.com', 'A')?->getComment());
        $this->assertSame('web server', $comments->findCommentByRecordId(1)?->getComment());
    }

    public function testSqlSiblingsKeepTheirCommentWhenTheNewNameHasOne(): void
    {
        $db = $this->sqlZone();
        $db->exec("INSERT INTO comments (id, domain_id, name, type, modified_at, comment) VALUES (1, 5, 'www.example.com', 'A', 1, 'web server'), (2, 5, 'web.example.com', 'A', 1, 'load balancer')");

        $comments = $this->renameOverSql($db);

        $this->assertSame('web server', $comments->findComment(self::ZONE_ID, 'www.example.com', 'A')?->getComment());
        $this->assertSame('load balancer', $comments->findComment(self::ZONE_ID, 'web.example.com', 'A')?->getComment());
        $this->assertSame('web server', $comments->findCommentByRecordId(1)?->getComment());
    }

    public function testSqlRenamingTheLastRecordKeepsTheCommentOfOneRenamedEarlier(): void
    {
        $db = $this->sqlZone();
        $db->exec("INSERT INTO comments (id, domain_id, name, type, modified_at, comment) VALUES (1, 5, 'www.example.com', 'A', 1, 'shared'), (2, 5, 'www.example.com', 'A', 1, 'first host')");
        $db->exec("INSERT INTO record_comment_links (record_id, comment_id) VALUES ('1', 2)");

        $this->renameOverSql($db);
        $comments = $this->renameOverSql($db, 2, 'ftp');

        $this->assertSame('first host', $comments->findCommentByRecordId(1)?->getComment());
        $this->assertSame('shared', $comments->findCommentByRecordId(2)?->getComment());
        $this->assertNull($comments->findComment(self::ZONE_ID, 'www.example.com', 'A'));
    }

    private function sqlZone(): PDO
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER, ordername TEXT, auth INTEGER)');
        $db->exec('CREATE TABLE comments (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, modified_at INTEGER, account TEXT, comment TEXT)');
        $db->exec('CREATE TABLE record_comment_links (record_id TEXT PRIMARY KEY, comment_id INTEGER UNIQUE)');
        $db->exec("INSERT INTO records (id, domain_id, name, type, content, ttl, prio, disabled) VALUES (1, 5, 'www.example.com', 'A', '192.0.2.1', 3600, 0, 0), (2, 5, 'www.example.com', 'A', '192.0.2.2', 3600, 0, 0)");

        return $db;
    }

    private function renameOverSql(PDO $db, int $id = 1, string $to = 'web'): RecordCommentService
    {
        $config = $this->config();
        $repository = new DbRecordCommentRepository($db, $config);
        $comments = new RecordCommentService($repository, $repository);
        $records = new SqlRecordRepository($db, $config);
        $write = function () use ($db, $id, $to): RecordWriteResult {
            $db->exec("UPDATE records SET name = '$to.example.com' WHERE id = $id");
            return RecordWriteResult::saved(['name' => "$to.example.com", 'type' => 'A', 'content' => '192.0.2.1']);
        };

        $this->edit($records, $comments, $write, $id, 'www.example.com', $to);

        return $comments;
    }

    private function renameOverApi(string $from, string $to): void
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

        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, zone_name TEXT, zone_type TEXT, zone_master TEXT)');
        $db->exec("INSERT INTO zones VALUES (7, 5, 'example.com', 'NATIVE', '')");
        $backend = new ApiDnsBackendProvider($client, $db, $this->config(), new ApiStatusService(new ArraySession()), new NullLogger());
        $repository = new ApiRecordCommentRepository($client, $backend);

        $oldName = $from . '.example.com';
        $id = RecordIdentifier::encode('example.com', $oldName, 'A', '192.0.2.1', 0);
        $write = function (array $record) use ($backend): RecordWriteResult {
            $this->assertTrue($backend->editRecord($record['rid'], $record['name'], $record['type'], $record['content'], $record['ttl'], $record['prio'], 0));
            return RecordWriteResult::saved(['name' => $record['name'], 'type' => $record['type'], 'content' => $record['content']]);
        };

        $this->edit(new ApiRecordRepository($backend), new RecordCommentService($repository), $write, $id, $oldName, $to);
    }

    private function edit(RecordRepositoryInterface $records, RecordCommentService $comments, callable $write, int|string $id, string $oldName, string $newName): void
    {
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->method('editRecord')->willReturnCallback($write);
        $service = new RecordEditService(
            $recordManager,
            $records,
            $this->createMock(DomainRepositoryInterface::class),
            $this->createMock(SOARecordManagerInterface::class),
            $this->createMock(ReverseRecordCreator::class),
            $comments,
            $this->createMock(RecordCommentSyncService::class),
            $this->createMock(AuditLoggerInterface::class),
            $this->config(),
            new NullLogger(),
            $this->createMock(ChangeApprovalContext::class),
            $this->createMock(PermissionService::class)
        );

        $result = $service->edit(new RecordEditRequest(
            zoneId: self::ZONE_ID,
            zoneName: 'example.com',
            recordId: $id,
            current: ['id' => $id, 'name' => $oldName, 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 3600, 'prio' => 0],
            name: $newName,
            type: 'A',
            content: '192.0.2.1',
            ttl: 3600,
            prio: 0,
            disabled: 0,
            comment: null,
            syncPtr: false,
            bumpSoaSerial: false,
            userId: 12,
            username: 'alice'
        ));
        $this->assertTrue($result->isOk());
    }

    private function config(): ConfigurationInterface
    {
        $config = $this->createMock(ConfigurationInterface::class);
        $config->method('get')->willReturnCallback(
            static fn(string $group, string $key, mixed $default = null): mixed => $group === 'database' && $key === 'type' ? 'sqlite' : $default
        );

        return $config;
    }

    /** @param list<string> $contents */
    private function rrset(string $label, array $contents, string $comment): void
    {
        $name = $label . '.example.com.';
        $this->rrsets[strtolower($name) . ' A'] = [
            'name' => $name,
            'type' => 'A',
            'ttl' => 3600,
            'records' => array_map(static fn(string $content): array => ['content' => $content, 'disabled' => false], $contents),
            'comments' => [['content' => $comment, 'account' => 'bob', 'modified_at' => 1]],
        ];
    }

    private function comment(string $label): ?string
    {
        return $this->rrsets[strtolower($label) . '.example.com. A']['comments'][0]['content'] ?? null;
    }
}
