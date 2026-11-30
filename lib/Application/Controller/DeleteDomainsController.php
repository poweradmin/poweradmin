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
 * Script that handles zones deletion
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Poweradmin\Application\Service\DnssecProviderFactory;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Domain\Service\DnsIdnService;
use Poweradmin\Domain\Service\DnsRecord;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\IpHelper;
use Poweradmin\Infrastructure\Logger\DbZoneLogger;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;

class DeleteDomainsController extends BaseController
{

    private LegacyLogger $auditLogger;
    private RecordCommentService $recordCommentService;
    private UserContextService $userContextService;
    private IpAddressRetriever $ipAddressRetriever;

    public function __construct(array $request)
    {
        parent::__construct($request);

        $this->auditLogger = new LegacyLogger($this->db);
        $backendProvider = $this->createDnsBackendProvider();
        $repositoryFactory = $this->getRepositoryFactory($backendProvider);
        $recordCommentRepository = $repositoryFactory->createRecordCommentRepository();
        $this->recordCommentService = new RecordCommentService($recordCommentRepository);
        $this->userContextService = new UserContextService();
        $this->ipAddressRetriever = new IpAddressRetriever($_SERVER);
    }

    public function run(): void
    {
        $zone_ids = array_values(array_unique(array_filter(
            array_map('intval', array_filter((array)($_POST['zone_id'] ?? []), 'is_scalar')),
            fn($id) => $id > 0
        )));
        if ($zone_ids === []) {
            $referrer = $_SERVER['HTTP_REFERER'] ?? null;
            $return_page = 'list_forward_zones';

            if ($referrer && str_contains($referrer, 'list_reverse_zones')) {
                $return_page = 'list_reverse_zones';
            }

            $this->setMessage($return_page, 'error', _('No zone selected for deletion.'));
            $route = $return_page === 'list_reverse_zones' ? '/zones/reverse' : '/zones/forward';
            $this->redirect($route);
            return;
        }

        // Deleting a zone requires delete permission for every selected zone
        // (direct or group ownership); matches the single-zone delete controller.
        $this->verifyDeletePermission($zone_ids);

        if (isset($_POST['confirm'])) {
            $this->validateCsrfToken();
            $this->deleteDomains($zone_ids);
        }

        $this->showDomains($zone_ids);
    }

    private function verifyDeletePermission($zone_ids): void
    {
        $userId = $this->userContextService->getLoggedInUserId();
        $canDeleteOthers = UserManager::verifyPermission($this->db, 'zone_delete_others');

        foreach ((array)$zone_ids as $zone_id) {
            $canDelete = $canDeleteOthers
                || UserManager::canUserPerformZoneAction($this->db, $userId, (int)$zone_id, 'zone_delete_own');
            $this->checkCondition(!$canDelete, _("You do not have the permission to delete a zone."));
        }
    }

    public function deleteDomains($zone_ids): void
    {
        $dnsRecord = new DnsRecord($this->db, $this->getConfig());
        $deleted_zones = $dnsRecord->getZoneInfoFromIds($zone_ids);

        // Handle DNSSEC before deletion - PowerDNS API modifies records directly,
        // which would conflict with the deletion transaction
        $pdnssec_use = $this->config->get('dnssec', 'enabled', false);
        if ($pdnssec_use) {
            $dnssecProvider = DnssecProviderFactory::create($this->db, $this->getConfig());
            // Permission for every zone was already established by verifyDeletePermission()
            foreach ($deleted_zones as $zone) {
                if ($zone['type'] == 'MASTER' && !empty($zone['name'])) {
                    if ($dnssecProvider->isZoneSecured($zone['name'], $this->config)) {
                        $dnssecProvider->unsecureZone($zone['name']);
                    }
                }
            }
        }

        $result = $dnsRecord->deleteDomainsReporting($zone_ids);
        $delete_domains = $result['failed'] === [];

        // Audit every zone that was removed, even when another zone in the batch failed
        $zoneLogger = new DbZoneLogger($this->db, $this->createDnsBackendProvider());
        foreach ($deleted_zones as $deleted_zone) {
            if (!empty($deleted_zone['name']) && in_array((int)$deleted_zone['id'], array_map('intval', $result['deleted']), true)) {
                $this->auditLogger->logInfo(sprintf(
                    'client_ip:%s user:%s operation:delete_zone zone:%s zone_type:%s',
                    $this->ipAddressRetriever->getClientIp(),
                    LegacyLogger::encodeUser($this->userContextService->getLoggedInUsername()),
                    LegacyLogger::value($deleted_zone['name']),
                    LegacyLogger::value($deleted_zone['type'])
                ), $deleted_zone['id']);
                // The delete entry is written after the zone is gone, so detach it too
                $zoneLogger->detachZone((int)$deleted_zone['id']);
            }
        }

        if ($delete_domains) {
            // Delete associated comments - wrapped in try-catch to prevent
            // comment deletion failures from breaking zone deletion
            foreach ($zone_ids as $zone_id) {
                try {
                    $this->recordCommentService->deleteCommentsByDomainId($zone_id);
                } catch (\Exception $e) {
                    // Log the error but continue - zone deletion should not fail
                    // because of comment cleanup issues
                    $this->logger->error('Failed to delete comments for zone {zone_id}: {error}', ['zone_id' => $zone_id, 'error' => $e->getMessage()]);
                }
            }

            // Determine if we should redirect to reverse or forward zones page
            $all_reverse = true;
            foreach ($deleted_zones as $zone) {
                if (empty($zone['name']) || !DnsHelper::isReverseZone($zone['name'])) {
                    $all_reverse = false;
                    break;
                }
            }

            $return_page = $all_reverse ? 'list_reverse_zones' : 'list_forward_zones';

            if (count($deleted_zones) == 1) {
                $this->setMessage($return_page, 'success', _('Zone has been deleted successfully.'));
            } else {
                $this->setMessage($return_page, 'success', _('Zones have been deleted successfully.'));
            }
            $route = $return_page === 'list_reverse_zones' ? '/zones/reverse' : '/zones/forward';
            $this->redirect($route);
        }
    }

