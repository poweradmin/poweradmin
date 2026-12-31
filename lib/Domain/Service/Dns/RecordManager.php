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

namespace Poweradmin\Domain\Service\Dns;

use Exception;
use PDO;
use Poweradmin\Application\Service\DnsBackendProviderFactory;
use Poweradmin\Domain\Error\RecordIdNotFoundException;
use Poweradmin\Application\Service\DnssecProviderFactory;
use Poweradmin\Application\Service\RepositoryFactory;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\DnsFormatter;
use Poweradmin\Domain\Service\DnsRecordValidationServiceInterface;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Service\PermissionService;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Service\MessageService;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use Poweradmin\Domain\Enum\AccessScope;
use Poweradmin\Infrastructure\Database\CanonicalZoneSql;

/**
 * Service class for managing DNS records
 */
class RecordManager implements RecordManagerInterface
{
    // The comment column is TEXT, which holds 65535 bytes
    private const MAX_COMMENT_BYTES = 65535;

    private PDO $db;
    private ConfigurationManager $config;
    private MessageService $messageService;
    private DnsFormatter $dnsFormatter;
    private DnsRecordValidationServiceInterface $validationService;
    private SOARecordManagerInterface $soaRecordManager;
    private DomainRepositoryInterface $domainRepository;
    private DnsBackendProvider $backendProvider;
    private LoggerInterface $logger;
    private RecordChangeLogger $changeLogger;
    private ?PermissionService $permissionService = null;

    /**
     * Constructor
     *
     * @param PDO $db Database connection
     * @param ConfigurationManager $config Configuration manager
     * @param DnsRecordValidationServiceInterface $validationService DNS record validation service
     * @param SOARecordManagerInterface $soaRecordManager SOA record manager
     * @param DomainRepositoryInterface $domainRepository Domain repository
     * @param DnsBackendProvider|null $backendProvider DNS backend provider (auto-created if null)
     */
    public function __construct(
        PDO $db,
        ConfigurationManager $config,
        DnsRecordValidationServiceInterface $validationService,
        SOARecordManagerInterface $soaRecordManager,
        DomainRepositoryInterface $domainRepository,
        ?DnsBackendProvider $backendProvider = null,
        ?LoggerInterface $logger = null,
        ?RecordChangeLogger $changeLogger = null
    ) {
        $this->db = $db;
        $this->config = $config;
        $this->messageService = new MessageService();
        $this->dnsFormatter = new DnsFormatter($config);
        $this->validationService = $validationService;
        $this->soaRecordManager = $soaRecordManager;
        $this->domainRepository = $domainRepository;
        $this->backendProvider = $backendProvider ?? DnsBackendProviderFactory::create($db, $config);
        $this->logger = $logger ?? new NullLogger();
        $this->changeLogger = $changeLogger ?? new RecordChangeLogger($db);
    }

