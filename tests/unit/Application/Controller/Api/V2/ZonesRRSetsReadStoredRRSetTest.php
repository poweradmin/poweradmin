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

namespace Poweradmin\Tests\Unit\Application\Controller\Api\V2;

use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\Api\V2\ZonesRRSetsController;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use ReflectionClass;
use ReflectionMethod;

/**
 * The delete gate of an RRset replace counts the stored set, so in API mode a failed
 * read must come back as null rather than as an empty set the key could shrink freely.
 */
class ZonesRRSetsReadStoredRRSetTest extends TestCase
{
    public function testAFailedApiReadIsNullNotAnEmptySet(): void
    {
        $api = $this->createMock(ApiDnsBackendProvider::class);
        $api->method('readRecordsByName')->with(7, 'www.example.com', 'A')->willReturn(null);
        $records = $this->createMock(RecordRepositoryInterface::class);
        $records->method('getRRSetRecords')->willReturn([]);

        $this->assertNull($this->readStoredRRSet($api, $records));
    }

    public function testApiModeReadsTheSetFromTheApi(): void
    {
        $stored = [['id' => 'enc1', 'content' => '192.0.2.1']];
        $api = $this->createMock(ApiDnsBackendProvider::class);
        $api->method('readRecordsByName')->with(7, 'www.example.com', 'A')->willReturn($stored);

        $this->assertSame($stored, $this->readStoredRRSet($api, $this->createMock(RecordRepositoryInterface::class)));
    }

    public function testSqlModeReadsTheSetFromTheRepository(): void
    {
        $stored = [['id' => 3, 'content' => '192.0.2.1']];
        $records = $this->createMock(RecordRepositoryInterface::class);
        $records->method('getRRSetRecords')->with(7, 'WWW.example.com', 'A')->willReturn($stored);

        $this->assertSame($stored, $this->readStoredRRSet($this->createMock(SqlDnsBackendProvider::class), $records));
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function readStoredRRSet(DnsBackendProvider $backend, RecordRepositoryInterface $records): ?array
    {
        $controller = (new ReflectionClass(ZonesRRSetsController::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($controller, 'recordRepository'))->setValue($controller, $records);
        (new \ReflectionProperty($controller, 'backendProvider'))->setValue($controller, $backend);

        return (new ReflectionMethod($controller, 'readStoredRRSet'))->invoke($controller, 7, 'WWW.example.com', 'A');
    }
}
