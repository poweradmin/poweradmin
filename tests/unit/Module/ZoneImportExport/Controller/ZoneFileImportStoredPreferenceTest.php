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

namespace Poweradmin\Tests\Unit\Module\ZoneImportExport\Controller;

use PHPUnit\Framework\TestCase;
use Poweradmin\Module\ZoneImportExport\Controller\ZoneFileImportController;
use ReflectionMethod;

/**
 * Import's "skip existing" must recognise an older KX or AFSDB row that kept its number only in prio.
 */
class ZoneFileImportStoredPreferenceTest extends TestCase
{
    private function holds(string $type, string $content, array $rows): bool
    {
        return (new ReflectionMethod(ZoneFileImportController::class, 'storedRowsHoldContent'))->invoke(null, $type, $content, $rows);
    }

    public function testAnOlderRowWithItsNumberInPrioMatchesTheParsedContent(): void
    {
        $this->assertTrue($this->holds('KX', '20 kx.example.com', [['content' => 'other.example.com', 'prio' => 20], ['content' => 'kx.example.com', 'prio' => 20]]));
        $this->assertTrue($this->holds('AFSDB', '2 afs.example.com', [['content' => 'afs.example.com', 'prio' => 2]]));
        $this->assertTrue($this->holds('KX', '20 kx.example.com', [['content' => '20 kx.example.com', 'prio' => 0]]));
    }

    public function testADifferentNumberOrHostIsNotTheSameRecord(): void
    {
        $this->assertFalse($this->holds('KX', '20 kx.example.com', [['content' => 'kx.example.com', 'prio' => 30]]));
        $this->assertFalse($this->holds('KX', '20 kx.example.com', [['content' => 'kx2.example.com', 'prio' => 20]]));
        $this->assertFalse($this->holds('KX', '20 kx.example.com', []));
    }
}
