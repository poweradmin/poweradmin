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

namespace Poweradmin\Module\ZoneImportExport\Controller;

use LengthException;
use Poweradmin\Application\Controller\BaseController;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Service\Dns\DnsFormatter;
use Poweradmin\Domain\Service\Dns\RecordManager;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\DnsIdnService;
use Poweradmin\Domain\Utility\RecordIdHelper;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Service\Zone\ZoneOwnershipResolution;
use Poweradmin\Application\Service\Zone\ZoneCreateFormMessages;
use Poweradmin\Module\ZoneImportExport\ImportSessionKeys;
use Poweradmin\Module\ZoneImportExport\Service\BindZoneFileParser;
use Poweradmin\Module\ZoneImportExport\Service\ImportWarningLimiter;
use Poweradmin\Module\ZoneImportExport\Service\ParsedRecord;
use Poweradmin\Domain\Enum\ZoneKind;
use Poweradmin\Application\Service\Zone\ChangeRequestMessages;
use Poweradmin\Domain\Service\Zone\ChangeApprovalPolicy;

/**
 * The /tools/zone-import page: uploads a BIND zone file, previews the parsed records and creates the zone.
 */
class ZoneFileImportController extends BaseController
{
    public function run(): void
    {
        $this->checkImportPermission();

        if ($this->isPost()) {
            $this->handleUpload();
        } else {
            $this->showForm();
        }
    }

    public function execute(): void
    {
        $this->checkImportPermission();
        $this->validateCsrfToken();
        $this->handleExecute();
    }

    private function checkImportPermission(): void
    {
        $canAdd = $this->hasPermission(Permission::PERM_ZONE_MASTER_ADD);
        $perm_edit = $this->moduleServices()->permissionService()->getEditPermissionLevel((int)$this->getCurrentUserId());
        $this->checkCondition(
            !$canAdd && $perm_edit === 'none',
            _('You do not have permission to import zones.')
        );
    }

    private function showForm(array $extra = []): void
    {
        $maxFileSize = $this->getConfig()->get('modules', 'zone_import_export.max_file_size', 1048576);

        $targetZoneId = 0;
        $targetZoneName = '';

        $requestedZoneId = (int)$this->httpRequest->getQueryParam('zone_id', 0);
        if ($requestedZoneId > 0) {
            $zoneName = $this->moduleServices()->domainRepository()->getDomainNameById($requestedZoneId);
            if ($zoneName) {
                $userId = $this->getUserContextService()->getLoggedInUserId();
                $permissionService = $this->moduleServices()->permissionService();
                $permEdit = $permissionService->getEditPermissionLevelForZone($userId, $requestedZoneId);
                if ($permEdit !== 'none') {
                    $targetZoneId = $requestedZoneId;
                    $targetZoneName = $zoneName;
                }
            }
        }

        $vars = array_merge([
            'max_file_size' => $maxFileSize,
            'max_file_size_human' => $this->formatBytes($maxFileSize),
            'target_zone_id' => $targetZoneId,
            'target_zone_name' => $targetZoneName,
        ], $extra);

        $this->render('@zone_import_export/import.html', $vars);
    }

