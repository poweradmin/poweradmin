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
 *
 */

namespace Poweradmin\Application\Controller\Zone;

use Poweradmin\Application\Controller\BaseController;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Application\Http\ZoneEditIntent;
use Poweradmin\Application\Presenter\EditZonePresenter;
use Poweradmin\Application\Presenter\RecordFormFieldPresenter;
use Poweradmin\Application\Presenter\ChangeRequestPresenter;
use Poweradmin\Application\Service\Zone\ChangeRequestMessages;
use Poweradmin\Application\Service\Record\RecordAddMessages;
use Poweradmin\Application\Service\Record\RecordAddResult;
use Poweradmin\Application\Service\Zone\ZoneSaveMessages;
use Poweradmin\Application\Service\Zone\ZoneSigningMessages;
use Poweradmin\Application\Web\ZoneEditFormParser;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Port\ZoneReadBackendInterface;
use Poweradmin\Domain\Service\Dns\ApiEscapeRisk;
use Poweradmin\Domain\Module\ModuleInterface;
use Poweradmin\Domain\Service\Dns\RecordTypeService;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Service\Zone\CatalogZoneService;
use Poweradmin\Domain\Service\Zone\ChangeApprovalPolicy;
use Poweradmin\Domain\Service\Auth\ZoneAccessPolicy;
use Poweradmin\Domain\Service\Zone\ZoneChangeRequestResult;
use Poweradmin\Domain\Service\Zone\ZoneEditRow;
use Poweradmin\Domain\Service\Zone\ZoneEditSubmission;
use Poweradmin\Domain\Service\Zone\ZoneManagementService;
use Poweradmin\Domain\Service\Dns\DomainManagerInterface;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Infrastructure\Session\FormStateService;
use Poweradmin\Domain\Service\Dns\RecordDisplayService;
use Poweradmin\Domain\Service\Dns\ReverseTtlResolver;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\DomainUtility;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\RecordListingInterface;
use Poweradmin\Domain\Repository\ZoneReadRepositoryInterface;
use Poweradmin\Domain\Service\Auth\SessionKeys;
use Poweradmin\Infrastructure\Utility\ResultPaginator;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Renders the zone edit page with its record table and handles record, comment, template and signing changes.
 */
class EditController extends BaseController
{
    private ?RecordTypeService $recordTypeService = null;
    private ?FormStateService $formStateService = null;
    private ?SOARecordManagerInterface $soaRecordManager = null;
    private ?ReverseTtlResolver $reverseTtlResolver = null;
    private ?ZoneReadRepositoryInterface $zoneRepository = null;
    private ?PermissionService $permissionService = null;
    private ?RecordListingInterface $recordRepository = null;
    private ?DomainRepositoryInterface $domainRepository = null;
    /**
     * Rows and comment from a submission rejected as stale, so the re-render can restore them.
     * @var list<ZoneEditRow>
     */
    private array $rejectedRecords = [];
    private ?string $rejectedZoneComment = null;

    private function recordRepository(): RecordListingInterface
    {
        return $this->recordRepository ??= $this->services()->recordRepository();
    }

    private function domainRepository(): DomainRepositoryInterface
    {
        return $this->domainRepository ??= $this->services()->domainRepository();
    }

    private function recordTypeService(): RecordTypeService
    {
        return $this->recordTypeService ??= new RecordTypeService($this->getConfig());
    }

    private function formStateService(): FormStateService
    {
        return $this->formStateService ??= new FormStateService($this->session());
    }

    private function soaRecordManager(): SOARecordManagerInterface
    {
        return $this->soaRecordManager ??= $this->services()->soaRecordManager();
    }

    private function reverseTtlResolver(): ReverseTtlResolver
    {
        return $this->reverseTtlResolver ??= $this->services()->reverseTtlResolver();
    }

    private function zoneRepository(): ZoneReadRepositoryInterface
    {
        return $this->zoneRepository ??= $this->services()->zoneRepository();
    }

    private function permissionService(): PermissionService
    {
        return $this->permissionService ??= $this->services()->permissionService();
    }

