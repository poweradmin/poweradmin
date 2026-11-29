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
 * Script that handles deletion of supermasters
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
use Poweradmin\Infrastructure\Service\DnsServiceFactory;
use Symfony\Component\Validator\Constraints as Assert;

class DeleteSupermasterController extends BaseController
{
    private Request $request;

    public function __construct(array $request)
    {
        parent::__construct($request);
        $this->request = new Request();
    }

    public function run(): void
    {
        $this->checkPermission('supermaster_edit', _("You do not have the permission to delete a supermaster."));

        if ($this->request->getPostParam('confirm') !== null) {
            $this->deleteSuperMaster();
        } else {
            $this->showDeleteSuperMaster();
        }
    }

    private function deleteSuperMaster(): void
    {
        $constraints = [
            'master_ip' => [
                new Assert\NotBlank(),
                new Assert\Ip(['version' => 'all'])
            ],
            'ns_name' => [
                new Assert\NotBlank(),
                new Assert\Hostname()
            ]
        ];

        $this->setValidationConstraints($constraints);

        if (!$this->doValidateRequest($this->request->getPostParams())) {
            $this->showFirstValidationError($this->request->getPostParams());
            return;
        }

        $master_ip = filter_var((string)$this->request->getPostParam('master_ip'), FILTER_VALIDATE_IP);
        $ns_name = filter_var((string)$this->request->getPostParam('ns_name'), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);

        if ($master_ip === false) {
            $this->setMessage('list_supermasters', 'error', _('Invalid IP address.'));
            $this->redirect('/supermasters');
        }

        if (empty($ns_name)) {
            $this->setMessage('list_supermasters', 'error', _('Invalid NS name.'));
            $this->redirect('/supermasters');
        }

        $supermasterManager = DnsServiceFactory::createSupermasterManager($this->db, $this->getConfig());
        if (!$supermasterManager->supermasterIpNameExists($master_ip, $ns_name)) {
            $this->setMessage('list_supermasters', 'error', _('Super master does not exist.'));
            $this->redirect('/supermasters');
        }
        if ($supermasterManager->deleteSupermaster($master_ip, $ns_name)) {
            $auditService = new AuditService($this->db);
            $auditService->logSupermasterDelete($master_ip, $ns_name);

            $this->setMessage('list_supermasters', 'success', _('The supermaster has been deleted successfully.'));
            $this->redirect('/supermasters');
        }
    }

    private function showDeleteSuperMaster(): void
    {
        $master_ip = $this->request->getQueryParam('master_ip');
        $ns_name = $this->request->getQueryParam('ns_name');
        $master_ip = is_string($master_ip) ? htmlspecialchars($master_ip) : '';
        $ns_name = is_string($ns_name) ? $ns_name : '';
        $supermasterManager = DnsServiceFactory::createSupermasterManager($this->db, $this->getConfig());
        $info = $ns_name === '' ? [] : $supermasterManager->getSupermasterInfoFromIp($master_ip, $ns_name);

        if (empty($info)) {
            $this->setMessage('list_supermasters', 'error', _('Super master does not exist.'));
            $this->redirect('/supermasters');
            return;
        }

        $this->setPageTitle(PdnsCapabilities::fromServerInfo(PdnsVersionService::getCachedInfo(true))->supportsAutoprimariesApi() ? _('Delete autoprimary') : _('Delete supermaster'));
        $this->render('delete_supermaster.html', [
            'master_ip' => $master_ip,
            'info' => $info
        ]);
    }
}
