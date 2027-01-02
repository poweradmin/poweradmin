<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2027 Poweradmin Development Team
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

namespace Poweradmin\Application\Controller\Record;

use Poweradmin\Application\Controller\BaseController;
use Poweradmin\Application\Presenter\EditZonePresenter;
use Poweradmin\Application\Presenter\RecordFormFieldPresenter;
use Poweradmin\Application\Presenter\SoaFieldsPresenter;
use Poweradmin\Application\Service\Zone\ChangeRequestMessages;
use Poweradmin\Application\Service\Record\RecordCommentService;
use Poweradmin\Application\Service\Record\RecordEditRequest;
use Poweradmin\Application\Service\Web\SearchCriteria;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\DomainUtility;
use Poweradmin\Domain\Utility\RecordIdHelper;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Service\Zone\ChangeApprovalPolicy;
use Poweradmin\Domain\Service\Auth\ZoneAccessPolicy;
use Poweradmin\Domain\Service\Zone\ZoneChangeRequestResult;
use Poweradmin\Domain\Service\Zone\ZoneEditRow;
use Poweradmin\Domain\Service\Zone\ZoneEditSubmission;
use Poweradmin\Domain\Utility\DnsIdnService;
use Poweradmin\Domain\Service\Dns\DefaultSoaBuilder;
use Poweradmin\Domain\Service\Dns\SOARecordManager;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Service\Dns\RecordTypeService;
use Poweradmin\Domain\Service\Validator;
use Poweradmin\Domain\ValueObject\RecordIdentifier;

/**
 * Handles the edit-record form: validates the change, saves it and syncs the matching PTR record when ticked.
 */
class EditRecordController extends BaseController
{
    private ?RecordCommentService $recordCommentService = null;
    private ?RecordTypeService $recordTypeService = null;
    private ?PermissionService $permissionService = null;

    /** @var array<string, string> The search to return to after a save, when the record was opened from its results */
    private array $searchReturn = [];
    /** @var array<string, string> The zone record list view (page, sort, filters) to return to when no search applies */
    private array $listReturn = [];
    /** The input a refused save names, as the add forms mark it */
    private string $fieldError = RecordFormFieldPresenter::FIELD_NONE;

    private function recordCommentService(): RecordCommentService
    {
        if ($this->recordCommentService === null) {
            $repositoryFactory = $this->services()->repositoryFactory($this->services()->dnsBackendProvider());
            $this->recordCommentService = new RecordCommentService(
                $repositoryFactory->createRecordCommentRepository(),
                $repositoryFactory->createRecordLinkedCommentRepository()
            );
        }

        return $this->recordCommentService;
    }

    private function recordTypeService(): RecordTypeService
    {
        return $this->recordTypeService ??= new RecordTypeService($this->getConfig());
    }

    private function permissionService(): PermissionService
    {
        return $this->permissionService ??= $this->services()->permissionService();
    }

    public function run(): void
    {
        $recordRepository = $this->services()->recordRepository();
        $domainRepository = $this->services()->domainRepository();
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
        if ($zid === 0) {
            // Only a user who may view every zone learns that the id matches no record
            $this->showError($this->hasPermission(Permission::PERM_ZONE_CONTENT_VIEW_OTHERS)
                ? _('Invalid record ID.')
                : _('You do not have permission to view this record.'));
            return;
        }

        // Early permission check - validate access before further operations
        $userId = $this->getUserContextService()->getLoggedInUserId();
        $user_is_zone_owner = $this->isZoneOwner($zid);

        // Check view permission first (zone-aware for group support)
        $canView = $this->permissionService()->canPerformZoneAction($userId, $zid, Permission::PERM_ZONE_CONTENT_VIEW_OWN);
        $canViewOthers = $this->hasPermission(Permission::PERM_ZONE_CONTENT_VIEW_OTHERS);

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

        $perm_edit = $this->permissionService()->getEditPermissionLevelForZone($userId, $zid);
        $edit_mode = $this->changeApprovalModeForZone($zid);
        // A requester gets the editor's form; the save files a request instead
        if ($edit_mode === ChangeApprovalPolicy::MODE_REQUEST && !ZoneAccessPolicy::canEditZone($perm_edit, $user_is_zone_owner)) {
            $perm_edit = $this->permissionService()->getChangeRequestPermissionLevelForZone($userId, $zid);
        }
        if ($perm_edit === 'none') {
            $this->showError(_("You do not have permission to edit this record."));
            return;
        }

        $this->searchReturn = SearchCriteria::returnArgs($this->isPost()
            ? $this->httpRequest->getPostParam('search_return')
            : $this->httpRequest->getQueryParam('search_return'));
        $this->listReturn = $this->searchReturn !== [] ? [] : EditZonePresenter::returnArgs($this->isPost()
            ? $this->httpRequest->getPostParam('list_return')
            : $this->httpRequest->getQueryParam('list_return'));

        $validationFailed = false;
        if ($this->isPost()) {
            // Permissions, the audit row and the serial bump are all keyed to the zone
            // of the record in the URL, so the posted row must be that same record.
            $postedId = RecordIdHelper::normalizeId((string)$this->httpRequest->getPostParam('rid', ''));
            if ($postedId !== RecordIdHelper::normalizeId(is_int($record_id) ? $record_id : (string)$record_id)) {
                $this->showError(_('Invalid record ID.'));
                return;
            }

            $validationFailed = $edit_mode === ChangeApprovalPolicy::MODE_REQUEST
                ? !$this->requestRecordEdit($zid)
                : !$this->saveRecord($zid);
        }

        $this->showRecordEditForm($record_id, $zone_type, $zid, $perm_edit, $user_is_zone_owner, $validationFailed, $edit_mode);
    }