    public function run(): void
    {
        // Set the current page for navigation highlighting
        $this->setCurrentPage('edit');
        $this->setPageTitle(_('Edit zone'));

        $userId = $this->getCurrentUserId();
        $iface_rowamount = $this->resolveRowsPerPage();

        // Get user preferences for form positioning
        $userPreferenceService = $this->services()->userPreferenceService();
        $iface_edit_add_record_top = $userPreferenceService->getRecordFormPosition($userId) === 'top';
        $iface_edit_save_changes_top = $userPreferenceService->getSaveButtonPosition($userId) === 'top';
        $backend = $this->backendCapabilities();
        $iface_show_id = $userPreferenceService->getShowRecordId($userId);
        $iface_show_add_record_form = $userPreferenceService->getShowAddRecordForm($userId);
        $iface_show_record_edit_button = $userPreferenceService->getShowRecordEditButton($userId);
        $iface_show_record_delete_button = $userPreferenceService->getShowRecordDeleteButton($userId);
        $display_hostname_only = $userPreferenceService->getDisplayHostnameOnly($userId);

        $iface_record_comments = $this->config->get('interface', 'show_record_comments', false);
        $iface_zone_comments = $this->config->get('interface', 'show_zone_comments', true);

        // Initialize filter parameters
        $searchTerm = $this->httpRequest->getQueryParam('search', '');
        $recordTypeFilter = $this->httpRequest->getQueryParam('record_type', '');
        $contentFilter = $this->httpRequest->getQueryParam('content', '');

        // Generate a form token for the add record form
        $formToken = $this->formStateService()->generateFormId('add_record');

        // Check if we have any form data from a failed submission
        $formData = null;
        $formId = $this->httpRequest->getQueryParam('form_id');
        if ($formId) {
            $formData = $this->formStateService()->getFormData($formId);
        }

        $row_start = 0;
        $start = $this->httpRequest->getQueryParam('start');
        if ($start !== null) {
            $row_start = ResultPaginator::offset((int)$start, $iface_rowamount);
        }

        [$record_sort_by, $sort_direction] = $this->createZoneSortingService()->getZoneSortOrder(
            ['id', 'name', 'type', 'content', 'prio', 'ttl', 'disabled'],
            SessionKeys::EDIT_RECORD_SORT_BY,
            submittedSortBy: $this->httpRequest->getPostParam('record_sort_by') ?? $this->httpRequest->getQueryParam('record_sort_by'),
            submittedDirection: $this->httpRequest->getPostParam('sort_direction') ?? $this->httpRequest->getQueryParam('sort_direction')
        );

        $zone_id = $this->requireNumericParam('id');

        // Clear session-based form data if zone has changed to prevent persistence across zones
        $this->formStateService()->trackAddRecordZone($zone_id);

        // Early permission check - validate access before data retrieval
        $userId = $this->getUserContextService()->getLoggedInUserId();
        $perm_view = $this->permissionService()->getViewPermissionLevel($userId);
        $user_is_zone_owner = $this->isZoneOwner($zone_id);

        if ($perm_view !== "all" && !$user_is_zone_owner) {
            $this->showError(_('You do not have permission to access this zone.'));
            return;
        }

        // Only retrieve zone data after permission validation
        $zone_name = $this->domainRepository()->getDomainNameById($zone_id);
        if ($zone_name === null) {
            $this->showError(_('Zone not found.'));
            return;
        }
        $isReverseZone = DnsHelper::isReverseZoneName($zone_name);

        // Process form submissions; which form arrived is decided in one place
        $postParams = $this->httpRequest->getPostParams();
        $intent = ZoneEditIntent::from($this->isPost(), $postParams);

        // A committed POST carrying the inline add form stashes its values before
        // processing, so a failed validation can re-display them (a truncated POST
        // never did, and still must not)
        if (($intent === ZoneEditIntent::ADD_RECORD || $intent === ZoneEditIntent::SAVE_RECORDS) && ZoneEditIntent::hasAddRecordFields($postParams)) {
            $this->rememberAddRecordForm($isReverseZone);
        }

        $edit_mode = $this->changeApprovalModeForZone($zone_id);

        if ($intent === ZoneEditIntent::ADD_RECORD) {
            // Handle record addition directly in edit controller (no redirect)
            $result = $edit_mode === ChangeApprovalPolicy::MODE_REQUEST
                ? $this->requestRecordAdd($zone_id, $zone_name)
                : $this->addRecord($zone_id, $zone_name);

            // If the record was added successfully, clear the stored data
            if ($result) {
                $this->formStateService()->forgetAddRecordForm();
            } elseif (!$formData) {
                // Re-display the refused submission with its error
                $formData = $this->formStateService()->addRecordFormWithError() ?? $formData;
            }
        } elseif ($intent === ZoneEditIntent::SAVE_RECORDS || $intent === ZoneEditIntent::SAVE_TRUNCATED) {
            // SAVE_TRUNCATED: max_input_vars dropped the bottom save button; run the
            // save anyway so incomplete rows are skipped and the operator is warned.
            if ($edit_mode === ChangeApprovalPolicy::MODE_REQUEST) {
                $this->requestRecordEdits($zone_id, $zone_name);
            } else {
                $this->saveRecords($zone_id, $zone_name);
            }
        }

        // If we have stored validation error data from a previous request, use it
        if (!$formData) {
            $formData = $this->formStateService()->addRecordFormWithError() ?? $formData;
        }

        // Permission levels - use zone-aware checking for group permission support
        $perm_edit = $this->permissionService()->getEditPermissionLevelForZone($userId, $zone_id);
        $perm_meta_edit = $this->permissionService()->getZoneMetaEditPermissionLevel($userId);
        $meta_edit = ZoneAccessPolicy::levelAppliesToZone($perm_meta_edit, $user_is_zone_owner);
        $can_manage_dnssec = $this->permissionService()->canManageDnssecForZone($userId, $zone_id);

        $this->requireZoneView($zone_id);

        if ($this->isPost() && $meta_edit) {
            $this->handleZoneMetadataPost($zone_id);
        }

        if (!$this->handleSigningRequest($zone_id, $zone_name, $can_manage_dnssec)) {
            return;
        }

        $domain_type = $this->domainRepository()->getDomainType($zone_id);

        // Only zones PowerDNS would actually publish from a catalog get the selector,
        // so nothing below runs for the kinds that would discard the result.
        $supports_catalog_zones = $this->getPdnsCapabilities()->supportsCatalogZones();
        $catalog_selector_view = $supports_catalog_zones && in_array($domain_type, CatalogZoneService::PUBLISHABLE_KINDS, true);

        // Read after the record listing above: in API mode the zone body is already
        // held, so the catalog read costs nothing extra here.
        $catalog_service = $this->services()->catalogZoneService();
        $catalog_name = $catalog_selector_view ? $catalog_service->getCatalog($zone_id) : '';
        $catalog_producer = $catalog_name !== '' ? $catalog_service->getCatalogProducer($zone_id) : null;
        $catalog_locked = $catalog_name !== '' && !$catalog_service->mayLeaveCurrentCatalog($userId, $zone_id);
        $catalog_producers = $catalog_selector_view && $meta_edit ? $catalog_service->getManageableProducers($userId) : [];

        $zone_template_id = $this->services()->zoneTemplateRepository()->getTemplateIdForZone($zone_id);

        // A zone listed by name only is never read in full: the page shows what a name lookup finds
        $backend_provider = $this->services()->dnsBackendProvider();
        $lookup_name = $this->httpRequest->getQueryString('lookup');
        $lookup_name = trim($lookup_name);
        $lookup_type = $this->lookupType();
        $lookup_done = false;
        $lookup_failed = false;
        $lookup_full_name = '';
        $listing_failed = false;
        $lookup_reason = $backend_provider->nameLookupReason($zone_id);

        if ($lookup_reason === null) {
            // Get records via DnsDataService (supports both SQL and API backends)
            $recordResult = $this->services()->dnsDataService()->getZoneRecords(
                $zone_id,
                $zone_name,
                $row_start,
                $iface_rowamount,
                $record_sort_by,
                $sort_direction,
                $iface_record_comments,
                $searchTerm,
                $recordTypeFilter,
                $contentFilter
            );
            $listing_failed = $recordResult['failed'];
            // A page past the end shows the last page instead of an empty zone
            if ($recordResult['records'] === [] && !$listing_failed && $recordResult['total'] > 0 && $row_start >= $recordResult['total']) {
                $row_start = ResultPaginator::lastPageOffset($recordResult['total'], $iface_rowamount);
                $recordResult = $this->services()->dnsDataService()->getZoneRecords(
                    $zone_id,
                    $zone_name,
                    $row_start,
                    $iface_rowamount,
                    $record_sort_by,
                    $sort_direction,
                    $iface_record_comments,
                    $searchTerm,
                    $recordTypeFilter,
                    $contentFilter
                );
                $listing_failed = $recordResult['failed'];
            }
            if ($recordResult['records'] === []) {
                // The read may have just failed for size or time, which marks the zone for the rest of the session
                $lookup_reason = $backend_provider->nameLookupReason($zone_id, $listing_failed);
                // Remembered, so the lookups, sorts and pages that follow do not repeat the failed read
                if ($lookup_reason === ZoneReadBackendInterface::LOOKUP_FAILED) {
                    $backend_provider->rememberUnlistable($zone_id);
                }
            }
            if ($lookup_reason === null && $recordResult['records'] === [] && $backend_provider->isZoneTooLarge($zone_id)) {
                $this->addSystemMessage('error', _('This zone is too large to load through the PowerDNS API, so its records cannot be listed.'));
            } elseif ($lookup_reason === null && $listing_failed) {
                $this->addSystemMessage('error', _('The records of this zone could not be loaded from the PowerDNS API.'));
            }
        }

        if ($lookup_reason !== null) {
            $searchTerm = $recordTypeFilter = $contentFilter = '';
            $recordResult = ['records' => [], 'total' => 0, 'failed' => false];
            if ($lookup_name !== '') {
                $lookup_done = true;
                $lookUp = fn (int $start): array => $this->services()->dnsDataService()->lookupZoneRecords(
                    $zone_id,
                    $zone_name,
                    $lookup_name,
                    $lookup_type,
                    (bool)$iface_record_comments,
                    $record_sort_by,
                    $sort_direction,
                    $start,
                    $iface_rowamount
                );
                $looked_up = $lookUp($row_start);
                if ($looked_up['records'] === [] && !$looked_up['failed'] && $looked_up['total'] > 0 && $row_start >= $looked_up['total']) {
                    $row_start = ResultPaginator::lastPageOffset($looked_up['total'], $iface_rowamount);
                    $looked_up = $lookUp($row_start);
                }
                $lookup_full_name = $looked_up['name'];
                $lookup_failed = $looked_up['failed'];
                $recordResult = ['records' => $looked_up['records'], 'total' => $looked_up['total'], 'failed' => false];
            }
        }
        $total_filtered_count = $recordResult['total'];

        $isDnsSecEnabled = $this->config->get('dnssec', 'enabled', false);
        $dnssecProvider = $this->services()->dnssecProvider();
        $is_secured = $dnssecProvider->isZoneSecured($zone_name, $this->getConfig());
        // Presigned zones always report secured, so unsigned zones skip the metadata lookup
        $is_presigned = $is_secured && $dnssecProvider->isZonePresigned($zone_name);
        // Serial as served by PowerDNS (SOA-EDIT applied); only relevant for signed zones
        $signed_serial = ($isDnsSecEnabled && $is_secured) ? $dnssecProvider->getEditedSerial($zone_name) : null;

        // Transform records for display using the RecordDisplayService
        $displayRecords = (new RecordDisplayService($display_hostname_only))->transformRecords($recordResult['records'], $zone_name);

        // A requester gets the same inputs as an editor; the save files a request instead
        $requests_only = $edit_mode === ChangeApprovalPolicy::MODE_REQUEST && !ZoneAccessPolicy::canEditZone($perm_edit, $user_is_zone_owner);
        if ($requests_only) {
            $perm_edit = $this->permissionService()->getChangeRequestPermissionLevelForZone($userId, $zone_id);
        }
        $pending_change_requests = $this->changeApproval()->enabled() && $perm_edit !== 'none'
            ? ChangeRequestPresenter::summaries($this->services()->zoneChangeRequestRepository()->listPendingForZone($zone_id))
            : [];

        $paginationVariables = $this->paginationVariables($total_filtered_count, $iface_rowamount, '/zones/' . $zone_id . '/edit?start={PageNumber}', [
            'search' => $this->httpRequest->getQueryParam('search'),
            'record_type' => $this->httpRequest->getQueryParam('record_type'),
            'content' => $this->httpRequest->getQueryParam('content'),
            'lookup' => $lookup_name,
            'lookup_type' => $lookup_type,
        ]);

        $presenter = new EditZonePresenter(
            zoneId: $zone_id,
            zoneName: $zone_name,
            // Twig escapes this for the textarea. Escaping it here as well would put the
            // entities in front of the operator and save them back on the next submit.
            storedZoneComment: (string)$this->zoneRepository()->getZoneComment($zone_id),
            rejectedZoneComment: $this->rejectedZoneComment,
            domainType: $domain_type,
            slaveMaster: $this->domainRepository()->getDomainMaster($zone_id),
            zoneTemplates: $this->services()->zoneTemplateService()->getListZoneTempl($userId),
            zoneTemplateId: $zone_template_id,
            zoneTemplateDetails: $this->services()->zoneTemplateRepository()->getZoneTemplateDetails($zone_template_id) ?: [],
            recordCount: $listing_failed ? null : $this->recordRepository()->countZoneRecords($zone_id),
            filteredRecordCount: $total_filtered_count,
            records: $displayRecords,
            rejectedRecords: $this->rejectedRecords,
            soaRecord: $this->soaRecordManager()->getSOARecord($zone_id),
            isReverseZone: $isReverseZone,
            supportsCatalogZones: $supports_catalog_zones,
            catalogSelectorView: $catalog_selector_view,
            catalogProducers: $catalog_producers,
            catalogProducerId: $catalog_producer['id'] ?? null,
            catalogName: $catalog_name,
            userId: $userId,
            userIsZoneOwner: $user_is_zone_owner,
            permView: $perm_view,
            permEdit: $perm_edit,
            requestsOnly: $requests_only,
            permEditNsSubzone: $this->hasPermission(Permission::PERM_EDIT_NS_SUBZONE),
            permMetaEdit: $perm_meta_edit,
            metaEdit: $meta_edit,
            permMetadataView: $this->permissionService()->getZoneMetadataViewPermissionLevel($userId),
            permOwnershipView: $this->permissionService()->getZoneOwnershipViewPermissionLevel($userId),
            logPermission: $this->permissionService()->getZoneLogPermissionLevel($userId),
            canManageDnssec: $can_manage_dnssec,
            permZoneTemplAdd: $this->permissionService()->canAddZoneTemplates($userId),
            permIsGodlike: $this->permissionService()->isAdmin($userId),
            permViewZoneOwn: $this->hasPermission(Permission::PERM_ZONE_CONTENT_VIEW_OWN),
            permViewZoneOther: $this->hasPermission(Permission::PERM_ZONE_CONTENT_VIEW_OTHERS),
            editMode: $edit_mode,
            pendingChangeRequests: $pending_change_requests,
            canReviewChangeRequests: $pending_change_requests !== [] && $this->changeApproval()->canReviewZone($this->getCurrentUserId(), $zone_id),
            dnssecEnabled: (bool)$isDnsSecEnabled,
            isSecured: $is_secured,
            isPresigned: $is_presigned,
            signedSerial: $signed_serial,
            recordTypeService: $this->recordTypeService(),
            recordTypeCapabilities: $this->getRecordTypeCapabilities(),
            forwardTtl: $this->reverseTtlResolver()->getForwardTtl(),
            ptrDefaultTtl: $this->reverseTtlResolver()->getConfiguredReverseTtl(),
            typeDefaultTtls: $this->reverseTtlResolver()->getTypeDefaults(),
            supportsZoneRetrieve: $backend->supportsZoneRetrieve(),
            supportsZoneNotify: $backend->supportsZoneNotify(),
            recordIdsAreNumeric: $backend->recordIdsAreNumeric(),
            showRecordId: $iface_show_id,
            showAddRecordForm: $iface_show_add_record_form,
            showRecordEditButton: $iface_show_record_edit_button,
            showRecordDeleteButton: $iface_show_record_delete_button,
            addRecordFormTop: $iface_edit_add_record_top,
            saveChangesTop: $iface_edit_save_changes_top,
            displayHostnameOnly: $display_hostname_only,
            recordComments: (bool)$iface_record_comments,
            zoneComments: (bool)$iface_zone_comments,
            requireChangeComment: (bool)$this->config->get('logging', 'require_change_comment', false),
            dblogUse: (bool)$this->config->get('logging', 'database_enabled', false),
            addReverseRecord: (bool)$this->config->get('interface', 'add_reverse_record', true),
            addDomainRecord: (bool)$this->config->get('interface', 'add_domain_record', true),
            rowStart: $row_start,
            rowAmount: $iface_rowamount,
            recordSortBy: $record_sort_by,
            sortDirection: $sort_direction,
            pagination: $paginationVariables['pagination'],
            searchTerm: $searchTerm,
            recordTypeFilter: $recordTypeFilter,
            contentFilter: $contentFilter,
            formToken: $formToken,
            formData: $formData,
            whoisActions: $this->moduleCapabilityData(ModuleInterface::CAP_WHOIS_LOOKUP, ['zone_id' => $zone_id]),
            rdapActions: $this->moduleCapabilityData(ModuleInterface::CAP_RDAP_LOOKUP, ['zone_id' => $zone_id]),
            dnsWizardActions: $this->moduleCapabilityData(ModuleInterface::CAP_DNS_WIZARD, ['zone_id' => $zone_id]),
            exportFormats: $this->moduleCapabilityData(ModuleInterface::CAP_ZONE_EXPORT, ['zone_id' => $zone_id]),
            importEnabled: $this->moduleProvides(ModuleInterface::CAP_ZONE_IMPORT),
            catalogLocked: $catalog_locked,
            listingFailed: $listing_failed,
            nameLookupReason: $lookup_reason ?? '',
            lookupName: $lookup_name,
            lookupType: $lookup_type,
            lookupDone: $lookup_done,
            lookupFullName: $lookup_full_name,
            lookupFailed: $lookup_failed,
        );

        $this->render('edit.html', $presenter->toTemplateVariables() + [
            'pagination_items' => $paginationVariables['pagination_items'],
            'list_return' => EditZonePresenter::returnArgs($this->httpRequest->getQueryParams()),
            'api_escape_warning' => $this->apiEscapeWarningApplies(),
            'api_escape_rrsets' => $lookup_reason !== null
                ? ApiEscapeRisk::affectedRrsets($recordResult['records'])
                : $this->apiEscapeRiskRrsets($zone_id, $zone_name),
        ]);
    }

