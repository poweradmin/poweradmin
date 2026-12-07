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
use PHPUnit\Framework\Attributes\DataProvider;
use Poweradmin\Application\Controller\RequestHalted;
use Poweradmin\Application\Controller\Template\AddZoneTemplController;
use Poweradmin\Application\Controller\Template\EditZoneTemplController;
use Poweradmin\Application\Controller\Template\SaveZoneAsTemplateController;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Template\ZoneTemplateService;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;

/**
 * A blank or whitespace-only zone template name is refused by every form that names a template.
 */
#[CoversClass(AddZoneTemplController::class)]
#[CoversClass(EditZoneTemplController::class)]
#[CoversClass(SaveZoneAsTemplateController::class)]
class ZoneTemplateBlankNameTest extends SeamControllerTestCase
{
    private const REQUIRED = 'The templ_name field is required.';

    /** @return array<string, array{string}> */
    public static function blankNames(): array
    {
        return ['empty' => [''], 'spaces' => ['   ']];
    }

    private function allowEverything(): void
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('hasPermission')->willReturn(true);
        $permissions->method('canAddZoneTemplates')->willReturn(true);
        $permissions->method('isAdmin')->willReturn(true);
        $permissions->method('canViewZone')->willReturn(true);
        $this->factory->method('permissionService')->willReturn($permissions);
    }

    #[DataProvider('blankNames')]
    public function testAddingATemplateWithABlankNameIsRefused(string $name): void
    {
        $this->allowEverything();
        $this->post(['templ_name' => $name, 'templ_descr' => '']);

        try {
            (new AddZoneTemplController($this->requestData(), true, $this->environment($this->config)))->run();
            $this->fail('Expected the request to end in an error page.');
        } catch (RequestHalted $halt) {
            $this->assertSame(RequestHalted::KIND_ERROR, $halt->kind);
            $this->assertSame(self::REQUIRED, $halt->target);
        }
    }

    #[DataProvider('blankNames')]
    public function testEditingATemplateToABlankNameIsRefused(string $name): void
    {
        $this->allowEverything();
        $this->post(['templ_name' => $name, 'templ_descr' => '']);

        try {
            (new EditZoneTemplController($this->requestData(), true, $this->environment($this->config)))->updateZoneTemplateDetails(3);
            $this->fail('Expected the request to end in an error page.');
        } catch (RequestHalted $halt) {
            $this->assertSame(self::REQUIRED, $halt->target);
        }
    }

    #[DataProvider('blankNames')]
    public function testSavingAZoneAsATemplateWithABlankNameIsRefused(string $name): void
    {
        $this->allowEverything();
        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainNameById')->willReturn('example.com');
        $domains->method('getDomainType')->willReturn('MASTER');
        $templates = $this->createMock(ZoneTemplateService::class);
        $templates->method('zoneTemplNameExists')->willReturn(false);
        $templates->expects($this->never())->method('addZoneTemplSaveAs');
        $this->factory->method('domainRepository')->willReturn($domains);
        $this->factory->method('zoneTemplateService')->willReturn($templates);
        $this->query(['id' => '12']);
        $this->post(['save_as' => '1', 'templ_name' => $name, 'templ_descr' => '']);

        (new SaveZoneAsTemplateController($this->requestData(), true, $this->environment($this->config)))->run();

        $this->assertSame([['error', "Template name can't be an empty string."]], $this->messagesFor('save-zone-template'));
        $this->assertSame('save-zone-template.html', $this->renderedTemplate());
    }
}
