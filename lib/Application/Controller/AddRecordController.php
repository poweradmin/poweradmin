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
 * Script that handles request to add new records to existing zone
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Exception;
use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Application\Service\RecordManagerService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Service\RecordTypeService;
use Poweradmin\Domain\Service\DnsIdnService;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\DomainRecordCreator;
use Poweradmin\Domain\Service\FormStateService;
use Poweradmin\Domain\Service\ReverseRecordCreator;
use Poweradmin\Domain\Service\ReverseTtlResolver;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Symfony\Component\Validator\Constraints as Assert;
use Poweradmin\Domain\Enum\AccessScope;

class AddRecordController extends BaseController
{
    /** Most rows the form offers; at up to 8 fields each, the form stays under PHP's default max_input_vars of 1000. */
    public const MAX_ROWS = 100;

    private LegacyLogger $auditLogger;
    private IpAddressRetriever $ipAddressRetriever;
    private DomainRepositoryInterface $domainRepository;
    private DomainRecordCreator $domainRecordCreator;
    private ReverseRecordCreator $reverseRecordCreator;
    private RecordManagerService $recordManager;
    private RecordTypeService $recordTypeService;
    private FormStateService $formStateService;
    private UserContextService $userContextService;
    private ReverseTtlResolver $reverseTtlResolver;
    private Request $request;

    public function __construct(array $request)
    {
        parent::__construct($request);

        $this->request = new Request();
        $this->auditLogger = new LegacyLogger($this->db);
        $this->ipAddressRetriever = new IpAddressRetriever($_SERVER);
        $this->formStateService = new FormStateService();

        $backendProvider = $this->createDnsBackendProvider();
        $repositoryFactory = $this->getRepositoryFactory($backendProvider);
        $recordCommentRepository = $repositoryFactory->createRecordCommentRepository();
        $recordCommentService = new RecordCommentService($recordCommentRepository);
        $this->domainRepository = $repositoryFactory->createDomainRepository();
        $dnsRecordManager = $this->createRecordManager();

        $this->recordManager = new RecordManagerService(
            $this->db,
            $this->domainRepository,
            $dnsRecordManager,
            $recordCommentService,
            $this->auditLogger,
            $this->getConfig(),
            $backendProvider
        );

        $this->recordTypeService = new RecordTypeService($this->getConfig());
        $this->reverseTtlResolver = $this->createReverseTtlResolver();

        $this->domainRecordCreator = new DomainRecordCreator(
            $this->getConfig(),
            $this->domainRepository,
            $dnsRecordManager,
            null,
            $this->reverseTtlResolver,
        );

        $this->reverseRecordCreator = new ReverseRecordCreator(
            $this->db,
            $this->getConfig(),
            $this->auditLogger,
            $this->domainRepository,
            $dnsRecordManager,
            $recordCommentService,
            $this->createDnsBackendProvider()
        );

        $this->userContextService = new UserContextService();
    }

    public function run(): void
    {
        $this->checkId();

        $perm_edit = Permission::getEditPermission($this->db);
        $zone_id = (int)$this->getSafeRequestValue('zone_id');
        $zone_type = $this->domainRepository->getDomainType($zone_id);
        $user_is_zone_owner = $this->isZoneOwner($zone_id);

        $this->checkCondition(ZoneType::isReadOnly($zone_type)
            || $perm_edit == "none"
            || AccessScope::fromString($perm_edit)->isOwnedOnly()
            && !$user_is_zone_owner, _("You do not have the permission to add a record to this zone."));

        if ($this->isPost()) {
            $this->validateCsrfToken();

            if ($this->request->getPostParam('multi_record_mode') !== null && is_array($this->request->getPostParam('records'))) {
                $this->addMultipleRecords();
            } else {
                $this->addRecord();
            }
        }
        $this->showForm();
    }

    private function addRecord(): void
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

        // Optional fields won't be validated if they're empty due to the filter in BaseController

        $this->setValidationConstraints($constraints);

        $postParams = $this->request->getPostParams();
        if (!$this->doValidateRequest($postParams)) {
            $this->showFirstValidationError($postParams);
        }

        $name = $this->request->getPostParam('name', '');
        $content = $this->request->getPostParam('content');
        $type = $this->request->getPostParam('type');
        $prio = $this->request->getPostParam('prio');
        $prio = $prio !== null && $prio !== '' ? (int)$prio : 0;
        $comment = $this->request->getPostParam('comment', '');
        $zone_id = (int)$this->getSafeRequestValue('zone_id');