    /** The record type of a name lookup, upper case, or '' for every type */
    private function lookupType(): string
    {
        $type = strtoupper(trim($this->httpRequest->getQueryString('lookup_type')));

        return preg_match('/^[A-Z0-9]{1,16}$/', $type) === 1 ? $type : '';
    }

    /**
     * Stash the inline add form's values so a failed validation can re-display them.
     */
    private function rememberAddRecordForm(bool $isReverseZone): void
    {
        $prio = $this->httpRequest->getPostParam('prio');
        $ttl = $this->httpRequest->getPostParam('ttl');
        $type = (string)$this->httpRequest->getPostParam('type');
        $this->formStateService()->rememberAddRecordForm([
            'name' => $this->httpRequest->getPostParam('name'),
            'content' => $this->httpRequest->getPostParam('content'),
            'type' => $type,
            'prio' => $prio !== null && $prio !== '' ? (int)$prio : 0,
            'ttl' => $ttl !== null && $ttl !== '' ? (int)$ttl : $this->reverseTtlResolver()->resolveTtlForType($type, $isReverseZone),
            'comment' => $this->httpRequest->getPostParam('comment', '')
        ]);
    }

    /**
     * Join or leave a catalog. The producer arrives as a zone id so the service can
     * resolve its name and check rights on it, rather than trusting a posted name.
     */
    /**
     * Sign or unsign the zone when the page posted either button.
     *
     * @return bool False when the caller must stop because a redirect was sent
     */
    private function handleSigningRequest(int $zone_id, string $zone_name, bool $canManageDnssec): bool
    {
        // Both buttons are read, in the order the page posted them, so a request
        // carrying each one behaves exactly as the two separate blocks did
        $requested = [];
        if ($this->httpRequest->getPostParam('sign_zone') !== null) {
            $requested[] = 'sign';
        }
        if ($this->httpRequest->getPostParam('unsign_zone') !== null) {
            $requested[] = 'unsign';
        }
        if ($requested === []) {
            return true;
        }

        if (!$canManageDnssec) {
            $this->setMessage('edit', 'error', _('You do not have permission to manage DNSSEC for this zone.'));
            $this->redirect('/zones/' . $zone_id . '/edit');
            return false;
        }

        $service = $this->services()->zoneSigningService();
        foreach ($requested as $action) {
            [$type, $message] = $action === 'sign'
                ? ZoneSigningMessages::forSign($service->sign($zone_id, $zone_name))
                : ZoneSigningMessages::forUnsign($service->unsign($zone_id, $zone_name));
            $this->setMessage('edit', $type, $message);
        }

        return true;
    }

