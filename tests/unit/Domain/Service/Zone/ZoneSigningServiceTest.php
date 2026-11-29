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

namespace Poweradmin\Tests\Unit\Domain\Service\Zone;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Port\DnssecProviderInterface;
use Poweradmin\Domain\Service\Zone\ZoneSigningOutcome;
use Poweradmin\Domain\Service\Zone\ZoneSigningService;
use Poweradmin\Domain\Service\Zone\ZoneValidationService;
use Psr\Log\NullLogger;
use Poweradmin\Domain\Port\ZoneCacheFlusherInterface;

/**
 * Signing is refused before anything moves, bumps the serial only when it
 * goes ahead, and reports what PowerDNS says afterwards rather than what
 * was asked for.
 */
#[CoversClass(ZoneSigningService::class)]
class ZoneSigningServiceTest extends TestCase
{
    private const ZONE_ID = 42;
    private const ZONE = 'example.com';

    private DnssecProviderInterface&MockObject $dnssec;
    private ZoneValidationService&MockObject $validator;
    private SOARecordManagerInterface&MockObject $soa;
    private AuditService&MockObject $audit;

    protected function setUp(): void
    {
        $this->dnssec = $this->createMock(DnssecProviderInterface::class);
        $this->dnssec->method('isDnssecEnabled')->willReturn(true);
        $this->validator = $this->createMock(ZoneValidationService::class);
        $this->validator->method('validateZoneForDnssec')->willReturn(['valid' => true, 'issues' => []]);
        $this->soa = $this->createMock(SOARecordManagerInterface::class);
        $this->audit = $this->createMock(AuditService::class);
    }

    public function testSigningBumpsTheSerialSecuresRectifiesAndAudits(): void
    {
        $this->dnssec->method('fetchZoneSecured')->willReturnOnConsecutiveCalls(false, true);
        $this->dnssec->expects($this->once())->method('secureZone')->with(self::ZONE)->willReturn(true);
        $this->dnssec->expects($this->once())->method('rectifyZone')->with(self::ZONE)->willReturn(true);
        $this->soa->expects($this->once())->method('updateSOASerial')->with(self::ZONE_ID, true)->willReturn(true);
        $this->audit->expects($this->once())->method('logDnssecSignZone')->with(self::ZONE_ID, self::ZONE);

        $this->assertSame(ZoneSigningOutcome::SIGNED, $this->service()->sign(self::ZONE_ID, self::ZONE)->outcome);
    }

    public function testAnInvalidZoneIsRefusedBeforeTheSerialMoves(): void
    {
        $this->validator = $this->createMock(ZoneValidationService::class);
        $this->validator->method('validateZoneForDnssec')->willReturn(['valid' => false, 'issues' => []]);
        $this->validator->method('getFormattedErrorMessage')->willReturn('No NS records');
        $this->dnssec->method('fetchZoneSecured')->willReturn(false);
        $this->dnssec->expects($this->never())->method('secureZone');
        $this->soa->expects($this->never())->method('updateSOASerial');

        $result = $this->service()->sign(self::ZONE_ID, self::ZONE);

        $this->assertSame(ZoneSigningOutcome::INVALID_ZONE, $result->outcome);
        $this->assertSame('No NS records', $result->detail);
    }

    public function testPresignedAndAlreadySignedZonesAreLeftAlone(): void
    {
        $this->dnssec->method('isZonePresigned')->willReturnOnConsecutiveCalls(true, false);
        $this->dnssec->method('fetchZoneSecured')->willReturn(true);
        $this->dnssec->expects($this->never())->method('secureZone');

        $this->assertSame(ZoneSigningOutcome::PRESIGNED, $this->service()->sign(self::ZONE_ID, self::ZONE)->outcome);
        $this->assertSame(ZoneSigningOutcome::ALREADY_SIGNED, $this->service()->sign(self::ZONE_ID, self::ZONE)->outcome);
    }

    public function testAProviderSuccessThatDoesNotShowUpIsReportedAsUnverified(): void
    {
        $this->dnssec->method('fetchZoneSecured')->willReturn(false);
        $this->dnssec->method('secureZone')->willReturn(true);
        $this->dnssec->expects($this->never())->method('rectifyZone');
        $this->audit->expects($this->never())->method('logDnssecSignZone');

        $this->assertSame(ZoneSigningOutcome::VERIFY_FAILED, $this->service()->sign(self::ZONE_ID, self::ZONE)->outcome);
    }

