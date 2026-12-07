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

namespace Poweradmin\Tests\Unit\Application\Controller\Zone;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use Poweradmin\Application\Controller\RequestHalted;
use Poweradmin\Application\Controller\Zone\EditController;
use Poweradmin\Application\Service\Backend\DnsDataService;
use Poweradmin\Domain\Model\RecordRow;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Port\ZoneReadBackendInterface;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;

/**
 * A zone listed by name only (#1812): the edit page asks for the lookup, never for the full list,
 * and the zone-level permission gate in front of it is the same one the full list sits behind.
 */
#[CoversClass(EditController::class)]
class EditControllerNameLookupTest extends SeamControllerTestCase
{
    private const ZONE_ID = 7;

    /** @var DnsDataService&MockObject */
    private DnsDataService $data;

    /** @var DnsBackendProviderInterface&MockObject */
    private DnsBackendProviderInterface $backend;

    private string $viewLevel = 'all';
    private bool $ownsZone = true;
    private bool $canView = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->data = $this->createMock(DnsDataService::class);
        $this->backend = $this->createMock(DnsBackendProviderInterface::class);
        $this->backend->method('isApiBackend')->willReturn(true);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('getViewPermissionLevel')->willReturnCallback(fn(): string => $this->viewLevel);
        $permissions->method('userOwnsZone')->willReturnCallback(fn(): bool => $this->ownsZone);
        $permissions->method('canViewZone')->willReturnCallback(fn(): bool => $this->canView);
        $permissions->method('getEditPermissionLevelForZone')->willReturn('all');
        $permissions->method('getZoneMetaEditPermissionLevel')->willReturn('none');

        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainNameById')->willReturn('rpz.example');
        $domains->method('getDomainType')->willReturn('NATIVE');

