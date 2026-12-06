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
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\DnsFormatter;
use Poweradmin\Domain\Service\DnsRecordValidationServiceInterface;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Service\MessageService;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Poweradmin\Infrastructure\Database\CanonicalZoneSql;

/**
 * Service class for managing DNS records
 */
class RecordManager implements RecordManagerInterface
{
    private PDO $db;
    private ConfigurationManager $config;
    private MessageService $messageService;
    private DnsFormatter $dnsFormatter;
    private DnsRecordValidationServiceInterface $validationService;
    private SOARecordManagerInterface $soaRecordManager;
    private DomainRepositoryInterface $domainRepository;
    private DnsBackendProvider $backendProvider;
    private LoggerInterface $logger;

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
        ?LoggerInterface $logger = null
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

        $user_is_zone_owner = UserManager::verifyUserIsOwnerZoneId($this->db, $zone_id);
        $zone_type = $this->domainRepository->getDomainType($zone_id);

        if ($type == 'SOA' && $perm_edit == "own_as_client") {
            throw new Exception(_("You do not have the permission to add SOA record."));
        }

        if ($type == 'NS' && $perm_edit == "own_as_client") {
            throw new Exception(_("You do not have the permission to add NS record."));
        }

        // LUA content is evaluated by the DNS server, so writing one reaches past
        // the zone the client-level editor administers.
        if ($type == 'LUA' && $perm_edit == "own_as_client") {
            throw new Exception(_("You do not have the permission to add LUA record."));
        }

        // Numeric spellings of the types above (TYPE2, TYPE6, TYPE65402)
        if (Permission::isRecordTypeRestrictedForClient($type, $perm_edit)) {
            throw new Exception(_("You do not have the permission to add a record to this zone."));
        }

        if ($zone_type == "SLAVE" || $perm_edit == "none" || (($perm_edit == "own" || $perm_edit == "own_as_client") && $user_is_zone_owner == "0")) {
            throw new Exception(_("You do not have the permission to add a record to this zone."));
        }

        $dns_hostmaster = $this->config->get('dns', 'hostmaster');
        $dns_ttl = $this->config->get('dns', 'ttl');

        // Add double quotes to content if it is a TXT record and dns_txt_auto_quote is enabled
        $content = $this->dnsFormatter->formatContent($type, $content);

        // Normalize the name BEFORE validation
        $zone = $this->domainRepository->getDomainNameById($zone_id);
        $hostnameValidator = new HostnameValidator($this->config);
        $name = $hostnameValidator->normalizeRecordName($name, $zone);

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

        if ($type != 'SOA') {
            $this->soaRecordManager->updateSOASerial($zone_id);
        }

        $pdnssec_use = $this->config->get('dnssec', 'enabled');
        if ($pdnssec_use) {
            $dnssecProvider = DnssecProviderFactory::create($this->db, $this->config);
            $zone_name = $this->domainRepository->getDomainNameById($zone_id);
            if (is_string($zone_name)) {
                DnssecProviderFactory::rectifyWrittenZone($dnssecProvider, $this->config, $zone_name);
            }
        }