    private function handleCatalogChange(int $zone_id): void
    {
        $userId = $this->getUserContextService()->getLoggedInUserId();
        $catalogService = $this->services()->catalogZoneService();
        $producerId = $this->httpRequest->getPostParam('new_catalog', '');

        // The zone is in a catalog with no local producer; leave it as it is rather
        // than clearing something the operator cannot see the whole of.
        if ($producerId === 'keep') {
            return;
        }

        if ($producerId === '' || $producerId === null) {
            $done = $catalogService->clear($userId, $zone_id);
            $message = $done ? _('The zone has been removed from the catalog.') : _('You do not have permission to edit this zone.');
        } elseif (!is_numeric($producerId)) {
            $done = false;
            $message = _('Invalid or unexpected input given.');
        } else {
            $done = $catalogService->assign($userId, $zone_id, (int)$producerId);
            $message = $done ? _('The catalog has been changed successfully.') : _('You do not have permission to edit this zone.');
        }

        $this->setMessage('edit', $done ? 'success' : 'error', $message);
    }

    private function handleZoneMetadataPost(int $zone_id): void
    {
        $domainManager = $this->services()->domainManager();
        $new_type = $this->httpRequest->getPostParam('newtype', '');
        if ($this->httpRequest->getPostParam('type_change') !== null && in_array($new_type, ZoneType::getTypes())) {
            if ($this->refuseZoneChangeUnderReview($zone_id)) {
                return;
            }
            // Converting a zone is equivalent to creating one of the target type.
            if (!$this->permissionService()->canCreateZone((int)$this->getCurrentUserId(), $new_type)) {
                $this->setMessage('edit', 'error', _('You do not have permission to change this zone to that type.'));
                return;
            }
            $this->reportZoneWrite('edit', $domainManager->changeZoneType($new_type, $zone_id), _('Zone type has been changed successfully.'));
        }

        if ($this->httpRequest->getPostParam('slave_master_change') !== null) {
            if ($this->refuseZoneChangeUnderReview($zone_id)) {
                return;
            }
            $this->reportZoneWrite('edit', $domainManager->changeZoneSlaveMaster($zone_id, $this->httpRequest->getPostString('new_master')), _('Slave master has been changed successfully.'));
        }

        if ($this->httpRequest->getPostParam('retrieve_zone') !== null) {
            $this->handleRetrieveZone($zone_id, $domainManager);
        }

        if ($this->httpRequest->getPostParam('notify_zone') !== null) {
            $this->handleNotifyZone($zone_id, $domainManager);
        }

        if ($this->httpRequest->getPostParam('catalog_change') !== null) {
            $this->handleCatalogChange($zone_id);
        }

        if ($this->httpRequest->getPostParam('template_change') !== null) {
            $this->handleTemplateChange($zone_id);
        }
    }

