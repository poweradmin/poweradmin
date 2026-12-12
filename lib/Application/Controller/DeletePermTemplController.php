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
 * Script that handles deletion of zone templates
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Poweradmin\Application\Http\Request;
use Poweradmin\BaseController;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Repository\DbPermissionTemplateRepository;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;

class DeletePermTemplController extends BaseController
{
    private DbPermissionTemplateRepository $permissionTemplate;
    private LegacyLogger $auditLogger;
    private UserContextService $userContextService;
    private IpAddressRetriever $ipAddressRetriever;
    private Request $request;

    public function __construct(array $request)
    {
        parent::__construct($request);

        $this->request = new Request();

        $this->permissionTemplate = $this->createPermissionTemplateRepository();
        $this->auditLogger = new LegacyLogger($this->db);
        $this->userContextService = new UserContextService();
        $this->ipAddressRetriever = new IpAddressRetriever($_SERVER);
    }

    public function run(): void
    {
        $this->checkPermission('templ_perm_edit', _("You do not have the permission to delete permission templates."));

        if ($this->request->getPostParam('confirm') !== null) {
            $this->handleFormSubmission();
        } else {
            $this->showForm();
        }
    }

    private function handleFormSubmission(): void
    {
        if (!$this->validateSubmitRequest()) {
            $this->showFirstValidationError();
            return;
        }

        $id = (int)$this->getSafeRequestValue('id');
        $templDetails = $this->permissionTemplate->getPermissionTemplateDetails($id);
        if (!$templDetails) {
            $this->redirectTemplateGone();
            return;
        }

        if ($this->permissionTemplate->deletePermissionTemplate($id)) {
            $this->auditLogger->logInfo(sprintf(
                'client_ip:%s user:%s operation:delete_perm_template id:%s name:%s',
                $this->ipAddressRetriever->getClientIp(),
                $this->userContextService->getLoggedInUsername(),
                $id,
                $templDetails['name'] ?? 'unknown'
            ));

            $this->setMessage('list_perm_templ', 'success', _('The permission template has been deleted successfully.'));
        } else {
            $this->setMessage('list_perm_templ', 'error', _('The permission template could not be deleted.'));
        }

        $this->redirect('/permissions/templates');
    }

    private function showForm(): void
    {
        $id = $this->getSafeRequestValue('id');
        $templ_details = $this->permissionTemplate->getPermissionTemplateDetails((int)$id);
        if (!$templ_details) {
            $this->redirectTemplateGone();
            return;
        }

        $this->setPageTitle(_('Delete Permission Template'));
        $this->render('delete_perm_templ.html', [
            'perm_templ_id' => $id,
            'templ_name' => $templ_details['name'],
        ]);
    }

    private function redirectTemplateGone(): void
    {
        $this->setMessage('list_perm_templ', 'error', _('Template does not exist.'));
        $this->redirect('/permissions/templates');
    }

    private function validateSubmitRequest(): bool
    {
        $this->setRequestRules([
            'required' => ['id'],
            'integer' => ['id'],
        ]);

        return $this->doValidateRequest();
    }
}
