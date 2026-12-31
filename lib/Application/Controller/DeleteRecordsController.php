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
 * Script that handles bulk record deletions from zones
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Domain\Service\PermissionService;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Service\Dns\RecordManager;
use Poweradmin\Domain\Service\ReverseRecordCreator;
use Poweradmin\Domain\Utility\IpHelper;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Poweradmin\Infrastructure\Logger\AuditLineValue;

class DeleteRecordsController extends BaseController
{
    private LegacyLogger $auditLogger;
    private RecordCommentService $recordCommentService;
    private ReverseRecordCreator $reverseRecordCreator;
    private UserContextService $userContextService;
    private IpAddressRetriever $ipAddressRetriever;
    private PermissionService $permissionService;
    private Request $request;

    public function __construct(array $request)
    {
        parent::__construct($request);

        $this->request = new Request();
        $this->auditLogger = new LegacyLogger($this->db);
        $this->ipAddressRetriever = new IpAddressRetriever($_SERVER);
        $backendProvider = $this->createDnsBackendProvider();
        $repositoryFactory = $this->getRepositoryFactory($backendProvider);
        $recordCommentRepository = $repositoryFactory->createRecordCommentRepository();
        $this->recordCommentService = new RecordCommentService($recordCommentRepository);

        $domainRepository = $repositoryFactory->createDomainRepository();
        $dnsRecordManager = $this->createRecordManager();
        $this->reverseRecordCreator = new ReverseRecordCreator(
            $this->db,
            $this->getConfig(),
            $this->auditLogger,
            $domainRepository,
            $dnsRecordManager,
            $this->recordCommentService,
            $this->createDnsBackendProvider()
        );
        $this->userContextService = new UserContextService();
        $this->permissionService = $this->createPermissionService();
    }

    public function run(): void
    {
        if ($this->isPost()) {
            $this->validateCsrfToken();
        }

        $raw_ids = $this->request->getPostParam('record_id');
        if (!is_array($raw_ids) || empty($raw_ids)) {
            $this->setMessage('search', 'error', _('No records selected for deletion.'));
            $this->redirect('/search');
            return;
        }

        $record_ids = array_values(array_filter($raw_ids, fn($id) => is_int($id) || is_string($id)));

        if ($this->request->getPostParam('confirm') !== null) {
            $comment = (string)($this->request->getPostParam('change_comment') ?? '');
            if (trim($comment) === '' && RecordChangeLogger::changeCommentRequired()) {
                $this->setMessage('delete_records', 'error', _('Describe why you are making this change.'));
            } else {
                $this->deleteRecords($record_ids);
            }
        }

        $this->showRecords($record_ids);
    }

