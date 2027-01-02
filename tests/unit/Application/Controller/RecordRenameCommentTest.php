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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\Api\V1\ZonesRecordsController as V1ZonesRecordsController;
use Poweradmin\Application\Controller\Api\V2\ZonesRecordsBulkController;
use Poweradmin\Application\Controller\Api\V2\ZonesRecordsController;
use Poweradmin\Application\Controller\EditController;
use Poweradmin\Application\Http\Request as HttpRequest;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Domain\Model\RecordComment;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\DnsRecord;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\SOARecordManager;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\PermissionService;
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
use Poweradmin\Infrastructure\Service\MessageService;
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;

/**
 * Renaming a record through the API, or in the zone editor while comments are hidden, must
 * keep its comment, and must not touch the comments of other records.
 */
#[RunTestsInSeparateProcesses]
class RecordRenameCommentTest extends TestCase
{
    private const SOA = 'ns1.example.com hostmaster.example.com 2027010200 28800 7200 604800 86400';
    private const OLD = 'www.example.com';
    private const NEW = 'new.example.com';

    private PDO $db;
    /** @var array<string, array{records: list<array<string, mixed>>, comments: list<array<string, mixed>>}> */
    private array $rrsets = [];
    /** @var array<string, string> Comment typed per record content; comments are hidden when empty */
    private array $shownComments = [];
    private bool $commentSaveFails = false;
    private int $recordReads = 0;
    private int $siblingReads = 0;
    /** @var array<string, string> Fields sent to the API besides the name */
    private array $extraInput = [];

    /** @return array<string, array{string}> */
    public static function paths(): array
    {
        return ['editor' => ['editor'], 'v2-put' => ['v2-put'], 'v2-bulk' => ['v2-bulk'], 'v1-put' => ['v1-put']];
    }

    protected function setUp(): void
    {
        $this->schema();
    }

    #[DataProvider('paths')]
    public function testSqlMovesTheCommentOfALoneRecord(string $path): void
    {
        $this->sqlRecord(1, self::OLD, '192.0.2.1');
        $this->sqlComment(self::OLD, 'web');

        $this->rename($path, 'sql', [['192.0.2.1', self::NEW]]);

        $this->assertSame('web', $this->linkedComment(1));
        $this->assertSame([], $this->unlinkedComments(self::OLD));
        $this->assertSame([], $this->unlinkedComments(self::NEW));
    }

    #[DataProvider('paths')]
    public function testSqlCopiesTheCommentWhileOtherRecordsKeepTheName(string $path): void
    {
        $this->sqlRecord(1, self::OLD, '192.0.2.1');
        $this->sqlRecord(2, self::OLD, '192.0.2.2');
        $this->sqlComment(self::OLD, 'web');

        $this->rename($path, 'sql', [['192.0.2.1', self::NEW]]);

        $this->assertSame('web', $this->linkedComment(1));
        $this->assertSame(['web'], $this->unlinkedComments(self::OLD));
    }

    #[DataProvider('paths')]
    public function testSqlKeepsTheOwnCommentOfTheRecord(string $path): void
    {
        $this->sqlRecord(1, self::OLD, '192.0.2.1');
        $this->sqlComment(self::OLD, 'shared');
        $this->sqlComment(self::OLD, 'mine', 1);

        $this->rename($path, 'sql', [['192.0.2.1', self::NEW]]);

        $this->assertSame('mine', $this->linkedComment(1));
        $this->assertSame(['shared'], $this->unlinkedComments(self::OLD));
    }

    #[DataProvider('paths')]
    public function testSqlDoesNotGiveACommentToARecordMarkedAsHavingNone(string $path): void
    {
        $this->sqlRecord(1, self::OLD, '192.0.2.1');
        $this->sqlComment(self::OLD, 'shared');
        $this->sqlComment(self::OLD, '', 1);

        $this->rename($path, 'sql', [['192.0.2.1', self::NEW]]);

        $this->assertSame('', $this->linkedComment(1));
    }

    #[DataProvider('paths')]
    public function testSqlRenamingAllRecordsOfANameKeepsTheCommentOnEach(string $path): void
    {
        $this->sqlRecord(1, self::OLD, '192.0.2.1');
        $this->sqlRecord(2, self::OLD, '192.0.2.2');
        $this->sqlComment(self::OLD, 'web');

        $this->rename($path, 'sql', [['192.0.2.1', self::NEW], ['192.0.2.2', self::NEW]]);

        $this->assertSame('web', $this->linkedComment(1));
        $this->assertSame('web', $this->linkedComment(2));
        $this->assertSame([], $this->unlinkedComments(self::OLD));
    }