    public function showDomains($zone_ids): void
    {
        $zones = $this->getZoneInfo($zone_ids);
        // Check if we're dealing with only reverse zones, only forward zones, or mixed
        $all_reverse = true;
        $all_forward = true;

        foreach ($zones as $zone) {
            $is_reverse = DnsHelper::isReverseZone($zone['name']);
            if ($is_reverse) {
                $all_forward = false;
            } else {
                $all_reverse = false;
            }
        }

        $this->setPageTitle(_('Delete zones'));
        $this->render('delete_domains.html', [
            'perm_delete' => Permission::getDeletePermission($this->db),
            'zones' => $zones,
            'error' => _("You do not have the permission to delete a zone."),
            'is_reverse_zone' => $all_reverse, // If all zones are reverse, use reverse breadcrumb
            'is_mixed_zones' => (!$all_reverse && !$all_forward) // Flag for mixed zone types
        ]);
    }

    private function getZoneInfo($zone_ids): array
    {
        $zones = [];
        $dnsRecord = new DnsRecord($this->db, $this->getConfig());

        $userId = $this->userContextService->getLoggedInUserId();
        $canDeleteOthers = UserManager::verifyPermission($this->db, 'zone_delete_others');

        foreach ($zone_ids as $zone_id) {
            $zones[$zone_id]['id'] = $zone_id;
            $zones[$zone_id] = $dnsRecord->getZoneInfoFromId($zone_id);
            $zones[$zone_id]['owner'] = UserManager::getFullnamesOwnersFromFomainId($this->db, $zone_id);
            $zones[$zone_id]['is_owner'] = UserManager::verifyUserIsOwnerZoneId($this->db, $zone_id);

            // Effectively always true here: verifyDeletePermission() already blocked
            // any zone the user cannot delete. Kept for the template contract.
            $zones[$zone_id]['can_delete'] = $canDeleteOthers
                || UserManager::canUserPerformZoneAction($this->db, $userId, $zone_id, 'zone_delete_own');

            $zones[$zone_id]['has_supermaster'] = false;
            $zones[$zone_id]['slave_master'] = null;
            if ($zones[$zone_id]['type'] == "SLAVE") {
                $slave_master = $dnsRecord->getDomainSlaveMaster($zone_id);
                $zones[$zone_id]['slave_master'] = $slave_master;

                if ($slave_master) {
                    // Extract first IP from master field (can contain multiple IPs, hostnames, ports)
                    $master_ip = IpHelper::extractFirstIpFromMaster($slave_master);
                    if ($master_ip && $dnsRecord->supermasterExists($master_ip)) {
                        $zones[$zone_id]['has_supermaster'] = true;
                    }
                }
            }

            if (str_starts_with($zones[$zone_id]['name'], "xn--")) {
                $zones[$zone_id]['idn_zone_name'] = DnsIdnService::toUtf8($zones[$zone_id]['name']);
            } else {
                $zones[$zone_id]['idn_zone_name'] = "";
            }
        }
        return $zones;
    }
}