    private function handleUpload(): void
    {
        $this->validateCsrfToken();

        if (!isset($_FILES['zone_file']) || $_FILES['zone_file']['error'] !== UPLOAD_ERR_OK) {
            $this->showError(_('Please select a valid zone file to upload.'));
            return;
        }

        $maxFileSize = $this->getConfig()->get('modules', 'zone_import_export.max_file_size', 1048576);
        if ($_FILES['zone_file']['size'] > $maxFileSize) {
            $this->showError(sprintf(_('File size exceeds the maximum allowed size of %s.'), $this->formatBytes($maxFileSize)));
            return;
        }

        $content = file_get_contents($_FILES['zone_file']['tmp_name']);
        if ($content === false || trim($content) === '') {
            $this->showError(_('The uploaded file is empty or could not be read.'));
            return;
        }

        $autoTtlValue = $this->getConfig()->get('modules', 'zone_import_export.auto_ttl_value', 300);
        $parser = new BindZoneFileParser($autoTtlValue);
        try {
            $parsed = $parser->parse($content);
        } catch (LengthException) {
            $this->showError(_('This is an invalid zone name.'));
            return;
        }

        if ($parsed->getRecordCount() === 0) {
            $this->showError(_('No valid records found in the uploaded file.'));
            return;
        }

        // Convert IDN names. isIdn() is only true for names that are already
        // punycode, so gating on it skipped exactly the UTF-8 names needing conversion.
        // toPunycode() is a no-op for ASCII and already-encoded input.
        $records = [];
        foreach ($parsed->getRecords() as $record) {
            $record->name = DnsIdnService::toPunycode($record->name);
            $records[] = $record;
        }

        $origin = $parsed->getOrigin();
        if ($origin !== null) {
            $origin = DnsIdnService::toPunycode($origin);
        }

        $importMode = $this->httpRequest->getPostParam('import_mode', 'new');
        $existingZoneId = (int)$this->httpRequest->getPostParam('existing_zone_id', 0);

        $userId = $this->getUserContextService()->getLoggedInUserId();
        $permissionService = $this->moduleServices()->permissionService();

        // Verify permission when importing into an existing zone via POST
        if ($importMode === 'existing' && $existingZoneId > 0) {
            $permEdit = $permissionService->getEditPermissionLevelForZone($userId, $existingZoneId);
            if ($permEdit === 'none') {
                $this->showError(_('You do not have permission to modify this zone.'));
                return;
            }
            if ($this->changeApprovalModeForZone($existingZoneId) === ChangeApprovalPolicy::MODE_REQUEST) {
                $this->showError(ChangeRequestMessages::requiresApproval());
                return;
            }
        }

        // Auto-detect existing zone when importing from the menu
        $domainRepository = $this->moduleServices()->domainRepository();
        if ($importMode === 'new' && $origin !== null && !(new HostnameValidator(HostnamePolicy::fromConfig($this->getConfig())))->isValid($origin)) {
            $this->addSystemMessage('error', _('This is an invalid zone name.'));
        }
        if ($importMode === 'new' && $origin !== null && $domainRepository->domainExists($origin)) {
            $existingZoneId = $domainRepository->getDomainIdByName($origin) ?? 0;
            if ($existingZoneId > 0) {
                $permEdit = $permissionService->getEditPermissionLevelForZone($userId, $existingZoneId);
                if ($permEdit !== 'none') {
                    $importMode = 'existing';
                }
            }
        }

        // Poweradmin creates its own SOA. PowerDNS generates the DNSSEC records when it signs,
        // except in a presigned zone, which serves them from the records table.
        $presignedZoneId = $importMode === 'existing' && $existingZoneId > 0 && $this->isPresignedZone($existingZoneId) ? $existingZoneId : 0;
        $withoutSoa = array_values(array_filter($records, fn($r) => $r->type !== 'SOA'));
        $filteredRecords = $presignedZoneId > 0 ? $withoutSoa : array_values(array_filter($withoutSoa, fn($r) => !$r->isSignerGenerated()));
        $dnssecSkipped = count($withoutSoa) - count($filteredRecords);

        if ($filteredRecords === []) {
            $message = _('No valid records found in the uploaded file.');
            $this->showError($dnssecSkipped > 0 ? $message . ' ' . $this->dnssecSkippedMessage($dnssecSkipped) : $message);
            return;
        }

        if ($this->exceedsRecordLimit(count($filteredRecords))) {
            $this->showError($this->recordLimitMessage());
            return;
        }

        $parserWarnings = ImportWarningLimiter::cap($parsed->getWarnings(), _('... and %d more warnings'));
        $warnings = $parserWarnings;
        if ($dnssecSkipped > 0) {
            $warnings[] = $this->dnssecSkippedMessage($dnssecSkipped);
        }

        $commentCount = count(array_filter($filteredRecords, fn($r) => $r->comment !== ''));
        if ($commentCount > 0 && !$this->recordCommentsEnabled()) {
            $warnings[] = sprintf(_('Record comments skipped: %d. Record comments are disabled in the configuration.'), $commentCount);
            foreach ($filteredRecords as $record) {
                $record->comment = '';
            }
            $commentCount = 0;
        }

        // Store parsed data in session for the execute step
        $this->getUserContextService()->setSessionData(ImportSessionKeys::ZONE_IMPORT_DATA, [
            'origin' => $origin,
            'records' => json_encode(array_map(fn($r) => [
                'name' => $r->name,
                'type' => $r->type,
                'content' => $r->content,
                'ttl' => $r->ttl,
                'priority' => $r->priority,
                'comment' => $r->comment,
                'disabled' => $r->disabled,
            ], $filteredRecords)),
            'warnings' => $parserWarnings,
            'filename' => $_FILES['zone_file']['name'],
            'dnssec_skipped' => $dnssecSkipped,
            'presigned_zone_id' => $presignedZoneId,
        ]);

        // Build preview data; names the file left relative show as they will be stored
        $previewZone = $importMode === 'existing' && $existingZoneId > 0 ? (string)$domainRepository->getDomainNameById($existingZoneId) : '';
        $previewRecords = [];
        $keptRelative = false;
        foreach ($filteredRecords as $record) {
            $name = (string)$record->name;
            $content = (string)$record->content;
            if ($previewZone !== '') {
                $name = $name === '' ? DnsHelper::zoneApexName($previewZone) : BindZoneFileParser::resolveKeptName($name, $previewZone);
                $content = BindZoneFileParser::resolveKeptOrigin((string)$record->type, $content, $previewZone);
            } elseif (
                $name === '@' || str_ends_with($name, BindZoneFileParser::KEPT_RELATIVE)
                || BindZoneFileParser::resolveKeptOrigin((string)$record->type, $content, 'x') !== $content
            ) {
                $keptRelative = true;
            }
            $previewRecords[] = [
                'name' => $name,
                'type' => $record->type,
                'content' => $content,
                'ttl' => $record->ttl,
                'priority' => $record->priority,
                'comment' => $record->comment,
                'disabled' => $record->disabled,
            ];
        }

        if ($keptRelative) {
            $warnings[] = _('Names ending in @ are completed with the zone name when the zone is created.');
        }

        $previewVars = [
            'preview' => true,
            'records' => $previewRecords,
            'record_count' => count($filteredRecords),
            'comment_count' => $commentCount,
            'disabled_count' => count(array_filter($filteredRecords, fn($r) => $r->disabled)),
            'warnings' => $warnings,
            'origin' => $origin,
            'filename' => $_FILES['zone_file']['name'],
            'import_mode' => $importMode,
            'existing_zone_id' => $existingZoneId,
        ];

        if ($importMode === 'existing' && $existingZoneId > 0) {
            $existingZoneName = $domainRepository->getDomainNameById($existingZoneId);
            $previewVars['existing_zone_name'] = $existingZoneName ?: '';
        } else {
            // For new-zone imports, expose the ownership-mode flags + group list
            // so the preview step can offer a group picker without inferring all
            // memberships at execute time.
            $ownershipMode = $this->moduleServices()->zoneOwnershipModeService();
            $userId = $this->getUserContextService()->getLoggedInUserId();
            $userGroupRepo = $this->moduleServices()->userGroupRepository();
            $isAdmin = $this->hasPermission(Permission::PERM_USER_IS_UEBERUSER);
            $availableGroups = $isAdmin ? $userGroupRepo->findAll() : $userGroupRepo->findByUserId($userId);

            // Short-circuit a dead-end preview: in groups_only with no assignable
            // groups, there is no way to confirm the import. Surface a clear
            // error now instead of letting the user reach a form with no
            // ownership controls.
            if (!$ownershipMode->isUserOwnerAllowed() && empty($availableGroups)) {
                if ($isAdmin) {
                    $this->showError(_('Cannot import a new zone: zone_ownership_mode is groups_only but no groups exist. Create a group first.'));
                } else {
                    $this->showError(_('Cannot import a new zone: zone_ownership_mode is groups_only and you are not a member of any group. Ask an administrator to add you to a group first.'));
                }
                return;
            }

            $previewVars['user_owner_allowed'] = $ownershipMode->isUserOwnerAllowed();
            $previewVars['group_owner_allowed'] = $ownershipMode->isGroupOwnerAllowed();
            $previewVars['available_groups'] = $availableGroups;
        }

        $this->showForm($previewVars);
    }

