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

namespace Poweradmin\Tests\Unit\Infrastructure\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use ReflectionMethod;

class ApiDnsBackendProviderTrailingDotTest extends TestCase
{
    #[DataProvider('contentProvider')]
    public function testStripsTheDotOfANameButKeepsTheRoot(string $type, string $content, string $expected): void
    {
        $method = new ReflectionMethod(ApiDnsBackendProvider::class, 'stripTrailingDotFromContent');

        $this->assertSame($expected, $method->invoke(null, $type, $content));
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
}