    /** @return array<string, array{0: string}> */
    public static function readOnlyTypeProvider(): array
    {
        return ['secondary' => ['SLAVE'], 'consumer' => ['CONSUMER']];
    }

    private function readOnlyService(string $type): ZoneSigningService
    {
        $repo = $this->createMock(DomainRepositoryInterface::class);
        $repo->method('getDomainType')->willReturn($type);

        return new ZoneSigningService($this->dnssec, $this->validator, $this->soa, $this->audit, new NullLogger(), null, true, $repo);
    }

    #[DataProvider('readOnlyTypeProvider')]
    public function testSigningAReadOnlyZoneIsRefusedBeforeAnythingMoves(string $type): void
    {
        $this->dnssec->method('fetchZoneSecured')->willReturn(false);
        $this->dnssec->expects($this->never())->method('secureZone');
        $this->soa->expects($this->never())->method('updateSOASerial');
        $this->audit->expects($this->never())->method('logDnssecSignZone');

        $this->assertSame(ZoneSigningOutcome::READ_ONLY_ZONE, $this->readOnlyService($type)->sign(self::ZONE_ID, self::ZONE)->outcome);
    }

    #[DataProvider('readOnlyTypeProvider')]
    public function testUnsigningAReadOnlyZoneIsStillAllowedAndLeavesItsSerialAlone(string $type): void
    {
        $this->soa->expects($this->never())->method('updateSOASerial');
        $this->dnssec->method('fetchZoneSecured')->willReturnOnConsecutiveCalls(true, false);
        $this->dnssec->expects($this->once())->method('unsecureZone')->willReturn(true);

        $this->assertSame(ZoneSigningOutcome::UNSIGNED, $this->readOnlyService($type)->unsign(self::ZONE_ID, self::ZONE)->outcome);
    }

    public function testUnsigningBumpsTheSerialOnlyAfterItTook(): void
    {
        $this->dnssec->method('fetchZoneSecured')->willReturnOnConsecutiveCalls(true, false);
        $this->dnssec->expects($this->once())->method('unsecureZone')->with(self::ZONE)->willReturn(true);
        $this->soa->expects($this->once())->method('updateSOASerial')->with(self::ZONE_ID, true)->willReturn(true);
        $this->audit->expects($this->once())->method('logDnssecUnsignZone')->with(self::ZONE_ID, self::ZONE);

        $this->assertSame(ZoneSigningOutcome::UNSIGNED, $this->service()->unsign(self::ZONE_ID, self::ZONE)->outcome);
    }

    public function testAFailedUnsignLeavesTheSerialAlone(): void
    {
        $this->dnssec->method('fetchZoneSecured')->willReturn(true);
        $this->dnssec->method('unsecureZone')->willReturn(false);
        $this->soa->expects($this->never())->method('updateSOASerial');

        $this->assertSame(ZoneSigningOutcome::UNSECURE_FAILED, $this->service()->unsign(self::ZONE_ID, self::ZONE)->outcome);
    }

    public function testAZoneStateNobodyCouldReadIsReportedAsUnreachableBeforeAnythingMoves(): void
    {
        $this->dnssec->method('fetchZoneSecured')->willReturn(null);
        $this->dnssec->expects($this->never())->method('isDnssecEnabled');
        $this->dnssec->expects($this->never())->method('secureZone');
        $this->dnssec->expects($this->never())->method('unsecureZone');
        $this->soa->expects($this->never())->method('updateSOASerial');

        $this->assertSame(ZoneSigningOutcome::UNREACHABLE, $this->service()->sign(self::ZONE_ID, self::ZONE)->outcome);
        $this->assertSame(ZoneSigningOutcome::UNREACHABLE, $this->service()->unsign(self::ZONE_ID, self::ZONE)->outcome);
    }

