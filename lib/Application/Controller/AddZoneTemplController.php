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
 * Script that handles requests to add new zone templates
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Service\AuditService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\ZoneTemplate;
use Poweradmin\Domain\Service\SessionKeys;
use Symfony\Component\Validator\Constraints as Assert;

class AddZoneTemplController extends BaseController
{
    private Request $request;

    public function __construct(array $request)
    {
        parent::__construct($request);
        $this->request = new Request();
    }
    public function run(): void
    {
        $this->checkPermission('zone_templ_add', _("You do not have the permission to add a zone template."));

        // Set the current page for navigation highlighting
        $this->setCurrentPage('add_zone_templ');
        $this->setPageTitle(_('Add zone template'));

        if ($this->isPost()) {
            $this->validateCsrfToken();
            $this->addZoneTemplate();
        } else {
            $this->showAddZoneTemplate();
        }
    }

    private function showAddZoneTemplate(): void
    {
        $this->render('add_zone_templ.html', [
            'user_name' => $this->createUserRepository()->getFullNameById($_SESSION[SessionKeys::USERID]) ?: $_SESSION[SessionKeys::USERLOGIN],
            'perm_is_godlike' => $this->hasPermission('user_is_ueberuser'),
            'templ_name' => '',
            'templ_descr' => '',
        ]);
    }

    private function addZoneTemplate(): void
    {
        $constraints = [
            'templ_name' => [
                new Assert\NotBlank(),
                new Assert\Length(max: 128)
            ],
            'templ_descr' => [
                new Assert\Length(max: 1024)
            ]
        ];

        $this->setValidationConstraints($constraints);

        $postParams = $this->request->getPostParams();
        if (trim((string)($postParams['templ_name'] ?? '')) === '') {
            $this->showError(sprintf(_('The %s field is required.'), 'templ_name'));
            return;
        }

        if (!$this->doValidateRequest($postParams)) {
            $this->showFirstValidationError($postParams);
        }

        $zoneTemplate = new ZoneTemplate($this->db, $this->getConfig());
        if ($zoneTemplate->addZoneTempl($postParams, $_SESSION[SessionKeys::USERID])) {
            $auditService = new AuditService($this->db);
            $auditService->logZoneTemplateAdd($postParams['templ_name'] ?? '');
            $this->setMessage('list_zone_templ', 'success', _('Zone template has been added successfully.'));
            $this->redirect('/zones/templates');
        } else {
            $this->render('add_zone_templ.html', [
                'user_name' => $this->createUserRepository()->getFullNameById($_SESSION[SessionKeys::USERID]) ?: $_SESSION[SessionKeys::USERLOGIN],
                'templ_name' => htmlspecialchars($postParams['templ_name']),
                'templ_descr' => htmlspecialchars($postParams['templ_descr']),
                'perm_is_godlike' => $this->hasPermission('user_is_ueberuser')
            ]);
        }
    }
}
