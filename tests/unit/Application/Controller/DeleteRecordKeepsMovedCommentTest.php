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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\Api\V1\ZonesRecordsController as ZonesRecordsControllerV1;
use Poweradmin\Application\Controller\Api\V2\ZonesRecordsBulkController;
use Poweradmin\Application\Controller\Api\V2\ZonesRecordsController;
use Poweradmin\Application\Controller\DeleteRecordController;
use Poweradmin\Application\Controller\DeleteRecordsController;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Application\Service\RepositoryFactory;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\SOARecordManager;
use Poweradmin\Domain\Service\PermissionService;
use Poweradmin\Domain\Service\ReverseRecordCreator;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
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

        $_SESSION['userid'] = 1;
        $_SERVER['REQUEST_METHOD'] = 'POST';
    }

    public function testDeletingARecordKeepsTheCommentOfARenamedOne(): void
    {
        $_POST = [];
        $controller = new class (['id' => (string)self::LAST], $this->db, $this->config) extends DeleteRecordController {
            use ControllerTestStubs;

            public function setMessage(string $script, string $type, string $content): void
            {
            }

            // The real redirect exits, so run() never reaches the confirmation page
            public function redirect(string $url, array $args = []): void
            {
                throw new RuntimeException('redirect');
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
        $controller = new class ([], $this->db, $this->config) extends DeleteRecordsController {
            use ControllerTestStubs;

            public function setMessage(string $script, string $type, string $content): void
            {
            }

            public function redirect(string $url, array $args = []): void
            {
            }
        };
        $this->prepare($controller, DeleteRecordsController::class, []);

        $controller->deleteRecords([self::LAST]);

        $this->assertOnlyTheMovedCommentRemains();
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function apiControllers(): array
    {
        return [
            'v1' => [ZonesRecordsControllerV1::class],
            'v2' => [ZonesRecordsController::class],
        ];
    }

    /** @param class-string $class */
    #[DataProvider('apiControllers')]
    public function testApiDeleteKeepsTheCommentOfARenamedRecord(string $class): void
    {
        $controller = $this->apiController($class, ['getAuthenticatedUsername', 'rectifyZoneAfterWrite']);
        (new ReflectionProperty($class, 'pathParameters'))->setValue($controller, ['id' => self::ZONE_ID, 'record_id' => (string)self::LAST]);

        (new ReflectionMethod($class, 'deleteRecord'))->invoke($controller);

        $this->assertOnlyTheMovedCommentRemains();
    }

    public function testApiBulkDeleteKeepsTheCommentOfARenamedRecord(): void
    {
        $controller = $this->apiController(ZonesRecordsBulkController::class, []);

        (new ReflectionMethod(ZonesRecordsBulkController::class, 'performDeleteOperation'))
            ->invoke($controller, self::ZONE_ID, ['id' => self::LAST]);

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
        $manager = $this->createMock(RecordManagerInterface::class);
        $manager->method('deleteRecord')->willReturnCallback(fn(int|string $id): bool => $this->provider->deleteRecord($id));

        $values = [
            'zoneRepository' => $zones,
            'recordRepository' => $this->records,
            'recordManager' => $manager,
            'permissionService' => $permissions,
            'recordCommentService' => $this->comments,
            'backendProvider' => $this->provider,
            'soaRecordManager' => $this->createMock(SOARecordManager::class),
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
        $user = $this->createMock(UserContextService::class);
        $user->method('getLoggedInUserId')->willReturn(1);
        $values = $extra + [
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

    private function createSchema(PDO $db): void
    {
        $root = dirname(__DIR__, 4);
        $db->exec((string)file_get_contents("$root/sql/poweradmin-sqlite-db-structure.sql"));
        $db->exec((string)file_get_contents("$root/sql/pdns/49/schema.sqlite3.sql"));

        $db->exec("INSERT INTO users (id, username, password, fullname, email, description, perm_templ, active, use_ldap) VALUES (1, 'admin', 'x', 'Admin', 'a@example.com', '', 1, 1, 0)");
        $db->exec("INSERT INTO domains (id, name, type) VALUES (7, 'example.com', 'MASTER')");
        // Record 1 was renamed from www to new, record 2 is the last one left at www
        $db->exec("INSERT INTO records (id, domain_id, name, type, content, ttl, prio) VALUES
            (1, 7, 'new.example.com', 'A', '192.0.2.1', 300, 0),
            (2, 7, 'www.example.com', 'A', '192.0.2.2', 300, 0)");
        $db->exec("INSERT INTO comments (id, domain_id, name, type, modified_at, comment) VALUES
            (1, 7, 'www.example.com', 'A', 1, 'moved'),
            (2, 7, 'www.example.com', 'A', 1, 'deleted'),
            (3, 7, 'www.example.com', 'A', 1, 'shared')");
        $db->exec("INSERT INTO record_comment_links (record_id, comment_id) VALUES ('1', 1), ('2', 2)");
    }

    private function assertOnlyTheMovedCommentRemains(): void
    {
        $this->assertSame([self::MOVED], array_map('intval', $this->db->query('SELECT id FROM records')->fetchAll(PDO::FETCH_COLUMN)));
        $this->assertSame(['moved'], $this->db->query('SELECT comment FROM comments')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame('moved', $this->comments->findCommentByRecordId(self::MOVED)?->getComment());
    }
}
