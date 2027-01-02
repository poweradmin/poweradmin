<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2027 Poweradmin Development Team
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

use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\Dns\DnsFormatter;

#[CoversMethod(DnsFormatter::class, 'stripTrailingDotFromContent')]
#[CoversMethod(DnsFormatter::class, 'apiStoredForm')]
class DnsFormatterTrailingDotTest extends TestCase
{
    #[DataProvider('contentProvider')]
    public function testStripsTheDotOfANameButKeepsTheRoot(string $type, string $content, string $expected): void
    {
        $this->assertSame($expected, DnsFormatter::stripTrailingDotFromContent($type, $content));
    }

    /** @return array<string, array{string, string, string}> */
    public static function contentProvider(): array
    {
        return [
            'mail server' => ['MX', 'mail.example.com.', 'mail.example.com'],
            'service' => ['SRV', '5 5060 sip.example.com.', '5 5060 sip.example.com'],
            'null MX' => ['MX', '.', '.'],
            'service not available' => ['SRV', '0 0 .', '0 0 .'],
            'CNAME to the root' => ['CNAME', '.', '.'],
            'KX to the root' => ['KX', '0 .', '0 .'],
            'AFSDB to the root' => ['AFSDB', '1 .', '1 .'],
            'other type' => ['TXT', '"a."', '"a."'],
        ];
    }

    #[DataProvider('soaProvider')]
    public function testDotsBothSoaNamesInTheApiStoredForm(string $content, string $expected): void
    {
        $this->assertSame($expected, DnsFormatter::apiStoredForm('SOA', $content));
    }

    /** @return array<string, array{string, string}> */
    public static function soaProvider(): array
    {
        $stored = 'ns1.example.com. hostmaster.example.com. 2024010101 10800 3600 604800 3600';

        return [
            'no dots' => ['ns1.example.com hostmaster.example.com 2024010101 10800 3600 604800 3600', $stored],
            'primary dotted' => ['ns1.example.com. hostmaster.example.com 2024010101 10800 3600 604800 3600', $stored],
            'mailbox dotted' => ['ns1.example.com hostmaster.example.com. 2024010101 10800 3600 604800 3600', $stored],
            'already stored' => [$stored, $stored],
            'two dots' => ['ns1.example.com.. hostmaster.example.com. 1 2 3 4 5', 'ns1.example.com.. hostmaster.example.com. 1 2 3 4 5'],
            'field missing' => ['ns1.example.com hostmaster.example.com 1 2 3 4', 'ns1.example.com hostmaster.example.com 1 2 3 4'],
        ];
    }
}
