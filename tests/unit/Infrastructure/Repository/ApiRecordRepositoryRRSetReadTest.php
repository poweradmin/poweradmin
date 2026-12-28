<?php

namespace Poweradmin\Tests\Unit\Infrastructure\Repository;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Infrastructure\Repository\ApiRecordRepository;

class ApiRecordRepositoryRRSetReadTest extends TestCase
{
    public function testReadsOnlyTheAskedRRSetAndSortsItByContent(): void
    {
        $provider = $this->createMock(DnsBackendProvider::class);
        $provider->expects($this->never())->method('getRecordsByZoneId');
        $provider->expects($this->once())->method('getRecordsByName')->with(7, 'www.example.com', 'A')
            ->willReturn([['content' => '192.0.2.2'], ['content' => '192.0.2.1']]);

        $records = (new ApiRecordRepository($provider))->getRRSetRecords(7, 'WWW.example.com', 'A');

        $this->assertSame(['192.0.2.1', '192.0.2.2'], array_column($records, 'content'));
    }
}
