<?php

namespace Poweradmin\Tests\Unit\Infrastructure\Repository;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use TestHelpers\SqliteIntegrationTestCase;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Infrastructure\Repository\SqlDomainRepository;

/**
 * The letter-filtered zone list pages through an inner id query. Column sorts use
 * DISTINCT, shaped by what the driver lets it ORDER BY; owner, record count and
 * group sorts rank the zones by that value before LIMIT (issue #1618).
 *
 * The sqlite tests run the listing against real rows and assert the pages. The
 * pgsql and mysql tests below only check the SQL text, because those drivers cannot
 * run here; they guard the driver-specific query shape.
 */
class SqlDomainRepositoryPagedIdQueryTest extends SqliteIntegrationTestCase
{
    private SqlDomainRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createZoneTables();
        $this->db->exec("ALTER TABLE zones ADD COLUMN comment TEXT");
        $this->db->exec("CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT NOT NULL, type TEXT NOT NULL)");
        $this->db->exec("CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT, ttl INTEGER, prio INTEGER, disabled INTEGER DEFAULT 0)");
        $this->db->exec("CREATE TABLE cryptokeys (id INTEGER PRIMARY KEY, domain_id INTEGER, active INTEGER)");
        $this->db->exec("CREATE TABLE domainmetadata (id INTEGER PRIMARY KEY, domain_id INTEGER, kind TEXT, content TEXT)");