    public function testTheEditorShowingCommentsLeavesNoneAtAnEmptiedName(): void
    {
        $this->shownComments = ['192.0.2.1' => 'web'];
        $this->sqlRecord(1, self::OLD, '192.0.2.1');
        $this->sqlComment(self::OLD, 'web');

        $this->rename('editor', 'sql', [['192.0.2.1', self::NEW]]);

        $this->assertSame('web', $this->linkedComment(1));
        $this->assertSame([], $this->unlinkedComments(self::OLD));
    }

    public function testTheEditorShowingCommentsKeepsTheOneOfARemainingRecord(): void
    {
        $this->shownComments = ['192.0.2.1' => 'web'];
        $this->sqlRecord(1, self::OLD, '192.0.2.1');
        $this->sqlRecord(2, self::OLD, '192.0.2.2');
        $this->sqlComment(self::OLD, 'web');

        $this->rename('editor', 'sql', [['192.0.2.1', self::NEW]]);

        $this->assertSame(['web'], $this->unlinkedComments(self::OLD));
    }

    public function testTheEditorKeepsTheOldCommentWhenTheTypedOneIsNotSaved(): void
    {
        $this->shownComments = ['192.0.2.1' => 'web'];
        $this->commentSaveFails = true;
        $this->sqlRecord(1, self::OLD, '192.0.2.1');
        $this->sqlComment(self::OLD, 'web');

        $this->rename('editor', 'sql', [['192.0.2.1', self::NEW]]);

        $this->assertSame(['web'], $this->unlinkedComments(self::OLD));
    }

    public function testARowOfAnotherZoneDoesNotRemoveACommentOfThisZone(): void
    {
        $this->shownComments = ['192.0.2.1' => 'web'];
        $this->sqlRecord(1, self::OLD, '192.0.2.1');
        $this->db->exec('UPDATE records SET domain_id = 8');
        $this->sqlComment(self::OLD, 'this zone');

        $this->rename('editor', 'sql', [['192.0.2.1', self::NEW]]);

        $this->assertSame(['this zone'], $this->unlinkedComments(self::OLD));
    }

    public function testTheEditorShowingCommentsAddsNoReadsInApiMode(): void
    {
        $this->shownComments = ['192.0.2.1' => 'web'];
        $this->apiRRset(self::OLD, ['192.0.2.1'], 'web');

        $this->rename('editor', 'api', [['192.0.2.1', self::NEW]]);

        $this->assertSame(0, $this->recordReads);
        $this->assertSame(0, $this->siblingReads);
    }

    #[DataProvider('paths')]
    public function testApiMovesTheCommentOfALoneRecord(string $path): void
    {
        $this->apiRRset(self::OLD, ['192.0.2.1'], 'web');

        $this->rename($path, 'api', [['192.0.2.1', self::NEW]]);

        $this->assertSame('web', $this->apiComment(self::NEW));
        $this->assertNull($this->apiComment(self::OLD));
    }

    #[DataProvider('paths')]
    public function testApiCopiesTheCommentWhileOtherRecordsKeepTheName(string $path): void
    {
        $this->apiRRset(self::OLD, ['192.0.2.1', '192.0.2.2'], 'web');

        $this->rename($path, 'api', [['192.0.2.1', self::NEW]]);

        $this->assertSame('web', $this->apiComment(self::NEW));
        $this->assertSame('web', $this->apiComment(self::OLD));
    }

    #[DataProvider('paths')]
    public function testApiDoesNotReplaceTheCommentAtTheNewName(string $path): void
    {
        $this->apiRRset(self::OLD, ['192.0.2.1'], 'web');
        $this->apiRRset(self::NEW, ['192.0.2.9'], 'other team');

        $this->rename($path, 'api', [['192.0.2.1', self::NEW]]);

        $this->assertSame('other team', $this->apiComment(self::NEW));
    }

    #[DataProvider('paths')]
    public function testApiRenamingAllRecordsOfANameKeepsTheComment(string $path): void
    {
        $this->apiRRset(self::OLD, ['192.0.2.1', '192.0.2.2'], 'web');

        $this->rename($path, 'api', [['192.0.2.1', self::NEW], ['192.0.2.2', self::NEW]]);

        $this->assertSame('web', $this->apiComment(self::NEW));
        $this->assertCount(2, $this->rrsets[self::NEW . '.']['records']);
        $this->assertNull($this->apiComment(self::OLD));
    }

