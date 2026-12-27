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

use PDO;
use Poweradmin\Application\Service\DnsBackendProviderFactory;
use Poweradmin\Application\Service\DnssecProviderFactory;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Domain\Model\ZoneTemplate;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Service\DnsFormatter;
use Poweradmin\Domain\Error\RecordIdNotFoundException;
use Poweradmin\Domain\Error\ZoneIdNotFoundException;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\DnsValidation\IPAddressValidator;
use Poweradmin\Domain\Service\ZoneAccountSyncService;
use Poweradmin\Domain\Service\ZoneTemplateSyncService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Infrastructure\Configuration\ConfigurationInterface;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Service\MessageService;
use Poweradmin\Infrastructure\Database\CanonicalZoneSql;
use Poweradmin\Infrastructure\Database\DbCompat;
use Poweradmin\Infrastructure\Database\TableNameService;
use Poweradmin\Infrastructure\Database\PdnsTable;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Service class for managing domains/zones
 */
class DomainManager implements DomainManagerInterface
{
    private PDO $db;
    private ConfigurationManager $config;
    private MessageService $messageService;
    private SOARecordManagerInterface $soaRecordManager;
    private DomainRepositoryInterface $domainRepository;
    private IPAddressValidator $ipAddressValidator;
    private DnsBackendProvider $backendProvider;
    private LoggerInterface $logger;

