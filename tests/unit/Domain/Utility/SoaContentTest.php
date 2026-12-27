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

namespace Poweradmin\Tests\Unit\Domain\Utility;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Utility\SoaContent;

class SoaContentTest extends TestCase
{
    public function testParsesSevenFieldsIntoNamedParts(): void
    {
        $this->assertSame(
            [
                'primary_ns' => 'ns1.example.com.',
                'hostmaster' => 'hostmaster.example.com.',
                'serial' => '2026100501',
                'refresh' => '28800',
                'retry' => '7200',
                'expire' => '604800',
                'minimum' => '86400',
            ],
            SoaContent::parse('ns1.example.com. hostmaster.example.com. 2026100501 28800 7200 604800 86400')
        );
    }

    public function testFewerThanSevenFieldsReturnsNull(): void
    {
        $this->assertNull(SoaContent::parse('ns1.example.com. hostmaster.example.com. 1'));
    }

    public function testMoreThanSevenFieldsReturnsNull(): void
    {
        $this->assertNull(SoaContent::parse('ns1.example.com. hm.example.com. 1 2 3 4 5 6'));
    }

    public function testExtraWhitespaceIsIgnored(): void
    {
        $fields = SoaContent::parse("  ns1.example.com.   hm.example.com.\t1  2 3\n4   5 ");

        $this->assertNotNull($fields);
        $this->assertSame('ns1.example.com.', $fields['primary_ns']);
        $this->assertSame('5', $fields['minimum']);
    }

    public function testEmptyContentReturnsNull(): void
    {
        $this->assertNull(SoaContent::parse(''));
        $this->assertNull(SoaContent::parse("   \t "));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function durations(): array
    {
        return [
            'zero' => ['0', '0s'],
            'seconds' => ['45', '45s'],
            'minutes' => ['300', '5m'],
            'hours' => ['10800', '3h'],
            'default refresh' => ['28800', '8h'],
            'day' => ['86400', '1d'],
            'week' => ['604800', '1w'],
            'mixed' => ['90061', '1d 1h 1m 1s'],
            'weeks and days' => ['1296000', '2w 1d'],
            'not a number' => ['abc', null],
            'negative' => ['-5', null],
            'empty' => ['', null],
            'decimal' => ['1.5', null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('durations')]
    public function testDurationUsesTheLargestWholeUnits(string $seconds, ?string $expected): void
    {
        $this->assertSame($expected, SoaContent::duration($seconds));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function hostmasters(): array
    {
        return [
            'email' => ['hostmaster@example.com', 'hostmaster.example.com'],
            'dot in the local part' => ['dns.admin@example.com', 'dns\\.admin.example.com'],
            'trailing dot' => ['hostmaster@example.com.', 'hostmaster.example.com'],
            'already a name' => ['hostmaster.example.com', 'hostmaster.example.com'],
            'escaped name' => ['dns\\.admin.example.com.', 'dns\\.admin.example.com.'],
            'empty' => ['', ''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostmasters')]
    public function testHostmasterNameTurnsAnEmailAddressIntoADnsName(string $hostmaster, string $expected): void
    {
        $this->assertSame($expected, SoaContent::hostmasterName($hostmaster));
    }
}
