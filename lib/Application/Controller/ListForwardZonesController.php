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
 * Script that displays forward zone list
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2025 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Poweradmin\Application\Service\ResultPaginator;
use Poweradmin\Application\Presenter\PaginationPresenter;
use Poweradmin\Application\Presenter\ZoneStartingLettersPresenter;
use Poweradmin\Application\Service\HybridPermissionService;
use Poweradmin\Application\Service\PaginationService;
use Poweradmin\Application\Service\UserService;
use Poweradmin\Application\Service\ZoneService;
use Poweradmin\Application\Service\ZoneSyncService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Domain\Service\ZoneOwnershipModeService;
use Poweradmin\Infrastructure\Repository\DbUserGroupMemberRepository;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use Poweradmin\Application\Service\DnsBackendProviderFactory;
use Poweradmin\Infrastructure\Repository\DbZoneGroupRepository;
use Poweradmin\Infrastructure\Repository\DbUserGroupRepository;
use Poweradmin\Infrastructure\Service\HttpPaginationParameters;

class ListForwardZonesController extends BaseController
{
    public function run(): void
    {
        $perm_view_zone_own = UserManager::verifyPermission($this->db, 'zone_content_view_own');
        $perm_view_zone_others = UserManager::verifyPermission($this->db, 'zone_content_view_others');

        $permission_check = !($perm_view_zone_own || $perm_view_zone_others);
        $this->checkCondition($permission_check, _('You do not have sufficient permissions to view this page.'));

        // Set the current page for navigation highlighting
        $this->setCurrentPage('list_forward_zones');
        $this->setPageTitle(_('Forward Zones'));

        if ($this->isPost() && $this->getSafeRequestValue('action') === 'sync') {
            $this->validateCsrfToken();
            $this->forceSyncFromApi();
            return;
        }

        $this->listForwardZones();
    }

    private function forceSyncFromApi(): void
    {
        if (!DnsBackendProviderFactory::isApiBackend($this->getConfig())) {
            $this->redirect('/zones/forward');
            return;
        }

        if (!UserManager::verifyPermission($this->db, 'user_is_ueberuser')) {
            $this->setMessage('list_forward_zones', 'error', _('You do not have permission to sync zones from PowerDNS.'));
            $this->redirect('/zones/forward');
            return;
        }

        $backendProvider = DnsBackendProviderFactory::create($this->db, $this->getConfig(), $this->logger);
        $syncService = new ZoneSyncService($this->db, $backendProvider, 300, $this->logger);

        try {
            $result = $syncService->sync();
            $this->setMessage('list_forward_zones', 'success', sprintf(
                _('Zones synced from PowerDNS: %d added, %d updated, %d removed.'),
                $result['added'],
                $result['updated'],
                $result['removed']
            ));
        } catch (\Throwable $e) {
            $this->logger->warning('Forced zone sync failed: {error}', ['error' => $e->getMessage()]);
            $this->setMessage('list_forward_zones', 'error', sprintf(
                _('Zone sync failed: %s'),
                $e->getMessage()
            ));
        }

        $this->redirect('/zones/forward');
    }