    public function showRecordEditForm($record_id, string $zone_type, $zid, string $perm_edit, $user_is_zone_owner, bool $validationFailed = false, string $edit_mode = ChangeApprovalPolicy::MODE_DIRECT): void
    {
        $recordRepository = $this->services()->recordRepository();
        $domainRepository = $this->services()->domainRepository();
        $zone_name = $domainRepository->getDomainNameById($zid);
        if ($zone_name === null) {
            $this->showError(_('Zone not found.'));
            return;
        }

        // A configured list for this kind of zone is all a save accepts, so offer only that
        $isReverseZone = DnsHelper::isReverseZoneName($zone_name);
        $isDnsSecEnabled = (bool)$this->config->get('dnssec', 'enabled', false);
        if ($this->config->get('dns', $isReverseZone ? 'reverse_record_types' : 'domain_record_types')) {
            $recordTypes = $isReverseZone
                ? $this->recordTypeService()->getReverseZoneTypes($isDnsSecEnabled, $this->getRecordTypeCapabilities())
                : $this->recordTypeService()->getDomainZoneTypes($isDnsSecEnabled, $this->getRecordTypeCapabilities());
        } else {
            $recordTypes = $this->recordTypeService()->getAllTypes($this->getRecordTypeCapabilities());
        }
        $record = $recordRepository->getRecordFromId($record_id);
        if ($record === null) {
            $this->showError(_('Record not found.'));
            return;
        }

        // Showing an older NID, AFSDB or KX row's number in the content lets an unchanged save repair it
        $record['content'] = RecordType::contentWithPreference((string)$record['type'], (string)$record['content'], (int)$record['prio']);

        $display_hostname_only = $this->services()->userPreferenceService()->getDisplayHostnameOnly(
            $this->getUserContextService()->getLoggedInUserId()
        );
        if ($display_hostname_only) {
            $record['record_name'] = DnsHelper::stripZoneSuffix($record['name'], $zone_name);
        }

        $idn_zone_name = DnsIdnService::toIdnAlias($zone_name);

        $iface_record_comments = $this->config->get('interface', 'show_record_comments', false);
        // Use record ID to find per-record comment, with fallback to RRset-based lookup for legacy comments
        $recordComment = $this->recordCommentService()->findCommentByRecordId($record_id);
        if ($recordComment === null) {
            // Fallback to legacy RRset-based comment lookup
            $recordComment = $this->recordCommentService()->findComment($zid, $record['name'], $record['type']);
        }

        $postedComment = null;
        $zone_is_read_only = ZoneType::isReadOnly($zone_type);
        $user_can_edit_zone = ZoneAccessPolicy::canEditZone($perm_edit, (bool)$user_is_zone_owner);

        $storedRecord = $record;
        $postedRequestComment = '';
        $postedUpdatePtr = false;
        // A refused save shows what was typed, not the stored row; everything else stays stored
        if ($validationFailed && $user_can_edit_zone && !$zone_is_read_only) {
            $record = $this->withPostedInput($record, $recordTypes, (bool)$display_hostname_only);
            $postedRequestComment = (string)$this->httpRequest->getPostParam('request_comment', '');
            $postedUpdatePtr = $this->httpRequest->getPostParam('update_ptr') !== null;
            if ($iface_record_comments) {
                $postedComment = (string)$this->httpRequest->getPostParam('comment', '');
            }
        }

        $renderedSerial = null;
        if (strtoupper((string)$storedRecord['type']) === RecordType::SOA) {
            // A refused save shows the typed content again, so its serial still is the one first shown
            $renderedSerial = $validationFailed ? $this->postedSerial() : SOARecordManager::getSOASerial((string)$storedRecord['content']);
        }

        $soaFields = SoaFieldsPresenter::forRecord($record);

        $this->setPageTitle(_('Edit record'));

        $this->render('edit_record.html', [
            'record_id' => $record_id,
            'record' => $record,
            'soa_fields' => $soaFields,
            'soa_durations' => SoaFieldsPresenter::durations($soaFields),
            'soa_defaults' => (new DefaultSoaBuilder($this->config))->timers(),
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
            'edit_mode' => $edit_mode,
            'request_comment' => $postedRequestComment,
            'rendered_serial' => $renderedSerial,
            'update_ptr' => $postedUpdatePtr,
            'require_change_comment' => (bool)$this->config->get('logging', 'require_change_comment', false),
            'iface_record_comments' => $iface_record_comments,
            'comment' => $postedComment ?? ($recordComment ? $recordComment->getComment() : ''),
            'is_reverse_zone' => DnsHelper::isReverseZoneName($zone_name),
            'record_address' => DomainUtility::convertPtrRecToIpAddr((string)$storedRecord['name']),
            'iface_add_reverse_record' => $this->config->get('interface', 'add_reverse_record', false),
            'display_hostname_only' => $display_hostname_only,
            'api_escape_warning' => $this->apiEscapeWarningApplies(),
            // Only this record's RRset is rewritten by the save
            'api_escape_rrsets' => $this->apiEscapeRiskAtName((int)$zid, (string)$storedRecord['name'], (string)$storedRecord['type']) ? [$storedRecord['name'] . ' ' . $storedRecord['type']] : [],
            'search_return' => $this->searchReturn,
            'list_return' => $this->listReturn,
            'field_error' => $this->fieldError,
        ]);
    }