    /**
     * @param array<int|string> $record_ids
     */
    public function deleteRecords(array $record_ids): void
    {
        $recordRepository = $this->createRecordRepository();
        $recordManager = $this->createRecordManager();
        $domainRepository = $this->createDomainRepository();
        $deleted_count = 0;
        $affected_zones = [];

        // One submission, one changeset, so a multi-record delete reads as a single
        // action in the change log rather than N unrelated deletions. The selection can
        // span zones, so the changeset carries no zone of its own.
        RecordChangeLogger::beginChangeset(null, (string)($this->request->getPostParam('change_comment') ?? ''));

        try {
            // Resolved up front: a row missing before the batch gets the refusal a foreign record
            // gets, so the messages never tell which ids exist; one removed by this batch is skipped
            $selection = [];
            foreach ($record_ids as $record_id) {
                if (array_key_exists((string)$record_id, $selection)) {
                    continue;
                }
                $record_info = $recordRepository->getRecordFromId($record_id);
                $zid = $record_info === null ? 0 : $recordRepository->getZoneIdFromRecordId($record_id);
                if ($record_info === null || $zid <= 0) {
                    $selection[(string)$record_id] = null;
                    $this->addSystemMessage('error', _("You do not have the permission to delete this record."));
                    continue;
                }
                $selection[(string)$record_id] = [$record_id, $record_info, $zid];
            }

            foreach (array_filter($selection) as [$record_id, $record_info, $zid]) {
                // An earlier row's PTR companion may have taken this one already
                if ($recordRepository->getRecordFromId($record_id) === null) {
                    continue;
                }

                $domain_id = $recordRepository->recidToDomid($record_id);

                // Check if this is an A or AAAA record that might have a corresponding PTR record
                $hasPtrRecord = false;
                if (
                    ($record_info['type'] === RecordType::A || $record_info['type'] === RecordType::AAAA) &&
                    $this->config->get('interface', 'add_reverse_record', false)
                ) {
                    $hasPtrRecord = true;
                }

                if ($recordManager->deleteRecord($record_id)) {
                    $deleted_count++;
                    $affected_zones[$zid] = true;

                    if (isset($record_info['prio'])) {
                        $this->auditLogger->logInfo(sprintf(
                            'client_ip:%s user:%s operation:delete_record record_type:%s record:%s content:%s ttl:%s priority:%s',
                            $this->ipAddressRetriever->getClientIp(),
                            $this->userContextService->getLoggedInUsername(),
                            AuditLineValue::of($record_info['type']),
                            AuditLineValue::of($record_info['name']),
                            AuditLineValue::of($record_info['content']),
                            $record_info['ttl'],
                            $record_info['prio']
                        ), $zid);
                    } else {
                        $this->auditLogger->logInfo(sprintf(
                            'client_ip:%s user:%s operation:delete_record record_type:%s record:%s content:%s ttl:%s',
                            $this->ipAddressRetriever->getClientIp(),
                            $this->userContextService->getLoggedInUsername(),
                            AuditLineValue::of($record_info['type']),
                            AuditLineValue::of($record_info['name']),
                            AuditLineValue::of($record_info['content']),
                            $record_info['ttl']
                        ), $zid);
                    }

                    RecordManager::deleteRecordZoneTempl($this->db, $record_id);

                    // Delete corresponding PTR record if this was an A or AAAA record and deletion is requested
                    $delete_ptr = $this->request->getPostParam('delete_ptr') === '1';
                    if ($hasPtrRecord && $delete_ptr) {
                        $this->reverseRecordCreator->deleteReverseRecord(
                            $record_info['type'],
                            $record_info['content'],
                            $record_info['name']
                        );
                    }

                    // Delete comment for this specific record (per-record comment by record_id)
                    $this->recordCommentService->deleteCommentByRecordId($record_id);

                    // For backward compatibility, also clean up RRset-based comments if no similar records remain
                    if (!$recordRepository->hasSimilarRecords($domain_id, $record_info['name'], $record_info['type'], $record_id)) {
                        $this->recordCommentService->deleteLegacyComment($domain_id, $record_info['name'], $record_info['type']);
                    }
                }
            }
        } finally {
            RecordChangeLogger::endChangeset();
        }

        // Update SOA serials and rectify zones
        $soaRecordManager = $this->createSOARecordManager();
        foreach (array_keys($affected_zones) as $zone_id) {
            $soaRecordManager->updateSOASerial($zone_id);

            $this->rectifyZoneAfterWrite((string)$domainRepository->getDomainNameById($zone_id));
        }

        $zone_id = $this->returnZoneId();
        $redirectPage = $zone_id === null ? 'search' : 'edit';
        $messageKey = $redirectPage;
        $redirectParams = $zone_id === null ? [] : ['id' => $zone_id];

        if ($deleted_count > 0) {
            if ($deleted_count == 1) {
                $this->setMessage($messageKey, 'success', _('The record has been deleted successfully. Any corresponding PTR records were also removed.'));
            } else {
                $this->setMessage($messageKey, 'success', sprintf(_('%d records have been deleted successfully. Any corresponding PTR records were also removed.'), $deleted_count));
            }
        } else {
            $this->setMessage($messageKey, 'error', _('No records could be deleted. Please check permissions.'));
        }

        $route = $this->buildModernRoute($redirectPage, $redirectParams);
        $this->redirect($route);
    }

