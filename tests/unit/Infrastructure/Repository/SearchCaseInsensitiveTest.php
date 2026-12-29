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
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Infrastructure\Repository\RecordSearch;
use Poweradmin\Infrastructure\Repository\ZoneSearch;

/**
 * PostgreSQL LIKE is case-sensitive, so search must use ILIKE there to match MySQL
 * and SQLite. Only the query text can pin that, since the unit suite runs on SQLite.
 */
#[CoversClass(RecordSearch::class)]
#[CoversClass(ZoneSearch::class)]
class SearchCaseInsensitiveTest extends TestCase
{
    /** @var list<string> */
    private array $queries = [];

    private const PARAMETERS = [
        'query' => 'hello',
        'wildcard' => true,
        'reverse' => false,
        'comments' => true,
        'type_filter' => '',
        'content_filter' => 'world',
    ];

    private function mockDb(): PDO
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(false);
        $stmt->method('fetchAll')->willReturn([]);
        $stmt->method('fetchColumn')->willReturn(0);

        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturnCallback(function (string $query) use ($stmt) {
            $this->queries[] = $query;
            return $stmt;
        });

        return $db;
    }

    private function config(string $dbType): ConfigurationInterface
    {
        $config = $this->createMock(ConfigurationInterface::class);
        $config->method('get')->willReturnCallback(
            fn(string $group, string $key, $default = null) => match ($group) {
                'database' => $key === 'type' ? $dbType : $default,
                'interface' => true,
                default => $default,
            }
        );

        return $config;
    }

    /** @return list<string> The search statements, without the punycode lookup that matches a fixed 'xn--%' pattern */
    private function runSearches(string $dbType, bool $reverse = false): array
    {
        $this->queries = [];
        $parameters = ['reverse' => $reverse] + self::PARAMETERS;
        $reverseString = $reverse ? '%olleh%' : '';

        $records = new RecordSearch($this->mockDb(), $this->config($dbType), $dbType);
        $records->fetchRecords($parameters, '%hello%', $reverse, $reverseString, 'all', null, false, 'name', 'ASC', 10, true, 1);
        $records->getFoundRecords($parameters, '%hello%', $reverse, $reverseString, 'all', null, false);

        $zones = new ZoneSearch($this->mockDb(), $this->config($dbType), $dbType);
        $zones->fetchZones($parameters, '%hello%', $reverse, $reverseString, 'all', null, 'name', 'ASC', 10, true, 1);
        $zones->getFoundZones($parameters, '%hello%', $reverse, $reverseString, 'all', null);

        return array_values(array_filter($this->queries, fn(string $sql): bool => !str_contains($sql, "'xn--%'")));
    }

    public function testPostgresSearchUsesIlike(): void
    {
        $queries = $this->runSearches('pgsql');

        $this->assertCount(4, $queries);
        foreach ($queries as $sql) {
            $this->assertStringContainsString('ILIKE :search_string', $sql);
            $this->assertStringContainsString('ILIKE :search_string_comment', $sql);
            $this->assertDoesNotMatchRegularExpression('/(?<!I)LIKE :/', $sql);
        }
        $this->assertStringContainsString('content ILIKE :content_filter', $queries[0]);
        $this->assertStringContainsString('content ILIKE :content_filter', $queries[1]);
    }

    public function testPostgresReverseSearchUsesIlike(): void
    {
        $queries = $this->runSearches('pgsql', true);

        $this->assertCount(4, $queries);
        foreach ($queries as $sql) {
            $this->assertStringContainsString('ILIKE :reverse_search_string', $sql);
            $this->assertDoesNotMatchRegularExpression('/(?<!I)LIKE :/', $sql);
        }
    }

    public function testOtherBackendsKeepLike(): void
    {
        foreach (['mysql', 'sqlite'] as $dbType) {
            $queries = $this->runSearches($dbType);
            $this->assertCount(4, $queries);
            foreach ($queries as $sql) {
                $this->assertStringContainsString('LIKE :search_string', $sql);
                $this->assertStringNotContainsString('ILIKE', $sql);
            }
        }
    }
}