    /**
     * Overlays the posted name, content, TTL, priority and type onto the stored row.
     *
     * @param array<string, mixed> $record
     * @param array<int, string> $recordTypes
     * @return array<string, mixed>
     */
    private function withPostedInput(array $record, array $recordTypes, bool $hostnameOnly): array
    {
        $name = (string)$this->httpRequest->getPostParam('name', '');
        $record['name'] = $name;
        if ($hostnameOnly) {
            $record['record_name'] = $name;
        }
        $record['content'] = (string)$this->httpRequest->getPostParam('content', '');
        $record['ttl'] = (string)$this->httpRequest->getPostParam('ttl', '');
        $record['prio'] = (string)$this->httpRequest->getPostParam('prio', '');
        $record['disabled'] = $this->httpRequest->getPostParam('disabled') === 'on' ? 1 : 0;

        $type = strtoupper(trim((string)$this->httpRequest->getPostParam('type', '')));
        if (in_array($type, $recordTypes, true)) {
            $record['type'] = $type;
        }

        return $record;
    }

    /**
     * The page a save returns to: the search results the record was opened
     * from, or the zone list view it was opened from, rebuilt from whitelisted arguments.
     */
    private function returnAfterSave(int $zid): void
    {
        if ($this->searchReturn !== []) {
            $this->redirect('/search', $this->searchReturn);
            return;
        }

        $this->redirect('/zones/' . $zid . '/edit', $this->listReturn);
    }

    /**
     * The page messages of the save are flashed to, matching returnAfterSave().
     */
    private function returnPage(): string
    {
        return $this->searchReturn !== [] ? 'search' : 'edit';
    }

    /** The SOA serial the form was opened with, or null when it sent none. */
    private function postedSerial(): ?string
    {
        $serial = $this->httpRequest->getPostParam('serial');

        return is_string($serial) && preg_match('/^\d{1,10}$/D', $serial) === 1 ? $serial : null;
    }