        $this->repository = new SqlDomainRepository($this->db, $this->config);
    }

    /** @param array<string, array{0?: string, 1?: ?int, 2?: int}> $zones name => [type, owner id, record count] */
    private function seedZones(array $zones): void
    {
        $id = 100;
        foreach ($zones as $name => $zone) {
            $id++;
            $this->db->prepare('INSERT INTO domains (id, name, type) VALUES (?, ?, ?)')->execute([$id, $name, $zone[0] ?? 'NATIVE']);
            $this->db->prepare('INSERT INTO zones (domain_id, owner) VALUES (?, ?)')->execute([$id, $zone[1] ?? null]);
            for ($i = 0; $i < ($zone[2] ?? 0); $i++) {
                $this->db->prepare("INSERT INTO records (domain_id, name, type, content) VALUES (?, ?, 'A', '192.0.2.1')")->execute([$id, "r$i.$name"]);
            }
        }
    }

    private function addUsers(string ...$names): void
    {
        foreach ($names as $name) {
            $this->db->prepare('INSERT INTO users (username, perm_templ) VALUES (?, 1)')->execute([$name]);
        }
    }

    /** @return list<string> Zone names of one page, in listing order */
    private function page(string $letter, int $start, int $amount, string $sortby, string $direction = 'ASC'): array
    {
        return array_keys($this->repository->getZones('all', 0, $letter, $start, $amount, $sortby, $direction));
    }

    public function testSqliteNamePagesFollowTheNameOrderAndCoverTheListingOnce(): void
    {
        $this->seedZones(['a2.example' => [], 'a10.example' => [], 'a1.example' => [], 'a3.example' => [], 'b1.example' => []]);

        $this->assertSame(['a1.example', 'a10.example'], $this->page('a', 0, 2, 'name'));
        $this->assertSame(['a2.example', 'a3.example'], $this->page('a', 2, 2, 'name'));
        $this->assertSame([], $this->page('a', 4, 2, 'name'));
        $this->assertSame(['a3.example', 'a2.example'], $this->page('a', 0, 2, 'name', 'DESC'));
    }

    public function testSqliteNamePagesOrderNumericPrefixesAsNumbers(): void
    {
        // The digits letter ('1') lists every zone whose name starts with a digit
        $this->seedZones(['100.example' => [], '2.example' => [], '10.example' => [], '1.example' => [], '5.other' => [], 'a1.example' => []]);

        $this->assertSame(['1.example', '2.example'], $this->page('1', 0, 2, 'name'));
        $this->assertSame(['5.other', '10.example'], $this->page('1', 2, 2, 'name'));
        $this->assertSame(['100.example'], $this->page('1', 4, 2, 'name'));
        $this->assertSame(['100.example', '10.example'], $this->page('1', 0, 2, 'name', 'DESC'));
    }

    public function testSqliteLimitCutsThePageAfterTheLetterFilter(): void
    {
        $this->seedZones(['a1.example' => [], 'a2.example' => [], 'b1.example' => [], 'b2.example' => []]);

        $this->assertSame(['b1.example'], $this->page('b', 0, 1, 'name'));
        $this->assertSame(['b2.example'], $this->page('b', 1, 1, 'name'));
        $this->assertSame([], $this->page('c', 0, 10, 'name'));
    }

    public function testSqliteOwnerSortRanksThePageByOwnerBeforeLimit(): void
    {
        $this->addUsers('amy', 'bob', 'mia', 'zed');
        $ids = [];
        foreach ($this->db->query('SELECT id, username FROM users WHERE username IN (\'amy\', \'bob\', \'mia\', \'zed\')') as $row) {
            $ids[$row['username']] = (int)$row['id'];
        }
        $this->seedZones([
            'a1.example' => ['NATIVE', $ids['zed']],
            'a2.example' => ['NATIVE', $ids['amy']],
            'a3.example' => ['NATIVE', $ids['bob']],
            'a4.example' => ['NATIVE', $ids['mia']],
        ]);

        $this->assertSame(['a2.example', 'a3.example'], $this->page('a', 0, 2, 'owner'));
        $this->assertSame(['a4.example', 'a1.example'], $this->page('a', 2, 2, 'owner'));
        $this->assertSame(['a1.example', 'a4.example'], $this->page('a', 0, 2, 'owner', 'DESC'));
        $this->assertSame(['a3.example', 'a2.example'], $this->page('a', 2, 2, 'owner', 'DESC'));
    }

    public function testSqliteRecordCountSortRanksThePageByCountBeforeLimit(): void
    {
        $this->seedZones([
            'a1.example' => ['NATIVE', null, 3],
            'a2.example' => ['NATIVE', null, 0],
            'a3.example' => ['NATIVE', null, 1],
            'a4.example' => ['NATIVE', null, 2],
        ]);

        $this->assertSame(['a1.example', 'a4.example'], $this->page('a', 0, 2, 'count_records', 'DESC'));
        $this->assertSame(['a3.example', 'a2.example'], $this->page('a', 2, 2, 'count_records', 'DESC'));
        $this->assertSame(['a2.example', 'a3.example'], $this->page('a', 0, 2, 'count_records', 'ASC'));
    }

    public function testSqliteRecordCountSortKeepsTheCountsOnThePage(): void
    {
        $this->seedZones(['a1.example' => ['NATIVE', null, 3], 'a2.example' => ['NATIVE', null, 1]]);

        $zones = $this->repository->getZones('all', 0, 'a', 0, 5, 'count_records', 'DESC');

        $this->assertSame(3, $zones['a1.example']->recordCount);
        $this->assertSame(1, $zones['a2.example']->recordCount);
    }

    public function testSqliteTypeSortPagesByTypeThenListsThePage(): void
    {
        $this->seedZones([
            'a1.example' => ['SLAVE'],
            'a2.example' => ['MASTER'],
            'a3.example' => ['NATIVE'],
        ]);

        $this->assertSame(['a1.example', 'a3.example'], $this->page('a', 0, 2, 'type', 'DESC'));
        $this->assertSame(['a2.example'], $this->page('a', 2, 2, 'type', 'DESC'));
        $this->assertSame(['a2.example', 'a3.example'], $this->page('a', 0, 2, 'type', 'ASC'));
    }

    /** @return list<string> Every SQL statement the listing prepared or ran */
    private function capturedQueries(string $dbType, string $sortby, string $direction = 'ASC'): array
    {
        $db = $this->createMock(PDO::class);
        $config = $this->createMock(ConfigurationInterface::class);
        $config->method('get')->willReturnCallback(function ($group, $key, $default = null) use ($dbType) {
            if ($group === 'database' && $key === 'type') {
                return $dbType;
            }
            if ($group === 'database' && $key === 'pdns_db_name') {
                return null;
            }
            return $default === null && $group !== 'database' ? false : $default;
        });

        $captured = [];
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(false);
        $db->method('prepare')->willReturnCallback(function ($query) use ($stmt, &$captured) {
            $captured[] = $query;
            return $stmt;
        });
        $db->method('query')->willReturnCallback(function ($query) use ($stmt, &$captured) {
            $captured[] = $query;
            return $stmt;
        });
        $db->method('exec')->willReturn(0);

        (new SqlDomainRepository($db, $config))->getZones('all', 0, 'a', 0, 10, $sortby, $direction);

        return $captured;
    }

    private function innerIdQuery(string $dbType, string $sortby, string $direction = 'ASC'): string
    {
        $queries = $this->capturedQueries($dbType, $sortby, $direction);
        $listing = (string)end($queries);
        preg_match('/INNER JOIN \((.*)\) AS limited_domains/s', $listing, $m);
        $this->assertArrayHasKey(1, $m, 'the listing pages through an inner id query');

        return preg_replace('/\s+/', ' ', trim($m[1]));
    }

    // SQL text guards for the drivers SQLite cannot stand in for
    public function testPostgresOrdersTheNamePageByThePlainColumn(): void
    {
        $inner = $this->innerIdQuery('pgsql', 'name', 'DESC');

        $this->assertStringStartsWith('SELECT DISTINCT domains.id, domains.name FROM domains', $inner);
        $this->assertStringEndsWith('ORDER BY domains.name DESC LIMIT 10 OFFSET 0', $inner);
    }

    #[DataProvider('naturalSortDrivers')]
    public function testOtherDriversOrderTheNamePageNaturally(string $dbType): void
    {
        $inner = $this->innerIdQuery($dbType, 'name');

        $this->assertStringStartsWith('SELECT DISTINCT domains.id, domains.name FROM domains', $inner);
        $this->assertStringContainsString('ORDER BY domains.name+0<>0 ASC, domains.name+0 ASC, domains.name ASC LIMIT 10', $inner);
    }

    /** @return array<string, array{string}> */
    public static function naturalSortDrivers(): array
    {
        return ['mysql' => ['mysql']];
    }

    #[DataProvider('allDrivers')]
    public function testOwnerSortRanksThePageByOwnerBeforeLimit(string $dbType): void
    {
        $inner = $this->innerIdQuery($dbType, 'owner', 'DESC');

        $this->assertStringStartsWith('SELECT domains.id, domains.name, MAX(page_users.username) AS page_rank FROM domains LEFT JOIN zones page_zones', $inner);
        $this->assertStringEndsWith('GROUP BY domains.id, domains.name ORDER BY MAX(page_users.username) DESC, domains.name LIMIT 10 OFFSET 0', $inner);
    }

    #[DataProvider('allDrivers')]
    public function testRecordCountSortRanksThePageByCountBeforeLimit(string $dbType): void
    {
        $inner = $this->innerIdQuery($dbType, 'count_records', 'DESC');

        $this->assertStringEndsWith('GROUP BY domains.id, domains.name ORDER BY COUNT(DISTINCT page_records.id) DESC, domains.name LIMIT 10 OFFSET 0', $inner);
    }

    /** @return array<string, array{string}> */
    public static function allDrivers(): array
    {
        return ['mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    public function testTypeSortSelectsAndOrdersByTypeEverywhere(): void
    {
        foreach (['mysql', 'pgsql'] as $dbType) {
            $inner = $this->innerIdQuery($dbType, 'type', 'DESC');

            $this->assertStringStartsWith('SELECT DISTINCT domains.id, domains.type, domains.name FROM domains', $inner, $dbType);
            $this->assertStringEndsWith('ORDER BY domains.type DESC, domains.name DESC LIMIT 10 OFFSET 0', $inner, $dbType);
        }
    }
}
