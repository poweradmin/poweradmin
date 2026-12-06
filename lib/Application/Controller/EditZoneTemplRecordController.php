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
 * Script that handles records editing in zone templates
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
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Model\ZoneTemplate;
use Poweradmin\Domain\Service\RecordTypeService;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\Service\ZoneTemplateSyncService;
use Symfony\Component\Validator\Constraints as Assert;

class EditZoneTemplRecordController extends BaseController
{
    private RecordTypeService $recordTypeService;
    private UserContextService $userContext;
    private Request $request;
    private ZoneTemplate $zoneTemplate;

    public function __construct(array $request)
    {
        parent::__construct($request);
        $this->request = new Request();
        $this->recordTypeService = new RecordTypeService($this->getConfig());
        $this->userContext = new UserContextService();
        $this->zoneTemplate = new ZoneTemplate($this->db, $this->getConfig(), $this->createDnsBackendProvider());
    }

    public function run(): void
    {
        $constraints = [
            'id' => [
                new Assert\NotBlank(),
                new Assert\Type('numeric')
            ],
            'template_id' => [
                new Assert\NotBlank(),
                new Assert\Type('numeric')
            ]
        ];

        $this->setValidationConstraints($constraints);

        if (!$this->doValidateRequest($this->requestData)) {
            $this->showFirstValidationError($this->requestData);
        }

        $record_id = (int)$this->getSafeRequestValue('id');
        $zone_templ_id = (int)$this->getSafeRequestValue('template_id');

        $userId = $this->userContext->getLoggedInUserId();
        $owner = $this->zoneTemplate->isUserOwnerOfTemplate($zone_templ_id, $userId);
        $perm_godlike = $this->hasPermission('user_is_ueberuser');
        $perm_templ_edit = $this->hasPermission('zone_templ_edit');
        $this->checkCondition(!($perm_godlike || $perm_templ_edit && $owner), _("You do not have the permission to edit zone template records."));

        if ($this->isPost()) {
            $this->validateCsrfToken();
            $this->updateZoneTemplateRecord($zone_templ_id);
        }

        $this->showZoneTemplateRecordForm($record_id, $zone_templ_id);
    }

    public function showZoneTemplateRecordForm(int $record_id, int $zone_templ_id): void
    {
        $record = ZoneTemplate::getZoneTemplRecordFromId($this->db, $record_id, $zone_templ_id);

        // The lookup is scoped to the template, so a record id from another template comes back empty
        if (!$record) {
            $this->showError(_('Invalid or unexpected input given.'));
        }
        // Showing an older KX or AFSDB row's number in the content keeps it when the form hides prio
        $record['content'] = RecordType::contentWithPreference((string)$record['type'], (string)$record['content'], (int)($record['prio'] ?? 0));

        // Get count of zones using this template
        $userId = $this->userContext->getLoggedInUserId();
        $linked_zones = $this->zoneTemplate->getListZoneUseTempl($zone_templ_id, $userId);
        $zones_linked_count = count($linked_zones);

        $this->setPageTitle(_('Edit record in zone template'));

        $this->render('edit_zone_templ_record.html', [
            'record' => $record,
            'zone_templ_id' => $zone_templ_id,
            'record_id' => $record_id,
            'templ_details' => ZoneTemplate::getZoneTemplDetails($this->db, $zone_templ_id),
            'record_types' => $this->recordTypeService->getAllTypes($this->getRecordTypeCapabilities()),
            'zones_linked_count' => $zones_linked_count,
        ]);
    }

    public function updateZoneTemplateRecord(int $zone_templ_id): void
    {
        $constraints = [
            'name' => [
                new Assert\NotBlank()
            ],
            'type' => [
                new Assert\NotBlank()
            ],
            'content' => [
                new Assert\NotBlank()
            ],
            'ttl' => [
                new Assert\NotBlank(),
                new Assert\Type('numeric')
            ],
            'prio' => [
                new Assert\Type('numeric')
            ]
        ];

        $this->setValidationConstraints($constraints);

        $postParams = $this->request->getPostParams();
        if (!$this->doValidateRequest($postParams)) {
            $this->showFirstValidationError($postParams);
            return;
        }

        if ($this->zoneTemplate->editZoneTemplRecord($postParams, $zone_templ_id)) {
            // Mark template as modified to track sync status
            $syncService = new ZoneTemplateSyncService($this->db, $this->getConfig(), $this->createDnsBackendProvider());
            $syncService->markTemplateAsModified($zone_templ_id);

            $auditService = new AuditService($this->db);
            $auditService->logZoneTemplateRecordEdit(
                $zone_templ_id,
                (int)$this->getSafeRequestValue('rid'),
                $this->getSafeRequestValue('name'),
                $this->getSafeRequestValue('type')
            );

            $this->setMessage('edit_zone_templ', 'success', _('Zone template has been updated successfully.'));
            $this->redirect('/zones/templates/' . $zone_templ_id . '/edit');
        }
    }
}
