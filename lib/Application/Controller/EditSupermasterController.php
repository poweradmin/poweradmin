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
 * Script that handles requests to edit supermaster servers
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Service\AuditService;
use Poweradmin\Application\Service\PdnsVersionService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Service\PdnsCapabilities;
use Poweradmin\Domain\Service\SessionKeys;
use Poweradmin\Infrastructure\Service\DnsServiceFactory;
use Symfony\Component\Validator\Constraints as Assert;

class EditSupermasterController extends BaseController
{
    private Request $request;

    public function __construct(array $request)
    {
        parent::__construct($request);
        $this->request = new Request();
    }

    public function run(): void
    {
        $this->checkPermission('supermaster_edit', _("You do not have the permission to edit a supermaster."));

        $old_master_ip = $this->request->getQueryParam('master_ip', "");
        $old_ns_name = $this->request->getQueryParam('ns_name', "");

        $new_master_ip = $this->request->getPostParam('master_ip', $old_master_ip);
        $new_ns_name = $this->request->getPostParam('ns_name', $old_ns_name);
        $account = $this->request->getPostParam('account', "");

        if ($this->isPost()) {
            $this->validateCsrfToken();
            $this->updateSuperMaster($old_master_ip, $old_ns_name, $new_master_ip, $new_ns_name, $account);
        } else {
            $this->showEditSuperMaster($old_master_ip, $old_ns_name);
        }
    }

    private function updateSuperMaster($old_master_ip, $old_ns_name, $new_master_ip, $new_ns_name, $account): void
    {
        $constraints = [
            'master_ip' => [
                new Assert\NotBlank(),
                new Assert\Ip(['version' => 'all'])
            ],
            'ns_name' => [
                new Assert\NotBlank(),
                new Assert\Hostname()
            ],
            'account' => [
                new Assert\NotBlank()
            ]
        ];

        $this->setValidationConstraints($constraints);

        $postParams = $this->request->getPostParams();
        if (!$this->doValidateRequest($postParams)) {
            $this->showFirstValidationError($postParams);
            return;
        }

        $supermasterManager = DnsServiceFactory::createSupermasterManager($this->db, $this->getConfig());

        if (!$supermasterManager->supermasterIpNameExists($old_master_ip, $old_ns_name)) {
            $this->setMessage('list_supermasters', 'error', _('The supermaster you are trying to edit does not exist.'));
            $this->redirect('/supermasters');
            return;
        }

        if ($supermasterManager->updateSupermaster($old_master_ip, $old_ns_name, $new_master_ip, $new_ns_name, $account)) {
            $auditService = new AuditService($this->db);
            $auditService->logSupermasterEdit($old_master_ip, $old_ns_name, $new_master_ip, $new_ns_name);

            $this->setMessage('list_supermasters', 'success', _('The supermaster has been updated successfully.'));
            $this->redirect('/supermasters');
        } else {
            $this->showEditSuperMaster($old_master_ip, $old_ns_name, $new_master_ip, $new_ns_name, $account);
        }
    }

    private function showEditSuperMaster($old_master_ip, $old_ns_name, $new_master_ip = null, $new_ns_name = null, $account = null): void
    {
        $supermasterManager = DnsServiceFactory::createSupermasterManager($this->db, $this->getConfig());

        if (!$supermasterManager->supermasterIpNameExists($old_master_ip, $old_ns_name)) {
            $this->setMessage('list_supermasters', 'error', _('The supermaster you are trying to edit does not exist.'));
            $this->redirect('/supermasters');
            return;
        }

        $info = $supermasterManager->getSupermasterInfoFromIp($old_master_ip, $old_ns_name);

        // If POST didn't provide values, use the existing ones
        if ($new_master_ip === null) {
            $new_master_ip = $old_master_ip;
        }

        if ($new_ns_name === null) {
            $new_ns_name = $info['ns_name'];
        }

        if ($account === null) {
            $account = $info['account'];
        }

        $this->setPageTitle(PdnsCapabilities::fromServerInfo(PdnsVersionService::getCachedInfo(true))->supportsAutoprimariesApi() ? _('Edit autoprimary') : _('Edit supermaster'));
        $this->render('edit_supermaster.html', [
            'users' => $this->createUserRepository()->getUsersWithZoneCounts(),
            'master_ip' => htmlspecialchars($new_master_ip),
            'ns_name' => htmlspecialchars($new_ns_name),
            'account' => htmlspecialchars($account),
            'old_master_ip' => htmlspecialchars($old_master_ip),
            'old_ns_name' => htmlspecialchars($old_ns_name),
            'perm_view_others' => $this->hasPermission('user_view_others'),
            'session_uid' => $_SESSION[SessionKeys::USERID]
        ]);
    }
}
