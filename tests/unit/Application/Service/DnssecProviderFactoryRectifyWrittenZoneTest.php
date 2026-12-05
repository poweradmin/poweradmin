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


namespace Poweradmin\Tests\Unit\Application\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\DnssecProviderFactory;
use Poweradmin\Domain\Service\DnssecProvider;
use Poweradmin\Infrastructure\Configuration\ConfigurationInterface;
use Poweradmin\Infrastructure\Service\DnsSecApiProvider;

/**
 * With the API backend PowerDNS rectifies its own writes, so an unsigned zone is left alone
 * instead of walking it (#1812); the SQL backend and an unknown state still rectify.
 */
class DnssecProviderFactoryRectifyWrittenZoneTest extends TestCase
{
    private function config(string $backend): ConfigurationInterface
    {
        $config = $this->createMock(ConfigurationInterface::class);
        $config->method('get')->willReturnCallback(static fn(string $section, string $key): mixed => $section === 'dns' && $key === 'backend' ? $backend : null);

        return $config;
    }

    public function testAnUnsignedZoneIsNotRectifiedOnTheApiBackend(): void
    {
        $provider = $this->createMock(DnsSecApiProvider::class);
        $provider->method('isZoneUnsigned')->with('example.com')->willReturn(true);
        $provider->expects($this->never())->method('rectifyZone');

        $this->assertTrue(DnssecProviderFactory::rectifyWrittenZone($provider, $this->config('api'), 'example.com'));
    }

    /** @return array<string, array{0: bool, 1: string, 2: bool}> */
    public static function rectifyingCases(): array
    {
        return [
            'signed zone, API backend' => [false, 'api', true],
            'unsigned zone, SQL backend' => [true, 'sql', true],
            'unknown state, API backend' => [false, 'api', false],
        ];
    }

    #[DataProvider('rectifyingCases')]
    public function testTheZoneIsRectified(bool $unsigned, string $backend, bool $rectifyResult): void
    {
        $provider = $this->createMock(DnsSecApiProvider::class);
        $provider->method('isZoneUnsigned')->willReturn($unsigned);
        $provider->expects($this->once())->method('rectifyZone')->with('example.com')->willReturn($rectifyResult);

        $this->assertSame($rectifyResult, DnssecProviderFactory::rectifyWrittenZone($provider, $this->config($backend), 'example.com'));
    }

    public function testAnotherProviderAlwaysRectifies(): void
    {
        $provider = $this->createMock(DnssecProvider::class);
        $provider->expects($this->once())->method('rectifyZone')->with('example.com')->willReturn(true);

        $this->assertTrue(DnssecProviderFactory::rectifyWrittenZone($provider, $this->config('api'), 'example.com'));
    }
}
