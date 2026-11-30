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

namespace Poweradmin\Application\Controller;

use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Service\AuditService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\ZoneTemplate;

class UnlinkZonesTemplController extends BaseController
{
    private Request $request;

    public function __construct(array $request)
    {
        parent::__construct($request);
        $this->request = new Request();
    }

    public function run(): void
    {
        $perm_godlike = $this->hasPermission('user_is_ueberuser');
        $perm_zone_edit = $this->hasPermission('zone_content_edit_own') || $this->hasPermission('zone_content_edit_others');
        $perm_zone_meta_edit = $this->hasPermission('zone_meta_edit_own') || $this->hasPermission('zone_meta_edit_others');

        $this->checkCondition(!($perm_godlike || $perm_zone_edit || $perm_zone_meta_edit), _('You do not have permission to unlink zones from templates.'));

        if ($this->isPost()) {
            $this->validateCsrfToken();

            $zone_ids = array_filter((array)$this->request->getPostParam('zone_ids', []), 'is_scalar');
            $template_id = filter_var($this->request->getPostParam('template_id'), FILTER_VALIDATE_INT);

            if (empty($zone_ids)) {
                $this->showError(_('No zones selected.'));
                return;
            }

            if (!$template_id) {
                $this->showError(_('Invalid template ID.'));
                return;
            }

            if ($this->request->getPostParam('confirm') !== null) {
                $this->unlinkZones($zone_ids, $template_id);
            } else {
                $this->showConfirmation($zone_ids, $template_id);
            }
        } else {
            $this->showError(_('Invalid request method.'));
        }
    }

    private function unlinkZones(array $zone_ids, int $template_id): void
    {
        $successful = 0;
        $failed = 0;
        $zoneTemplate = new ZoneTemplate($this->db, $this->getConfig(), $this->createDnsBackendProvider());
        $auditService = new AuditService($this->db);

        foreach ($zone_ids as $zone_id) {
            $zone_id = filter_var($zone_id, FILTER_VALIDATE_INT);
            if (!$zone_id) {
                $failed++;
                continue;
            }

            // Unlinking is a zone meta edit, like applying a template on the edit page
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
        $perm_godlike = $this->hasPermission('user_is_ueberuser');
        $valid_zone_ids = array_values(array_filter(
            array_map('intval', $zone_ids),
            fn(int $zone_id): bool => $zone_id > 0 && $this->mayUnlinkZone($zone_id)
        ));

        if (empty($valid_zone_ids)) {
            $this->showError(_('No valid zones selected.'));
            return;
        }

        // Get template information
        $template_details = ZoneTemplate::getZoneTemplDetails($this->db, $template_id);

        // Template list visibility, plus a template the caller's own selected zones are linked to
        $visible = $template_details
            && ($perm_godlike || (int)$template_details['owner'] === 0
                || (new ZoneTemplate($this->db, $this->getConfig()))->isUserOwnerOfTemplate($template_id, (int)$_SESSION['userid'])
                || $this->linksAnyZone($template_id, $valid_zone_ids));

        if (!$visible) {
            $this->showError(_('Template not found.'));
            return;
        }

        // Get zone details using ZoneTemplate service
        $zoneTemplate = new ZoneTemplate($this->db, $this->getConfig(), $this->createDnsBackendProvider());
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

    private function mayUnlinkZone(int $zoneId): bool
    {
        return $this->hasPermission('user_is_ueberuser')
            || $this->hasPermission('zone_meta_edit_others')
            || ($this->hasPermission('zone_meta_edit_own') && $this->isZoneOwner($zoneId));
    }

    /**
     * @param int[] $zoneIds
     */
    private function linksAnyZone(int $templateId, array $zoneIds): bool
    {
        $placeholders = implode(',', array_fill(0, count($zoneIds), '?'));
        $stmt = $this->db->prepare("SELECT 1 FROM zones WHERE zone_templ_id = ? AND domain_id IN ($placeholders)");
        $stmt->execute(array_merge([$templateId], $zoneIds));

        return $stmt->fetchColumn() !== false;
    }
}
