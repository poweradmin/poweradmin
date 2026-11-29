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

namespace Poweradmin\Application\Controller\User;

use Poweradmin\Application\Controller\BaseController;
use Poweradmin\Application\Service\User\GroupService;
use Poweradmin\Domain\Model\Permission;

/**
 * Renders the groups list page at /groups.
 */
class ListGroupsController extends BaseController
{
    private ?GroupService $groupService = null;

    private function groupService(): GroupService
    {
        return $this->groupService ??= new GroupService($this->services()->userGroupRepository(), $this->services()->zoneOwnershipGuard(), $this->services()->lastSuperAdminGuard());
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
        $isAdmin = $this->services()->permissionService()->isAdmin($userId);

        // Get groups based on user role (admin sees all, normal users see only their groups)
        $groups = $this->groupService()->listGroups($userId, $isAdmin);

        $showZoneLimit = (bool)$this->config->get('interface', 'show_zone_limit_column', false);
        $zoneLimits = $this->services()->zoneOwnershipLimit();

        // Enrich groups with member and zone counts
        $enrichedGroups = [];
        foreach ($groups as $group) {
            $details = $this->groupService()->getGroupDetails($group->getId());
            $enrichedGroups[] = [
                'id' => $group->getId(),
                'name' => $group->getName(),
                'description' => $group->getDescription(),
                'perm_templ_id' => $group->getPermTemplId(),
                'member_count' => $details['memberCount'],
                // A member counts only the zones they could open, as the API group detail does
                'zone_count' => $isAdmin ? $details['zoneCount'] : $this->services()->zoneGroupService()->countViewableZones(
                    $group->getId(),
                    fn(int $domainId): bool => $this->services()->permissionService()->canViewZone($userId, $domainId)
                ),
                'zone_limit' => $showZoneLimit ? $zoneLimits->groupLimit($group->getId()) : null,
                'created_at' => $group->getCreatedAt(),
            ];
        }

        $this->render('list_groups.html', [
            'groups' => $enrichedGroups,
            'is_admin' => $isAdmin,
            'show_zone_limit' => $showZoneLimit,
            'can_add_group' => $isAdmin, // Only admins can create groups
            'perm_is_godlike' => $isAdmin,
            'perm_group_logs_view' => $this->hasPermission(Permission::PERM_GROUP_LOGS_VIEW),
            'dblog_use' => $this->config->get('logging', 'database_enabled', false),
        ]);
    }
}
