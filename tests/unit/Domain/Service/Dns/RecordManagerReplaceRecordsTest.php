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

namespace Poweradmin\Tests\Unit\Domain\Service\Dns;

use PDO;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Dns\RecordManager;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\DnsRecordValidationServiceInterface;
use Poweradmin\Domain\Service\PermissionService;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use ReflectionProperty;

/**
 * An RRset replace in API mode runs the delete checks of deleteRecord() for every stored
 * record before the one backend write, and logs the deletes only once that write succeeds.
 */
class RecordManagerReplaceRecordsTest extends TestCase
{
    private string $zoneType = 'NATIVE';
    /** @var list<int|string> */
    private array $loggedDeletes = [];
    /** @var list<int|string> */
    private array $backendDeletes = [];

    protected function tearDown(): void
    {
        $_SESSION = [];
        (new ReflectionProperty(Permission::class, 'permissionService'))->setValue(null, null);
    }

    public function testEveryRecordIsCheckedBeforeTheWriteAndTheDeletesAreLoggedAfterIt(): void
    {
        $written = false;
        $result = $this->manager()->replaceRecords([1, 2], function () use (&$written): array {
            $written = true;
            return ['id-a'];
        });

        $this->assertTrue($written);
        $this->assertSame(['ids' => ['id-a'], 'refused' => null], $result);
        $this->assertSame([1, 2], $this->loggedDeletes);
        $this->assertSame([], $this->backendDeletes);
    }

    public function testARecordThatCannotBeFoundStopsTheWrite(): void
    {
        $result = $this->manager()->replaceRecords([1, 99], fn(): array => $this->fail('nothing may be written'));

        $this->assertSame(['ids' => null, 'refused' => 99], $result);
        $this->assertSame([], $this->loggedDeletes);
    }

    public function testARecordOfAReadOnlyZoneStopsTheWrite(): void
    {
        $this->zoneType = 'SLAVE';

        $result = $this->manager()->replaceRecords([1], fn(): array => $this->fail('nothing may be written'));

        $this->assertSame(['ids' => null, 'refused' => 1], $result);
    }

    public function testARefusedWriteLogsNoDeletes(): void
    {
        $result = $this->manager()->replaceRecords([1, 2], fn(): ?array => null);

        $this->assertSame(['ids' => null, 'refused' => null], $result);
        $this->assertSame([], $this->loggedDeletes);
    }

    public function testDeleteRecordStillDeletesAndLogs(): void
    {
        $manager = $this->manager();

        $this->assertTrue($manager->deleteRecord(1));
        $this->assertFalse($manager->deleteRecord(99));
        $this->assertSame([1], $this->backendDeletes);
        $this->assertSame([1], $this->loggedDeletes);
    }

    private function manager(): RecordManager
    {
        $_SESSION['userid'] = 9;
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('hasPermission')->willReturn(true);
        (new ReflectionProperty(Permission::class, 'permissionService'))->setValue(null, $permissions);

        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER)');
        $db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER, owner INTEGER NULL, comment TEXT, zone_templ_id INTEGER)');
        $db->exec('CREATE TABLE zones_groups (id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER, group_id INTEGER)');
        $db->exec('CREATE TABLE user_group_members (user_id INTEGER, group_id INTEGER)');
        $db->exec("INSERT INTO records VALUES (1, 5, 'www.example.com', 'A', '192.0.2.1', 300, 0, 0), (2, 5, 'www.example.com', 'A', '192.0.2.2', 300, 0, 0)");

        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainType')->willReturnCallback(fn(): string => $this->zoneType);
        $domains->method('getDomainNameById')->willReturn('example.com');

        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn(false);
        $backend->method('deleteRecord')->willReturnCallback(function (int|string $rid): bool {
            $this->backendDeletes[] = $rid;
            return true;
        });

        $changeLogger = $this->createMock(RecordChangeLogger::class);
        $changeLogger->method('logRecordDelete')->willReturnCallback(function (array $before): void {
            $this->loggedDeletes[] = $before['id'];
        });

        $manager = new RecordManager(
            $db,
            $this->createMock(ConfigurationManager::class),
            $this->createMock(DnsRecordValidationServiceInterface::class),
            $this->createMock(SOARecordManagerInterface::class),
            $domains,
            $backend,
            null,
            $changeLogger
        );
        (new ReflectionProperty(RecordManager::class, 'permissionService'))->setValue($manager, $permissions);

        return $manager;
    }
}
