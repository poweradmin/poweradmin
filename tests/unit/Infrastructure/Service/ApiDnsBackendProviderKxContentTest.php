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

use PHPUnit\Framework\TestCase;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use ReflectionClass;

/**
 * PowerDNS reads the KX preference from the content and wants an absolute exchanger.
 */
class ApiDnsBackendProviderKxContentTest extends TestCase
{
    private function format(string $content, int $prio): string
    {
        $class = new ReflectionClass(ApiDnsBackendProvider::class);
        $method = $class->getMethod('formatRecordContent');

        return $method->invoke($class->newInstanceWithoutConstructor(), 'KX', $content, $prio);
    }

    public function testAKxIsWrittenWithItsPreferenceAndATrailingDot(): void
    {
        $this->assertSame('10 kx.example.com.', $this->format('10 kx.example.com', 0));
        $this->assertSame('10 kx.example.com.', $this->format('10 kx.example.com.', 0));
    }

    public function testABareValueFromAnOlderIdFoldsItsNumberLiterally(): void
    {
        // An id made while the preference sat in prio carries the stored number, 0 included
        $this->assertSame('20 kx.example.com.', $this->format('kx.example.com', 20));
        $this->assertSame('0 kx.example.com.', $this->format('kx.example.com', 0));
    }
}
