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

namespace Poweradmin\Tests\Unit\Infrastructure;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Configuration\FakeConfiguration;
use Poweradmin\Infrastructure\Logger\DbGroupLogger;
use Poweradmin\Infrastructure\Logger\DbZoneLogger;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use Poweradmin\Infrastructure\Repository\SqlRecordRepository;
use ReflectionClass;

/**
 * PostgreSQL LIKE is case-sensitive, so the zone record filter and the log name and
 * comment filters must use ILIKE there. Only the query text can pin that on SQLite.
 */
class CaseInsensitiveFilterTest extends TestCase
{
    /** @var list<string> */
    private array $queries = [];

    protected function tearDown(): void
    {
        $this->setSingleton(null);
    }

    private function setSingleton(?array $settings): void
    {
        $class = new ReflectionClass(ConfigurationManager::class);
        $class->getProperty('instance')->setValue(null, null);
        if ($settings === null) {
            return;
        }
        $manager = ConfigurationManager::getInstance();
        $class->getProperty('settings')->setValue($manager, $settings);
        $class->getProperty('initialized')->setValue($manager, true);
    }

    private function mockDb(string $driver, bool $rowsEnd = false): PDO
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('bindValue')->willReturn(true);
        // The repository loops on fetch() until false, the loggers read one count row
        $stmt->method('fetch')->willReturn($rowsEnd ? false : ['number_of_logs' => 0, 'total' => 0]);
        $stmt->method('fetchColumn')->willReturn(0);
        $stmt->method('fetchAll')->willReturn([]);

        $db = $this->createMock(PDO::class);
        $db->method('getAttribute')->willReturnCallback(fn($attr) => $attr === PDO::ATTR_DRIVER_NAME ? $driver : null);
        $db->method('prepare')->willReturnCallback(function (string $query) use ($stmt) {
            $this->queries[] = $query;
            return $stmt;
        });

        return $db;
    }

    /** @return list<string> */
    private function runFilters(string $driver): array
    {
        $this->queries = [];
        $this->setSingleton([
            'database' => ['type' => $driver, 'pdns_db_name' => ''],
            'logging' => ['database_enabled' => true],
            'interface' => [], 'security' => [], 'dns' => [], 'mail' => [], 'dnssec' => [],
            'pdns_api' => [], 'ldap' => [], 'misc' => [],
        ]);

        $group = new DbGroupLogger($this->mockDb($driver));
        $group->countFilteredLogs(['name' => 'Admins']);
        $group->getFilteredLogs(['name' => 'Admins'], 10, 0);

        $zone = new DbZoneLogger($this->mockDb($driver));
        $zone->countFilteredLogs(['name' => 'Example']);
        $zone->getFilteredLogs(['name' => 'Example'], 10, 0);

        $changes = new RecordChangeLogger($this->mockDb($driver), null, ConfigurationManager::getInstance());
        $changes->countFiltered(['comment' => 'Fix']);
        $changes->getFiltered(['comment' => 'Fix'], 10, 0);
        $repo = new SqlRecordRepository($this->mockDb($driver, true), new FakeConfiguration(['database' => ['type' => $driver]]));
        $repo->getFilteredRecords(1, 10, 0, 'name', 'ASC', false, 'MAIL', '', 'WWW');
        $repo->getFilteredRecordCount(1, false, 'MAIL', '', 'WWW');

        return array_values(array_filter(
            $this->queries,
            fn(string $sql) => str_contains($sql, ':search_by') || str_contains($sql, ':comment') || str_contains($sql, ':search_term1') || str_contains($sql, ':content_filter')
        ));
    }

    public function testPostgresFiltersUseIlike(): void
    {
        $queries = $this->runFilters('pgsql');

        $this->assertCount(8, $queries);
        foreach ($queries as $sql) {
            $this->assertStringContainsString('ILIKE :', $sql);
            $this->assertDoesNotMatchRegularExpression('/(?<!I)LIKE :/', $sql);
        }
    }

    #[DataProvider('otherDrivers')]
    public function testOtherBackendsKeepLike(string $driver): void
    {
        $queries = $this->runFilters($driver);

        $this->assertCount(8, $queries);
        foreach ($queries as $sql) {
            $this->assertStringContainsString('LIKE :', $sql);
            $this->assertStringNotContainsString('ILIKE', $sql);
        }
    }

    /** @return array<string, array{string}> */
    public static function otherDrivers(): array
    {
        return ['mysql' => ['mysql'], 'sqlite' => ['sqlite']];
    }
}
