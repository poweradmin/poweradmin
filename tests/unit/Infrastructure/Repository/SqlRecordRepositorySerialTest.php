<?php

namespace Poweradmin\Tests\Unit\Infrastructure\Repository;

use Poweradmin\Infrastructure\Repository\SqlRecordRepository;
use TestHelpers\FakeConfiguration;
use TestHelpers\SqliteDnsBackendTestCase;

class SqlRecordRepositorySerialTest extends SqliteDnsBackendTestCase
{
    private SqlRecordRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new SqlRecordRepository($this->sqliteRecordsDb([
            [1, 1, 'one.example', 'SOA', 'ns1.example.com hostmaster.example.com 2027010101 10800 3600 604800 3600'],
            [2, 2, 'two.example', 'SOA', 'ns1.example.com  hostmaster.example.com 2027010102 10800 3600 604800 3600'],
            [3, 3, 'three.example', 'SOA', "ns1.example.com\thostmaster.example.com\t2027010103 10800 3600 604800 3600"],
            [4, 4, 'four.example', 'SOA', 'ns1.example.com hostmaster.example.com'],
        ]), new FakeConfiguration());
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
