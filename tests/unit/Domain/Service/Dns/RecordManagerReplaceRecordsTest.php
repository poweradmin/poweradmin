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

use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Dns\RecordManager;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\DnsRecordValidationServiceInterface;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use TestHelpers\SqliteIntegrationTestCase;

/**
 * An RRset replace in API mode runs the delete checks of deleteRecord() for every stored
 * record before the one backend write, and writes nothing when one of them refuses.
 */
class RecordManagerReplaceRecordsTest extends SqliteIntegrationTestCase
{
    /** @var list<int|string> */
    private array $backendDeletes = [];

    public function testEveryRecordIsCheckedBeforeTheWrite(): void
    {
        $written = false;
        $result = $this->manager()->replaceRecords([1, 2], function () use (&$written): array {
            $written = true;
            return ['id-a'];
        });

        $this->assertTrue($written);
        $this->assertSame(['ids' => ['id-a'], 'refused' => null], $result);
        $this->assertSame([], $this->backendDeletes);
    }

    public function testARecordThatCannotBeFoundStopsTheWrite(): void
    {
        $result = $this->manager()->replaceRecords([1, 99], fn(): array => $this->fail('nothing may be written'));

        $this->assertSame(['ids' => null, 'refused' => 99], $result);
    }

    public function testARefusedWriteReturnsNoIds(): void
    {
        $this->assertSame(['ids' => null, 'refused' => null], $this->manager()->replaceRecords([1], fn(): ?array => null));
    }

    public function testDeleteRecordStillDeletes(): void
    {
        $manager = $this->manager();

        $this->assertTrue($manager->deleteRecord(1));
        $this->assertFalse($manager->deleteRecord(99));
        $this->assertSame([1], $this->backendDeletes);
    }

    private function manager(): RecordManager
    {
        $this->db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER)');
        $this->db->exec("INSERT INTO records VALUES (1, 5, 'www.example.com', 'A', '192.0.2.1', 300, 0, 0), (2, 5, 'www.example.com', 'A', '192.0.2.2', 300, 0, 0)");
        $this->db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER, owner INTEGER, comment TEXT, zone_templ_id INTEGER NOT NULL DEFAULT 0)');
        $this->db->exec('CREATE TABLE zones_groups (id INTEGER PRIMARY KEY, domain_id INTEGER NOT NULL, group_id INTEGER NOT NULL, created_at TEXT)');

        $backend = $this->dnsBackendStub(false);
        $backend->method('deleteRecord')->willReturnCallback(function (int|string $rid): bool {
            $this->backendDeletes[] = $rid;
            return true;
        });

        return new RecordManager(
            $this->db,
            $this->createMock(ConfigurationManager::class),
            $this->createMock(DnsRecordValidationServiceInterface::class),
            $this->createMock(SOARecordManagerInterface::class),
            $this->createMock(DomainRepositoryInterface::class),
            $backend
        );
    }
}