        $zone_name = $this->domainRepository->getDomainNameById($zone_id);
        if ($zone_name === null) {
            $this->showError(_('Zone not found.'));
            return;
        }
        $isReverseZone = DnsHelper::isReverseZoneName($zone_name);
        $ttl = $this->request->getPostParam('ttl');
        $ttl = $ttl !== null && $ttl !== '' ? (int)$ttl : $this->reverseTtlResolver->resolveTtlForType($type, $isReverseZone);

        // Convert IDN record name and content to punycode
        $name = DnsIdnService::toPunycode($name);
        $content = DnsIdnService::convertContentToPunycode($type, $content);

        // Normalize record name to full FQDN (always, regardless of display setting)
        // This converts @ to zone apex and ensures proper zone suffix
        $name = DnsHelper::restoreZoneSuffix($name, $zone_name);

        try {
            if (!$this->createRecord($zone_id, $name, $type, $content, $ttl, $prio, $comment)) {
                // Get system errors that were generated during validation
                $systemErrors = $this->getSystemErrors();
                $errorMessage = !empty($systemErrors) ? end($systemErrors) :
                    _('This record was not valid and could not be added. It may already exist or contain invalid data.');

                // Determine which field has an error
                $fieldWithError = $this->determineFieldWithError($errorMessage);

                // Generate a form ID and store the invalid form data with validation error
                $formId = $this->formStateService->generateFormId('add_record');
                $formData = [
                    'name' => $name,
                    'content' => $content,
                    'type' => $type,
                    'prio' => $prio,
                    'ttl' => $ttl,
                    'comment' => $comment,
                    'error' => true,
                    'errorMessage' => $errorMessage,
                    'fieldError' => $fieldWithError
                ];
                $this->formStateService->saveFormData($formId, $formData);

                $this->redirect('/zones/' . $zone_id . '/records/add?form_id=' . $formId);
                return;
            }
        } catch (Exception $e) {
            // Handle exceptions from the validation process
            $errorMessage = $e->getMessage();
            $fieldWithError = $this->determineFieldWithError($errorMessage);

            $formId = $this->formStateService->generateFormId('add_record');
            $formData = [
                'name' => $name,
                'content' => $content,
                'type' => $type,
                'prio' => $prio,
                'ttl' => $ttl,
                'comment' => $comment,
                'error' => true,
                'errorMessage' => $errorMessage,
                'fieldError' => $fieldWithError
            ];
            $this->formStateService->saveFormData($formId, $formData);

            $this->redirect('/zones/' . $zone_id . '/records/add?form_id=' . $formId);
            return;
        }

        // Clear form data if it exists in the session
        $formToken = $this->request->getPostParam('form_token');
        if ($formToken !== null) {
            $this->formStateService->clearFormData($formToken);
        }

        if ($this->request->getPostParam('reverse') !== null) {
            // When dns.ttl_reverse is configured it always wins for the auto-created PTR;
            // when unset, the PTR inherits the forward record's TTL (historical behavior).
            $ptrTtl = $this->reverseTtlResolver->resolvePtrTtl($ttl);
            $reverseResult = $this->createReverseRecord($name, $type, $content, $zone_id, $ptrTtl, $prio, $comment);

            if ($reverseResult && isset($reverseResult['success']) && $reverseResult['success']) {
                // Check if this is a warning (duplicate PTR exists for different hostname)
                if (isset($reverseResult['type']) && $reverseResult['type'] === 'warning') {
                    $message = _('Record successfully added.') . ' ' . $reverseResult['message'];
                    $this->setMessage('edit', 'warning', $message);
                } else {
                    $message = _('Record successfully added. A matching PTR record was also created.');
                    $this->setMessage('edit', 'success', $message);
                }
            } elseif ($reverseResult && isset($reverseResult['success'], $reverseResult['message'])) {
                // Reverse record creation failed with a specific message
                $message = _('Record successfully added, but PTR record creation failed: ') . $reverseResult['message'];
                $this->setMessage('edit', 'warning', $message);
            } else {
                // Reverse record creation failed without a specific message
                $this->setMessage('edit', 'success', _('The record was successfully added, but PTR record creation failed.'));
            }
        } elseif ($this->request->getPostParam('create_domain_record') !== null) {
            $domainRecord = $this->createDomainRecord($name, $type, $content, $zone_id, $comment);
            $message = $domainRecord ? _('Record successfully added. A matching A record was also created.') : _('The record was successfully added.');
            $this->setMessage('edit', 'success', $message);
        } else {
            $this->setMessage('edit', 'success', _('The record was successfully added.'));
        }

