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
 * Script that handles zone template deletion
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

class DeleteZoneTemplController extends BaseController
{
    private Request $request;
    private ZoneTemplate $zoneTemplate;

    public function __construct(array $request)
    {
        parent::__construct($request);
        $this->request = new Request();
        $this->zoneTemplate = new ZoneTemplate($this->db, $this->getConfig(), $this->createDnsBackendProvider());
    }
    public function run(): void
    {
        $constraints = [
            'id' => [
                new Assert\NotBlank(),
                new Assert\Type('numeric')
            ]
        ];

        $this->setValidationConstraints($constraints);

        if (!$this->doValidateRequest($this->requestData)) {
            $this->showFirstValidationError($this->requestData);
        }

        $zone_templ_id = htmlspecialchars($this->getSafeRequestValue('id'));
        $owner = $this->zoneTemplate->isUserOwnerOfTemplate((int)$zone_templ_id, $_SESSION[SessionKeys::USERID]);
        $perm_godlike = $this->hasPermission('user_is_ueberuser');
        $perm_templ_edit = $this->hasPermission('zone_templ_edit');

        $this->checkCondition(!($perm_godlike || $perm_templ_edit && $owner), _("You do not have the permission to delete zone templates."));

        if ($this->request->getPostParam('confirm') !== null) {
            $this->deleteZoneTempl();
        } else {
            $this->showDeleteZoneTempl();
        }
    }

    private function deleteZoneTempl(): void
    {
        $constraints = [
            'id' => [
                new Assert\NotBlank(),
                new Assert\Type('numeric')
            ]
        ];

        $this->setValidationConstraints($constraints);

        if ($this->doValidateRequest($this->requestData)) {
            $zone_templ_id = htmlspecialchars($this->getSafeRequestValue('id'));
            if (!ZoneTemplate::getZoneTemplDetails($this->db, (int)$zone_templ_id)) {
                $this->redirectTemplateGone();
                return;
            }
            $this->zoneTemplate->deleteZoneTempl((int)$zone_templ_id);

            $auditService = new AuditService($this->db);
            $auditService->logZoneTemplateDelete((int)$zone_templ_id);
            $this->setMessage('list_zone_templ', 'success', _('Zone template has been deleted successfully.'));
            $this->redirect('/zones/templates');
        } else {
            $this->showFirstValidationError($this->requestData);
        }
    }

    private function showDeleteZoneTempl(): void
    {
        $zone_templ_id = htmlspecialchars($this->getSafeRequestValue('id'));
        $templ_details = ZoneTemplate::getZoneTemplDetails($this->db, (int)$zone_templ_id);
        if (!$templ_details) {
            $this->redirectTemplateGone();
            return;
        }

        $this->setPageTitle(_('Delete Zone Template'));
        $this->render('delete_zone_templ.html', [
            'templ_name' => $templ_details['name'],
            'zone_templ_id' => $zone_templ_id,
        ]);
    }

    private function redirectTemplateGone(): void
    {
        $this->setMessage('list_zone_templ', 'error', _('There is no zone template with this ID.'));
        $this->redirect('/zones/templates');
    }
}
