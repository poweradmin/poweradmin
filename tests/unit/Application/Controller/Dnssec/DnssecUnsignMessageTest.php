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

namespace Poweradmin\Tests\Unit\Application\Controller\Dnssec;

use PHPUnit\Framework\Attributes\CoversClass;
use Poweradmin\Application\Controller\Dnssec\DnssecController;
use Poweradmin\Application\Controller\RequestHalted;
use Poweradmin\Domain\Model\CryptoKey;
use Poweradmin\Domain\Port\DnssecProviderInterface;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Zone\ZoneSigningOutcome;
use Poweradmin\Domain\Service\Zone\ZoneSigningResult;
use Poweradmin\Domain\Service\Zone\ZoneSigningService;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;

#[CoversClass(DnssecController::class)]
class DnssecUnsignMessageTest extends SeamControllerTestCase
{
    private const ZONE_ID = 12;

    private ZoneSigningOutcome $outcome = ZoneSigningOutcome::UNSIGNED;

    protected function setUp(): void
    {
        parent::setUp();

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('canViewZone')->willReturn(true);
        $permissions->method('canManageDnssecForZone')->willReturn(true);

        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('zoneIdExists')->willReturn(true);
        $domains->method('getDomainNameById')->willReturn('example.com');
        $domains->method('getDomainType')->willReturn('MASTER');

        $dnssec = $this->createMock(DnssecProviderInterface::class);
        $dnssec->method('fetchZoneKeys')->willReturn([new CryptoKey(3, 'zsk', 256, 'ECDSAP256SHA256', true, '256 3 13 AAAA', [])]);
        $dnssec->method('isDnssecEnabled')->willReturn(true);

        $signing = $this->createMock(ZoneSigningService::class);
        $signing->method('unsign')->willReturnCallback(fn(): ZoneSigningResult => new ZoneSigningResult($this->outcome));

        $this->factory->method('permissionService')->willReturn($permissions);
        $this->factory->method('domainRepository')->willReturn($domains);
        $this->factory->method('dnssecProvider')->willReturn($dnssec);
        $this->factory->method('zoneSigningService')->willReturn($signing);
    }

    private function controller(): DnssecController
    {
        return new DnssecController(['id' => (string)self::ZONE_ID] + $this->requestData(), true, $this->environment($this->configure(['dnssec' => ['enabled' => true]])));
    }

    public function testASuccessfulUnsignLeavesItsConfirmationForTheZoneEditPage(): void
    {
        $this->post(['unsign_zone' => '1']);

        try {
            $this->controller()->run();
            $this->fail('Expected a redirect to the zone edit page.');
        } catch (RequestHalted $halt) {
            $this->assertSame(RequestHalted::KIND_REDIRECT, $halt->kind);
        }

        $this->assertSame([['success', 'Zone has been unsigned successfully.']], $this->messagesFor('edit'));
        $this->assertSame([], $this->messagesFor('dnssec'));
    }

    public function testAFailedUnsignStaysOnTheDnssecPage(): void
    {
        $this->outcome = ZoneSigningOutcome::UNSECURE_FAILED;
        $this->post(['unsign_zone' => '1']);

        $this->controller()->run();

        $this->assertSame('dnssec.html', $this->renderedTemplate());
        $this->assertSame([], $this->messagesFor('edit'));
    }
}