        $this->factory->method('permissionService')->willReturn($permissions);
        $this->factory->method('domainRepository')->willReturn($domains);
        $this->factory->method('dnsDataService')->willReturn($this->data);
    }

    protected function environment(\Poweradmin\Domain\Config\ConfigurationInterface $config): \Poweradmin\Application\Service\ControllerEnvironment
    {
        // The first stub of a method wins, so the provider is planted before the parent plants its own
        $this->factory->method('dnsBackendProvider')->willReturn($this->backend);

        return parent::environment($config);
    }

    private function openPage(array $query): void
    {
        $this->query(['id' => (string)self::ZONE_ID] + $query);
        (new EditController($this->requestData(), true, $this->environment($this->configure(['dns' => ['backend' => 'api']]))))->run();
    }

    public function testAZoneListedByNameIsNeverReadInFullAndShowsNothingBeforeALookup(): void
    {
        $this->backend->method('nameLookupReason')->willReturn(ZoneReadBackendInterface::LOOKUP_CONFIGURED);
        $this->data->expects($this->never())->method('getZoneRecords');
        $this->data->expects($this->never())->method('lookupZoneRecords');

        $this->openPage([]);

        $params = $this->renderedParams();
        $this->assertSame('edit.html', $this->renderedTemplate());
        $this->assertSame('configured', $params['name_lookup_reason']);
        $this->assertFalse($params['lookup_done']);
        $this->assertSame([], $params['records']);
    }

    public function testALookupReadsTheNameAndNotTheList(): void
    {
        $this->backend->method('nameLookupReason')->willReturn(ZoneReadBackendInterface::LOOKUP_TOO_LARGE);
        $this->data->expects($this->never())->method('getZoneRecords');
        $this->data->expects($this->once())->method('lookupZoneRecords')
            ->with(self::ZONE_ID, 'rpz.example', '*.bad1.com', 'CNAME')
            ->willReturn([
                'records' => [RecordRow::fromRow(['id' => 'x', 'domain_id' => self::ZONE_ID, 'name' => '*.bad1.com.rpz.example', 'type' => 'CNAME', 'content' => '.', 'ttl' => 60])],
                'total' => 1,
                'name' => '*.bad1.com.rpz.example',
                'failed' => false,
            ]);

        $this->openPage(['lookup' => ' *.bad1.com ', 'lookup_type' => 'cname']);

        $params = $this->renderedParams();
        $this->assertTrue($params['lookup_done']);
        $this->assertSame('too_large', $params['name_lookup_reason']);
        $this->assertSame('*.bad1.com.rpz.example', $params['lookup_full_name']);
        $this->assertCount(1, $params['records']);
        $this->assertSame('*.bad1.com.rpz.example', $params['records'][0]['name']);
        $this->assertSame('CNAME', $params['lookup_type']);
    }

    public function testTheListFiltersAreIgnoredInLookupMode(): void
    {
        $this->backend->method('nameLookupReason')->willReturn(ZoneReadBackendInterface::LOOKUP_CONFIGURED);
        $this->data->expects($this->never())->method('getZoneRecords');

        $this->openPage(['search' => 'x', 'record_type' => 'A', 'content' => 'y']);

        $params = $this->renderedParams();
        $this->assertSame('', $params['search_term']);
        $this->assertSame('', $params['record_type_filter']);
        $this->assertSame('', $params['content_filter']);
    }

    public function testAZoneThatIsListedKeepsTheFullListAndNoLookup(): void
    {
        $this->backend->method('nameLookupReason')->willReturn(null);
        $this->data->expects($this->once())->method('getZoneRecords')->willReturn(['records' => [], 'total' => 0, 'failed' => false]);
        $this->data->expects($this->never())->method('lookupZoneRecords');
        $this->backend->expects($this->never())->method('rememberUnlistable');

        $this->openPage(['lookup' => 'www']);

        $this->assertSame('', $this->renderedParams()['name_lookup_reason']);
        $this->assertFalse($this->renderedParams()['lookup_done']);
    }

    public function testAFailedFullReadFallsBackToTheLookupForThatView(): void
    {
        $this->backend->method('nameLookupReason')->willReturnCallback(static fn(int $id, bool $failed = false): ?string => $failed ? 'failed' : null);
        $this->data->method('getZoneRecords')->willReturn(['records' => [], 'total' => 0, 'failed' => true]);
        // The next lookup, sort or page click must not repeat the read that failed
        $this->backend->expects($this->once())->method('rememberUnlistable')->with(self::ZONE_ID);

        $this->openPage([]);

        $this->assertSame('failed', $this->renderedParams()['name_lookup_reason']);
        $this->assertNull($this->renderedParams()['record_count']);
    }

    public function testAFullReadThatTimedOutNowMarksTheZoneAndOffersTheLookup(): void
    {
        $calls = 0;
        $this->backend->method('nameLookupReason')->willReturnCallback(function () use (&$calls): ?string {
            return ++$calls > 1 ? 'too_large' : null;
        });
        $this->data->method('getZoneRecords')->willReturnCallback(function (): array {

            return ['records' => [], 'total' => 0, 'failed' => false];
        });

        $this->openPage([]);

        $this->assertSame('too_large', $this->renderedParams()['name_lookup_reason']);
    }

    public function testAUserWhoMayNotSeeTheZoneGetsNoLookupAtAll(): void
    {
        $this->viewLevel = 'own';
        $this->ownsZone = false;
        $this->backend->method('nameLookupReason')->willReturn(ZoneReadBackendInterface::LOOKUP_CONFIGURED);
        $this->data->expects($this->never())->method('lookupZoneRecords');

        try {
            $this->openPage(['lookup' => 'www']);
            $this->fail('Expected the refusal.');
        } catch (RequestHalted $halt) {
            $this->assertSame('You do not have permission to access this zone.', $halt->target);
        }
    }

    public function testAZoneViewRefusalComesBeforeAnyLookup(): void
    {
        $this->canView = false;
        $this->backend->method('nameLookupReason')->willReturn(ZoneReadBackendInterface::LOOKUP_CONFIGURED);
        $this->data->expects($this->never())->method('lookupZoneRecords');

        try {
            $this->openPage(['lookup' => 'www']);
            $this->fail('Expected the refusal.');
        } catch (RequestHalted $halt) {
            $this->assertSame('You do not have permission to view this zone.', $halt->target);
        }
    }

    public function testAServerThatCannotReadOneRrsetKeepsThePlainErrorAndNoLookup(): void
    {
        $this->backend->method('nameLookupReason')->willReturn(null);
        $this->backend->method('isZoneTooLarge')->willReturn(true);
        $this->data->method('getZoneRecords')->willReturn(['records' => [], 'total' => 0, 'failed' => false]);
        $this->data->expects($this->never())->method('lookupZoneRecords');

        $this->openPage([]);

        $this->assertSame('', $this->renderedParams()['name_lookup_reason']);
        $this->assertContains(['error', 'This zone is too large to load through the PowerDNS API, so its records cannot be listed.'], $this->messagesFor('system'));
    }

    public function testALookupInTheUrlOfAHealthyZoneStillShowsTheFullList(): void
    {
        $this->backend->method('nameLookupReason')->willReturnCallback(static fn(int $id, bool $failed = false): ?string => $failed ? 'failed' : null);
        $this->data->expects($this->once())->method('getZoneRecords')->willReturn([
            'records' => [RecordRow::fromRow(['id' => 1, 'domain_id' => self::ZONE_ID, 'name' => 'rpz.example', 'type' => 'SOA', 'content' => 'x', 'ttl' => 60])],
            'total' => 1,
            'failed' => false,
        ]);
        $this->data->expects($this->never())->method('lookupZoneRecords');

        $this->openPage(['lookup' => 'www']);

        $this->assertSame('', $this->renderedParams()['name_lookup_reason']);
        $this->assertFalse($this->renderedParams()['lookup_done']);
        $this->assertCount(1, $this->renderedParams()['records']);
    }

    public function testAPagePastTheEndShowsTheLastPageNotAnEmptyZone(): void
    {
        $this->backend->method('nameLookupReason')->willReturn(null);
        $offsets = [];
        $row = RecordRow::fromRow(['id' => 1, 'domain_id' => self::ZONE_ID, 'name' => 'a.rpz.example', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 60]);
        $this->data->method('getZoneRecords')->willReturnCallback(function (int $zoneId, string $zoneName, int $rowStart) use (&$offsets, $row): array {
            $offsets[] = $rowStart;
            return ['records' => $rowStart > 22 ? [] : [$row], 'total' => 23, 'failed' => false];
        });

        $this->openPage(['start' => '9999']);

        // The seam configuration shows one row per page: page 9999 starts at row 9998, the last page at row 22
        $this->assertSame([9998, 22], $offsets);
        $this->assertCount(1, $this->renderedParams()['records']);
    }

    public function testALookupPagePastTheEndShowsItsLastPage(): void
    {
        $this->backend->method('nameLookupReason')->willReturn(ZoneReadBackendInterface::LOOKUP_TOO_LARGE);
        $offsets = [];
        $row = RecordRow::fromRow(['id' => 'x', 'domain_id' => self::ZONE_ID, 'name' => 'www.rpz.example', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 60]);
        $this->data->method('lookupZoneRecords')->willReturnCallback(function (...$args) use (&$offsets, $row): array {
            $offsets[] = $args[7];
            return ['records' => $args[7] > 2 ? [] : [$row], 'total' => 3, 'name' => 'www.rpz.example', 'failed' => false];
        });

        $this->openPage(['lookup' => 'www', 'start' => '50']);

        // One row per page in the seam: page 50 starts at row 49, the lookup's last page at row 2
        $this->assertSame([49, 2], $offsets);
        $this->assertCount(1, $this->renderedParams()['records']);
    }

    public function testAFailedLookupIsNotRepeatedForAnotherPage(): void
    {
        $this->backend->method('nameLookupReason')->willReturn(ZoneReadBackendInterface::LOOKUP_TOO_LARGE);
        $this->data->expects($this->once())->method('lookupZoneRecords')
            ->willReturn(['records' => [], 'total' => 3, 'name' => 'www.rpz.example', 'failed' => true]);

        $this->openPage(['lookup' => 'www', 'start' => '50']);

        $this->assertTrue($this->renderedParams()['lookup_failed']);
    }

    public function testAnEmptyZoneKeepsItsEmptyListAndReadsOnce(): void
    {
        $this->backend->method('nameLookupReason')->willReturn(null);
        $this->data->expects($this->once())->method('getZoneRecords')->willReturn(['records' => [], 'total' => 0, 'failed' => false]);

        $this->openPage(['start' => '9999']);

        $this->assertSame([], $this->renderedParams()['records']);
    }
}
