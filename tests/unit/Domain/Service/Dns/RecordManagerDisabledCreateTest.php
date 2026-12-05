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

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\MockObject\MockObject;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Dns\RecordManager;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\DnsRecord;
use Poweradmin\Domain\Service\DnsRecordValidationServiceInterface;
use Poweradmin\Domain\Service\Validation\ValidationResult;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use ReflectionClass;
use TestHelpers\SqliteIntegrationTestCase;

/**
 * A disabled record is created through the same checks as an enabled one and reaches the
 * backend's atomic write with its disabled flag and RRset comment.
 */
class RecordManagerDisabledCreateTest extends SqliteIntegrationTestCase
{
    private const COMMENT = ['content' => 'staged', 'account' => 'admin'];

    private SOARecordManagerInterface&MockObject $soa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER, owner INTEGER, comment TEXT, zone_templ_id INTEGER NOT NULL DEFAULT 0)');
        $this->db->exec('CREATE TABLE zones_groups (id INTEGER PRIMARY KEY, domain_id INTEGER NOT NULL, group_id INTEGER NOT NULL, created_at TEXT)');
        $this->db->exec("CREATE TABLE records (id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER NOT NULL DEFAULT 0, ordername TEXT, auth INTEGER DEFAULT 1)");
        $this->soa = $this->createMock(SOARecordManagerInterface::class);
    }

    #[RunInSeparateProcess]
    public function testADisabledRecordIsWrittenAtomicallyWithItsFlagAndComment(): void
    {
        $backend = $this->dnsBackendStub(false);
        $backend->expects($this->once())->method('createRecordAtomic')
            ->with(1, 'www.example.com', 'A', '192.0.2.1', 3600, 0, 1, self::COMMENT)
            ->willReturn(7);
        $backend->expects($this->never())->method('addRecordGetId');
        $this->soa->expects($this->once())->method('updateSOASerial');

        $this->assertSame(7, $this->manager($backend)->addRecordGetId(1, 'www.example.com', 'A', '192.0.2.1', 3600, 0, self::COMMENT, 1));
    }

    #[RunInSeparateProcess]
    public function testAnEnabledRecordUsesTheRegularInsert(): void
    {
        $backend = $this->dnsBackendStub(false);
        $backend->expects($this->once())->method('addRecordGetId')
            ->with(1, 'www.example.com', 'A', '192.0.2.1', 3600, 0, self::COMMENT)
            ->willReturn(8);
        $backend->expects($this->never())->method('createRecordAtomic');

        $this->assertSame(8, $this->manager($backend)->addRecordGetId(1, 'www.example.com', 'A', '192.0.2.1', 3600, 0, self::COMMENT));
    }

    #[RunInSeparateProcess]
    public function testAFailedWriteLeavesTheSerialAlone(): void
    {
        $backend = $this->dnsBackendStub(false);
        $backend->method('createRecordAtomic')->willReturn(null);
        $this->soa->expects($this->never())->method('updateSOASerial');

        $this->assertNull($this->manager($backend)->addRecordGetId(1, 'www.example.com', 'A', '192.0.2.1', 3600, 0, null, 1));
    }

    #[RunInSeparateProcess]
    public function testARefusedDisabledRecordIsNotWritten(): void
    {
        $backend = $this->dnsBackendStub(false);
        $backend->expects($this->never())->method('createRecordAtomic');
        $backend->expects($this->never())->method('addRecordGetId');

        $this->assertNull($this->manager($backend, false)->addRecordGetId(1, 'www.example.com', 'A', 'not-an-address', 3600, 0, null, 1));
    }

    public function testTheFacadePassesTheDisabledFlagOn(): void
    {
        $recordManager = $this->createMock(RecordManagerInterface::class);
        $recordManager->expects($this->once())->method('addRecordGetId')
            ->with(1, 'www.example.com', 'A', '192.0.2.1', 3600, 0, self::COMMENT, 1)
            ->willReturn(9);
        $facade = (new ReflectionClass(DnsRecord::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(DnsRecord::class, 'recordManager'))->setValue($facade, $recordManager);

        $this->assertSame(9, $facade->addRecordGetId(1, 'www.example.com', 'A', '192.0.2.1', 3600, 0, self::COMMENT, 1));
    }

    private function manager(DnsBackendProvider $backend, bool $valid = true): RecordManager
    {
        $domainRepository = $this->createMock(DomainRepositoryInterface::class);
        $domainRepository->method('getDomainType')->willReturn('MASTER');
        $domainRepository->method('getDomainNameById')->willReturn('example.com');

        $validation = $this->createMock(DnsRecordValidationServiceInterface::class);
        $validation->method('validateRecord')->willReturnCallback(
            fn ($rid, $zid, $type, $content, $name, $prio, $ttl) => $valid
                ? ValidationResult::success(['content' => $content, 'name' => $name, 'ttl' => $ttl, 'prio' => (int)$prio])
                : ValidationResult::failure('Invalid IPv4 address.')
        );

        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(fn (string $group, string $key, $default = null) => match ("$group.$key") {
            'database.type' => 'sqlite',
            'database.pdns_db_name' => '',
            'dns.ttl' => 3600,
            'dns.hostmaster' => 'hostmaster.example.com',
            default => $default,
        });

        return new RecordManager($this->db, $config, $validation, $this->soa, $domainRepository, $backend);
    }
}
