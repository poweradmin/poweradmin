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

namespace Poweradmin\Tests\Unit\Application\Controller;

use PDO;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\Api\V2\ZonesRecordsBulkController;
use Poweradmin\Application\Controller\Api\V2\ZonesRecordsController;
use Poweradmin\Application\Controller\DeleteRecordController;
use Poweradmin\Application\Controller\DeleteRecordsController;
use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Application\Service\RepositoryFactory;
use Poweradmin\BaseController;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\PermissionService;
use Poweradmin\Domain\Service\ReverseRecordCreator;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Service\MessageService;
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/**
 * Deleting the last record at a name must not take the comment of a record renamed away
 * from it earlier: that comment is still filed under the old name.
 */
#[RunTestsInSeparateProcesses]
class DeleteRecordKeepsMovedCommentTest extends TestCase
{
    private const ZONE_ID = 7;
    private const MOVED = 1;
    private const LAST = 2;

    private PDO $db;
    private ConfigurationManager $config;
    private SqlDnsBackendProvider $provider;
    private RecordRepositoryInterface $records;
    private RecordCommentService $comments;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->createSchema($this->db);

        $this->config = ConfigurationManager::getInstance();
        (new ReflectionProperty(ConfigurationManager::class, 'settings'))->setValue($this->config, [
            'database' => ['type' => 'sqlite', 'pdns_db_name' => ''],
            'dns' => ['backend' => 'sql'],
        ]);
        (new ReflectionProperty(ConfigurationManager::class, 'initialized'))->setValue($this->config, true);

