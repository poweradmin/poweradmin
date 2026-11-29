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
 * Script that handles zone deletion
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Exception;
use Poweradmin\Application\Service\AuditService;
use Poweradmin\Application\Service\DnssecProviderFactory;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\DnssecAlgorithm;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Service\DnsIdnService;
use Poweradmin\Domain\Service\Validator;
use Poweradmin\Domain\Utility\DnsHelper;

class DnssecDeleteKeyController extends BaseController
{

    public function run(): void
    {
        if (!$this->requireDnssecEnabled()) {
            return;
        }

        $zone_id = $this->getSafeRequestValue('zone_id');
        if (!$zone_id || !Validator::isNumber($zone_id)) {
            $this->showError(_('Invalid zone ID.'));
            return;
        }
        $zone_id = (int) $zone_id;

        $key_id = $this->getSafeRequestValue('key_id');
        if (!$key_id || !Validator::isNumber($key_id)) {
            $this->showError(_('Invalid key ID.'));
            return;
        }
        $key_id = (int) $key_id;


        // Early permission check - validate DNSSEC access before any operations
        $perm_view = Permission::getViewPermission($this->db);
        $user_is_zone_owner = $this->isZoneOwner($zone_id);

        // Check view permission first
        if ($perm_view == "none" || ($perm_view == "own" && !$user_is_zone_owner)) {
            $this->showError(_("You do not have permission to view this zone."));
            return;
        }

        // Validate zone existence
        $domainRepository = $this->createDomainRepository();
        if (!$domainRepository->zoneIdExists($zone_id)) {
            $this->showError(_('There is no zone with this ID.'));
            return;
        }

        if (!$this->createPermissionService()->canManageDnssecForZone($this->db, $this->getCurrentUserId(), $zone_id)) {
            $this->showError(_("You do not have permission to manage DNSSEC for this zone."));
            return;
        }

        $domain_name = $domainRepository->getDomainNameById($zone_id);
        $dnssecProvider = DnssecProviderFactory::create($this->db, $this->getConfig(), null, $this->logger);

        if ($dnssecProvider->isZonePresigned($domain_name)) {
            $this->setMessage('dnssec', 'error', _('This zone is presigned; DNSSEC keys are managed at the primary server.'));
            $this->redirect('/zones/' . $zone_id . '/dnssec');
            return;
        }

        if (!$dnssecProvider->keyExists($domain_name, $key_id)) {
            $this->showError($dnssecProvider->isKeyListAvailable($domain_name)
                ? _('Invalid or unexpected input given.')
                : _('DNSSEC functionality is not available. Please check PowerDNS API configuration.'));
            return;
        }

        if ($this->isPost()) {
            $this->validateCsrfToken();
            try {
                $result = $dnssecProvider->removeZoneKey($domain_name, $key_id);

                // Check if key still exists to verify deletion
                $keyStillExists = $domain_name !== null && $dnssecProvider->keyExists($domain_name, $key_id);

                if ($result && !$keyStillExists) {
                    $auditService = new AuditService($this->db);
                    $auditService->logDnssecDeleteKey($zone_id, $domain_name, $key_id);
                    $this->setMessage('dnssec', 'success', _('Zone key has been deleted successfully.'));
                } else {
                    $this->logger->warning('DNSSEC key deletion verification failed: domain={domain}, key_id={key_id}, api_result={api_result}, key_exists={key_exists}', [
                        'domain' => $domain_name,
                        'key_id' => $key_id,
                        'api_result' => (int)$result,
                        'key_exists' => (int)$keyStillExists,
                    ]);
                    $this->setMessage('dnssec', 'error', _('Failed to delete the zone key.'));
                }

                // Redirect back to DNSSEC page in either case
                $this->redirect('/zones/' . $zone_id . '/dnssec');
            } catch (Exception $e) {
                $this->logger->error('DNSSEC key deletion exception: {error}', ['error' => $e->getMessage()]);
                $this->setMessage('dnssec', 'error', _('An error occurred while deleting the DNSSEC key: ') . $e->getMessage());
                $this->redirect('/zones/' . $zone_id . '/dnssec');
            }
        }

        $this->showKeyInfo($domain_name, $key_id, $zone_id);
    }

    public function showKeyInfo($domain_name, $key_id, int $zone_id): void
    {
        $dnssecProvider = DnssecProviderFactory::create($this->db, $this->getConfig(), null, $this->logger);
        $key_info = $dnssecProvider->getZoneKey($domain_name, $key_id);

        $idn_zone_name = DnsIdnService::toIdnAlias($domain_name);

        $this->setPageTitle(_('DNSSEC'));
        $this->render('dnssec_delete_key.html', [
            'domain_name' => $domain_name,
            'idn_zone_name' => $idn_zone_name,
            'zone_display_name' => DnsIdnService::toDisplay($domain_name),
            'key_id' => $key_id,
            'key_info' => $key_info,
            'algorithms' => DnssecAlgorithm::ALGORITHMS,
            'zone_id' => $zone_id,
            'is_reverse_zone' => DnsHelper::isReverseZoneName($domain_name),
        ]);
    }
}
