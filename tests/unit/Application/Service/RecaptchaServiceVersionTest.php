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

namespace Poweradmin\Tests\Unit\Application\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\RecaptchaService;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;

/**
 * The login templates render v3 for anything but 'v2'; verification must agree,
 * or an odd version value would skip the v3 score check.
 */
class RecaptchaServiceVersionTest extends TestCase
{
    #[DataProvider('versions')]
    public function testVersionIsNormalised(mixed $configured, string $expected): void
    {
        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(
            fn(string $group, string $key, mixed $default = null) => $key === 'recaptcha.version' ? $configured : $default
        );

        $this->assertSame($expected, (new RecaptchaService($config))->getVersion());
        $this->assertSame($expected, RecaptchaService::normalizeVersion($configured));
    }

    public static function versions(): array
    {
        return [
            'v3' => ['v3', 'v3'],
            'v2' => ['v2', 'v2'],
            'upper v2' => ['V2', 'v2'],
            'padded v2' => [' v2 ', 'v2'],
            'upper v3' => ['V3', 'v3'],
            'padded v3' => ['v3 ', 'v3'],
            'unknown' => ['3', 'v3'],
            'empty' => ['', 'v3'],
            'null' => [null, 'v3'],
        ];
    }
}
