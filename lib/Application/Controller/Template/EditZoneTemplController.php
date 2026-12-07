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

namespace Poweradmin\Application\Controller\Template;

use Poweradmin\Application\Controller\BaseController;
use Poweradmin\Application\Service\Zone\ChangeRequestMessages;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Service\Template\ZoneTemplateService;
use Poweradmin\Domain\Service\Auth\SessionKeys;
use Poweradmin\Domain\Service\Validation\Refusal;
use Poweradmin\Domain\Service\Zone\ChangeApprovalPolicy;
use Symfony\Component\Validator\Constraints as Assert;
use Poweradmin\Infrastructure\Utility\ResultPaginator;

/**
 * Renders the zone template edit page and handles detail, record, save-as and linked-zone updates.
 */
class EditZoneTemplController extends BaseController
{
    private ?ZoneTemplateService $zoneTemplate = null;

    private function zoneTemplate(): ZoneTemplateService
    {
        return $this->zoneTemplate ??= $this->services()->zoneTemplateService();
    }

    public function run(): void
    {
        $id = $this->getSafeRequestValue('id');
        if (empty($id)) {
            $this->showError(_('No template ID provided.'));
            return;
        }

        $zone_templ_id = (int)$id;
        $canChange = $this->services()->zoneTemplateAccessPolicy()->canCurrentUserEditTemplateById($zone_templ_id);
        $perm_godlike = $this->hasPermission(Permission::PERM_USER_IS_UEBERUSER);

        $this->checkCondition(!($perm_godlike || $canChange), _("You do not have the permission to edit zone templates."));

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

        if (!$this->services()->zoneTemplateRepository()->zoneTemplateExists($zone_templ_id)) {
            $this->showError(_('There is no zone template with this ID.'));
        }

        if ($this->isPost()) {
            $this->updateZoneTemplate($zone_templ_id);
        }
        $this->showForm($zone_templ_id);
    }

    private function updateZoneTemplate(int $zone_templ_id): void
    {
        // One action per request: a refused edit must not go on to save as or sync the zones
        if ($this->httpRequest->getPostParam('edit') !== null) {
            $this->updateZoneTemplateDetails($zone_templ_id);
        } elseif ($this->httpRequest->getPostParam('save_as') !== null) {
            $this->saveTemplateAs($zone_templ_id);
        } elseif ($this->httpRequest->getPostParam('update_zones') !== null) {
            $this->updateZoneRecords($zone_templ_id);
        }
    }

