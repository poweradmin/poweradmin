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

namespace Poweradmin\Tests\Unit\Domain\Service\Dns;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Service\Dns\RecordManager;
use ReflectionClass;
use ReflectionMethod;

/**
 * An AFSDB row saved before the subtype moved into the content holds a bare hostname with
 * the subtype in prio; adding the same record in the new form is a duplicate of it.
 */
class RecordManagerAfsdbOlderFormTest extends TestCase
{
    private function exists(array $stored, string $type, string $content): bool
    {
        $repository = $this->createMock(RecordRepositoryInterface::class);
        $repository->method('getRRSetRecords')->willReturn($stored);
        $manager = (new ReflectionClass(RecordManager::class))->newInstanceWithoutConstructor();

        return (bool)(new ReflectionMethod(RecordManager::class, 'olderPreferenceFormExists'))
            ->invoke($manager, $repository, 1, 'afs.example.com', $type, $content);
    }

    public function testAnOlderRowWithTheSubtypeInPrioIsTheSameRecord(): void
    {
        $stored = [['content' => 'afs1.example.com', 'prio' => 1]];

        $this->assertTrue($this->exists($stored, 'AFSDB', '1 afs1.example.com'));
        $this->assertFalse($this->exists($stored, 'AFSDB', '2 afs1.example.com'));
    }

    public function testARowAlreadyInTheNewFormIsLeftToTheExactCheck(): void
    {
        $this->assertFalse($this->exists([['content' => '1 afs1.example.com', 'prio' => 0]], 'AFSDB', '1 afs1.example.com'));
    }

    public function testOtherTypesAreNotFolded(): void
    {
        $this->assertFalse($this->exists([['content' => 'mail.example.com', 'prio' => 10]], 'MX', '10 mail.example.com'));
    }
}
