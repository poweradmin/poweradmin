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
use Poweradmin\Domain\Model\MetadataDefinitions;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Model\ZoneTemplate;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Error\RecordIdNotFoundException;
use Poweradmin\Domain\Error\ZoneIdNotFoundException;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\DnsValidation\IPAddressValidator;
use Poweradmin\Domain\Service\PermissionService;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\Service\ZoneAccountSyncService;
use Poweradmin\Domain\Service\ZoneTemplateSyncService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use Poweradmin\Infrastructure\Repository\DbRecordCommentRepository;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Service\MessageService;
use Poweradmin\Infrastructure\Database\TableNameService;
use Poweradmin\Infrastructure\Database\PdnsTable;
use Poweradmin\Infrastructure\Database\CanonicalZoneSql;
use Poweradmin\Infrastructure\Database\SharedZoneIds;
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
    private RecordChangeLogger $changeLogger;
    private ?PermissionService $permissionService = null;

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
        ?LoggerInterface $logger = null,
        ?RecordChangeLogger $changeLogger = null
    ) {
        $this->db = $db;
        $this->config = $config;
        $this->messageService = new MessageService();
        $this->soaRecordManager = $soaRecordManager;
        $this->domainRepository = $domainRepository;
        $this->ipAddressValidator = new IPAddressValidator();
        $this->backendProvider = $backendProvider ?? DnsBackendProviderFactory::create($db, $config);
        $this->logger = $logger ?? new NullLogger();
        $this->changeLogger = $changeLogger ?? new RecordChangeLogger($db);
    }

    private function captureChange(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            $this->logger->warning('Failed to write zone change log: {error}', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Check if the logged-in user owns the zone directly or via group membership.
     * Static so the static owner-management methods can share it.
     */
    private static function currentUserOwnsZone($db, int $zoneId): bool
    {
        $userId = (new UserContextService())->getLoggedInUserId();
        if ($userId === null) {
            return false;
        }
        $userRepository = new DbUserRepository($db, ConfigurationManager::getInstance());
        return $userRepository->userOwnsZone($userId, $zoneId);
    }

    /**
     * Check if the logged-in user has the given permission (admins always pass)
     */
    private function userHasPermission(string $permission): bool
    {
        $userId = (new UserContextService())->getLoggedInUserId();
        if ($userId === null) {
            return false;
        }
        $this->permissionService ??= new PermissionService(new DbUserRepository($this->db, ConfigurationManager::getInstance()));
        return $this->permissionService->hasPermission($userId, $permission);
    }

    /**
     * Snapshot a zone's metadata-relevant fields (type and master IP) for the
     * change log. Distinct from {@see snapshotZoneForLog()}, which only carries
     * id/name/type and is used for zone create/delete entries.
     *
     * Uses the backend provider's lightweight zone lookup rather than the
     * repository's getZoneInfoFromId(), which aggregates record_count and
     * would turn a metadata edit into O(records) work on large zones.
     *
     * @return array{id:int,name:?string,type:?string,master:?string}|null
     */
    private function snapshotZoneMetadataForLog(int $zoneId): ?array
    {
        try {
            $zone = $this->backendProvider->getZoneById($zoneId);
        } catch (Throwable $e) {
            $this->logger->warning('Failed to snapshot zone for change log: {error}', ['error' => $e->getMessage()]);
            return null;
        }

        if ($zone === null || empty($zone['name'])) {
            return null;
        }

        return [
            'id' => $zoneId,
            'name' => $zone['name'],
            'type' => $zone['type'] ?? null,
            'master' => $zone['master'] ?? null,
        ];
    }

    /**
     * Add a domain to the database
     *
     * @param object $db Database connection
     * @param string $domain A domain name
     * @param int|null $owner Owner ID for domain (null if only groups are assigned)
     * @param string $type Type of domain ['NATIVE','MASTER','SLAVE','PRODUCER','CONSUMER']
     * @param string $slave_master Master server hostname, required for kinds that replicate from a primary
     * @param int|string $zone_template ID of zone template ['none' or int]
     * @param array $groupIds Group IDs to assign as zone owners
     * @param string|null $soaEditApi SOA-EDIT-API policy for the new zone; 'OFF' disables, null uses the dns.soa_edit_api config default
     *
     * @return boolean true on success
     */
    public function addDomain($db, string $domain, ?int $owner, string $type, string $slave_master, int|string $zone_template, array $groupIds = [], ?string $soaEditApi = null): bool
    {
        // Zones are stored without the trailing dot, as ZoneManagementService does
        if ($domain !== '.') {
            $domain = preg_replace('/\.$/D', '', $domain);
        }

        // Last-resort guard: not every caller whitelists the kind, and an unknown
        // string would otherwise be written straight into the zone type.
        if (!in_array(strtoupper($type), ZoneType::getAllTypes(), true)) {
            $this->messageService->addSystemError(_('Invalid or unexpected input given.'));
            return false;
        }

        $zone_master_add = $this->userHasPermission('zone_master_add');
        $zone_slave_add = $this->userHasPermission('zone_slave_add');
        // Keeps the original string for MASTER/NATIVE zones, which pass '' here, and for
        // anything that fails validation - addDomain has never validated this argument.
        $slave_master = $this->normalizeMasterList($slave_master) ?? $slave_master;

        // TODO: make sure only one is possible if only one is enabled
        if ($zone_master_add || $zone_slave_add) {
            $dns_ns1 = $this->config->get('dns', 'ns1');
            $dns_hostmaster = $this->config->get('dns', 'hostmaster');
            $dns_ttl = $this->config->get('dns', 'ttl');

            // A replicating kind is inert without a primary, so require one rather
            // than letting the template slot alone satisfy the guard.
            $hasRequiredArgs = ZoneType::replicatesFromPrimary($type)
                ? (bool)($domain && $slave_master)
                : (bool)($domain && $zone_template);

            if ($hasRequiredArgs) {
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

                if (!ZoneType::replicatesFromPrimary($type)) {
                    $this->applySerialPolicy($domain_id, $domain, $soaEditApi);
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
                        // PowerDNS may hand out the id of a zone deleted outside Poweradmin, whose key scopes must not carry over
                        SharedZoneIds::pointApiKeyScopesAtNoZone($db, (int)$domain_id);
                        // Rows left by a zone deleted outside Poweradmin must not grant access to the new zone
                        foreach (['zones', 'zones_groups', 'records_zone_templ'] as $staleTable) {
                            $db->prepare("DELETE FROM $staleTable WHERE domain_id = :id")->execute([':id' => $domain_id]);
                        }
                        $stmt = $db->prepare("INSERT INTO zones (domain_id, owner, zone_templ_id) VALUES (:domain_id, :owner, :zone_template)");
                        $stmt->bindValue(':domain_id', $domain_id, PDO::PARAM_INT);
                        $stmt->bindValue(':owner', $owner, $owner !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                        $stmt->bindValue(':zone_template', ($zone_template == "none") ? 0 : $zone_template, PDO::PARAM_INT);
                        $stmt->execute();

                        // Pass the Postgres sequence name explicitly; MySQL/SQLite ignore it.
                        $zone_id = $db->lastInsertId('zones_id_seq');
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

                    if (ZoneType::replicatesFromPrimary($type)) {
                        // Records arrive by transfer, so skip the apex SOA and any template
                        // records. Master IP is already set by backendProvider->createZone().
                        $db->commit();
                        $this->captureChange(function () use ($domain_id, $domain, $type, $slave_master, $owner): void {
                            $this->changeLogger->logZoneCreate([
                                'id' => $domain_id,
                                'name' => $domain,
                                'type' => $type,
                                'master' => $slave_master,
                                'owner' => $owner,
                            ]);
                        });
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
                            $this->captureChange(function () use ($domain_id, $domain, $type, $owner): void {
                                $this->changeLogger->logZoneCreate([
                                    'id' => $domain_id,
                                    'name' => $domain,
                                    'type' => $type,
                                    'owner' => $owner,
                                ]);
                            });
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

                            $templ_records = ZoneTemplate::getZoneTemplRecords($db, (int)$zone_template);
                            if (!empty($templ_records)) {
                                // Process the template records
                                foreach ($templ_records as $r) {
                                    if (self::shouldApplyTemplateRecord($domain, $r["type"])) {
                                        $zoneTemplate = new ZoneTemplate($this->db, $this->config);
                                        // A template name without a [ZONE] placeholder is a bare
                                        // label and has to be qualified with the zone
                                        $name = strtolower(DnsHelper::restoreZoneSuffix($zoneTemplate->parseTemplateValue($r["name"], $domain), $domain));
                                        $recordType = $r["type"];
                                        $content = $zoneTemplate->parseTemplateValue($r["content"], $domain, $recordType);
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

                                        // Link the record to the template so future template
                                        // edits can remove it precisely. SQL records use
                                        // INT-keyed records_zone_templ; API records use
                                        // string-keyed records_zone_templ_api.
                                        if ($isApiBackend) {
                                            $stmt = $db->prepare("INSERT INTO records_zone_templ_api (domain_id, record_id, zone_templ_id) VALUES (:domain_id, :record_id, :zone_templ_id)");
                                            $stmt->bindValue(':domain_id', $domain_id, PDO::PARAM_INT);
                                            $stmt->bindValue(':record_id', (string) $record_id, PDO::PARAM_STR);
                                            $stmt->bindValue(':zone_templ_id', (int) $r['zone_templ_id'], PDO::PARAM_INT);
                                            $stmt->execute();
                                        } else {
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
                            $this->captureChange(function () use ($domain_id, $domain, $type, $zone_template, $owner): void {
                                $this->changeLogger->logZoneCreate([
                                    'id' => $domain_id,
                                    'name' => $domain,
                                    'type' => $type,
                                    'template_id' => (int) $zone_template,
                                    'owner' => $owner,
                                ]);
                            });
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
        $user_is_zone_owner = self::currentUserOwnsZone($this->db, $id);

        if ($perm_delete == "all" || ($perm_delete == "own" && $user_is_zone_owner == "1")) {
            // Get zone name for backend deletion.
            $zoneName = $this->domainRepository->getDomainNameById($id);

            // Snapshot zone metadata + record count BEFORE deletion for the audit log.
            $zoneSnapshot = $this->snapshotZoneForLog($id, $zoneName);
            $recordCountBefore = $this->countRecordsForZone($id);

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
                $stmt->bindValue(':id', $id, PDO::PARAM_INT);
                $stmt->execute();
                $zoneId = $stmt->fetchColumn();

                // Clean up zone template sync records if zone exists
                if ($zoneId) {
                    $syncService = new ZoneTemplateSyncService($this->db, $this->config, $this->backendProvider);
                    $syncService->cleanupZoneSyncRecords($zoneId);
                }

                $sharedId = DnsBackendProviderFactory::isApiBackend($this->config) && SharedZoneIds::isShared($this->db, (int)$id);
                $this->releaseIdsOpenedByRowsOf($id);
                $stmt = $this->db->prepare("DELETE FROM zones WHERE domain_id = :id");
                $stmt->bindValue(':id', $id, PDO::PARAM_INT);
                $stmt->execute();

                $stmt = $this->db->prepare("DELETE FROM zones_groups WHERE domain_id = :id");
                $stmt->execute([':id' => $id]);

                $stmt = $this->db->prepare("DELETE FROM records_zone_templ WHERE domain_id = :id");
                $stmt->execute([':id' => $id]);

                $stmt = $this->db->prepare("DELETE FROM records_zone_templ_api WHERE domain_id = :id");
                $stmt->execute([':id' => $id]);

                if (!$sharedId) {
                    SharedZoneIds::detachZoneHistory($this->db, (int)$id);
                }

                $this->db->commit();
            } catch (\Exception $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                $this->messageService->addSystemError(sprintf(_('Failed to clean up zone metadata: %s'), $e->getMessage()));
                return false;
            }

            $this->captureChange(function () use ($zoneSnapshot, $recordCountBefore): void {
                $this->changeLogger->logZoneDelete($zoneSnapshot, $recordCountBefore);
            });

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
        return $this->deleteDomainsReport($domains)['failed'] === [];
    }

    /**
     * Delete array of domains and report each outcome, so a caller can audit the zones that
     * went even when another one in the batch failed.
     *
     * @param int[] $domains Array of Domain IDs to delete
     *
     * @return array{deleted: int[], failed: int[]}
     */
    public function deleteDomainsReport(array $domains): array
    {
        $deleted = [];
        $failed = [];

        foreach ($domains as $id) {
            $perm_delete = Permission::getDeletePermission($this->db);
            $user_is_zone_owner = self::currentUserOwnsZone($this->db, $id);

            if ($perm_delete == "all" || ($perm_delete == "own" && $user_is_zone_owner == "1")) {
                // Get zone name for backend deletion.
                $zoneName = $this->domainRepository->getDomainNameById($id);

                // Snapshot for audit log
                $zoneSnapshot = $this->snapshotZoneForLog($id, $zoneName);
                $recordCountBefore = $this->countRecordsForZone($id);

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
                    $stmt->bindValue(':id', $id, PDO::PARAM_INT);
                    $stmt->execute();
                    $zoneId = $stmt->fetchColumn();

                    // Clean up zone template sync records if zone exists
                    if ($zoneId) {
                        $syncService = new ZoneTemplateSyncService($this->db, $this->config, $this->backendProvider);
                        $syncService->cleanupZoneSyncRecords($zoneId);
                    }

                    $sharedId = DnsBackendProviderFactory::isApiBackend($this->config) && SharedZoneIds::isShared($this->db, (int)$id);
                    $this->releaseIdsOpenedByRowsOf($id);
                    // Clean up Poweradmin-internal tables (always SQL)
                    $stmt = $this->db->prepare("DELETE FROM zones WHERE domain_id = :id");
                    $stmt->bindValue(':id', $id, PDO::PARAM_INT);
                    $stmt->execute();

                    $stmt = $this->db->prepare("DELETE FROM zones_groups WHERE domain_id = :id");
                    $stmt->execute([':id' => $id]);

                    $stmt = $this->db->prepare("DELETE FROM records_zone_templ WHERE domain_id = :id");
                    $stmt->execute([':id' => $id]);

                    $stmt = $this->db->prepare("DELETE FROM records_zone_templ_api WHERE domain_id = :id");
                    $stmt->execute([':id' => $id]);

                    if (!$sharedId) {
                        SharedZoneIds::detachZoneHistory($this->db, (int)$id);
                    }

                    $this->db->commit();
                    $deleted[] = $id;

                    $this->captureChange(function () use ($zoneSnapshot, $recordCountBefore): void {
                        $this->changeLogger->logZoneDelete($zoneSnapshot, $recordCountBefore);
                    });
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

    /**
     * Apply the SOA serial policy (SOA-EDIT / SOA-EDIT-API) to a new zone.
     *
     * The per-zone SOA-EDIT-API choice wins over the dns.soa_edit_api config
     * default; 'OFF' explicitly disables the policy (in API mode this clears
     * the server-applied default). SOA-EDIT comes from dns.soa_edit only.
     * Values are validated against the same choice sets the UI offers, so
     * config restrictions hold everywhere. Failures are logged but never
     * fail zone creation.
     */
    private function applySerialPolicy(int $domainId, string $domain, ?string $soaEditApi): void
    {
        if ($soaEditApi === null || $soaEditApi === '') {
            $soaEditApi = (string)$this->config->get('dns', 'soa_edit_api', '');
        }
        $soaEdit = (string)$this->config->get('dns', 'soa_edit', '');

        $properties = [];

        if ($soaEditApi !== '') {
            if (in_array($soaEditApi, MetadataDefinitions::getSoaEditApiChoices($this->config), true)) {
                $properties['soa_edit_api'] = $soaEditApi === MetadataDefinitions::SOA_EDIT_API_OFF ? '' : $soaEditApi;
            } else {
                $this->logger->warning('Ignoring invalid or not offered SOA-EDIT-API value: {value}', ['value' => $soaEditApi]);
            }
        }

        if ($soaEdit !== '') {
            if (in_array($soaEdit, MetadataDefinitions::getOfferedOptions('SOA-EDIT', $this->config) ?? [], true)) {
                $properties['soa_edit'] = $soaEdit;
            } else {
                $this->logger->warning('Ignoring invalid or not offered dns.soa_edit value: {value}', ['value' => $soaEdit]);
            }
        }

        if ($properties === []) {
            return;
        }

        try {
            if (!$this->backendProvider->setZoneSerialPolicy($domainId, $domain, $properties)) {
                $this->logger->warning('Failed to set SOA serial policy on new zone {id}', ['id' => $domainId]);
            }
        } catch (\Exception $e) {
            $this->logger->warning('Failed to set SOA serial policy on new zone {id}: {error}', ['id' => $domainId, 'error' => $e->getMessage()]);
        }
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
     * Before the zones rows of $id go in API mode: an id one of them opens may open another zone afterwards.
     */
    private function releaseIdsOpenedByRowsOf(int $id): void
    {
        if (!$this->backendProvider->isApiBackend()) {
            return;
        }
        $stmt = $this->db->prepare("SELECT id FROM zones WHERE domain_id = :id AND zone_name IS NOT NULL");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        SharedZoneIds::releaseIdsOpenedByRows($this->db, $stmt->fetchAll(PDO::FETCH_COLUMN), $this->logger);
    }

    /**
     * Clean up already-committed Poweradmin metadata for a zone.
     * Used when the transaction was committed early (API backend)
     * and a subsequent step fails.
     */
    private function cleanupZoneMetadata(int $domainId): void
    {
        try {
            $this->releaseIdsOpenedByRowsOf($domainId);
            $db = $this->db;
            $db->prepare("DELETE FROM records_zone_templ WHERE domain_id = :did")->execute([':did' => $domainId]);
            $db->prepare("DELETE FROM records_zone_templ_api WHERE domain_id = :did")->execute([':did' => $domainId]);
            $db->prepare("DELETE FROM zones_groups WHERE domain_id = :did")->execute([':did' => $domainId]);
            $zonesDeleteStmt = $db->prepare("DELETE FROM zones WHERE domain_id = :did");
            $zonesDeleteStmt->bindValue(':did', $domainId, PDO::PARAM_INT);
            $zonesDeleteStmt->execute();
        } catch (\Exception $e) {
            $this->logger->error('Failed to clean up zone metadata for domain_id {domainId}: {error}', ['domainId' => $domainId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Capture a minimal zone snapshot suitable for the change log.
     * Tolerates missing data (out-of-band deletes leave $zoneName null).
     */
    private function snapshotZoneForLog(int $domainId, ?string $zoneName): array
    {
        $type = null;
        try {
            $type = $this->domainRepository->getDomainType($domainId);
        } catch (Throwable $e) {
            // Type lookup is best-effort; the log still gets a row with null type.
        }

        return [
            'id' => $domainId,
            'name' => $zoneName,
            'type' => $type,
        ];
    }

    /**
     * Count records in a zone before deletion. Used to summarize how many
     * records were removed by a zone delete in the audit log.
     */
    private function countRecordsForZone(int $domainId): int
    {
        try {
            $tableNameService = new TableNameService($this->config);
            $records_table = $tableNameService->getTable(PdnsTable::RECORDS);
            $stmt = $this->db->prepare("SELECT COUNT(*) FROM $records_table WHERE domain_id = :did");
            $stmt->bindValue(':did', $domainId, PDO::PARAM_INT);
            $stmt->execute();
            return (int) $stmt->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }

    private function userCanEditZoneMetadata(int $zoneId): bool
    {
        if ($this->userHasPermission('zone_meta_edit_others')) {
            return true;
        }
        if (
            $this->userHasPermission('zone_meta_edit_own')
            && self::currentUserOwnsZone($this->db, $zoneId)
        ) {
            return true;
        }
        return false;
    }

    /**
     * Request an immediate AXFR transfer of a secondary zone from its master.
     *
     * @param int $id Zone ID
     */
    public function retrieveZone(int $id): bool
    {
        return $this->backendProvider->retrieveZone($id);
    }

    /**
     * Change Zone Type
     *
     * @param string $type New Zone Type [NATIVE,MASTER,SLAVE]
     * @param int $id Zone ID
     */
    public function changeZoneType(string $type, int $id): bool
    {
        if (!$this->userCanEditZoneMetadata($id)) {
            $this->messageService->addSystemError(_('You do not have the permission to edit zone metadata.'));
            return false;
        }

        $beforeZone = $this->snapshotZoneMetadataForLog($id);

        if (!$this->backendProvider->updateZoneType($id, $type)) {
            $this->messageService->addSystemError(_('Failed to update zone type in DNS backend.'));
            return false;
        }

        if ($beforeZone !== null) {
            $afterZone = $this->snapshotZoneMetadataForLog($id) ?? array_merge($beforeZone, ['type' => $type]);
            $this->captureChange(function () use ($beforeZone, $afterZone): void {
                $this->changeLogger->logZoneMetadataEdit($beforeZone, $afterZone);
            });
        }

        return true;
    }

    /**
     * Collapse a master list to the one spelling the DomainManager write paths store.
     *
     * The forms submit several masters as one comma-separated string, and the v2 API
     * normalizes its own copy the same way, so agreeing on one spelling here stops a zone
     * sync from rewriting the row purely over spacing. Returns null when the list does not
     * validate, which lets addDomain() pass the original through - it does not validate its
     * input today and must not start failing here.
     */
    private function normalizeMasterList(string $masters): ?string
    {
        $validation = $this->ipAddressValidator->validateMultipleIPs($masters);

        return $validation->isValid() ? implode(',', $validation->getData()) : null;
    }

    /**
     * Change Slave Zone's Master IP Address
     *
     * @param int $zone_id Zone ID
     * @param string $ip_slave_master Master IP Address
     */
    public function changeZoneSlaveMaster(int $zone_id, string $ip_slave_master): bool
    {
        if (!$this->userCanEditZoneMetadata($zone_id)) {
            $this->messageService->addSystemError(_('You do not have the permission to edit zone metadata.'));
            return false;
        }

        $normalized = $this->normalizeMasterList($ip_slave_master);
        if ($normalized === null) {
            $this->messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s %s'), "changeZoneSlaveMaster", "This is not a valid IPv4 or IPv6 address: $ip_slave_master"));
            return false;
        }

        $ip_slave_master = $normalized;

        $beforeZone = $this->snapshotZoneMetadataForLog($zone_id);

        if (!$this->backendProvider->updateZoneMaster($zone_id, $ip_slave_master)) {
            $this->messageService->addSystemError(_('Failed to update zone master in DNS backend.'));
            return false;
        }

        if ($beforeZone !== null) {
            $afterZone = $this->snapshotZoneMetadataForLog($zone_id) ?? array_merge($beforeZone, ['master' => $ip_slave_master]);
            $this->captureChange(function () use ($beforeZone, $afterZone): void {
                $this->changeLogger->logZoneMetadataEdit($beforeZone, $afterZone);
            });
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
        if (self::currentUserCanEditZoneMeta($db, $zone_id)) {
            $userRepository = new DbUserRepository($db, ConfigurationManager::getInstance());
            if ($userRepository->getUserById($user_id) !== null) {
                $stmt = $db->prepare("SELECT COUNT(id) FROM zones WHERE owner = ? AND domain_id = ?");
                $stmt->bindValue(1, $user_id, PDO::PARAM_INT);
                $stmt->bindValue(2, $zone_id, PDO::PARAM_INT);
                $stmt->execute();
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

    private static function currentUserCanEditZoneMeta($db, int $zone_id): bool
    {
        $currentUserId = (new UserContextService())->getLoggedInUserId();
        $permissionService = new PermissionService(new DbUserRepository($db, ConfigurationManager::getInstance()));

        return $currentUserId !== null && ($permissionService->hasPermission($currentUserId, 'zone_meta_edit_others')
            || ($permissionService->hasPermission($currentUserId, 'zone_meta_edit_own') && $permissionService->userOwnsZone($currentUserId, $zone_id)));
    }

    /**
     * Give a zone of a user being deleted to a new owner. In API mode the user's named row
     * carries the zone, so it changes owner rather than going with the user; otherwise, and
     * when the user holds only an extra-owner row, the new owner is added as before.
     */
    public static function handOverZone(PDO $db, int $zone_id, int $from_user_id, int $to_user_id): bool
    {
        $config = ConfigurationManager::getInstance();
        // Handing a zone to its own owner keeps the "already owns" refusal of addOwnerToZone
        if (
            $to_user_id === $from_user_id
            || !DnsBackendProviderFactory::isApiBackend($config)
            || !self::currentUserCanEditZoneMeta($db, $zone_id)
            || (new DbUserRepository($db, $config))->getUserById($to_user_id) === null
        ) {
            return self::addOwnerToZone($db, $zone_id, $to_user_id);
        }

        $stmt = $db->prepare("SELECT id FROM zones WHERE owner = :owner AND zone_name IS NOT NULL AND " . CanonicalZoneSql::canonicalIdColumn() . " = :zone_id");
        $stmt->bindValue(':owner', $from_user_id, PDO::PARAM_INT);
        $stmt->bindValue(':zone_id', $zone_id, PDO::PARAM_INT);
        $stmt->execute();
        $namedRows = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if ($namedRows !== [] && SharedZoneIds::isShared($db, $zone_id)) {
            // The permission check saw the zone the id opens, so only that row may move
            $stmt = $db->prepare(CanonicalZoneSql::selectByZoneId('id, owner'));
            CanonicalZoneSql::bindZoneId($stmt, $zone_id);
            $stmt->execute();
            $opened = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($opened) || (int)$opened['owner'] !== $from_user_id) {
                // An owner added on the id would go to the zone it opens, not to this user's zone
                return false;
            }
            $namedRows = [(int)$opened['id']];
        }
        if ($namedRows === []) {
            return self::addOwnerToZone($db, $zone_id, $to_user_id);
        }

        $ownsTransaction = !$db->inTransaction();
        if ($ownsTransaction) {
            $db->beginTransaction();
        }
        try {
            // The new owner's extra row would duplicate the named row it now holds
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
            if ($ownsTransaction) {
                self::rollBackIfOpen($db);
            }
            throw $e;
        }

        self::syncZoneAccountStatic($db, $zone_id);
        return true;
    }

    /** Some drivers end the transaction themselves when a statement fails. */
    private static function rollBackIfOpen(PDO $db): void
    {
        if ($db->inTransaction()) {
            $db->rollBack();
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
        $stmt->bindValue(':zone_id', $zone_id, PDO::PARAM_INT);
        $stmt->execute();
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
        $conflicts = [];
        $updated = $this->applyZoneTemplate($db_type, $dns_ttl, $zone_id, $zone_template_id, $conflicts);
        // Template records are written straight to the backend, so rectify here as RecordManager does
        if ($updated && $zone_template_id != 0 && !ZoneType::isReadOnly($this->domainRepository->getDomainType($zone_id))) {
            $zoneName = $this->domainRepository->getDomainNameById($zone_id);
            if (is_string($zoneName)) {
                DnssecProviderFactory::rectifyAfterWrite($this->db, $this->config, $zoneName, DnsBackendProviderFactory::apiClientFrom($this->backendProvider), $this->logger);
            }
        }

        // The other records were written; report the skipped ones and leave the zone out of sync
        if ($updated && $conflicts !== []) {
            $this->messageService->addSystemError(sprintf(_('Template records skipped because they conflict with a CNAME at the same name: %s'), implode(', ', $conflicts)));
            return false;
        }

        return $updated;
    }

    /**
     * @param list<string> $conflicts receives the template records skipped for a CNAME conflict
     */
    private function applyZoneTemplate(string $db_type, int $dns_ttl, int $zone_id, int $zone_template_id, array &$conflicts): bool
    {
        // Secondary and Consumer zones replicate from a primary - applying a
        // template would write replicated records, so skip them entirely
        if (ZoneType::isReadOnly($this->domainRepository->getDomainType($zone_id))) {
            return true;
        }

        // Template records (SOA and NS included) are written straight to the backend,
        // so applying one needs the same standing as editing those records by hand.
        if ($zone_template_id != 0) {
            $perm_edit = Permission::getEditPermission($this->db);
            if (!($perm_edit == "all" || ($perm_edit == "own" && self::currentUserOwnsZone($this->db, $zone_id)))) {
                $this->messageService->addSystemError(_('You do not have permission to edit this zone.'));
                return false;
            }
        }

        $zone_master_add = $this->userHasPermission('zone_master_add');
        $zone_slave_add = $this->userHasPermission('zone_slave_add');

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

        // Read before the first write: a failed read looks like an empty zone and would drop every link
        $snapshot = [];
        if ($isApiBackend && $zone_template_id != 0) {
            $snapshot = $this->backendProvider instanceof ApiDnsBackendProvider
                ? $this->backendProvider->readZoneRecords($zone_id)
                : $this->backendProvider->getRecordsByZoneId($zone_id);
            if ($snapshot === null) {
                $zoneName = (string) $this->domainRepository->getDomainNameById($zone_id);
                $this->messageService->addSystemError(sprintf(_('Failed to update zone records: %s'), $zoneName));
                return false;
            }
        }

        $this->db->beginTransaction();
        try {
            $soaKept = false;
            if ($zone_template_id != 0) {
                $templ_records = ZoneTemplate::getZoneTemplRecords($this->db, $zone_template_id);
                // Nothing would replace the SOA this template wrote earlier once the template has none, so it stays
                $templateHasSoa = in_array('SOA', array_column($templ_records, 'type'), true);
                $soaFilter = $templateHasSoa ? '' : " AND r.type <> 'SOA'";

                if ($isApiBackend) {
                    // API mode: encoded RecordIdentifier IDs are kept in the
                    // string-keyed records_zone_templ_api table so we can
                    // remove only the records this template applied here.
                    $deletedIds = $this->deleteTemplateRecordsViaApi($zone_id, $zone_template_id, $snapshot);
                    $snapshot = array_filter($snapshot, fn(array $record): bool => !in_array((string) ($record['id'] ?? ''), $deletedIds, true));
                } else {
                    // Snapshot template-linked records before the bulk delete so the audit log
                    // captures every removal. A link to a record in another zone is stale: skip it.
                    $selectStmt = $this->db->prepare(
                        "SELECT r.id, r.name, r.type, r.content, r.ttl, r.prio, r.disabled
                         FROM $records_table r
                         INNER JOIN records_zone_templ rzt ON r.id = rzt.record_id
                         WHERE rzt.domain_id = :zone_id AND rzt.zone_templ_id = :zone_template_id
                           AND r.domain_id = rzt.domain_id$soaFilter"
                    );
                    $selectStmt->execute([':zone_id' => $zone_id, ':zone_template_id' => $zone_template_id]);
                    $templateRecordsRemoved = $selectStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

                    // Delete the template-applied records. Only MySQL can drop the
                    // record and its mapping in one statement; the other backends
                    // delete records here and the mapping is cleared uniformly below.
                    if ($db_type == 'pgsql') {
                        $query = "DELETE FROM $records_table r USING records_zone_templ rzt WHERE rzt.domain_id = :zone_id AND rzt.zone_templ_id = :zone_template_id AND r.id = rzt.record_id AND r.domain_id = rzt.domain_id$soaFilter";
                    } elseif ($db_type == 'sqlite') {
                        $query = "DELETE FROM $records_table WHERE id IN (SELECT r.id FROM $records_table r LEFT JOIN records_zone_templ rzt ON r.id = rzt.record_id
                            WHERE rzt.domain_id = :zone_id AND rzt.zone_templ_id = :zone_template_id AND r.domain_id = rzt.domain_id$soaFilter)";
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

                    DbRecordCommentRepository::purgeForRecords($this->db, $tableNameService->getTable(PdnsTable::COMMENTS), array_column($templateRecordsRemoved, 'id'));

                    if ($templateRecordsRemoved !== []) {
                        $this->captureChange(function () use ($templateRecordsRemoved, $zone_id): void {
                            foreach ($templateRecordsRemoved as $removed) {
                                $this->changeLogger->logRecordDelete($removed, $zone_id);
                            }
                        });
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

                    $typesByName = $templ_records === [] ? [] : self::recordTypesByName($isApiBackend ? $snapshot : $this->backendProvider->getRecordsByZoneId($zone_id));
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
                                $soaSelect = $this->db->prepare("SELECT id, name, type, content, ttl, prio, disabled FROM $records_table WHERE domain_id = :zone_id AND type = 'SOA'");
                                $soaSelect->execute([':zone_id' => $zone_id]);
                                $existingSoaRecords = $soaSelect->fetchAll(PDO::FETCH_ASSOC) ?: [];

                                $stmt = $this->db->prepare("DELETE FROM $records_table WHERE domain_id = :zone_id AND type = 'SOA'");
                                $stmt->execute([':zone_id' => $zone_id]);

                                DbRecordCommentRepository::purgeForRecords($this->db, $tableNameService->getTable(PdnsTable::COMMENTS), array_column($existingSoaRecords, 'id'));
                                foreach (array_column($existingSoaRecords, 'id') as $soaId) {
                                    RecordManager::deleteRecordZoneTempl($this->db, $soaId);
                                }

                                if ($existingSoaRecords !== []) {
                                    $this->captureChange(function () use ($existingSoaRecords, $zone_id): void {
                                        foreach ($existingSoaRecords as $soaRecord) {
                                            $this->changeLogger->logRecordDelete($soaRecord, $zone_id);
                                        }
                                    });
                                }

                                $content = $this->soaRecordManager->getUpdatedSOARecord($soa_rec);
                                if ($content == "") {
                                    $content = $zoneTemplate->parseTemplateValue($r["content"], $domain, $recordType);
                                }
                            } else {
                                $content = $zoneTemplate->parseTemplateValue($r["content"], $domain, $recordType);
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
                                $apexAnchor = $recordType === 'SOA' || ($recordType === 'NS' && DnsHelper::isZoneApex($name, (string) $domain));
                                if (!$apexAnchor && self::breaksCnameRule($recordType, $typesByName[strtolower($name)] ?? [], count($templateEntriesByName[strtolower($name)] ?? []))) {
                                    $conflicts[] = $name . ' ' . $recordType;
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

                                // Link the record to the template so future template
                                // changes can remove it precisely. SQL records use the
                                // INT-keyed records_zone_templ; API records use the
                                // string-keyed records_zone_templ_api because their
                                // encoded RecordIdentifier IDs don't fit an INT column.
                                if ($isApiBackend) {
                                    // A link kept after a refused delete must not be doubled
                                    $stmt = $this->db->prepare("DELETE FROM records_zone_templ_api WHERE domain_id = :zone_id AND record_id = :record_id AND zone_templ_id = :zone_template_id");
                                    $stmt->bindValue(':zone_id', $zone_id, PDO::PARAM_INT);
                                    $stmt->bindValue(':record_id', (string) $record_id, PDO::PARAM_STR);
                                    $stmt->bindValue(':zone_template_id', $zone_template_id, PDO::PARAM_INT);
                                    $stmt->execute();

                                    $stmt = $this->db->prepare("INSERT INTO records_zone_templ_api (domain_id, record_id, zone_templ_id) VALUES (:zone_id, :record_id, :zone_template_id)");
                                    $stmt->bindValue(':zone_id', $zone_id, PDO::PARAM_INT);
                                    $stmt->bindValue(':record_id', (string) $record_id, PDO::PARAM_STR);
                                    $stmt->bindValue(':zone_template_id', $zone_template_id, PDO::PARAM_INT);
                                    $stmt->execute();
                                } else {
                                    $stmt = $this->db->prepare("INSERT INTO records_zone_templ (domain_id, record_id, zone_templ_id) VALUES (:zone_id, :record_id, :zone_template_id)");
                                    $stmt->execute([
                                        ':zone_id' => $zone_id,
                                        ':record_id' => $record_id,
                                        ':zone_template_id' => $zone_template_id
                                    ]);
                                }

                                $loggedRecordId = $isApiBackend
                                    ? $record_id
                                    : ($record_id !== false ? (int) $record_id : null);
                                $this->captureChange(function () use ($loggedRecordId, $name, $recordType, $content, $ttl, $prio, $zone_id): void {
                                    $this->changeLogger->logRecordCreate([
                                        'id' => $loggedRecordId,
                                        'name' => $name,
                                        'type' => $recordType,
                                        'content' => ApiDnsBackendProvider::loggedContent($this->backendProvider, $recordType, $content),
                                        'ttl' => (int) $ttl,
                                        'prio' => $prio,
                                    ], $zone_id);
                                });
                            }
                        }
                    }
                }
            }

            // A written SOA carries the next serial, a kept one still needs it
            if ($soaKept) {
                $this->soaRecordManager->updateSOASerial($zone_id);
            }

            // Update the zone's template ID
            $stmt = $this->db->prepare("UPDATE zones
                    SET zone_templ_id = :zone_template_id
                    WHERE domain_id = :zone_id");
            $stmt->bindValue(':zone_template_id', $zone_template_id, PDO::PARAM_INT);
            $stmt->bindValue(':zone_id', $zone_id, PDO::PARAM_INT);
            $stmt->execute();

            // Reconcile zone_template_sync so stale rows for a previous template don't
            // keep showing the zone as out-of-sync after it has been reassigned. A zone
            // shared by several owners has one row per owner, so handle every one.
            $zonesIdStmt = $this->db->prepare("SELECT id FROM zones WHERE domain_id = :domain_id");
            $zonesIdStmt->bindValue(':domain_id', $zone_id, PDO::PARAM_INT);
            $zonesIdStmt->execute();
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

            return true;
        } catch (\Exception $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->messageService->addSystemError(sprintf(_('Failed to update zone records: %s'), $e->getMessage()));
            return false;
        }
    }

    /**
     * Delete records that this template applied to a zone, via the API backend.
     *
     * Looks up the encoded RecordIdentifier values stored in records_zone_templ_api
     * for the given (zone, template) pair and deletes only those records, leaving
     * any user-authored entries that happen to share name/type/content untouched.
     *
     * Pre-existing API zones from before records_zone_templ_api was introduced
     * have no mapping rows, so their template records are left in place rather
     * than being matched fuzzily; the operator removes them by hand.
     *
     * @param array<int, array<string, mixed>> $zoneRecords the zone as read before any write
     * @return list<string> the IDs of the records deleted
     */
    private function deleteTemplateRecordsViaApi(int $zone_id, int $zone_template_id, array $zoneRecords): array
    {
        $stmt = $this->db->prepare(
            "SELECT id, record_id
             FROM records_zone_templ_api
             WHERE domain_id = :zone_id AND zone_templ_id = :zone_template_id"
        );
        $stmt->bindValue(':zone_id', $zone_id, PDO::PARAM_INT);
        $stmt->bindValue(':zone_template_id', $zone_template_id, PDO::PARAM_INT);
        $stmt->execute();
        $mappingRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        if ($mappingRows === []) {
            return [];
        }

        // Index zone records by encoded ID so the audit log can capture full
        // before-state for each delete. Records that no longer exist in the
        // backend (e.g. removed out-of-band) are still removed from the mapping
        // below, but skip the deleteRecord/log call for them.
        $recordsByEncodedId = [];
        foreach ($zoneRecords as $record) {
            if (isset($record['id'])) {
                $recordsByEncodedId[(string) $record['id']] = $record;
            }
        }

        $deletedMappingIds = [];
        $deletedIds = [];
        foreach ($mappingRows as $mapping) {
            $encodedId = (string) $mapping['record_id'];
            $record = $recordsByEncodedId[$encodedId] ?? null;

            // A record PowerDNS refused to delete keeps its link so a later apply retries it
            if ($record !== null) {
                if (!$this->backendProvider->deleteRecord($encodedId)) {
                    continue;
                }
                $deletedIds[] = $encodedId;
                $this->captureChange(function () use ($record, $zone_id): void {
                    $this->changeLogger->logRecordDelete([
                        'id' => $record['id'],
                        'name' => $record['name'] ?? null,
                        'type' => $record['type'] ?? null,
                        'content' => $record['content'] ?? null,
                        'ttl' => isset($record['ttl']) ? (int) $record['ttl'] : null,
                        'prio' => isset($record['prio']) ? (int) $record['prio'] : null,
                        'disabled' => $record['disabled'] ?? null,
                    ], $zone_id);
                });
            }
            $deletedMappingIds[] = (int) $mapping['id'];
        }

        if ($deletedMappingIds !== []) {
            $placeholders = implode(',', array_fill(0, count($deletedMappingIds), '?'));
            $cleanup = $this->db->prepare("DELETE FROM records_zone_templ_api WHERE id IN ($placeholders)");
            foreach ($deletedMappingIds as $i => $id) {
                $cleanup->bindValue($i + 1, $id, PDO::PARAM_INT);
            }
            $cleanup->execute();
        }

        return $deletedIds;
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
     * @param array<int, array<string, mixed>> $records
     * @return array<string, list<string>>
     */
    private static function recordTypesByName(array $records): array
    {
        $typesByName = [];
        foreach ($records as $record) {
            $name = strtolower(rtrim((string) ($record['name'] ?? ''), '.'));
            $typesByName[$name][] = strtoupper((string) ($record['type'] ?? ''));
        }
        return $typesByName;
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
            $content = $type === 'SOA' ? '' : $zoneTemplate->parseTemplateValue((string) $record['content'], $domain, $type);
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
        return strtolower(DnsHelper::restoreZoneSuffix($zoneTemplate->parseTemplateValue((string) $record['name'], $domain), $domain));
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
