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
 * Script that handles zone templates editing
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Presenter\PaginationPresenter;
use Poweradmin\Application\Service\AuditService;
use Poweradmin\Application\Service\PaginationService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\ZoneTemplate;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\Service\ZoneTemplateSyncService;
use Poweradmin\Infrastructure\Service\HttpPaginationParameters;
use Poweradmin\Domain\Service\SessionKeys;
use Symfony\Component\Validator\Constraints as Assert;
use Poweradmin\Application\Service\ResultPaginator;

class EditZoneTemplController extends BaseController
{
    private UserContextService $userContext;
    private Request $request;
    private ZoneTemplate $zoneTemplate;

    public function __construct(array $request)
    {
        parent::__construct($request);
        $this->request = new Request();
        $this->userContext = new UserContextService();
        $this->zoneTemplate = new ZoneTemplate($this->db, $this->getConfig(), $this->createDnsBackendProvider());
    }

    public function run(): void
    {
        $id = $this->getSafeRequestValue('id');
        if (empty($id)) {
            $this->showError(_('No template ID provided.'));
            return;
        }

        $zone_templ_id = (int)$id;
        $userId = $this->userContext->getLoggedInUserId();
        $owner = $this->zoneTemplate->isUserOwnerOfTemplate($zone_templ_id, $userId);
        $perm_godlike = $this->hasPermission('user_is_ueberuser');
        $perm_templ_edit = $this->hasPermission('zone_templ_edit');

        $this->checkCondition(!($perm_godlike || $perm_templ_edit && $owner), _("You do not have the permission to edit zone templates."));

        // Set the current page for navigation highlighting
        $this->setCurrentPage('edit_zone_templ');
        $this->setPageTitle(_('Edit Zone Template'));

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

        if (ZoneTemplate::zoneTemplIdExists($this->db, $zone_templ_id) == "0") {
            $this->showError(_('There is no zone template with this ID.'));
        }

        if ($this->isPost()) {
            $this->validateCsrfToken();
            $this->updateZoneTemplate($zone_templ_id);
        }
        $this->showForm($zone_templ_id);
    }

    private function updateZoneTemplate(int $zone_templ_id): void
    {
        $userId = $this->userContext->getLoggedInUserId();
        $owner = $this->zoneTemplate->isUserOwnerOfTemplate($zone_templ_id, $userId);
        $perm_godlike = $this->hasPermission('user_is_ueberuser');

        if ($this->request->getPostParam('edit') !== null && ($owner || $perm_godlike)) {
            $this->updateZoneTemplateDetails($zone_templ_id);
        }

        if ($this->request->getPostParam('save_as') !== null) {
            $this->saveTemplateAs($zone_templ_id);
        }

        if ($this->request->getPostParam('update_zones') !== null) {
            $this->updateZoneRecords($zone_templ_id);
        }
    }

    private function showForm(int $zone_templ_id): void
    {
        $paginationService = $this->createPaginationService();
        $default_rowamount = $this->config->get('interface', 'rows_per_page', 10);
        $iface_rowamount = $paginationService->getUserRowsPerPage($default_rowamount, $this->getCurrentUserId());
        $row_start = $this->getRowStart($iface_rowamount);
        $record_sort_by = $this->getSortBy('record_sort_by', ['name', 'type', 'content', 'ttl', 'prio']);
        $record_count = ZoneTemplate::countZoneTemplRecords($this->db, $zone_templ_id);
        $templ_details = ZoneTemplate::getZoneTemplDetails($this->db, $zone_templ_id);

        // Get count of zones using this template
        $userId = $this->userContext->getLoggedInUserId();
        $linked_zones = $this->zoneTemplate->getListZoneUseTempl($zone_templ_id, $userId);
        $zones_linked_count = count($linked_zones);

        // Get sync status
        $syncService = new ZoneTemplateSyncService($this->db, $this->getConfig(), $this->createDnsBackendProvider());
        $unsynced_zones_count = $syncService->getUnsyncedZoneCount($zone_templ_id);

        $this->render('edit_zone_templ.html', [
            'templ_details' => $templ_details,
            'pagination' => $this->createAndPresentPagination($record_count, $iface_rowamount, $zone_templ_id),
            'records' => ZoneTemplate::getZoneTemplRecords($this->db, $zone_templ_id, $row_start, $iface_rowamount, $record_sort_by),
            'zone_templ_id' => $zone_templ_id,
            'zones_linked_count' => $zones_linked_count,
            'unsynced_zones_count' => $unsynced_zones_count,
            'perm_is_godlike' => $this->hasPermission('user_is_ueberuser'),
            'perm_zone_templ_add' => $this->hasPermission('zone_templ_add'),
        ]);
    }

