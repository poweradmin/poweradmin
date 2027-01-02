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

namespace Poweradmin\Tests\Unit\Application\Controller;

use PDO;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\EditRecordController;
use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Domain\Error\ApiErrorException;
use Poweradmin\Domain\Model\RecordComment;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\ValueObject\RecordIdentifier;
use Poweradmin\Infrastructure\Api\HttpClient;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Repository\ApiRecordCommentRepository;
use Poweradmin\Infrastructure\Repository\DbRecordCommentRepository;
use Poweradmin\Infrastructure\Repository\SqlRecordRepository;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use ReflectionClass;

/**
 * Renaming a record with comments hidden must not take the comment from the records left
 * behind, nor replace the comment already at the new name.
 */
#[RunTestsInSeparateProcesses]
class EditRecordControllerCommentCarryTest extends TestCase
{
    private const ZONE_ID = 7;

    private PDO $db;
    /** @var array<string, array{records: list<array<string, mixed>>, comments: list<array<string, mixed>>}> */
    private array $rrsets = [];
    private bool $recordReadsFail = false;
    private ?string $shownComment = null;
    private bool $commentSaveFails = false;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_name TEXT, zone_type TEXT, zone_master TEXT)');
        $this->db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER)');
        $this->db->exec('CREATE TABLE comments (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, modified_at INTEGER, account TEXT, comment TEXT)');
        $this->db->exec('CREATE TABLE record_comment_links (record_id TEXT PRIMARY KEY, comment_id INTEGER UNIQUE)');
        $this->db->exec("INSERT INTO zones (id, domain_id, zone_name, zone_type) VALUES (1, " . self::ZONE_ID . ", 'example.com', 'MASTER')");
    }

    public function testSqlCopiesTheCommentWhileOtherRecordsKeepTheName(): void
    {
        $this->sqlRecord(1, 'www.example.com', '192.0.2.1');
        $this->sqlRecord(2, 'www.example.com', '192.0.2.2');
        $this->sqlComment('www.example.com', 'web pool');

        $this->renameSql(1, 'www.example.com', 'new.example.com', '192.0.2.1');

        $this->assertSame(['web pool'], $this->rrsetComments('www.example.com'));
        $this->assertSame('web pool', $this->linkedComment(1));
    }

    public function testSqlDoesNotOverwriteTheCommentAtTheNewName(): void
    {
        $this->sqlRecord(1, 'www.example.com', '192.0.2.1');
        $this->sqlRecord(2, 'new.example.com', '192.0.2.2');
        $this->sqlComment('www.example.com', 'web');
        $this->sqlComment('new.example.com', 'other team');

        $this->renameSql(1, 'www.example.com', 'new.example.com', '192.0.2.1');

        $this->assertSame(['other team'], $this->rrsetComments('new.example.com'));
        $this->assertSame('web', $this->linkedComment(1));
        $this->assertSame([], $this->rrsetComments('www.example.com'));
    }

    public function testSqlKeepsSiblingCommentsWhenTheRecordHasItsOwn(): void
    {
        $this->sqlRecord(1, 'www.example.com', '192.0.2.1');
        $this->sqlRecord(2, 'www.example.com', '192.0.2.2');
        $this->sqlComment('www.example.com', 'mine', 1);
        $this->sqlComment('www.example.com', 'theirs', 2);

        $this->renameSql(1, 'www.example.com', 'new.example.com', '192.0.2.1');

        $this->assertSame('mine', $this->linkedComment(1));
        $this->assertSame('theirs', $this->linkedComment(2));
    }

    public function testSqlMovesTheCommentOfALoneRecord(): void
    {
        $this->sqlRecord(1, 'www.example.com', '192.0.2.1');
        $this->sqlComment('www.example.com', 'web');

        $this->renameSql(1, 'www.example.com', 'new.example.com', '192.0.2.1');

        $this->assertSame([], $this->rrsetComments('www.example.com'));
        // Linked to the record, so other records at the new name do not show it
        $this->assertSame([], $this->rrsetComments('new.example.com'));
        $this->assertSame('web', $this->linkedComment(1));
    }

    public function testSqlRenamingTheLastRecordKeepsTheCommentOfOneRenamedEarlier(): void
    {
        $this->sqlRecord(1, 'www.example.com', '192.0.2.1');
        $this->sqlRecord(2, 'www.example.com', '192.0.2.2');
        $this->sqlComment('www.example.com', 'shared');
        $this->sqlComment('www.example.com', 'first host', 1);

        $this->renameSql(1, 'www.example.com', 'new.example.com', '192.0.2.1');
        $this->renameSql(2, 'www.example.com', 'ftp.example.com', '192.0.2.2');

        $this->assertSame('first host', $this->linkedComment(1));
        $this->assertSame('shared', $this->linkedComment(2));
        $this->assertSame([], $this->rrsetComments('www.example.com'));
    }

    public function testShownCommentsLeaveNoneAtAnEmptiedName(): void
    {
        $this->shownComment = 'web';
        $this->sqlRecord(1, 'www.example.com', '192.0.2.1');
        $this->sqlComment('www.example.com', 'web');

        $this->renameSql(1, 'www.example.com', 'new.example.com', '192.0.2.1');

        $this->assertSame('web', $this->linkedComment(1));
        $this->assertSame([], $this->rrsetComments('www.example.com'));
    }

    public function testShownCommentsKeepTheOneOfARemainingRecord(): void
    {
        $this->shownComment = 'web';
        $this->sqlRecord(1, 'www.example.com', '192.0.2.1');
        $this->sqlRecord(2, 'www.example.com', '192.0.2.2');
        $this->sqlComment('www.example.com', 'web');

        $this->renameSql(1, 'www.example.com', 'new.example.com', '192.0.2.1');

        $this->assertSame(['web'], $this->rrsetComments('www.example.com'));
    }

    public function testTheOldCommentStaysWhenTheTypedOneIsNotSaved(): void
    {
        $this->shownComment = 'web';
        $this->commentSaveFails = true;
        $this->sqlRecord(1, 'www.example.com', '192.0.2.1');
        $this->sqlComment('www.example.com', 'web');

        $this->renameSql(1, 'www.example.com', 'new.example.com', '192.0.2.1');

        $this->assertSame(['web'], $this->rrsetComments('www.example.com'));
    }

    public function testShownCommentsLookForNoSiblingsInApiMode(): void
    {
        $this->shownComment = 'web';
        $this->apiRRset('www.example.com', ['192.0.2.1'], 'web');

        $this->renameApi('www.example.com', 'new.example.com', '192.0.2.1');
    }

    public function testApiKeepsTheCommentOfALoneRecord(): void
    {
        $this->apiRRset('www.example.com', ['192.0.2.1'], 'web');

        $this->renameApi('www.example.com', 'new.example.com', '192.0.2.1');

        $this->assertSame('web', $this->apiComment('new.example.com'));
    }

    public function testApiKeepsTheCommentWhenTheNewNameIsTypedInCapitals(): void
    {
        $this->apiRRset('www.example.com', ['192.0.2.1'], 'web');

        // idn_to_ascii() rejects "--" in this position, so the typed case survives it
        $this->renameApi('www.example.com', 'R3--Cache.example.com', '192.0.2.1');

        $this->assertSame('web', $this->apiComment('r3--cache.example.com'));
    }

    public function testApiDoesNotOverwriteTheCommentAtTheNewName(): void
    {
        $this->apiRRset('www.example.com', ['192.0.2.1', '192.0.2.3'], 'web');
        $this->apiRRset('new.example.com', ['192.0.2.2'], 'other team');

        $this->renameApi('www.example.com', 'new.example.com', '192.0.2.1');

        $this->assertSame('other team', $this->apiComment('new.example.com'));
        $this->assertSame('web', $this->apiComment('www.example.com'));
    }

    public function testApiCopiesTheCommentWhileOtherRecordsKeepTheName(): void
    {
        $this->apiRRset('www.example.com', ['192.0.2.1', '192.0.2.3'], 'web pool');

        $this->renameApi('www.example.com', 'new.example.com', '192.0.2.1');

        $this->assertSame('web pool', $this->apiComment('www.example.com'));
        $this->assertSame('web pool', $this->apiComment('new.example.com'));
    }

    public function testApiKeepsTheOldCommentWhenTheRemainingRecordsCannotBeRead(): void
    {
        $this->apiRRset('www.example.com', ['192.0.2.1', '192.0.2.3'], 'web pool');
        $this->recordReadsFail = true;

        $this->renameApi('www.example.com', 'new.example.com', '192.0.2.1');

        $this->assertSame('web pool', $this->apiComment('www.example.com'));
        $this->assertSame('web pool', $this->apiComment('new.example.com'));
    }

    private function renameSql(int $id, string $from, string $to, string $content): void
    {
        $old = ['name' => $from, 'type' => 'A', 'content' => $content, 'ttl' => 300, 'prio' => 0];
        $records = $this->createMock(RecordRepositoryInterface::class);
        $records->method('getRecordFromId')->willReturn($old, ['name' => $to] + $old);
        $records->method('hasSimilarRecords')->willReturnCallback((new SqlRecordRepository($this->db, $this->config('sql')))->hasSimilarRecords(...));
        $manager = $this->createMock(RecordManagerInterface::class);
        $manager->method('editRecord')->willReturnCallback(function () use ($id, $to): bool {
            $this->db->prepare('UPDATE records SET name = ? WHERE id = ?')->execute([$to, $id]);
            return true;
        });

        $config = $this->config('sql');
        $provider = new SqlDnsBackendProvider($this->db, $config);
        $comments = new DbRecordCommentRepository($this->db, $config, $provider);
        $service = $this->commentSaveFails ? new class ($comments) extends RecordCommentService {
            public function updateCommentForRecord(int $domainId, string $name, string $type, string $comment, int|string $recordId, ?string $account = null): ?RecordComment
            {
                return null;
            }
        } : new RecordCommentService($comments);

        $this->save($config, $provider, $service, $records, $manager, $id, $to, $content);
    }

    private function renameApi(string $from, string $to, string $content): void
    {
        $config = $this->config('api');
        $http = $this->createMock(HttpClient::class);
        $http->method('makeRequest')->willReturnCallback(fn(string $method, string $endpoint, array $data = []): array => $this->respond($method, $endpoint, $data));
        $client = new PowerdnsApiClient($http, 'localhost', null, '5.0.0');
        $provider = new ApiDnsBackendProvider($client, $this->db, $config);

        $id = RecordIdentifier::encode('example.com', $from, 'A', $content, 0);
        $old = ['name' => $from, 'type' => 'A', 'content' => $content, 'ttl' => 300, 'prio' => 0];
        $records = $this->createMock(RecordRepositoryInterface::class);
        $records->method('getRecordFromId')->willReturn($old, null);
        $records->expects($this->never())->method('hasSimilarRecords');
        $manager = $this->createMock(RecordManagerInterface::class);
        // RecordManager lowercases the name and passes no comment while comments are hidden
        $manager->method('editRecord')->willReturnCallback(fn(): bool => $provider->editRecord($id, strtolower($to), 'A', $content, 300, 0, 0));

        $comments = new ApiRecordCommentRepository($client, $provider);

        $this->save($config, $provider, new RecordCommentService($comments), $records, $manager, $id, $to, $content);
    }

    private function save(
        ConfigurationManager $config,
        DnsBackendProvider $provider,
        RecordCommentService $comments,
        RecordRepositoryInterface $records,
        RecordManagerInterface $manager,
        int|string $id,
        string $to,
        string $content
    ): void {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['rid' => (string)$id, 'zid' => (string)self::ZONE_ID, 'name' => $to, 'type' => 'A', 'content' => $content, 'ttl' => '300', 'prio' => '0', 'comment' => $this->shownComment ?? ''];

        $controller = new class ([]) extends EditRecordController {
            use ControllerTestStubs;

            public ?DnsBackendProvider $provider = null;
            public ?SOARecordManagerInterface $soa = null;

            protected function createDnsBackendProvider(): DnsBackendProvider
            {
                return $this->provider;
            }

            protected function createSOARecordManager(): SOARecordManagerInterface
            {
                return $this->soa;
            }

            public function setMessage(string $script, string $type, string $content): void
            {
            }

            public function redirect(string $url, array $args = []): void
            {
            }
        };
        $controller->provider = $provider;
        $controller->soa = $this->createMock(SOARecordManagerInterface::class);
        $controller->records = $records;
        $controller->recordManager = $manager;
        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainNameById')->willReturn('example.com');
        $controller->domains = $domains;
        $controller->setConfig($config);

        $user = $this->createMock(UserContextService::class);
        $user->method('getLoggedInUsername')->willReturn('admin');
        $properties = [
            'request' => new Request(),
            'recordCommentService' => $comments,
            'userContextService' => $user,
            'auditLogger' => $this->createMock(LegacyLogger::class),
            'ipAddressRetriever' => new IpAddressRetriever([]),
        ];
        $reflection = new ReflectionClass(EditRecordController::class);
        foreach ($properties as $name => $value) {
            $reflection->getProperty($name)->setValue($controller, $value);
        }

        $this->assertTrue($controller->saveRecord(self::ZONE_ID));
    }

    private function config(string $backend): ConfigurationManager
    {
        $config = ConfigurationManager::getInstance();
        $reflection = new ReflectionClass(ConfigurationManager::class);
        $reflection->getProperty('settings')->setValue($config, [
            'database' => ['type' => 'sqlite', 'pdns_db_name' => ''],
            'dns' => ['backend' => $backend],
            'interface' => ['show_record_comments' => $this->shownComment !== null],
        ]);
        $reflection->getProperty('initialized')->setValue($config, true);

        return $config;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function respond(string $method, string $endpoint, array $data): array
    {
        if ($method === 'GET') {
            parse_str((string)parse_url($endpoint, PHP_URL_QUERY), $query);
            // The sibling read is the only one of the old RRset after the rename
            if ($this->recordReadsFail && isset($this->rrsets['new.example.com.']) && ($query['rrset_name'] ?? '') === 'www.example.com.') {
                $this->recordReadsFail = false;
                throw new ApiErrorException('timed out', 500);
            }
            $rrsets = [];
            foreach ($this->rrsets as $name => $rrset) {
                if (!isset($query['rrset_name']) || strcasecmp($query['rrset_name'], $name) === 0) {
                    $rrsets[] = ['name' => $name, 'type' => 'A', 'ttl' => 300] + $rrset;
                }
            }
            return ['responseCode' => 200, 'data' => ['name' => 'example.com.', 'rrsets' => $rrsets]];
        }

        foreach ($data['rrsets'] as $rrset) {
            $name = strtolower($rrset['name']);
            if ($rrset['changetype'] === 'DELETE') {
                unset($this->rrsets[$name]);
                continue;
            }
            $this->rrsets[$name] = [
                'records' => $rrset['records'],
                'comments' => $rrset['comments'] ?? $this->rrsets[$name]['comments'] ?? [],
            ];
        }

        return ['responseCode' => 204, 'data' => []];
    }

    /** @param list<string> $contents */
    private function apiRRset(string $name, array $contents, string $comment): void
    {
        $this->rrsets["$name."] = [
            'records' => array_map(static fn(string $content): array => ['content' => $content, 'disabled' => false], $contents),
            'comments' => [['content' => $comment, 'account' => 'admin', 'modified_at' => 1]],
        ];
    }

    private function apiComment(string $name): ?string
    {
        return $this->rrsets["$name."]['comments'][0]['content'] ?? null;
    }

    private function sqlRecord(int $id, string $name, string $content): void
    {
        $this->db->prepare("INSERT INTO records VALUES (?, ?, ?, 'A', ?, 300, 0, 0)")->execute([$id, self::ZONE_ID, $name, $content]);
    }

    private function sqlComment(string $name, string $comment, ?int $recordId = null): void
    {
        $this->db->prepare("INSERT INTO comments (domain_id, name, type, modified_at, comment) VALUES (?, ?, 'A', 1, ?)")->execute([self::ZONE_ID, $name, $comment]);
        if ($recordId !== null) {
            $this->db->prepare('INSERT INTO record_comment_links VALUES (?, ?)')->execute([(string)$recordId, $this->db->lastInsertId()]);
        }
    }

    /** @return list<string> */
    private function rrsetComments(string $name): array
    {
        $stmt = $this->db->prepare('SELECT comment FROM comments c WHERE name = ? AND NOT EXISTS (SELECT 1 FROM record_comment_links l WHERE l.comment_id = c.id)');
        $stmt->execute([$name]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function linkedComment(int $recordId): ?string
    {
        $stmt = $this->db->prepare('SELECT c.comment FROM comments c JOIN record_comment_links l ON l.comment_id = c.id WHERE l.record_id = ?');
        $stmt->execute([(string)$recordId]);
        $comment = $stmt->fetchColumn();
        return $comment === false ? null : $comment;
    }
}
