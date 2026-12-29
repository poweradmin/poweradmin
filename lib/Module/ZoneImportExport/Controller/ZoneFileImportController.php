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

use Poweradmin\BaseController;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Utility\RecordIdHelper;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\DnsIdnService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\Service\ZoneOwnershipModeService;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Application\Service\RecordManagerService;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Poweradmin\Module\ZoneImportExport\Service\BindZoneFileParser;
use Poweradmin\Module\ZoneImportExport\Service\ParsedRecord;
use Poweradmin\Domain\Service\SessionKeys;
use Poweradmin\Domain\Enum\ZoneKind;

class ZoneFileImportController extends BaseController
{
    private UserContextService $userContextService;

    public function __construct(array $request)
    {
        parent::__construct($request);
        $this->userContextService = new UserContextService();
    }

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
        $canAdd = $this->hasPermission('zone_master_add');
        $perm_edit = Permission::getEditPermission($this->db);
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

        if (isset($_GET['zone_id']) && (int)$_GET['zone_id'] > 0) {
            $zoneRepository = $this->createZoneRepository();
            $zoneName = $zoneRepository->getDomainNameById((int)$_GET['zone_id']);
            if ($zoneName) {
                $userId = $this->userContextService->getLoggedInUserId();
                $permissionService = $this->createPermissionService();
                $permEdit = $permissionService->getEditPermissionLevelForZone($this->db, $userId, (int)$_GET['zone_id']);
                if ($permEdit !== 'none') {
                    $targetZoneId = (int)$_GET['zone_id'];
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
        $parsed = $parser->parse($content);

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

        $importMode = $_POST['import_mode'] ?? 'new';
        $existingZoneId = isset($_POST['existing_zone_id']) ? (int)$_POST['existing_zone_id'] : 0;

        $userId = $this->userContextService->getLoggedInUserId();
        $permissionService = $this->createPermissionService();

        // Verify permission when importing into an existing zone via POST
        if ($importMode === 'existing' && $existingZoneId > 0) {
            $permEdit = $permissionService->getEditPermissionLevelForZone($this->db, $userId, $existingZoneId);
            if ($permEdit === 'none') {
                $this->showError(_('You do not have permission to modify this zone.'));
                return;
            }
        }

        // Auto-detect existing zone when importing from the menu
        $domainRepository = $this->createDomainRepository();
        if ($importMode === 'new' && $origin !== null && $domainRepository->domainExists($origin)) {
            $existingZoneId = $domainRepository->getZoneIdFromName($origin) ?? 0;
            if ($existingZoneId > 0) {
                $permEdit = $permissionService->getEditPermissionLevelForZone($this->db, $userId, $existingZoneId);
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
        $warnings = $parsed->getWarnings();
        if ($dnssecSkipped > 0) {
            $warnings[] = $this->dnssecSkippedMessage($dnssecSkipped);
        }

        // Store parsed data in session for the execute step
        $_SESSION[SessionKeys::ZONE_IMPORT_DATA] = [
            'origin' => $origin,
            'records' => json_encode(array_map(fn($r) => [
                'name' => $r->name,
                'type' => $r->type,
                'content' => $r->content,
                'ttl' => $r->ttl,
                'priority' => $r->priority,
            ], $filteredRecords)),
            'warnings' => $parsed->getWarnings(),
            'filename' => $_FILES['zone_file']['name'],
            'dnssec_skipped' => $dnssecSkipped,
            'presigned_zone_id' => $presignedZoneId,
        ];

        // Build preview data; names the file left relative show as they will be stored
        $previewZone = $importMode === 'existing' && $existingZoneId > 0 ? (string)$this->createZoneRepository()->getDomainNameById($existingZoneId) : '';
        $previewRecords = [];
        foreach ($filteredRecords as $record) {
            $name = (string)$record->name;
            $content = (string)$record->content;
            if ($previewZone !== '') {
                $name = $name === '' ? DnsHelper::zoneApexName($previewZone) : BindZoneFileParser::resolveKeptName($name, $previewZone);
                $content = BindZoneFileParser::resolveKeptOrigin((string)$record->type, $content, $previewZone);
            }
            $previewRecords[] = [
                'name' => $name,
                'type' => $record->type,
                'content' => $content,
                'ttl' => $record->ttl,
                'priority' => $record->priority,
            ];
        }

        $previewVars = [
            'preview' => true,
            'records' => $previewRecords,
            'record_count' => count($filteredRecords),
            'warnings' => $warnings,
            'origin' => $origin,
            'filename' => $_FILES['zone_file']['name'],
            'import_mode' => $importMode,
            'existing_zone_id' => $existingZoneId,
        ];

        if ($importMode === 'existing' && $existingZoneId > 0) {
            $zoneRepository = $this->createZoneRepository();
            $existingZoneName = $zoneRepository->getDomainNameById($existingZoneId);
            $previewVars['existing_zone_name'] = $existingZoneName ?: '';
        } else {
            // For new-zone imports, expose the ownership-mode flags + group list
            // so the preview step can offer a group picker without inferring all
            // memberships at execute time.
            $ownershipMode = new ZoneOwnershipModeService($this->config);
            $userId = $this->userContextService->getLoggedInUserId();
            $userGroupRepo = $this->createUserGroupRepository();
            $isAdmin = $this->hasPermission('user_is_ueberuser');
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
        if (!isset($_SESSION[SessionKeys::ZONE_IMPORT_DATA])) {
            $this->showError(_('Import session expired. Please upload the file again.'));
            return;
        }

        $importData = $_SESSION[SessionKeys::ZONE_IMPORT_DATA];
        $records = json_decode($importData['records']);
        if (!is_array($records)) {
            $this->showError(_('Invalid import data. Please upload the file again.'));
            return;
        }
        $origin = $importData['origin'];

        $importMode = $_POST['import_mode'] ?? 'new';
        $existingZoneId = isset($_POST['existing_zone_id']) ? (int)$_POST['existing_zone_id'] : 0;
        $conflictStrategy = $_POST['conflict_strategy'] ?? 'skip';
        $zoneName = $_POST['zone_name'] ?? $origin;

        // Handle IDN zone name
        if ($zoneName) {
            $zoneName = DnsIdnService::toPunycode($zoneName);
        }
        $zoneName = is_string($zoneName) ? strtolower($zoneName) : $zoneName;

        $userId = $this->userContextService->getLoggedInUserId();
        $userLogin = $this->userContextService->getLoggedInUsername();
        $ipRetriever = new IpAddressRetriever($_SERVER);
        $clientIp = $ipRetriever->getClientIp();

        $domainRepository = $this->createDomainRepository();

        if ($importMode === 'existing' && $existingZoneId > 0) {
            // Permission before the lookup, so a missing id answers like a zone the user cannot edit
            $permissionService = $this->createPermissionService();
            $permEdit = $permissionService->getEditPermissionLevelForZone($this->db, $userId, $existingZoneId);

            if ($permEdit === 'none') {
                $this->showError(_('You do not have permission to modify this zone.'));
                return;
            }

            $zoneRepository = $this->createZoneRepository();
            $existingZoneName = $zoneRepository->getDomainNameById($existingZoneId);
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

            $logger = new LegacyLogger($this->db);
            $logger->logInfo(sprintf(
                'client_ip:%s user:%s operation:zone_import_records zone_name:%s',
                $clientIp,
                $userLogin,
                $zoneName
            ), $zone_id);
        } else {
            if (!$this->hasPermission('zone_master_add')) {
                $this->showError(_('You do not have permission to add zones.'));
                return;
            }

            if (empty($zoneName)) {
                $this->showError(_('Zone name is required.'));
                return;
            }

            // This path calls addDomain() directly, which does not validate, so an
            // unconvertible name would otherwise be stored raw and never resolve.
            $hostnameValidator = new HostnameValidator($this->config);
            // Zones are stored without the trailing dot, so strip it before any check or lookup
            $zoneNameValid = $hostnameValidator->isValid($zoneName);
            if ($zoneNameValid && $zoneName !== '.') {
                $zoneName = preg_replace('/\.$/D', '', $zoneName);
            }
            if (!$zoneNameValid) {
                $this->showError(_('This is an invalid zone name.'));
                return;
            }

            if ($domainRepository->domainExists($zoneName)) {
                $this->showError(_('A zone with this name already exists.'));
                return;
            }

            $zoneType = strtoupper((string)($_POST['zone_type'] ?? 'MASTER'));
            if (!in_array($zoneType, ZoneKind::basicValues(), true)) {
                $this->showError(_('Invalid zone type.'));
                return;
            }
            $ownershipMode = new ZoneOwnershipModeService($this->config);
            $noUserOwnerRequested = !empty($_POST['no_user_owner']);
            if (!$ownershipMode->isUserOwnerAllowed()) {
                $ownerForCreate = null;
            } elseif ($ownershipMode->isGroupOwnerAllowed() && $noUserOwnerRequested) {
                $ownerForCreate = null;
            } else {
                $ownerForCreate = $userId;
            }
            $groupsForCreate = [];
            if ($ownershipMode->isGroupOwnerAllowed() && isset($_POST['groups']) && is_array($_POST['groups'])) {
                $groupsForCreate = array_values(array_unique(array_map('intval', $_POST['groups'])));
                $userGroupRepo = $this->createUserGroupRepository();
                $existing = $userGroupRepo->findExistingIds($groupsForCreate);
                $unknown = array_values(array_diff($groupsForCreate, $existing));
                if (!empty($unknown)) {
                    $this->showError(sprintf(_('Unknown group ID(s): %s'), implode(',', $unknown)));
                    return;
                }
                if (!$this->hasPermission('user_is_ueberuser')) {
                    $allowedIds = array_map(fn($g) => $g->getId(), $userGroupRepo->findByUserId($userId));
                    $disallowed = array_values(array_diff($existing, $allowedIds));
                    if (!empty($disallowed)) {
                        $this->showError(sprintf(_('You can only assign groups you are a member of (disallowed: %s)'), implode(',', $disallowed)));
                        return;
                    }
                }
                $groupsForCreate = $existing;
            }
            if ($ownerForCreate === null && empty($groupsForCreate)) {
                $this->showError(_('Cannot create a new zone via import: select at least one group, or leave "No user owner" unchecked.'));
                return;
            }
            $overlapError = $this->getZoneOverlapError($zoneName);
            if ($overlapError !== null) {
                $this->showError($overlapError);
                return;
            }
            if (!$this->createDomainManager()->addDomain($this->db, $zoneName, $ownerForCreate, $zoneType, '', 'none', $groupsForCreate)) {
                $this->showError(_('Failed to create zone.'));
                return;
            }

            $zone_id = $domainRepository->getZoneIdFromName($zoneName);
            if (!$zone_id) {
                $this->showError(_('Failed to retrieve created zone.'));
                return;
            }

            $logger = new LegacyLogger($this->db);
            $logger->logInfo(sprintf(
                'client_ip:%s user:%s operation:zone_import zone_name:%s',
                $clientIp,
                $userLogin,
                $zoneName
            ), $zone_id);

            // New zone: no conflicts possible
            $conflictStrategy = 'add_all';
        }

        // DNSSEC records were kept only for the presigned zone the preview checked
        $dnssecSkipped = (int)($importData['dnssec_skipped'] ?? 0);
        $presignedZoneId = (int)($importData['presigned_zone_id'] ?? 0);
        if ($importMode !== 'existing' || (int)$zone_id !== $presignedZoneId) {
            $kept = array_values(array_filter($records, fn($r) => !in_array(strtoupper((string)$r->type), ParsedRecord::SIGNER_GENERATED_TYPES, true)));
            $dnssecSkipped += count($records) - count($kept);
            $records = $kept;
        }

        // One spelling per name, as the record write stores it, so the replace lookup finds the stored RRset
        $nameNormalizer = new HostnameValidator($this->config);
        foreach ($records as $record) {
            $record->name = strtolower($nameNormalizer->normalizeRecordName(BindZoneFileParser::resolveKeptName((string)$record->name, (string)$zoneName), (string)$zoneName));
            $record->content = BindZoneFileParser::resolveKeptOrigin((string)$record->type, (string)$record->content, (string)$zoneName);
        }

        // Import records
        $backendProvider = $this->createDnsBackendProvider();
        $repositoryFactory = $this->getRepositoryFactory($backendProvider);
        $recordCommentRepository = $repositoryFactory->createRecordCommentRepository();
        $recordCommentService = new RecordCommentService($recordCommentRepository);
        $recordRepository = $repositoryFactory->createRecordRepository();
        $logger = new LegacyLogger($this->db);
        $dnsRecordManager = $this->createRecordManager();
        $recordManager = new RecordManagerService(
            $this->db,
            $repositoryFactory->createDomainRepository(),
            $dnsRecordManager,
            $recordCommentService,
            $logger,
            $this->getConfig(),
            $backendProvider
        );

        $successCount = 0;
        $failCount = 0;
        $skipCount = 0;
        $replacedRRSets = [];
        // Stored rows of each replaced RRset and the new rows written so far, to undo a failed write
        $storedRrsets = [];
        $writtenInRrset = [];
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
                $exists = $recordRepository->recordExists($zone_id, $record->name, $record->type, $record->content);
                // An older AFSDB or KX row kept its number only in prio; folded, it is the same record
                if (!$exists && $conflictStrategy === 'skip' && in_array(strtoupper((string)$record->type), RecordType::PREFERENCE_IN_CONTENT, true)) {
                    $exists = self::storedRowsHoldContent((string)$record->type, (string)$record->content, $recordRepository->getRRSetRecords($zone_id, $record->name, $record->type));
                }

                if ($exists && $conflictStrategy === 'skip') {
                    $skipCount++;
                    continue;
                }

                if ($conflictStrategy === 'replace') {
                    $rrsetKey = self::rrsetKey($record);
                    if (!($replaceable[$rrsetKey] ?? true) || isset($restoredRrsets[$rrsetKey])) {
                        $failCount++;
                        continue;
                    }
                    if (!isset($replacedRRSets[$rrsetKey])) {
                        $deleted = [];
                        $keptIds[$rrsetKey] = [];
                        foreach ($recordRepository->getRRSetRecords($zone_id, $record->name, $record->type) as $existing) {
                            // API backend ids are encoded strings, which an int cast would turn into 0
                            if ($dnsRecordManager->deleteRecord(RecordIdHelper::normalizeId($existing['id']))) {
                                $deleted[] = $existing;
                            } else {
                                $keptIds[$rrsetKey][] = (string)$existing['id'];
                            }
                        }
                        // Only rows actually deleted may be written back
                        if ($deleted !== []) {
                            $storedRrsets[$rrsetKey] = $deleted;
                            $writtenInRrset[$rrsetKey] = 0;
                        }
                        $replacedRRSets[$rrsetKey] = true;
                    } elseif ($exists) {
                        // The stored rows are gone, so this can only match a row the file already listed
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
                '',
                $userLogin,
                $clientIp
            );

            $rrsetKey = self::rrsetKey($record);
            if ($result) {
                $successCount++;
                if (isset($writtenInRrset[$rrsetKey])) {
                    $writtenInRrset[$rrsetKey]++;
                }
            } elseif (isset($storedRrsets[$rrsetKey])) {
                // A write refused after the stored RRset was deleted: put the stored rows back
                $this->restoreRrset($zone_id, $record, $storedRrsets[$rrsetKey], $keptIds[$rrsetKey] ?? [], $recordRepository, $dnsRecordManager, $backendProvider);
                $successCount -= $writtenInRrset[$rrsetKey];
                $failCount += $writtenInRrset[$rrsetKey] + 1;
                $restoredRrsets[$rrsetKey] = true;
                unset($storedRrsets[$rrsetKey]);
            } else {
                $failCount++;
            }
        }

        // Rows written back straight to the backend miss the per-write rectify
        if ($restoredRrsets !== []) {
            $this->rectifyZoneAfterWrite($zoneName);
        }

        // Clean up session data
        unset($_SESSION[SessionKeys::ZONE_IMPORT_DATA]);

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
     * Replace whatever the import wrote for this RRset with the rows it held before.
     * The stored rows were valid, so they go straight to the backend with their TTL,
     * priority and disabled flag; one that cannot be written is reported.
     *
     * @param array<int, array<string, mixed>> $stored
     * @param list<string> $keptIds Stored rows the replace could not delete
     */
    private function restoreRrset(int $zoneId, object $record, array $stored, array $keptIds, RecordRepositoryInterface $recordRepository, RecordManagerInterface $recordManager, DnsBackendProvider $backendProvider): void
    {
        foreach ($recordRepository->getRRSetRecords($zoneId, $record->name, $record->type) as $written) {
            if (!in_array((string)$written['id'], $keptIds, true)) {
                $recordManager->deleteRecord(RecordIdHelper::normalizeId($written['id']));
            }
        }
        foreach ($stored as $row) {
            $restored = $backendProvider->createRecordAtomic(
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
     * The RRset a parsed record belongs to, spelled as the lookup and the write see it.
     */
    private static function rrsetKey(object $record): string
    {
        return strtolower(rtrim((string)$record->name, '.')) . '|' . strtoupper((string)$record->type);
    }

    /**
     * Which RRsets a replace may delete: one whose every incoming record passes the
     * checks. A refused record keeps the whole stored RRset, so a bad line in the file
     * never costs the zone its records; the first refusal of each kept RRset is shown.
     *
     * @param ParsedRecord[] $records
     * @return array<string, bool> Keyed by rrsetKey()
     */
    private function replaceableRrsets(array $records, int $zoneId, RecordRepositoryInterface $recordRepository, RecordManagerInterface $recordManager): array
    {
        $groups = [];
        foreach ($records as $record) {
            $groups[self::rrsetKey($record)][] = $record;
        }

        $replaceable = [];
        foreach ($groups as $key => $group) {
            $stored = $recordRepository->getRRSetRecords($zoneId, $group[0]->name, $group[0]->type);
            // The stored CNAME is deleted first, so it must not refuse its replacement
            $rid = strtoupper($group[0]->type) === 'CNAME' && count($stored) === 1 ? $stored[0]['id'] : -1;
            $replaceable[$key] = true;
            foreach ($group as $record) {
                $refusal = $recordManager->recordAddRefusal($zoneId, $record->name, $record->type, $record->content, $record->ttl, $record->priority, $rid);
                if ($refusal !== null) {
                    $this->addSystemMessage('error', $record->name . ' ' . $record->type . ': ' . $refusal);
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
    private function isPresignedZone(int $zoneId): bool
    {
        $zoneName = $this->createZoneRepository()->getDomainNameById($zoneId);
        if (!$zoneName) {
            return false;
        }
        try {
            return $this->createDnssecProvider()->isZonePresigned($zoneName);
        } catch (\Throwable $e) {
            $this->logger->warning('Zone import could not read the PRESIGNED state of {zone}, skipping DNSSEC records: {error}', ['zone' => $zoneName, 'error' => $e->getMessage()]);
            return false;
        }
    }

    private function dnssecSkippedMessage(int $count): string
    {
        return sprintf(_('DNSSEC records skipped: %d. PowerDNS creates RRSIG, NSEC, NSEC3, NSEC3PARAM, DNSKEY, CDS and CDNSKEY records itself when it signs the zone.'), $count);
    }

    /**
     * Whether a stored row, read with the number an older row kept in prio, has the given content.
     *
     * @param array<int, array<string, mixed>> $storedRows
     */
    private static function storedRowsHoldContent(string $type, string $content, array $storedRows): bool
    {
        foreach ($storedRows as $stored) {
            if (RecordType::contentWithPreference($type, (string)($stored['content'] ?? ''), (int)($stored['prio'] ?? 0)) === $content) {
                return true;
            }
        }
        return false;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        }
        return round($bytes / 1024, 1) . ' KB';
    }
}