    /**
     * The zone the form was posted from, or null for the search page. Viewing is
     * checked before existence, so the redirect never tells whether a foreign id exists.
     */
    private function returnZoneId(): ?int
    {
        $post_zone_id = $this->request->getPostParam('zone_id');
        $userId = $this->userContextService->getLoggedInUserId();
        if (!is_numeric($post_zone_id) || $userId === null) {
            return null;
        }

        $zone_id = (int)$post_zone_id;
        $perm_view = $this->permissionService->getViewPermissionLevel($userId);
        if ($perm_view !== 'all' && !($perm_view === 'own' && $this->isZoneOwner($zone_id))) {
            return null;
        }

        return $this->createDomainRepository()->getZoneInfoFromId($zone_id) !== [] ? $zone_id : null;
    }

    /**
     * @param array<int|string> $record_ids
     */
    public function showRecords(array $record_ids): void
    {
        $recordRepository = $this->createRecordRepository();
        $domainRepository = $this->createDomainRepository();
        $records = [];

        foreach ($record_ids as $record_id) {
            $record_info = $recordRepository->getRecordFromId($record_id);
            if ($record_info) {
                $zid = $recordRepository->getZoneIdFromRecordId($record_id);
                $domain_id = $recordRepository->recidToDomid($record_id);

                // The lookup flashes a refusal for a user with no view permission, which would
                // tell an existing record from a missing one, so such a user skips it
                $zone_info = Permission::getViewPermission($this->db) !== 'none' ? $domainRepository->getZoneInfoFromId($zid) : [];

                $userId = $this->userContextService->getLoggedInUserId();
                $perm_edit = $this->permissionService->getEditPermissionLevelForZone($this->db, $userId, $domain_id);

                if (ZoneType::isReadOnly($zone_info['type'] ?? '') || $perm_edit === 'none') {
                    continue;
                }

                $record_info['zone_name'] = $domainRepository->getDomainNameById($domain_id);

                // Shorten IPv6 addresses in AAAA record content for display
                if ($record_info['type'] === 'AAAA' && isset($record_info['content'])) {
                    $record_info['content'] = IpHelper::shortenIPv6Address($record_info['content']);
                }

                // Shorten IPv6 reverse zone names (PTR records) for display
                if (isset($record_info['name']) && str_ends_with($record_info['name'], '.ip6.arpa')) {
                    $shortened = IpHelper::shortenIPv6ReverseZone($record_info['name']);
                    if ($shortened !== null) {
                        $record_info['display_name'] = $shortened;
                    }
                }

                $records[] = $record_info;
            }
        }

        if (empty($records)) {
            $zone_id = $this->returnZoneId();
            $redirectPage = $zone_id === null ? 'search' : 'edit';
            $messageKey = $redirectPage;
            $redirectParams = $zone_id === null ? [] : ['id' => $zone_id];

            $this->setMessage($messageKey, 'error', _('No valid records selected for deletion or you lack permission to delete them.'));
            $route = $this->buildModernRoute($redirectPage, $redirectParams);
            $this->redirect($route);
            return;
        }

        foreach ($records as &$record) {
            $record['display_name'] ??= $record['name'] ?? '';
        }
        unset($record);

        $has_ip_records = (bool)array_filter($records, fn($r) => in_array($r['type'] ?? '', ['A', 'AAAA'], true));

        $this->setPageTitle(_('Delete records'));
        $this->render('delete_records.html', [
            'records' => $records,
            'total_records' => count($records),
            'has_ip_records' => $has_ip_records,
            'zone_id' => $this->request->getPostParam('zone_id'),
            'change_comment' => (string)($this->request->getPostParam('change_comment') ?? ''),
            'require_change_comment' => RecordChangeLogger::changeCommentRequired(),
        ]);
    }

    private function buildModernRoute(string $page, array $params = []): string
    {
        switch ($page) {
            case 'search':
                return '/search';
            case 'edit':
                return '/zones/' . ($params['id'] ?? '') . '/edit';
            default:
                return '/';
        }
    }
}
