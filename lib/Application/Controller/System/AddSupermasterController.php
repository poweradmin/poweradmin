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
use Poweradmin\Domain\Service\Dns\SupermasterManager;

/**
 * Handles the add-supermaster form: validates the IP and nameserver, then stores the supermaster entry.
 */
class AddSupermasterController extends BaseController
{

    public function run(): void
    {
        $this->checkPermission(Permission::PERM_SUPERMASTER_ADD, _("You do not have the permission to add a new supermaster."));

        $master_ip = $this->httpRequest->getPostString('master_ip');
        $ns_name = $this->httpRequest->getPostString('ns_name');
        $account = $this->httpRequest->getPostString('account');

        if ($this->isPost()) {
            $this->addSuperMaster($master_ip, $ns_name, $account);
        } else {
            $this->showAddSuperMaster($master_ip, $ns_name, $account);
        }
    }

    private function addSuperMaster($master_ip, $ns_name, $account): void
    {
        $users = $this->services()->userRepository()->getUsersWithZoneCounts();
        if (!$this->services()->zoneOwnershipFormResolver()->mayNameAccount($users, (int)$this->getCurrentUserId(), (string)$account)) {
            $this->setMessage('add_supermaster', 'error', _('You can only choose an account from the list.'));
            $this->showAddSuperMaster($master_ip, $ns_name, $account);
            return;
        }

        $added = $this->services()->supermasterManager()->addSupermaster($master_ip, $ns_name, $account);
        if ($added->success) {
            $this->services()->auditService()->logSupermasterAdd($master_ip, SupermasterManager::normalizeNsName((string)$ns_name));

            $this->setMessage('list_supermasters', 'success', _('The supermaster has been added successfully.'));
            $this->redirect('/supermasters');
        } else {
            $this->setMessage('add_supermaster', 'error', (string)$added->message);
            $this->showAddSuperMaster($master_ip, $ns_name, $account);
        }
    }

    private function showAddSuperMaster($master_ip, $ns_name, $account): void
    {
        $users = $this->services()->userRepository()->getUsersWithZoneCounts();
        $this->setPageTitle(PdnsCapabilities::fromServerInfo($this->getCachedPdnsServerInfo())->supportsAutoprimariesApi() ? _('Add autoprimary') : _('Add supermaster'));
        $this->render('add_supermaster.html', [
            'users' => $users,
            'selectable_owners' => $this->services()->zoneOwnershipFormResolver()->selectableOwners($users, (int)$this->getCurrentUserId()),
            'master_ip' => $master_ip,
            'ns_name' => $ns_name,
            'account' => $account,
            'perm_view_others' => $this->hasPermission(Permission::PERM_USER_VIEW_OTHERS),
            'session_uid' => $this->getCurrentUserId()
        ]);
    }
}
