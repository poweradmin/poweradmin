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
use Poweradmin\Domain\Error\ApiErrorException;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Dns\DomainManager;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\ValueObject\RecordIdentifier;
use Poweradmin\Infrastructure\Api\HttpClient;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use ReflectionClass;
use TestHelpers\SqliteIntegrationTestCase;

/**
 * Applying a template in API mode writes nothing when the zone cannot be read, and keeps
 * the link to a record PowerDNS refused to delete.
 */
class DomainManagerTemplateApiReadTest extends SqliteIntegrationTestCase
{
    private const ZONE_ID = 555;
    private const OLD_TEMPLATE_ID = 4;
    private const TEMPLATE_ID = 9;

    /** @var array<string, array{ttl: int, records: list<array{content: string, disabled: bool}>}> */
    private array $rrsets = [];
    /** @var list<array<mixed>> */
    private array $patches = [];
    private bool $readsFail = false;
    private bool $deletesFail = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db->exec("CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_templ_id INTEGER NOT NULL DEFAULT 0, zone_name TEXT, zone_type TEXT, zone_master TEXT)");
        $this->db->exec("CREATE TABLE zones_groups (id INTEGER PRIMARY KEY, domain_id INTEGER NOT NULL, group_id INTEGER NOT NULL)");
        $this->db->exec("CREATE TABLE records_zone_templ_api (id INTEGER PRIMARY KEY, domain_id INTEGER NOT NULL, record_id TEXT, zone_templ_id INTEGER)");
        $this->db->exec("CREATE TABLE zone_templ_records (id INTEGER PRIMARY KEY, zone_templ_id INTEGER NOT NULL, name TEXT NOT NULL, type TEXT NOT NULL, content TEXT NOT NULL, ttl INTEGER NOT NULL, prio INTEGER NOT NULL)");
        $this->db->exec("CREATE TABLE zone_templ (id INTEGER PRIMARY KEY, name TEXT, descr TEXT, owner INTEGER)");
        $this->db->exec("CREATE TABLE zone_template_sync (id INTEGER PRIMARY KEY, zone_id INTEGER NOT NULL, zone_templ_id INTEGER, needs_sync INTEGER DEFAULT 0, last_synced TEXT, template_last_modified TEXT)");

        $this->db->exec("INSERT INTO perm_items (id, name) VALUES (42, 'zone_master_add')");
        $this->db->exec("INSERT INTO perm_templ_items (templ_id, perm_id) VALUES (" . self::ADMIN_PERM_TEMPL_ID . ", 42)");
        $this->db->exec("INSERT INTO zone_templ (id, name, descr, owner) VALUES (" . self::TEMPLATE_ID . ", 'tpl', '', 0)");
        $this->db->exec("INSERT INTO zones (id, domain_id, owner, zone_templ_id, zone_name, zone_type) VALUES (1, " . self::ZONE_ID . ", " . self::ADMIN_USER_ID . ", " . self::OLD_TEMPLATE_ID . ", 'example.com', 'MASTER')");

