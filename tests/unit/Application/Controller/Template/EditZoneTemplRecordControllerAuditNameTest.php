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
use Poweradmin\Application\Controller\RequestHalted;
use Poweradmin\Application\Controller\Template\EditZoneTemplRecordController;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Domain\Repository\ZoneTemplateSyncRepositoryInterface;
use Poweradmin\Domain\Service\Template\ZoneTemplateService;
use Poweradmin\Domain\Service\Template\ZoneTemplateWriteResult;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;

/**
 * The record is saved from the raw POST, so the audit line must name it as saved,
 * not with the HTML-escaped copy.
 */
#[CoversClass(EditZoneTemplRecordController::class)]
class EditZoneTemplRecordControllerAuditNameTest extends SeamControllerTestCase
{
    public function testAuditLineCarriesTheRecordNameUnescaped(): void
    {
        $templates = $this->createMock(ZoneTemplateService::class);
        $templates->method('editZoneTemplRecord')->willReturn(ZoneTemplateWriteResult::ok());
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->once())->method('logZoneTemplateRecordEdit')->with(3, 8, 'a&b.[ZONE]', 'TXT');
        $this->factory->method('zoneTemplateService')->willReturn($templates);
        $this->factory->method('zoneTemplateSync')->willReturn($this->createMock(ZoneTemplateSyncRepositoryInterface::class));
        $this->factory->method('auditService')->willReturn($audit);

        $post = ['rid' => '8', 'name' => 'a&b.[ZONE]', 'type' => 'TXT', 'content' => 'x', 'ttl' => '300', 'prio' => '0'];
        $this->post($post);
        $controller = new EditZoneTemplRecordController($this->requestData(), true, $this->environment($this->configure()));

        try {
            $controller->updateZoneTemplateRecord(3);
        } catch (RequestHalted) {
            // The redirect after a successful save ends the request
        }
    }
}
