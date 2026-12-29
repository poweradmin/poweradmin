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

namespace Poweradmin\Tests\Unit\Infrastructure\Logger;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Infrastructure\Logger\DbGroupLogger;
use Poweradmin\Infrastructure\Logger\DbZoneLogger;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use TestHelpers\FakeConfiguration;
use TestHelpers\StubActor;

/**
 * PostgreSQL LIKE is case-sensitive, so the log name and comment filters must use
 * ILIKE there. Only the query text can pin that, since the unit suite runs on SQLite.
 */
#[CoversClass(DbGroupLogger::class)]
#[CoversClass(DbZoneLogger::class)]
#[CoversClass(RecordChangeLogger::class)]
class LogFilterCaseInsensitiveTest extends TestCase
{
    /** @var list<string> */
    private array $queries = [];

    private function mockDb(string $driver): PDO
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(['number_of_logs' => 0, 'total' => 0]);
        $stmt->method('fetchAll')->willReturn([]);

        $db = $this->createMock(PDO::class);
        $db->method('getAttribute')->willReturn($driver);
        $db->method('prepare')->willReturnCallback(function (string $query) use ($stmt) {
            $this->queries[] = $query;
            return $stmt;
        });

        return $db;
    }

    private function config(string $driver): FakeConfiguration
    {
        return new FakeConfiguration([
            'database' => ['type' => $driver, 'pdns_db_name' => ''],
            'logging' => ['database_enabled' => true],
        ]);
    }

    /** @return list<string> */
    private function runFilters(string $driver): array
    {
        $this->queries = [];

        $group = new DbGroupLogger($this->mockDb($driver));
        $group->countFilteredLogs(['name' => 'Admins']);
        $group->getFilteredLogs(['name' => 'Admins'], 10, 0);

        $zone = new DbZoneLogger($this->mockDb($driver), $this->config($driver));
        $zone->countFilteredLogs(['name' => 'Example']);
        $zone->getFilteredLogs(['name' => 'Example'], 10, 0);

        $changes = new RecordChangeLogger($this->mockDb($driver), $this->config($driver), new StubActor(7, 'alice'));
        $changes->countFiltered(['comment' => 'Fix']);
        $changes->getFiltered(['comment' => 'Fix'], 10, 0);

        return array_values(array_filter($this->queries, fn(string $sql): bool => str_contains($sql, ':search_by') || str_contains($sql, ':comment')));
    }

    public function testPostgresFiltersUseIlike(): void
    {
        $queries = $this->runFilters('pgsql');

        $this->assertCount(6, $queries);
        foreach ($queries as $sql) {
            $this->assertStringContainsString('ILIKE :', $sql);
            $this->assertDoesNotMatchRegularExpression('/(?<!I)LIKE :/', $sql);
        }
    }

    #[DataProvider('otherDrivers')]
    public function testOtherBackendsKeepLike(string $driver): void
    {
        $queries = $this->runFilters($driver);

        $this->assertCount(6, $queries);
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