    private function handleExecute(): void
    {
        if (!$this->getUserContextService()->hasSessionData(ImportSessionKeys::ZONE_IMPORT_DATA)) {
            $this->showError(_('Import session expired. Please upload the file again.'));
            return;
        }

        $importData = $this->getUserContextService()->getSessionData(ImportSessionKeys::ZONE_IMPORT_DATA);
        $records = json_decode($importData['records']);
        if (!is_array($records)) {
            $this->showError(_('Invalid import data. Please upload the file again.'));
            return;
        }
        if ($this->exceedsRecordLimit(count($records))) {
            $this->showError($this->recordLimitMessage());
            return;
        }
        $origin = $importData['origin'];

        $importMode = $this->httpRequest->getPostParam('import_mode', 'new');
        $existingZoneId = (int)$this->httpRequest->getPostParam('existing_zone_id', 0);
        $conflictStrategy = $this->httpRequest->getPostParam('conflict_strategy', 'skip');
        $zoneName = $this->httpRequest->getPostParam('zone_name', $origin);

        // Handle IDN zone name
        if ($zoneName) {
            $zoneName = DnsIdnService::toPunycode($zoneName);
        }

        $userId = $this->getUserContextService()->getLoggedInUserId();
        $userLogin = $this->getUserContextService()->getLoggedInUsername();
        $audit = $this->moduleServices()->auditService();

        $domainRepository = $this->moduleServices()->domainRepository();

        if ($importMode === 'existing' && $existingZoneId > 0) {
            if ($this->changeApprovalModeForZone($existingZoneId) === ChangeApprovalPolicy::MODE_REQUEST) {
                $this->showError(ChangeRequestMessages::requiresApproval());
                return;
            }

            // Permission before the lookup, so a missing id answers like a zone the user cannot edit
            $permissionService = $this->moduleServices()->permissionService();
            $permEdit = $permissionService->getEditPermissionLevelForZone($userId, $existingZoneId);

            if ($permEdit === 'none') {
                $this->showError(_('You do not have permission to modify this zone.'));
                return;
            }

            $existingZoneName = $domainRepository->getDomainNameById($existingZoneId);
            if (!$existingZoneName) {
                $this->showError(_('The selected zone does not exist.'));
                return;
            }

            // Secondary and Consumer zones replicate from a primary - records cannot be imported
            if (ZoneType::isReadOnly($domainRepository->getDomainType($existingZoneId))) {
                $this->showError(_('You cannot import records into a read-only zone.'));
                return;
            }

            $zone_id = $existingZoneId;
            $zoneName = $existingZoneName;

            $audit->logZoneImport($zone_id, (string)$zoneName, true);
        } else {
            if (!$this->hasPermission(Permission::PERM_ZONE_MASTER_ADD)) {
                $this->showError(_('You do not have permission to add zones.'));
                return;
            }

            if (empty($zoneName)) {
                $this->showError(_('Zone name is required.'));
                return;
            }

            $zoneType = strtoupper((string)$this->httpRequest->getPostParam('zone_type', 'MASTER'));
            if (!in_array($zoneType, ZoneKind::basicValues(), true)) {
                $this->showError(_('Invalid zone type.'));
                return;
            }
            $ownershipMode = $this->moduleServices()->zoneOwnershipModeService();
            $noUserOwnerRequested = !empty($this->httpRequest->getPostParam('no_user_owner'));
            if (!$ownershipMode->isUserOwnerAllowed()) {
                $ownerForCreate = null;
            } elseif ($ownershipMode->isGroupOwnerAllowed() && $noUserOwnerRequested) {
                $ownerForCreate = null;
            } else {
                $ownerForCreate = $userId;
            }
            $requestedGroups = $this->httpRequest->getPostParam('groups');
            $groupsForCreate = $ownershipMode->isGroupOwnerAllowed() && is_array($requestedGroups)
                ? array_map('intval', $requestedGroups)
                : [];
            $ownership = $this->moduleServices()->zoneCreateOwnershipResolver()->resolveOwnership($ownerForCreate, $groupsForCreate, $userId);
            if ($ownership->code === ZoneOwnershipResolution::NO_OWNER) {
                $this->showError(_('Cannot create a new zone via import: select at least one group, or leave "No user owner" unchecked.'));
                return;
            }
            if ($ownership->hasError()) {
                $this->showError(ZoneCreateFormMessages::ownershipError($ownership));
                return;
            }
            $created = $this->createZoneManagementService()->createZone($zoneName, $zoneType, $ownerForCreate, '', 'none', false, $ownership->groupIds, $userId);
            if (!$created['success']) {
                $this->showError(ZoneCreateFormMessages::errorMessage($created));
                return;
            }
            $zone_id = $created['zone_id'];
            if ($created['shadowed'] !== null) {
                $this->addSystemMessage('warning', ZoneCreateFormMessages::shadowedRecords($created['shadowed'], $created['domain']));
            }

            $audit->logZoneImport($zone_id, (string)$zoneName, false);

            // New zone: no conflicts possible
            $conflictStrategy = 'add_all';
        }

        // DNSSEC records were kept only for the presigned zone the preview checked
        $dnssecSkipped = (int)($importData['dnssec_skipped'] ?? 0);
        $presignedZoneId = (int)($importData['presigned_zone_id'] ?? 0);
        if ($importMode !== 'existing' || $zone_id !== $presignedZoneId) {
            $kept = array_values(array_filter($records, fn($r) => !in_array(strtoupper((string)$r->type), ParsedRecord::SIGNER_GENERATED_TYPES, true)));
            $dnssecSkipped += count($records) - count($kept);
            $records = $kept;
        }

        // One spelling per name, as the record write stores it, so lookups and the RRset grouping agree with it
        $nameNormalizer = new HostnameValidator(HostnamePolicy::fromConfig($this->getConfig()));
        foreach ($records as $record) {
            $record->name = strtolower($nameNormalizer->normalizeRecordName(BindZoneFileParser::resolveKeptName((string)$record->name, (string)$zoneName), (string)$zoneName));
            $record->content = BindZoneFileParser::resolveKeptOrigin((string)$record->type, (string)$record->content, (string)$zoneName);
        }

        // Import records
        $recordRepository = $this->moduleServices()->recordRepository();
        $dnsRecordManager = $this->moduleServices()->recordManager();
        $recordManager = $this->moduleServices()->recordManagerService();

        $commentsEnabled = $this->recordCommentsEnabled();
        $successCount = 0;
        $failCount = 0;
        $skipCount = 0;
        $nonSoaAdded = false;
        $replacedRRSets = [];
        // Stored rows each replace deleted and the content it wrote since, to undo a failed write
        $storedRrsets = [];
        $writtenInRrset = [];
        $apiBackend = $this->moduleServices()->dnsBackendProvider()->isApiBackend();
        $restoredRrsets = [];
        // Stored rows whose delete failed: still in place, so a restore must leave them alone
        $keptIds = [];
        $replaceable = $importMode === 'existing' && $conflictStrategy === 'replace'
            ? $this->replaceableRrsets($records, $zone_id, $recordRepository, $dnsRecordManager)
            : [];

        foreach ($records as $record) {
            // Replace deletes the stored RRset, and an RP name without its dot would be refused
            if ($importMode === 'existing' && $conflictStrategy !== 'replace') {
                $this->useStoredNameDots($record, $zone_id, $recordRepository);
            }
            if ($importMode === 'existing' && $conflictStrategy !== 'add_all') {
                $exists = $recordRepository->recordExists($zone_id, $record->name, $record->type, $record->content, (int)($record->priority ?? 0));

                if ($exists && $conflictStrategy === 'skip') {
                    $skipCount++;
                    continue;
                }

                if ($conflictStrategy === 'replace') {
                    $rrsetKey = $record->name . '|' . $record->type;
                    if (!($replaceable[$rrsetKey] ?? true) || isset($restoredRrsets[$rrsetKey])) {
                        $failCount++;
                        continue;
                    }
                    if (!isset($replacedRRSets[$rrsetKey])) {
                        $deleted = [];
                        $keptIds[$rrsetKey] = [];
                        foreach ($recordRepository->getRRSetRecords($zone_id, $record->name, $record->type) as $existing) {
                            // API backend ids are encoded strings, which an int cast would turn into 0
                            if ($dnsRecordManager->deleteRecord(RecordIdHelper::normalizeId($existing['id']), false)->success) {
                                $deleted[] = $existing;
                            } else {
                                $keptIds[$rrsetKey][] = (string)$existing['id'];
                            }
                        }
                        if ($deleted !== []) {
                            $storedRrsets[$rrsetKey] = $deleted;
                        }
                        $writtenInRrset[$rrsetKey] = [];
                        $replacedRRSets[$rrsetKey] = true;
                    } elseif (self::listedTwice($record, $writtenInRrset[$rrsetKey] ?? [], $apiBackend)) {
                        $skipCount++;
                        continue;
                    }
                }
            }

            $result = $recordManager->createRecord(
                $zone_id,
                $record->name,
                $record->type,
                $record->content,
                $record->ttl,
                $record->priority,
                $commentsEnabled ? (string)($record->comment ?? '') : '',
                $userLogin,
                !empty($record->disabled) ? 1 : 0,
                finalizeZone: false
            );

            $rrsetKey = $record->name . '|' . $record->type;
            if ($result->success) {
                $successCount++;
                $nonSoaAdded = $nonSoaAdded || strtoupper((string)$record->type) !== 'SOA';
                if (isset($writtenInRrset[$rrsetKey])) {
                    $writtenInRrset[$rrsetKey][] = ['content' => (string)$record->content, 'priority' => (int)($record->priority ?? 0)];
                }
            } elseif (isset($storedRrsets[$rrsetKey])) {
                // A write refused after the stored RRset was deleted: put the stored rows back
                $this->restoreRrset($zone_id, $record, $storedRrsets[$rrsetKey], $keptIds[$rrsetKey] ?? [], $recordRepository, $dnsRecordManager);
                $successCount -= count($writtenInRrset[$rrsetKey]);
                $failCount += count($writtenInRrset[$rrsetKey]) + 1;
                $restoredRrsets[$rrsetKey] = true;
                unset($storedRrsets[$rrsetKey]);
            } else {
                $failCount++;
            }
        }

        // One serial bump, rectify and cache flush for the whole import, not one per record
        if ($successCount > 0 || $restoredRrsets !== []) {
            $dnsRecordManager->finalizeZone($zone_id, $nonSoaAdded);
        }

        // Clean up session data
        $this->getUserContextService()->unsetSessionData(ImportSessionKeys::ZONE_IMPORT_DATA);

        if ($dnssecSkipped > 0) {
            $this->addSystemMessage('info', $this->dnssecSkippedMessage($dnssecSkipped));
        }

        $this->showForm([
            'result' => true,
            'success_count' => $successCount,
            'fail_count' => $failCount,
            'skip_count' => $skipCount,
            'zone_id' => $zone_id,
            'zone_name' => $zoneName,
        ]);
    }

