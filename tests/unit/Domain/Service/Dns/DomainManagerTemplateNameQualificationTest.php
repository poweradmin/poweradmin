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

use PDO;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Dns\DomainManager;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use ReflectionClass;
use TestHelpers\SqliteIntegrationTestCase;

/**
 * A template record name without a [ZONE] placeholder has to be qualified with
 * the zone when the template is applied, otherwise "www" is stored as the bare
 * label instead of "www.example.com".
 */
class DomainManagerTemplateNameQualificationTest extends SqliteIntegrationTestCase
{
    private const ZONE_ID = 555;
    private const TEMPLATE_ID = 9;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db->exec("CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_templ_id INTEGER NOT NULL DEFAULT 0)");
        $this->db->exec("CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER DEFAULT 0)");
        $this->db->exec("CREATE TABLE comments (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, modified_at INTEGER, account TEXT, comment TEXT)");
        $this->db->exec("CREATE TABLE record_comment_links (record_id TEXT PRIMARY KEY, comment_id INTEGER UNIQUE)");
        $this->db->exec("CREATE TABLE records_zone_templ (id INTEGER PRIMARY KEY, domain_id INTEGER NOT NULL, record_id INTEGER, zone_templ_id INTEGER)");
        $this->db->exec("CREATE TABLE records_zone_templ_api (id INTEGER PRIMARY KEY, domain_id INTEGER NOT NULL, record_id TEXT, zone_templ_id INTEGER)");
        $this->db->exec("CREATE TABLE zone_templ_records (id INTEGER PRIMARY KEY, zone_templ_id INTEGER NOT NULL, name TEXT NOT NULL, type TEXT NOT NULL, content TEXT NOT NULL, ttl INTEGER NOT NULL, prio INTEGER NOT NULL)");
        $this->db->exec("CREATE TABLE zone_templ (id INTEGER PRIMARY KEY, name TEXT, descr TEXT, owner INTEGER)");
        $this->db->exec("CREATE TABLE zone_template_sync (id INTEGER PRIMARY KEY, zone_id INTEGER NOT NULL, zone_templ_id INTEGER, needs_sync INTEGER DEFAULT 0, last_synced TEXT, template_last_modified TEXT)");

