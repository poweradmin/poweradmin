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

namespace Poweradmin\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Dns\RecordManager;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\DnsRecordValidationServiceInterface;
use Poweradmin\Domain\Service\Validation\ValidationResult;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use ReflectionClass;
use TestHelpers\SqliteIntegrationTestCase;

/**
 * The API backend stores SVCB, HTTPS, LP and MINFO names with a trailing dot that the validated
 * content lacks, so the change log must compare and show the stored form.
 */
class RecordManagerEditChangeLogTest extends SqliteIntegrationTestCase
{
    private const ZONE_ID = 2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_templ_id INTEGER NOT NULL DEFAULT 0)');
        $this->db->exec('CREATE TABLE zones_groups (id INTEGER PRIMARY KEY, domain_id INTEGER NOT NULL, group_id INTEGER NOT NULL)');
        $this->db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER DEFAULT 0)');
        $this->db->exec('CREATE TABLE log_record_changes (id INTEGER PRIMARY KEY, zone_id INTEGER, changeset_id INTEGER, record_id TEXT, action TEXT,
            user_id INTEGER, username TEXT, before_state TEXT, after_state TEXT, client_ip TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    }

    /** @return array<string, array{string, string, string}> */
    public static function dottedTargets(): array
    {
        return [
            'MINFO' => ['MINFO', 'admin.example.com. errors.example.com.', 'admin.example.com errors.example.com'],
            'LP' => ['LP', '10 l64.example.com.', '10 l64.example.com'],
            'SVCB' => ['SVCB', '1 svc.example.com. alpn=h2', '1 svc.example.com alpn=h2'],
        ];
    }

    #[DataProvider('dottedTargets')]
    #[RunInSeparateProcess]
    public function testAnUnchangedSaveIsNotLoggedOnTheApiBackend(string $type, string $stored, string $submitted): void
    {
        $this->assertSame([], $this->logOfEdit(true, $type, $stored, $submitted));
    }

    #[RunInSeparateProcess]
    public function testAChangedTargetIsLoggedDottedOnTheApiBackend(): void
    {
        $this->assertSame(['10 b.example.com.'], $this->logOfEdit(true, 'LP', '10 a.example.com.', '10 b.example.com'));
    }

    #[RunInSeparateProcess]
    public function testSqlModeLogsTheContentAsTyped(): void
    {
        $this->assertSame(['10 a.example.com'], $this->logOfEdit(false, 'LP', '10 a.example.com.', '10 a.example.com'));
    }

    #[DataProvider('dottedTargets')]
    #[RunInSeparateProcess]
    public function testANewRecordIsLoggedDottedOnTheApiBackend(string $type, string $stored, string $submitted): void
    {
        $this->assertSame([$stored, $stored], $this->logOfAdds(true, $type, $submitted));
    }

    #[RunInSeparateProcess]
    public function testSqlModeLogsANewRecordAsTyped(): void
    {
        $this->assertSame(['10 a.example.com', '10 a.example.com'], $this->logOfAdds(false, 'LP', '10 a.example.com'));
    }

    /** @return list<string> The logged content of a record added through each of the two add methods */
    private function logOfAdds(bool $apiBackend, string $type, string $submitted): array
    {
        $backend = $this->dnsBackendStub($apiBackend);
        $backend->expects($this->once())->method('addRecord')->willReturn(true);
        $backend->expects($this->once())->method('addRecordGetId')->willReturn(6);
        $manager = $this->manager($backend, $submitted);

        $this->assertTrue($manager->addRecord(self::ZONE_ID, 'www.example.com', $type, $submitted, 3600, 0));
        $this->assertSame(6, $manager->addRecordGetId(self::ZONE_ID, 'www.example.com', $type, $submitted, 3600, 0));

        return $this->loggedContents();
    }

    /** @return list<string> The after content of each logged edit */
    private function logOfEdit(bool $apiBackend, string $type, string $stored, string $submitted): array
    {
        $row = ['id' => 5, 'domain_id' => self::ZONE_ID, 'name' => 'www.example.com', 'type' => $type, 'content' => $stored, 'ttl' => 3600, 'prio' => 0, 'disabled' => 0];
        $this->db->prepare('INSERT INTO records (id, domain_id, name, type, content, ttl, prio, disabled) VALUES (:id, :domain_id, :name, :type, :content, :ttl, :prio, :disabled)')->execute($row);
        $backend = $this->dnsBackendStub($apiBackend);
        $backend->method('getRecordById')->willReturn($row);
        $backend->expects($this->once())->method('editRecord')->willReturn(true);

        $manager = $this->manager($backend, $submitted);
        $this->assertTrue($manager->editRecord(['rid' => 5, 'zid' => self::ZONE_ID, 'name' => 'www.example.com', 'type' => $type, 'content' => $submitted, 'ttl' => 3600, 'prio' => 0, 'disabled' => 0]));

        return $this->loggedContents();
    }

    private function manager(DnsBackendProvider $backend, string $submitted): RecordManager
    {
        $validation = $this->createMock(DnsRecordValidationServiceInterface::class);
        $validation->method('validateRecord')->willReturn(ValidationResult::success(['content' => $submitted, 'name' => 'www.example.com', 'ttl' => 3600, 'prio' => 0]));
        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainType')->willReturn('MASTER');
        $domains->method('getDomainNameById')->willReturn('example.com');

        return new RecordManager(
            $this->db,
            $this->primeConfig(),
            $validation,
            $this->createMock(SOARecordManagerInterface::class),
            $domains,
            $backend,
            null,
            new RecordChangeLogger($this->db)
        );
    }

    /** @return list<string> */
    private function loggedContents(): array
    {
        return array_map(
            static fn(string $after): string => json_decode($after, true, 512, JSON_THROW_ON_ERROR)['content'],
            $this->db->query('SELECT after_state FROM log_record_changes ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    private function primeConfig(): ConfigurationManager
    {
        $config = ConfigurationManager::getInstance();
        $reflection = new ReflectionClass(ConfigurationManager::class);
        $reflection->getProperty('settings')->setValue($config, [
            'database' => ['type' => 'sqlite', 'pdns_db_name' => ''],
            'dns' => ['hostmaster' => 'hostmaster.example.com', 'ttl' => 3600],
            'logging' => ['database_enabled' => true],
        ]);
        $reflection->getProperty('initialized')->setValue($config, true);

        return $config;
    }
}
