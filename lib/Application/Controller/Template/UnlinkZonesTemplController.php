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
use Poweradmin\Domain\Model\Permission;

/**
 * Handles unlinking selected zones from a zone template, with a confirmation step.
 */
class UnlinkZonesTemplController extends BaseController
{

    public function run(): void
    {
        $perm_godlike = $this->hasPermission(Permission::PERM_USER_IS_UEBERUSER);
        $perm_zone_edit = $this->hasPermission(Permission::PERM_ZONE_CONTENT_EDIT_OWN) || $this->hasPermission(Permission::PERM_ZONE_CONTENT_EDIT_OTHERS);
        $perm_zone_meta_edit = $this->hasPermission(Permission::PERM_ZONE_META_EDIT_OWN) || $this->hasPermission(Permission::PERM_ZONE_META_EDIT_OTHERS);

        $this->checkCondition(!($perm_godlike || $perm_zone_edit || $perm_zone_meta_edit), _('You do not have permission to unlink zones from templates.'));

        if ($this->isPost()) {
            // A scalar or nested value is not a list of ids
            $zone_ids = array_values(array_filter((array)$this->httpRequest->getPostParam('zone_ids', []), 'is_scalar'));
            $template_id = filter_var($this->httpRequest->getPostParam('template_id'), FILTER_VALIDATE_INT);

            if (empty($zone_ids)) {
                $this->showError(_('No zones selected.'));
                return;
            }

            if (!$template_id) {
                $this->showError(_('Invalid template ID.'));
                return;
            }

            if ($this->httpRequest->getPostParam('confirm') !== null) {
                $this->unlinkZones($zone_ids, $template_id);
            } else {
                $this->showConfirmation($zone_ids, $template_id);
            }
        } else {
            $this->showError(_('Invalid request method.'));
        }
    }

    /**
     * Unlinking drops the zone out of template sync, which the zone edit page treats as a meta edit.
     */
    private function mayUnlinkZone(int $zoneId): bool
    {
        $userId = $this->getCurrentUserId();

        return $userId !== null && $this->services()->permissionService()->canEditZoneMeta((int)$userId, $zoneId);
    }

    private function unlinkZones(array $zone_ids, int $template_id): void
    {
        $successful = 0;
        $failed = 0;
        $zoneTemplate = $this->services()->zoneTemplateService();
        $auditService = $this->services()->auditService();

        foreach ($zone_ids as $zone_id) {
            $zone_id = filter_var($zone_id, FILTER_VALIDATE_INT);
            if (!$zone_id) {
                $failed++;
                continue;
            }

            if (!$this->mayUnlinkZone($zone_id)) {
                $failed++;
                continue;
            }

            if ($zoneTemplate->unlinkZoneFromTemplate($zone_id)) {
                $auditService->logZoneTemplateUnlink($zone_id);
                $successful++;
            } else {
                $failed++;
            }
        }

        if ($successful > 0) {
            $message = sprintf(
                ngettext(
                    '%d zone has been unlinked from template successfully.',
                    '%d zones have been unlinked from template successfully.',
                    $successful
                ),
                $successful
            );

            if ($failed > 0) {
                $message .= ' ' . sprintf(
                    ngettext(
                        '%d zone could not be unlinked.',
                        '%d zones could not be unlinked.',
                        $failed
                    ),
                    $failed
                );
            }

            $this->setMessage('list_template_zones', 'success', $message);
        } else {
            $this->setMessage('list_template_zones', 'error', _('Failed to unlink zones from template.'));
        }

        $this->redirect('/zones/templates/' . $template_id . '/zones');
    }

    private function showConfirmation(array $zone_ids, int $template_id): void
    {
        // Only zones the unlink step would accept, so the page never names a foreign zone
        $valid_zone_ids = array_values(array_filter(
            array_map('intval', $zone_ids),
            fn(int $zone_id): bool => $zone_id > 0 && $this->mayUnlinkZone($zone_id)
        ));

        if (empty($valid_zone_ids)) {
            $this->showError(_('No valid zones selected.'));
            return;
        }

        // A template the user may not see answers like a missing one
        $template_details = $this->services()->zoneTemplateAccessPolicy()->canCurrentUserViewTemplate($template_id)
            ? ($this->services()->zoneTemplateRepository()->getZoneTemplateDetails($template_id) ?: [])
            : [];

        if (!$template_details) {
            $this->showError(_('Template not found.'));
            return;
        }

        // Get zone details using ZoneTemplate service
        $zoneTemplate = $this->services()->zoneTemplateService();
        $zones = $zoneTemplate->getZonesByIds($valid_zone_ids);

        $this->setPageTitle(_('Unlink zones'));
        $this->render('confirm_unlink_zones_templ.html', [
            'zones' => $zones,
            'zone_ids' => $valid_zone_ids,
            'template_id' => $template_id,
            'template_name' => $template_details['name'],
            'zone_count' => count($zones)
        ]);
    }
}
