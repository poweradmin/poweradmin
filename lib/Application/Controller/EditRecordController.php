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
 * Script that handles requests to edit zone records
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Application\Service\RecordCommentSyncService;
use Poweradmin\Domain\Service\PermissionService;
use Poweradmin\Domain\Service\ReverseRecordCreator;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\RecordIdHelper;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Service\ZoneAccessPolicy;
use Poweradmin\Domain\Service\DnsIdnService;
use Poweradmin\Domain\Service\Dns\SOARecordManager;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Service\RecordTypeService;
use Poweradmin\Domain\Service\Validator;
use Poweradmin\Domain\ValueObject\RecordIdentifier;
use Poweradmin\Infrastructure\Logger\AuditLineValue;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;

class EditRecordController extends BaseController
{

    private LegacyLogger $auditLogger;
    private RecordCommentService $recordCommentService;
    private RecordCommentSyncService $commentSyncService;
    private RecordTypeService $recordTypeService;
    private UserContextService $userContextService;
    private IpAddressRetriever $ipAddressRetriever;
    private RecordRepositoryInterface $recordRepository;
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
        $this->recordRepository = $repositoryFactory->createRecordRepository();
        $this->commentSyncService = new RecordCommentSyncService(
            $this->recordCommentService,
            $this->recordRepository,
            $backendProvider,
            $this->createPermissionService(),
            $this->db
        );
        $this->recordTypeService = new RecordTypeService($this->getConfig());
        $this->userContextService = new UserContextService();
        $this->permissionService = $this->createPermissionService();
    }

    public function run(): void
    {
        $recordRepository = $this->createRecordRepository();
        $domainRepository = $this->createDomainRepository();
        // Validate record ID parameter
        $record_id = $this->getSafeRequestValue('id');
        if (!$record_id || (!Validator::isNumber($record_id) && !RecordIdentifier::isEncoded($record_id))) {
            $this->showError(_('Invalid record ID.'));
            return;
        }
        if (Validator::isNumber($record_id)) {
            $record_id = (int)$record_id;
        }

        // Get zone ID from record first
        $zid = $recordRepository->getZoneIdFromRecordId($record_id);
        if ($zid == null) {
            // Only a user who may view every zone learns that the id matches no record
            $this->showError($this->hasPermission('zone_content_view_others')
                ? _('Invalid record ID.')
                : _("You do not have permission to view this record."));
            return;
        }

        // Early permission check - validate access before further operations
        $userId = $this->userContextService->getLoggedInUserId();
        $user_is_zone_owner = $this->isZoneOwner($zid);

        // Check view permission first (zone-aware for group support)
        $canView = $this->permissionService->canPerformZoneAction($this->db, $userId, $zid, 'zone_content_view_own');
        $canViewOthers = $this->hasPermission('zone_content_view_others');

        if (!$canViewOthers && !$canView) {
            $this->showError(_("You do not have permission to view this record."));
            return;
        }

        // Get zone type after permission validation
        $zone_type = $domainRepository->getDomainType($zid);

        // Secondary and Consumer zones replicate records from a primary - records are read-only
        if (ZoneType::isReadOnly($zone_type)) {
            $this->showError(_("You cannot edit records in a read-only zone."));
            return;
        }

        $perm_edit = $this->permissionService->getEditPermissionLevelForZone($this->db, $userId, $zid);
        if ($perm_edit === 'none') {
            $this->showError(_("You do not have permission to edit this record."));
            return;
        }

        $validationFailed = false;
        if ($this->isPost()) {
            $this->validateCsrfToken();
            $validationFailed = !$this->saveRecord($zid);
        }

        $this->showRecordEditForm($record_id, $zone_type, $zid, $perm_edit, $user_is_zone_owner, $validationFailed);
    }

    public function showRecordEditForm($record_id, string $zone_type, $zid, string $perm_edit, $user_is_zone_owner, bool $validationFailed = false): void
    {
        $recordRepository = $this->createRecordRepository();
        $domainRepository = $this->createDomainRepository();
        $zone_name = $domainRepository->getDomainNameById($zid);

        $recordTypes = $this->recordTypeService->getAllTypes($this->getRecordTypeCapabilities());
        $record = $recordRepository->getRecordFromId($record_id);
        if ($record === null) {
            $this->showError(_('Record not found.'));
            return;
        }

        // Showing an older AFSDB row's subtype in the content lets an unchanged save repair it
        $record['content'] = RecordType::contentWithPreference((string)$record['type'], (string)$record['content'], (int)$record['prio']);

        $display_hostname_only = $this->createUserPreferenceService()->getDisplayHostnameOnly(
            $this->userContextService->getLoggedInUserId()
        );
        if ($display_hostname_only) {
            $record['record_name'] = DnsHelper::stripZoneSuffix($record['name'], $zone_name);
        }

        $idn_zone_name = DnsIdnService::toIdnAlias($zone_name);

        $iface_record_comments = $this->config->get('interface', 'show_record_comments', false);
        // Use record ID to find per-record comment, with fallback to RRset-based lookup for legacy comments
        $recordComment = $this->recordCommentService->findCommentByRecordId($record_id);
        if ($recordComment === null) {
            // Fallback to legacy RRset-based comment lookup
            $recordComment = $this->recordCommentService->findComment($zid, $record['name'], $record['type']);
        }

        $postedComment = null;
        $zone_is_read_only = ZoneType::isReadOnly($zone_type);
        $user_can_edit_zone = ZoneAccessPolicy::canEditZone($perm_edit, (bool)$user_is_zone_owner);

        $storedRecord = $record;
        $postedUpdatePtr = false;
        // A refused save shows what was typed, not the stored row; everything else stays stored
        if ($validationFailed && $user_can_edit_zone && !$zone_is_read_only) {
            $record = $this->withPostedInput($record, $recordTypes, (bool)$display_hostname_only);
            $postedUpdatePtr = $this->request->getPostParam('update_ptr') !== null;
            if ($iface_record_comments) {
                $postedComment = (string)$this->request->getPostParam('comment', '');
            }
        }

        $this->setPageTitle(_('Edit record'));
        $this->render('edit_record.html', [
            'record_id' => $record_id,
            'record' => $record,
            'recordTypes' => $recordTypes,
            'deprecated_types' => RecordType::DEPRECATED_TYPES,
            'zone_name' => $zone_name,
            'idn_zone_name' => $idn_zone_name,
            'zone_display_name' => DnsIdnService::toDisplay($zone_name),
            'zone_type' => $zone_type,
            'zid' => $zid,
            'perm_edit' => $perm_edit,
            'user_is_zone_owner' => $user_is_zone_owner,
            'zone_is_editable' => $user_can_edit_zone && !$zone_is_read_only,
            'api_escape_warning' => $this->apiEscapeWarningApplies(),
            // Only this record's RRset is rewritten by the save
            'api_escape_rrsets' => $this->apiEscapeRiskAtName((int)$zid, (string)$storedRecord['name'], (string)$storedRecord['type']) ? [$storedRecord['name'] . ' ' . $storedRecord['type']] : [],
            'update_ptr' => $postedUpdatePtr,
            'iface_record_comments' => $iface_record_comments,
            'comment' => $postedComment ?? ($recordComment ? $recordComment->getComment() : ''),
            'is_reverse_zone' => DnsHelper::isReverseZoneName($zone_name),
            'iface_add_reverse_record' => $this->config->get('interface', 'add_reverse_record', false),
            'display_hostname_only' => $display_hostname_only,
        ]);
    }

    /**
     * Overlays the posted name, content, TTL, priority, disabled flag and type onto the stored row.
     *
     * @param array<string, mixed> $record
     * @param array<int, string> $recordTypes
     * @return array<string, mixed>
     */
    private function withPostedInput(array $record, array $recordTypes, bool $hostnameOnly): array
    {
        $name = (string)$this->request->getPostParam('name', '');
        $record['name'] = $name;
        if ($hostnameOnly) {
            $record['record_name'] = $name;
        }
        $record['content'] = (string)$this->request->getPostParam('content', '');
        $record['ttl'] = (string)$this->request->getPostParam('ttl', '');
        $record['prio'] = (string)$this->request->getPostParam('prio', '');
        $record['disabled'] = $this->request->getPostParam('disabled') === 'on' ? 1 : 0;

        $type = strtoupper(trim((string)$this->request->getPostParam('type', '')));
        if (in_array($type, $recordTypes, true)) {
            $record['type'] = $type;
        }

        return $record;
    }

    public function saveRecord($zid): bool
    {
        $recordRepository = $this->createRecordRepository();
        $domainRepository = $this->createDomainRepository();
        $rid = $this->request->getPostParam('rid');
        $old_record_info = $recordRepository->getRecordFromId($rid);
        if ($old_record_info === null) {
            $this->setMessage('edit', 'error', _('Record not found.'));
            return false;
        }

        $postData = $this->request->getPostParams();
        if (isset($postData['type'])) {
            // The form re-posts the stored type, which an SQL tool may have written lowercase
            $postData['type'] = strtoupper(trim((string)$postData['type']));
        }

        // Convert IDN record name and content to punycode
        if (isset($postData['name'])) {
            $postData['name'] = DnsIdnService::toPunycode($postData['name']);
        }
        if (isset($postData['content']) && isset($postData['type'])) {
            $postData['content'] = DnsIdnService::convertContentToPunycode($postData['type'], $postData['content']);
        }

        // Let users type a serial placeholder like [SERIAL] in the SOA form;
        // non-placeholder content passes through unchanged and updateSOASerial()
        // below bumps the resolved value.
        if (
            ($postData['type'] ?? '') === RecordType::SOA
            && isset($postData['content'])
        ) {
            $postData['content'] = SOARecordManager::expandSerialPlaceholder(
                $postData['content'],
                $old_record_info['content'] ?? ''
            );
        }

        // Normalize record name to full FQDN (always, regardless of display setting)
        // This converts @ to zone apex and ensures proper zone suffix
        if (isset($postData['name'])) {
            $zone_name = $domainRepository->getDomainNameById($zid);
            if ($zone_name === null) {
                $this->setMessage('edit', 'error', _('Zone not found.'));
                return false;
            }
            $postData['name'] = DnsHelper::restoreZoneSuffix($postData['name'], $zone_name);
        }
        if (isset($postData['disabled']) && $postData['disabled'] == "on") {
            $postData['disabled'] = 1;
        } else {
            $postData['disabled'] = 0;
        }

        $showRecordComments = $this->config->get('interface', 'show_record_comments', false);
        // Looked up before the write: API mode drops an emptied RRset together with its comment.
        // A record with its own linked comment keeps it, so there is nothing to carry over.
        $carriedComment = null;
        if (!$showRecordComments && $this->recordCommentService->findCommentByRecordId(RecordIdHelper::normalizeId($rid)) === null) {
            $carriedComment = $this->recordCommentService->findComment($zid, $old_record_info['name'], $old_record_info['type'])?->getComment();
        }

        $ret_val = $this->createRecordManager()->editRecord($postData, $showRecordComments ? [
            'content' => (string)$this->request->getPostParam('comment', ''),
            'account' => $this->userContextService->getLoggedInUsername() ?? '',
        ] : null);
        if (!$ret_val) {
            return false;
        }

        $this->createSOARecordManager()->updateSOASerial($zid);

        $this->syncReverseRecord($zid, $old_record_info, $postData);

        $new_record_info = $recordRepository->getRecordFromId($rid);
        if ($new_record_info === null) {
            // In API mode the record ID changes when name/type/content/prio change,
            // so the old ID won't match. Use POST data for audit logging instead.
            $new_record_info = [
                'type' => $postData['type'],
                'name' => $postData['name'],
                'content' => $postData['content'],
                'ttl' => $postData['ttl'],
                'prio' => $postData['prio'] ?? 0,
            ];
        }

        $this->auditLogger->logInfo(
            sprintf(
                'client_ip:%s user:%s operation:edit_record'
                . ' record_type:%s record:%s content:%s ttl:%s priority:%s'
                . ' old_record_type:%s old_record:%s old_content:%s old_ttl:%s old_priority:%s',
                $this->ipAddressRetriever->getClientIp(),
                $this->userContextService->getLoggedInUsername(),
                AuditLineValue::of($new_record_info['type']),
                AuditLineValue::of($new_record_info['name']),
                AuditLineValue::of($new_record_info['content']),
                $new_record_info['ttl'],
                $new_record_info['prio'],
                AuditLineValue::of($old_record_info['type']),
                AuditLineValue::of($old_record_info['name']),
                AuditLineValue::of($old_record_info['content']),
                $old_record_info['ttl'],
                $old_record_info['prio']
            ),
            $zid
        );

        $nameOrTypeChanged = ($old_record_info['name'] !== $new_record_info['name'] ||
                              $old_record_info['type'] !== $new_record_info['type']);

        if ($showRecordComments) {
            // Comments visible - use per-record comment (linked by record ID via record_comment_links table)
            $commentValue = $this->request->getPostParam('comment', '');

            $this->recordCommentService->updateCommentForRecord(
                $zid,
                $new_record_info['name'],
                $new_record_info['type'],
                $commentValue,
                RecordIdHelper::normalizeId($rid),
                $this->userContextService->getLoggedInUsername()
            );

            if ($this->config->get('misc', 'record_comments_sync')) {
                $this->commentSyncService->updateRelatedRecordComments(
                    $domainRepository,
                    $new_record_info,
                    $commentValue,
                    $this->userContextService->getLoggedInUsername()
                );
            }
        } elseif ($nameOrTypeChanged && $carriedComment !== null && $carriedComment !== '') {
            $this->carryCommentOnRename((int)$zid, RecordIdHelper::normalizeId($rid), $old_record_info, $new_record_info, $carriedComment);
        }

        $zone_name = $domainRepository->getDomainNameById($zid);
        if ($zone_name !== null) {
            $this->rectifyZoneAfterWrite($zone_name);
        }

        $this->setMessage('edit', 'success', _('The record has been updated successfully.'));
        $this->redirect('/zones/' . $zid . '/edit');

        return true;
    }

    /**
     * Give a renamed record the comment of its old name, never replacing one already at the new name.
     * The old name keeps it while other records stay there, or when that cannot be told.
     */
    private function carryCommentOnRename(int $zoneId, int|string $recordId, array $old, array $new, string $comment): void
    {
        $provider = $this->createDnsBackendProvider();
        $account = $this->userContextService->getLoggedInUsername();
        // Records are saved lowercased, and the API comment write matches the name exactly
        $new['name'] = strtolower((string)$new['name']);

        if ($provider instanceof ApiDnsBackendProvider) {
            // The repository's find() cannot tell a failed read from no comment, so read the records
            $target = $provider->readRecordsByName($zoneId, $new['name'], $new['type']);
            if ($target === null) {
                return;
            }
            // The comment belongs to the whole RRset here, so a commented target is left alone
            if (array_filter(array_column($target, 'api_comment'), static fn(?string $text): bool => $text !== null && $text !== '') !== []) {
                return;
            }
            $siblings = $provider->readRecordsByName($zoneId, $old['name'], $old['type']);
            if ($siblings === []) {
                $this->recordCommentService->updateComment($zoneId, $old['name'], $old['type'], $new['name'], $new['type'], $comment, $account);
                return;
            }
        } else {
            $siblings = array_filter(
                $provider->getRecordsByName($zoneId, $old['name'], $old['type']),
                static fn(array $record): bool => (string)$record['id'] !== (string)$recordId
            );
        }

        $this->recordCommentService->updateCommentForRecord($zoneId, $new['name'], $new['type'], $comment, $recordId, $account);
        // Only the unlinked comment goes: a record renamed earlier still has its own under the old name
        if ($siblings === []) {
            $this->recordCommentService->deleteLegacyComment($zoneId, $old['name'], $old['type']);
        }
    }

    /**
     * Move the automatically created PTR record along when an A/AAAA record changes.
     * Without this the PTR keeps pointing at the old address and the new one has none.
     */
    private function syncReverseRecord(int $zid, array $oldRecord, array $postData): void
    {
        if ($this->request->getPostParam('update_ptr') === null) {
            return;
        }

        $oldType = strtoupper(trim((string)($oldRecord['type'] ?? '')));
        $newType = (string)($postData['type'] ?? '');
        if (!in_array($oldType, ['A', 'AAAA'], true) && !in_array($newType, ['A', 'AAAA'], true)) {
            return;
        }

        $reverseRecordCreator = new ReverseRecordCreator(
            $this->db,
            $this->getConfig(),
            $this->auditLogger,
            $this->createDomainRepository(),
            $this->createRecordManager(),
            $this->recordCommentService,
            $this->createDnsBackendProvider()
        );

        $result = $reverseRecordCreator->updateReverseRecord(
            $oldType,
            (string)($oldRecord['content'] ?? ''),
            (string)($oldRecord['name'] ?? ''),
            $newType,
            (string)($postData['content'] ?? ''),
            (string)($postData['name'] ?? ''),
            $zid,
            (int)($postData['ttl'] ?? 0),
            (int)($postData['prio'] ?? 0)
        );

        if (isset($result['success']) && !$result['success']) {
            $this->setMessage('edit', 'warning', _('The record was updated, but the PTR record could not be updated: ') . ($result['message'] ?? ''));
        }
    }
}
