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
use Poweradmin\Application\Controller\User\EditGroupController;
use Poweradmin\Application\Service\Backend\RepositoryFactory;
use Poweradmin\Application\Service\Zone\ZoneGroupService;
use Poweradmin\Domain\Model\UserGroup;
use Poweradmin\Domain\Model\ZoneGroup;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\PermissionTemplateRepositoryInterface;
use Poweradmin\Domain\Repository\UserGroupMemberRepositoryInterface;
use Poweradmin\Domain\Repository\UserGroupRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\User\LastSuperAdminGuard;
use Poweradmin\Domain\Service\Zone\ZoneOwnershipGuard;
use Poweradmin\Domain\Service\Zone\ZoneOwnershipLimit;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;

/**
 * The edit-group form lists each zone with its type, which the template reads for the type badge.
 */
#[CoversClass(EditGroupController::class)]
class EditGroupControllerZoneTypeTest extends SeamControllerTestCase
{
    private const GROUP_ID = 3;

    public function testEachListedZoneCarriesItsType(): void
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('hasPermission')->willReturn(true);
        $permissions->method('isAdmin')->willReturn(true);

        $groups = $this->createMock(UserGroupRepositoryInterface::class);
        $groups->method('findById')->willReturn(new UserGroup(self::GROUP_ID, 'Operators', null, 2));

        $zoneGroups = $this->createMock(ZoneGroupService::class);
        $zoneGroups->method('listGroupZones')->willReturn([
            new ZoneGroup(null, 12, self::GROUP_ID, null, 'a.example.com', 'MASTER'),
            new ZoneGroup(null, 13, self::GROUP_ID, null, 'b.example.com'),
        ]);

        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainNameById')->willReturnMap([[12, 'a.example.com'], [13, 'b.example.com']]);
        // Zone 12 carries its type from the group listing; only zone 13 needs the lookup
        $domains->expects($this->once())->method('getDomainType')->with(13)->willReturn('SLAVE');
        $repositories = $this->createMock(RepositoryFactory::class);
        $repositories->method('createDomainRepository')->willReturn($domains);

        $limit = $this->createMock(ZoneOwnershipLimit::class);
        $limit->method('groupZoneCount')->willReturn(2);

        $this->factory->method('permissionService')->willReturn($permissions);
        $this->factory->method('userGroupRepository')->willReturn($groups);
        $this->factory->method('zoneOwnershipGuard')->willReturn($this->createMock(ZoneOwnershipGuard::class));
        $this->factory->method('lastSuperAdminGuard')->willReturn($this->createMock(LastSuperAdminGuard::class));
        $this->factory->method('userGroupMemberRepository')->willReturn($this->createMock(UserGroupMemberRepositoryInterface::class));
        $this->factory->method('permissionTemplateRepository')->willReturn($this->createMock(PermissionTemplateRepositoryInterface::class));
        $this->factory->method('zoneGroupService')->willReturn($zoneGroups);
        $this->factory->method('repositoryFactory')->willReturn($repositories);
        $this->factory->method('zoneOwnershipLimit')->willReturn($limit);

        $this->configure(['permissions' => ['show_group_access_templates' => true]]);
        $this->query(['id' => (string)self::GROUP_ID]);
        (new EditGroupController($this->requestData(), true, $this->environment($this->config)))->run();

        $this->assertSame('edit_group.html', $this->renderedTemplate());
        $this->assertSame([
            ['id' => 12, 'name' => 'a.example.com', 'type' => 'MASTER'],
            ['id' => 13, 'name' => 'b.example.com', 'type' => 'SLAVE'],
        ], $this->renderedParams()['zones']);
    }
}
