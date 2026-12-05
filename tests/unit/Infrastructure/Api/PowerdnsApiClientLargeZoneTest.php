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

namespace Poweradmin\Tests\Unit\Infrastructure\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Error\ApiErrorException;
use Poweradmin\Infrastructure\Api\HttpClient;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Session\ApiStatusService;
use Poweradmin\Infrastructure\Session\ArraySession;
use Poweradmin\Infrastructure\Session\LargeZoneRegistry;

#[CoversClass(PowerdnsApiClient::class)]
#[CoversClass(LargeZoneRegistry::class)]
class PowerdnsApiClientLargeZoneTest extends TestCase
{
    private const FULL = '/api/v1/servers/localhost/zones/big.example.';

    private int $serial = 10;
    private bool $fullReadFails = true;
    private bool $oversize = false;
    private bool $writeTimesOut = false;
    private bool $probeFails = false;

    /** @var list<string> */
    private array $requests = [];

    private function client(?ArraySession $session = null, int $timeout = 10): PowerdnsApiClient
    {
        $http = $this->createMock(HttpClient::class);
        $http->method('getTimeout')->willReturn($timeout);
        $http->method('makeRequest')->willReturnCallback(function (string $method, string $endpoint): array {
            if ($method === 'PATCH') {
                // PowerDNS moves the serial on a write, even one the caller gave up waiting for
                $this->serial++;
                if ($this->writeTimesOut) {
                    throw new ApiErrorException('slow', 0, null, [HttpClient::DETAIL_TIMED_OUT => true]);
                }

                return ['responseCode' => 204, 'data' => []];
            }
            $this->requests[] = $endpoint;
            if (str_ends_with($endpoint, 'rrsets=false')) {
                if ($this->probeFails) {
                    throw new ApiErrorException('busy', 0, null, ['http_code' => 503]);
                }

                return ['responseCode' => 200, 'data' => ['name' => 'big.example.', 'serial' => $this->serial]];
            }
            if ($this->fullReadFails) {
                throw new ApiErrorException('too big', 0, null, [
                    $this->oversize ? HttpClient::DETAIL_TOO_LARGE : HttpClient::DETAIL_TIMED_OUT => true,
                ]);
            }

            return ['responseCode' => 200, 'data' => ['name' => 'big.example.', 'serial' => $this->serial, 'rrsets' => []]];
        });
        $session ??= new ArraySession();

        return new PowerdnsApiClient($http, 'localhost', new ApiStatusService($session), null, '5.1.0', new LargeZoneRegistry($session));
    }

    private function fullReads(): int
    {
        return count(array_filter($this->requests, static fn(string $e): bool => $e === self::FULL));
    }

    public function testATimedOutFullReadIsNotAskedForAgainInTheSession(): void
    {
        $session = new ArraySession();

        $this->assertNull($this->client($session)->getZone('big.example.'));
        $this->assertSame(1, $this->fullReads());

        // A later request (a new client over the same session) is refused without a full read
        $second = $this->client($session);
        $this->assertNull($second->getZone('big.example.'));
        $this->assertSame(1, $this->fullReads());
        $this->assertTrue($second->isZoneTooLarge('big.example.'));
    }

    public function testAnOversizedAnswerMarksTheZoneToo(): void
    {
        $this->oversize = true;
        $session = new ArraySession();

        $this->client($session)->getZone('big.example.');

        $this->assertTrue($this->client($session)->isZoneTooLarge('big.example.'));
    }

    public function testAChangedSerialLiftsTheMarkerAndTheZoneIsReadAgain(): void
    {
        $session = new ArraySession();
        $this->client($session)->getZone('big.example.');

        $this->serial = 11;
        $this->fullReadFails = false;
        $client = $this->client($session);

        $this->assertNotNull($client->getZone('big.example.'));
        $this->assertSame(2, $this->fullReads());
        $this->assertFalse($this->client($session)->isZoneTooLarge('big.example.'));
    }

    public function testAFailedSerialProbeKeepsTheMarkerAndOnlyAMovedSerialDropsIt(): void
    {
        $session = new ArraySession();
        $this->client($session)->getZone('big.example.');

        $this->probeFails = true;
        $this->assertTrue($this->client($session)->isZoneTooLarge('big.example.'));
        $this->assertTrue((new LargeZoneRegistry($session))->knows('big.example.'));

        $this->probeFails = false;
        $this->assertTrue($this->client($session)->isZoneTooLarge('big.example.'));

        $this->serial = 11;
        $this->assertFalse($this->client($session)->isZoneTooLarge('big.example.'));
    }

