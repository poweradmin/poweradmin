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
use Poweradmin\Infrastructure\Logger\DbApiLogger;
use Poweradmin\Infrastructure\Logger\DbUserLogger;

/**
 * PostgreSQL LIKE is case-sensitive, so the user and API log name filters must use ILIKE there.
 */
class UserApiLogCaseInsensitiveTest extends TestCase
{
    /** @var list<string> */
    private array $queries = [];

    private function mockDb(string $driver): PDO
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('bindValue')->willReturn(true);
        $stmt->method('fetch')->willReturn(['number_of_logs' => 0]);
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

        $user = new DbUserLogger($this->mockDb($driver));
        $user->countFilteredLogs(['name' => 'Admin']);
        $user->getFilteredLogs(['name' => 'Admin'], 10, 0);
        $user->countLogsByUser('admin');
        $user->getLogsForUser('admin', 10, 0);

        $api = new DbApiLogger($this->mockDb($driver));
        $api->countFilteredLogs(['name' => 'Admin']);
        $api->getFilteredLogs(['name' => 'Admin'], 10, 0);

        return array_values(array_filter($this->queries, fn(string $sql) => str_contains($sql, ':search_by')));
    }

    public function testPostgresNameFiltersUseIlike(): void
    {
        $queries = $this->runFilters('pgsql');

        $this->assertCount(6, $queries);
        foreach ($queries as $sql) {
            $this->assertStringContainsString('ILIKE :search_by', $sql);
            $this->assertDoesNotMatchRegularExpression('/(?<!I)LIKE :/', $sql);
        }
    }

    #[DataProvider('otherDrivers')]
    public function testOtherBackendsKeepLike(string $driver): void
    {
        $queries = $this->runFilters($driver);

        $this->assertCount(6, $queries);
        foreach ($queries as $sql) {
            $this->assertStringContainsString('LIKE :search_by', $sql);
            $this->assertStringNotContainsString('ILIKE', $sql);
        }
    }

    /** @return array<string, array{string}> */
    public static function otherDrivers(): array
    {
        return ['mysql' => ['mysql'], 'sqlite' => ['sqlite']];
    }
}