    public function testASigningPowerDnsAcceptedButDidNotConfirmIsStillRectifiedAndAudited(): void
    {
        $this->dnssec->method('fetchZoneSecured')->willReturnOnConsecutiveCalls(false, null);
        $this->dnssec->method('secureZone')->willReturn(true);
        $this->dnssec->expects($this->once())->method('rectifyZone')->with(self::ZONE);
        $this->audit->expects($this->once())->method('logDnssecSignZone')->with(self::ZONE_ID, self::ZONE);

        $this->assertSame(ZoneSigningOutcome::UNCONFIRMED, $this->service()->sign(self::ZONE_ID, self::ZONE)->outcome);
    }

    public function testAnUnsigningPowerDnsAcceptedButDidNotConfirmStillBumpsTheSerialAndAudits(): void
    {
        $this->dnssec->method('fetchZoneSecured')->willReturnOnConsecutiveCalls(true, null);
        $this->dnssec->method('unsecureZone')->willReturn(true);
        $this->soa->expects($this->once())->method('updateSOASerial')->with(self::ZONE_ID, true)->willReturn(true);
        $this->audit->expects($this->once())->method('logDnssecUnsignZone')->with(self::ZONE_ID, self::ZONE);

        $this->assertSame(ZoneSigningOutcome::UNCONFIRMED, $this->service()->unsign(self::ZONE_ID, self::ZONE)->outcome);
    }

    private function service(?ZoneCacheFlusherInterface $flusher = null, bool $dnssecEnabled = true): ZoneSigningService
    {
        return new ZoneSigningService(
            $this->dnssec,
            $this->validator,
            $this->soa,
            $this->audit,
            new NullLogger(),
            $flusher,
            $dnssecEnabled
        );
    }

    public function testNeitherSigningNorUnsigningTouchesPowerDnsWhileTheFlagIsOff(): void
    {
        $this->dnssec->method('fetchZoneSecured')->willReturn(true);
        $this->dnssec->expects($this->never())->method('secureZone');
        $this->dnssec->expects($this->never())->method('unsecureZone');
        $service = $this->service(null, false);

        $this->assertSame(ZoneSigningOutcome::SERVER_DISABLED, $service->sign(self::ZONE_ID, self::ZONE)->outcome);
        $this->assertSame(ZoneSigningOutcome::SERVER_DISABLED, $service->unsign(self::ZONE_ID, self::ZONE)->outcome);
    }

    public function testSigningAndUnsigningTellPowerDnsOnceTheZoneChanged(): void
    {
        $this->dnssec->method('fetchZoneSecured')->willReturnOnConsecutiveCalls(false, true, true, false);
        $this->dnssec->method('secureZone')->willReturn(true);
        $this->dnssec->method('unsecureZone')->willReturn(true);
        $flusher = $this->createMock(ZoneCacheFlusherInterface::class);
        $flusher->expects($this->exactly(2))->method('flushZone')->with(self::ZONE);
        $service = $this->service($flusher);

        $this->assertSame(ZoneSigningOutcome::SIGNED, $service->sign(self::ZONE_ID, self::ZONE)->outcome);
        $this->assertSame(ZoneSigningOutcome::UNSIGNED, $service->unsign(self::ZONE_ID, self::ZONE)->outcome);
    }

    public function testAFailedUnsignDoesNotFlush(): void
    {
        $this->dnssec->method('fetchZoneSecured')->willReturn(true);
        $this->dnssec->method('unsecureZone')->willReturn(false);
        $flusher = $this->createMock(ZoneCacheFlusherInterface::class);
        $flusher->expects($this->never())->method('flushZone');

        $this->assertSame(ZoneSigningOutcome::UNSECURE_FAILED, $this->service($flusher)->unsign(self::ZONE_ID, self::ZONE)->outcome);
    }

    public function testAFailedSignStillFlushesTheSerialItBumped(): void
    {
        $this->dnssec->method('fetchZoneSecured')->willReturn(false);
        $this->dnssec->method('secureZone')->willReturn(false);
        $this->soa->expects($this->once())->method('updateSOASerial')->with(self::ZONE_ID, true);
        $flusher = $this->createMock(ZoneCacheFlusherInterface::class);
        $flusher->expects($this->once())->method('flushZone')->with(self::ZONE);

        $this->assertSame(ZoneSigningOutcome::SECURE_FAILED, $this->service($flusher)->sign(self::ZONE_ID, self::ZONE)->outcome);
    }
}
