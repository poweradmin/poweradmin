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
use Poweradmin\Application\Controller\RequestHalted;
use Poweradmin\Application\Controller\User\DeleteUserController;
use Poweradmin\Domain\Repository\UserRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;

/**
 * Back on the confirm page after the user was deleted: the list opens with an error
 * instead of a question about a user with no name.
 */
#[CoversClass(DeleteUserController::class)]
class DeleteUserControllerGoneTest extends SeamControllerTestCase
{
    public function testTheConfirmPageOfAGoneUserRedirectsToTheUserList(): void
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('hasPermission')->willReturn(true);
        $permissions->method('isAdmin')->willReturn(false);
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('getUserById')->willReturn(null);
        $this->factory->method('permissionService')->willReturn($permissions);
        $this->factory->method('userRepository')->willReturn($users);

        $controller = new DeleteUserController(['id' => '9'], true, $this->environment($this->configure()));

        try {
            $controller->run();
            $this->fail('Expected a redirect to the user list.');
        } catch (RequestHalted $halt) {
            $this->assertSame('/users', $halt->target);
        }

        $this->assertNull($this->renderedTemplate());
        $this->assertSame([['error', 'User does not exist.']], $this->messagesFor('users'));
    }
}
