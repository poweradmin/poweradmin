<?php

namespace Poweradmin\Tests\Unit\Infrastructure\Repository;

use PDO;
use PHPUnit\Framework\TestCase;
use Poweradmin\Infrastructure\Configuration\ConfigurationInterface;
use Poweradmin\Infrastructure\Repository\SqlRecordRepository;

class SqlRecordRepositorySerialTest extends TestCase
{
    private SqlRecordRepository $repository;

    protected function setUp(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('CREATE TABLE records (id INTEGER PRIMARY KEY, domain_id INTEGER, name TEXT, type TEXT, content TEXT)');
        $insert = $db->prepare("INSERT INTO records (domain_id, name, type, content) VALUES (?, ?, 'SOA', ?)");
        $insert->execute([1, 'one.example', 'ns1.example.com hostmaster.example.com 2027010101 10800 3600 604800 3600']);
        $insert->execute([2, 'two.example', 'ns1.example.com  hostmaster.example.com 2027010102 10800 3600 604800 3600']);
        $insert->execute([3, 'three.example', "ns1.example.com\thostmaster.example.com\t2027010103 10800 3600 604800 3600"]);
        $insert->execute([4, 'four.example', 'ns1.example.com hostmaster.example.com']);

        $this->repository = new SqlRecordRepository($db, $this->createMock(ConfigurationInterface::class));
    }

    public function testTheSerialIsReadWhateverTheSpacing(): void
    {
        $this->assertSame('2027010101', $this->repository->getSerialByZid(1));
        $this->assertSame('2027010102', $this->repository->getSerialByZid(2));
        $this->assertSame('2027010103', $this->repository->getSerialByZid(3));
        $this->assertSame('', $this->repository->getSerialByZid(4));
        $this->assertSame('', $this->repository->getSerialByZid(5));
    }

    public function testTheSerialsOfSeveralZonesAreReadWhateverTheSpacing(): void
    {
        $this->assertEquals(
            [1 => '2027010101', 2 => '2027010102', 3 => '2027010103', 4 => ''],
            $this->repository->getSerialsByZoneIds([1, 2, 3, 4, 5])
        );
    }
}
