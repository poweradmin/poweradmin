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
 *
 */

/**
 * Script that handles editing of zone records
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Poweradmin\Application\Service\ResultPaginator;
use Exception;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Utility\RecordIdHelper;
use Poweradmin\Application\Presenter\PaginationPresenter;
use Poweradmin\Application\Service\AuditService;
use Poweradmin\Application\Service\DnsBackendProviderFactory;
use Poweradmin\Application\Service\DnssecProviderFactory;
use Poweradmin\Application\Service\PaginationService;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Application\Service\RecordCommentSyncService;
use Poweradmin\Application\Service\RecordManagerService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\RecordLog;
use Poweradmin\Domain\Service\RecordTypeService;
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Domain\Model\ZoneTemplate;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Service\Dns\SOARecordManager;
use Poweradmin\Domain\Service\DnsIdnService;
use Poweradmin\Domain\Service\DnsRecord;
use Poweradmin\Domain\Service\DomainRecordCreator;
use Poweradmin\Domain\Service\FormStateService;
use Poweradmin\Domain\Service\RecordDisplayService;
use Poweradmin\Domain\Service\ReverseRecordCreator;
use Poweradmin\Domain\Service\ReverseTtlResolver;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\Service\Validator;
use Poweradmin\Domain\Service\ZoneValidationService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\PermissionService;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Poweradmin\Module\ModuleRegistry;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use Poweradmin\Infrastructure\Service\HttpPaginationParameters;
use Symfony\Component\Validator\Constraints as Assert;

class EditController extends BaseController
{
    private RecordCommentService $recordCommentService;
    private RecordCommentSyncService $commentSyncService;
    private RecordTypeService $recordTypeService;
    private FormStateService $formStateService;
    private LegacyLogger $auditLogger;
    private DnsRecord $dnsRecord;
    private DomainRecordCreator $domainRecordCreator;
    private ReverseRecordCreator $reverseRecordCreator;
    private ReverseTtlResolver $reverseTtlResolver;
    private RecordManagerService $recordManager;
    private UserContextService $userContextService;
    private IpAddressRetriever $ipAddressRetriever;
    private ZoneRepositoryInterface $zoneRepository;
    private PermissionService $permissionService;
    private RecordRepositoryInterface $recordRepository;

    public function __construct(array $request)
    {
        parent::__construct($request);
        $backendProvider = $this->createDnsBackendProvider();
        $repositoryFactory = $this->getRepositoryFactory($backendProvider);
        $recordCommentRepository = $repositoryFactory->createRecordCommentRepository();
        $this->recordCommentService = new RecordCommentService($recordCommentRepository);
        $this->recordRepository = $repositoryFactory->createRecordRepository();
        $this->commentSyncService = new RecordCommentSyncService($this->recordCommentService, $this->recordRepository, $backendProvider);
        $this->recordTypeService = new RecordTypeService($this->getConfig());
        $this->formStateService = new FormStateService();

        // Initialize services for record addition
        $this->auditLogger = new LegacyLogger($this->db);
        $this->dnsRecord = new DnsRecord($this->db, $this->getConfig());

        $this->recordManager = new RecordManagerService(
            $this->db,
            $this->dnsRecord,
            $this->recordCommentService,
            $this->commentSyncService,
            $this->auditLogger,
            $this->getConfig(),
            $backendProvider
        );

        $this->domainRecordCreator = new DomainRecordCreator(
            $this->getConfig(),
            $this->auditLogger,
            $this->dnsRecord,
        );

        $this->reverseRecordCreator = new ReverseRecordCreator(
            $this->db,
            $this->getConfig(),
            $this->auditLogger,
            $this->dnsRecord,
            $this->recordCommentService,
            $this->createDnsBackendProvider()
        );

        $this->userContextService = new UserContextService();
        $this->ipAddressRetriever = new IpAddressRetriever($_SERVER);
        $this->zoneRepository = $this->createZoneRepository();
        $this->reverseTtlResolver = new ReverseTtlResolver($this->getConfig());

        $userRepository = new DbUserRepository($this->db, $this->getConfig());
        $this->permissionService = new PermissionService($userRepository);
    }

    public function run(): void
    {
        // Set the current page for navigation highlighting
        $this->setCurrentPage('edit');
        $this->setPageTitle(_('Edit Zone'));

        // Get default rows per page from config
        $default_rowamount = $this->config->get('interface', 'rows_per_page', 10);

        // Create pagination service and get user preference
        $paginationService = $this->createPaginationService();
        $userId = $this->getCurrentUserId();
        $iface_rowamount = $paginationService->getUserRowsPerPage($default_rowamount, $userId);

        // Get user preferences for form positioning
        $userPreferenceService = $this->createUserPreferenceService();
        $iface_edit_add_record_top = $userPreferenceService->getRecordFormPosition($userId) === 'top';
        $iface_edit_save_changes_top = $userPreferenceService->getSaveButtonPosition($userId) === 'top';
        // API-backend records have no numeric ID, only an opaque composite identifier;
        // showing it as a column is unreadable, so suppress it regardless of preference.
        $iface_show_id = $userPreferenceService->getShowRecordId($userId)
            && !DnsBackendProviderFactory::isApiBackend($this->getConfig());
        $iface_show_add_record_form = $userPreferenceService->getShowAddRecordForm($userId);
        $iface_show_record_edit_button = $userPreferenceService->getShowRecordEditButton($userId);
        $iface_show_record_delete_button = $userPreferenceService->getShowRecordDeleteButton($userId);
        $display_hostname_only = $userPreferenceService->getDisplayHostnameOnly($userId);

        $configManager = ConfigurationManager::getInstance();
        $iface_record_comments = $configManager->get('interface', 'show_record_comments', false);
        $iface_zone_comments = $configManager->get('interface', 'show_zone_comments', true);

        // Initialize filter parameters
        $searchTerm = isset($_GET['search']) ? htmlspecialchars($_GET['search']) : '';
        $recordTypeFilter = isset($_GET['record_type']) ? htmlspecialchars($_GET['record_type']) : '';
        $contentFilter = isset($_GET['content']) ? htmlspecialchars($_GET['content']) : '';

        // Generate a form token for the add record form
        $formToken = $this->formStateService->generateFormId('add_record');

        // Check if we have any form data from a failed submission
        $formData = null;
        if (isset($_REQUEST['form_id']) && !empty($_REQUEST['form_id'])) {
            $formData = $this->formStateService->getFormData($_REQUEST['form_id']);
        }

        $row_start = 0;
        if (isset($_GET["start"])) {
            $row_start = ResultPaginator::offset((int)$_GET["start"], $iface_rowamount);
        }

        $record_sort_by = $this->getSortBy('record_sort_by', ['id', 'name', 'type', 'content', 'prio', 'ttl', 'disabled']);
        $sort_direction = $this->getSortDirection('sort_direction');

        $zone_id = $this->getSafeRequestValue('id');
        if (!$zone_id || !Validator::isNumber($zone_id)) {
            $this->showError(_('Invalid or unexpected input given.'));
        }
        $zone_id = (int)$zone_id;

        // Clear session-based form data if zone has changed to prevent persistence across zones
        $this->clearFormDataOnZoneChange($zone_id);

        // Early permission check - validate access before data retrieval
        $userId = $this->userContextService->getLoggedInUserId();
        $perm_view = $this->permissionService->getViewPermissionLevel($userId);
        $user_is_zone_owner = UserManager::verifyUserIsOwnerZoneId($this->db, $zone_id);

        if ($perm_view !== "all" && !$user_is_zone_owner) {
            $this->showError(_('You do not have permission to access this zone.'));
            return;
        }

        // Only retrieve zone data after permission validation
        $zone_name = $this->zoneRepository->getDomainNameById($zone_id);
        if ($zone_name === null) {
            $this->showError(_('Zone not found.'));
            return;
        }
        $isReverseZone = DnsHelper::isReverseZone($zone_name);
        // Form pre-fill stays on dns.ttl; JS updateTtlForType() swaps in dns.ttl_reverse
        // for PTR selections so display tracks what's persisted.
        $defaultTtl = $this->reverseTtlResolver->getForwardTtl();

        // Process form submissions
        if ($this->isPost() && isset($_POST['commit'])) {
            $this->validateCsrfToken();

            // Check if this is a record addition (has name, content, type fields)
            if (isset($_POST['name']) && isset($_POST['content']) && isset($_POST['type'])) {
                // Store the original form data before processing (in case validation fails)
                $_SESSION['add_record_last_data'] = [
                    'name' => $_POST['name'] ?? '',
                    'content' => $_POST['content'] ?? '',
                    'type' => $_POST['type'] ?? '',
                    'prio' => isset($_POST['prio']) && $_POST['prio'] !== '' ? (int)$_POST['prio'] : 0,
                    'ttl' => isset($_POST['ttl']) && $_POST['ttl'] !== '' ? (int)$_POST['ttl'] : $this->reverseTtlResolver->resolveTtlForType($_POST['type'] ?? '', $isReverseZone),
                    'comment' => $_POST['comment'] ?? ''
                ];

                // Handle record addition directly in edit controller (no redirect)
                if (!isset($_POST['record'])) { // Check if it's an add record operation (not a zone update)
                    $result = $this->addRecord($zone_id);

                    // If the record was added successfully, clear the stored data
                    if ($result) {
                        unset($_SESSION['add_record_last_data']);
                        unset($_SESSION['add_record_error']);
                    } elseif (!$formData && isset($_SESSION['add_record_error'])) {
                        // Create form data from the session error data
                        $formData = array_merge($_SESSION['add_record_last_data'], $_SESSION['add_record_error']);
                    }
                } else {
                    // This is a zone update operation, handle as before
                    $this->saveRecords($zone_id, $zone_name);
                }
            } elseif (isset($_POST['record']) || isset($_POST['zone_comment'])) {
                // This is just a save operation without adding new records, or zone comment update
                $this->saveRecords($zone_id, $zone_name);
            }
        } elseif ($this->isPost() && isset($_POST['record']) && !isset($_POST['commit'])) {
            // max_input_vars truncated the POST and dropped the bottom save button; run
            // the save anyway so incomplete rows are skipped and the operator is warned.
            $this->validateCsrfToken();
            $this->saveRecords($zone_id, $zone_name);
        }

        // If we have stored validation error data from a previous request, use it
        if (!$formData && isset($_SESSION['add_record_last_data']) && isset($_SESSION['add_record_error'])) {
            $formData = array_merge($_SESSION['add_record_last_data'], $_SESSION['add_record_error']);
        }

        // Permission levels - use zone-aware checking for group permission support
        $perm_edit = $this->permissionService->getEditPermissionLevelForZone($this->db, $userId, $zone_id);
        $perm_meta_edit = $this->permissionService->getZoneMetaEditPermissionLevel($userId);
        $meta_edit = $perm_meta_edit == "all" || ($perm_meta_edit == "own" && $user_is_zone_owner == "1");

        if ($perm_view == "none" || $perm_view == "own" && $user_is_zone_owner == "0") {
            $this->showError(_("You do not have the permission to view this zone."));
        }

        if (!$this->zoneRepository->zoneIdExists($zone_id)) {
            $this->showError(_('There is no zone with this ID.'));
        }

        // Handle zone configuration changes
        if ($this->isPost() && $meta_edit) {
            // Change zone type
            $new_type = htmlspecialchars($_POST['newtype'] ?? '');
            if (isset($_POST['type_change']) && in_array($new_type, ZoneType::getTypes())) {
                $this->validateCsrfToken();
                $this->changeZoneType($new_type, $zone_id);
            }

            // Change slave master
            if (isset($_POST['slave_master_change'])) {
                $this->validateCsrfToken();
                $new_master = is_string($_POST['new_master'] ?? null) ? $_POST['new_master'] : '';
                if ($this->dnsRecord->changeZoneSlaveMaster($zone_id, $new_master)) {
                    $this->setMessage('edit', 'success', _('Slave master has been changed successfully.'));
                }
            }

            // Change template
            if (isset($_POST["template_change"])) {
                $this->validateCsrfToken();
                if (!isset($_POST['zone_template']) || "none" == $_POST['zone_template']) {
                    $new_zone_template = 0;
                } else {
                    $new_zone_template = $_POST['zone_template'];
                }
                $current_zone_template = $_POST['current_zone_template'] ?? 0;

                $zoneTemplateModel = new ZoneTemplate($this->db, $this->getConfig());
                if (!$zoneTemplateModel->canCurrentUserUseTemplate($new_zone_template)) {
                    $this->showError(_('Invalid or unexpected input given.'));
                    return;
                }

                if ($current_zone_template != $new_zone_template) {
                    $updated = $this->dnsRecord->updateZoneRecords(
                        $this->config->get('database', 'type', 'mysql'),
                        $this->config->get('dns', 'ttl', 86400),
                        $zone_id,
                        $new_zone_template
                    );
                    if ($updated) {
                        $this->setMessage('edit', 'success', _('Zone template has been changed successfully.'));
                    }
                }
            }
        }

        if (isset($_POST['sign_zone'])) {
            $this->validateCsrfToken();

            $dnssecProvider = DnssecProviderFactory::create($this->db, $this->getConfig());

            if (ZoneType::isReadOnly($this->zoneRepository->getDomainType($zone_id))) {
                // Front-signing a replicated zone breaks the chain of trust with the primary
                $this->setMessage('edit', 'error', _('This is a Secondary or Consumer zone; DNSSEC is managed at the primary server.'));
            } elseif (!$this->isDnssecSwitchedOn() || !$dnssecProvider->isDnssecEnabled()) {
                $this->setMessage('edit', 'error', _('DNSSEC is not enabled on the server.'));
            } elseif ($dnssecProvider->isZoneSecured($zone_name, $this->getConfig())) {
                // Check if zone is already secured
                $this->setMessage('edit', 'info', _('Zone is already signed with DNSSEC.'));
            } else {
                // Pre-flight zone validation before DNSSEC signing
                $zoneValidator = new ZoneValidationService($this->recordRepository);
                $validation = $zoneValidator->validateZoneForDnssec($zone_id, $zone_name);

                if (!$validation['valid']) {
                    // Show validation errors to user
                    $errorMsg = $zoneValidator->getFormattedErrorMessage($validation);
                    $this->setMessage('edit', 'error', $errorMsg);
                    $this->logger->warning('DNSSEC pre-flight validation failed for zone: {zone}', ['zone' => $zone_name]);
                } else {
                    // Validation passed - proceed with signing
                    // Update SOA serial before signing
                    $this->bumpSerialForDnssecChange($this->dnsRecord, $zone_id);

                    // Try to secure the zone
                    $result = $dnssecProvider->secureZone($zone_name);

                    if ($result) {
                        // Verify the zone is now secured
                        if ($dnssecProvider->isZoneSecured($zone_name, $this->getConfig())) {
                            $this->setMessage('edit', 'success', _('Zone has been signed successfully.'));
                            // Rectify zone to ensure consistency
                            $dnssecProvider->rectifyZone($zone_name);
                            (new AuditService($this->db))->logDnssecSignZone($zone_id, $zone_name);
                        } else {
                            $this->setMessage('edit', 'warning', _('Zone signing requested successfully, but verification failed. Check DNSSEC keys.'));
                            $this->logger->warning('DNSSEC signing verification failed for zone: {zone} - API returned success but zone not secured', ['zone' => $zone_name]);
                        }
                    } else {
                        $this->setMessage('edit', 'error', _('Failed to sign zone. Zone validation passed, but PowerDNS API returned an error. Check PowerDNS logs for details.'));
                        $this->logger->error('DNSSEC signing failed for zone: {zone}', ['zone' => $zone_name]);
                    }
                }
            }
        }

        if (isset($_POST['unsign_zone'])) {
            $this->validateCsrfToken();

            $dnssecProvider = DnssecProviderFactory::create($this->db, $this->getConfig());

            // Check if zone is secured before attempting to unsecure
            if (!$this->isDnssecSwitchedOn()) {
                $this->setMessage('edit', 'error', _('DNSSEC is not enabled on the server.'));
            } elseif (!$dnssecProvider->isZoneSecured($zone_name, $this->getConfig())) {
                $this->setMessage('edit', 'info', _('Zone is not currently signed with DNSSEC.'));
            } else {
                // Try to unsecure the zone
                $result = $dnssecProvider->unsecureZone($zone_name);

                if ($result) {
                    // Verify the zone is now unsecured
                    if (!$dnssecProvider->isZoneSecured($zone_name, $this->getConfig())) {
                        // Update SOA serial after unsigning
                        $this->bumpSerialForDnssecChange($this->dnsRecord, $zone_id);
                        $this->setMessage('edit', 'success', _('Zone has been unsigned successfully.'));
                    } else {
                        $this->setMessage('edit', 'warning', _('Zone unsigning requested successfully, but verification failed.'));
                        $this->logger->warning('DNSSEC unsigning verification failed for zone: {zone} - API returned success but zone still secured', ['zone' => $zone_name]);
                    }
                } else {
                    $this->setMessage('edit', 'error', _('Failed to unsign zone. Check PowerDNS logs for details.'));
                    $this->logger->error('DNSSEC unsigning failed for zone: {zone}', ['zone' => $zone_name]);
                }
            }
        }

        $domain_type = $this->zoneRepository->getDomainType($zone_id);
        $record_count = $this->dnsRecord->countZoneRecords($zone_id);
        $slave_master = $this->zoneRepository->getDomainSlaveMaster($zone_id);
        $types = ZoneType::getTypes();

        // Get zone templates
        $zone_templates = new ZoneTemplate($this->db, $this->getConfig());
        $zone_templates = $zone_templates->getListZoneTempl($userId);
        $zone_template_id = DnsRecord::getZoneTemplate($this->db, $zone_id);
        $zone_template_details = ZoneTemplate::getZoneTemplDetails($this->db, $zone_template_id);

        $zone_comment = '';
        $raw_zone_comment = $this->zoneRepository->getZoneComment($zone_id);
        if ($raw_zone_comment) {
            $zone_comment = htmlspecialchars($raw_zone_comment);
        }

        $zone_name_to_display = $this->zoneRepository->getDomainNameById($zone_id);
        if (str_starts_with($zone_name_to_display, "xn--")) {
            $idn_zone_name = DnsIdnService::toUtf8($zone_name_to_display);
        } else {
            $idn_zone_name = "";
        }
        // Get records via DnsDataService (supports both SQL and API backends)
        $dnsDataService = $this->createDnsDataService();
        $recordResult = $dnsDataService->getZoneRecords(
            $zone_id,
            $zone_name,
            (int)$row_start,
            $iface_rowamount,
            $record_sort_by,
            $sort_direction,
            $iface_record_comments,
            $searchTerm,
            $recordTypeFilter,
            $contentFilter
        );
        $records = $recordResult['records'];
        $total_filtered_count = $recordResult['total'];

        $soa_record = $this->dnsRecord->getSOARecord($zone_id);

        $isDnsSecEnabled = $this->config->get('dnssec', 'enabled', false);
        $dnssecProvider = DnssecProviderFactory::create($this->db, $this->getConfig());

        // Transform records for display using the RecordDisplayService
        $recordDisplayService = new RecordDisplayService($display_hostname_only);

        $displayRecords = [];
        if ($zone_name !== null) {
            $recordDisplayObjects = $recordDisplayService->transformRecords($records, $zone_name);
            // Convert to arrays for template compatibility
            $displayRecords = array_map(fn($recordDisplay) => $recordDisplay->toArray(), $recordDisplayObjects);
        } else {
            $displayRecords = $records;
        }

        $this->render('edit.html', [
            'zone_id' => $zone_id,
            'zone_name' => $zone_name,
            'zone_name_to_display' => $zone_name_to_display,
            'idn_zone_name' => $idn_zone_name,
            'zone_comment' => $zone_comment,
            'domain_type' => $domain_type,
            'slave_master' => $slave_master,
            'zone_types' => $types,
            'zone_templates' => $zone_templates,
            'zone_template_id' => $zone_template_id,
            'zone_template_details' => $zone_template_details,
            'record_count' => $record_count,
            'filtered_record_count' => $total_filtered_count,
            'records' => $displayRecords,
            'perm_view' => $perm_view,
            'perm_edit' => $perm_edit,
            'perm_meta_edit' => $perm_meta_edit,
            'meta_edit' => $meta_edit,
            'perm_zone_templ_add' => $this->permissionService->canAddZoneTemplates($userId),
            'perm_is_godlike' => $this->permissionService->isAdmin($userId),
            'dblog_use' => $this->config->get('logging', 'database_enabled', false),
            'perm_view_zone_own' => UserManager::verifyPermission($this->db, 'zone_content_view_own'),
            'perm_view_zone_other' => UserManager::verifyPermission($this->db, 'zone_content_view_others'),
            'user_is_zone_owner' => $user_is_zone_owner,
            'row_start' => $row_start,
            'row_amount' => $iface_rowamount,
            'record_sort_by' => $record_sort_by,
            'sort_direction' => $sort_direction,
            'pagination' => $this->createAndPresentPagination($total_filtered_count, $iface_rowamount, $zone_id, $paginationService),
            'pdnssec_use' => $isDnsSecEnabled,
            'is_read_only_zone' => ZoneType::isReadOnly($domain_type),
            'is_secured' => $zone_name !== null && $dnssecProvider->isZoneSecured($zone_name, $this->getConfig()),
            'session_userid' => $this->userContextService->getLoggedInUserId(),
            'dns_ttl' => $defaultTtl,
            'default_ttl' => $this->reverseTtlResolver->getForwardTtl(),
            'ptr_default_ttl' => $this->reverseTtlResolver->getConfiguredReverseTtl(),
            'is_reverse_zone' => $isReverseZone,
            'record_types' => $isReverseZone
                ? $this->recordTypeService->getReverseZoneTypes($isDnsSecEnabled, $this->getRecordTypeCapabilities())
                : $this->recordTypeService->getDomainZoneTypes($isDnsSecEnabled, $this->getRecordTypeCapabilities()),
            'iface_add_reverse_record' => $this->config->get('interface', 'add_reverse_record', true),
            'iface_add_domain_record' => $this->config->get('interface', 'add_domain_record', true),
            'iface_edit_show_id' => $iface_show_id,
            'iface_show_add_record_form' => $iface_show_add_record_form,
            'iface_show_record_edit_button' => $iface_show_record_edit_button,
            'iface_show_record_delete_button' => $iface_show_record_delete_button,
            'iface_edit_add_record_top' => $iface_edit_add_record_top,
            'iface_edit_save_changes_top' => $iface_edit_save_changes_top,
            'iface_record_comments' => $iface_record_comments,
            'iface_zone_comments' => $iface_zone_comments,
            'serial' => DnsRecord::getSOASerial($soa_record),
            'file_version' => time(),
            'whois_actions' => $this->getWhoisActions($zone_id),
            'rdap_actions' => $this->getRdapActions($zone_id),
            'form_token' => $formToken,
            'form_data' => $formData,
            'search_term' => $searchTerm,
            'record_type_filter' => $recordTypeFilter,
            'content_filter' => $contentFilter,
            'display_hostname_only' => $display_hostname_only,
            'dns_wizard_actions' => $this->getDnsWizardActions($zone_id),
            'export_formats' => $this->getExportFormats($zone_id),
            'import_enabled' => $this->isImportEnabled(),
        ]);
    }

    private function createAndPresentPagination(int $totalItems, int $itemsPerPage, int $id, PaginationService $paginationService): string
    {
        $httpParameters = new HttpPaginationParameters();
        $currentPage = $httpParameters->getCurrentPage();

        $pagination = $paginationService->createPagination($totalItems, $itemsPerPage, $currentPage);

        // Build base URL with any active filters
        $baseUrlPrefix = $this->config->get('interface', 'base_url_prefix', '');
        $baseUrl = $baseUrlPrefix . '/zones/' . $id . '/edit?start={PageNumber}';

        // Add filters to pagination links if they exist
        if (isset($_GET['search']) && !empty($_GET['search'])) {
            $baseUrl .= '&search=' . urlencode($_GET['search']);
        }
        if (isset($_GET['record_type']) && !empty($_GET['record_type'])) {
            $baseUrl .= '&record_type=' . urlencode($_GET['record_type']);
        }
        if (isset($_GET['content']) && !empty($_GET['content'])) {
            $baseUrl .= '&content=' . urlencode($_GET['content']);
        }

        $presenter = new PaginationPresenter($pagination, $baseUrl);

        return $presenter->present();
    }

    public function getSortBy(string $name, array $allowedValues): string
    {
        $sortOrder = 'name';

        foreach ([$_GET, $_POST, $_SESSION] as $source) {
            if (isset($source[$name]) && in_array($source[$name], $allowedValues)) {
                $sortOrder = $source[$name];
                $_SESSION[$name] = $source[$name];
                break;
            }
        }

        return $sortOrder;
    }

    private function getSortDirection(string $name): string
    {
        $sortDirection = 'ASC';

        foreach ([$_GET, $_POST, $_SESSION] as $source) {
            if (isset($source[$name]) && in_array($source[$name], ['ASC', 'DESC'])) {
                $sortDirection = $source[$name];
                $_SESSION[$name] = $source[$name];
                break;
            }
        }

        return $sortDirection;
    }

    /**
     * Converting a zone is equivalent to creating one of the target type.
     */
    public function changeZoneType(string $new_type, int $zone_id): void
    {
        $userId = (int)$this->userContextService->getLoggedInUserId();
        $required = $new_type === ZoneType::SLAVE ? 'zone_slave_add' : 'zone_master_add';
        if (!$this->permissionService->hasPermission($userId, $required)) {
            $this->setMessage('edit', 'error', _('You do not have the permission to edit this zone.'));
            return;
        }

        if ($this->dnsRecord->changeZoneType($new_type, $zone_id)) {
            $this->setMessage('edit', 'success', _('Zone type has been changed successfully.'));
        }
    }

    public function saveRecords(int $zone_id, string $zone_name): void
    {
        // The page gate only proves view access; records are re-checked per row
        // but the zone comment write and the SOA serial bump are not.
        $userId = (int)$this->userContextService->getLoggedInUserId();
        $perm_edit = $this->permissionService->getEditPermissionLevelForZone($this->db, $userId, $zone_id);
        $user_is_zone_owner = UserManager::verifyUserIsOwnerZoneId($this->db, $zone_id);
        if (!($perm_edit === 'all' || (($perm_edit === 'own' || $perm_edit === 'own_as_client') && $user_is_zone_owner))) {
            $this->setMessage('edit', 'error', _('You do not have the permission to edit this zone.'));
            return;
        }

        $error = false;
        $one_record_changed = false;
        $serial_mismatch = false;
        $serialBefore = SOARecordManager::getSOASerial($this->dnsRecord->getSOARecord($zone_id));

        // A truncated POST (max_input_vars) drops the form's trailing fields, so the
        // zone comment must not be processed either - it would be saved as empty.
        $records_truncated = isset($_POST['record']) && !isset($_POST['form_complete']);

        if (isset($_POST['record'])) {
            $soa_record = $this->dnsRecord->getSOARecord($zone_id);
            $current_serial = DnsRecord::getSOASerial($soa_record);

            if ($this->isSerialMismatch($current_serial)) {
                $serial_mismatch = true;
            } else {
                $showRecordComments = $this->config->get('interface', 'show_record_comments', false);
                $hostnameValidator = new HostnameValidator($this->config);
                foreach ($_POST['record'] as &$record) {
                    // Rows end with a hidden _complete marker; max_input_vars truncation
                    // drops it, so skip such rows and flag the partial save.
                    if (!isset($record['_complete'])) {
                        $records_truncated = true;
                        continue;
                    }
                    unset($record['_complete']);

                    // Normalize record name to full FQDN (always, regardless of display setting)
                    // This converts @ to zone apex and ensures proper zone suffix
                    if (isset($record['name'])) {
                        $record['name'] = DnsHelper::restoreZoneSuffix($record['name'], $zone_name);
                    }

                    $log = new RecordLog($this->db, $this->getConfig());

                    if (isset($record['disabled']) && $record['disabled'] == 'on') {
                        $record["disabled"] = 1;
                    } else {
                        $record["disabled"] = 0;
                    }

                    $comment = '';
                    if ($showRecordComments) {
                        $recordComment = $this->recordCommentService->findCommentByRecordId(RecordIdHelper::normalizeId($record['rid']));
                        if ($recordComment === null) {
                            $recordComment = $this->recordCommentService->findComment($zone_id, $record['name'], $record['type']);
                        }
                        $comment = $recordComment ? $recordComment->getComment() : '';
                    }

                    $log->logPrior($record['rid'], $record['zid'], $comment);

                    if (!$log->hasChanged($record)) {
                        continue;
                    } else {
                        $one_record_changed = true;
                    }

                    // Uppercased after the change check, so an untouched lowercase row is not rewritten
                    $record['type'] = strtoupper(trim((string)$record['type']));
                    $carriedComment = null;
                    $newName = '';
                    $apiBackend = DnsBackendProviderFactory::isApiBackend($this->getConfig());
                    // Read before the write: in API mode the id no longer resolves after a rename
                    $stored = $showRecordComments && $apiBackend ? null : $this->recordRepository->getRecordFromId($record['rid']);
                    if (!$showRecordComments && $stored !== null && (int)$stored['domain_id'] === $zone_id) {
                        $newName = $hostnameValidator->normalizeRecordName((string)$record['name'], $zone_name);
                        $carriedComment = $this->recordCommentService->commentToCarry($zone_id, RecordIdHelper::normalizeId($record['rid']), (string)$stored['name'], (string)$stored['type'], $newName, $record['type']);
                    }
                    $edit_record = $this->dnsRecord->editRecord($record, $showRecordComments ? [
                        'content' => (string)($record['comment'] ?? ''),
                        'account' => $this->userContextService->getLoggedInUsername() ?? '',
                    ] : null);
                    if (false === $edit_record) {
                        $error = true;
                    } else {
                        $log->logAfter($record['rid'], $record);
                        $log->write();

                        if ($carriedComment !== null) {
                            $this->recordCommentService->carryCommentOnRename(
                                $this->createDnsBackendProvider(),
                                $zone_id,
                                RecordIdHelper::normalizeId($record['rid']),
                                (string)$stored['name'],
                                (string)$stored['type'],
                                $newName,
                                $record['type'],
                                $carriedComment,
                                $this->userContextService->getLoggedInUsername()
                            );
                        }

                        if ($showRecordComments) {
                            // Use per-record comment (linked by record ID via record_comment_links table)
                            $saved = $this->recordCommentService->updateCommentForRecord(
                                $zone_id,
                                $record['name'],
                                $record['type'],
                                $record['comment'] ?? '',
                                RecordIdHelper::normalizeId($record['rid']),
                                $this->userContextService->getLoggedInUsername()
                            );
                            if (!$apiBackend && $stored !== null && (int)$stored['domain_id'] === $zone_id && ($saved !== null || ($record['comment'] ?? '') === '')) {
                                $this->recordCommentService->deleteLeftoverComment($this->recordRepository, $zone_id, (string)$stored['name'], (string)$stored['type']);
                            }

                            if ($this->config->get('misc', 'record_comments_sync')) {
                                $this->commentSyncService->updateRelatedRecordComments(
                                    $this->dnsRecord,
                                    $record,
                                    $record['comment'] ?? '',
                                    $this->userContextService->getLoggedInUsername()
                                );
                            }
                        }
                    }
                }

                if ($records_truncated) {
                    $this->setMessage('edit', 'warn', _('Some records were not saved because the form exceeded the server limit on the number of fields. Ask your administrator to increase the PHP "max_input_vars" setting.'));
                }
            }
        }

        if (!$records_truncated && $this->config->get('interface', 'show_zone_comments', true)) {
            $one_record_changed = $this->processZoneComment($zone_id, $this->dnsRecord, $one_record_changed);
        }

        // A truncated save that changed nothing keeps the SOA serial untouched and
        // reports only the truncation warning, not a success message.
        if ($records_truncated && !$one_record_changed && !$error && !$serial_mismatch) {
            return;
        }

        $this->finalizeSave($error, $serial_mismatch, $this->dnsRecord, $zone_id, $one_record_changed, $zone_name, $serialBefore);
    }


    private function getDnsWizardActions(int $zone_id): array
    {
        $isAdmin = UserManager::verifyPermission($this->db, 'user_is_ueberuser');
        $registry = new ModuleRegistry($this->config);
        $registry->loadModules();
        return $registry->getCapabilityData('dns_wizard', ['zone_id' => $zone_id], $isAdmin);
    }

    private function getWhoisActions(int $zone_id): array
    {
        $isAdmin = UserManager::verifyPermission($this->db, 'user_is_ueberuser');
        $registry = new ModuleRegistry($this->config);
        $registry->loadModules();
        return $registry->getCapabilityData('whois_lookup', ['zone_id' => $zone_id], $isAdmin);
    }

    private function getRdapActions(int $zone_id): array
    {
        $isAdmin = UserManager::verifyPermission($this->db, 'user_is_ueberuser');
        $registry = new ModuleRegistry($this->config);
        $registry->loadModules();
        return $registry->getCapabilityData('rdap_lookup', ['zone_id' => $zone_id], $isAdmin);
    }

    private function getExportFormats(int $zone_id): array
    {
        $registry = new ModuleRegistry($this->config);
        $registry->loadModules();
        return $registry->getCapabilityData('zone_export', ['zone_id' => $zone_id]);
    }

    private function isImportEnabled(): bool
    {
        $registry = new ModuleRegistry($this->config);
        $registry->loadModules();
        foreach ($registry->getEnabledModules() as $module) {
            if (in_array('zone_import', $module->getCapabilities(), true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if the serial is mismatched
     *
     * @param string $current_serial
     * @return bool
     */
    public function isSerialMismatch(string $current_serial): bool
    {
        return isset($_POST['serial']) && $_POST['serial'] != $current_serial;
    }

    /**
     * Process zone comment
     *
     * @param int $zone_id
     * @param DnsRecord $dnsRecord
     * @param bool $one_record_changed
     * @return bool
     */
    public function processZoneComment(int $zone_id, DnsRecord $dnsRecord, bool $one_record_changed): bool
    {
        $raw_zone_comment = $this->zoneRepository->getZoneComment($zone_id);
        $zone_comment = $_POST['zone_comment'] ?? '';
        if ($raw_zone_comment != $zone_comment) {
            $this->zoneRepository->updateZoneComment($zone_id, $zone_comment);
            $one_record_changed = true;
        }
        return $one_record_changed;
    }

    /**
     * Finalize save
     *
     * @param bool $error
     * @param bool $serial_mismatch
     * @param DnsRecord $dnsRecord
     * @param int $zone_id
     * @param bool $one_record_changed
     * @param string $zone_name
     * @param string|null $serialBefore The serial before the save wrote anything; the API backend
     *                                  bumps it for every RRset it is sent, so a serial that already
     *                                  moved is not bumped again. Null when unknown.
     * @return void
     */
    public function finalizeSave(bool $error, bool $serial_mismatch, DnsRecord $dnsRecord, int $zone_id, bool $one_record_changed, string $zone_name, ?string $serialBefore = null): void
    {
        if ($error === false) {
            $experimental_edit_conflict_resolution = $this->config->get('misc', 'edit_conflict_resolution', 'last_writer_wins');
            if ($serial_mismatch && $experimental_edit_conflict_resolution == 'only_latest_version') {
                $this->setMessage('edit', 'warn', (_('Request has expired, please try again.')));
            } else {
                $rrsetWritten = $serialBefore === null
                    || SOARecordManager::getSOASerial($dnsRecord->getSOARecord($zone_id)) !== $serialBefore;
                $dnsRecord->updateSOASerial($zone_id, $rrsetWritten);

                if ($one_record_changed) {
                    $this->setMessage('edit', 'success', _('Zone has been updated successfully.'));
                } else {
                    $this->setMessage('edit', 'info', (_('Zone saved successfully. No record changes were made, but SOA serial was incremented.')));
                }

                if ($this->config->get('dnssec', 'enabled', false)) {
                    $dnssecProvider = DnssecProviderFactory::create($this->db, $this->getConfig());
                    DnssecProviderFactory::rectifyWrittenZone($dnssecProvider, $this->getConfig(), $zone_name);
                }
            }
        } else {
            $this->setMessage('edit', 'error', _('Zone has not been updated successfully.'));
        }
    }

    /**
     * Handle adding a new record directly from the edit page
     *
     * @param int $zone_id The ID of the zone
     * @return bool True if record was added successfully, false otherwise
     */
    private function addRecord(int $zone_id): bool
    {
        // The page gate only proves view access; adding a record needs edit
        // rights on a writable zone, as the add-record page already enforces.
        $userId = (int)$this->userContextService->getLoggedInUserId();
        $perm_edit = $this->permissionService->getEditPermissionLevelForZone($this->db, $userId, $zone_id);
        $user_is_zone_owner = UserManager::verifyUserIsOwnerZoneId($this->db, $zone_id);
        if (
            $this->dnsRecord->getDomainType($zone_id) == "SLAVE"
            || !($perm_edit === 'all' || (($perm_edit === 'own' || $perm_edit === 'own_as_client') && $user_is_zone_owner))
        ) {
            $this->setMessage('edit', 'error', _('You do not have the permission to add a record to this zone.'));
            return false;
        }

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

        if (!$this->doValidateRequest($_POST)) {
            // Store validation error directly in session
            $_SESSION['add_record_error'] = [
                'error' => true,
                'errorMessage' => _('Please provide all required fields.'),
                'fieldError' => isset($_POST['content']) && !empty($_POST['content']) ? 'type' : 'content'
            ];

            // Don't call showFirstValidationError as it would redirect
            // We've already stored the form data for displaying error later
            return false;
        }

        $name = $_POST['name'] ?? '';
        $content = $_POST['content'];
        $type = $_POST['type'];
        $prio = isset($_POST['prio']) && $_POST['prio'] !== '' ? (int)$_POST['prio'] : 0;
        $comment = $_POST['comment'] ?? '';

        // Normalize record name to full FQDN (always, regardless of display setting)
        // This converts @ to zone apex and ensures proper zone suffix
        $zone_name_for_record = $this->zoneRepository->getDomainNameById($zone_id);
        if ($zone_name_for_record === null) {
            $_SESSION['add_record_error'] = [
                'error' => true,
                'errorMessage' => _('Zone not found.'),
                'fieldError' => ''
            ];
            return false;
        }
        $isReverseZone = DnsHelper::isReverseZone($zone_name_for_record);
        $ttl = isset($_POST['ttl']) && $_POST['ttl'] !== '' ? (int)$_POST['ttl'] : $this->reverseTtlResolver->resolveTtlForType($type, $isReverseZone);
        $name = DnsHelper::restoreZoneSuffix($name, $zone_name_for_record);

        try {
            if (!$this->createRecord($zone_id, $name, $type, $content, $ttl, $prio, $comment)) {
                // Get system errors that were generated during validation
                $systemErrors = $this->getSystemErrors();
                $errorMessage = !empty($systemErrors) ? end($systemErrors) :
                    _('This record was not valid and could not be added. It may already exist or contain invalid data.');

                // Determine which field has an error
                $fieldWithError = $this->determineFieldWithError($errorMessage);

                // Store validation error directly in session
                $_SESSION['add_record_error'] = [
                    'error' => true,
                    'errorMessage' => $errorMessage,
                    'fieldError' => $fieldWithError
                ];
                return false;
            }
        } catch (Exception $e) {
            // Handle exceptions from the validation process
            $errorMessage = $e->getMessage();
            $fieldWithError = $this->determineFieldWithError($errorMessage);

            // Store validation error directly in session
            $_SESSION['add_record_error'] = [
                'error' => true,
                'errorMessage' => $errorMessage,
                'fieldError' => $fieldWithError
            ];
            return false;
        }

        // Clear session data when record is successfully created
        unset($_SESSION['add_record_last_data']);
        unset($_SESSION['add_record_error']);

        // Clear form data if it exists in the session
        if (isset($_POST['form_token'])) {
            $this->formStateService->clearFormData($_POST['form_token']);
        }

        if (isset($_POST['reverse'])) {
            // When dns.ttl_reverse is configured it always wins for the auto-created PTR;
            // when unset, the PTR inherits the forward record's TTL (historical behavior).
            $ptrTtl = $this->reverseTtlResolver->resolvePtrTtl($ttl);
            $reverseResult = $this->createReverseRecord($name, $type, $content, $zone_id, $ptrTtl, $prio, $comment);

            if ($reverseResult && isset($reverseResult['success']) && $reverseResult['success']) {
                $message = _('Record successfully added. A matching PTR record was also created.');
                $this->setMessage('edit', 'success', $message);
            } elseif ($reverseResult && isset($reverseResult['success']) && !$reverseResult['success'] && isset($reverseResult['message'])) {
                // Reverse record creation failed with a specific message
                $message = _('Record successfully added, but PTR record creation failed: ') . $reverseResult['message'];
                $this->setMessage('edit', 'warning', $message);
            } else {
                // Reverse record creation failed without a specific message
                $this->setMessage('edit', 'success', _('The record was successfully added, but PTR record creation failed.'));
            }
        } elseif (isset($_POST['create_domain_record'])) {
            // Strip zone suffix for PTR record processing - DomainRecordCreator expects relative hostname
            $relativeHostname = DnsHelper::stripZoneSuffix($name, $zone_name_for_record);
            $domainRecord = $this->createDomainRecord($relativeHostname, $type, $content, $zone_id, $comment);
            $message = $domainRecord ? _('Record successfully added. A matching A record was also created.') : _('The record was successfully added.');
            $this->setMessage('edit', 'success', $message);
        } else {
            $this->setMessage('edit', 'success', _('The record was successfully added.'));
        }

        return true;
    }

    /**
     * Create a new record
     *
     * @param int $zone_id Zone ID
     * @param string $name Record name
     * @param string $type Record type
     * @param string $content Record content
     * @param int $ttl TTL value
     * @param int $prio Priority value
     * @param string $comment Record comment
     * @return bool True if record was created successfully
     */
    private function createRecord(int $zone_id, $name, $type, $content, $ttl, $prio, $comment): bool
    {
        return $this->recordManager->createRecord(
            $zone_id,
            $name,
            $type,
            $content,
            $ttl,
            $prio,
            $comment,
            $this->userContextService->getLoggedInUsername(),
            $this->ipAddressRetriever->getClientIp()
        );
    }

    /**
     * Create a reverse record
     *
     * @param string $name Record name
     * @param string $type Record type
     * @param string $content Record content
     * @param string|int $zone_id Zone ID
     * @param int $ttl TTL value
     * @param int $prio Priority value
     * @param string $comment Record comment
     * @return array Result array with success status and message
     */
    private function createReverseRecord($name, $type, $content, $zone_id, $ttl, $prio, string $comment): array
    {
        $result = $this->reverseRecordCreator->createReverseRecord(
            $name,
            $type,
            $content,
            $zone_id,
            $ttl,
            $prio,
            $comment,
            $this->userContextService->getLoggedInUsername()
        );

        if (!empty($result['success'])) {
            $this->recordManager->syncCompanionComment((int)$zone_id, $name, $type, $content, $comment, $this->userContextService->getLoggedInUsername());
        }

        return $result;
    }

    /**
     * Create a domain record
     *
     * @param string $name Record name
     * @param string $type Record type
     * @param string $content Record content
     * @param string|int $zone_id Zone ID
     * @param string $comment Record comment
     * @return bool True if domain record was created successfully
     */
    private function createDomainRecord(string $name, string $type, string $content, $zone_id, string $comment): bool
    {
        $result = $this->domainRecordCreator->addDomainRecord(
            $name,
            $type,
            $content,
            $zone_id,
            $comment,
            $this->userContextService->getLoggedInUsername()
        );

        if ($result['success']) {
            $this->recordManager->syncCompanionComment((int)$zone_id, $name, $type, $content, $comment, $this->userContextService->getLoggedInUsername());
            return true;
        } else {
            $this->setMessage('edit', 'error', $result['message']);
            return false;
        }
    }

    /**
     * Determine which field has an error based on the error message
     *
     * @param string $errorMessage The error message
     * @return string The name of the field with an error
     */
    private function determineFieldWithError(string $errorMessage): string
    {
        $lowerError = strtolower($errorMessage);

        // Check for specific field mentions in the error message
        if (strpos($lowerError, 'name') !== false && strpos($lowerError, 'invalid') !== false) {
            return 'name';
        } elseif (
            strpos($lowerError, 'content') !== false ||
                 strpos($lowerError, 'value') !== false ||
                 strpos($lowerError, 'address') !== false ||
                 strpos($lowerError, 'hostname') !== false
        ) {
            return 'content';
        } elseif (strpos($lowerError, 'ttl') !== false) {
            return 'ttl';
        } elseif (strpos($lowerError, 'prio') !== false || strpos($lowerError, 'priority') !== false) {
            return 'prio';
        } elseif (strpos($lowerError, 'already exists') !== false) {
            return 'name-content-duplicate';
        }

        // Default to content field as that's the most common error source
        return 'content';
    }

    /**
     * Clear form data from session if zone has changed
     *
     * @param int $currentZoneId The current zone ID being viewed
     * @return void
     */
    private function clearFormDataOnZoneChange(int $currentZoneId): void
    {
        // Check if we have a previously stored zone ID in session for form data
        if (isset($_SESSION['add_record_zone_id']) && $_SESSION['add_record_zone_id'] != $currentZoneId) {
            // Zone has changed, clear the form data and error information
            unset($_SESSION['add_record_last_data']);
            unset($_SESSION['add_record_error']);
            unset($_SESSION['add_record_zone_id']);
        }

        // Store the current zone ID for future comparisons
        $_SESSION['add_record_zone_id'] = $currentZoneId;
    }
}
