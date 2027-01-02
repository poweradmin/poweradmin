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
use Poweradmin\Application\Controller\Api\V2\ZonesRRSetsController;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Application\Service\RepositoryFactory;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\SOARecordManager;
use Poweradmin\Domain\Service\ReverseRecordCreator;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Service\DnsServiceFactory;
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;

/**
 * Deleting the last record of an RRset takes the RRset's unlinked comment along, so that a
 * record added there later does not show it; a remaining record keeps it.
 */
#[RunTestsInSeparateProcesses]
class LeftoverRRsetCommentTest extends TestCase
{
    private const HOST = 'www.example.com';
    private const PTR = '10.2.0.192.in-addr.arpa';

    private PDO $db;
    private ConfigurationManager $config;
    private SqlDnsBackendProvider $provider;
    private RecordCommentService $comments;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 4);
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec((string)file_get_contents("$root/sql/poweradmin-sqlite-db-structure.sql"));
        $this->db->exec((string)file_get_contents("$root/sql/pdns/49/schema.sqlite3.sql"));
        $this->db->exec("INSERT INTO users (id, username, password, fullname, email, description, perm_templ, active, use_ldap) VALUES (1, 'admin', 'x', 'Admin', 'a@example.com', '', 1, 1, 0)");
        $this->db->exec("INSERT INTO domains (id, name, type) VALUES (7, 'example.com', 'MASTER'), (8, '2.0.192.in-addr.arpa', 'MASTER')");
        $this->db->exec("INSERT INTO records (id, domain_id, name, type, content, ttl, prio) VALUES
            (1, 7, 'example.com', 'SOA', 'ns1.example.com hostmaster.example.com 1 28800 7200 604800 86400', 300, 0),
            (2, 8, '2.0.192.in-addr.arpa', 'SOA', 'ns1.example.com hostmaster.example.com 1 28800 7200 604800 86400', 300, 0),
            (3, 7, '" . self::HOST . "', 'A', '192.0.2.10', 300, 0),
            (4, 8, '" . self::PTR . "', 'PTR', '" . self::HOST . "', 300, 0)");
        $this->db->exec("INSERT INTO comments (domain_id, name, type, modified_at, comment) VALUES
            (7, '" . self::HOST . "', 'A', 1, 'web'), (8, '" . self::PTR . "', 'PTR', 1, 'ptr')");

        $this->config = ConfigurationManager::getInstance();
        $r = new ReflectionClass(ConfigurationManager::class);
        $r->getProperty('settings')->setValue($this->config, [
            'database' => ['type' => 'sqlite', 'pdns_db_name' => ''],
            'dns' => ['backend' => 'sql', 'hostmaster' => 'hostmaster.example.com', 'ttl' => 300],
            'interface' => ['add_reverse_record' => true],
        ]);
        $r->getProperty('initialized')->setValue($this->config, true);
        $_SESSION = ['userid' => 1, 'userlogin' => 'admin'];

        $this->provider = new SqlDnsBackendProvider($this->db, $this->config);
        $this->comments = new RecordCommentService((new RepositoryFactory($this->db, $this->config, $this->provider))->createRecordCommentRepository());
    }

    public function testDeletingAnRRsetTakesItsComments(): void
    {
        $this->addSibling(7, self::HOST, 'A', '192.0.2.20');
        $this->db->exec("INSERT INTO comments (id, domain_id, name, type, modified_at, comment) VALUES (50, 7, '" . self::HOST . "', 'A', 1, 'own')");
        $this->db->exec("INSERT INTO record_comment_links (record_id, comment_id) VALUES ('3', 50)");

        $this->deleteRRset();

        $this->assertSame(['ptr'], $this->db->query('SELECT comment FROM comments')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM record_comment_links')->fetchColumn());
    }

    public function testApiModeLeavesTheCommentToPowerDns(): void
    {
        $provider = $this->getMockBuilder(SqlDnsBackendProvider::class)
            ->setConstructorArgs([$this->db, $this->config])
            ->onlyMethods(['isApiBackend'])
            ->getMock();
        $provider->method('isApiBackend')->willReturn(true);

        $this->deleteRRset($provider);

        $this->assertSame(['web'], $this->unlinked('A'));
    }

    /** @return array<string, array{string, list<string>, string, array{int, string, string, string}}> */
    public static function companions(): array
    {
        return [
            'PTR' => ['deleteReverseRecord', ['A', '192.0.2.10', self::HOST], 'PTR', [8, self::PTR, 'PTR', 'other.example.com']],
            'A' => ['deleteForwardRecord', [self::PTR, self::HOST], 'A', [7, self::HOST, 'A', '192.0.2.20']],
        ];
    }

    #[DataProvider('companions')]
    public function testDeletingTheLastCompanionTakesTheComment(string $method, array $arguments, string $type): void
    {
        $this->assertTrue($this->creator()->$method(...$arguments));

        $this->assertSame([], $this->unlinked($type));
    }

    #[DataProvider('companions')]
    public function testARecordLeftBesideTheCompanionKeepsTheComment(string $method, array $arguments, string $type, array $sibling): void
    {
        $this->addSibling(...$sibling);

        $this->assertTrue($this->creator()->$method(...$arguments));

        $this->assertCount(1, $this->unlinked($type));
    }

    public function testAPtrWrittenBackByTheSyncKeepsItsComment(): void
    {
        $this->sync('192.0.2.10');

        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM records WHERE type = 'PTR' AND ttl = 600")->fetchColumn());
        $this->assertSame(['ptr'], $this->unlinked('PTR'));
    }

    public function testAPtrMovedByTheSyncLeavesNoComment(): void
    {
        $this->sync('192.0.2.11');

        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM records WHERE name = '11.2.0.192.in-addr.arpa'")->fetchColumn());
        $this->assertSame([], $this->unlinked('PTR'));
    }

    private function sync(string $address): void
    {
        $result = $this->creator()->updateReverseRecord('A', '192.0.2.10', self::HOST, 'A', $address, self::HOST, 7, 600, 0);
        $this->assertTrue($result['success'], $result['message']);
    }

    private function creator(): ReverseRecordCreator
    {
        $factory = new RepositoryFactory($this->db, $this->config, $this->provider);
        return new ReverseRecordCreator($this->db, $this->config, $this->createMock(LegacyLogger::class), $factory->createDomainRepository(), DnsServiceFactory::createRecordManager($this->db, $this->config), $this->comments, $this->provider);
    }

    private function deleteRRset(?SqlDnsBackendProvider $provider = null): void
    {
        $class = ZonesRRSetsController::class;
        $controller = $this->getMockBuilder($class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAuthenticatedUserId', 'getAuthenticatedUsername', 'rectifyZoneAfterWrite'])
            ->getMock();
        $controller->method('getAuthenticatedUserId')->willReturn(1);
        $zones = $this->createMock(ZoneRepositoryInterface::class);
        $zones->method('getZoneById')->willReturn(['id' => 7, 'name' => 'example.com', 'type' => 'MASTER']);
        $permissions = $this->createMock(ApiPermissionService::class);
        $permissions->method('canEditZoneContent')->willReturn(true);
        $permissions->method('canEditZoneRecord')->willReturn(true);
        $manager = $this->createMock(RecordManagerInterface::class);
        $manager->method('deleteRecord')->willReturnCallback($this->provider->deleteRecord(...));
        $values = [
            'db' => $this->db, 'config' => $this->config, 'logger' => new NullLogger(), 'backendProvider' => $provider ?? $this->provider,
            'zoneRepository' => $zones, 'permissionService' => $permissions, 'recordManager' => $manager,
            'recordRepository' => (new RepositoryFactory($this->db, $this->config, $this->provider))->createRecordRepository(),
            'recordCommentService' => $this->comments, 'soaRecordManager' => $this->createMock(SOARecordManager::class),
            'auditLogger' => $this->createMock(LegacyLogger::class), 'ipAddressRetriever' => new IpAddressRetriever([]),
            'pathParameters' => ['id' => '7', 'name' => 'www', 'type' => 'A'], 'apiKeyScope' => ApiKeyScope::unrestricted(),
        ];
        foreach ($values as $name => $value) {
            for ($c = new ReflectionClass($class); $c; $c = $c->getParentClass()) {
                if ($c->hasProperty($name) && $c->getProperty($name)->getDeclaringClass()->getName() === $c->getName()) {
                    $c->getProperty($name)->setValue($controller, $value);
                }
            }
        }

        $response = (new ReflectionMethod($class, 'deleteRRSet'))->invoke($controller);
        $this->assertSame(204, $response->getStatusCode(), (string)$response->getContent());
    }

    private function addSibling(int $zoneId, string $name, string $type, string $content): void
    {
        $this->db->prepare('INSERT INTO records (domain_id, name, type, content, ttl, prio) VALUES (?, ?, ?, ?, 300, 0)')->execute([$zoneId, $name, $type, $content]);
    }

    /** @return list<string> */
    private function unlinked(string $type): array
    {
        $stmt = $this->db->prepare('SELECT comment FROM comments c WHERE type = ? AND NOT EXISTS (SELECT 1 FROM record_comment_links l WHERE l.comment_id = c.id)');
        $stmt->execute([$type]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