    /**
     * Constructor
     *
     * @param PDO $db Database connection
     * @param ConfigurationManager $config Configuration manager
     * @param SOARecordManagerInterface $soaRecordManager SOA record manager
     * @param DomainRepositoryInterface $domainRepository Domain repository
     * @param DnsBackendProvider|null $backendProvider DNS backend provider (auto-created if null)
     */
    public function __construct(
        PDO $db,
        ConfigurationManager $config,
        SOARecordManagerInterface $soaRecordManager,
        DomainRepositoryInterface $domainRepository,
        ?DnsBackendProvider $backendProvider = null,
        ?LoggerInterface $logger = null
    ) {
        $this->db = $db;
        $this->config = $config;
        $this->messageService = new MessageService();
        $this->soaRecordManager = $soaRecordManager;
        $this->domainRepository = $domainRepository;
        $this->ipAddressValidator = new IPAddressValidator();
        $this->backendProvider = $backendProvider ?? DnsBackendProviderFactory::create($db, $config);
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Add a domain to the database
     *
     * @param object $db Database connection
     * @param string $domain A domain name
     * @param int|null $owner Owner ID for domain (null if only groups are assigned)
     * @param string $type Type of domain ['NATIVE','MASTER','SLAVE']
     * @param string $slave_master Master server hostname for domain
     * @param int|string $zone_template ID of zone template ['none' or int]
     *
     * @return boolean true on success
     */
    public function addDomain($db, string $domain, ?int $owner, string $type, string $slave_master, int|string $zone_template, array $groupIds = []): bool
    {
        // Zones are stored without the trailing dot, as ZoneManagementService does
        if ($domain !== '.') {
            $domain = preg_replace('/\.$/D', '', $domain);
        }

        // A bad primaries list must never reach the backend, whatever the caller checked
        if ($type == "SLAVE" && $slave_master !== '' && !$this->ipAddressValidator->areMultipleValidIPs($slave_master)) {
            $this->messageService->addSystemError(_('This is not a valid IPv4 or IPv6 address.'));
            return false;
        }

        $zone_master_add = UserManager::verifyPermission($db, 'zone_master_add');
        $zone_slave_add = UserManager::verifyPermission($db, 'zone_slave_add');

        // TODO: make sure only one is possible if only one is enabled
        if ($zone_master_add || $zone_slave_add) {
            $dns_ns1 = $this->config->get('dns', 'ns1');
            $dns_hostmaster = $this->config->get('dns', 'hostmaster');
            $dns_ttl = $this->config->get('dns', 'ttl');

            if (
                ($domain && $zone_template) ||
                (preg_match('/in-addr.arpa/i', $domain) && $zone_template) ||
                ($type == "SLAVE" && $domain && $slave_master)
            ) {
                // Create zone BEFORE starting the transaction. In API mode,
                // createZone() polls the DB to discover the new domain ID.
                // If called inside a transaction, snapshot isolation can hide
                // the row that PowerDNS wrote on a different connection.
                try {
                    $domain_id = $this->backendProvider->createZone($domain, $type, $slave_master);
                } catch (ZoneIdNotFoundException $e) {
                    // Zone was created via API but DB ID lookup timed out.
                    // Clean up the orphaned zone to avoid unmanaged state.
                    $this->cleanupZoneOnFailure(0, $domain);
                    $this->messageService->addSystemError(_('Failed to create zone in DNS backend.'));
                    return false;
                } catch (\Exception $e) {
                    $this->messageService->addSystemError(sprintf(_('Failed to create zone: %s'), $e->getMessage()));
                    return false;
                }
                if ($domain_id === false) {
                    // API call was rejected (duplicate zone, validation error, etc.)
                    // Zone was NOT created - do not attempt cleanup as it could
                    // delete an existing zone with the same name.
                    $this->messageService->addSystemError(_('Failed to create zone in DNS backend.'));
                    return false;
                }

                $db->beginTransaction();
                try {
                    if ($this->backendProvider->isApiBackend()) {
                        // In API mode, createZone() already inserted the zones row.
                        // Update it with owner and template info instead of creating a duplicate.
                        $stmt = $db->prepare("UPDATE zones SET owner = :owner, zone_templ_id = :zone_template WHERE domain_id = :domain_id");
                        $stmt->bindValue(':domain_id', $domain_id, PDO::PARAM_INT);
                        $stmt->bindValue(':owner', $owner, $owner !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                        $stmt->bindValue(':zone_template', ($zone_template == "none") ? 0 : $zone_template, PDO::PARAM_INT);
                        $stmt->execute();

                        $zone_id = $domain_id;
                    } else {
                        // PowerDNS may reuse the id of a zone deleted outside Poweradmin; drop its leftover ownership
                        foreach (['records_zone_templ', 'zones_groups', 'zones'] as $staleTable) {
                            $stmt = $db->prepare("DELETE FROM $staleTable WHERE domain_id = :domain_id");
                            $stmt->bindValue(':domain_id', $domain_id, PDO::PARAM_INT);
                            $stmt->execute();
                        }

                        $stmt = $db->prepare("INSERT INTO zones (domain_id, owner, zone_templ_id) VALUES (:domain_id, :owner, :zone_template)");
                        $stmt->bindValue(':domain_id', $domain_id, PDO::PARAM_INT);
                        $stmt->bindValue(':owner', $owner, $owner !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                        $stmt->bindValue(':zone_template', ($zone_template == "none") ? 0 : $zone_template, PDO::PARAM_INT);
                        $stmt->execute();

                        $zone_id = $db->lastInsertId();
                    }

                    // Ownerless zones keep their default empty account; no push needed on create
                    if ($owner !== null) {
                        $accountSync = new ZoneAccountSyncService($db, $this->config, $this->backendProvider);
                        $accountSync->syncZoneAccount($domain_id);
                    }

                    // Create sync tracking record if using a template
                    if ($zone_template != "none" && is_numeric($zone_template)) {
                        $syncService = new ZoneTemplateSyncService($db, $this->config, $this->backendProvider);
                        $syncService->createSyncRecord($zone_id, (int)$zone_template);
                        // Mark as synced since we're creating from template
                        $syncService->markZoneAsSynced($zone_id, (int)$zone_template);
                    }

                    // Assign group ownership within the same transaction
                    $uniqueGroupIds = array_unique($groupIds);
                    foreach ($uniqueGroupIds as $groupId) {
                        $stmt = $db->prepare("INSERT INTO zones_groups (domain_id, group_id, created_at) VALUES (:domain_id, :group_id, CURRENT_TIMESTAMP)");
                        $stmt->bindValue(':domain_id', $domain_id, PDO::PARAM_INT);
                        $stmt->bindValue(':group_id', $groupId, PDO::PARAM_INT);
                        $stmt->execute();
                    }

                    if ($type == "SLAVE") {
                        // Master IP is already set by backendProvider->createZone()
                        $db->commit();
                        return true;
                    } else {
                        if ($zone_template == "none" && $domain_id) {
                            $isApiBackend = $this->backendProvider->isApiBackend();
                            if ($isApiBackend) {
                                // Commit zones + zones_groups before SOA update.
                                // addRecord() calls the PowerDNS API which writes
                                // to the same DB. With SQLite, holding a write lock
                                // here would deadlock the PowerDNS write.
                                $db->commit();
                            }

                            $ns1 = $dns_ns1;
                            $hm = DnsHelper::hostmasterName((string)$dns_hostmaster);
                            $ttl = $dns_ttl;

                            // Get SOA parameters from config
                            $soa_refresh = $this->config->get('dns', 'soa_refresh', 28800);
                            $soa_retry = $this->config->get('dns', 'soa_retry', 7200);
                            $soa_expire = $this->config->get('dns', 'soa_expire', 604800);
                            $soa_minimum = $this->config->get('dns', 'soa_minimum', 86400);

                            $serial = date("Ymd") . "00";

                            // Construct complete SOA record with all parameters
                            $soa_content = "$ns1 $hm $serial $soa_refresh $soa_retry $soa_expire $soa_minimum";

                            if (!$this->backendProvider->addRecord($domain_id, $domain, 'SOA', $soa_content, (int)$ttl, 0)) {
                                if (!$isApiBackend) {
                                    $db->rollBack();
                                }
                                $this->cleanupZoneOnFailure($domain_id, $domain);
                                if ($isApiBackend) {
                                    $this->cleanupZoneMetadata($domain_id);
                                }
                                $this->messageService->addSystemError(_('Failed to create SOA record for zone.'));
                                return false;
                            }
                            if (!$isApiBackend) {
                                $db->commit();
                            }
                            return true;
                        } elseif ($domain_id && is_numeric($zone_template)) {
                            $isApiBackend = $this->backendProvider->isApiBackend();
                            if ($isApiBackend) {
                                // Commit zones + zones_groups before template records.
                                // addRecordGetId() polls the DB for records that PowerDNS
                                // writes via a separate connection. Snapshot isolation
                                // inside this transaction would hide those rows.
                                $db->commit();
                            }

                            $dns_ttl = $this->config->get('dns', 'ttl');

                            $templ_records = ZoneTemplate::getZoneTemplRecords($db, $zone_template);
                            if (!empty($templ_records)) {
                                // Process the template records
                                foreach ($templ_records as $r) {
                                    if (self::shouldApplyTemplateRecord($domain, $r["type"])) {
                                        $zoneTemplate = new ZoneTemplate($this->db, $this->config);
                                        // A template name without a [ZONE] placeholder is a bare
                                        // label and has to be qualified with the zone
                                        $name = DnsHelper::restoreZoneSuffix($zoneTemplate->parseTemplateValue($r["name"], $domain), $domain);
                                        $recordType = $r["type"];
                                        $content = DnsFormatter::quoteEch($recordType, $zoneTemplate->parseTemplateValue($r["content"], $domain, $r["type"]));
                                        $ttl = $r["ttl"];
                                        $prio = intval($r["prio"]);
                                        // A template saved before AFSDB kept its subtype in the content still holds a bare hostname
                                        if (in_array(strtoupper((string)$recordType), RecordType::PREFERENCE_IN_CONTENT, true)) {
                                            $content = RecordType::contentWithPreference((string)$recordType, $content, $prio);
                                            $prio = 0;
                                        }

                                        if (!$ttl) {
                                            $ttl = $dns_ttl;
                                        }

                                        try {
                                            $record_id = $this->backendProvider->addRecordGetId($domain_id, $name, $recordType, $content, (int)$ttl, $prio);
                                        } catch (RecordIdNotFoundException $e) {
                                            // Record was created via API but DB ID not found.
                                            // Skip template linkage for this record to avoid
                                            // storing a synthetic ID that breaks cleanup JOINs.
                                            $this->logger->error('Failed to get record ID after API creation: {error}', ['error' => $e->getMessage()]);
                                            continue;
                                        }
                                        if ($record_id === null && $isApiBackend) {
                                            $this->cleanupZoneOnFailure($domain_id, $domain);
                                            $this->cleanupZoneMetadata($domain_id);
                                            $this->messageService->addSystemError(sprintf(_('Failed to create %s record for zone.'), $recordType));
                                            return false;
                                        }
                                        if ($record_id === null) {
                                            $record_id = 0;
                                        }

                                        // Skip template linkage in API mode: record IDs are encoded
                                        // strings that can't be stored in the integer record_id column.
                                        if (!$isApiBackend) {
                                            $stmt = $db->prepare("INSERT INTO records_zone_templ (domain_id, record_id, zone_templ_id) VALUES (:domain_id, :record_id, :zone_templ_id)");
                                            $stmt->execute([
                                                ':domain_id' => $domain_id,
                                                ':record_id' => $record_id,
                                                ':zone_templ_id' => $r['zone_templ_id']
                                            ]);
                                        }
                                    }
                                }
                            }
                            if (!$isApiBackend) {
                                $db->commit();
                            }
                            return true;
                        } else {
                            $db->rollBack();
                            $this->messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s %s'), "addDomain", "could not create zone"));
                            return false;
                        }
                    }
                } catch (\Exception $e) {
                    $wasInTransaction = $db->inTransaction();
                    if ($wasInTransaction) {
                        $db->rollBack();
                    }
                    $this->cleanupZoneOnFailure($domain_id, $domain);
                    // In API mode, the zones row is inserted before beginTransaction(),
                    // so rollBack() won't remove it. Always clean up metadata in that case.
                    if (!$wasInTransaction || $this->backendProvider->isApiBackend()) {
                        $this->cleanupZoneMetadata($domain_id);
                    }
                    $this->messageService->addSystemError(sprintf(_('Failed to create zone: %s'), $e->getMessage()));
                    return false;
                }
            } else {
                $this->messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s'), "addDomain"));
                return false;
            }
        } else {
            $this->messageService->addSystemError(_("You do not have the permission to add a master zone."));
            return false;
        }
    }

    /**
     * Deletes a domain by a given id
     *
     * @param int $id Zone ID
     *
     * @return boolean true on success
     */
    public function deleteDomain(int $id): bool
    {
        $perm_delete = Permission::getDeletePermission($this->db);
        $user_is_zone_owner = UserManager::verifyUserIsOwnerZoneId($this->db, $id);

        if ($perm_delete == "all" || ($perm_delete == "own" && $user_is_zone_owner == "1")) {
            // Get zone name for backend deletion.
            $zoneName = $this->domainRepository->getDomainNameById($id);
            if ($zoneName !== null) {
                // Delete DNS data via backend first (SQL or API).
                // This must happen before local cleanup so that a failure
                // does not leave Poweradmin metadata deleted while DNS zone remains.
                if (!$this->backendProvider->deleteZone($id, $zoneName)) {
                    $this->messageService->addSystemError(_('Failed to delete zone from DNS backend.'));
                    return false;
                }
            } elseif (!$this->backendProvider->isApiBackend()) {
                // Domain name row is gone (out-of-band delete or partial failure)
                // but the SQL backend can still clean up records, domainmetadata,
                // and cryptokeys by domain ID alone.
                $this->backendProvider->deleteZone($id, '');
            }
            // For API backend with missing domain name: skip backend call
            // (API requires the zone name) and proceed to metadata cleanup.

            // Clean up Poweradmin-internal tables in a transaction
            try {
                $this->db->beginTransaction();

                // Get zone_id before deleting zones record for sync cleanup
                $stmt = $this->db->prepare("SELECT id FROM zones WHERE domain_id = :id");
                $stmt->execute([':id' => $id]);
                $zoneId = $stmt->fetchColumn();

                // Clean up zone template sync records if zone exists
                if ($zoneId) {
                    $syncService = new ZoneTemplateSyncService($this->db, $this->config, $this->backendProvider);
                    $syncService->cleanupZoneSyncRecords($zoneId);
                }

                $stmt = $this->db->prepare("DELETE FROM zones WHERE domain_id = :id");
                $stmt->execute([':id' => $id]);

                $stmt = $this->db->prepare("DELETE FROM zones_groups WHERE domain_id = :id");
                $stmt->execute([':id' => $id]);

                $stmt = $this->db->prepare("DELETE FROM records_zone_templ WHERE domain_id = :id");
                $stmt->execute([':id' => $id]);

                $this->detachZoneLogs($id);

                $this->db->commit();
            } catch (\Exception $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                $this->messageService->addSystemError(sprintf(_('Failed to clean up zone metadata: %s'), $e->getMessage()));
                return false;
            }

            return true;
        } else {
            $this->messageService->addSystemError(_("You do not have the permission to delete a zone."));
            return false;
        }
    }

    /**
     * Delete array of domains
     *
     * @param int[] $domains Array of Domain IDs to delete
     *
     * @return boolean true on success
     */
    public function deleteDomains(array $domains): bool
    {
        return $this->deleteDomainsReporting($domains)['failed'] === [];
    }

    /**
     * Like deleteDomains(), but reports which zones were removed so a partial batch can still be audited.
     *
     * @param int[] $domains Array of Domain IDs to delete
     *
     * @return array{deleted: int[], failed: int[]}
     */
    public function deleteDomainsReporting(array $domains): array
    {
        $deleted = [];
        $failed = [];

        foreach ($domains as $id) {
            $perm_edit = Permission::getEditPermission($this->db);
            $user_is_zone_owner = UserManager::verifyUserIsOwnerZoneId($this->db, $id);

            if ($perm_edit == "all" || ($perm_edit == "own" && $user_is_zone_owner == "1")) {
                // Get zone name for backend deletion.
                $zoneName = $this->domainRepository->getDomainNameById($id);
                if ($zoneName !== null) {
                    // Delete DNS data BEFORE the transaction. API deletions are
                    // irreversible, so they must not be inside a transaction that
                    // could roll back and leave metadata pointing to a deleted zone.
                    if (!$this->backendProvider->deleteZone($id, $zoneName)) {
                        $this->messageService->addSystemError(_('Failed to delete zone from DNS backend.'));
                        $failed[] = $id;
                        continue;
                    }
                } elseif (!$this->backendProvider->isApiBackend()) {
                    // Domain name row is gone but SQL backend can still
                    // clean up by domain ID.
                    $this->backendProvider->deleteZone($id, '');
                }

                // Clean up Poweradmin metadata in a transaction
                $this->db->beginTransaction();
                try {
                    // Get zone_id before deleting zones record for sync cleanup
                    $stmt = $this->db->prepare("SELECT id FROM zones WHERE domain_id = :id");
                    $stmt->execute([':id' => $id]);
                    $zoneId = $stmt->fetchColumn();

                    // Clean up zone template sync records if zone exists
                    if ($zoneId) {
                        $syncService = new ZoneTemplateSyncService($this->db, $this->config, $this->backendProvider);
                        $syncService->cleanupZoneSyncRecords($zoneId);
                    }

                    // Clean up Poweradmin-internal tables (always SQL)
                    $stmt = $this->db->prepare("DELETE FROM zones WHERE domain_id = :id");
                    $stmt->execute([':id' => $id]);

                    $stmt = $this->db->prepare("DELETE FROM zones_groups WHERE domain_id = :id");
                    $stmt->execute([':id' => $id]);

                    $stmt = $this->db->prepare("DELETE FROM records_zone_templ WHERE domain_id = :id");
                    $stmt->execute([':id' => $id]);

                    $this->detachZoneLogs($id);

                    $this->db->commit();
                    $deleted[] = $id;
                } catch (\Exception $e) {
                    if ($this->db->inTransaction()) {
                        $this->db->rollBack();
                    }
                    $this->messageService->addSystemError(sprintf(_('Failed to delete zone metadata: %s'), $e->getMessage()));
                    $failed[] = $id;
                }
            } else {
                $this->messageService->addSystemError(_("You do not have the permission to delete a zone."));
                $failed[] = $id;
            }
        }

        return ['deleted' => $deleted, 'failed' => $failed];
    }

    /** Keeps the history for admins but stops a later zone that reuses the id from inheriting it. */
    private function detachZoneLogs(int $zoneId): void
    {
        $this->db->prepare("UPDATE log_zones SET zone_id = NULL WHERE zone_id = :id")->execute([':id' => $zoneId]);
    }

    /**
     * Attempt to clean up a zone created before the transaction on failure.
     *
     * Since createZone() runs outside the transaction (required for API mode
     * snapshot isolation), both SQL and API backends need compensating cleanup
     * when the subsequent transaction fails.
     */
    private function cleanupZoneOnFailure(int $domainId, string $domain): void
    {
        try {
            $this->backendProvider->deleteZone($domainId, $domain);
        } catch (\Exception $e) {
            $this->logger->error('Failed to clean up orphaned zone {domain} after local failure: {error}', ['domain' => $domain, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Clean up already-committed Poweradmin metadata for a zone.
     * Used when the transaction was committed early (API backend)
     * and a subsequent step fails.
     */
    private function cleanupZoneMetadata(int $domainId): void
    {
        try {
            $db = $this->db;
            $db->prepare("DELETE FROM records_zone_templ WHERE domain_id = :did")->execute([':did' => $domainId]);
            $db->prepare("DELETE FROM zones_groups WHERE domain_id = :did")->execute([':did' => $domainId]);
            $db->prepare("DELETE FROM zones WHERE domain_id = :did")->execute([':did' => $domainId]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to clean up zone metadata for domain_id {domainId}: {error}', ['domainId' => $domainId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Change Zone Type
     *
     * @param string $type New Zone Type [NATIVE,MASTER,SLAVE]
     * @param int $id Zone ID
     */
    public function changeZoneType(string $type, int $id): bool
    {
        if (!$this->backendProvider->updateZoneType($id, $type)) {
            $this->messageService->addSystemError(_('Failed to update zone type in DNS backend.'));
            return false;
        }
        return true;
    }

    /**
     * Change Slave Zone's Master IP Address
     *
     * @param int $zone_id Zone ID
     * @param string $ip_slave_master Master IP Address
     */
    public function changeZoneSlaveMaster(int $zone_id, string $ip_slave_master): bool
    {
        if (!$this->ipAddressValidator->areMultipleValidIPs($ip_slave_master)) {
            $this->messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s %s'), "changeZoneSlaveMaster", "This is not a valid IPv4 or IPv6 address: $ip_slave_master"));
            return false;
        }

        if (!$this->backendProvider->updateZoneMaster($zone_id, $ip_slave_master)) {
            $this->messageService->addSystemError(_('Failed to update zone master in DNS backend.'));
            return false;
        }

        return true;
    }

    /**
     * Change owner of a domain
     *
     * @param int $zone_id Zone ID
     * @param int $user_id User ID
     *
     * @return boolean true when succesful
     */
    public static function addOwnerToZone($db, int $zone_id, int $user_id): bool
    {
        if (UserManager::verifyPermission($db, 'zone_meta_edit_others') || (UserManager::verifyPermission($db, 'zone_meta_edit_own') && UserManager::verifyUserIsOwnerZoneId($db, $zone_id))) {
            if (UserManager::isValidUser($db, $user_id)) {
                $stmt = $db->prepare("SELECT COUNT(id) FROM zones WHERE owner = ? AND domain_id = ?");
                $stmt->execute([$user_id, $zone_id]);
                if ($stmt->fetchColumn() == 0) {
                    $zone_templ_id = self::getZoneTemplate($db, $zone_id);
                    if ($zone_templ_id == null) {
                        $zone_templ_id = 0;
                    }
                    $stmt = $db->prepare("INSERT INTO zones (domain_id, owner, zone_templ_id) VALUES(?, ?, ?)");
                    $stmt->execute([$zone_id, $user_id, $zone_templ_id]);

                    self::syncZoneAccountStatic($db, $zone_id);
                    return true;
                } else {
                    $messageService = new MessageService();
                    $messageService->addSystemError(_('The selected user already owns the zone.'));
                    return false;
                }
            } else {
                $messageService = new MessageService();
                $messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s %s'), "addOwnerToZone", "$zone_id / $user_id"));
                return false;
            }
        } else {
            return false;
        }
    }

    /**
     * Give a zone of a user being deleted to a new owner. In API mode the user's named row
     * carries zone_name, so it changes owner instead of going with the user; otherwise the
     * new owner is added as before.
     */
    public static function handOverZone($db, int $zone_id, int $from_user_id, int $to_user_id, ?ConfigurationInterface $config = null): bool
    {
        $config ??= ConfigurationManager::getInstance();
        // Handing a zone to its own owner keeps the "already owns" refusal of addOwnerToZone
        if (
            $to_user_id === $from_user_id
            || !DnsBackendProviderFactory::isApiBackend($config)
            || !(UserManager::verifyPermission($db, 'zone_meta_edit_others') || (UserManager::verifyPermission($db, 'zone_meta_edit_own') && UserManager::verifyUserIsOwnerZoneId($db, $zone_id)))
            || !UserManager::isValidUser($db, $to_user_id)
        ) {
            return self::addOwnerToZone($db, $zone_id, $to_user_id);
        }

        $stmt = $db->prepare("SELECT id FROM zones WHERE owner = :owner AND zone_name IS NOT NULL AND " . CanonicalZoneSql::canonicalIdColumn() . " = :zone_id");
        $stmt->bindValue(':owner', $from_user_id, PDO::PARAM_INT);
        $stmt->bindValue(':zone_id', $zone_id, PDO::PARAM_INT);
        $stmt->execute();
        $namedRows = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $stmt = $db->prepare("SELECT COUNT(id) FROM zones WHERE owner = :owner AND zone_name IS NOT NULL AND " . CanonicalZoneSql::canonicalIdColumn() . " = :zone_id");
        $stmt->bindValue(':owner', $to_user_id, PDO::PARAM_INT);
        $stmt->bindValue(':zone_id', $zone_id, PDO::PARAM_INT);
        $stmt->execute();
        if ((int)$stmt->fetchColumn() > 0) {
            // The new owner holds the zone's named row already, so the deleted user's rows just go
            return true;
        }
        if ($namedRows === []) {
            return self::addOwnerToZone($db, $zone_id, $to_user_id);
        }

        $ownsTransaction = !$db->inTransaction();
        if ($ownsTransaction) {
            $db->beginTransaction();
        }
        try {
            // The new owner's unnamed row would duplicate the named row it now holds
            $stmt = $db->prepare("DELETE FROM zones WHERE zone_name IS NULL AND domain_id = :zone_id AND owner = :owner");
            $stmt->bindValue(':zone_id', $zone_id, PDO::PARAM_INT);
            $stmt->bindValue(':owner', $to_user_id, PDO::PARAM_INT);
            $stmt->execute();
            $stmt = $db->prepare("UPDATE zones SET owner = :owner WHERE id = :id");
            foreach ($namedRows as $rowId) {
                $stmt->bindValue(':owner', $to_user_id, PDO::PARAM_INT);
                $stmt->bindValue(':id', $rowId, PDO::PARAM_INT);
                $stmt->execute();
            }
            if ($ownsTransaction) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        self::syncZoneAccountStatic($db, $zone_id);
        return true;
    }

    /**
     * Delete owner from zone
     *
     * @param int $zone_id Zone ID
     * @param int $user_id User ID
     *
     * @return boolean true on success
     */
    public static function deleteOwnerFromZone($db, int $zone_id, int $user_id): bool
    {
        if (UserManager::verifyPermission($db, 'zone_meta_edit_others') || (UserManager::verifyPermission($db, 'zone_meta_edit_own') && UserManager::verifyUserIsOwnerZoneId($db, $zone_id))) {
            if (UserManager::isValidUser($db, $user_id)) {
                $stmt = $db->prepare("SELECT COUNT(id) FROM zones WHERE domain_id = ?");
                $stmt->execute([$zone_id]);
                if ($stmt->fetchColumn() > 1) {
                    $stmt = $db->prepare("DELETE FROM zones WHERE owner = ? AND domain_id = ?");
                    $stmt->execute([$user_id, $zone_id]);

                    self::syncZoneAccountStatic($db, $zone_id);
                    return true;
                } else {
                    $messageService = new MessageService();
                    $messageService->addSystemError(_('There must be at least one owner for a zone.'));
                    return false;
                }
            } else {
                $messageService = new MessageService();
                $messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s %s'), "deleteOwnerFromZone", "$zone_id / $user_id"));
                return false;
            }
        } else {
            return false;
        }
    }

    /**
     * Get Zone Template ID for Zone ID
     *
     * @param object $db Database connection
     * @param int $zone_id Zone ID
     *
     * @return int Zone Template ID (0 if no template or zone not found)
     */
    public static function getZoneTemplate($db, int $zone_id): int
    {
        $stmt = $db->prepare("SELECT zone_templ_id FROM zones WHERE domain_id = :zone_id");
        $stmt->execute([':zone_id' => $zone_id]);
        $result = $stmt->fetchColumn();

        // Handle NULL (PostgreSQL) or false (no row found)
        if ($result === null || $result === false) {
            return 0;
        }

        return (int) $result;
    }

    /**
     * Update All Zone Records for Zone ID with Zone Template
     *
     * @param string $db_type Database type
     * @param int $dns_ttl Default TTL
     * @param int $zone_id Zone ID to update
     * @param int $zone_template_id Zone Template ID to use for update
     */
    public function updateZoneRecords(string $db_type, int $dns_ttl, int $zone_id, int $zone_template_id): bool
    {
        $perm_edit = Permission::getEditPermission($this->db);
        $user_is_zone_owner = UserManager::verifyUserIsOwnerZoneId($this->db, $zone_id);

        // Template records (SOA and NS included) are written straight to the backend,
        // so applying one needs the same standing as editing those records by hand.
        if ($zone_template_id != 0 && !($perm_edit == "all" || ($perm_edit == "own" && $user_is_zone_owner == "1"))) {
            $this->messageService->addSystemError(_("You do not have the permission to edit this zone."));
            return false;
        }

        $zone_master_add = UserManager::verifyPermission($this->db, 'zone_master_add');
        $zone_slave_add = UserManager::verifyPermission($this->db, 'zone_slave_add');

        // The template records are only rewritten for users who can add zones, so refuse
        // before the old ones are deleted rather than leave the zone without them.
        if ($zone_template_id != 0 && !$zone_master_add && !$zone_slave_add) {
            $this->messageService->addSystemError(_('You do not have permission to add records to this zone.'));
            return false;
        }

        $soa_rec = $this->soaRecordManager->getSOARecord($zone_id);

        $isApiBackend = $this->backendProvider->isApiBackend();

        $tableNameService = new TableNameService($this->config);
        $records_table = $tableNameService->getTable(PdnsTable::RECORDS);

        $conflicts = [];
        $this->db->beginTransaction();
        try {
            $soaKept = false;
            if ($zone_template_id != 0) {
                $templ_records = ZoneTemplate::getZoneTemplRecords($this->db, $zone_template_id);
                // Nothing would replace the SOA this template wrote earlier once the template has none, so it stays
                $templateHasSoa = in_array('SOA', array_column($templ_records, 'type'), true);
                $soaFilter = $templateHasSoa ? '' : " AND r.type <> 'SOA'";

                if ($isApiBackend) {
                    // API mode has no record-to-template mapping, so the old logic
                    // matched on name+type+content and could wipe user-authored
                    // records that happened to mirror a template entry. Leave any
                    // existing records in place; users can prune by hand.
                    $this->logger->info(
                        'Skipping template record cleanup for API zone {zone_id}; '
                        . 'pre-existing records left in place to avoid removing user data.',
                        ['zone_id' => $zone_id, 'zone_template_id' => $zone_template_id]
                    );
                } else {
                    // Delete the template-applied records. Only MySQL can drop the
                    // record and its mapping in one statement; the other backends
                    // delete records here and the mapping is cleared uniformly below.
                    // A link whose record id now belongs to another zone must not reach that record
                    $this->deleteRecordComments(
                        'SELECT ' . DbCompat::castToString($db_type, 'rzt.record_id')
                        . " FROM records_zone_templ rzt INNER JOIN $records_table r ON r.id = rzt.record_id"
                        . ' WHERE rzt.domain_id = :zone_id AND rzt.zone_templ_id = :zone_template_id AND r.domain_id = rzt.domain_id' . $soaFilter,
                        [':zone_id' => $zone_id, ':zone_template_id' => $zone_template_id]
                    );

                    if ($db_type == 'pgsql') {
                        $query = "DELETE FROM $records_table r USING records_zone_templ rzt WHERE rzt.domain_id = :zone_id AND rzt.zone_templ_id = :zone_template_id AND r.id = rzt.record_id AND r.domain_id = rzt.domain_id$soaFilter";
                    } elseif ($db_type == 'sqlite') {
                        $query = "DELETE FROM $records_table WHERE id IN (SELECT r.id FROM $records_table r LEFT JOIN records_zone_templ rzt ON r.id = rzt.record_id"
                            . " WHERE rzt.domain_id = :zone_id AND rzt.zone_templ_id = :zone_template_id AND r.domain_id = rzt.domain_id$soaFilter)";
                    } else {
                        $query = "DELETE r FROM $records_table r LEFT JOIN records_zone_templ rzt ON r.id = rzt.record_id WHERE rzt.domain_id = :zone_id AND rzt.zone_templ_id = :zone_template_id AND r.domain_id = rzt.domain_id$soaFilter";
                    }
                    $stmt = $this->db->prepare($query);
                    $stmt->execute(array(':zone_id' => $zone_id, ':zone_template_id' => $zone_template_id));

                    // Clear the template->record mapping for every backend. Otherwise
                    // pgsql/sqlite leave orphaned rows behind, and on SQLite a reused
                    // rowid could later resolve a stale mapping to an unrelated record.
                    $mappingQuery = "DELETE FROM records_zone_templ WHERE domain_id = :zone_id AND zone_templ_id = :zone_template_id";
                    $mappingParams = [':zone_id' => $zone_id, ':zone_template_id' => $zone_template_id];
                    if (!$templateHasSoa) {
                        $mappingQuery .= " AND record_id NOT IN (SELECT id FROM $records_table WHERE domain_id = :soa_zone_id AND type = 'SOA')";
                        $mappingParams[':soa_zone_id'] = $zone_id;
                    }
                    $mappingStmt = $this->db->prepare($mappingQuery);
                    $mappingStmt->execute($mappingParams);

                    if (!$templateHasSoa) {
                        $linkStmt = $this->db->prepare("SELECT COUNT(*) FROM records_zone_templ WHERE domain_id = :zone_id AND zone_templ_id = :zone_template_id");
                        $linkStmt->execute([':zone_id' => $zone_id, ':zone_template_id' => $zone_template_id]);
                        $soaKept = (int)$linkStmt->fetchColumn() > 0;
                    }
                }

                // Use the permissions we already checked earlier
                if ($zone_master_add || $zone_slave_add) {
                    $domain = $this->domainRepository->getDomainNameById($zone_id);

                    $zoneTemplate = new ZoneTemplate($this->db, $this->config);

                    // Commit before API writes to avoid snapshot isolation issues
                    if ($isApiBackend) {
                        $this->db->commit();
                    }

                    $storedRecords = $templ_records === [] ? [] : $this->backendProvider->getRecordsByZoneId($zone_id);
                    $typesByName = self::recordTypesByName($storedRecords);
                    $storedKeys = array_fill_keys(array_map(fn(array $stored): string => self::recordKey((string) ($stored['name'] ?? ''), (string) ($stored['type'] ?? ''), (string) ($stored['content'] ?? '')), $storedRecords), true);
                    $templateEntriesByName = self::templateEntriesByName($templ_records, (string) $domain, $zoneTemplate);

                    // Process each template record
                    foreach ($templ_records as $r) {
                        if (self::shouldApplyTemplateRecord($domain, $r["type"])) {
                            $name = self::templateRecordName($r, (string) $domain, $zoneTemplate);
                            $recordType = $r["type"];

                            if ($recordType == "SOA") {
                                if ($isApiBackend) {
                                    // In API mode, SOA is managed by PowerDNS; skip SOA template records
                                    continue;
                                }
                                // For SOA records, delete existing ones and use updated SOA record
                                $this->deleteRecordComments(
                                    'SELECT ' . DbCompat::castToString($db_type, 'id') . " FROM $records_table WHERE domain_id = :zone_id AND type = 'SOA'",
                                    [':zone_id' => $zone_id]
                                );
                                // SQLite reuses ids, so a left-over link could later resolve to another record
                                $stmt = $this->db->prepare("DELETE FROM records_zone_templ WHERE record_id IN (SELECT id FROM $records_table WHERE domain_id = :zone_id AND type = 'SOA')");
                                $stmt->execute([':zone_id' => $zone_id]);
                                $stmt = $this->db->prepare("DELETE FROM $records_table WHERE domain_id = :zone_id AND type = 'SOA'");
                                $stmt->execute([':zone_id' => $zone_id]);
                                $content = $this->soaRecordManager->getUpdatedSOARecord($soa_rec);
                                if ($content == "") {
                                    $content = $zoneTemplate->parseTemplateValue($r["content"], $domain, $r["type"]);
                                }
                            } else {
                                $content = DnsFormatter::quoteEch($r["type"], $zoneTemplate->parseTemplateValue($r["content"], $domain, $r["type"]));
                            }

                            $ttl = $r["ttl"];
                            $prio = intval($r["prio"]);
                            // A template saved before AFSDB kept its subtype in the content still holds a bare hostname
                            if (in_array(strtoupper((string)$recordType), RecordType::PREFERENCE_IN_CONTENT, true)) {
                                $content = RecordType::contentWithPreference((string)$recordType, $content, $prio);
                                $prio = 0;
                            }

                            if (!$ttl) {
                                $ttl = $dns_ttl;
                            }

                            // Check if a record with the same name, type, and content already exists
                            $recordExists = $isApiBackend
                                ? $this->backendProvider->recordExists($zone_id, $name, $recordType, $content)
                                : false;

                            if (!$isApiBackend) {
                                $stmt = $this->db->prepare("SELECT COUNT(*) FROM $records_table
                                WHERE domain_id = :zone_id
                                AND name = :name
                                AND type = :type
                                AND content = :content");
                                $stmt->execute([
                                    ':zone_id' => $zone_id,
                                    ':name' => $name,
                                    ':type' => $recordType,
                                    ':content' => $content
                                ]);
                                $recordExists = (int)$stmt->fetchColumn() > 0;
                            }

                            // Only insert if the record doesn't already exist
                            if (!$recordExists) {
                                // The apex SOA and NS stay even beside a stored apex CNAME, so the zone keeps serving
                                $apexAnchor = $recordType === 'SOA' || ($recordType === 'NS' && strtolower(rtrim($name, '.')) === strtolower(DnsHelper::zoneApexName((string) $domain)));
                                if (!$apexAnchor && self::breaksCnameRule($recordType, $typesByName[strtolower($name)] ?? [], count($templateEntriesByName[strtolower($name)] ?? []))) {
                                    // API mode keeps earlier template records, and recordExists misses them when only case differs
                                    if (!isset($storedKeys[self::recordKey($name, $recordType, $content)])) {
                                        $conflicts[] = $name . ' ' . $recordType;
                                    }
                                    continue;
                                }
                                if ($isApiBackend) {
                                    try {
                                        $record_id = $this->backendProvider->addRecordGetId($zone_id, $name, $recordType, $content, (int)$ttl, $prio);
                                    } catch (RecordIdNotFoundException $e) {
                                        $this->logger->error('Failed to get record ID after API creation: {error}', ['error' => $e->getMessage()]);
                                        continue;
                                    }
                                    if ($record_id === null) {
                                        continue;
                                    }
                                } else {
                                    // Insert the record via SQL
                                    $stmt = $this->db->prepare("INSERT INTO $records_table (domain_id, name, type, content, ttl, prio) VALUES (:zone_id, :name, :type, :content, :ttl, :prio)");
                                    $stmt->execute([
                                        ':zone_id' => $zone_id,
                                        ':name' => $name,
                                        ':type' => $recordType,
                                        ':content' => $content,
                                        ':ttl' => $ttl,
                                        ':prio' => $prio
                                    ]);

                                    // Get the new record ID
                                    if ($db_type == 'pgsql') {
                                        $record_id = $this->db->lastInsertId('records_id_seq');
                                    } else {
                                        $record_id = $this->db->lastInsertId();
                                    }
                                }

                                // Link the record to the template in the mapping table
                                // Skip for API-backed records: encoded string IDs can't be stored in INT column
                                if (!$isApiBackend) {
                                    $stmt = $this->db->prepare("INSERT INTO records_zone_templ (domain_id, record_id, zone_templ_id) VALUES (:zone_id, :record_id, :zone_template_id)");
                                    $stmt->execute([
                                        ':zone_id' => $zone_id,
                                        ':record_id' => $record_id,
                                        ':zone_template_id' => $zone_template_id
                                    ]);
                                }
                            }
                        }
                    }
                }
            }

            // A written SOA carries the next serial, a kept one still needs it. A secondary
            // follows its primary's serial, and one raised here would stop its transfers.
            if ($soaKept && !ZoneType::isReadOnly($this->domainRepository->getDomainType($zone_id))) {
                $this->soaRecordManager->updateSOASerial($zone_id);
            }

            // Update the zone's template ID
            $stmt = $this->db->prepare("UPDATE zones
                    SET zone_templ_id = :zone_template_id
                    WHERE domain_id = :zone_id");
            $stmt->execute([
                ':zone_template_id' => $zone_template_id,
                ':zone_id' => $zone_id
            ]);

            // Reconcile zone_template_sync so stale rows for a previous template don't
            // keep showing the zone as out-of-sync after it has been reassigned. A zone
            // shared by several owners has one row per owner, so handle every one.
            $zonesIdStmt = $this->db->prepare("SELECT id FROM zones WHERE domain_id = :domain_id");
            $zonesIdStmt->execute([':domain_id' => $zone_id]);
            $zonesIds = $zonesIdStmt->fetchAll(PDO::FETCH_COLUMN);
            if ($zonesIds) {
                $syncService = new ZoneTemplateSyncService($this->db, $this->config, $this->backendProvider);
                foreach ($zonesIds as $zonesId) {
                    $syncService->removeStaleSyncRecords((int)$zonesId, $zone_template_id);
                    if ($zone_template_id !== 0) {
                        $syncService->createSyncRecord((int)$zonesId, $zone_template_id);
                        if ($conflicts === []) {
                            $syncService->markZoneAsSynced((int)$zonesId, $zone_template_id);
                        }
                    }
                }
            }

            if (!$isApiBackend || $this->db->inTransaction()) {
                $this->db->commit();
            }
        } catch (\Exception $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->messageService->addSystemError(sprintf(_('Failed to update zone records: %s'), $e->getMessage()));
            return false;
        }

        // Template records are written straight to the backend, so rectify here as RecordManager does
        if ($zone_template_id != 0 && $this->domainRepository->getDomainType($zone_id) !== ZoneType::SLAVE) {
            $zoneName = $this->domainRepository->getDomainNameById($zone_id);
            if (is_string($zoneName)) {
                DnssecProviderFactory::rectifyAfterWrite($this->db, $this->config, $zoneName, $this->logger);
            }
        }

        // The other records were written; report the skipped ones and leave the zone out of sync
        if ($conflicts !== []) {
            $this->messageService->addSystemError(sprintf(_('Template records skipped because they conflict with a CNAME at the same name: %s'), implode(', ', $conflicts)));
            return false;
        }

        return true;
    }

    /**
     * SQLite reuses ids, so a link left behind would show the comment on the next record.
     * Runs before the record rows go, because the subquery selects ids from them.
     *
     * @param array<int|string, mixed> $params
     */
    private function deleteRecordComments(string $recordIdList, array $params): void
    {
        $commentsTable = (new TableNameService($this->config))->getTable(PdnsTable::COMMENTS);
        DbCompat::deleteRecordComments($this->db, $commentsTable, $recordIdList, $params);
    }

    /**
     * Decide whether a template record should be inserted into the target zone.
     *
     * Historically IPv4 reverse zones (in-addr.arpa) were limited to NS/SOA because
     * early templates auto-populated A records for webip/mailip. The allowlist now
     * also covers PTR, LUA, CNAME and TXT so legitimate reverse-zone records (e.g.
     * LUA-driven dynamic PTR generation, RFC 2317 classless delegations) are no
     * longer silently dropped. IPv6 reverse zones (ip6.arpa) carry no restriction.
     */
    private const IPV4_REVERSE_TEMPLATE_TYPES = ['NS', 'SOA', 'PTR', 'LUA', 'CNAME', 'TXT'];

    /**
     * The record types the zone holds, keyed by lowercase owner name.
     *
     * @param array<int, array<string, mixed>> $storedRecords
     * @return array<string, list<string>>
     */
    private static function recordTypesByName(array $storedRecords): array
    {
        $typesByName = [];
        foreach ($storedRecords as $record) {
            $name = strtolower(rtrim((string) ($record['name'] ?? ''), '.'));
            $typesByName[$name][] = strtoupper((string) ($record['type'] ?? ''));
        }
        return $typesByName;
    }

    /**
     * A record's identity with case and trailing dots ignored.
     */
    private static function recordKey(string $name, string $type, string $content): string
    {
        return strtolower(rtrim($name, '.')) . ' ' . strtoupper($type) . ' ' . strtolower(rtrim($content, '.'));
    }

    /**
     * The distinct type and content pairs the template writes at each name.
     *
     * @param array<int, array<string, mixed>> $templateRecords
     * @return array<string, array<string, true>>
     */
    private static function templateEntriesByName(array $templateRecords, string $domain, ZoneTemplate $zoneTemplate): array
    {
        $entries = [];
        foreach ($templateRecords as $record) {
            $type = (string) $record['type'];
            if (!self::shouldApplyTemplateRecord($domain, $type)) {
                continue;
            }
            $content = $type === 'SOA' ? '' : DnsFormatter::quoteEch($type, $zoneTemplate->parseTemplateValue((string) $record['content'], $domain));
            $entries[strtolower(self::templateRecordName($record, $domain, $zoneTemplate))][strtoupper($type) . ' ' . $content] = true;
        }
        return $entries;
    }

    /**
     * A template name without a [ZONE] placeholder is a bare label and has to be
     * qualified with the zone.
     *
     * @param array<string, mixed> $record
     */
    private static function templateRecordName(array $record, string $domain, ZoneTemplate $zoneTemplate): string
    {
        return DnsHelper::restoreZoneSuffix($zoneTemplate->parseTemplateValue((string) $record['name'], $domain), $domain);
    }

    /**
     * A CNAME owns its name alone. A template CNAME yields to any stored record or
     * other template entry at its name, so the outcome never depends on row order.
     *
     * @param list<string> $storedTypes
     */
    private static function breaksCnameRule(string $type, array $storedTypes, int $templateEntriesAtName): bool
    {
        if (strtoupper($type) === 'CNAME') {
            return $storedTypes !== [] || $templateEntriesAtName > 1;
        }
        return in_array('CNAME', $storedTypes, true);
    }

    private static function shouldApplyTemplateRecord(string $domain, string $type): bool
    {
        if (!self::isIpv4ReverseZone($domain)) {
            return true;
        }
        return in_array($type, self::IPV4_REVERSE_TEMPLATE_TYPES, true);
    }

    private static function isIpv4ReverseZone(string $domain): bool
    {
        return stripos($domain, 'in-addr.arpa') !== false;
    }

    /** Account sync entry point for the static owner-management methods */
    private static function syncZoneAccountStatic(PDO $db, int $domainId): void
    {
        $config = ConfigurationManager::getInstance();
        if (!$config->get('dns', 'sync_zone_owner_to_account', false)) {
            return;
        }
        $backendProvider = DnsBackendProviderFactory::create($db, $config);
        $accountSync = new ZoneAccountSyncService($db, $config, $backendProvider);
        $accountSync->syncZoneAccount($domainId);
    }
}
