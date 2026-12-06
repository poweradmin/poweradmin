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
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use ReflectionClass;
use ReflectionMethod;

/**
 * A CNAME RRset replace swaps out the one stored CNAME, so the CNAME existence check
 * must skip it; any other case keeps the new-record id -1.
 */
class ZonesRRSetsReplacedCnameIdTest extends TestCase
{
    public function testTheOneStoredCnameIsTheRecordBeingReplaced(): void
    {
        $this->assertSame(42, $this->replacedCnameId('CNAME', [['id' => 42, 'content' => 'old.example.com']]));
    }

    public function testNoStoredCnameOrMoreThanOneKeepsANewRecordId(): void
    {
        $this->assertSame(-1, $this->replacedCnameId('CNAME', []));
        $this->assertSame(-1, $this->replacedCnameId('CNAME', [['id' => 1], ['id' => 2]]));
    }

    public function testOtherTypesNeverReadTheStoredSet(): void
    {
        $this->assertSame(-1, $this->replacedCnameId('A', null));
    }

    public function testAMultiRecordCnameBodyKeepsANewRecordIdSoTheDuplicateIsRefused(): void
    {
        $this->assertSame(-1, $this->replacedCnameId('CNAME', null, 2));
    }

    /**
     * @param list<array<string, mixed>>|null $stored null when the set must not be read
     */
    private function replacedCnameId(string $type, ?array $stored, int $bodyRecords = 1): int|string
    {
        $records = $this->createMock(RecordRepositoryInterface::class);
        if ($stored === null) {
            $records->expects($this->never())->method('getRRSetRecords');
        } else {
            $records->method('getRRSetRecords')->with(7, 'www.example.com', $type)->willReturn($stored);
        }

        $controller = (new ReflectionClass(ZonesRRSetsController::class))->newInstanceWithoutConstructor();
        $this->set($controller, 'recordRepository', $records);
        $this->set($controller, 'backendProvider', $this->createMock(SqlDnsBackendProvider::class));

        return (new ReflectionMethod($controller, 'replacedCnameId'))->invoke($controller, 7, 'www.example.com', $type, $bodyRecords);
    }

    private function set(object $object, string $property, mixed $value): void
    {
        $prop = new \ReflectionProperty($object, $property);
        $prop->setValue($object, $value);
    }
}
