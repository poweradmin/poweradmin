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
 * @copyright   2010-2025 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Poweradmin\Application\Service\DnsBackendProviderFactory;
use Poweradmin\Application\Service\DnssecProviderFactory;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Service\DnsIdnService;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\IpHelper;
use Poweradmin\Infrastructure\Database\SharedZoneIds;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Service\DnsServiceFactory;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Symfony\Component\Validator\Constraints as Assert;

class DeleteDomainController extends BaseController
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
        $constraints = [
            'id' => [
                new Assert\NotBlank(),
                new Assert\Type('numeric')
            ]
        ];

        $this->setValidationConstraints($constraints);

        if (!$this->doValidateRequest($this->getRequest())) {
            $this->showFirstValidationError($this->getRequest());
        }

        $zone_id = (int)$this->getSafeRequestValue('id');

        // Check zone-specific delete permission (includes group permissions)
        $userId = $this->userContextService->getLoggedInUserId();
        $user_is_zone_owner = $this->isZoneOwner($zone_id);
        $canDelete = $this->createPermissionService()->canPerformZoneAction($this->db, $userId, $zone_id, 'zone_delete_own');
        $canDeleteOthers = $this->hasPermission('zone_delete_others');

        $this->checkCondition(
            !$canDeleteOthers && !$canDelete,
            _("You do not have the permission to delete a zone.")
        );

        if ($this->isPost()) {
            $this->validateCsrfToken();
            $this->deleteDomain($zone_id);
        } else {
            $this->showDeleteDomain($zone_id);
        }
    }

    private function deleteDomain(int $zone_id): void
    {
        $domainRepository = $this->createDomainRepository();
        $zone_info = $domainRepository->getZoneInfoFromId($zone_id);
        $pdnssec_use = $this->config->get('dnssec', 'enabled', false);

        if ($pdnssec_use && $zone_info['type'] == 'MASTER') {
            $zone_name = $domainRepository->getDomainNameById($zone_id);

            $dnssecProvider = DnssecProviderFactory::create($this->db, $this->getConfig());
            if ($dnssecProvider->isZoneSecured($zone_name, $this->config)) {
                $dnssecProvider->unsecureZone($zone_name);
            }
        }

        // A shared id stays with the other zone, and so does the history keyed by it
        $sharedId = DnsBackendProviderFactory::isApiBackend($this->config) && SharedZoneIds::isShared($this->db, $zone_id);
        if ($this->createDomainManager()->deleteDomain($zone_id)) {
            $this->auditLogger->logInfo(sprintf(
                'client_ip:%s user:%s operation:delete_zone zone:%s zone_type:%s',
                $this->ipAddressRetriever->getClientIp(),
                $this->userContextService->getLoggedInUsername(),
                $zone_info['name'],
                $zone_info['type']
            ), $zone_id);

            // The entry is written after the zone is gone, so cut it loose from the reusable id
            if (!$sharedId) {
                SharedZoneIds::detachZoneHistory($this->db, (int)$zone_id);
            }

            // Delete associated comments - wrapped in try-catch to prevent
            // comment deletion failures from breaking zone deletion
            try {
                $this->recordCommentService->deleteCommentsByDomainId($zone_id);
            } catch (\Exception $e) {
                $this->logger->error('Failed to delete comments for zone {zone_id}: {error}', ['zone_id' => $zone_id, 'error' => $e->getMessage()]);
            }

            // Check if the zone is a reverse zone and redirect accordingly
            if (!empty($zone_info['name']) && DnsHelper::isReverseZoneName($zone_info['name'])) {
                $this->setMessage('list_reverse_zones', 'success', _('Zone has been deleted successfully.'));
                $this->redirect('/zones/reverse');
            } else {
                $this->setMessage('list_forward_zones', 'success', _('Zone has been deleted successfully.'));
                $this->redirect('/zones/forward');
            }
        }
    }

    private function showDeleteDomain(int $zone_id): void
    {
        $domainRepository = $this->createDomainRepository();
        $mayView = Permission::getViewPermission($this->db) !== 'none';
        $zone_info = $mayView ? $domainRepository->getZoneInfoFromId($zone_id) : [];
        if (!$mayView) {
            $this->addSystemMessage('error', _('You do not have permission to view this zone.'));
        } elseif (empty($zone_info['name'])) {
            // Back after the zone was deleted
            $this->addSystemMessage('error', _('There is no zone with this ID.'));
            $this->redirect('/zones/forward');
            return;
        }
        $ownershipView = $this->createPermissionService()->getZoneOwnershipViewPermissionLevel((int)$this->userContextService->getLoggedInUserId());
        $show_zone_owners = $ownershipView === 'all' || ($ownershipView === 'own' && $this->isZoneOwner($zone_id));
        $zone_owners = $show_zone_owners ? $this->createUserRepository()->getZoneOwnerFullNames($zone_id) : '';

        $slave_master_exists = false;
        if (($zone_info['type'] ?? '') == 'SLAVE') {
            $slave_master = $domainRepository->getDomainSlaveMaster($zone_id);
            if ($slave_master) {
                // Extract first IP from master field (can contain multiple IPs, hostnames, ports)
                $master_ip = IpHelper::extractFirstIpFromMaster($slave_master);
                $supermasterManager = DnsServiceFactory::createSupermasterManager($this->db, $this->getConfig());
                if ($master_ip && $supermasterManager->supermasterExists($master_ip)) {
                    $slave_master_exists = true;
                }
            }
        }

        $idn_zone_name = DnsIdnService::toIdnAlias((string)($zone_info['name'] ?? ''));

        $this->render('delete_domain.html', [
            'zone_id' => $zone_id,
            'zone_info' => $zone_info + ['name' => '', 'type' => ''],
            'idn_zone_name' => $idn_zone_name,
            'zone_display_name' => DnsIdnService::toDisplay((string)($zone_info['name'] ?? '')),
            'zone_owners' => $zone_owners,
            'show_zone_owners' => $show_zone_owners,
            'slave_master_exists' => $slave_master_exists,
            'is_reverse_zone' => DnsHelper::isReverseZoneName((string)($zone_info['name'] ?? '')),
        ]);
    }
}
