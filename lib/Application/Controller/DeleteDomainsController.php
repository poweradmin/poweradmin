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

use Poweradmin\Application\Service\DnsBackendProviderFactory;
use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Service\DnssecProviderFactory;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Service\Dns\DomainManager;
use Poweradmin\Domain\Service\DnsIdnService;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\IpHelper;
use Poweradmin\Infrastructure\Database\SharedZoneIds;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Service\DnsServiceFactory;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;

class DeleteDomainsController extends BaseController
{

    private LegacyLogger $auditLogger;
    private RecordCommentService $recordCommentService;
    private UserContextService $userContextService;
    private IpAddressRetriever $ipAddressRetriever;
    private Request $request;

    public function __construct(array $request)
    {
        parent::__construct($request);

        $this->request = new Request();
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
        // One list of distinct positive ids, so a duplicate or odd shape cannot skew the delete
        $zone_ids = array_values(array_unique(array_filter(
            array_map('intval', array_filter((array)$this->request->getPostParam('zone_id'), 'is_scalar')),
            fn(int $id): bool => $id > 0
        )));
        if (!$zone_ids) {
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

        if ($this->request->getPostParam('confirm') !== null) {
            $this->validateCsrfToken();
            $this->deleteDomains($zone_ids);
        }

        $this->showDomains($zone_ids);
    }

    private function verifyDeletePermission($zone_ids): void
    {
        $userId = $this->userContextService->getLoggedInUserId();
        $canDeleteOthers = $this->hasPermission('zone_delete_others');

        foreach ((array)$zone_ids as $zone_id) {
            $canDelete = $canDeleteOthers
                || $this->createPermissionService()->canPerformZoneAction($this->db, $userId, (int)$zone_id, 'zone_delete_own');
            $this->checkCondition(!$canDelete, _("You do not have the permission to delete a zone."));
        }
    }

    public function deleteDomains($zone_ids): void
    {
        $domainRepository = $this->createDomainRepository();
        $deleted_zones = $domainRepository->getZoneInfoFromIds($zone_ids);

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

        // A shared id stays with the other zone, and so does the history keyed by it
        $sharedIds = array_filter(
            array_map('intval', array_column($deleted_zones, 'id')),
            fn(int $id): bool => DnsBackendProviderFactory::isApiBackend($this->config) && SharedZoneIds::isShared($this->db, $id)
        );
        $domainManager = $this->createDomainManager();
        if ($domainManager instanceof DomainManager) {
            $report = $domainManager->deleteDomainsReport($zone_ids);
            $deletedIds = array_map('intval', $report['deleted']);
            $delete_domains = $report['failed'] === [];
        } else {
            $delete_domains = $domainManager->deleteDomains($zone_ids);
            $deletedIds = $delete_domains ? array_map('intval', $zone_ids) : [];
        }

        // Every zone that went is audited, also when another zone in the batch failed
        foreach ($deleted_zones as $deleted_zone) {
            if (!empty($deleted_zone['name']) && in_array((int)$deleted_zone['id'], $deletedIds, true)) {
                $this->auditLogger->logInfo(sprintf(
                    'client_ip:%s user:%s operation:delete_zone zone:%s zone_type:%s',
                    $this->ipAddressRetriever->getClientIp(),
                    $this->userContextService->getLoggedInUsername(),
                    $deleted_zone['name'],
                    $deleted_zone['type']
                ), $deleted_zone['id']);

                // The entry is written after the zone is gone, so cut it loose from the reusable id
                if (!in_array((int)$deleted_zone['id'], $sharedIds, true)) {
                    SharedZoneIds::detachZoneHistory($this->db, (int)$deleted_zone['id']);
                }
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
                if (empty($zone['name']) || !DnsHelper::isReverseZoneName($zone['name'])) {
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
            $is_reverse = DnsHelper::isReverseZoneName($zone['name']);
            if ($is_reverse) {
                $all_forward = false;
            } else {
                $all_reverse = false;
            }
        }

        $permissionService = $this->createPermissionService();
        $userId = $this->userContextService->getLoggedInUserId();
        // Same "all"/"own"/"none" contract as Permission::getDeletePermission(), but off
        // the request-cached service the delete check above already warmed
        $perm_delete = $permissionService->getDeletePermissionLevel($userId);
        foreach ($zones as &$zone) {
            // Effectively always true here: verifyDeletePermission() already blocked
            // any zone the user cannot delete. Kept for the template contract.
            $zone['user_can_delete'] = $permissionService->canDeleteZone($userId, (bool)$zone['is_owner']);
        }
        unset($zone);

        $this->setPageTitle(_('Delete zones'));
        $this->render('delete_domains.html', [
            'perm_delete' => $perm_delete,
            'zones' => $zones,
            'show_zone_owners' => $permissionService->getZoneOwnershipViewPermissionLevel((int)$userId) !== 'none',
            'error' => _("You do not have the permission to delete a zone."),
            'is_reverse_zone' => $all_reverse, // If all zones are reverse, use reverse breadcrumb
            'is_mixed_zones' => (!$all_reverse && !$all_forward) // Flag for mixed zone types
        ]);
    }

    private function getZoneInfo($zone_ids): array
    {
        $zones = [];
        $domainRepository = $this->createDomainRepository();
        $supermasterManager = DnsServiceFactory::createSupermasterManager($this->db, $this->getConfig());

        // Fetch all zone details in one bulk call to avoid per-zone API round-trips
        $zoneInfos = [];
        foreach ($domainRepository->getZoneInfoFromIds($zone_ids) as $info) {
            $zoneInfos[(int)($info['id'] ?? 0)] = $info;
        }

        $userRepository = $this->createUserRepository();
        $ownershipView = $this->createPermissionService()->getZoneOwnershipViewPermissionLevel((int)$this->userContextService->getLoggedInUserId());
        foreach ($zone_ids as $zone_id) {
            $zones[$zone_id] = $zoneInfos[$zone_id] ?? ['id' => $zone_id];
            $zones[$zone_id]['is_owner'] = $this->isZoneOwner($zone_id);
            $showOwner = $ownershipView === 'all' || ($ownershipView === 'own' && $zones[$zone_id]['is_owner']);
            $zones[$zone_id]['owner'] = $showOwner ? $userRepository->getZoneOwnerFullNames($zone_id) : '';

            $zones[$zone_id]['has_supermaster'] = false;
            $zones[$zone_id]['slave_master'] = null;
            if ($zones[$zone_id]['type'] == "SLAVE") {
                $slave_master = $domainRepository->getDomainSlaveMaster($zone_id);
                $zones[$zone_id]['slave_master'] = $slave_master;

                if ($slave_master) {
                    // Extract first IP from master field (can contain multiple IPs, hostnames, ports)
                    $master_ip = IpHelper::extractFirstIpFromMaster($slave_master);
                    if ($master_ip && $supermasterManager->supermasterExists($master_ip)) {
                        $zones[$zone_id]['has_supermaster'] = true;
                    }
                }
            }

            $zones[$zone_id]['idn_zone_name'] = DnsIdnService::toIdnAlias($zones[$zone_id]['name']);
        }
        return $zones;
    }
}
