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

namespace Poweradmin\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\RecordType;

/**
 * PowerDNS reads the KX preference from the content, so KX keeps it there like the AFSDB subtype.
 */
class RecordTypeKxPreferenceTest extends TestCase
{
    public function testAnOlderKxRowGetsItsPriorityInTheContentAndPriorityZeroMeansTheDefault(): void
    {
        $this->assertSame('20 kx.example.com', RecordType::contentWithPreference('KX', 'kx.example.com', 20));
        $this->assertSame('10 kx.example.com', RecordType::contentWithPreference('KX', 'kx.example.com', 0));
        $this->assertSame('5 kx.example.com', RecordType::contentWithPreference('KX', '5 kx.example.com', 20));
        $this->assertSame('1 afs.example.com', RecordType::contentWithPreference('AFSDB', 'afs.example.com', 0));
        $this->assertSame('mail.example.com', RecordType::contentWithPreference('MX', 'mail.example.com', 10));
    }

    public function testALonePriorityReplacesTheStoredPreference(): void
    {
        $stored = ['type' => 'KX', 'content' => '10 kx.example.com', 'prio' => 0];

        $this->assertSame(['20 kx.example.com', 0], RecordType::mergePreferenceUpdate('KX', $stored, '10 kx.example.com', 20, false, true));
        // A lone 0 is "not given", as beside a bare value
        $this->assertSame(['10 kx.example.com', 0], RecordType::mergePreferenceUpdate('KX', $stored, '10 kx.example.com', 0, false, true));
        // An older row keeps its own number
        $this->assertSame(['30 kx.example.com', 0], RecordType::mergePreferenceUpdate('KX', ['type' => 'KX', 'content' => 'kx.example.com', 'prio' => 30], 'kx.example.com', 0, false, true));
    }

    public function testABareValueKeepsTheStoredPreferenceAndOtherCasesPassThrough(): void
    {
        $stored = ['type' => 'KX', 'content' => '10 kx.example.com', 'prio' => 0];

        $this->assertSame(['10 kx2.example.com', 0], RecordType::mergePreferenceUpdate('KX', $stored, 'kx2.example.com', 0, true, false));
        $this->assertSame(['30 kx2.example.com', 5], RecordType::mergePreferenceUpdate('KX', $stored, '30 kx2.example.com', 5, true, true));
        $this->assertSame(['mail.example.com', 20], RecordType::mergePreferenceUpdate('MX', ['type' => 'MX', 'content' => 'mail.example.com', 'prio' => 10], 'mail.example.com', 20, false, true));
        $this->assertSame(['2 afs.example.com', 0], RecordType::mergePreferenceUpdate('AFSDB', ['type' => 'AFSDB', 'content' => '1 afs.example.com', 'prio' => 0], '1 afs.example.com', 2, false, true));
    }
}
