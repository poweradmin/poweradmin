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
 * Script that displays list of event logs
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use PDO;
use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Presenter\PaginationPresenter;
use Poweradmin\Application\Service\PaginationService;
use Poweradmin\Application\Service\ResultPaginator;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Domain\Service\DnsIdnService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\DbZoneLogger;
use Poweradmin\Infrastructure\Service\HttpPaginationParameters;
use Poweradmin\Infrastructure\Utility\CsvFormulaEscaper;

class ListLogZonesController extends BaseController
{
    private DbZoneLogger $dbZoneLogger;
    private Request $httpRequest;

    public function __construct(array $request)
    {
        parent::__construct($request);

        $this->dbZoneLogger = new DbZoneLogger($this->db, $this->createDnsBackendProvider());
        $this->httpRequest = new Request();
    }

    public function run(): void
    {
        $isAdmin = UserManager::verifyPermission($this->db, 'user_is_ueberuser');
        $canViewOwn = UserManager::verifyPermission($this->db, 'zone_content_view_own');
        $canViewOthers = UserManager::verifyPermission($this->db, 'zone_content_view_others');

        if (!$isAdmin && !$canViewOwn && !$canViewOthers) {
            // Existing deny path: logs the access denial via AuditService and halts.
            $this->checkPermission('user_is_ueberuser', 'You do not have the permission to see any logs');
            return;
        }

        // Set the current page for navigation highlighting
        $this->setCurrentPage('list_log_zones');
        $this->setPageTitle(_('Zone Logs'));

        // Owner-only filter applies when the user can see their own zones but not others'.
        // Users with view_others (delegated staff) see the full log set, like admins.
        $applyOwnerFilter = !$isAdmin && !$canViewOthers && $canViewOwn;
        $this->showListLogZones($applyOwnerFilter);
    }

    private function buildFilters(): array
    {
        $filters = [];
        $name = $this->httpRequest->getQueryParam('name');
        if (!empty($name)) {
            $filters['name'] = DnsIdnService::toPunycode($name);
        }
        $operation = $this->httpRequest->getQueryParam('operation');
        if (!empty($operation)) {
            $filters['operation'] = $operation;
        }
        $user = $this->httpRequest->getQueryParam('user');
        if (!empty($user)) {
            $filters['user'] = $user;
        }
        $dateFrom = $this->httpRequest->getQueryParam('date_from');
        if (!empty($dateFrom) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $filters['date_from'] = $dateFrom;
        }
        $dateTo = $this->httpRequest->getQueryParam('date_to');
        if (!empty($dateTo) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $filters['date_to'] = $dateTo;
        }
        return $filters;
    }

    private function showListLogZones(bool $applyOwnerFilter): void
    {
        $selected_page = 1;
        $start = $this->httpRequest->getQueryParam('start');
        if ($start !== null) {
            is_numeric($start) ? $selected_page = (int)$start : die(_('Invalid page number.'));
            if ($selected_page < 1) {
                die(_('Page number must be at least 1.'));
            }
        }

        $configManager = ConfigurationManager::getInstance();
        $logs_per_page = $configManager->get('interface', 'rows_per_page', 50);

        $filters = $this->buildFilters();
        $ownedZoneIds = $applyOwnerFilter ? $this->resolveOwnedZoneIds() : null;

        // Exact zone scope from the per-zone "Logs" button on edit.html.
        // Intersect with the ownership filter so non-admins cannot peek at zones
        // they don't own by guessing IDs.
        $zoneIdParam = $this->httpRequest->getQueryParam('zone_id');
        $requestedZoneId = (is_numeric($zoneIdParam) && (int) $zoneIdParam > 0) ? (int) $zoneIdParam : null;
        if ($requestedZoneId !== null) {
            if ($ownedZoneIds !== null) {
                $ownedZoneIds = in_array($requestedZoneId, $ownedZoneIds, true) ? [$requestedZoneId] : [];
            } else {
                $ownedZoneIds = [$requestedZoneId];
            }
            // DbZoneLogger ignores unknown filter keys; including zone_id here only
            // affects pagination URL generation in createAndPresentPagination().
            $filters['zone_id'] = (string) $requestedZoneId;
        }

        // Only resolve the zone name/breadcrumb when the requested zone survived the
        // ownership intersection, so owner-scoped users cannot enumerate other zones' names.
        $zone_filter_name = null;
        $is_reverse_zone = false;
        if ($requestedZoneId !== null && in_array($requestedZoneId, $ownedZoneIds, true)) {
            $domainName = $this->createZoneRepository()->getDomainNameById($requestedZoneId);
            $zone_filter_name = $domainName !== null ? DnsIdnService::toUtf8($domainName) : null;
            $is_reverse_zone = $domainName !== null && DnsHelper::isReverseZone($domainName);
        }

        // Handle export
        $exportFormat = $this->httpRequest->getQueryParam('export');
        if (!empty($exportFormat) && in_array($exportFormat, ['csv', 'json'])) {
            $this->exportLogs($filters, $exportFormat, $ownedZoneIds, $applyOwnerFilter);
            return;
        }

        $number_of_logs = $this->dbZoneLogger->countFilteredLogs($filters, $ownedZoneIds);
        $number_of_pages = ceil($number_of_logs / $logs_per_page);
        if ($number_of_logs != 0 && $selected_page > $number_of_pages) {
            die(_('Page number exceeds available pages.'));
        }
        $offset = ResultPaginator::offset($selected_page, $logs_per_page);
        $logs = $this->dbZoneLogger->getFilteredLogs($filters, $logs_per_page, $offset, $ownedZoneIds);
        if ($applyOwnerFilter) {
            $logs = $this->withoutClientIp($logs);
        }

        $this->render('list_log_zones.html', [
            'number_of_logs' => $number_of_logs,
            'name' => htmlspecialchars($this->httpRequest->getQueryParam('name', '')),
            'operation' => htmlspecialchars($this->httpRequest->getQueryParam('operation', '')),
            'user_filter' => htmlspecialchars($this->httpRequest->getQueryParam('user', '')),
            'date_from' => htmlspecialchars($this->httpRequest->getQueryParam('date_from', '')),
            'date_to' => htmlspecialchars($this->httpRequest->getQueryParam('date_to', '')),
            'zone_id_filter' => $requestedZoneId,
            'zone_name' => $zone_filter_name,
            'is_reverse_zone' => $is_reverse_zone,
            'operations' => $this->dbZoneLogger->getDistinctOperations(),
            'users' => $applyOwnerFilter
                ? $this->dbZoneLogger->getDistinctUsersForZones($ownedZoneIds)
                : $this->dbZoneLogger->getDistinctUsers(),
            'data' => $logs,
            'selected_page' => $selected_page,
            'logs_per_page' => $logs_per_page,
            'pagination' => $this->createAndPresentPagination($number_of_logs, $logs_per_page, $filters),
            'iface_edit_show_id' => $configManager->get('interface', 'show_record_id', false),
            'is_owner_view' => $applyOwnerFilter,
        ]);
    }