        $this->rrsets = ['old.example.com.|A' => ['ttl' => 3600, 'records' => [['content' => '192.0.2.1', 'disabled' => false]]]];
        $this->link('old.example.com', 'A', '192.0.2.1');
    }

    #[RunInSeparateProcess]
    public function testAFailedZoneReadChangesNothing(): void
    {
        $this->templateRecord('mail', 'A', '192.0.2.20');
        $this->readsFail = true;

        $this->assertFalse($this->apply(self::TEMPLATE_ID));
        $this->assertSame([], $this->patches);
        $this->assertSame(1, $this->linkCount('old.example.com', 'A', '192.0.2.1'));
        $this->assertSame(self::OLD_TEMPLATE_ID, $this->storedTemplateId());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM zone_template_sync")->fetchColumn());
    }

    #[RunInSeparateProcess]
    public function testARefusedDeleteKeepsItsLinkWithoutWritingTheRecordTwice(): void
    {
        $this->templateRecord('old', 'A', '192.0.2.1');
        $this->templateRecord('mail', 'A', '192.0.2.20');
        $this->deletesFail = true;

        $this->assertTrue($this->apply(self::TEMPLATE_ID));
        $this->assertSame(1, $this->linkCount('old.example.com', 'A', '192.0.2.1'));
        $this->assertSame(1, $this->linkCount('mail.example.com', 'A', '192.0.2.20'));
        $this->assertCount(1, $this->rrsets['old.example.com.|A']['records']);
    }

    #[RunInSeparateProcess]
    public function testADeletedRecordNoLongerBlocksACname(): void
    {
        $this->templateRecord('old', 'CNAME', 'target.example.net');

        $this->assertTrue($this->apply(self::TEMPLATE_ID));
        $this->assertSame(['old.example.com.|CNAME'], array_keys($this->rrsets));
        $this->assertSame(0, $this->linkCount('old.example.com', 'A', '192.0.2.1'));
    }

    #[RunInSeparateProcess]
    public function testUnlinkingNeedsNoZoneRead(): void
    {
        $this->readsFail = true;

        $this->assertTrue($this->apply(0));
        $this->assertSame(0, $this->storedTemplateId());
    }

    private function apply(int $templateId): bool
    {
        $config = ConfigurationManager::getInstance();
        $reflection = new ReflectionClass(ConfigurationManager::class);
        $reflection->getProperty('settings')->setValue($config, [
            'database' => ['type' => 'sqlite', 'pdns_db_name' => ''],
            'dns' => [
                'ttl' => 3600, 'ns1' => 'ns1.example.com', 'ns2' => 'ns2.example.com', 'ns3' => '', 'ns4' => '',
                'hostmaster' => 'hostmaster.example.com', 'soa_refresh' => 28800, 'soa_retry' => 7200, 'soa_expire' => 604800, 'soa_minimum' => 86400,
            ],
        ]);
        $reflection->getProperty('initialized')->setValue($config, true);

        $http = $this->createMock(HttpClient::class);
        $http->method('makeRequest')->willReturnCallback(fn(string $method, string $endpoint, array $data = []): array => $this->respond($method, $data));
        $provider = new ApiDnsBackendProvider(new PowerdnsApiClient($http, 'localhost', null, '5.0.0'), $this->db, $config);

        $repo = $this->createMock(DomainRepositoryInterface::class);
        $repo->method('getDomainType')->willReturn('MASTER');
        $repo->method('getDomainNameById')->willReturn('example.com');
        $soa = $this->createMock(SOARecordManagerInterface::class);
        $soa->method('getSOARecord')->willReturn('');

        $manager = new DomainManager($this->db, $config, $soa, $repo, $provider, null, $this->createMock(RecordChangeLogger::class));

        return $manager->updateZoneRecords('sqlite', 3600, self::ZONE_ID, $templateId);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function respond(string $method, array $data): array
    {
        if ($method === 'GET') {
            if ($this->readsFail) {
                throw new ApiErrorException('timed out', 500);
            }
            $rrsets = [];
            foreach ($this->rrsets as $key => $rrset) {
                [$name, $type] = explode('|', $key);
                $rrsets[] = ['name' => $name, 'type' => $type] + $rrset;
            }
            return ['responseCode' => 200, 'data' => ['name' => 'example.com.', 'rrsets' => $rrsets]];
        }

        $this->patches[] = $data;
        foreach ($data['rrsets'] as $rrset) {
            $key = $rrset['name'] . '|' . $rrset['type'];
            if ($this->deletesFail && $rrset['changetype'] === 'DELETE') {
                return ['responseCode' => 422, 'data' => []];
            }
            if ($rrset['changetype'] === 'DELETE') {
                unset($this->rrsets[$key]);
            } else {
                $this->rrsets[$key] = ['ttl' => $rrset['ttl'], 'records' => $rrset['records']];
            }
        }

        return ['responseCode' => 204, 'data' => []];
    }

    private function link(string $name, string $type, string $content): void
    {
        $stmt = $this->db->prepare("INSERT INTO records_zone_templ_api (domain_id, record_id, zone_templ_id) VALUES (:zone, :record, :templ)");
        $stmt->execute([':zone' => self::ZONE_ID, ':record' => RecordIdentifier::encode('example.com', $name, $type, $content, 0), ':templ' => self::TEMPLATE_ID]);
    }

    private function linkCount(string $name, string $type, string $content): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM records_zone_templ_api WHERE record_id = :record");
        $stmt->execute([':record' => RecordIdentifier::encode('example.com', $name, $type, $content, 0)]);
        return (int)$stmt->fetchColumn();
    }

    private function storedTemplateId(): int
    {
        return (int)$this->db->query("SELECT zone_templ_id FROM zones WHERE domain_id = " . self::ZONE_ID)->fetchColumn();
    }

    private function templateRecord(string $name, string $type, string $content): void
    {
        $stmt = $this->db->prepare("INSERT INTO zone_templ_records (zone_templ_id, name, type, content, ttl, prio) VALUES (:templ, :name, :type, :content, 300, 0)");
        $stmt->execute([':templ' => self::TEMPLATE_ID, ':name' => $name, ':type' => $type, ':content' => $content]);
    }
}
