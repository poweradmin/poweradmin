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

namespace Poweradmin\Tests\Unit\Application\Controller\Template;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use Poweradmin\Application\Controller\RequestHalted;
use Poweradmin\Application\Controller\Template\DeleteZoneTemplController;
use Poweradmin\Domain\Repository\ZoneTemplateRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Template\ZoneTemplateAccessPolicy;
use Poweradmin\Domain\Service\Template\ZoneTemplateService;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;

/**
 * A zone template that is already gone neither renders an empty confirm page nor reports a delete.
 */
#[CoversClass(DeleteZoneTemplController::class)]
class DeleteZoneTemplControllerGoneTest extends SeamControllerTestCase
{
    /** @var ZoneTemplateService&MockObject */
    private ZoneTemplateService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('hasPermission')->willReturn(true);
        $policy = $this->createMock(ZoneTemplateAccessPolicy::class);
        $policy->method('canCurrentUserManageTemplateById')->willReturn(true);
        $repository = $this->createMock(ZoneTemplateRepositoryInterface::class);
        $repository->method('getZoneTemplateDetails')->willReturn(false);
        $this->service = $this->createMock(ZoneTemplateService::class);

        $this->factory->method('permissionService')->willReturn($permissions);
        $this->factory->method('zoneTemplateAccessPolicy')->willReturn($policy);
        $this->factory->method('zoneTemplateRepository')->willReturn($repository);
        $this->factory->method('zoneTemplateService')->willReturn($this->service);
    }

    private function runController(): RequestHalted
    {
        $controller = new DeleteZoneTemplController(['id' => '5'] + $this->requestData(), true, $this->environment($this->configure()));

        try {
            $controller->run();
        } catch (RequestHalted $halt) {
            return $halt;
        }

        $this->fail('Expected a redirect to the template list.');
    }

    public function testTheConfirmPageRedirectsToTheTemplateList(): void
    {
        $halt = $this->runController();

        $this->assertSame('/zones/templates', $halt->target);
        $this->assertNull($this->renderedTemplate());
        $this->assertSame([['error', 'There is no zone template with this ID.']], $this->messagesFor('list_zone_templ'));
    }

    public function testConfirmingTheDeleteDoesNotReportSuccess(): void
    {
        $this->post(['confirm' => '1', 'id' => '5']);
        $this->service->expects($this->never())->method('deleteZoneTempl');

        $halt = $this->runController();

        $this->assertSame('/zones/templates', $halt->target);
        $this->assertSame([['error', 'There is no zone template with this ID.']], $this->messagesFor('list_zone_templ'));
    }
}