    #[DataProvider('paths')]
    public function testTheNewNameMayBeRelativeAndInCapitals(string $path): void
    {
        $this->apiRRset(self::OLD, ['192.0.2.1'], 'web');

        $this->rename($path, 'api', [['192.0.2.1', 'R3--Cache']]);

        $this->assertSame('web', $this->apiComment('r3--cache.example.com'));
    }

    /** @return array<string, array{string}> */
    public static function apiPaths(): array
    {
        return array_diff_key(self::paths(), ['editor' => true]);
    }

    #[DataProvider('apiPaths')]
    public function testASpaceAfterTheTypeIsNotATypeChange(string $path): void
    {
        $this->sqlRecord(1, self::OLD, '192.0.2.1');
        $this->sqlComment(self::OLD, 'web');
        $this->extraInput = ['type' => 'A '];

        $this->rename($path, 'sql', [['192.0.2.1', self::OLD]]);

        $this->assertSame(['web'], $this->unlinkedComments(self::OLD));
        $this->assertNull($this->linkedComment(1));
    }

    /** @param list<array{string, string}> $renames Record content and new name of each rename */
    private function rename(string $path, string $backend, array $renames): void
    {
        $config = $this->config($backend);
        $stored = [];
        if ($backend === 'api') {
            $http = $this->createMock(HttpClient::class);
            $http->method('makeRequest')->willReturnCallback(fn(string $method, string $endpoint, array $data = []): array => $this->respond($method, $endpoint, $data));
            $client = new PowerdnsApiClient($http, 'localhost', null, '5.0.0');
            $provider = new ApiDnsBackendProvider($client, $this->db, $config);
            $comments = new ApiRecordCommentRepository($client, $provider);
            foreach ($renames as [$content]) {
                $stored[] = ['id' => RecordIdentifier::encode('example.com', self::OLD, 'A', $content, 0), 'content' => $content];
            }
        } else {
            $provider = new SqlDnsBackendProvider($this->db, $config);
            $comments = new DbRecordCommentRepository($this->db, $config, $provider);
            foreach ($renames as [$content]) {
                $stmt = $this->db->prepare('SELECT id, content, domain_id FROM records WHERE content = ?');
                $stmt->execute([$content]);
                $stored[] = $stmt->fetch(PDO::FETCH_ASSOC);
            }
        }

        $read = static function (int|string $id) use ($stored): ?array {
            foreach ($stored as $record) {
                if ((string)$record['id'] === (string)$id) {
                    return $record + ['domain_id' => 7, 'zid' => 7, 'name' => self::OLD, 'type' => 'A', 'ttl' => 300, 'prio' => 0, 'disabled' => 0];
                }
            }
            return null;
        };
        $records = $this->createMock(RecordRepositoryInterface::class);
        $records->method('getRecordById')->willReturnCallback($read);
        $records->method('getRecordFromId')->willReturnCallback(function (int|string $id) use ($read): ?array {
            $this->recordReads++;
            return $read($id);
        });
        $records->method('hasSimilarRecords')->willReturnCallback(function (int $domainId, string $name, string $type, int|string $recordId) use ($config): bool {
            $this->siblingReads++;
            return (new SqlRecordRepository($this->db, $config))->hasSimilarRecords($domainId, $name, $type, $recordId);
        });
        // RecordManager stores the normalized name lowercased
        $validator = new HostnameValidator($config);
        $edit = static fn(array $record, ?array $comment = null): bool => $provider->editRecord(
            $record['rid'],
            strtolower($validator->normalizeRecordName($record['name'], 'example.com')),
            $record['type'],
            $record['content'],
            (int)$record['ttl'],
            (int)$record['prio'],
            (int)$record['disabled'],
            $comment
        );
        $manager = $this->createMock(RecordManagerInterface::class);
        $manager->method('editRecord')->willReturnCallback($edit);
        $service = $this->commentSaveFails ? new class ($comments) extends RecordCommentService {
            public function updateCommentForRecord(int $domainId, string $name, string $type, string $comment, int|string $recordId, ?string $account = null): ?RecordComment
            {
                return null;
            }
        } : new RecordCommentService($comments);

        if ($path === 'editor') {
            $rows = [];
            foreach ($renames as $i => [$content, $to]) {
                $rows[] = [$stored[$i]['id'], $content, $to];
            }
            $this->viaEditor($provider, $config, $records, $manager, $edit, $service, $rows);
            return;
        }
        $class = ['v2-put' => ZonesRecordsController::class, 'v2-bulk' => ZonesRecordsBulkController::class, 'v1-put' => V1ZonesRecordsController::class][$path];
        foreach ($renames as $i => [, $to]) {
            $this->viaApi($class, $path === 'v2-bulk', $config, $provider, $records, $manager, $service, $stored[$i]['id'], $to);
        }
    }