    /**
     * Files the posted row as a change request instead of writing it. Returns
     * true when it was filed (the request then redirects to the zone or the search results).
     */
    private function requestRecordEdit(int $zid): bool
    {
        $zone_name = $this->services()->domainRepository()->getDomainNameById($zid);
        // The form this falls back to stops on the same missing zone with its own error page
        if ($zone_name === null) {
            return false;
        }

        $name = DomainUtility::resolveAddressAsRecordName((string)$this->httpRequest->getPostParam('name', ''), $zone_name);
        if ($name['error'] !== null) {
            $this->addSystemMessage('error', $name['error']);
            return false;
        }

        // One zone editor row, so the same diff and validation serve both forms
        $type = (string)$this->httpRequest->getPostParam('type', '');
        $row = new ZoneEditRow(
            (string)$this->httpRequest->getPostParam('rid', ''),
            DnsIdnService::toPunycode($name['name']),
            $type,
            DnsIdnService::convertContentToPunycode($type, (string)$this->httpRequest->getPostParam('content', '')),
            (int)$this->httpRequest->getPostParam('ttl', ''),
            (int)$this->httpRequest->getPostParam('prio', '0'),
            $this->httpRequest->getPostParam('disabled') === 'on',
            (string)$this->httpRequest->getPostParam('comment', '')
        );

        $submission = new ZoneEditSubmission(
            $zid,
            $zone_name,
            (int)$this->getCurrentUserId(),
            (string)$this->getUserContextService()->getLoggedInUsername(),
            [$row],
            false,
            $this->postedSerial(),
            false,
            null
        );
        $comment = trim((string)$this->httpRequest->getPostParam('request_comment', ''));
        $result = $this->services()->zoneChangeRequestService()->fileRecordEdits($submission, $comment === '' ? null : $comment);

        if (!$result->success) {
            foreach ($result->errors as $error) {
                $this->addSystemMessage('error', $error);
            }
            $this->setMessage('edit_record', $result->code === ZoneChangeRequestResult::CODE_NO_CHANGES ? 'info' : 'error', ChangeRequestMessages::forResult($result));
            return false;
        }

        $this->setMessage($this->returnPage(), 'success', ChangeRequestMessages::submitted());
        $this->returnAfterSave($zid);

        return true;
    }

    public function saveRecord($zid): bool
    {
        $rid = $this->httpRequest->getPostParam('rid');
        $old_record_info = $this->services()->recordRepository()->getRecordFromId($rid);
        // The form this falls back to stops on the same missing record with its own error page
        if ($old_record_info === null) {
            return false;
        }

        $zone_name = $this->services()->domainRepository()->getDomainNameById($zid);
        // The form this falls back to stops on the same missing zone with its own error page
        if ($zone_name === null) {
            return false;
        }

        // The form re-posts the stored type, which an SQL tool may have written lowercase
        $type = strtoupper(trim((string)$this->httpRequest->getPostParam('type', '')));
        $content = (string)$this->httpRequest->getPostParam('content', '');
        // Let users type a serial placeholder like [SERIAL] in the SOA form;
        // non-placeholder content passes through unchanged and the service
        // bumps the resolved value after the write (#1360).
        if ($type === RecordType::SOA) {
            if (strtoupper((string)$old_record_info['type']) === RecordType::SOA) {
                $content = SOARecordManager::followCurrentSerial($content, $this->postedSerial(), SOARecordManager::getSOASerial((string)$old_record_info['content']));
            }
            $content = SOARecordManager::expandSerialPlaceholder(
                DnsIdnService::convertContentToPunycode($type, $content),
                $old_record_info['content'] ?? ''
            );
        }

        $name = DomainUtility::resolveAddressAsRecordName((string)$this->httpRequest->getPostParam('name', ''), $zone_name);
        if ($name['error'] !== null) {
            $this->addSystemMessage('error', $name['error']);
            return false;
        }

        $showRecordComments = $this->config->get('interface', 'show_record_comments', false);
        $edited = $this->services()->recordEditService()->edit(new RecordEditRequest(
            (int)$zid,
            $zone_name,
            RecordIdHelper::normalizeId((string)$rid),
            $old_record_info,
            $name['name'],
            $type,
            $content,
            (int)$this->httpRequest->getPostParam('ttl', 0),
            (int)$this->httpRequest->getPostParam('prio', 0),
            $this->httpRequest->getPostParam('disabled') == 'on' ? 1 : 0,
            $showRecordComments ? (string)$this->httpRequest->getPostParam('comment', '') : null,
            $this->httpRequest->getPostParam('update_ptr') !== null,
            true,
            (int)$this->getUserContextService()->getLoggedInUserId(),
            $this->getUserContextService()->getLoggedInUsername() ?? ''
        ));
        if (!$edited->isOk()) {
            $this->addSystemMessage('error', (string)$edited->write->message);
            $this->fieldError = RecordFormFieldPresenter::fieldId($edited->write->field, (string)$edited->write->message, $edited->write->refusal);
            return false;
        }

        if ($edited->ptrFailed()) {
            $this->setMessage($this->returnPage(), 'warning', _('The record was updated, but the PTR record could not be updated: ') . ($edited->ptrMessage ?? ''));
        }

        if ($edited->write->warnings !== []) {
            $this->setMessage($this->returnPage(), 'warning', _('The record has been updated successfully.') . ' ' . implode(' ', array_unique($edited->write->warnings)));
        } else {
            $this->setMessage($this->returnPage(), 'success', _('The record has been updated successfully.'));
        }
        $this->returnAfterSave((int)$zid);

        return true;
    }
}
