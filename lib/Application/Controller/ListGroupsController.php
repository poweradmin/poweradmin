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

/**
 * Script that displays list of user groups
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Poweradmin\Application\Service\GroupService;
use Poweradmin\Application\Service\ZoneGroupService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Service\PermissionService;

class ListGroupsController extends BaseController
{
    private GroupService $groupService;
    private ZoneGroupService $zoneGroupService;

    public function __construct(array $request)
    {
        parent::__construct($request);

        $groupRepository = $this->createUserGroupRepository();
        $this->groupService = new GroupService($groupRepository);
        $this->zoneGroupService = new ZoneGroupService($this->createZoneGroupRepository(), $groupRepository);
    }

    public function run(): void
    {
        // A session still waiting for its second factor has no user id yet
        if (!$this->getUserContextService()->isAuthenticated()) {
            $this->redirect('/login');
            return;
        }

        if (!$this->config->get('permissions', 'show_group_access_templates', true)) {
            $this->showError(_('Group management is not enabled.'));
            return;
        }

        // Set the current page for navigation highlighting
        $this->setCurrentPage('list_groups');
        $this->setPageTitle(_('Groups'));

        $this->showGroupsList();
    }

    private function showGroupsList(): void
    {
        $userContext = $this->getUserContextService();
        $userId = $userContext->getLoggedInUserId();
        $isAdmin = $this->createPermissionService()->isAdmin($userId);

        // Get groups based on user role (admin sees all, normal users see only their groups)
        $groups = $this->groupService->listGroups($userId, $isAdmin);

        // Enrich groups with member and zone counts
        $permissionService = $this->createPermissionService();
        $viewLevel = $permissionService->getViewPermissionLevel($userId);
        $enrichedGroups = [];
        foreach ($groups as $group) {
            $details = $this->groupService->getGroupDetails($group->getId());
            // A member counts only the zones they may view, as the group detail lists them
            $zoneCount = $isAdmin || $viewLevel === 'all'
                ? $details['zoneCount']
                : $this->countViewableZones($group->getId(), $userId, $viewLevel, $permissionService);
            $enrichedGroups[] = [
                'id' => $group->getId(),
                'name' => $group->getName(),
                'description' => $group->getDescription(),
                'perm_templ_id' => $group->getPermTemplId(),
                'member_count' => $details['memberCount'],
                'zone_count' => $zoneCount,
                'created_at' => $group->getCreatedAt(),
            ];
        }

        $this->render('list_groups.html', [
            'groups' => $enrichedGroups,
            'is_admin' => $isAdmin,
            'can_add_group' => $isAdmin, // Only admins can create groups
            'perm_is_godlike' => $isAdmin,
            'perm_group_logs_view' => $this->hasPermission('group_logs_view'),
            'dblog_use' => $this->config->get('logging', 'database_enabled', false),
        ]);
    }

    private function countViewableZones(int $groupId, int $userId, string $viewLevel, PermissionService $permissionService): int
    {
        if ($viewLevel !== 'own') {
            return 0;
        }

        $count = 0;
        foreach ($this->zoneGroupService->listGroupZones($groupId) as $zone) {
            if ($permissionService->userOwnsZone($userId, $zone->getDomainId())) {
                $count++;
            }
        }

        return $count;
    }
}