        $this->provider = new SqlDnsBackendProvider($this->db, $this->config);
        $factory = new RepositoryFactory($this->db, $this->config, $this->provider);
        $this->records = $factory->createRecordRepository();
        $this->comments = new RecordCommentService($factory->createRecordCommentRepository());
    }

    public function testDeletingARecordKeepsTheCommentOfARenamedOne(): void
    {
        $controller = new class ([]) extends DeleteRecordController {
            use ControllerTestStubs;

            public ?SOARecordManagerInterface $soa = null;

            // The real redirect exits, so run() never reaches the confirmation page
            public function redirect(string $url, array $args = []): void
            {
                throw new RuntimeException('redirect');
            }

            public function setMessage(string $script, string $type, string $content): void
            {
            }

            public function isPost(): bool
            {
                return true;
            }

            public function getSafeRequestValue(string $key): string
            {
                return '2';
            }

            protected function createSOARecordManager(): SOARecordManagerInterface
            {
                return $this->soa ?? throw new RuntimeException('No SOA manager stub');
            }

            protected function rectifyZoneAfterWrite(string $zoneName): void
            {
            }
        };
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('getEditPermissionLevelForZone')->willReturn('all');
        $this->prepare($controller, DeleteRecordController::class, ['permissionService' => $permissions]);

        try {
            $controller->run();
            $this->fail('Expected a redirect');
        } catch (RuntimeException $e) {
            $this->assertSame('redirect', $e->getMessage());
        }

        $this->assertOnlyTheMovedCommentRemains();
    }

    public function testBulkDeletingKeepsTheCommentOfARenamedRecord(): void
    {
        $controller = new class ([]) extends DeleteRecordsController {
            use ControllerTestStubs;

            public ?SOARecordManagerInterface $soa = null;

            public function redirect(string $url, array $args = []): void
            {
            }

            public function setMessage(string $script, string $type, string $content): void
            {
            }

            protected function createSOARecordManager(): SOARecordManagerInterface
            {
                return $this->soa ?? throw new RuntimeException('No SOA manager stub');
            }

            protected function rectifyZoneAfterWrite(string $zoneName): void
            {
            }
        };
        $this->prepare($controller, DeleteRecordsController::class, ['permissionService' => $this->createMock(PermissionService::class)]);

        $controller->deleteRecords([self::LAST]);

        $this->assertOnlyTheMovedCommentRemains();
    }

    public function testApiDeleteKeepsTheCommentOfARenamedRecord(): void
    {
        $controller = $this->apiController(ZonesRecordsController::class, ['getAuthenticatedUsername', 'enforceApiKeyZoneScope', 'rectifyZoneAfterWrite']);
        (new ReflectionProperty(ZonesRecordsController::class, 'pathParameters'))->setValue($controller, ['id' => self::ZONE_ID, 'record_id' => (string)self::LAST]);

        (new ReflectionMethod(ZonesRecordsController::class, 'deleteRecord'))->invoke($controller);

        $this->assertOnlyTheMovedCommentRemains();
    }

    public function testApiBulkDeleteKeepsTheCommentOfARenamedRecord(): void
    {
        $controller = $this->apiController(ZonesRecordsBulkController::class, []);

        (new ReflectionMethod(ZonesRecordsBulkController::class, 'performDeleteOperation'))
            ->invoke($controller, self::ZONE_ID, ['id' => self::LAST], null, 'example.com');

        $this->assertOnlyTheMovedCommentRemains();
    }

    /**
     * @param class-string $class
     * @param list<non-empty-string> $methods
     */
    private function apiController(string $class, array $methods): object
    {
        $controller = $this->getMockBuilder($class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAuthenticatedUserId', ...$methods])
            ->getMock();
        $controller->method('getAuthenticatedUserId')->willReturn(1);

        $zones = $this->createMock(ZoneRepositoryInterface::class);
        $zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com']);
        $permissions = $this->createMock(ApiPermissionService::class);
        $permissions->method('canEditZoneContent')->willReturn(true);
        $permissions->method('canEditZoneRecord')->willReturn(true);

        $values = [
            'zoneRepository' => $zones,
            'recordRepository' => $this->records,
            'recordManager' => $this->recordManager(),
            'permissionService' => $permissions,
            'recordCommentService' => $this->comments,
            'backendProvider' => $this->provider,
            'soaRecordManager' => $this->createMock(SOARecordManagerInterface::class),
            'auditLogger' => $this->createMock(LegacyLogger::class),
            'ipAddressRetriever' => new IpAddressRetriever([]),
        ];
        foreach ($values as $name => $value) {
            if (property_exists($class, $name)) {
                (new ReflectionProperty($class, $name))->setValue($controller, $value);
            }
        }

        return $controller;
    }

    /**
     * @param class-string $class
     * @param array<string, object> $extra
     */
    private function prepare(object $controller, string $class, array $extra): void
    {
        $controller->records = $this->records;
        $controller->recordManager = $this->recordManager();
        $controller->domains = $this->createMock(DomainRepositoryInterface::class);
        $controller->soa = $this->createMock(SOARecordManagerInterface::class);
        $controller->setConfig($this->config);
        (new ReflectionProperty(BaseController::class, 'db'))->setValue($controller, $this->db);
        (new ReflectionProperty(BaseController::class, 'messageService'))->setValue($controller, new MessageService());

        $user = $this->createMock(UserContextService::class);
        $user->method('getLoggedInUserId')->willReturn(1);
        $values = $extra + [
            'request' => new Request(),
            'auditLogger' => $this->createMock(LegacyLogger::class),
            'recordCommentService' => $this->comments,
            'reverseRecordCreator' => $this->createMock(ReverseRecordCreator::class),
            'userContextService' => $user,
            'ipAddressRetriever' => new IpAddressRetriever([]),
        ];
        foreach ($values as $name => $value) {
            (new ReflectionProperty($class, $name))->setValue($controller, $value);
        }
    }

    private function recordManager(): RecordManagerInterface
    {
        $manager = $this->createMock(RecordManagerInterface::class);
        $manager->method('deleteRecord')->willReturnCallback(fn(int|string $id): bool => $this->provider->deleteRecord($id));

        return $manager;
    }

    private function createSchema(PDO $db): void
    {
        $db->exec('CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT, type TEXT, master TEXT)');
        $db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_name TEXT, zone_type TEXT, zone_master TEXT)');
        $db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER, ordername TEXT, auth INTEGER)');
        $db->exec('CREATE TABLE records_zone_templ (domain_id INTEGER, record_id INTEGER, zone_templ_id INTEGER)');
        $db->exec('CREATE TABLE comments (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, modified_at INTEGER, account TEXT, comment TEXT)');
        $db->exec('CREATE TABLE record_comment_links (record_id TEXT PRIMARY KEY, comment_id INTEGER UNIQUE)');

        $db->exec("INSERT INTO domains (id, name, type) VALUES (7, 'example.com', 'MASTER')");
        // Record 1 was renamed from www to new, record 2 is the last one left at www
        $db->exec("INSERT INTO records (id, domain_id, name, type, content, ttl, prio, disabled) VALUES
            (1, 7, 'new.example.com', 'A', '192.0.2.1', 300, 0, 0),
            (2, 7, 'www.example.com', 'A', '192.0.2.2', 300, 0, 0)");
        $db->exec("INSERT INTO comments (id, domain_id, name, type, modified_at, comment) VALUES
            (1, 7, 'www.example.com', 'A', 1, 'moved'),
            (2, 7, 'www.example.com', 'A', 1, 'deleted'),
            (3, 7, 'www.example.com', 'A', 1, 'shared')");
        $db->exec("INSERT INTO record_comment_links VALUES ('1', 1), ('2', 2)");
    }

    private function assertOnlyTheMovedCommentRemains(): void
    {
        $this->assertSame([self::MOVED], array_map('intval', $this->db->query('SELECT id FROM records')->fetchAll(PDO::FETCH_COLUMN)));
        $this->assertSame(['moved'], $this->db->query('SELECT comment FROM comments')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame('moved', $this->comments->findCommentByRecordId(self::MOVED)?->getComment());
    }
}