    private function showForm(int $zone_templ_id): void
    {
        $iface_rowamount = $this->resolveRowsPerPage();
        $row_start = $this->getRowStart($iface_rowamount);
        [$record_sort_by] = $this->services()->zoneSortingService($this->getUserContextService())->getZoneSortOrder(
            ['name', 'type', 'content', 'ttl', 'prio'],
            SessionKeys::ZONE_TEMPL_RECORD_SORT_BY,
            submittedSortBy: $this->httpRequest->getPostParam('record_sort_by') ?? $this->httpRequest->getQueryParam('record_sort_by'),
            submittedDirection: $this->httpRequest->getPostParam('record_sort_by_direction') ?? $this->httpRequest->getQueryParam('record_sort_by_direction')
        );
        $templates = $this->services()->zoneTemplateRepository();
        $record_count = $templates->countZoneTemplateRecords($zone_templ_id);
        $templ_details = $templates->getZoneTemplateDetails($zone_templ_id) ?: [];

        // Get count of zones using this template
        $userId = $this->getUserContextService()->getLoggedInUserId();
        $linked_zones = $this->zoneTemplate()->getListZoneUseTempl($zone_templ_id, $userId);
        $zones_linked_count = count($linked_zones);

        // Get sync status
        $syncService = $this->services()->zoneTemplateSync();
        $unsynced_zones_count = $syncService->getUnsyncedZoneCount(
            $zone_templ_id,
            $this->services()->zoneTemplateAccessPolicy()->linkedZoneOwnerFilter($userId)
        );

        $access = $this->services()->zoneTemplateAccessPolicy();
        $shares = $this->services()->zoneTemplateGroupShares();
        $canManage = $access->canCurrentUserManageTemplateById($zone_templ_id);

        $this->render('edit_zone_templ.html', [
            'templ_details' => $templ_details,
            'can_manage_shares' => $canManage,
            'shared_groups' => $shares->sharedGroups($zone_templ_id, $userId),
            'shareable_groups' => $canManage ? $shares->shareableGroups($userId) : [],
            ...$this->paginationVariables($record_count, $iface_rowamount, '/zones/templates/' . $zone_templ_id . '/edit?start={PageNumber}', ['id' => $zone_templ_id]),
            'records' => $templates->getZoneTemplateRecords($zone_templ_id, $row_start, $iface_rowamount, $record_sort_by),
            'zone_templ_id' => $zone_templ_id,
            'zones_linked_count' => $zones_linked_count,
            'unsynced_zones_count' => $unsynced_zones_count,
            'perm_is_godlike' => $this->hasPermission(Permission::PERM_USER_IS_UEBERUSER),
            'perm_zone_templ_add' => $this->hasPermission(Permission::PERM_ZONE_TEMPL_ADD),
        ]);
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

    public function updateZoneTemplateDetails(int $zone_templ_id): void
    {
        $constraints = [
            'templ_name' => new Assert\Required([
                new Assert\NotBlank(message: sprintf(_('The %s field is required.'), 'templ_name'), normalizer: 'trim')
            ]),
            'templ_descr' => [
                new Assert\Length(max: 1024)
            ]
        ];

        $this->setValidationConstraints($constraints);

        $postParams = $this->httpRequest->getPostParams();
        if (!$this->doValidateRequest($postParams)) {
            $this->addSystemMessage('error', (string)$this->firstValidationError($postParams));
            return;
        }

        $userId = $this->getUserContextService()->getLoggedInUserId();
        $access = $this->services()->zoneTemplateAccessPolicy();
        $shares = $this->services()->zoneTemplateGroupShares();
        // Group members edit without the share list; only the owner's form carries it
        $submittedGroups = null;
        if (isset($postParams['templ_groups_shown']) && $access->canCurrentUserManageTemplateById($zone_templ_id)) {
            $posted = $postParams['templ_groups'] ?? [];
            $submittedGroups = is_array($posted) ? $posted : [$posted];
            $refused = $shares->refusal($zone_templ_id, $submittedGroups, $userId);
            if ($refused !== null) {
                $this->addSystemMessage('error', (string)$refused->message);
                return;
            }
        }

        $edited = $this->zoneTemplate()->editZoneTempl($postParams, $zone_templ_id, $userId);
        if (!$edited->success) {
            $this->addSystemMessage('error', (string)$edited->message);
            return;
        }
        // A template made global just dropped its shares (see updateZoneTemplate)
        if ($submittedGroups !== null && $this->services()->zoneTemplateRepository()->getOwner($zone_templ_id) !== 0) {
            $shared = $shares->update($zone_templ_id, $submittedGroups, $userId);
            if (!$shared->success) {
                $this->addSystemMessage('error', (string)$shared->message);
                return;
            }
        }
        $auditService = $this->services()->auditService();
        $auditService->logZoneTemplateEdit($zone_templ_id, $postParams['templ_name'] ?? '');
        $this->setMessage('list_zone_templ', 'success', _('Zone template has been updated successfully.'));
        $this->redirect('/zones/templates');
    }

    public function updateZoneRecords(int $zone_templ_id): void
    {
        $userId = $this->getUserContextService()->getLoggedInUserId();
        $zones = $this->zoneTemplate()->getZoneAndDomainIdsByTemplate($zone_templ_id, $userId);
        $domainManager = $this->services()->domainManager();
        $syncService = $this->services()->zoneTemplateSync();

        $defaultTtl = $this->config->get('dns', 'ttl', 86400);
        $syncedZoneIds = [];
        $failures = [];
        $partial = [];
        foreach ($zones as $zone) {
            // A reviewed zone does not take direct record writes, as in the zone editor's template change
            if ($this->changeApprovalModeForZone((int)$zone['domain_id']) === ChangeApprovalPolicy::MODE_REQUEST) {
                $failures[] = ChangeRequestMessages::requiresApproval();
                continue;
            }
            // PowerDNS record updates use domain_id; sync tracking uses Poweradmin zones.id.
            // Only mark a zone as synced once its records actually took, otherwise a
            // failed zone is recorded as up to date and never retried.
            $updated = $domainManager->updateZoneRecords($defaultTtl, $zone['domain_id'], $zone_templ_id);
            if ($updated->success) {
                $syncedZoneIds[] = $zone['zone_id'];
            } elseif ($updated->refusal === Refusal::INVALID_INPUT) {
                // The applier refuses this way only for skipped records (CNAME conflict or type list); the rest was written
                $partial[] = (string)$updated->message;
            } else {
                $failures[] = (string)$updated->message;
            }
        }

        $syncService->markZonesAsSynced($syncedZoneIds, $zone_templ_id);

        if ($failures !== [] || $partial !== []) {
            $summary = [];
            if ($failures !== []) {
                $summary[] = sprintf(ngettext('%d zone could not be updated.', '%d zones could not be updated.', count($failures)), count($failures));
            }
            if ($partial !== []) {
                $summary[] = sprintf(
                    ngettext(
                        '%d zone was updated without some of the template records.',
                        '%d zones were updated without some of the template records.',
                        count($partial)
                    ),
                    count($partial)
                );
            }
            $this->setMessage('edit_zone_templ', 'warning', implode(' ', $summary));
            foreach (array_unique(array_merge($failures, $partial)) as $reason) {
                $this->addSystemMessage('error', $reason);
            }
        } else {
            $this->setMessage('edit_zone_templ', 'success', _('Zones have been updated successfully.'));
        }
        $this->redirect('/zones/templates/' . $zone_templ_id . '/edit');
    }

    private function saveTemplateAs(int $zone_templ_id): void
    {
        // Check if user has permission to add templates
        if (
            !($this->hasPermission(Permission::PERM_ZONE_TEMPL_ADD) ||
              $this->hasPermission(Permission::PERM_USER_IS_UEBERUSER))
        ) {
            $this->showError(_('You do not have permission to create new zone templates.'));
            return;
        }

        $constraints = [
            'templ_name' => new Assert\Required([
                new Assert\NotBlank(message: sprintf(_('The %s field is required.'), 'templ_name'), normalizer: 'trim')
            ]),
            'templ_descr' => [
                new Assert\Length(max: 1024)
            ]
        ];

        $this->setValidationConstraints($constraints);

        $postParams = $this->httpRequest->getPostParams();
        if (!$this->doValidateRequest($postParams)) {
            $this->addSystemMessage('error', (string)$this->firstValidationError($postParams));
            return;
        }

        $templateExists = $this->zoneTemplate()->zoneTemplNameExists($postParams['templ_name']);
        $currentTemplate = $this->services()->zoneTemplateRepository()->getZoneTemplateDetails($zone_templ_id) ?: [];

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
        $records = $this->services()->zoneTemplateRepository()->getZoneTemplateRecords($zone_templ_id);

        // For a simple "save as" with no domain substitution
        $options = [];
        if (isset($postParams['templ_global'])) {
            $options['global'] = true;
        }

        // Call the addZoneTemplSaveAs with the correct signature
        $saved = $this->zoneTemplate()->addZoneTemplSaveAs(
            $postParams['templ_name'],
            (string)($postParams['templ_descr'] ?? ''),
            (int)$this->getCurrentUserId(),
            $records,
            $options,
            '' // Empty domain since we're not doing domain substitution
        );

        if (!$saved->success) {
            $this->addSystemMessage('error', (string)$saved->message);
            return;
        }
        if ($saved->message !== null) {
            $this->setMessage('list_zone_templ', 'warning', $saved->message);
        }
        $this->setMessage('list_zone_templ', 'success', _('Zone template has been copied successfully.'));
        $this->redirect('/zones/templates');
    }
}