    private function captureChange(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            $this->logger->warning('Failed to write record change log: {error}', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Check if the logged-in user owns the zone directly or via group membership
     */
    private function userIsZoneOwner(int $zoneId): bool
    {
        $userId = (new UserContextService())->getLoggedInUserId();
        if ($userId === null) {
            return false;
        }
        $userRepository = new DbUserRepository($this->db, $this->config);
        return $userRepository->userOwnsZone($userId, $zoneId);
    }

    /**
     * Check if the logged-in user has the given permission (admins always pass).
     * Memoized service keeps bulk record loops at one permission lookup.
     */
    private function userHasPermission(string $permission): bool
    {
        $userId = (new UserContextService())->getLoggedInUserId();
        if ($userId === null) {
            return false;
        }
        $this->permissionService ??= new PermissionService(new DbUserRepository($this->db, $this->config));
        return $this->permissionService->hasPermission($userId, $permission);
    }

    /**
     * Resolve the zone name, normalize the record name against it, and reject
     * record types a client-level editor may not add.
     *
     * Normalization happens first so the apex comparison sees the FQDN.
     *
     * @return array{0: string, 1: string} Zone name and normalized record name
     * @throws Exception When the record type is restricted for the user
     */
    private function normalizeNameAndAssertAddAllowed(int $zone_id, string $name, string $type, string $perm_edit): array
    {
        $zone = $this->domainRepository->getDomainNameById($zone_id);
        $hostnameValidator = new HostnameValidator($this->config);
        $name = $hostnameValidator->normalizeRecordName($name, $zone);

        $canEditSubzoneNs = $this->userHasPermission(Permission::PERM_EDIT_NS_SUBZONE);
        if (Permission::isRecordRestrictedForClient($type, $perm_edit, $name, $zone, $canEditSubzoneNs)) {
            throw new Exception(Permission::restrictedRecordTypeMessage($type, 'add'));
        }

        return [$zone, $name];
    }

    /**
     * Why addRecordGetId() would refuse this record on a permission or validation check, or null
     * when it would pass; nothing is written or reported. $rid leaves one stored record out of the
     * CNAME checks, for a replace that deletes it first; the duplicate check is skipped
     * for the same reason. Master does this with addRecordGetId's dry run instead.
     */
    public function recordAddRefusal(int $zone_id, string $name, string $type, string $content, int $ttl, mixed $prio, int|string $rid = -1): ?string
    {
        $perm_edit = Permission::getEditPermission($this->db);
        $zone_type = $this->domainRepository->getDomainType($zone_id);

        try {
            [, $name] = $this->normalizeNameAndAssertAddAllowed($zone_id, $name, $type, $perm_edit);
        } catch (Exception $e) {
            return $e->getMessage();
        }

        if (ZoneType::isReadOnly($zone_type) || $perm_edit == "none" || (AccessScope::fromString($perm_edit)->isOwnedOnly() && $this->userIsZoneOwner($zone_id) == "0")) {
            return _("You do not have the permission to add a record to this zone.");
        }

        $content = $this->dnsFormatter->formatContent($type, $content);

        $result = $this->validationService->validateRecord(
            $rid,
            $zone_id,
            $type,
            $content,
            $name,
            $prio,
            $ttl,
            $this->config->get('dns', 'hostmaster'),
            (int)$this->config->get('dns', 'ttl')
        );

        return $result->isValid() ? null : (string)$result->getFirstError();
    }

    /**
     * Add a record
     *
     * This function validates it if correct it inserts it into the database.
     *
     * @param int $zone_id Zone ID
     * @param string $name Name part of record
     * @param string $type Type of record
     * @param string $content Content of record
     * @param int $ttl Time-To-Live of record
     * @param mixed $prio Priority of record
     *
     * @return boolean true if successful
     * @throws Exception
     */
    public function addRecord(int $zone_id, string $name, string $type, string $content, int $ttl, mixed $prio): bool
    {
        $perm_edit = Permission::getEditPermission($this->db);

        $user_is_zone_owner = $this->userIsZoneOwner($zone_id);
        $zone_type = $this->domainRepository->getDomainType($zone_id);

        [$zone, $name] = $this->normalizeNameAndAssertAddAllowed($zone_id, $name, $type, $perm_edit);

        if (ZoneType::isReadOnly($zone_type) || $perm_edit == "none" || (AccessScope::fromString($perm_edit)->isOwnedOnly() && $user_is_zone_owner == "0")) {
            throw new Exception(_("You do not have the permission to add a record to this zone."));
        }

        $dns_hostmaster = $this->config->get('dns', 'hostmaster');
        $dns_ttl = $this->config->get('dns', 'ttl');

        // Add double quotes to content if it is a TXT record and dns_txt_auto_quote is enabled
        $content = $this->dnsFormatter->formatContent($type, $content);

        // Now validate the input with normalized name using the validation service
        $validationResult = $this->validationService->validateRecord(
            -1,
            $zone_id,
            $type,
            $content,
            $name,
            $prio,
            $ttl,
            $dns_hostmaster,
            (int)$dns_ttl
        );
        if (!$validationResult->isValid()) {
            $this->messageService->addSystemError($validationResult->getFirstError());
            return false;
        }

        // Extract validated values
        $validatedData = $validationResult->getData();
        $content = $validatedData['content'];
        $name = strtolower($validatedData['name']); // powerdns only searches for lower case records
        $validatedTtl = $validatedData['ttl'];
        $validatedPrio = $validatedData['prio'];

        // Create RecordRepository to check if record exists
        $recordRepository = (new \Poweradmin\Application\Service\RepositoryFactory($this->db, $this->config, $this->backendProvider))->createRecordRepository();
        if ($recordRepository->recordExists($zone_id, $name, $type, $content) || $this->unquotedEchExists($recordRepository, $zone_id, $name, $type, $content) || $this->olderPreferenceFormExists($recordRepository, $zone_id, $name, $type, $content)) {
            $this->messageService->addSystemError(_('A record with this hostname, type, and content already exists.'));
            return false;
        }

        if (!$this->backendProvider->addRecord($zone_id, $name, $type, $content, $validatedTtl, $validatedPrio)) {
            $this->messageService->addSystemError(_('Failed to add record to DNS backend.'));
            return false;
        }

        $this->captureChange(function () use ($zone_id, $name, $type, $content, $validatedTtl, $validatedPrio): void {
            $zone_name = $this->domainRepository->getDomainNameById($zone_id);
            $this->changeLogger->logRecordCreate([
                'name' => $name,
                'type' => $type,
                'content' => ApiDnsBackendProvider::loggedContent($this->backendProvider, $type, $content),
                'ttl' => $validatedTtl,
                'prio' => $validatedPrio,
                'zone_name' => is_string($zone_name) ? $zone_name : null,
            ], $zone_id);
        });

        if ($type != 'SOA') {
            $this->soaRecordManager->updateSOASerial($zone_id);
        }

        $pdnssec_use = $this->config->get('dnssec', 'enabled');
        if ($pdnssec_use) {
            $dnssecProvider = DnssecProviderFactory::create(
                $this->db,
                $this->config,
                DnsBackendProviderFactory::apiClientFrom($this->backendProvider)
            );
            $zone_name = $this->domainRepository->getDomainNameById($zone_id);
            if (is_string($zone_name)) {
                DnssecProviderFactory::rectifyWrittenZone($dnssecProvider, $this->config, $zone_name);
            }
        }

        return true;
    }

    /**
     * A comment longer than the comment column holds fails after the record row is
     * already written, so it is refused before any write. Reports whether it was refused.
     *
     * @param array|null $comment RRset comment ['content' => string, ...]
     */
    private function refuseOversizedComment(?array $comment): bool
    {
        if (strlen((string)($comment['content'] ?? '')) <= self::MAX_COMMENT_BYTES) {
            return false;
        }

        $this->messageService->addSystemError(sprintf(_('The %s field must be at most %d characters.'), _('Comment'), self::MAX_COMMENT_BYTES));
        return true;
    }

    /**
     * Add a record and return its ID
     *
     * This function validates and inserts a record into the database,
     * returning the new record's ID for use with per-record comments.
     *
     * @param int $zone_id Zone ID
     * @param string $name Name part of record
     * @param string $type Type of record
     * @param string $content Content of record
     * @param int $ttl Time-To-Live of record
     * @param mixed $prio Priority of record
     * @param int $disabled Whether the record is created in disabled state (0 or 1)
     * @param array|null $comment RRset comment ['content' => string, 'account' => string]; the API
     *                            backend writes it in the same PATCH as the record, SQL ignores it
     *
     * @return int|string|null The new record ID, or null on failure
     * @throws Exception
     */
    public function addRecordGetId(int $zone_id, string $name, string $type, string $content, int $ttl, mixed $prio, int $disabled = 0, ?array $comment = null): int|string|null
    {
        if ($this->refuseOversizedComment($comment)) {
            return null;
        }

        $perm_edit = Permission::getEditPermission($this->db);

        $user_is_zone_owner = $this->userIsZoneOwner($zone_id);
        $zone_type = $this->domainRepository->getDomainType($zone_id);

        [$zone, $name] = $this->normalizeNameAndAssertAddAllowed($zone_id, $name, $type, $perm_edit);

        if (ZoneType::isReadOnly($zone_type) || $perm_edit == "none" || (AccessScope::fromString($perm_edit)->isOwnedOnly() && $user_is_zone_owner == "0")) {
            throw new Exception(_("You do not have the permission to add a record to this zone."));
        }

        $dns_hostmaster = $this->config->get('dns', 'hostmaster');
        $dns_ttl = $this->config->get('dns', 'ttl');

        // Add double quotes to content if it is a TXT record and dns_txt_auto_quote is enabled
        $content = $this->dnsFormatter->formatContent($type, $content);

        // Now validate the input with normalized name using the validation service
        $validationResult = $this->validationService->validateRecord(
            -1,
            $zone_id,
            $type,
            $content,
            $name,
            $prio,
            $ttl,
            $dns_hostmaster,
            (int)$dns_ttl
        );
        if (!$validationResult->isValid()) {
            $this->messageService->addSystemError($validationResult->getFirstError());
            return null;
        }

        // Extract validated values
        $validatedData = $validationResult->getData();
        $content = $validatedData['content'];
        $name = strtolower($validatedData['name']); // powerdns only searches for lower case records
        $validatedTtl = $validatedData['ttl'];
        $validatedPrio = $validatedData['prio'];

        // Create RecordRepository to check if record exists
        $recordRepository = (new \Poweradmin\Application\Service\RepositoryFactory($this->db, $this->config, $this->backendProvider))->createRecordRepository();
        if ($recordRepository->recordExists($zone_id, $name, $type, $content) || $this->unquotedEchExists($recordRepository, $zone_id, $name, $type, $content) || $this->olderPreferenceFormExists($recordRepository, $zone_id, $name, $type, $content)) {
            $this->messageService->addSystemError(_('A record with this hostname, type, and content already exists.'));
            return null;
        }

        try {
            // Disabled records need the disabled flag persisted atomically with the
            // insert; the regular insert path has no disabled support.
            $recordId = $disabled
                ? $this->backendProvider->createRecordAtomic($zone_id, $name, $type, $content, $validatedTtl, $validatedPrio, $disabled, $comment)
                : $this->backendProvider->addRecordGetId($zone_id, $name, $type, $content, $validatedTtl, $validatedPrio, $comment);
        } catch (RecordIdNotFoundException $e) {
            $this->logger->error('Failed to get record ID after creation: {error}', ['error' => $e->getMessage()]);
            return null;
        }
        if ($recordId === null) {
            return null;
        }

        $this->captureChange(function () use ($recordId, $zone_id, $name, $type, $content, $validatedTtl, $validatedPrio, $disabled): void {
            $zone_name = $this->domainRepository->getDomainNameById($zone_id);
            $this->changeLogger->logRecordCreate([
                'id' => $recordId,
                'name' => $name,
                'type' => $type,
                'content' => ApiDnsBackendProvider::loggedContent($this->backendProvider, $type, $content),
                'ttl' => $validatedTtl,
                'prio' => $validatedPrio,
                'disabled' => (bool)$disabled,
                'zone_name' => is_string($zone_name) ? $zone_name : null,
            ], $zone_id);
        });

        if ($type != 'SOA') {
            $this->soaRecordManager->updateSOASerial($zone_id);
        }

        $pdnssec_use = $this->config->get('dnssec', 'enabled');
        if ($pdnssec_use) {
            $dnssecProvider = DnssecProviderFactory::create(
                $this->db,
                $this->config,
                DnsBackendProviderFactory::apiClientFrom($this->backendProvider)
            );
            $zone_name = $this->domainRepository->getDomainNameById($zone_id);
            if (is_string($zone_name)) {
                DnssecProviderFactory::rectifyWrittenZone($dnssecProvider, $this->config, $zone_name);
            }
        }

        return $recordId;
    }

    /**
     * Edit a record
     *
     * This function validates it if correct it inserts it into the database.
     *
     * @param array $record Record structure to update
     * @param array|null $comment RRset comment ['content' => string, 'account' => string]; the API
     *                            backend writes it in the same PATCH as the record, SQL ignores it
     *
     * @return boolean true if successful
     */
    public function editRecord(array $record, ?array $comment = null): bool
    {
        if ($this->refuseOversizedComment($comment)) {
            return false;
        }

        $dns_hostmaster = $this->config->get('dns', 'hostmaster');
        $perm_edit = Permission::getEditPermission($this->db);

        // Derive the zone from the record id; a caller-supplied zid could name an
        // owned zone to pass the ownership check while editing another zone's record.
        $recordRepository = (new RepositoryFactory($this->db, $this->config, $this->backendProvider))->createRecordRepository();
        $recordDetails = $recordRepository->getRecordDetailsFromRecordId($record['rid']);
        if (empty($recordDetails)) {
            $this->messageService->addSystemError(_("Record not found."));
            return false;
        }
        $record['zid'] = (int)$recordDetails['zid'];
        // The edit form posts the stored type verbatim, and SQL tools can store it lowercase
        $record['type'] = strtoupper(trim((string)$record['type']));

        $user_is_zone_owner = $this->userIsZoneOwner($record['zid']);
        $zone_type = $this->domainRepository->getDomainType($record['zid']);

        // Normalize the posted name first so the apex comparison below sees the FQDN
        $zone = $this->domainRepository->getDomainNameById($record['zid']);
        $hostnameValidator = new HostnameValidator($this->config);
        $record['name'] = $hostnameValidator->normalizeRecordName($record['name'], $zone);

        // Both the stored record and the posted state must pass: a client-level
        // editor may neither touch a restricted record nor turn a record into one.
        $canEditSubzoneNs = $this->userHasPermission(Permission::PERM_EDIT_NS_SUBZONE);
        $storedIsRestricted = Permission::isRecordRestrictedForClient($recordDetails['type'], $perm_edit, $recordDetails['name'], $zone, $canEditSubzoneNs);
        $postedIsRestricted = Permission::isRecordRestrictedForClient($record['type'], $perm_edit, $record['name'], $zone, $canEditSubzoneNs);
        if ($storedIsRestricted || $postedIsRestricted) {
            // Name the type that actually triggered the refusal: reporting the posted
            // type would call a LUA-to-A retype an SOA denial.
            $refusedType = $storedIsRestricted ? $recordDetails['type'] : $record['type'];
            $this->messageService->addSystemError(Permission::restrictedRecordTypeMessage($refusedType, 'edit'));

            return false;
        }

        // Add double quotes to content if it is a TXT record and dns_txt_auto_quote is enabled
        $record['content'] = $this->dnsFormatter->formatContent($record['type'], $record['content']);

        $dns_ttl = $this->config->get('dns', 'ttl');

        if (ZoneType::isReadOnly($zone_type) || $perm_edit == "none" || (AccessScope::fromString($perm_edit)->isOwnedOnly() && $user_is_zone_owner == "0")) {
            $this->messageService->addSystemError(_("You do not have permission to edit this record."));
        } else {
            // Now validate the input with normalized name using the validation service
            $validationResult = $this->validationService->validateRecord(
                $record['rid'],
                $record['zid'],
                $record['type'],
                $record['content'],
                $record['name'],
                (int)$record['prio'],
                (int)$record['ttl'],
                $dns_hostmaster,
                (int)$dns_ttl
            );
            if ($validationResult->isValid()) {
                // Extract validated values
                $validatedData = $validationResult->getData();
                $content = $validatedData['content'];
                $name = strtolower($validatedData['name']); // powerdns only searches for lower case records
                $validatedTtl = $validatedData['ttl'];
                $validatedPrio = $validatedData['prio'];

                if (
                    !$this->backendProvider->editRecord(
                        $record['rid'],
                        $name,
                        $record['type'],
                        $content,
                        $validatedTtl,
                        $validatedPrio,
                        $record['disabled'],
                        $comment
                    )
                ) {
                    $this->messageService->addSystemError(_('Failed to update record in DNS backend.'));
                    return false;
                }

                $afterRecord = [
                    'id' => $record['rid'],
                    'name' => $name,
                    'type' => $record['type'],
                    // The API backend stores some names dotted; the log must not show that as a change
                    'content' => ApiDnsBackendProvider::loggedContent($this->backendProvider, $record['type'], $content),
                    'ttl' => $validatedTtl,
                    'prio' => $validatedPrio,
                    'disabled' => $record['disabled'] ?? false,
                    'zone_name' => is_string($zone) ? $zone : null,
                ];
                $beforeForLog = $recordDetails;
                $beforeForLog['id'] = $record['rid'];
                $beforeForLog['zone_name'] = is_string($zone) ? $zone : null;
                $this->captureChange(function () use ($beforeForLog, $afterRecord, $record): void {
                    $this->changeLogger->logRecordEdit($beforeForLog, $afterRecord, $record['zid']);
                });

                return true;
            } else {
                $this->messageService->addSystemError($validationResult->getFirstError());
            }
        }
        return false;
    }

    /**
     * Delete a record by a given record id
     *
     * @param int|string $rid Record ID
     *
     * @return boolean true on success
     */
    public function deleteRecord(int|string $rid): bool
    {
        $deletable = $this->deletableRecord($rid);
        if ($deletable === null) {
            return false;
        }

        $deleted = $this->backendProvider->deleteRecord($rid);
        if ($deleted) {
            $this->logRecordDeleted($rid, $deletable['record'], $deletable['zone']);
        }

        return $deleted;
    }

    public function replaceRecords(array $recordIds, callable $write): array
    {
        $deletable = [];
        foreach ($recordIds as $rid) {
            $checked = $this->deletableRecord($rid);
            if ($checked === null) {
                return ['ids' => null, 'refused' => $rid];
            }
            $deletable[] = [$rid, $checked];
        }

        $ids = $write();
        if ($ids === null) {
            return ['ids' => null, 'refused' => null];
        }

        foreach ($deletable as [$rid, $checked]) {
            $this->logRecordDeleted($rid, $checked['record'], $checked['zone']);
        }

        return ['ids' => $ids, 'refused' => null];
    }

    /**
     * The checks deleteRecord() runs before it deletes: the stored record and its zone
     * name, or null once the reason is recorded as a system error.
     *
     * @return array{record: array<string, mixed>, zone: mixed}|null
     */
    private function deletableRecord(int|string $rid): ?array
    {
        $perm_edit = Permission::getEditPermission($this->db);

        // Create RecordRepository to get record details
        $recordRepository = (new RepositoryFactory($this->db, $this->config, $this->backendProvider))->createRecordRepository();
        $record = $recordRepository->getRecordDetailsFromRecordId($rid);
        if (empty($record)) {
            $this->messageService->addSystemError(_("Record not found."));
            return null;
        }
        $user_is_zone_owner = $this->userIsZoneOwner($record['zid']);

        if (!($perm_edit == "all" || (AccessScope::fromString($perm_edit)->isOwnedOnly() && $user_is_zone_owner == "1"))) {
            $this->messageService->addSystemError(_("You do not have the permission to delete this record."));
            return null;
        }

        // Checked after permission, so a refusal never tells a foreign zone's type.
        // Secondary and Consumer zones replicate records from a primary - records are read-only
        if (ZoneType::isReadOnly($this->domainRepository->getDomainType($record['zid']))) {
            $this->messageService->addSystemError(_("You cannot delete records from a read-only zone."));
            return null;
        }

        $zone = $this->domainRepository->getDomainNameById($record['zid']);
        $canEditSubzoneNs = $this->userHasPermission(Permission::PERM_EDIT_NS_SUBZONE);
        if (Permission::isRecordRestrictedForClient($record['type'], $perm_edit, $record['name'], $zone, $canEditSubzoneNs)) {
            $this->messageService->addSystemError(Permission::restrictedRecordTypeMessage($record['type'], 'delete'));
            return null;
        }

        return ['record' => $record, 'zone' => $zone];
    }

    /**
     * @param array<string, mixed> $record
     */
    private function logRecordDeleted(int|string $rid, array $record, mixed $zone): void
    {
        $this->captureChange(function () use ($record, $rid, $zone): void {
            $zoneId = isset($record['zid']) ? (int) $record['zid'] : null;
            $beforeForLog = $record;
            $beforeForLog['id'] = $rid;
            $beforeForLog['zone_name'] = is_string($zone) ? $zone : null;
            $this->changeLogger->logRecordDelete($beforeForLog, $zoneId);
        });
    }

    /**
     * Delete record reference to zone template
     *
     * @param int|string $rid Record ID
     *
     * @return boolean true on success
     */
    public static function deleteRecordZoneTempl($db, int|string $rid): bool
    {
        // SQL record IDs live in records_zone_templ; API record IDs (encoded
        // RecordIdentifier strings) live in records_zone_templ_api. PostgreSQL
        // rejects encoded strings against the integer record_id column, so
        // dispatch by ID type instead of probing both tables.
        if (is_int($rid) || ctype_digit($rid)) {
            $stmt = $db->prepare("DELETE FROM records_zone_templ WHERE record_id = ?");
            $stmt->execute([(int)$rid]);
        } else {
            $stmt = $db->prepare("DELETE FROM records_zone_templ_api WHERE record_id = ?");
            $stmt->execute([$rid]);
        }

        return true;
    }

    /**
     * Get Zone comment
     *
     * @param int $zone_id Zone ID
     *
     * @return string Zone Comment
     */
    public static function getZoneComment($db, int $zone_id): string
    {
        $stmt = $db->prepare("SELECT comment FROM zones WHERE " . CanonicalZoneSql::canonicalIdColumn() . " = ?");
        $stmt->bindValue(1, $zone_id, PDO::PARAM_INT);
        $stmt->execute();
        $comment = $stmt->fetchColumn();

        return $comment ?: '';
    }

    /**
     * Edit the zone comment
     *
     * This function validates it if correct it inserts it into the database.
     *
     * @param int $zone_id Zone ID
     * @param string $comment Comment to set
     *
     * @return boolean true on success
     */
    public function editZoneComment(int $zone_id, string $comment): bool
    {
        $perm_edit = Permission::getEditPermission($this->db);

        $user_is_zone_owner = $this->userIsZoneOwner($zone_id);
        $zone_type = $this->domainRepository->getDomainType($zone_id);

        if (ZoneType::isReadOnly($zone_type) || $perm_edit == "none" || (AccessScope::fromString($perm_edit)->isOwnedOnly() && $user_is_zone_owner == "0")) {
            $this->messageService->addSystemError(_("You do not have the permission to edit this comment."));

            return false;
        } else {
            $query = "SELECT COUNT(*) FROM zones WHERE domain_id = :zone_id";
            $stmt = $this->db->prepare($query);
            $stmt->bindValue(':zone_id', $zone_id, PDO::PARAM_INT);
            $stmt->execute();

            $count = $stmt->fetchColumn();

            if ($count > 0) {
                $query = "UPDATE zones SET comment = :comment WHERE domain_id = :zone_id";
            } else {
                $query = "INSERT INTO zones (domain_id, owner, comment, zone_templ_id) VALUES (:zone_id, NULL, :comment, 0)";
            }
            $stmt = $this->db->prepare($query);
            $stmt->bindValue(':zone_id', $zone_id, PDO::PARAM_INT);
            $stmt->bindValue(':comment', $comment, PDO::PARAM_STR);
            $stmt->execute();
        }
        return true;
    }

    /**
     * An older AFSDB row kept its subtype only in prio; folded in, it may be the same record.
     */
    private function olderPreferenceFormExists(RecordRepositoryInterface $recordRepository, int $zoneId, string $name, string $type, string $content): bool
    {
        if (!in_array(strtoupper($type), RecordType::PREFERENCE_IN_CONTENT, true)) {
            return false;
        }
        foreach ($recordRepository->getRRSetRecords($zoneId, $name, $type) as $stored) {
            $storedContent = (string)($stored['content'] ?? '');
            $folded = RecordType::contentWithPreference($type, $storedContent, (int)($stored['prio'] ?? 0));
            if ($folded !== $storedContent && strcasecmp($folded, $content) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * SQL mode may hold an SVCB or HTTPS row saved with its ech value unquoted, before
     * Poweradmin started quoting it; that row is the same record.
     */
    private function unquotedEchExists(RecordRepositoryInterface $recordRepository, int $zoneId, string $name, string $type, string $content): bool
    {
        $unquoted = DnsFormatter::unquoteEch($type, $content);

        return $unquoted !== null && $recordRepository->recordExists($zoneId, $name, $type, $unquoted);
    }
}