    /** Zone type and primaries changes rewrite the zone directly, which a reviewed zone does not allow. */
    private function refuseZoneChangeUnderReview(int $zone_id): bool
    {
        if ($this->changeApprovalModeForZone($zone_id) !== ChangeApprovalPolicy::MODE_REQUEST) {
            return false;
        }
        $this->setMessage('edit', 'error', ChangeRequestMessages::requiresApproval());
        return true;
    }

    private function handleTemplateChange(int $zone_id): void
    {
        $zone_template = (string)($this->httpRequest->getPostParam('zone_template') ?? 'none');
        $new_zone_template = $zone_template === 'none' ? 0 : $zone_template;
        if ($this->httpRequest->getPostParam('current_zone_template', 0) == $new_zone_template) {
            return;
        }
        // Applying a template rewrites records directly, which a reviewed zone does not allow
        if ($this->changeApprovalModeForZone($zone_id) === ChangeApprovalPolicy::MODE_REQUEST) {
            $this->setMessage('edit', 'error', ChangeRequestMessages::requiresApproval());
            return;
        }

        $applied = $this->createZoneManagementService()->applyTemplate($zone_id, $zone_template, (int)$this->getCurrentUserId());
        if ($applied['success']) {
            $this->setMessage('edit', 'success', _('Zone template has been changed successfully.'));
            return;
        }

        $this->setMessage('edit', 'error', match ($applied['code']) {
            ZoneManagementService::ERR_READ_ONLY => _('You cannot apply a template to a read-only zone.'),
            ZoneManagementService::ERR_TEMPLATE_NOT_FOUND,
            ZoneManagementService::ERR_TEMPLATE_AMBIGUOUS,
            ZoneManagementService::ERR_TEMPLATE_FORBIDDEN => _('Invalid or unexpected input given.'),
            default => $applied['message'],
        });
    }

