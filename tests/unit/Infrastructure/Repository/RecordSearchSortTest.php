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
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Infrastructure\Repository\RecordSearch;

/**
 * Sorting of record search results.
 *
 * The row-order tests run the search on SQLite and assert the order of the returned
 * rows. The text tests are guards for PostgreSQL and MySQL only: in grouped mode ttl/prio
 * are MIN() aggregates, so the sort must reference the result column name because
 * ordering by records.ttl is rejected by PostgreSQL and by MySQL under ONLY_FULL_GROUP_BY.
 * SQLite accepts both forms, so only the query text can pin that.
 */
class RecordSearchSortTest extends TestCase
{
    private PDO $sqlite;

    protected function setUp(): void
    {
        $this->sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        foreach (
            [
                "CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER DEFAULT 0)",
                "CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER)",
                "CREATE TABLE users (id INTEGER PRIMARY KEY, fullname TEXT)",
                "INSERT INTO users (id, fullname) VALUES (7, 'Zone Owner')",
                "INSERT INTO zones (id, domain_id, owner) VALUES (1, 1, 7), (2, 2, 7)",
                // ttl 100 / 5000 and prio 5 / 50 for the same name, type and content in two zones
                "INSERT INTO records (id, domain_id, name, type, content, ttl, prio) VALUES
                    (1, 1, 'a.example.com', 'MX', 'mail.example.com', 5000, 50),
                    (2, 2, 'a.example.com', 'MX', 'mail.example.com', 100, 5),
                    (3, 1, 'b.example.com', 'MX', 'mail2.example.com', 7200, 10),
                    (4, 1, 'c.example.com', 'MX', 'mail3.example.com', 60, 20),
                    (5, 1, '10.example.com', 'A', '192.0.2.10', 300, 0),
                    (6, 1, '2.example.com', 'A', '192.0.2.2', 301, 0)",
            ] as $sql
        ) {
            $this->sqlite->exec($sql);
        }
    }

    /** @return list<string> The names of the found rows in result order */
    private function searchNames(bool $grouped, string $sortBy, string $direction, string $query = 'example.com', string $typeFilter = ''): array
    {
        $config = $this->createMock(ConfigurationInterface::class);
        $config->method('get')->willReturnCallback(
            fn(string $group, string $key, $default = null) => $group === 'database' && $key === 'type' ? 'sqlite' : $default
        );
        $parameters = [
            'query' => $query,
            'zones' => false,
            'records' => true,
            'comments' => false,
            'wildcard' => true,
            'reverse' => false,
            'type_filter' => $typeFilter,
            'content_filter' => '',
        ];

        $rows = (new RecordSearch($this->sqlite, $config, 'sqlite'))->searchRecords($parameters, 'all', null, $sortBy, $direction, $grouped, 10, false, 1);

        return array_map(static fn(array $row): string => $row['name'] . '|' . $row['ttl'] . '|' . $row['prio'], $rows);
    }

    public function testGroupedSortByTtlOrdersByTheMinimumTtlOfEachGroup(): void
    {
        $this->assertSame(
            ['b.example.com|7200|10', '2.example.com|301|0', '10.example.com|300|0', 'a.example.com|100|5', 'c.example.com|60|20'],
            $this->searchNames(true, 'ttl', 'DESC')
        );
        $this->assertSame(
            ['c.example.com|60|20', 'a.example.com|100|5'],
            array_slice($this->searchNames(true, 'ttl', 'ASC'), 0, 2)
        );
    }

    public function testGroupedSortByPrioOrdersByTheMinimumPrioOfEachGroup(): void
    {
        $names = $this->searchNames(true, 'prio', 'DESC', 'example.com', 'MX');

        $this->assertSame(['c.example.com|60|20', 'b.example.com|7200|10', 'a.example.com|100|5'], $names);
    }

    public function testGroupedModeMergesIdenticalRecordsIntoOneRow(): void
    {
        $names = $this->searchNames(true, 'ttl', 'DESC', 'a.example.com');

        $this->assertSame(['a.example.com|100|5'], $names);
    }

    public function testUngroupedSortByTtlOrdersEveryRecord(): void
    {
        $names = $this->searchNames(false, 'ttl', 'DESC', 'example.com', 'MX');

        $this->assertSame(['b.example.com|7200|10', 'a.example.com|5000|50', 'a.example.com|100|5', 'c.example.com|60|20'], $names);
    }

    public function testGroupedSortByNameStillUsesNaturalSort(): void
    {
        // Numeric-prefixed names sort as numbers after the plain names, grouped or not
        $expected = ['a.example.com|100|5', 'b.example.com|7200|10', 'c.example.com|60|20', '2.example.com|301|0', '10.example.com|300|0'];

        $this->assertSame($expected, $this->searchNames(true, 'name', 'ASC'));
        $this->assertSame(
            ['10.example.com|300|0', '2.example.com|301|0', 'c.example.com|60|20', 'b.example.com|7200|10', 'a.example.com|100|5'],
            $this->searchNames(true, 'name', 'DESC')
        );
    }

    // ========== Query text guards for PostgreSQL and MySQL (not runnable on SQLite) ==========

    private function captureQuery(bool $groupRecords, string $sortBy): string
    {
        $capturedQuery = '';

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(false);

        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturnCallback(function (string $query) use (&$capturedQuery, $stmt) {
            $capturedQuery = $query;
            return $stmt;
        });

        $config = $this->createMock(ConfigurationInterface::class);
        $config->method('get')->willReturnCallback(function (string $group, string $key) {
            return $group === 'database' && $key === 'type' ? 'mysql' : '';
        });

        $search = new RecordSearch($db, $config, 'mysql');
        $search->fetchRecords([], '%test%', false, '', 'all', null, $groupRecords, $sortBy, 'DESC', 10, false, 1);

        return $capturedQuery;
    }

    public function testGroupedSortByTtlUsesResultColumnAliasInQueryText(): void
    {
        $query = $this->captureQuery(true, 'ttl');

        $this->assertStringContainsString('ORDER BY ttl DESC', $query);
        $this->assertStringNotContainsString('ORDER BY records.ttl', $query);
    }

    public function testGroupedSortByPrioUsesResultColumnAliasInQueryText(): void
    {
        $query = $this->captureQuery(true, 'prio');

        $this->assertStringContainsString('ORDER BY prio DESC', $query);
        $this->assertStringNotContainsString('ORDER BY records.prio', $query);
    }

    public function testUngroupedSortQualifiesColumnInQueryText(): void
    {
        $query = $this->captureQuery(false, 'ttl');

        $this->assertStringContainsString('ORDER BY records.ttl DESC', $query);
    }
}