    private function listForwardZones(): void
    {
        $pdnssec_use = $this->config->get('dnssec', 'enabled', false);
        $iface_zonelist_fullname = $this->config->get('interface', 'display_fullname_in_zone_list', false);

        // Get user preferences for zone list display
        $userPreferenceService = $this->createUserPreferenceService();
        $userId = $this->getCurrentUserId();
        $iface_zonelist_serial = $userPreferenceService->getShowZoneSerial($userId);
        $iface_zonelist_template = $userPreferenceService->getShowZoneTemplate($userId);

        // Create pagination service and get user preference
        $paginationService = $this->createPaginationService();
        $default_rowamount = $this->config->get('interface', 'rows_per_page', 10);
        $iface_rowamount = $paginationService->getUserRowsPerPage($default_rowamount, $userId);

        $row_start = 0;
        if (isset($_GET['start'])) {
            $row_start = ResultPaginator::offset((int)$_GET['start'], $iface_rowamount);
        }

        $perm_view = Permission::getViewPermission($this->db);
        $perm_edit = Permission::getEditPermission($this->db);
        $perm_delete = Permission::getDeletePermission($this->db);
        $dnsDataService = $this->createDnsDataService();

        $count_zones_view = $dnsDataService->countZones($perm_view);
        $count_zones_edit = $dnsDataService->countZones($perm_edit);
        $count_zones_delete = $dnsDataService->countZones($perm_delete);

        $letter_start = 'all';
        if ($count_zones_view > $iface_rowamount) {
            $letter_start = 'a';
            if (isset($_GET['letter'])) {
                $letter_start = htmlspecialchars($_GET['letter']);
                $_SESSION['letter'] = htmlspecialchars($_GET['letter']);
            } elseif (isset($_SESSION['letter'])) {
                $letter_start = $_SESSION['letter'];
            }
        }

        $count_zones_all_letterstart = $dnsDataService->countZones($perm_view, $letter_start);
        // A stale start (zones deleted, larger page size) shows the last page instead of an empty list
        if ($count_zones_all_letterstart > 0 && $row_start >= $count_zones_all_letterstart) {
            $row_start = intdiv($count_zones_all_letterstart - 1, $iface_rowamount) * $iface_rowamount;
        }

        $ownershipMode = new ZoneOwnershipModeService($this->getConfig());
        $isUserOwnerAllowed = $ownershipMode->isUserOwnerAllowed();
        // Group sort relies on JOINs against Poweradmin tables, which the API-backed repository can't perform
        $isApiBackend = DnsBackendProviderFactory::isApiBackend($this->getConfig());
        $isGroupOwnerAllowed = $ownershipMode->isGroupOwnerAllowed();
        $isGroupSortSupported = $isGroupOwnerAllowed && !$isApiBackend;

        $allowedSort = ['name', 'type', 'count_records'];
        if ($isUserOwnerAllowed) {
            $allowedSort[] = 'owner';
        }
        if ($isGroupSortSupported) {
            $allowedSort[] = 'group';
        }

        list($zone_sort_by, $zone_sort_direction) = $this->getZoneSortOrder('zone_sort_by', $allowedSort);

        $effectiveLetterStart = ($count_zones_view <= $iface_rowamount || $letter_start == 'all') ? 'all' : $letter_start;
        $zones = $dnsDataService->getForwardZones(
            $perm_view,
            $_SESSION['userid'],
            $effectiveLetterStart,
            $row_start,
            $iface_rowamount,
            $zone_sort_by,
            $zone_sort_direction,
            $iface_zonelist_serial,
            $iface_zonelist_template
        );

        // Augment zones with group information
        $zoneGroupRepo = new DbZoneGroupRepository($this->db, $this->getConfig(), DnsBackendProviderFactory::isApiBackend($this->getConfig()));
        $userGroupRepo = new DbUserGroupRepository($this->db);
        $memberRepo = new DbUserGroupMemberRepository($this->db);
        $allGroups = $userGroupRepo->findAll();

        // Resolve where the user can delete (direct vs. which groups grant it). Two
        // queries up front lets the per-row decision below stay in PHP, instead of
        // running canUserPerformZoneAction once per rendered zone.
        $hybridPermissions = new HybridPermissionService($this->db, $userGroupRepo, $memberRepo);
        $deleteSources = $perm_delete === 'own'
            ? $hybridPermissions->getPermissionSourcesForUser($userId, 'zone_delete_own')
            : ['has_direct' => false, 'group_ids' => []];
        // Same for editing, which the per-row batch PTR link needs
        $editSources = ['has_direct' => false, 'group_ids' => []];
        if ($perm_edit === 'own' || $perm_edit === 'own_as_client') {
            foreach (['zone_content_edit_own', 'zone_content_edit_own_as_client'] as $editPermission) {
                $sources = $hybridPermissions->getPermissionSourcesForUser($userId, $editPermission);
                $editSources['has_direct'] = $editSources['has_direct'] || $sources['has_direct'];
                $editSources['group_ids'] = array_merge($editSources['group_ids'], $sources['group_ids']);
            }
        }
        $username = $_SESSION['userlogin'];

        foreach ($zones as &$zone) {
            $groupOwnerships = $zoneGroupRepo->findByDomainId($zone['id']);
            $zoneGroupIds = array_map(fn($zg) => $zg->getGroupId(), $groupOwnerships);
            $zone['groups'] = array_map(function ($zg) use ($allGroups) {
                $groupId = $zg->getGroupId();
                foreach ($allGroups as $group) {
                    if ($group->getId() === $groupId) {
                        return $group->getName();
                    }
                }
                return 'Group #' . $groupId;
            }, $groupOwnerships);

            // Delete eligibility for the per-row delete control: must mirror the
            // hybrid check the delete endpoint runs so the button only appears when
            // the action will actually be permitted.
            if ($perm_delete === 'all') {
                $zone['user_can_delete'] = true;
            } elseif ($perm_delete === 'own') {
                $directGrants = $deleteSources['has_direct']
                    && in_array($username, $zone['users'] ?? [], true);
                $groupGrants = !empty(array_intersect($deleteSources['group_ids'], $zoneGroupIds));
                $zone['user_can_delete'] = $directGrants || $groupGrants;
            } else {
                $zone['user_can_delete'] = false;
            }

            $zone['user_can_edit'] = $perm_edit === 'all'
                || ($editSources['has_direct'] && in_array($username, $zone['users'] ?? [], true))
                || !empty(array_intersect($editSources['group_ids'], $zoneGroupIds));
        }
        unset($zone); // Break the reference

        if ($perm_view == 'none') {
            $this->showError(_('You do not have the permission to see any zones.'));
        }

        $this->render('list_forward_zones.html', [
            'zones' => $zones,
            'count_zones_all_letterstart' => $count_zones_all_letterstart,
            'count_zones_view' => $count_zones_view,
            'count_zones_edit' => $count_zones_edit,
            'count_zones_delete' => $count_zones_delete,
            'letter_start' => $letter_start,
            'iface_rowamount' => $iface_rowamount,
            'zone_sort_by' => $zone_sort_by,
            'zone_sort_direction' => $zone_sort_direction,
            'iface_zonelist_serial' => $iface_zonelist_serial,
            'iface_zonelist_template' => $iface_zonelist_template,
            'iface_zonelist_fullname' => $iface_zonelist_fullname,
            'is_user_owner_allowed' => $isUserOwnerAllowed,
            'is_group_owner_allowed' => $isGroupOwnerAllowed,
            'is_group_sort_supported' => $isGroupSortSupported,
            'pdnssec_use' => $pdnssec_use,
            'letters' => $this->getAvailableStartingLetters($letter_start, $_SESSION['userid']),
            'pagination' => $this->createAndPresentPagination($count_zones_all_letterstart, $iface_rowamount),
            'session_userlogin' => $_SESSION['userlogin'],
            'perm_edit' => $perm_edit,
            'perm_delete' => $perm_delete,
            'perm_zone_master_add' => UserManager::verifyPermission($this->db, 'zone_master_add'),
            'perm_zone_slave_add' => UserManager::verifyPermission($this->db, 'zone_slave_add'),
            'perm_is_godlike' => UserManager::verifyPermission($this->db, 'user_is_ueberuser'),
            'is_api_backend' => DnsBackendProviderFactory::isApiBackend($this->getConfig()),
        ]);
    }