    private function handleRetrieveZone(int $zone_id, DomainManagerInterface $domainManager): void
    {
        // Needs a configured PowerDNS API, and only a secondary has a primary to pull from
        $isSecondary = $this->domainRepository()->getDomainType($zone_id) === ZoneType::SLAVE;
        if (!$this->backendCapabilities()->supportsZoneRetrieve() || !$isSecondary) {
            $this->setMessage('edit', 'error', _('Retrieving a zone from its primary needs the PowerDNS API backend and a secondary zone.'));
            return;
        }

        if ($domainManager->retrieveZone($zone_id)) {
            $this->setMessage('edit', 'success', _('Zone transfer from the primary has been requested.'));
        } else {
            $this->setMessage('edit', 'error', _('Failed to request a zone transfer from the primary. Check the PowerDNS logs for details.'));
        }
    }

    private function handleNotifyZone(int $zone_id, DomainManagerInterface $domainManager): void
    {
        // Needs a configured PowerDNS API, and only primary and producer zones send one
        $notifies = ZoneType::notifies($this->domainRepository()->getDomainType($zone_id));
        if (!$this->backendCapabilities()->supportsZoneNotify() || !$notifies) {
            $this->setMessage('edit', 'error', _('Sending NOTIFY needs the PowerDNS API backend and a primary zone.'));
            return;
        }

        if ($domainManager->notifyZone($zone_id)) {
            $this->setMessage('edit', 'success', _('PowerDNS has been asked to send NOTIFY for this zone.'));
        } else {
            $this->setMessage('edit', 'error', _('Failed to queue NOTIFY for this zone. Check the PowerDNS logs for details.'));
        }
    }

