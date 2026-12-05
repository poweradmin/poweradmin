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

namespace Unit\Domain\Service\Dns;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Service\Dns\RecordManager;
use ReflectionMethod;

/**
 * An older AFSDB row kept its subtype only in prio; adding the same record in the
 * "<subtype> <hostname>" form must count as a copy of it.
 */
class RecordManagerOlderAfsdbRowTest extends TestCase
{
    private function foldsToOlderRow(array $rrset, string $type, string $content): bool
    {
        $repository = $this->createMock(RecordRepositoryInterface::class);
        $repository->method('getRRSetRecords')->willReturn($rrset);
        $method = new ReflectionMethod(RecordManager::class, 'matchesOlderRow');

        return $method->invoke(null, $repository, 10, 'afs.example.com', $type, $content);
    }

    public function testAnOlderRowWithItsSubtypeInPrioIsACopy(): void
    {
        $this->assertTrue($this->foldsToOlderRow([['content' => 'db.example.com', 'prio' => 2]], 'AFSDB', '2 db.example.com'));
    }

    public function testAnotherSubtypeIsNotACopy(): void
    {
        $this->assertFalse($this->foldsToOlderRow([['content' => 'db.example.com', 'prio' => 2]], 'AFSDB', '1 db.example.com'));
    }

    public function testAnOlderRowWithPrioZeroFoldsToSubtypeOne(): void
    {
        $this->assertTrue($this->foldsToOlderRow([['content' => 'db.example.com', 'prio' => 0]], 'AFSDB', '1 db.example.com'));
    }

    public function testARowAlreadyInTheNewFormIsLeftToTheExactCheck(): void
    {
        $this->assertFalse($this->foldsToOlderRow([['content' => '2 db.example.com', 'prio' => 0]], 'AFSDB', '2 db.example.com'));
    }

    public function testOtherTypesAreNotFolded(): void
    {
        $this->assertFalse($this->foldsToOlderRow([['content' => 'mail.example.com', 'prio' => 10]], 'MX', '10 mail.example.com'));
    }
}
