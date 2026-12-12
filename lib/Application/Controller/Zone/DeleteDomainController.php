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

namespace Poweradmin\Application\Controller\Zone;

use Poweradmin\Application\Controller\BaseController;
use Poweradmin\Application\Service\Zone\ChangeRequestMessages;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Utility\DnsIdnService;
use Poweradmin\Domain\Service\Zone\ZoneManagementService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\IpHelper;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Handles the delete-zone confirmation page and deletes the zone on confirmed POST.
 */
class DeleteDomainController extends BaseController
{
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
        $userId = $this->getUserContextService()->getLoggedInUserId();
        $user_is_zone_owner = $this->isZoneOwner($zone_id);
        $permissionService = $this->services()->permissionService();
        $canDelete = $permissionService->canPerformZoneAction($userId, $zone_id, Permission::PERM_ZONE_DELETE_OWN);
        $canDeleteOthers = $this->hasPermission(Permission::PERM_ZONE_DELETE_OTHERS);
        $canDeleteDirectly = $canDeleteOthers || $canDelete;

        // With approval on, a request level stands in for the missing delete permission,
        // and require_review_for_all turns every deletion into a request
        $requestsDeletion = false;
        if ($this->changeApproval()->enabled()) {
            $canRequest = $permissionService->getChangeRequestPermissionLevelForZone((int)$userId, $zone_id) !== 'none';
            $requestsDeletion = (bool)$this->config->get('approval', 'require_review_for_all', false)
                ? ($canDeleteDirectly || $canRequest)
                : (!$canDeleteDirectly && $canRequest);
        }

        $this->checkCondition(
            !$canDeleteDirectly && !$requestsDeletion,
            _("You do not have the permission to delete a zone.")
        );

        if ($this->isPost() && $requestsDeletion) {
            $this->requestDomainDeletion($zone_id);
        } elseif ($this->isPost()) {
            $this->deleteDomain($zone_id);
        } else {
            $this->showDeleteDomain($zone_id, $requestsDeletion);
        }
    }

    /**
     * Files the deletion as a change request and returns to the zone list.
     */
    private function requestDomainDeletion(int $zone_id): void
    {
        $zone_info = $this->canViewZones() ? $this->services()->domainRepository()->getZoneInfoFromId($zone_id) : [];
        $comment = trim((string)$this->httpRequest->getPostParam('request_comment', ''));
        $result = $this->services()->zoneChangeRequestService()->fileZoneDelete(
            $zone_id,
            (int)$this->getCurrentUserId(),
            (string)$this->getUserContextService()->getLoggedInUsername(),
            $comment === '' ? null : $comment
        );

        $isReverse = !empty($zone_info['name']) && DnsHelper::isReverseZoneName($zone_info['name']);
        $listPage = $isReverse ? 'list_reverse_zones' : 'list_forward_zones';
        if ($result->success) {
            $this->setMessage($listPage, 'success', _('The zone deletion was submitted for approval.'));
        } else {
            $this->setMessage($listPage, 'error', ChangeRequestMessages::forResult($result));
        }
        $this->redirect($isReverse ? '/zones/reverse' : '/zones/forward');
    }

    private function deleteDomain(int $zone_id): void
    {
        $zone_info = $this->canViewZones() ? $this->services()->domainRepository()->getZoneInfoFromId($zone_id) : [];

        // The zone service deletes keys, comments, records and metadata with the zone, as the API does
        $deleted = $this->createZoneManagementService()->deleteZone($zone_id);
        if ($deleted['success']) {
            $this->services()->auditService()->logZoneDelete((string)$zone_info['name'], (string)$zone_info['type']);

            // Check if the zone is a reverse zone and redirect accordingly
            if (!empty($zone_info['name']) && DnsHelper::isReverseZoneName($zone_info['name'])) {
                $this->setMessage('list_reverse_zones', 'success', _('Zone has been deleted successfully.'));
                $this->redirect('/zones/reverse');
            } else {
                $this->setMessage('list_forward_zones', 'success', _('Zone has been deleted successfully.'));
                $this->redirect('/zones/forward');
            }
        } else {
            // The backend may already have dropped the zone, so leave the page instead of re-rendering it.
            $this->addSystemMessage('error', ($deleted['code'] ?? null) === ZoneManagementService::ERR_NOT_FOUND
                ? _('There is no zone with this ID.')
                : _('The zone could not be deleted.'));
            $this->redirect(!empty($zone_info['name']) && DnsHelper::isReverseZoneName($zone_info['name']) ? '/zones/reverse' : '/zones/forward');
        }
    }

    private function showDeleteDomain(int $zone_id, bool $requestsDeletion = false): void
    {
        $domainRepository = $this->services()->domainRepository();
        $mayView = $this->canViewZones();
        $zone_info = $mayView ? $domainRepository->getZoneInfoFromId($zone_id) : [];
        if ($mayView && empty($zone_info['name'])) {
            // Back after the zone was deleted
            $this->addSystemMessage('error', _('There is no zone with this ID.'));
            $this->redirect('/zones/forward');
            return;
        }
        $ownershipView = $this->services()->permissionService()->getZoneOwnershipViewPermissionLevel((int)$this->getCurrentUserId());
        $show_zone_owners = $ownershipView === 'all' || ($ownershipView === 'own' && $this->isZoneOwner($zone_id));
        $zone_owners = $show_zone_owners ? $this->services()->userRepository()->getZoneOwnerFullNames($zone_id) : '';

        $slave_master_exists = false;
        if (($zone_info['type'] ?? '') == 'SLAVE') {
            $slave_master = $domainRepository->getDomainMaster($zone_id);
            if ($slave_master) {
                // Extract first IP from master field (can contain multiple IPs, hostnames, ports)
                $master_ip = IpHelper::extractFirstIpFromMaster($slave_master);
                $supermasterManager = $this->services()->supermasterManager();
                if ($master_ip && $supermasterManager->supermasterExists($master_ip)) {
                    $slave_master_exists = true;
                }
            }
        }

        $idn_zone_name = DnsIdnService::toIdnAlias((string)($zone_info['name'] ?? ''));

        $this->setPageTitle(_('Delete zone'));

        $this->render('delete_domain.html', [
            'zone_id' => $zone_id,
            'zone_info' => $zone_info + ['name' => '', 'type' => ''],
            'idn_zone_name' => $idn_zone_name,
            'zone_display_name' => DnsIdnService::toDisplay((string)($zone_info['name'] ?? '')),
            'zone_owners' => $zone_owners,
            'show_zone_owners' => $show_zone_owners,
            'slave_master_exists' => $slave_master_exists,
            'is_reverse_zone' => DnsHelper::isReverseZoneName((string)($zone_info['name'] ?? '')),
            'requests_deletion' => $requestsDeletion,
            'require_change_comment' => (bool)$this->config->get('logging', 'require_change_comment', false),
        ]);
    }
}