    private function getAvailableStartingLetters(string $letterStart, int $userId): string
    {
        $userRepository = new DbUserRepository($this->db, $this->getConfig());
        $userService = new UserService($userRepository);
        $allow_view_others = $userService->canUserViewOthersContent($userId);

        $dnsDataService = $this->createDnsDataService();
        $availableChars = $dnsDataService->getDistinctStartingLetters($userId, $allow_view_others);

        $zoneRepository = $this->createZoneRepository();
        $zoneService = new ZoneService($zoneRepository);
        $digitsAvailable = $zoneService->checkDigitsAvailable($availableChars);

        $baseUrlPrefix = $this->config->get('interface', 'base_url_prefix', '');
        $presenter = new ZoneStartingLettersPresenter();
        return $presenter->present($availableChars, $digitsAvailable, $letterStart, $baseUrlPrefix);
    }

    private function createAndPresentPagination(int $totalItems, string $itemsPerPage): string
    {
        $httpParameters = new HttpPaginationParameters();
        $currentPage = $httpParameters->getCurrentPage();

        $paginationService = new PaginationService();
        $pagination = $paginationService->createPagination($totalItems, $itemsPerPage, $currentPage);
        $baseUrlPrefix = $this->config->get('interface', 'base_url_prefix', '');
        $presenter = new PaginationPresenter($pagination, $baseUrlPrefix . '/zones/forward?start={PageNumber}');

        return $presenter->present();
    }

    public function getZoneSortOrder(string $name, array $allowedValues): array
    {
        $zone_sort_by = 'name';
        $zone_sort_direction = 'ASC';

        if (isset($_GET[$name]) && preg_match("/^[a-z_]+$/", $_GET[$name])) {
            $zone_sort_by = htmlspecialchars($_GET[$name]);
            $_SESSION['list_zone_sort_by'] = htmlspecialchars($_GET[$name]);
        } elseif (isset($_POST[$name]) && preg_match("/^[a-z_]+$/", $_POST[$name])) {
            $zone_sort_by = htmlspecialchars($_POST[$name]);
            $_SESSION['list_zone_sort_by'] = htmlspecialchars($_POST[$name]);
        } elseif (isset($_SESSION['list_zone_sort_by'])) {
            $zone_sort_by = $_SESSION['list_zone_sort_by'];
        }

        if (!in_array($zone_sort_by, $allowedValues)) {
            $zone_sort_by = 'name';
        }

        if (isset($_GET[$name . '_direction']) && in_array(strtoupper($_GET[$name . '_direction']), ['ASC', 'DESC'])) {
            $zone_sort_direction = strtoupper($_GET[$name . '_direction']);
            $_SESSION['list_zone_sort_by_direction'] = strtoupper($_GET[$name . '_direction']);
        } elseif (isset($_POST[$name . '_direction']) && in_array(strtoupper($_POST[$name . '_direction']), ['ASC', 'DESC'])) {
            $zone_sort_direction = strtoupper($_POST[$name . '_direction']);
            $_SESSION['list_zone_sort_by_direction'] = strtoupper($_POST[$name . '_direction']);
        } elseif (isset($_SESSION['list_zone_sort_by_direction'])) {
            $zone_sort_direction = $_SESSION['list_zone_sort_by_direction'];
        }

        return [$zone_sort_by, $zone_sort_direction];
    }
}