    private function viaEditor(DnsBackendProvider $provider, ConfigurationManager $config, RecordRepositoryInterface $records, RecordManagerInterface $manager, \Closure $edit, RecordCommentService $comments, array $renames): void
    {
        $rows = [];
        foreach ($renames as [$id, $content, $to]) {
            $rows[] = ['rid' => (string)$id, 'zid' => '7', 'name' => $to, 'type' => 'A', 'content' => $content, 'ttl' => '300', 'prio' => '0', '_complete' => '1', 'comment' => $this->shownComments[$content] ?? ''];
        }
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['record' => $rows, 'form_complete' => '1'];
        $_SESSION = ['userid' => 1, 'userlogin' => 'admin'];
        $permission = $this->createMock(PermissionService::class);
        $permission->method('getEditPermissionLevelForZone')->willReturn('all');
        $zones = $this->createMock(ZoneRepositoryInterface::class);
        $zones->method('getDomainType')->willReturn('MASTER');
        $values = [
            'permissionService' => $permission, 'zoneRepository' => $zones, 'db' => $this->db, 'config' => $config,
            'messageService' => new MessageService(), 'userContextService' => new UserContextService(),
            'recordCommentService' => $comments, 'recordRepository' => $records, 'dnsRecordManager' => $manager,
            'soaRecordManager' => $this->soa(), 'request' => new HttpRequest(),
        ];
        $dns = $this->createMock(DnsRecord::class);
        $dns->method('editRecord')->willReturnCallback($edit);
        $dns->method('getDomainType')->willReturn('MASTER');
        $dns->method('getSOARecord')->willReturn(self::SOA);
        $dns->method('updateSOASerial')->willReturn(true);
        $values['dnsRecord'] = $dns;
        $controller = new class ($provider) extends EditController {
            public function __construct(private readonly DnsBackendProvider $testProvider)
            {
            }

            protected function createDnsBackendProvider(): DnsBackendProvider
            {
                return $this->testProvider;
            }
        };
        $this->set($controller, $values);
        $controller->saveRecords(7, 'example.com');
    }