        // Redirect back to zone edit page
        $this->redirect('/zones/' . $zone_id . '/edit');
    }

    private function showForm(): void
    {
        $zone_id = (int)$this->getSafeRequestValue('zone_id');
        $zone_name = $this->domainRepository->getDomainNameById($zone_id);
        if ($zone_name === null) {
            $this->showError(_('Zone not found.'));
            return;
        }
        $isReverseZone = DnsHelper::isReverseZoneName($zone_name);

        // Pre-fill with the plain dns.ttl; JS updateTtlForType() swaps in dns.ttl_reverse
        // when the user selects PTR on a reverse zone, keeping the form consistent with
        // what the backend will actually persist.
        $ttl = $this->reverseTtlResolver->getForwardTtl();
        $isDnsSecEnabled = $this->config->get('dnssec', 'enabled', false);

        $idn_zone_name = DnsIdnService::toIdnAlias($zone_name);

        // Retrieve form state data from session (e.g. after validation error redirect)
        $formData = null;
        $formId = $this->request->getQueryParam('form_id');
        if ($formId) {
            $formData = $this->formStateService->getFormData($formId);
            // Report a refused add through the shared message area of this request
            if (!empty($formData['error']) && isset($formData['errorMessage']) && $formData['errorMessage'] !== '') {
                $this->addSystemMessage('error', (string)$formData['errorMessage']);
            }
        }

        // Build saved_records array for multi-row restore
        $savedRecords = [];
        if ($formData && isset($formData['saved_records']) && is_array($formData['saved_records'])) {
            $savedRecords = $formData['saved_records'];
        }

        $offeredTypes = $isReverseZone
            ? $this->recordTypeService->getReverseZoneTypes($isDnsSecEnabled, $this->getRecordTypeCapabilities(), false)
            : $this->recordTypeService->getDomainZoneTypes($isDnsSecEnabled, $this->getRecordTypeCapabilities(), false);

        // Offer only what this caller may actually submit, so a restricted type is not
        // presented and then refused on save. Subzone NS holders keep NS; the apex is refused on save.
        $permEdit = Permission::getEditPermission($this->db);
        $canEditSubzoneNs = $this->hasPermission(Permission::PERM_EDIT_NS_SUBZONE);
        $offeredTypes = array_values(array_filter(
            $offeredTypes,
            fn(string $type): bool => !Permission::isRecordTypeRestrictedForClient($type, $permEdit)
                || ($canEditSubzoneNs && strtoupper($type) === 'NS')
        ));

        $this->setPageTitle(_('Add record'));
        $this->render('add_record.html', [
            'types' => $offeredTypes,
            'deprecated_types' => RecordType::DEPRECATED_TYPES,
            'name' => $formData['name'] ?? $this->request->getPostParam('name', ''),
            'type' => $formData['type'] ?? $this->request->getPostParam('type', ''),
            'content' => $formData['content'] ?? $this->request->getPostParam('content', ''),
            'ttl' => $formData['ttl'] ?? $this->request->getPostParam('ttl', $ttl),
            'default_ttl' => $this->reverseTtlResolver->getForwardTtl(),
            'ptr_default_ttl' => $this->reverseTtlResolver->getConfiguredReverseTtl(),
            'type_default_ttls' => $this->reverseTtlResolver->getTypeDefaults(),
            'prio' => $formData['prio'] ?? $this->request->getPostParam('prio', 0),
            'zone_id' => $zone_id,
            'zone_name' => $zone_name,
            'idn_zone_name' => $idn_zone_name,
            'zone_display_name' => DnsIdnService::toDisplay($zone_name),
            'is_reverse_zone' => $isReverseZone,
            'iface_add_reverse_record' => $this->config->get('interface', 'add_reverse_record', false),
            'iface_add_domain_record' => $this->config->get('interface', 'add_domain_record', false),
            'iface_record_comments' => $this->config->get('interface', 'show_record_comments', true),
            'display_hostname_only' => $this->createUserPreferenceService()->getDisplayHostnameOnly(
                $this->userContextService->getLoggedInUserId()
            ),
            'form_data' => $formData,
            'saved_records' => $savedRecords,
            'max_rows' => self::MAX_ROWS,
            'row_limit_message' => sprintf(_('At most %d rows can be added at a time.'), self::MAX_ROWS),
            'api_escape_warning' => $this->apiEscapeWarningApplies(),
            'api_escape_rrsets' => $this->apiEscapeRiskRrsets($zone_id, $zone_name),
        ]);
    }

    public function checkId(): void
    {
        $constraints = [
            'id' => [
                new Assert\NotBlank()
            ]
        ];

        $this->setValidationConstraints($constraints);

        if (!$this->doValidateRequest($this->request->getQueryParams())) {
            $this->showFirstValidationError($this->request->getQueryParams());
        }
    }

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

    private function createReverseRecord($name, $type, $content, int $zone_id, $ttl, $prio, string $comment): array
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
            $this->recordManager->syncCompanionComment($zone_id, $name, $type, $content, $comment, $this->userContextService->getLoggedInUsername());
        }

        return $result;
    }

    private function createDomainRecord(string $name, string $type, string $content, int $zone_id, string $comment): bool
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
            $this->recordManager->syncCompanionComment($zone_id, $name, $type, $content, $comment, $this->userContextService->getLoggedInUsername());
            return true;
        } else {
            $this->setMessage('add_record', 'error', $result['message']);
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

    private function addMultipleRecords(): void
    {
        $zone_id = (int)$this->getSafeRequestValue('zone_id');
        $records = $this->request->getPostParam('records', []);
        $successCount = 0;
        $failureCount = 0;
        $matchingRecordCount = 0;
        $ptrWarnings = [];
        $formId = $this->formStateService->generateFormId('add_record');

        if (empty($records)) {
            $formData = [
                'error' => true,
                'errorMessage' => _('No records were provided.'),
            ];
            $this->formStateService->saveFormData($formId, $formData);
            $this->redirect('/zones/' . $zone_id . '/records/add?form_id=' . $formId);
            return;
        }

        // The form ends with form_complete: without it PHP dropped the fields past
        // max_input_vars, so refuse the whole submit rather than add the rows that arrived
        if ($this->request->getPostParam('form_complete') === null) {
            $this->refuseWholeSubmit($zone_id, $formId, $records, _('No records were added because the form had more fields than the server accepts. Add fewer rows at a time.'));
            return;
        }
        if (count($records) > self::MAX_ROWS) {
            $this->refuseWholeSubmit($zone_id, $formId, $records, sprintf(_('At most %d rows can be added at a time.'), self::MAX_ROWS));
            return;
        }

        $zone_name = $this->domainRepository->getDomainNameById($zone_id);
        if ($zone_name === null) {
            $this->showError(_('Zone not found.'));
            return;
        }
        $isReverseZone = DnsHelper::isReverseZoneName($zone_name);

        foreach ($records as $record) {
            // Skip non-array or incomplete records
            if (!is_array($record) || empty($record['content']) || empty($record['type'])) {
                continue;
            }

            $name = DnsHelper::restoreZoneSuffix($record['name'] ?? '', $zone_name);
            $content = $record['content'];
            $type = $record['type'];
            $prio = isset($record['prio']) && $record['prio'] !== '' ? (int)$record['prio'] : 0;
            $ttl = isset($record['ttl']) && $record['ttl'] !== '' ? (int)$record['ttl'] : $this->reverseTtlResolver->resolveTtlForType($type, $isReverseZone);
            $comment = $record['comment'] ?? '';

            // A refused record type arrives as an exception; count it like any other
            // failed row so the rest of the batch still saves and the reason is shown.
            try {
                $created = $this->createRecord($zone_id, $name, $type, $content, $ttl, $prio, $comment);
            } catch (Exception $e) {
                $this->messageService->addSystemError($e->getMessage());
                $failureCount++;
                continue;
            }

            if ($created) {
                $successCount++;

                // Handle reverse or domain record creation for individual records
                if (isset($record['reverse']) && $record['reverse']) {
                    $ptrTtl = $this->reverseTtlResolver->resolvePtrTtl($ttl);
                    $reverseResult = $this->createReverseRecord($name, $type, $content, $zone_id, $ptrTtl, $prio, $comment);
                    if (!empty($reverseResult['success'])) {
                        $matchingRecordCount++;
                    }
                    if (isset($reverseResult['type']) && $reverseResult['type'] === 'warning') {
                        $ptrWarnings[] = $reverseResult['message'];
                    } elseif (isset($reverseResult['success'], $reverseResult['message']) && !$reverseResult['success']) {
                        $ptrWarnings[] = _('Record successfully added, but PTR record creation failed: ') . $reverseResult['message'];
                    }
                } elseif (isset($record['create_domain_record']) && $record['create_domain_record']) {
                    if ($this->createDomainRecord($name, $type, $content, $zone_id, $comment)) {
                        $matchingRecordCount++;
                    }
                }
            } else {
                $failureCount++;
            }
        }

        // Clear form data if it exists in the session
        $formToken = $this->request->getPostParam('form_token');
        if ($formToken !== null) {
            $this->formStateService->clearFormData($formToken);
        }

        if ($successCount > 0) {
            $message = sprintf(_('%d record(s) have been added successfully.'), $successCount);
            if ($matchingRecordCount > 0) {
                $message .= ' ' . sprintf(_('%d matching record(s) were also created.'), $matchingRecordCount);
            }
            if ($failureCount > 0) {
                $message .= ' ' . sprintf(_('%d record(s) failed to be added.'), $failureCount);

                // Get system errors that were generated during validation
                $systemErrors = $this->getSystemErrors();
                $errorMessage = !empty($systemErrors) ? end($systemErrors) :
                    _('Some records could not be added. They may already exist or contain invalid data.');

                // Store form data with error flag for failed records
                $formId = $this->formStateService->generateFormId('add_record');
                $formData = [
                    'error' => true,
                    'multi_record_error' => true,
                    'failure_count' => $failureCount,
                    'errorMessage' => $errorMessage
                ];
                $this->formStateService->saveFormData($formId, $formData);

                // The form_data alert only renders inside the inline add-record card,
                // which is off by default, so report the refused rows as a message too.
                $this->setMessage('edit', 'warning', $message . ' ' . $errorMessage);

                // Redirect to edit page since some records were already created
                $this->redirect('/zones/' . $zone_id . '/edit?form_id=' . $formId);
                return;
            } elseif (!empty($ptrWarnings)) {
                // Success with PTR warnings
                $message .= ' ' . implode(' ', array_unique($ptrWarnings));
                $this->setMessage('edit', 'warning', $message);
            } else {
                $this->setMessage('edit', 'success', $message);
            }
        } else {
            // Get system errors that were generated during validation
            $systemErrors = $this->getSystemErrors();
            $errorMessage = !empty($systemErrors) ? end($systemErrors) :
                _('Failed to add any records. They may contain invalid data.');

            // Store form data with error flag for all failed records
            // Include all records so the form can be fully restored
            $firstRecord = reset($records);
            $formId = $this->formStateService->generateFormId('add_record');
            $formData = [
                'error' => true,
                'multi_record_error' => true,
                'failure_count' => $failureCount,
                'errorMessage' => $errorMessage,
                'name' => is_array($firstRecord) ? ($firstRecord['name'] ?? '') : '',
                'type' => is_array($firstRecord) ? ($firstRecord['type'] ?? '') : '',
                'content' => is_array($firstRecord) ? ($firstRecord['content'] ?? '') : '',
                'prio' => is_array($firstRecord) ? ($firstRecord['prio'] ?? 0) : 0,
                'ttl' => is_array($firstRecord) ? ($firstRecord['ttl'] ?? '') : '',
                'comment' => is_array($firstRecord) ? ($firstRecord['comment'] ?? '') : '',
                'saved_records' => array_values($records),
            ];
            $this->formStateService->saveFormData($formId, $formData);

            // Redirect with form_id to show errors
            $this->redirect('/zones/' . $zone_id . '/records/add?form_id=' . $formId);
            return;
        }

        // Redirect back to zone edit page
        $this->redirect('/zones/' . $zone_id . '/edit');
    }

    /**
     * Adds none of the rows and hands the first MAX_ROWS of them back to the form with the reason.
     */
    private function refuseWholeSubmit(int $zone_id, string $formId, mixed $records, string $message): void
    {
        $rows = self::restorableRows($records);
        $this->formStateService->saveFormData($formId, ($rows[0] ?? []) + [
            'error' => true,
            'errorMessage' => $message,
            'saved_records' => $rows,
        ]);
        $this->redirect('/zones/' . $zone_id . '/records/add?form_id=' . $formId);
    }

    /**
     * The submitted rows as the form can show them again, capped at MAX_ROWS and limited
     * to the fields it renders. They are the user's own input, so nothing is looked up.
     *
     * @return list<array{name: string, type: string, content: string, prio: string, ttl: string, comment: string, reverse: bool, create_domain_record: bool}>
     */
    private static function restorableRows(mixed $records): array
    {
        $rows = [];
        foreach (is_array($records) ? $records : [] as $record) {
            if (!is_array($record)) {
                continue;
            }
            $text = static fn(string $key): string => is_scalar($record[$key] ?? null) ? (string)$record[$key] : '';
            $rows[] = [
                'name' => $text('name'),
                'type' => $text('type'),
                'content' => $text('content'),
                'prio' => $text('prio'),
                'ttl' => $text('ttl'),
                'comment' => $text('comment'),
                'reverse' => !empty($record['reverse']),
                'create_domain_record' => !empty($record['create_domain_record']),
            ];
            if (count($rows) === self::MAX_ROWS) {
                break;
            }
        }

        return $rows;
    }
}