    public function testTheRefusalErrorSaysWhetherTheZoneIsTooLargeOrItsReadFailed(): void
    {
        $tooLarge = new ArraySession();
        $this->client($tooLarge)->getZone('big.example.');
        $status = new ApiStatusService($tooLarge);
        $this->client($tooLarge)->getZone('big.example.');
        $this->assertStringContainsString('too large', (string)($status->getLastError()['message'] ?? ''));

        $failed = new ArraySession();
        $this->fullReadFails = false;
        $client = $this->client($failed);
        $client->markZoneTooLarge('big.example.', LargeZoneRegistry::REASON_FAILED);
        $this->assertNull($client->getZone('big.example.'));
        $message = (string)((new ApiStatusService($failed))->getLastError()['message'] ?? '');
        $this->assertStringContainsString('could not be read', $message);
        $this->assertStringNotContainsString('too large', $message);
    }

    public function testAWriteCarriesTheMarkerToTheNewSerialSoThePageDoesNotReadTheZoneAgain(): void
    {
        $session = new ArraySession();
        $this->client($session)->getZone('big.example.');
        $this->requests = [];

        $writer = $this->client($session);
        $this->assertTrue($writer->patchZoneRRsets('big.example.', [['name' => 'a.big.example.', 'type' => 'A', 'changetype' => 'REPLACE', 'records' => []]]));

        $next = $this->client($session);
        $this->assertTrue($next->isZoneTooLarge('big.example.'));
        $this->assertNull($next->getZone('big.example.'));
        $this->assertSame(0, $this->fullReads());
    }

    public function testAWriteThatTimedOutStillCarriesTheMarkerBecauseItMayHaveLanded(): void
    {
        $session = new ArraySession();
        $this->client($session)->getZone('big.example.');
        $this->requests = [];

        $this->writeTimesOut = true;
        $this->assertFalse($this->client($session)->patchZoneRRsets('big.example.', []));

        $next = $this->client($session);
        $this->assertTrue($next->isZoneTooLarge('big.example.'));
        $this->assertNull($next->getZone('big.example.'));
        $this->assertSame(0, $this->fullReads());
    }

    public function testCarryingTheMarkerDoesNotRenewItsRetryWindow(): void
    {
        $session = new ArraySession();
        $this->client($session)->getZone('big.example.');
        $entries = $session->get('pdns_api_large_zones');
        $entries['big.example.']['at'] = time() - LargeZoneRegistry::RETRY_AFTER + 5;
        $session->set('pdns_api_large_zones', $entries);

        $this->client($session)->patchZoneRRsets('big.example.', []);

        $this->assertSame($entries['big.example.']['at'], $session->get('pdns_api_large_zones')['big.example.']['at']);
    }

    public function testAWriteToAZoneThatWasNeverMarkedLeavesItUnmarked(): void
    {
        $session = new ArraySession();
        $this->fullReadFails = false;
        $this->client($session)->patchZoneRRsets('big.example.', []);

        $this->assertFalse($this->client($session)->isZoneTooLarge('big.example.'));
    }

    public function testAChangedTimeoutLiftsTheMarker(): void
    {
        $session = new ArraySession();
        $this->client($session, 10)->getZone('big.example.');

        $this->assertTrue($this->client($session, 10)->isZoneTooLarge('big.example.'));
        $this->assertFalse($this->client($session, 60)->isZoneTooLarge('big.example.'));
    }

    public function testTheMarkerExpiresSoOneSlowMomentDoesNotLockAZoneOut(): void
    {
        $session = new ArraySession();
        $this->client($session)->getZone('big.example.');
        $entries = $session->get('pdns_api_large_zones');
        $entries['big.example.']['at'] -= LargeZoneRegistry::RETRY_AFTER + 1;
        $session->set('pdns_api_large_zones', $entries);

        $this->assertFalse($this->client($session)->isZoneTooLarge('big.example.'));
    }