    private function createAndPresentPagination(int $totalItems, int $itemsPerPage, int $id): string
    {
        $httpParameters = new HttpPaginationParameters();
        $currentPage = $httpParameters->getCurrentPage();

        $paginationService = new PaginationService();
        $pagination = $paginationService->createPagination($totalItems, $itemsPerPage, $currentPage);
        $baseUrlPrefix = $this->config->get('interface', 'base_url_prefix', '');
        $presenter = new PaginationPresenter($pagination, $baseUrlPrefix . '/zones/templates/' . $id . '/edit?start={PageNumber}', (string)$id);

        return $presenter->present();
    }

    public function getRowStart($rowAmount)
    {
        $row_start = 0;
        $start = filter_input(INPUT_GET, "start", FILTER_VALIDATE_INT);

        if ($start !== false && $start > 0) {
            $row_start = ResultPaginator::offset($start, $rowAmount);
        }

        return $row_start;
    }

    public function getSortBy(string $name, array $allowedValues): string
    {
        $sortOrder = 'name';

        foreach ([$this->request->getQueryParams(), $this->request->getPostParams(), $_SESSION] as $source) {
            if (isset($source[$name]) && in_array($source[$name], $allowedValues)) {
                $sortOrder = $source[$name];
                $_SESSION[$name] = $source[$name];
                break;
            }
        }

        return $sortOrder;
    }

    public function updateZoneTemplateDetails(int $zone_templ_id): void
    {
        $constraints = [
            'templ_name' => [
                new Assert\NotBlank()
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
            return;
        }

        $userId = $this->userContext->getLoggedInUserId();
        $this->zoneTemplate->editZoneTempl($postParams, $zone_templ_id, $userId);
        $auditService = new AuditService($this->db);
        $auditService->logZoneTemplateEdit($zone_templ_id, $postParams['templ_name'] ?? '');
        $this->setMessage('list_zone_templ', 'success', _('Zone template has been updated successfully.'));
        $this->redirect('/zones/templates');
    }

    public function updateZoneRecords(int $zone_templ_id): void
    {
        $userId = $this->userContext->getLoggedInUserId();
        $zones = $this->zoneTemplate->getZoneAndDomainIdsByTemplate($zone_templ_id, $userId);
        $domainManager = $this->createDomainManager();
        $syncService = new ZoneTemplateSyncService($this->db, $this->getConfig(), $this->createDnsBackendProvider());

        $syncedZoneIds = [];
        $failedZones = 0;
        foreach ($zones as $zone) {
            // PowerDNS record updates use domain_id; sync tracking uses Poweradmin zones.id.
            // Only mark a zone as synced once its records actually took, otherwise a
            // failed zone is recorded as up to date and never retried.
            if ($domainManager->updateZoneRecords($this->config->get('database', 'type', 'mysql'), $this->config->get('dns', 'ttl', 86400), $zone['domain_id'], $zone_templ_id)) {
                $syncedZoneIds[] = $zone['zone_id'];
            } else {
                $failedZones++;
            }
        }

        $syncService->markZonesAsSynced($syncedZoneIds, $zone_templ_id);

        if ($failedZones > 0) {
            $this->setMessage('edit_zone_templ', 'warning', sprintf(
                ngettext(
                    '%d zone could not be updated.',
                    '%d zones could not be updated.',
                    $failedZones
                ),
                $failedZones
            ));
        } else {
            $this->setMessage('edit_zone_templ', 'success', _('Zones have been updated successfully.'));
        }
        $this->redirect('/zones/templates/' . $zone_templ_id . '/edit');
    }

    private function saveTemplateAs(int $zone_templ_id): void
    {
        // Check if user has permission to add templates
        if (
            !($this->hasPermission('zone_templ_add') ||
              $this->hasPermission('user_is_ueberuser'))
        ) {
            $this->showError(_('You do not have permission to create new zone templates.'));
            return;
        }

        $constraints = [
            'templ_name' => [
                new Assert\NotBlank()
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
            return;
        }

        $templateExists = $this->zoneTemplate->zoneTemplNameExists($postParams['templ_name']);
        $currentTemplate = ZoneTemplate::getZoneTemplDetails($this->db, $zone_templ_id);

        if ($templateExists) {
            $this->showError(_('Zone template with this name already exists, please choose another one.'));
            return;
        }

        // Don't allow saving with the same name
        if ($postParams['templ_name'] === $currentTemplate['name']) {
            $this->showError(_('Please enter a different name when using Save As.'));
            return;
        }

        // Get records from the current template
        $records = ZoneTemplate::getZoneTemplRecords($this->db, $zone_templ_id);

        // For a simple "save as" with no domain substitution
        $options = [];
        if (isset($postParams['templ_global'])) {
            $options['global'] = true;
        }

        // Call the addZoneTemplSaveAs with the correct signature
        $success = $this->zoneTemplate->addZoneTemplSaveAs(
            $postParams['templ_name'],
            $postParams['templ_descr'],
            $_SESSION[SessionKeys::USERID],
            $records,
            $options,
            '' // Empty domain since we're not doing domain substitution
        );

        if ($success) {
            $this->setMessage('list_zone_templ', 'success', _('Zone template has been copied successfully.'));
            $this->redirect('/zones/templates');
        }
    }
}
