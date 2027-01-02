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
use Poweradmin\Domain\Model\Permission;

/**
 * Renders the permission templates list at /permissions/templates.
 */
class ListPermTemplController extends BaseController
{

    public function run(): void
    {
        $this->checkPermission(Permission::PERM_TEMPL_PERM_EDIT, _("You do not have the permission to edit permission templates."));

        // Set the current page for navigation highlighting
        $this->setCurrentPage('list_perm_templ');
        $this->setPageTitle(_('Permission templates'));

        $this->showListPermTempl();
    }

    private function showListPermTempl(): void
    {
        $showUser = $this->config->get('permissions', 'show_user_access_templates', true);
        $showGroup = $this->config->get('permissions', 'show_group_access_templates', true);

        $permissionTemplateRepository = $this->services()->permissionTemplateRepository();
        if ($showUser && $showGroup) {
            $templates = $permissionTemplateRepository->listPermissionTemplates();
        } elseif ($showGroup) {
            $templates = $permissionTemplateRepository->listPermissionTemplates('group');
        } elseif ($showUser) {
            $templates = $permissionTemplateRepository->listPermissionTemplates('user');
        } else {
            $templates = $permissionTemplateRepository->listPermissionTemplates();
        }

        $apiKeyTemplatesAllowed = $this->hasPermission(Permission::PERM_USER_IS_UEBERUSER);
        if ($apiKeyTemplatesAllowed && $showUser !== $showGroup) {
            $templates = array_merge($templates, $permissionTemplateRepository->listPermissionTemplates('api_key'));
        }
        $this->render('list_perm_templ.html', [
            'api_key_templates_allowed' => $apiKeyTemplatesAllowed,
            Permission::PERM_TEMPL_PERM_ADD => $this->hasPermission(Permission::PERM_TEMPL_PERM_ADD),
            'permission_templates' => $templates,
            'show_user_access_templates' => $showUser,
            'show_group_access_templates' => $showGroup,
        ]);
    }
}
