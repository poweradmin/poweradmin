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

namespace Poweradmin\Tests\Unit\Application\Controller\Api\V2;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Poweradmin\Application\Controller\Api\AbstractApiController;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Controller\Api\V2\ZonesRecordsBulkController;
use Poweradmin\Application\Controller\Api\V2\ZonesRecordsController;
use Poweradmin\Application\Controller\Api\V2\ZonesRRSetsController;
use Poweradmin\Application\Service\RepositoryFactory;
use Poweradmin\BaseController;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\ReverseTtlResolver;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use TestHelpers\SqliteIntegrationTestCase;

/**
 * A record created through the v2 API is logged the way PowerDNS stores it: with the
 * target dot on the API backend, as submitted in SQL mode.
 */
class ZonesNewRecordChangeLogTest extends SqliteIntegrationTestCase
{
    private const ZONE_ID = 7;
    private const SUBMITTED = '10 l64.example.com';

    protected function setUp(): void
    {
        parent::setUp();

        $this->db->exec('CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT, type TEXT)');
        $this->db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_name TEXT, zone_type TEXT, zone_master TEXT, comment TEXT, zone_templ_id INTEGER NOT NULL DEFAULT 0)');
        $this->db->exec("INSERT INTO zones (id, domain_id, owner, zone_name, zone_type) VALUES (7, 7, 1, 'example.com', 'MASTER')");
        $this->db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER DEFAULT 0)');
        $this->db->exec("INSERT INTO domains (id, name, type) VALUES (7, 'example.com', 'MASTER')");
    }

    /** @return array<string, array{class-string<PublicApiController>, string}> */
    public static function writePaths(): array
    {
        return [
            'single record' => [ZonesRecordsController::class, 'createRecord'],
            'bulk' => [ZonesRecordsBulkController::class, 'performCreateOperation'],
            'RRset' => [ZonesRRSetsController::class, 'replaceRRSet'],
        ];
    }

    /** @param class-string<PublicApiController> $class */
    #[DataProvider('writePaths')]
    #[RunInSeparateProcess]
    public function testTheApiBackendLogsTheDottedTarget(string $class, string $method): void
    {
        $this->assertSame([self::SUBMITTED . '.'], $this->loggedContents($class, $method, true));
    }

    /** @param class-string<PublicApiController> $class */
    #[DataProvider('writePaths')]
    #[RunInSeparateProcess]
    public function testSqlModeLogsTheTargetAsSubmitted(string $class, string $method): void
    {
        $this->assertSame([self::SUBMITTED], $this->loggedContents($class, $method, false));
    }

    /**
     * @param class-string<PublicApiController> $class
     * @return list<string>
     */
    private function loggedContents(string $class, string $method, bool $apiBackend): array
    {
        $backend = $this->createMock($apiBackend ? ApiDnsBackendProvider::class : SqlDnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn($apiBackend);
        $backend->method('getZoneNameById')->willReturn('example.com');
        $backend->method('searchDnsData')->willReturn(['zones' => [], 'records' => []]);
        if ($apiBackend) {
            $backend->method('readRecordsByName')->willReturn([]);
        }
        $backend->method('createRecordAtomic')->willReturn($apiBackend ? 'new-id' : 11);
        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainNameById')->willReturn('example.com');
        $factory = $this->createMock(RepositoryFactory::class);
        $factory->method('createDomainRepository')->willReturn($domains);
        $zones = $this->createMock(ZoneRepositoryInterface::class);
        $zones->method('getZoneById')->willReturn(['id' => self::ZONE_ID, 'name' => 'example.com', 'type' => 'MASTER']);
        $permissions = $this->createMock(ApiPermissionService::class);
        $permissions->method('canEditZoneContent')->willReturn(true);
        $permissions->method('canEditZoneRecord')->willReturn(true);
        $manager = $this->createMock(RecordManagerInterface::class);
        $manager->method('replaceRecords')->willReturn(['refused' => null, 'ids' => ['new-id']]);
        $ttl = $this->createMock(ReverseTtlResolver::class);
        $ttl->method('resolveTtlForType')->willReturn(3600);
        $logged = [];
        $changeLogger = $this->createMock(RecordChangeLogger::class);
        $changeLogger->method('logRecordCreate')->willReturnCallback(function (array $record) use (&$logged): void {
            $logged[] = $record['content'];
        });

        $controller = $this->getMockBuilder($class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getRepositoryFactory', 'returnJsonResponse'])
            ->getMock();
        $controller->method('getRepositoryFactory')->willReturn($factory);
        $controller->method('returnJsonResponse')->willReturnCallback(static fn($data, int $status = 200): JsonResponse => new JsonResponse($data, $status));

        $operation = ['name' => 'www', 'type' => 'LP', 'content' => self::SUBMITTED, 'ttl' => 3600];
        $body = $operation + ['records' => [['content' => self::SUBMITTED]]];
        $this->set($controller, BaseController::class, 'db', $this->db);
        $this->set($controller, BaseController::class, 'config', $this->primeConfig());
        $this->set($controller, AbstractApiController::class, 'request', Request::create('/', 'POST', [], [], [], [], json_encode($body, JSON_THROW_ON_ERROR)));
        $this->set($controller, PublicApiController::class, 'logger', new NullLogger());
        $this->set($controller, PublicApiController::class, 'pathParameters', ['id' => (string)self::ZONE_ID]);
        $this->set($controller, PublicApiController::class, 'authenticatedUserId', self::ADMIN_USER_ID);
        $services = [
            'backendProvider' => $backend,
            'zoneRepository' => $zones,
            'recordRepository' => $this->createMock(RecordRepositoryInterface::class),
            'permissionService' => $permissions,
            'recordManager' => $manager,
            'soaRecordManager' => $this->createMock(SOARecordManagerInterface::class),
            'reverseTtlResolver' => $ttl,
            'changeLogger' => $changeLogger,
            'auditLogger' => $this->createMock(LegacyLogger::class),
            'ipAddressRetriever' => $this->createMock(IpAddressRetriever::class),
        ];
        foreach ($services as $property => $value) {
            $this->set($controller, $class, $property, $value);
        }

        $arguments = $class === ZonesRecordsBulkController::class ? [self::ZONE_ID, $operation, 'MASTER', 'example.com'] : [];
        $result = (new ReflectionMethod($class, $method))->invoke($controller, ...$arguments);
        if ($result instanceof JsonResponse) {
            $this->assertLessThan(300, $result->getStatusCode(), (string)$result->getContent());
        }

        return $logged;
    }

    private function set(object $object, string $class, string $property, mixed $value): void
    {
        (new ReflectionProperty($class, $property))->setValue($object, $value);
    }

    private function primeConfig(): ConfigurationManager
    {
        $config = ConfigurationManager::getInstance();
        $reflection = new ReflectionClass(ConfigurationManager::class);
        $reflection->getProperty('settings')->setValue($config, [
            'database' => ['type' => 'sqlite', 'pdns_db_name' => ''],
            'dns' => ['hostmaster' => 'hostmaster.example.com', 'ttl' => 3600],
        ]);
        $reflection->getProperty('initialized')->setValue($config, true);

        return $config;
    }
}
