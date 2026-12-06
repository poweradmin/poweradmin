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
use Poweradmin\Application\Controller\Template\EditZoneTemplRecordController;
use Poweradmin\Domain\Repository\ZoneTemplateRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Template\ZoneTemplateAccessPolicy;
use Poweradmin\Domain\Service\Template\ZoneTemplateService;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;

#[CoversClass(EditZoneTemplRecordController::class)]
class EditZoneTemplRecordControllerFormTest extends SeamControllerTestCase
{
    public function testAnOlderKxEntryShowsItsPreferenceInTheContentSinceTheFormHidesPrio(): void
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('hasPermission')->willReturn(true);
        $policy = $this->createMock(ZoneTemplateAccessPolicy::class);
        $policy->method('canCurrentUserEditTemplateById')->willReturn(true);
        $repository = $this->createMock(ZoneTemplateRepositoryInterface::class);
        $repository->method('getZoneTemplateRecordById')->willReturn(['id' => 4, 'name' => '[ZONE]', 'type' => 'KX', 'content' => 'kx.[ZONE]', 'ttl' => 3600, 'prio' => 20]);
        $repository->method('getZoneTemplateDetails')->willReturn(['id' => 3, 'name' => 'tpl']);
        $templates = $this->createMock(ZoneTemplateService::class);
        $templates->method('getListZoneUseTempl')->willReturn([]);

        $this->factory->method('permissionService')->willReturn($permissions);
        $this->factory->method('zoneTemplateAccessPolicy')->willReturn($policy);
        $this->factory->method('zoneTemplateRepository')->willReturn($repository);
        $this->factory->method('zoneTemplateService')->willReturn($templates);
        $this->query(['id' => '4', 'template_id' => '3']);

        (new EditZoneTemplRecordController($this->requestData(), true, $this->environment($this->configure())))->run();

        $this->assertSame('edit_zone_templ_record.html', $this->renderedTemplate());
        $this->assertSame('20 kx.[ZONE]', $this->renderedParams()['record']['content']);
    }
}
