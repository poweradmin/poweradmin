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

namespace Poweradmin\Tests\Unit\Application\Controller\User;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Poweradmin\Application\Controller\BaseController;
use Poweradmin\Application\Controller\RequestHalted;
use Poweradmin\Application\Controller\User\AddPermTemplController;
use Poweradmin\Application\Controller\User\QuickRemoveGroupMemberController;
use Poweradmin\Application\Controller\User\QuickRemoveGroupZoneController;
use Poweradmin\Application\Controller\User\RemoveUserGroupController;
use Poweradmin\Application\Service\User\PermissionTemplateWriteService;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;

/**
 * A refusal is flashed under the page the request ends on, so it shows there
 * instead of popping up later on an unrelated page.
 */
#[CoversClass(AddPermTemplController::class)]
#[CoversClass(QuickRemoveGroupMemberController::class)]
#[CoversClass(QuickRemoveGroupZoneController::class)]
#[CoversClass(RemoveUserGroupController::class)]
class RefusalMessageTargetTest extends SeamControllerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('hasPermission')->willReturn(true);
        $this->factory->method('permissionService')->willReturn($permissions);
    }

    /**
     * @return array<string, array{class-string<BaseController>, array<string, string>, string, string, string, string}>
     */
    public static function invalidIds(): array
    {
        return [
            'group member' => [QuickRemoveGroupMemberController::class, ['group_id' => '0', 'user_id' => '5'], '/groups', 'list_groups', 'edit_group', 'Invalid group or user ID.'],
            'group zone' => [QuickRemoveGroupZoneController::class, ['group_id' => '3', 'zone_id' => '0'], '/groups', 'list_groups', 'edit_group', 'Invalid group or zone ID.'],
            'user group' => [RemoveUserGroupController::class, ['user_id' => '0', 'group_id' => '3'], '/users', 'users', 'edit_user', 'Invalid group or user ID.'],
        ];
    }

    /**
     * @param class-string<BaseController> $class
     * @param array<string, string> $fields
     */
    #[DataProvider('invalidIds')]
    public function testAnInvalidIdIsReportedOnTheListItRedirectsTo(string $class, array $fields, string $target, string $shownOn, string $notOn, string $message): void
    {
        $this->post($fields);
        $controller = new $class($this->requestData(), true, $this->environment($this->configure(['permissions' => ['show_group_access_templates' => true]])));

        try {
            $controller->run();
            $this->fail('Expected a redirect.');
        } catch (RequestHalted $halt) {
            $this->assertSame(RequestHalted::KIND_REDIRECT, $halt->kind);
            $this->assertSame($target, $halt->target);
        }

        $this->assertSame([['error', $message]], $this->messagesFor($shownOn));
        $this->assertSame([], $this->messagesFor($notOn));
    }

    public function testARefusedNewPermissionTemplateIsReportedOnTheAddForm(): void
    {
        $writer = $this->createMock(PermissionTemplateWriteService::class);
        $writer->method('create')->willReturn(['success' => false, 'message' => '']);
        $this->factory->method('permissionTemplateWriteService')->willReturn($writer);

        $this->post(['templ_name' => 'Ops', 'templ_descr' => '', 'template_type' => 'user', 'perm_id' => ['43']]);
        $controller = $this->getMockBuilder(AddPermTemplController::class)
            ->setConstructorArgs([$this->requestData(), true, $this->environment($this->configure(['security' => ['global_token_validation' => false]]))])
            ->onlyMethods(['render'])
            ->getMock();
        $controller->expects($this->once())->method('render')->with('add_perm_templ.html');

        $controller->run();

        $this->assertSame([['error', 'The permission template could not be added.']], $this->messagesFor('add_perm_templ'));
        $this->assertSame([], $this->messagesFor('list_perm_templ'));
    }
}