        return true;
    }

    /**
     * Refuse a record type or zone the current user may not add to.
     *
     * @throws Exception With the reason the add is refused
     */
    private function assertAddAllowed(int $zone_id, string $type): void
    {
        $perm_edit = Permission::getEditPermission($this->db);

        $user_is_zone_owner = UserManager::verifyUserIsOwnerZoneId($this->db, $zone_id);
        $zone_type = $this->domainRepository->getDomainType($zone_id);

        if ($type == 'SOA' && $perm_edit == "own_as_client") {
            throw new Exception(_("You do not have the permission to add SOA record."));
        }

        if ($type == 'NS' && $perm_edit == "own_as_client") {
            throw new Exception(_("You do not have the permission to add NS record."));
        }

        // LUA content is evaluated by the DNS server, so writing one reaches past
        // the zone the client-level editor administers.
        if ($type == 'LUA' && $perm_edit == "own_as_client") {
            throw new Exception(_("You do not have the permission to add LUA record."));
        }

        // Numeric spellings of the types above (TYPE2, TYPE6, TYPE65402)
        if (Permission::isRecordTypeRestrictedForClient($type, $perm_edit)) {
            throw new Exception(_("You do not have the permission to add a record to this zone."));
        }

        if ($zone_type == "SLAVE" || $perm_edit == "none" || (($perm_edit == "own" || $perm_edit == "own_as_client") && $user_is_zone_owner == "0")) {
            throw new Exception(_("You do not have the permission to add a record to this zone."));
        }
    }

    /**
     * Why addRecordGetId() would refuse this record on a permission or validation check, or null
     * when it would pass; nothing is written or reported. $rid leaves one stored record out of the
     * CNAME checks, for a replace that deletes it first; the duplicate check is skipped
     * for the same reason. Master does this with addRecordGetId's dry run instead.
     */
    public function recordAddRefusal(int $zone_id, string $name, string $type, string $content, int $ttl, mixed $prio, int|string $rid = -1): ?string
    {
        try {
            $this->assertAddAllowed($zone_id, $type);
        } catch (Exception $e) {
            return $e->getMessage();
        }

        $content = $this->dnsFormatter->formatContent($type, $content);
        $zone = $this->domainRepository->getDomainNameById($zone_id);
        $name = (new HostnameValidator($this->config))->normalizeRecordName($name, $zone);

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
     * @param array|null $comment RRset comment ['content' => string, 'account' => string]; the API
     *                            backend writes it in the same PATCH as the record, SQL ignores it
     * @param int $disabled Whether the record is created disabled (0 or 1)
     *
     * @return int|string|null The new record ID, or null on failure
     * @throws Exception
     */
    public function addRecordGetId(int $zone_id, string $name, string $type, string $content, int $ttl, mixed $prio, ?array $comment = null, int $disabled = 0): int|string|null
    {
        $this->assertAddAllowed($zone_id, $type);

        $dns_hostmaster = $this->config->get('dns', 'hostmaster');
        $dns_ttl = $this->config->get('dns', 'ttl');

        // Add double quotes to content if it is a TXT record and dns_txt_auto_quote is enabled
        $content = $this->dnsFormatter->formatContent($type, $content);

        // Normalize the name BEFORE validation
        $zone = $this->domainRepository->getDomainNameById($zone_id);
        $hostnameValidator = new HostnameValidator($this->config);
        $name = $hostnameValidator->normalizeRecordName($name, $zone);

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
            // The regular insert has no disabled flag; a disabled record is written in one step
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

        if ($type != 'SOA') {
            $this->soaRecordManager->updateSOASerial($zone_id);
        }

        $pdnssec_use = $this->config->get('dnssec', 'enabled');
        if ($pdnssec_use) {
            $dnssecProvider = DnssecProviderFactory::create($this->db, $this->config);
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

        $user_is_zone_owner = UserManager::verifyUserIsOwnerZoneId($this->db, $record['zid']);
        $zone_type = $this->domainRepository->getDomainType($record['zid']);

        // The stored type counts as well: posting a different type would otherwise
        // let a client-level editor rewrite an existing SOA or NS record.
        $affectedTypes = [strtoupper((string)$recordDetails['type']), strtoupper((string)$record['type'])];
        if ($perm_edit == "own_as_client" && in_array('SOA', $affectedTypes, true)) {
            $this->messageService->addSystemError(_("You do not have the permission to edit this SOA record."));

            return false;
        }
        if ($perm_edit == "own_as_client" && in_array('NS', $affectedTypes, true)) {
            $this->messageService->addSystemError(_("You do not have the permission to edit this NS record."));

            return false;
        }
        if ($perm_edit == "own_as_client" && in_array('LUA', $affectedTypes, true)) {
            $this->messageService->addSystemError(_("You do not have the permission to edit this LUA record."));

            return false;
        }
        if (Permission::isRecordTypeRestrictedForClient($affectedTypes[0], $perm_edit) || Permission::isRecordTypeRestrictedForClient($affectedTypes[1], $perm_edit)) {
            $this->messageService->addSystemError(_("You do not have the permission to edit this record."));

            return false;
        }

        // Add double quotes to content if it is a TXT record and dns_txt_auto_quote is enabled
        $record['content'] = $this->dnsFormatter->formatContent($record['type'], $record['content']);

        $dns_ttl = $this->config->get('dns', 'ttl');

        if ($zone_type == "SLAVE" || $perm_edit == "none" || (($perm_edit == "own" || $perm_edit == "own_as_client") && $user_is_zone_owner == "0")) {
            $this->messageService->addSystemError(_("You do not have the permission to edit this record."));
        } else {
            // Normalize the name BEFORE validation
            $zone = $this->domainRepository->getDomainNameById($record['zid']);
            $hostnameValidator = new HostnameValidator($this->config);
            $record['name'] = $hostnameValidator->normalizeRecordName($record['name'], $zone);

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
        if (!$this->mayDeleteRecord($rid)) {
            return false;
        }

        return $this->backendProvider->deleteRecord($rid);
    }

    public function replaceRecords(array $recordIds, callable $write): array
    {
        foreach ($recordIds as $rid) {
            if (!$this->mayDeleteRecord($rid)) {
                return ['ids' => null, 'refused' => $rid];
            }
        }

        return ['ids' => $write(), 'refused' => null];
    }

    /**
     * The checks deleteRecord() runs before it deletes; a refusal is recorded as a system error.
     */
    private function mayDeleteRecord(int|string $rid): bool
    {
        $perm_edit = Permission::getEditPermission($this->db);

        // Create RecordRepository to get record details
        $recordRepository = (new RepositoryFactory($this->db, $this->config, $this->backendProvider))->createRecordRepository();
        $record = $recordRepository->getRecordDetailsFromRecordId($rid);
        if (empty($record)) {
            $this->messageService->addSystemError(_("Record not found."));
            return false;
        }
        $user_is_zone_owner = UserManager::verifyUserIsOwnerZoneId($this->db, $record['zid']);

        if (!($perm_edit == "all" || (($perm_edit == "own" || $perm_edit == "own_as_client") && $user_is_zone_owner == "1"))) {
            $this->messageService->addSystemError(_("You do not have the permission to delete this record."));
            return false;
        }

        if ($record['type'] == "SOA" && $perm_edit == "own_as_client") {
            $this->messageService->addSystemError(_('You do not have the permission to delete SOA records.'));
            return false;
        }

        if ($record['type'] == "NS" && $perm_edit == "own_as_client") {
            $this->messageService->addSystemError(_('You do not have the permission to delete NS records.'));
            return false;
        }

        if ($record['type'] == "LUA" && $perm_edit == "own_as_client") {
            $this->messageService->addSystemError(_('You do not have the permission to delete LUA records.'));
            return false;
        }

        if (Permission::isRecordTypeRestrictedForClient((string)$record['type'], $perm_edit)) {
            $this->messageService->addSystemError(_("You do not have the permission to delete this record."));
            return false;
        }

        return true;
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
        // records_zone_templ.record_id is integer-only and never references API-mode encoded IDs.
        if (!is_int($rid) && !ctype_digit($rid)) {
            return true;
        }

        $stmt = $db->prepare("DELETE FROM records_zone_templ WHERE record_id = ?");
        $stmt->execute([(int)$rid]);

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

        $user_is_zone_owner = UserManager::verifyUserIsOwnerZoneId($this->db, $zone_id);
        $zone_type = $this->domainRepository->getDomainType($zone_id);

        if ($zone_type == "SLAVE" || $perm_edit == "none" || (($perm_edit == "own" || $perm_edit == "own_as_client") && $user_is_zone_owner == "0")) {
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