    /**
     * Files the edited rows as a change request instead of writing them.
     */
    private function requestRecordEdits(int $zone_id, string $zone_name): void
    {
        $result = $this->services()->zoneChangeRequestService()->fileRecordEdits($this->editSubmission($zone_id, $zone_name), $this->requestComment());

        if ($result->success) {
            $this->setMessage('edit', 'success', ChangeRequestMessages::submitted());
            $this->redirect('/zones/' . $zone_id . '/edit');
            return;
        }

        foreach ($result->errors as $error) {
            $this->addSystemMessage('error', $error);
        }
        $this->setMessage('edit', $result->code === ZoneChangeRequestResult::CODE_NO_CHANGES ? 'info' : 'error', ChangeRequestMessages::forResult($result));
    }

    /**
     * Files the inline add form as a change request. Returns true when it was filed.
     */
    private function requestRecordAdd(int $zone_id, string $zone_name): bool
    {
        $name = DomainUtility::resolveAddressAsRecordName((string)$this->httpRequest->getPostParam('name', ''), $zone_name);
        if ($name['error'] !== null) {
            $this->formStateService()->rememberAddRecordError([
                'error' => true,
                'errorMessage' => $name['error'],
                'fieldError' => 'name',
            ]);
            return false;
        }

        $ttl = $this->httpRequest->getPostParam('ttl');
        $prio = $this->httpRequest->getPostParam('prio');
        $result = $this->services()->zoneChangeRequestService()->fileRecordAdd($zone_id, $zone_name, [
            'name' => $name['name'],
            'type' => (string)$this->httpRequest->getPostParam('type', ''),
            'content' => (string)$this->httpRequest->getPostParam('content', ''),
            'ttl' => $ttl !== null && $ttl !== '' ? (int)$ttl : null,
            'prio' => $prio !== null && $prio !== '' ? (int)$prio : 0,
            'comment' => (string)$this->httpRequest->getPostParam('comment', ''),
        ], (int)$this->getCurrentUserId(), (string)$this->getUserContextService()->getLoggedInUsername(), $this->requestComment());

        if (!$result->success) {
            $this->formStateService()->rememberAddRecordError([
                'error' => true,
                'errorMessage' => ChangeRequestMessages::forResult($result),
                'fieldError' => 'content',
            ]);
            return false;
        }

        $this->formStateService()->forgetAddRecordForm();
        $this->setMessage('edit', 'success', ChangeRequestMessages::submitted());
        $this->redirect('/zones/' . $zone_id . '/edit');

        return true;
    }

