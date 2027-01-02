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

namespace Poweradmin\Tests\Unit\Application\Controller\Api\V2;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Poweradmin\Application\Controller\Api\V2\ZoneTransferController;
use Poweradmin\Application\Service\ControllerServiceFactory;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Service\Dns\DomainManagerInterface;

#[CoversClass(ZoneTransferController::class)]
final class ZoneTransferControllerTest extends V2ControllerTestCase
{
    public function testTransfersRequireZoneSettingsAccessAndUpdate(): void
    {
        $controller = $this->bareController(ZoneTransferController::class);
        self::assertTrue((new \ReflectionMethod($controller, 'mutatesZoneSettings'))->invoke($controller));
        self::assertSame([ApiKeyScope::OP_UPDATE], (new \ReflectionMethod($controller, 'requiredApiKeyOperations'))->invoke($controller));
    }

    public static function actions(): iterable
    {
        $primaryOnly = 'Only primary and producer zones can send NOTIFY';
        $secondaryOnly = 'Only secondary zones with a configured primary can be retrieved';
        $unavailable = 'This operation requires the PowerDNS API to be configured';

        yield 'primary sends NOTIFY' => ['notify', ZoneType::MASTER, 202, 'PowerDNS accepted the NOTIFY request', true];
        yield 'producer sends NOTIFY' => ['notify', ZoneType::PRODUCER, 202, 'PowerDNS accepted the NOTIFY request', true];
        yield 'native cannot notify' => ['notify', ZoneType::NATIVE, 409, $primaryOnly];
        yield 'secondary cannot notify' => ['notify', ZoneType::SLAVE, 409, $primaryOnly];
        yield 'secondary pulls from primary' => ['retrieve', ZoneType::SLAVE, 202, 'PowerDNS accepted the zone transfer request', true];
        yield 'primary cannot retrieve' => ['retrieve', ZoneType::MASTER, 409, $secondaryOnly];
        yield 'consumer cannot retrieve' => ['retrieve', ZoneType::CONSUMER, 409, $secondaryOnly];
        yield 'secondary without a primary' => ['retrieve', ZoneType::SLAVE, 409, $secondaryOnly, 'master' => null];
        yield 'blank primary' => ['retrieve', ZoneType::SLAVE, 409, $secondaryOnly, 'master' => '  '];
        yield 'NOTIFY unavailable' => ['notify', ZoneType::MASTER, 501, $unavailable, 'supported' => false];
        yield 'retrieve unavailable' => ['retrieve', ZoneType::SLAVE, 501, $unavailable, 'supported' => false];
        yield 'PowerDNS refused NOTIFY' => ['notify', ZoneType::MASTER, 502, 'PowerDNS failed to accept the notify request', false];
        yield 'PowerDNS refused retrieve' => ['retrieve', ZoneType::SLAVE, 502, 'PowerDNS failed to accept the retrieve request', false];
        yield 'missing zone' => ['notify', null, 404, 'Zone not found'];
        yield 'invisible zone' => ['retrieve', ZoneType::SLAVE, 404, 'Zone not found', 'visible' => false];
        yield 'no metadata rights' => ['notify', ZoneType::MASTER, 403, 'You do not have permission to edit zone settings', 'editable' => false];
        yield 'backend exception' => ['retrieve', ZoneType::SLAVE, 500, 'Failed to request zone transfer operation', new \RuntimeException('internal details')];
    }

    #[DataProvider('actions')]
    public function testTransfer(
        string $action,
        ?string $type,
        int $status,
        string $message,
        bool|\Exception|null $result = null,
        ?string $master = '192.0.2.1',
        bool $supported = true,
        bool $visible = true,
        bool $editable = true
    ): void {
        $controller = $this->bareController(ZoneTransferController::class);
        $this->injectBaseCollaborators($controller, 'POST');
        $this->inject($controller, 'pathParameters', ['id' => '42', 'action' => $action]);
        $this->inject($controller, 'authenticatedUserId', 7);
        $this->inject($controller, 'apiKeyScope', new ApiKeyScope([42], [ApiKeyScope::OP_UPDATE], false));

        $permissions = $this->createMock(ApiPermissionService::class);
        $permissions->expects($this->once())->method('canViewZone')->with(7, 42)->willReturn($visible);
        $permissions->method('canEditZoneMeta')->with(7, 42)->willReturn($editable);
        $backend = $this->createMock(DnsBackendProviderInterface::class);
        $backend->expects($visible ? $this->once() : $this->never())->method('getZoneNameById')->with(42)->willReturn($type === null ? null : 'example.org');
        $backend->method('getZoneTypeById')->with(42)->willReturn($type ?? '');
        $backend->method('getZoneMasterById')->with(42)->willReturn($master);
        $backend->method('supportsZoneNotify')->willReturn($action === 'notify' && $supported);
        $backend->method('supportsZoneRetrieve')->willReturn($action === 'retrieve' && $supported);
        $manager = $this->createMock(DomainManagerInterface::class);
        $manager->expects($this->never())->method($action === 'notify' ? 'retrieveZone' : 'notifyZone');
        $call = $manager->expects($result === null ? $this->never() : $this->once())->method($action . 'Zone')->with(42);
        if ($result instanceof \Exception) {
            $call->willThrowException($result);
        } elseif ($result !== null) {
            $call->willReturn($result);
        }

        $factory = $this->createMock(ControllerServiceFactory::class);
        $factory->method('apiPermissionService')->willReturn($permissions);
        $factory->method('dnsBackendProvider')->willReturn($backend);
        $factory->method('domainManager')->willReturn($manager);
        $this->inject($controller, 'serviceFactory', $factory);

        $response = $this->callHandler($controller, 'transfer');
        self::assertSame($status, $response->getStatusCode());
        self::assertSame([
            'success' => $status === 202,
            'data' => $status === 202 ? ['zone_id' => 42] : null,
            'message' => $message,
        ], $this->decode($response));
    }
}