    private function viaApi(string $class, bool $bulk, ConfigurationManager $config, object $provider, RecordRepositoryInterface $records, RecordManagerInterface $manager, RecordCommentService $comments, int|string $id, string $to): void
    {
        $zones = $this->createMock(ZoneRepositoryInterface::class);
        $zones->method('getZoneById')->willReturn(['id' => 7, 'name' => 'example.com', 'type' => 'MASTER']);
        $permissions = $this->createMock(ApiPermissionService::class);
        $permissions->method('canEditZoneContent')->willReturn(true);
        $permissions->method('canEditZoneRecord')->willReturn(true);
        $controller = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $this->set($controller, [
            'zoneRepository' => $zones, 'recordRepository' => $records, 'permissionService' => $permissions,
            'backendProvider' => $provider, 'recordManager' => $manager, 'recordCommentService' => $comments,
            'authenticatedUserId' => 1, 'soaRecordManager' => $this->soa(), 'auditLogger' => new LegacyLogger($this->db), 'ipAddressRetriever' => new IpAddressRetriever([]), 'db' => $this->db, 'config' => $config, 'logger' => new NullLogger(),
            'pathParameters' => ['id' => '7', 'record_id' => (string)$id],
            'request' => Request::create('/', 'PUT', [], [], [], [], (string)json_encode(['name' => $to] + $this->extraInput)),
        ]);
        if ($bulk) {
            (new ReflectionMethod($class, 'performUpdateOperation'))->invoke($controller, 7, ['id' => $id, 'name' => $to] + $this->extraInput, 'MASTER', 'example.com');
            return;
        }
        $response = (new ReflectionMethod($class, 'updateRecord'))->invoke($controller);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getContent());
    }

    private function soa(): SOARecordManagerInterface
    {
        $soa = $this->createMock(SOARecordManager::class);
        $soa->method('getSOARecord')->willReturn(self::SOA);
        $soa->method('updateSOASerial')->willReturn(true);
        return $soa;
    }

    private function set(object $controller, array $values): void
    {
        foreach ($values as $name => $value) {
            for ($c = new ReflectionClass($controller); $c; $c = $c->getParentClass()) {
                if ($c->hasProperty($name) && $c->getProperty($name)->getDeclaringClass()->getName() === $c->getName()) {
                    $c->getProperty($name)->setValue($controller, $value);
                }
            }
        }
    }

    private function schema(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $statements = [
            'CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT, type TEXT, master TEXT, account TEXT)',
            'CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_name TEXT, zone_type TEXT, zone_master TEXT, comment TEXT, zone_templ_id INTEGER)',
            'CREATE TABLE zones_groups (id INTEGER PRIMARY KEY, domain_id INTEGER, group_id INTEGER)',
            'CREATE TABLE user_group_members (id INTEGER PRIMARY KEY, group_id INTEGER, user_id INTEGER)',
            'CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER, ordername TEXT, auth INTEGER)',
            'CREATE TABLE comments (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, modified_at INTEGER, account TEXT, comment TEXT)',
            'CREATE TABLE record_comment_links (record_id TEXT PRIMARY KEY, comment_id INTEGER UNIQUE)',
            'CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT)', "INSERT INTO users VALUES (1, 'admin')",
            'CREATE TABLE log_zones (id INTEGER PRIMARY KEY, zone_id INTEGER, event TEXT, priority INTEGER, created_at TEXT)',
            "INSERT INTO domains (id, name, type) VALUES (7, 'example.com', 'MASTER')",
            "INSERT INTO zones (id, domain_id, owner, zone_name, zone_type) VALUES (1, 7, 1, 'example.com', 'MASTER')",
        ];
        foreach ($statements as $sql) {
            $this->db->exec($sql);
        }
    }

    private function config(string $backend): ConfigurationManager
    {
        $config = ConfigurationManager::getInstance();
        $r = new ReflectionClass(ConfigurationManager::class);
        $r->getProperty('settings')->setValue($config, [
            'database' => ['type' => 'sqlite', 'pdns_db_name' => ''],
            'pdns_api' => ['url' => 'http://127.0.0.1:1', 'key' => 'x'],
            'dns' => ['backend' => $backend, 'hostmaster' => 'hostmaster.example.com', 'ttl' => 300],
            'interface' => ['show_record_comments' => $this->shownComments !== [], 'show_zone_comments' => false],
        ]);
        $r->getProperty('initialized')->setValue($config, true);
        return $config;
    }

    private function respond(string $method, string $endpoint, array $data): array
    {
        if ($method === 'GET') {
            parse_str((string)parse_url($endpoint, PHP_URL_QUERY), $query);
            $rrsets = [];
            foreach ($this->rrsets as $name => $rrset) {
                if (!isset($query['rrset_name']) || strcasecmp($query['rrset_name'], $name) === 0) {
                    $rrsets[] = ['name' => $name, 'type' => 'A', 'ttl' => 300] + $rrset;
                }
            }
            return ['responseCode' => 200, 'data' => ['name' => 'example.com.', 'rrsets' => $rrsets]];
        }
        foreach ($data['rrsets'] ?? [] as $rrset) {
            $name = strtolower($rrset['name']);
            if ($rrset['changetype'] === 'DELETE') {
                unset($this->rrsets[$name]);
                continue;
            }
            $this->rrsets[$name] = ['records' => $rrset['records'] ?? $this->rrsets[$name]['records'] ?? [], 'comments' => $rrset['comments'] ?? $this->rrsets[$name]['comments'] ?? []];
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
        $this->db->prepare("INSERT INTO records (id, domain_id, name, type, content, ttl, prio, disabled) VALUES (?, ?, ?, 'A', ?, 300, 0, 0)")->execute([$id, 7, $name, $content]);
    }

    private function sqlComment(string $name, string $comment, ?int $recordId = null): void
    {
        $this->db->prepare("INSERT INTO comments (domain_id, name, type, modified_at, comment) VALUES (?, ?, 'A', 1, ?)")->execute([7, $name, $comment]);
        if ($recordId !== null) {
            $this->db->prepare('INSERT INTO record_comment_links VALUES (?, ?)')->execute([(string)$recordId, $this->db->lastInsertId()]);
        }
    }

    /** @return list<string> */
    private function unlinkedComments(string $name): array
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
