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

namespace Poweradmin\Tests\Unit\Api\V2;

use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\Api\V2\CapabilitiesController;
use Poweradmin\Application\Service\Backend\PowerdnsStatusService;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Symfony\Component\HttpFoundation\JsonResponse;

class CapabilitiesControllerTest extends TestCase
{
    private function response(bool $apiConfigured, bool $canViewStatus, ApiKeyScope $scope): JsonResponse
    {
        $permissionService = $this->createMock(ApiPermissionService::class);
        $permissionService->method('userHasPermission')->with(7, Permission::PERM_SERVER_STATUS_VIEW)->willReturn($canViewStatus);
        $statusService = $this->createMock(PowerdnsStatusService::class);
        $statusService->method('isApiEnabled')->willReturn($apiConfigured);
        $statusService->expects($this->never())->method('getServerStatus');

        $controller = new class ($permissionService, $statusService, $scope) extends CapabilitiesController {
            public function __construct(ApiPermissionService $permissionService, PowerdnsStatusService $statusService, ApiKeyScope $scope)
            {
                $this->apiPermissionService = $permissionService;
                $this->statusService = $statusService;
                $this->apiKeyScope = $scope;
                $this->authenticatedUserId = 7;
            }

            public function capabilities(): JsonResponse
            {
                return $this->getCapabilities();
            }
        };

        return $controller->capabilities();
    }

    private function data(JsonResponse $response): array
    {
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $content = json_decode((string)$response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($content['success']);

        return $content['data'];
    }

    public function testImplementedFeaturesAreIndependentOfBackendAndCredential(): void
    {
        $full = $this->data($this->response(true, true, ApiKeyScope::unrestricted()));
        $limited = $this->data($this->response(false, false, new ApiKeyScope([3], ['view'], true)));

        $this->assertSame(1, $full['schema_version']);
        $this->assertSame(['schema_version', 'features', 'availability'], array_keys($full));
        $this->assertSame([
            'zones.filter.name' => true,
            'rrsets' => true,
            'records.bulk' => true,
            'records.bulk.dry_run' => true,
            'dnssec.keys' => true,
            'dnssec.keys.import' => true,
            'server.status' => true,
        ], $full['features']);
        $this->assertSame($full['features'], $limited['features']);
        $this->assertSame([
            'dnssec.keys' => false,
            'dnssec.keys.import' => false,
            'server.status' => false,
        ], $limited['availability']);
    }

    public function testConfiguredBackendMakesFeaturesEligibleForUnrestrictedCaller(): void
    {
        $data = $this->data($this->response(true, true, ApiKeyScope::unrestricted()));
        $this->assertSame([
            'dnssec.keys' => true,
            'dnssec.keys.import' => true,
            'server.status' => true,
        ], $data['availability']);
    }

    public function testViewOnlyZoneRestrictedKeyCannotImportOrReadServerStatus(): void
    {
        $data = $this->data($this->response(true, true, new ApiKeyScope([3], ['view'], true)));
        $this->assertSame([
            'dnssec.keys' => true,
            'dnssec.keys.import' => false,
            'server.status' => false,
        ], $data['availability']);
    }

    public function testStatusPermissionIsNotRequiredForDiscovery(): void
    {
        $data = $this->data($this->response(true, false, ApiKeyScope::unrestricted()));
        $this->assertTrue($data['features']['server.status']);
        $this->assertFalse($data['availability']['server.status']);
    }

    public function testReadOnlyOverridesExplicitUpdateScope(): void
    {
        $data = $this->data($this->response(true, true, new ApiKeyScope(null, ['view', 'update'], true)));
        $this->assertFalse($data['availability']['dnssec.keys.import']);
    }
}
