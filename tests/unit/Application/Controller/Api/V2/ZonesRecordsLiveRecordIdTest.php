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
use Poweradmin\Application\Controller\Api\V2\ZonesRecordsController;
use Poweradmin\Domain\Service\DnsBackendProvider;
use ReflectionClass;
use ReflectionMethod;

final class ZonesRecordsLiveRecordIdTest extends TestCase
{
    private const MX_SET = [
        ['id' => 'id-10', 'name' => 'example.com', 'type' => 'MX', 'content' => 'mail.example.com', 'prio' => 10],
        ['id' => 'id-30', 'name' => 'example.com', 'type' => 'MX', 'content' => 'mail.example.com', 'prio' => 30],
    ];

    private function liveRecordId(bool $apiBackend, array $stored, array $recordData): int|string
    {
        $controller = (new ReflectionClass(ZonesRecordsController::class))->newInstanceWithoutConstructor();
        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->method('isApiBackend')->willReturn($apiBackend);
        $backend->method('getRecordsByName')->willReturn($stored);
        $backend->expects($this->never())->method('getRecordsByZoneId');
        $property = new \ReflectionProperty(ZonesRecordsController::class, 'backendProvider');
        $property->setValue($controller, $backend);

        return (new ReflectionMethod($controller, 'liveRecordId'))->invoke($controller, 1, $recordData, 'old-id');
    }

    public function testAnMxSiblingAtAnotherPriorityIsNotTakenForTheEditedRecord(): void
    {
        $this->assertSame('id-30', $this->liveRecordId(true, self::MX_SET, ['name' => 'example.com', 'type' => 'MX', 'content' => 'mail.example.com', 'prio' => 30]));
    }

    public function testATargetSubmittedWithItsDotFindsTheStoredRecord(): void
    {
        $stored = [['id' => 'new-id', 'name' => 'www.example.com', 'type' => 'CNAME', 'content' => 'target.example.net', 'prio' => 0]];

        $this->assertSame('new-id', $this->liveRecordId(true, $stored, ['name' => 'www.example.com', 'type' => 'CNAME', 'content' => 'target.example.net.', 'prio' => 0]));
    }

    public function testNoMatchKeepsTheOldId(): void
    {
        $this->assertSame('old-id', $this->liveRecordId(true, self::MX_SET, ['name' => 'example.com', 'type' => 'MX', 'content' => 'mail.example.com', 'prio' => 20]));
    }

    public function testSqlModeKeepsTheIdWithoutALookup(): void
    {
        $this->assertSame('old-id', $this->liveRecordId(false, self::MX_SET, ['name' => 'example.com', 'type' => 'MX', 'content' => 'mail.example.com', 'prio' => 30]));
    }
}
