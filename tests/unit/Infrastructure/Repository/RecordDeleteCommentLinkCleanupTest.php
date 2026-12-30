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

namespace Poweradmin\Tests\Unit\Infrastructure\Repository;

use PDO;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Database\TableNameService;
use Poweradmin\Domain\Port\BackendCapabilitiesInterface;
use Poweradmin\Domain\Service\Dns\DefaultSoaBuilder;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Infrastructure\Repository\DbTemplateRecordLinkRepository;
use Poweradmin\Infrastructure\Repository\SqlDynamicDnsRepository;
use Poweradmin\Infrastructure\Service\Consistency\SqlConsistencyChecks;
use Poweradmin\Infrastructure\Service\Consistency\ZoneOwnerRepair;
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use TestHelpers\FakeConfiguration;

/**
 * SQLite reuses record ids, so a record_comment_links row left behind by a delete
 * would attach an unrelated comment to the next record that gets the same id.
 */
class RecordDeleteCommentLinkCleanupTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (
            [
                "CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT, type TEXT, master TEXT, account TEXT, catalog TEXT)",
                "CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER DEFAULT 0)",
                "CREATE TABLE record_comment_links (record_id TEXT PRIMARY KEY, comment_id INTEGER UNIQUE)",
                "CREATE TABLE comments (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, modified_at INTEGER, account TEXT, comment TEXT)",
                "CREATE TABLE domainmetadata (id INTEGER PRIMARY KEY, domain_id INTEGER, kind TEXT, content TEXT)",
                "CREATE TABLE cryptokeys (id INTEGER PRIMARY KEY, domain_id INTEGER, flags INTEGER, active INTEGER, content TEXT)",
                "CREATE TABLE records_zone_templ (id INTEGER PRIMARY KEY, domain_id INTEGER, record_id INTEGER, zone_templ_id INTEGER)",
                "CREATE TABLE records_zone_templ_api (id INTEGER PRIMARY KEY, domain_id INTEGER, record_id TEXT, zone_templ_id INTEGER)",
                "CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_templ_id INTEGER DEFAULT 0)",
                "CREATE TABLE zones_groups (id INTEGER PRIMARY KEY, domain_id INTEGER, group_id INTEGER)",
                "CREATE TABLE api_key_zones (api_key_id INTEGER, zone_id INTEGER)",
                "INSERT INTO domains (id, name, type) VALUES (1, 'a.example', 'NATIVE')",
                "INSERT INTO records (id, domain_id, name, type, content) VALUES
                    (10, 1, 'a.example', 'SOA', 'ns. h. 1 2 3 4 5'),
                    (11, 1, 'a.example', 'SOA', 'ns. h. 2 2 3 4 5'),
                    (12, 1, 'www.a.example', 'A', '192.0.2.1')",
                "INSERT INTO records (id, domain_id, name, type, content) VALUES (13, 1, 'www.a.example', 'A', '192.0.2.2')",
                "INSERT INTO comments (id, domain_id, name, type, comment) VALUES
                    (100, 1, 'a.example', 'SOA', 'c10'),
                    (101, 1, 'a.example', 'SOA', 'c11'),
                    (102, 1, 'www.a.example', 'A', 'c12'),
                    (103, 1, 'www.a.example', 'A', 'c13')",
                "INSERT INTO record_comment_links (record_id, comment_id) VALUES ('10', 100), ('11', 101), ('12', 102), ('13', 103)",
            ] as $sql
        ) {
            $this->db->exec($sql);
        }
    }

    /** @return string[] */
    private function links(): array
    {
        return $this->db->query("SELECT record_id FROM record_comment_links ORDER BY record_id")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return int[] */
    private function templateLinks(): array
    {
        return array_map('intval', $this->db->query("SELECT record_id FROM records_zone_templ ORDER BY record_id")->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return string[] */
    private function comments(): array
    {
        return $this->db->query("SELECT comment FROM comments ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testDynamicDnsDeleteDropsTheLink(): void
    {
        $repo = new SqlDynamicDnsRepository($this->db, $this->createMock(SOARecordManagerInterface::class), 'records', 'domains');
        $repo->deleteDnsRecord(12);

        $this->assertSame(['10', '11', '13'], $this->links());
        $this->assertSame(['c10', 'c11', 'c13'], $this->comments());
    }

    public function testDynamicDnsInsertReturnsTheNewRecordId(): void
    {
        $repo = new SqlDynamicDnsRepository($this->db, $this->createMock(SOARecordManagerInterface::class), 'records', 'domains');

        $id = $repo->insertDnsRecord(1, new \Poweradmin\Domain\ValueObject\HostnameValue('www.a.example'), 'A', '192.0.2.77');

        $this->assertSame('192.0.2.77', $this->db->query("SELECT content FROM records WHERE id = " . (int)$id)->fetchColumn());
    }

    public function testDynamicDnsWritesInAnAtomicBlockAreRolledBackTogether(): void
    {
        $repo = new SqlDynamicDnsRepository($this->db, $this->createMock(SOARecordManagerInterface::class), 'records', 'domains');
        $hostname = new \Poweradmin\Domain\ValueObject\HostnameValue('www.a.example');

        $this->expectException(\RuntimeException::class);
        try {
            $repo->atomically(function () use ($repo, $hostname): void {
                $repo->insertDnsRecord(1, $hostname, 'A', '192.0.2.50');
                $repo->deleteDnsRecord(12);
                throw new \RuntimeException('second write failed');
            });
        } finally {
            $contents = $this->db->query("SELECT content FROM records WHERE type = 'A' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
            $this->assertSame(['192.0.2.1', '192.0.2.2'], $contents);
        }
    }

    public function testBackendProviderDeleteDropsTheLink(): void
    {
        $provider = new SqlDnsBackendProvider($this->db, new FakeConfiguration(['database' => ['type' => 'sqlite', 'pdns_db_name' => '']]));
        $provider->deleteRecord(12);

        $this->assertSame(['10', '11', '13'], $this->links());
        $this->assertSame(['c10', 'c11', 'c13'], $this->comments());
    }

    public function testTemplateSoaRemovalDropsTheLinks(): void
    {
        $this->templateRepository()->removeSoaRecords(1);

        $this->assertSame(['12', '13'], $this->links());
        $this->assertSame(['c12', 'c13'], $this->comments());
    }

    public function testConsistencyDeletesDropTheLinks(): void
    {
        $checks = $this->consistency();
        $this->assertTrue($checks->fixDuplicateSOA(1));
        $this->assertSame(['10', '12', '13'], $this->links());
        $this->assertSame(['c10', 'c12', 'c13'], $this->comments());

        $this->db->exec("UPDATE domains SET type = 'SLAVE' WHERE id = 1");
        $this->assertTrue($checks->deleteSlaveZone(1));
        $this->assertSame([], $this->links());
        $this->assertSame([], $this->comments());
    }

    public function testOrphanedRecordDeleteDropsTheLink(): void
    {
        $this->db->exec("INSERT INTO records (id, domain_id, name, type, content) VALUES (20, 99, 'x.gone', 'A', '192.0.2.9')");
        $this->db->exec("INSERT INTO record_comment_links (record_id, comment_id) VALUES ('20', 120)");

        $this->assertTrue($this->consistency()->deleteOrphanedRecord(20));
        $this->assertSame(['10', '11', '12', '13'], $this->links());
    }

    public function testRecordDeletesOutsideTheRecordManagerDropTheTemplateLink(): void
    {
        $this->db->exec("INSERT INTO records_zone_templ (domain_id, record_id, zone_templ_id) VALUES (1, 10, 7), (1, 11, 7), (1, 12, 7), (1, 13, 7)");

        $repo = new SqlDynamicDnsRepository($this->db, $this->createMock(SOARecordManagerInterface::class), 'records', 'domains');
        $repo->deleteDnsRecord(12);
        $this->assertSame([10, 11, 13], $this->templateLinks());

        $provider = new SqlDnsBackendProvider($this->db, new FakeConfiguration(['database' => ['type' => 'sqlite', 'pdns_db_name' => '']]));
        $provider->deleteRecord(13);
        $this->assertSame([10, 11], $this->templateLinks());

        $this->assertTrue($this->consistency()->fixDuplicateSOA(1));
        $this->assertSame([10], $this->templateLinks());

        $this->db->exec("INSERT INTO records (id, domain_id, name, type, content) VALUES (20, 99, 'x.gone', 'A', '192.0.2.9')");
        $this->db->exec("INSERT INTO records_zone_templ (domain_id, record_id, zone_templ_id) VALUES (99, 20, 7)");
        $this->assertTrue($this->consistency()->deleteOrphanedRecord(20));
        $this->assertSame([10], $this->templateLinks());

        $this->db->exec("INSERT INTO records_zone_templ (domain_id, record_id, zone_templ_id) VALUES (1, 10, 8)");
        $this->templateRepository()->removeSoaRecords(1);
        $this->assertSame([], $this->templateLinks());
    }

    public function testReapplyLeavesARecordOfAnotherZoneThatInheritedTheLinkedId(): void
    {
        $this->db->exec("INSERT INTO domains (id, name, type) VALUES (2, 'b.example', 'NATIVE')");
        $this->db->exec("INSERT INTO records (id, domain_id, name, type, content) VALUES (30, 2, 'www.b.example', 'A', '192.0.2.30'), (31, 1, 'own.a.example', 'A', '192.0.2.31')");
        // Zone 1 holds links to record 30 (now in zone 2) and to its own record 31
        $this->db->exec("INSERT INTO records_zone_templ (domain_id, record_id, zone_templ_id) VALUES (1, 30, 7), (1, 31, 7), (1, 99, 7)");

        $removed = $this->templateRepository()->removeLinkedRecords(1, 7);

        $this->assertSame([31], array_map(static fn(array $row): int => (int)$row['id'], $removed));
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM records WHERE id = 30")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM records WHERE id = 31")->fetchColumn());
        $this->assertSame([], $this->templateLinks());
    }

    public function testBackendProviderZoneDeleteDropsLinksAndComments(): void
    {
        $provider = new SqlDnsBackendProvider($this->db, new FakeConfiguration(['database' => ['type' => 'sqlite', 'pdns_db_name' => '']]));

        $this->assertTrue($provider->deleteZone(1, 'a.example'));
        $this->assertSame([], $this->links());
        $this->assertSame([], $this->comments());
    }

    private function templateRepository(): DbTemplateRecordLinkRepository
    {
        $backend = $this->createMock(BackendCapabilitiesInterface::class);
        $backend->method('recordIdsAreNumeric')->willReturn(true);

        return new DbTemplateRecordLinkRepository(
            $this->db,
            new FakeConfiguration(['database' => ['type' => 'sqlite', 'pdns_db_name' => '']]),
            $backend
        );
    }

    private function consistency(): SqlConsistencyChecks
    {
        $config = new FakeConfiguration();

        return new SqlConsistencyChecks($this->db, new TableNameService($config), new ZoneOwnerRepair($this->db), new DefaultSoaBuilder($config));
    }
}