    private function requestComment(): ?string
    {
        $comment = trim((string)$this->httpRequest->getPostParam('request_comment', ''));

        return $comment === '' ? null : $comment;
    }

    private function editSubmission(int $zone_id, string $zone_name): ZoneEditSubmission
    {
        return ZoneEditFormParser::fromPost(
            $this->httpRequest->getPostParams(),
            $zone_id,
            $zone_name,
            (int)$this->getCurrentUserId(),
            (string)$this->getUserContextService()->getLoggedInUsername()
        );
    }

    public function saveRecords(int $zone_id, string $zone_name): void
    {
        $result = $this->services()->zoneEditService()->save($this->editSubmission($zone_id, $zone_name));

        foreach ($result->errors as $error) {
            $this->addSystemMessage('error', $error);
        }
        if ($result->truncated) {
            $this->setMessage('edit', 'warning', ZoneSaveMessages::truncated());
        }
        $this->rejectedRecords = $result->rejectedRecords;
        $this->rejectedZoneComment = $result->rejectedZoneComment;

        $message = ZoneSaveMessages::forResult($result);
        if ($message !== null) {
            $this->setMessage('edit', $message[0], $message[1]);
        }
    }

    /**
     * Handle adding a new record directly from the edit page
     *
     * @param int $zone_id The ID of the zone
     * @param string $zone_name The zone the record goes into
     * @return bool True if record was added successfully, false otherwise
     */
    private function addRecord(int $zone_id, string $zone_name): bool
    {
        // These are required fields
        $constraints = [
            'content' => [
                new Assert\NotBlank()
            ],
            'type' => [
                new Assert\NotBlank()
            ]
        ];

        $this->setValidationConstraints($constraints);

        if (!$this->doValidateRequest($this->httpRequest->getPostParams())) {
            $this->formStateService()->rememberAddRecordError([
                'error' => true,
                'errorMessage' => _('Please provide all required fields.'),
                'fieldError' => !empty($this->httpRequest->getPostParam('content')) ? 'type' : 'content'
            ]);

            // Don't call showFirstValidationError as it would redirect
            // We've already stored the form data for displaying error later
            return false;
        }

        $name = (string)$this->httpRequest->getPostParam('name', '');
        $content = (string)$this->httpRequest->getPostParam('content');
        $type = (string)$this->httpRequest->getPostParam('type');
        $prio = $this->httpRequest->getPostParam('prio');
        $prio = $prio !== null && $prio !== '' ? (int)$prio : 0;
        $comment = (string)$this->httpRequest->getPostParam('comment', '');

        $ttl = $this->httpRequest->getPostParam('ttl');
        $added = $this->services()->recordAddService()->addFromForm(
            $zone_id,
            $zone_name,
            $name,
            $type,
            $content,
            $ttl !== null && $ttl !== '' ? (int)$ttl : null,
            $prio,
            $comment,
            (int)$this->getCurrentUserId(),
            (string)$this->getUserContextService()->getLoggedInUsername(),
            RecordAddResult::companionFrom($this->httpRequest->getPostParams())
        );
        if (!$added->isOk()) {
            $this->formStateService()->rememberAddRecordError([
                'error' => true,
                'errorMessage' => $added->record->message,
                'fieldError' => RecordFormFieldPresenter::fieldId($added->record->field, (string)$added->record->message, $added->record->refusal)
            ]);
            return false;
        }

        // Clear session data when record is successfully created
        $this->formStateService()->forgetAddRecordForm();

        // Clear form data if it exists in the session
        $formToken = $this->httpRequest->getPostParam('form_token');
        if ($formToken !== null) {
            $this->formStateService()->clearFormData($formToken);
        }

        [$messageType, $message] = RecordAddMessages::forAdded($added);
        $this->setMessage('edit', $messageType, $message);

        return true;
    }
}