    public function testOtherFailuresDoNotMarkTheZone(): void
    {
        $session = new ArraySession();
        $http = $this->createMock(HttpClient::class);
        $http->method('getTimeout')->willReturn(10);
        $http->method('makeRequest')->willReturnCallback(static function (string $method, string $endpoint): array {
            if (str_ends_with($endpoint, 'rrsets=false')) {
                return ['responseCode' => 200, 'data' => ['name' => 'big.example.', 'serial' => 10]];
            }
            throw new ApiErrorException('Connection refused', 0, null, ['error' => 'Connection refused']);
        });
        $client = new PowerdnsApiClient($http, 'localhost', new ApiStatusService($session), null, '5.1.0', new LargeZoneRegistry($session));

        $this->assertNull($client->getZone('big.example.'));
        $this->assertFalse((new LargeZoneRegistry($session))->knows('big.example.'));
    }

    public function testAnUnreadableSerialRightAfterATimeoutStillMarksTheZone(): void
    {
        $session = new ArraySession();
        $http = $this->createMock(HttpClient::class);
        $http->method('getTimeout')->willReturn(10);
        $http->method('makeRequest')->willThrowException(new ApiErrorException('slow', 0, null, [HttpClient::DETAIL_TIMED_OUT => true]));
        $client = new PowerdnsApiClient($http, 'localhost', new ApiStatusService($session), null, '5.1.0', new LargeZoneRegistry($session));

        $this->assertNull($client->getZone('big.example.'));

        $this->assertTrue($client->isZoneTooLarge('big.example.'), 'the next page view must not repeat the full read');
    }

    public function testNarrowReadsAreNeverRefused(): void
    {
        $session = new ArraySession();
        $this->client($session)->getZone('big.example.');

        $client = $this->client($session);
        $this->assertSame(10, $client->getZone('big.example.', false)['serial']);
    }

    public function testWithoutASessionEveryFullReadIsAttempted(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects($this->exactly(2))->method('makeRequest')
            ->willThrowException(new ApiErrorException('slow', 0, null, [HttpClient::DETAIL_TIMED_OUT => true]));
        $client = new PowerdnsApiClient($http, 'localhost', new ApiStatusService(new ArraySession()), null, '5.1.0');

        $this->assertNull($client->getZone('big.example.'));
        $this->assertNull($client->getZone('big.example.'));
        $this->assertFalse($client->isZoneTooLarge('big.example.'));
    }

    public function testBeforePowerDns5TheRrsetFallbackIsNeverRefusedSoSavesKeepWorking(): void
    {
        $session = new ArraySession();
        $this->client($session)->getZone('big.example.');
        $this->fullReadFails = false;
        $http = $this->createMock(HttpClient::class);
        $http->method('getTimeout')->willReturn(10);
        $http->method('makeRequest')->willReturn(['responseCode' => 200, 'data' => ['name' => 'big.example.', 'serial' => 10, 'rrsets' => []]]);
        $old = new PowerdnsApiClient($http, 'localhost', new ApiStatusService($session), null, '4.9.0', new LargeZoneRegistry($session));

        $this->assertNotNull($old->getZoneRrset('big.example.', 'www.big.example.', 'A'));
    }

    public function testARefusedReadLeavesAnErrorSoConsistencyChecksDoNotTrustTheEmptyResult(): void
    {
        $session = new ArraySession();
        $this->client($session)->getZone('big.example.');
        (new ApiStatusService($session))->clearError();

        $this->assertNull($this->client($session)->getZone('big.example.'));

        $error = (new ApiStatusService($session))->getLastError();
        $this->assertNotNull($error, 'ApiConsistencyChecks::soaRecords() distrusts an empty read that left an error');
        $this->assertStringContainsString('too large', $error['message']);
    }

    public function testAProbeThatAnswersAfterAnUnreadableMarkingKeepsTheZoneMarked(): void
    {
        $session = new ArraySession();
        (new LargeZoneRegistry($session))->remember('big.example.', '?/10');

        $client = $this->client($session);

        $this->assertTrue($client->isZoneTooLarge('big.example.'));
        $this->assertTrue($client->isZoneTooLarge('big.example.'), 'the new state was stored');
        $this->assertTrue((new LargeZoneRegistry($session))->matches('big.example.', '10/10'));
    }
}
