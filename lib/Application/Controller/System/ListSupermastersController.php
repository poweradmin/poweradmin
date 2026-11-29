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

namespace Poweradmin\Application\Controller\System;

use Poweradmin\Application\Controller\BaseController;
use Poweradmin\Domain\Model\PdnsCapabilities;
use Poweradmin\Domain\Model\Permission;

/**
 * Renders the supermasters list at /supermasters.
 */
class ListSupermastersController extends BaseController
{

    public function run(): void
    {
        $this->checkPermission(Permission::PERM_SUPERMASTER_VIEW, _("You do not have the permission to view supermasters."));

        $this->showSuperMasters();
    }

    private function showSuperMasters(): void
    {
        $supermasterManager = $this->services()->supermasterManager();
        $this->setPageTitle(PdnsCapabilities::fromServerInfo($this->getCachedPdnsServerInfo())->supportsAutoprimariesApi() ? _('Autoprimaries') : _('Supermasters'));
        $this->render('list_supermasters.html', [
            'perm_sm_add' => $this->hasPermission(Permission::PERM_SUPERMASTER_ADD),
            'perm_sm_edit' => $this->hasPermission(Permission::PERM_SUPERMASTER_EDIT),
            'supermasters' => $supermasterManager->getSupermasters()
        ]);
    }
}
