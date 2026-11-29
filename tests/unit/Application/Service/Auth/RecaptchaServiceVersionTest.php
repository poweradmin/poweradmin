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
declare(strict_types=1);

namespace Poweradmin\Tests\Unit\Application\Service\Auth;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\Auth\RecaptchaService;
use TestHelpers\FakeConfiguration;

/**
 * The login form renders v3 for anything but v2, so the service must score the same way.
 */
#[CoversClass(RecaptchaService::class)]
final class RecaptchaServiceVersionTest extends TestCase
{
    /**
     * @return array<string, array{mixed, string}>
     */
    public static function versions(): array
    {
        return [
            'v2' => ['v2', 'v2'],
            'upper v2' => ['V2', 'v2'],
            'padded v2' => [' v2 ', 'v2'],
            'v3' => ['v3', 'v3'],
            'upper v3' => ['V3', 'v3'],
            'padded v3' => ['v3 ', 'v3'],
            'unknown' => ['v4', 'v3'],
            'empty' => ['', 'v3'],
            'not a string' => [3, 'v3'],
        ];
    }

    #[DataProvider('versions')]
    public function testVersionIsNormalised(mixed $configured, string $expected): void
    {
        $service = new RecaptchaService(new FakeConfiguration(['security' => ['recaptcha.version' => $configured]]));

        $this->assertSame($expected, $service->getVersion());
        $this->assertSame($expected, RecaptchaService::normalizeVersion($configured));
    }

    public function testUnsetVersionIsV3(): void
    {
        $this->assertSame('v3', (new RecaptchaService(new FakeConfiguration([])))->getVersion());
    }
}
