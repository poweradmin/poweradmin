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

namespace Poweradmin\Tests\Unit\Domain\Service\User;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\Auth\UserAuthenticationService;
use Poweradmin\Application\Service\User\PasswordPolicyService;
use Poweradmin\Domain\Repository\UserGroupRepositoryInterface;
use Poweradmin\Domain\Repository\UserRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Dns\DomainManagerInterface;
use Poweradmin\Domain\Service\User\UserManagementService;
use Poweradmin\Domain\Service\User\UserProfileAssembler;
use Poweradmin\Domain\Service\Zone\ZoneManagementService;

/**
 * In API backend mode a zones row can have no domain_id; the zone is then known by
 * its row id, and the meta-edit check on a user delete must use that id.
 */
#[CoversClass(UserManagementService::class)]
class UserManagementServiceApiModeDeleteTest extends TestCase
{
    public function testTheMetaEditCheckUsesTheRowIdOfAZoneWithoutADomainId(): void
    {
        $userRepository = $this->createMock(UserRepositoryInterface::class);
        $userRepository->method('getUserById')->willReturn(['id' => 2, 'username' => 'someone', 'auth_method' => 'sql']);
        $userRepository->method('isLastUberuser')->willReturn(false);
        $userRepository->method('getUserZones')->willReturn([['id' => 71, 'domain_id' => null]]);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('getZoneMetaEditPermissionLevel')->willReturn('own');
        $permissions->expects($this->once())->method('canEditZoneMeta')->with(1, 71)->willReturn(false);

        $service = new UserManagementService(
            $userRepository,
            $permissions,
            new UserProfileAssembler($permissions, $this->createMock(UserGroupRepositoryInterface::class)),
            new UserAuthenticationService('bcrypt', 4),
            $this->createMock(PasswordPolicyService::class),
            false,
            $this->createMock(DomainManagerInterface::class),
            $this->createMock(ZoneManagementService::class)
        );

        $result = $service->deleteUser(2, 3, 1);

        $this->assertFalse($result['success']);
        $this->assertSame(UserManagementService::ERR_ZONE_META_FORBIDDEN, $result['code']);
        $this->assertSame('You do not have permission to reassign zone 71', $result['message']);
    }
}
