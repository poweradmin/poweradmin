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
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\Constants;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Repository\SqlDomainRepository;

/**
 * The 'all' letter filter pages like any letter: page N holds rows (N-1)*rpp to N*rpp-1, and
 * a row amount of DEFAULT_MAX_ROWS or more still returns everything. It used to skip LIMIT and
 * OFFSET, so every page listed every zone.
 *
 * Runs against a per-process scratch database on each engine; MySQL and PostgreSQL need
 * the devcontainer and are skipped without it.
 */
class ZoneListAllLetterPagingIntegrationTest extends TestCase
{
    private static string $scratch = '';
    private PDO $db;
    private string $engine;

    protected function setUp(): void
    {
        self::$scratch = 'poweradmin_it_allpage_' . getmypid();
    }

    protected function tearDown(): void
    {
        try {
            (new PDO('mysql:host=127.0.0.1;port=3306', 'root', 'uberuser'))->exec('DROP DATABASE IF EXISTS ' . self::$scratch);
        } catch (PDOException) {
        }
        try {
            (new PDO('pgsql:host=127.0.0.1;port=5432;dbname=pdns', 'pdns', 'poweradmin'))->exec('DROP SCHEMA IF EXISTS ' . self::$scratch . ' CASCADE');
        } catch (PDOException) {
        }
    }

    /** @return array<string, array{string}> */
    public static function engines(): array
    {
        return ['mysql' => ['mysql'], 'pgsql' => ['pgsql'], 'sqlite' => ['sqlite']];
    }

    /** Thirty zones z01..z30; user 1 owns all, user 2 owns the first twelve. */
    private function createScratch(string $engine): void
    {
        $this->engine = $engine;
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        try {
            if ($engine === 'mysql') {
                $root = new PDO('mysql:host=127.0.0.1;port=3306', 'root', 'uberuser', $options);
                $root->exec('DROP DATABASE IF EXISTS ' . self::$scratch);
                $root->exec('CREATE DATABASE ' . self::$scratch);
                $this->db = new PDO('mysql:host=127.0.0.1;port=3306;dbname=' . self::$scratch, 'root', 'uberuser', $options);
            } elseif ($engine === 'pgsql') {
                $this->db = new PDO('pgsql:host=127.0.0.1;port=5432;dbname=pdns', 'pdns', 'poweradmin', $options);
                $this->db->exec('DROP SCHEMA IF EXISTS ' . self::$scratch . ' CASCADE');
                $this->db->exec('CREATE SCHEMA ' . self::$scratch);
                $this->db->exec('SET search_path TO ' . self::$scratch);
            } else {
                $this->db = new PDO('sqlite::memory:', null, null, $options);
            }
        } catch (PDOException $e) {
            $this->markTestSkipped("$engine is not reachable: " . $e->getMessage());
        }

        $this->db->exec('CREATE TABLE domains (id INT PRIMARY KEY, name VARCHAR(255) NOT NULL, type VARCHAR(8) NOT NULL, master VARCHAR(128) NULL, account VARCHAR(40) NULL)');
        $this->db->exec('CREATE TABLE records (id INT PRIMARY KEY, domain_id INT NOT NULL, name VARCHAR(255) NULL, type VARCHAR(10) NULL, content VARCHAR(255) NULL)');
        $this->db->exec('CREATE TABLE zones (id INT PRIMARY KEY, domain_id INT NOT NULL, owner INT NULL, comment VARCHAR(1024) NULL, zone_templ_id INT NOT NULL DEFAULT 0)');
        $this->db->exec('CREATE TABLE zone_templ (id INT PRIMARY KEY, name VARCHAR(128) NOT NULL)');
        $this->db->exec('CREATE TABLE users (id INT PRIMARY KEY, username VARCHAR(64) NOT NULL, fullname VARCHAR(255) NULL)');
        $this->db->exec('CREATE TABLE user_groups (id INT PRIMARY KEY, name VARCHAR(255) NOT NULL)');
        $this->db->exec('CREATE TABLE zones_groups (id INT PRIMARY KEY, domain_id INT NOT NULL, group_id INT NOT NULL)');
        $this->db->exec('CREATE TABLE user_group_members (id INT PRIMARY KEY, user_id INT NOT NULL, group_id INT NOT NULL)');

        $this->db->exec("INSERT INTO users (id, username, fullname) VALUES (1, 'admin', 'Alice'), (2, 'client', 'Bob')");
        for ($id = 1; $id <= 30; $id++) {
            $name = sprintf('z%02d.example', $id);
            $owner = $id <= 12 ? 2 : 1;
            $this->db->exec("INSERT INTO domains (id, name, type) VALUES ($id, '$name', 'NATIVE')");
            $this->db->exec("INSERT INTO zones (id, domain_id, owner) VALUES ($id, $id, $owner)");
        }
    }

    /** @return list<string> */
    private function page(string $perm, int $userId, int $start, int $amount, string $sortBy = 'name'): array
    {
        $engine = $this->engine;
        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(fn(string $group, string $key, mixed $default = null) => match ("$group.$key") {
            'database.type' => $engine,
            'dnssec.enabled', 'interface.show_zone_comments' => false,
            default => $default,
        });

        $zones = (new SqlDomainRepository($this->db, $config))
            ->getZones($perm, $userId, 'all', $start, $amount, $sortBy, 'ASC', true, false, false, false);

        return array_keys($zones);
    }

    #[DataProvider('engines')]
    public function testAllLetterPagesByRowAmount(string $engine): void
    {
        $this->createScratch($engine);

        $first = $this->page('all', 1, 0, 10);
        $this->assertSame(10, count($first));
        $this->assertSame('z01.example', $first[0]);
        $this->assertSame('z10.example', $first[9]);

        $third = $this->page('all', 1, 20, 10);
        $this->assertSame(10, count($third));
        $this->assertSame('z21.example', $third[0]);
        $this->assertSame('z30.example', $third[9]);

        $this->assertSame([], $this->page('all', 1, 30, 10));
    }

    #[DataProvider('engines')]
    public function testAllLetterPagesOwnZonesOnly(string $engine): void
    {
        $this->createScratch($engine);

        $this->assertSame(10, count($this->page('own', 2, 0, 10)));
        $this->assertSame(['z11.example', 'z12.example'], $this->page('own', 2, 10, 10));
    }

    #[DataProvider('engines')]
    public function testTypeSortPagesWithoutRepeatsWhenEveryZoneSharesTheType(string $engine): void
    {
        $this->createScratch($engine);

        $pages = array_merge($this->page('all', 1, 0, 10, 'type'), $this->page('all', 1, 10, 10, 'type'), $this->page('all', 1, 20, 10, 'type'));
        $this->assertCount(30, array_unique($pages));
        $this->assertSame('z01.example', $pages[0]);
    }

    #[DataProvider('engines')]
    public function testAllLetterStaysUnpagedForTheMaxRowsAmount(string $engine): void
    {
        $this->createScratch($engine);

        $this->assertCount(30, $this->page('all', 1, 0, Constants::DEFAULT_MAX_ROWS));
    }
}