    /**
     * IDs that match log_zones.zone_id for zones the current non-admin user owns.
     *
     * The logger keys log rows by COALESCE(zones.domain_id, zones.id), so API-mode
     * zones with a NULL zones.domain_id must be matched on zones.id. zones_groups
     * already stores the same COALESCE value, so it needs no additional translation.
     *
     * @return int[]
     */
    private function resolveOwnedZoneIds(): array
    {
        $userId = $this->getCurrentUserId() ?? 0;
        if ($userId <= 0) {
            return [];
        }

        $stmt = $this->db->prepare(
            "SELECT DISTINCT COALESCE(z.domain_id, z.id) AS log_zone_id
             FROM zones z
             WHERE z.owner = :uid
             UNION
             SELECT DISTINCT zg.domain_id AS log_zone_id
             FROM zones_groups zg
             INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
             WHERE ugm.user_id = :uid2"
        );
        $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':uid2', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function createAndPresentPagination(int $totalItems, int $itemsPerPage, array $filters = []): string
    {
        $httpParameters = new HttpPaginationParameters();
        $currentPage = $httpParameters->getCurrentPage();

        $paginationService = new PaginationService();
        $pagination = $paginationService->createPagination($totalItems, $itemsPerPage, $currentPage);
        $baseUrlPrefix = $this->config->get('interface', 'base_url_prefix', '');

        $queryParams = '';
        foreach ($filters as $key => $value) {
            $queryParams .= '&' . urlencode($key) . '=' . urlencode($value);
        }

        $presenter = new PaginationPresenter($pagination, $baseUrlPrefix . '/zones/logs?start={PageNumber}' . $queryParams);

        return $presenter->present();
    }

    private function exportLogs(array $filters, string $format, ?array $zoneIds, bool $ownerView = false): void
    {
        $logs = $this->dbZoneLogger->getFilteredLogs($filters, 100000, 0, $zoneIds);
        $parsed = $this->parseLogEvents($logs, $ownerView);

        if ($format === 'json') {
            header('Content-Type: application/json');
            header('Content-Disposition: attachment; filename="zone-logs-' . date('Y-m-d') . '.json"');
            echo json_encode($parsed, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        } else {
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="zone-logs-' . date('Y-m-d') . '.csv"');
            $output = fopen('php://output', 'w');
            if (!empty($parsed)) {
                $keySet = [];
                foreach ($parsed as $row) {
                    $keySet += array_fill_keys(array_keys($row), true);
                }
                $allKeys = array_keys($keySet);
                fputcsv($output, CsvFormulaEscaper::escapeRow($allKeys), ',', '"', '');
                foreach ($parsed as $row) {
                    $csvRow = [];
                    foreach ($allKeys as $key) {
                        $csvRow[] = $row[$key] ?? '';
                    }
                    fputcsv($output, CsvFormulaEscaper::escapeRow($csvRow), ',', '"', '');
                }
            }
            fclose($output);
        }
        exit;
    }

    /**
     * Owners see who changed their zone but not the address the change came from.
     */
    private function withoutClientIp(array $logs): array
    {
        foreach ($logs as $key => $log) {
            $logs[$key]['event'] = trim((string)preg_replace('/(?:^|\s)client_ip:\S*/', '', (string)$log['event']));
        }

        return $logs;
    }

    private function parseLogEvents(array $logs, bool $ownerView = false): array
    {
        if ($ownerView) {
            $logs = $this->withoutClientIp($logs);
        }

        $result = [];
        foreach ($logs as $log) {
            $row = [
                'timestamp' => $log['created_at'],
            ];
            $parts = explode(' ', $log['event']);
            foreach ($parts as $part) {
                $kv = explode(':', $part, 2);
                if (count($kv) === 2) {
                    $row[$kv[0]] = $kv[1];
                }
            }
            $result[] = $row;
        }
        return $result;
    }
}