    /**
     * Take the stored form of a record the zone already holds with other trailing dots on its
     * names, so the conflict and duplicate checks, which compare exactly, see it.
     */
    private function useStoredNameDots(\stdClass $record, int $zoneId, RecordRepositoryInterface $recordRepository): void
    {
        if (!in_array(strtoupper((string)$record->type), ['SVCB', 'HTTPS', 'RP', 'LP', 'MINFO', 'MR'], true)) {
            return;
        }
        foreach ($recordRepository->getRRSetRecords($zoneId, (string)$record->name, (string)$record->type) as $stored) {
            if (BindZoneFileParser::sameButNameDots((string)$record->type, (string)$record->content, (string)$stored['content'])) {
                $record->content = (string)$stored['content'];
                return;
            }
        }
    }

    /**
     * Whether the file already listed this record for the RRset, by the rule the
     * write's duplicate check uses. The API backend compares the form PowerDNS stores.
     *
     * @param list<array{content: string, priority: int}> $written Records this import wrote for the RRset
     */
    private static function listedTwice(\stdClass $record, array $written, bool $apiBackend = false): bool
    {
        $type = (string)$record->type;
        // The write quotes an ech value, so both spellings are one record in either mode
        $stored = static fn(string $content): string => $apiBackend
            ? DnsFormatter::stripTrailingDotFromContent($type, DnsFormatter::withServiceTargetDot($type, DnsFormatter::quoteEch($type, $content)))
            : DnsFormatter::quoteEch($type, $content);
        foreach ($written as $other) {
            // MX and SRV at another priority are another record
            if (RecordType::hasPriority($type) && (int)($record->priority ?? 0) !== $other['priority']) {
                continue;
            }
            if (RecordManager::sameContent($type, $stored((string)$record->content), $stored($other['content']))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Replace whatever the import wrote for this RRset with the rows it held before.
     * The stored rows go straight to the backend with their TTL, priority and disabled
     * flag, as they may not pass today's checks; one that cannot be written is reported.
     *
     * @param array<int, array<string, mixed>> $stored
     * @param list<string> $keptIds Stored rows the replace could not delete
     */
    private function restoreRrset(int $zoneId, \stdClass $record, array $stored, array $keptIds, RecordRepositoryInterface $recordRepository, RecordManagerInterface $recordManager): void
    {
        foreach ($recordRepository->getRRSetRecords($zoneId, $record->name, $record->type) as $written) {
            if (!in_array((string)$written['id'], $keptIds, true)) {
                $recordManager->deleteRecord(RecordIdHelper::normalizeId($written['id']), false);
            }
        }
        $backend = $this->moduleServices()->dnsBackendProvider();
        foreach ($stored as $row) {
            $restored = $backend->createRecordAtomic(
                $zoneId,
                (string)$row['name'],
                (string)$row['type'],
                (string)$row['content'],
                (int)$row['ttl'],
                (int)($row['prio'] ?? 0),
                !empty($row['disabled']) ? 1 : 0
            );
            if ($restored === null) {
                $this->addSystemMessage('error', $row['name'] . ' ' . $row['type'] . ' ' . $row['content'] . ': ' . _('Failed to add record to DNS backend.'));
            }
        }
    }

    /**
     * Which RRsets a replace may delete: one whose every incoming record passes the
     * checks with the stored records already gone. A refused record keeps the whole
     * stored RRset, so a bad line in the file never costs the zone its records.
     *
     * @param array<int, \stdClass> $records Stashed import rows, names already normalised
     * @return array<string, bool> Keyed by "name|type"
     */
    private function replaceableRrsets(array $records, int $zoneId, RecordRepositoryInterface $recordRepository, RecordManagerInterface $recordManager): array
    {
        $groups = [];
        foreach ($records as $record) {
            $groups[$record->name . '|' . $record->type][] = $record;
        }

        $replaceable = [];
        foreach ($groups as $key => $group) {
            $vacated = [];
            foreach ($recordRepository->getRRSetRecords($zoneId, $group[0]->name, $group[0]->type) as $stored) {
                $vacated[(string)$stored['id']] = RecordManager::vacatedForm($group[0]->type, (string)$stored['content'], (int)($stored['prio'] ?? 0));
            }
            $replaceable[$key] = true;
            foreach ($group as $record) {
                $checked = $recordManager->addRecordGetId(
                    $zoneId,
                    $record->name,
                    $record->type,
                    $record->content,
                    $record->ttl,
                    $record->priority,
                    !empty($record->disabled) ? 1 : 0,
                    finalizeZone: false,
                    dryRun: true,
                    vacated: $vacated
                );
                if (!$checked->success) {
                    $replaceable[$key] = false;
                    break;
                }
            }
        }

        return $replaceable;
    }

    /**
     * Whether the zone carries PRESIGNED metadata. An unreadable state counts as not presigned,
     * so the import falls back to skipping the DNSSEC records PowerDNS would otherwise sign over.
     */
    private function maxRecords(): int
    {
        return (int)$this->getConfig()->get('modules', 'zone_import_export.max_records', 5000);
    }

    private function exceedsRecordLimit(int $count): bool
    {
        $max = $this->maxRecords();

        return $max > 0 && $count > $max;
    }

    private function recordLimitMessage(): string
    {
        return sprintf(_('The file has more records than the maximum allowed per import of %d.'), $this->maxRecords());
    }

    private function isPresignedZone(int $zoneId): bool
    {
        $zoneName = $this->moduleServices()->domainRepository()->getDomainNameById($zoneId);
        if (!$zoneName) {
            return false;
        }
        try {
            return $this->moduleServices()->dnssecProvider()->isZonePresigned($zoneName);
        } catch (\Throwable $e) {
            $this->logger->warning('Zone import could not read the PRESIGNED state of {zone}, skipping DNSSEC records: {error}', ['zone' => $zoneName, 'error' => $e->getMessage()]);
            return false;
        }
    }

    private function recordCommentsEnabled(): bool
    {
        return (bool)$this->getConfig()->get('interface', 'show_record_comments', false);
    }

    private function dnssecSkippedMessage(int $count): string
    {
        return sprintf(_('DNSSEC records skipped: %d. PowerDNS creates RRSIG, NSEC, NSEC3, NSEC3PARAM, DNSKEY, CDS and CDNSKEY records itself when it signs the zone.'), $count);
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        }
        return round($bytes / 1024, 1) . ' KB';
    }
}