        $this->db->exec("INSERT INTO zones (id, domain_id, owner, zone_templ_id) VALUES (1, " . self::ZONE_ID . ", " . self::ADMIN_USER_ID . ", 0)");
        $this->db->exec("INSERT INTO zone_templ (id, name, descr, owner) VALUES (" . self::TEMPLATE_ID . ", 'tpl', '', " . self::ADMIN_USER_ID . ")");
        $this->db->exec("INSERT INTO zone_templ_records (zone_templ_id, name, type, content, ttl, prio) VALUES (" . self::TEMPLATE_ID . ", 'www', 'A', '192.0.2.10', 300, 0)");
        $this->db->exec("INSERT INTO zone_templ_records (zone_templ_id, name, type, content, ttl, prio) VALUES (" . self::TEMPLATE_ID . ", '[ZONE]', 'TXT', '\"v=spf1 -all\"', 300, 0)");
        $this->db->exec("INSERT INTO zone_templ_records (zone_templ_id, name, type, content, ttl, prio) VALUES (" . self::TEMPLATE_ID . ", 'ftp.[ZONE]', 'CNAME', 'www.[ZONE]', 300, 0)");
    }

    #[RunInSeparateProcess]
    public function testTemplateRecordNamesAreQualifiedWithTheZone(): void
    {
        $this->makeDomainManager()->updateZoneRecords('sqlite', 3600, self::ZONE_ID, self::TEMPLATE_ID);

        $stmt = $this->db->query("SELECT name, type FROM records WHERE domain_id = " . self::ZONE_ID . " ORDER BY type");
        $written = $stmt->fetchAll(PDO::FETCH_NUM);

        $this->assertSame([
            ['www.example.com', 'A'],
            ['ftp.example.com', 'CNAME'],
            ['example.com', 'TXT'],
        ], $written);
    }

    #[RunInSeparateProcess]
    public function testAMixedCaseTemplateNameIsWrittenLowercase(): void
    {
        // The name lookups compare against the stored name, so it is stored lowercase
        $this->db->exec("DELETE FROM zone_templ_records");
        $this->db->exec("INSERT INTO zone_templ_records (zone_templ_id, name, type, content, ttl, prio) VALUES (" . self::TEMPLATE_ID . ", 'WWW.[ZONE]', 'A', '192.0.2.10', 300, 0)");
        $this->db->exec("INSERT INTO zone_templ_records (zone_templ_id, name, type, content, ttl, prio) VALUES (" . self::TEMPLATE_ID . ", 'Mail', 'A', '192.0.2.11', 300, 0)");

        $this->makeDomainManager()->updateZoneRecords('sqlite', 3600, self::ZONE_ID, self::TEMPLATE_ID);

        $stmt = $this->db->query("SELECT name FROM records WHERE domain_id = " . self::ZONE_ID . " ORDER BY name");

        $this->assertSame(['mail.example.com', 'www.example.com'], $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    #[RunInSeparateProcess]
    public function testReplacingTheSoaDropsTheOldSoasCommentLink(): void
    {
        $this->db->exec("INSERT INTO records (id, domain_id, name, type, content, ttl, prio) VALUES (77, " . self::ZONE_ID . ", 'example.com', 'SOA', 'ns1.example.com. h.example.com. 1 2 3 4 5', 300, 0)");
        $this->db->exec("INSERT INTO comments (id, comment) VALUES (700, 'old soa')");
        $this->db->exec("INSERT INTO record_comment_links (record_id, comment_id) VALUES ('77', 700)");
        $this->db->exec("INSERT INTO zone_templ_records (zone_templ_id, name, type, content, ttl, prio) VALUES (" . self::TEMPLATE_ID . ", '[ZONE]', 'SOA', 'ns1.example.com. h.example.com. 9 2 3 4 5', 300, 0)");

        $this->makeDomainManager()->updateZoneRecords('sqlite', 3600, self::ZONE_ID, self::TEMPLATE_ID);

        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM records WHERE id = 77")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM record_comment_links WHERE record_id = '77'")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM comments WHERE id = 700")->fetchColumn());
    }

    public function testReapplyingTheTemplateDropsTheCommentsOfTheRecordsItRemoves(): void
    {
        $this->db->exec("INSERT INTO records (id, domain_id, name, type, content, ttl, prio) VALUES (50, " . self::ZONE_ID . ", 'www.example.com', 'A', '192.0.2.1', 300, 0)");
        $this->db->exec("INSERT INTO records (id, domain_id, name, type, content, ttl, prio) VALUES (51, " . self::ZONE_ID . ", 'mail.example.com', 'A', '192.0.2.2', 300, 0)");
        $this->db->exec("INSERT INTO records_zone_templ (domain_id, record_id, zone_templ_id) VALUES (" . self::ZONE_ID . ", 50, " . self::TEMPLATE_ID . ")");
        $this->db->exec("INSERT INTO comments (id, comment) VALUES (500, 'template www')");
        $this->db->exec("INSERT INTO comments (id, comment) VALUES (510, 'own mail')");
        $this->db->exec("INSERT INTO record_comment_links (record_id, comment_id) VALUES ('50', 500)");
        $this->db->exec("INSERT INTO record_comment_links (record_id, comment_id) VALUES ('51', 510)");

        $this->makeDomainManager()->updateZoneRecords('sqlite', 3600, self::ZONE_ID, self::TEMPLATE_ID);

        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM record_comment_links WHERE record_id = '50'")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM comments WHERE id = 500")->fetchColumn());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM record_comment_links WHERE record_id = '51'")->fetchColumn());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM comments WHERE id = 510")->fetchColumn());
    }

    #[RunInSeparateProcess]
    public function testATemplateTargetIsLoggedDottedOnTheApiBackend(): void
    {
        $this->assertSame(['1 svc.example.com. alpn=h2'], $this->contentsLoggedForAnSvcbTemplate(true));
    }

    #[RunInSeparateProcess]
    public function testATemplateTargetIsLoggedAsTypedInSqlMode(): void
    {
        $this->assertSame(['1 svc.example.com alpn=h2'], $this->contentsLoggedForAnSvcbTemplate(false));
    }

    /** @return list<string> */
    private function contentsLoggedForAnSvcbTemplate(bool $apiBackend): array
    {
        $this->db->exec("DELETE FROM zone_templ_records");
        $this->db->exec("INSERT INTO zone_templ_records (zone_templ_id, name, type, content, ttl, prio) VALUES (" . self::TEMPLATE_ID . ", 'www', 'SVCB', '1 svc.[ZONE] alpn=h2', 300, 0)");
        $backend = $this->dnsBackendStub($apiBackend);
        $backend->method('addRecordGetId')->willReturn('new-id');
        $logged = [];
        $changeLogger = $this->createMock(RecordChangeLogger::class);
        $changeLogger->method('logRecordCreate')->willReturnCallback(function (array $record) use (&$logged): void {
            $logged[] = $record['content'];
        });

        $this->makeDomainManager($backend, $changeLogger)->updateZoneRecords('sqlite', 3600, self::ZONE_ID, self::TEMPLATE_ID);

        return $logged;
    }

    private function makeDomainManager(?DnsBackendProvider $backend = null, ?RecordChangeLogger $changeLogger = null): DomainManager
    {
        $config = $this->primeConfig();
        $soa = $this->createMock(SOARecordManagerInterface::class);
        $soa->method('getSOARecord')->willReturn('');
        $repo = $this->createMock(DomainRepositoryInterface::class);
        $repo->method('getDomainType')->willReturn('MASTER');
        $repo->method('getDomainNameById')->willReturn('example.com');
        $changeLogger ??= $this->createMock(RecordChangeLogger::class);

        return new DomainManager(
            $this->db,
            $config,
            $soa,
            $repo,
            $backend ?? $this->dnsBackendStub(false),
            null,
            $changeLogger
        );
    }

    private function primeConfig(): ConfigurationManager
    {
        $config = ConfigurationManager::getInstance();
        $reflection = new ReflectionClass(ConfigurationManager::class);
        $settingsProperty = $reflection->getProperty('settings');
        $initializedProperty = $reflection->getProperty('initialized');

        $settingsProperty->setValue($config, [
            'database' => ['type' => 'sqlite', 'pdns_db_name' => ''],
            'dns' => [
                'ttl' => 3600,
                'ns1' => 'ns1.example.com', 'ns2' => 'ns2.example.com', 'ns3' => '', 'ns4' => '',
                'hostmaster' => 'hostmaster.example.com',
                'soa_refresh' => 28800, 'soa_retry' => 7200, 'soa_expire' => 604800, 'soa_minimum' => 86400,
            ],
        ]);
        $initializedProperty->setValue($config, true);

        return $config;
    }
}
