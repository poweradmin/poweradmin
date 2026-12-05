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

use Poweradmin\Domain\Model\RecordType;
use PDO;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Domain\Model\ZoneTemplate;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\DnsValidation\IPAddressValidator;
use Poweradmin\Domain\Service\ZoneTemplateSyncService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Database\PDOCommon;
use Poweradmin\Infrastructure\Service\MessageService;
use Poweradmin\Infrastructure\Database\TableNameService;
use Poweradmin\Infrastructure\Database\PdnsTable;

/**
 * Service class for managing domains/zones
 */
class DomainManager implements DomainManagerInterface
{
    private PDOCommon $db;
    private ConfigurationManager $config;
    private MessageService $messageService;
    private SOARecordManagerInterface $soaRecordManager;
    private DomainRepositoryInterface $domainRepository;
    private IPAddressValidator $ipAddressValidator;

    /**
     * Constructor
     *
     * @param PDOCommon $db Database connection
     * @param ConfigurationManager $config Configuration manager
     * @param SOARecordManagerInterface $soaRecordManager SOA record manager
     * @param DomainRepositoryInterface $domainRepository Domain repository
     */
    public function __construct(
        PDOCommon $db,
        ConfigurationManager $config,
        SOARecordManagerInterface $soaRecordManager,
        DomainRepositoryInterface $domainRepository
    ) {
        $this->db = $db;
        $this->config = $config;
        $this->messageService = new MessageService();
        $this->soaRecordManager = $soaRecordManager;
        $this->domainRepository = $domainRepository;
        $this->ipAddressValidator = new IPAddressValidator();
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
            $db_type = $this->config->get('database', 'type');

            $tableNameService = new TableNameService($this->config);
            $domains_table = $tableNameService->getTable(PdnsTable::DOMAINS);
            $records_table = $tableNameService->getTable(PdnsTable::RECORDS);

            if (
                ($domain && $zone_template) ||
                (preg_match('/in-addr.arpa/i', $domain) && $zone_template) ||
                $type == "SLAVE" && $domain && $slave_master
            ) {
                $db->beginTransaction();
                try {
                    $stmt = $db->prepare("INSERT INTO $domains_table (name, type) VALUES (:domain, :type)");
                    $stmt->bindValue(':domain', $domain, PDO::PARAM_STR);
                    $stmt->bindValue(':type', $type, PDO::PARAM_STR);
                    $stmt->execute();

                    $domain_id = $db->lastInsertId();

                    $stmt = $db->prepare("INSERT INTO zones (domain_id, owner, zone_templ_id) VALUES (:domain_id, :owner, :zone_template)");
                    $stmt->bindValue(':domain_id', $domain_id, PDO::PARAM_INT);
                    $stmt->bindValue(':owner', $owner, $owner !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                    $stmt->bindValue(':zone_template', ($zone_template == "none") ? 0 : $zone_template, PDO::PARAM_INT);
                    $stmt->execute();

                    // Get the zone ID from the zones table (not the domain ID from domains table)
                    $zone_id = $db->lastInsertId();

                    // Create sync tracking record if using a template
                    if ($zone_template != "none" && is_numeric($zone_template)) {
                        $syncService = new ZoneTemplateSyncService($db, $this->config);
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
                        $stmt = $db->prepare("UPDATE $domains_table SET master = :slave_master WHERE id = :domain_id");
                        $stmt->bindValue(':slave_master', $slave_master, PDO::PARAM_STR);
                        $stmt->bindValue(':domain_id', $domain_id, PDO::PARAM_INT);
                        $stmt->execute();
                        $db->commit();
                        return true;
                    } else {
                        if ($zone_template == "none" && $domain_id) {
                            $ns1 = $dns_ns1;
                            $hm = $dns_hostmaster;
                            $ttl = $dns_ttl;

                            // Get SOA parameters from config
                            $soa_refresh = $this->config->get('dns', 'soa_refresh', 28800);
                            $soa_retry = $this->config->get('dns', 'soa_retry', 7200);
                            $soa_expire = $this->config->get('dns', 'soa_expire', 604800);
                            $soa_minimum = $this->config->get('dns', 'soa_minimum', 86400);

                            $serial = date("Ymd") . "00";

                            // Construct complete SOA record with all parameters
                            $soa_content = "$ns1 $hm $serial $soa_refresh $soa_retry $soa_expire $soa_minimum";

                            $stmt = $db->prepare("INSERT INTO $records_table (domain_id, name, content, type, ttl, prio) VALUES (:domain_id, :name, :content, :type, :ttl, :prio)");
                            $stmt->execute([
                                ':domain_id' => $domain_id,
                                ':name' => $domain,
                                ':content' => $soa_content,
                                ':type' => 'SOA',
                                ':ttl' => $ttl,
                                ':prio' => 0
                            ]);
                            $db->commit();
                            return true;
                        } elseif ($domain_id && is_numeric($zone_template)) {
                            $dns_ttl = $this->config->get('dns', 'ttl');

                            $templ_records = ZoneTemplate::getZoneTemplRecords($db, $zone_template);
                            if (is_array($templ_records) && !empty($templ_records)) {
                                // Process the template records
                                foreach ($templ_records as $r) {
                                    if (self::shouldApplyTemplateRecord($domain, $r["type"])) {
                                        $zoneTemplate = new ZoneTemplate($this->db, $this->config);
                                        // A template name without a [ZONE] placeholder is a bare label and has to be qualified
                                        $name = DnsHelper::restoreZoneSuffix($zoneTemplate->parseTemplateValue($r["name"], $domain), $domain);
                                        $type = $r["type"];
                                        $content = $zoneTemplate->parseTemplateValue($r["content"], $domain);
                                        $ttl = $r["ttl"];
                                        $prio = intval($r["prio"]);
                                        // A template saved before AFSDB kept its subtype in the content still holds a bare hostname
                                        if (in_array(strtoupper((string)$type), RecordType::PREFERENCE_IN_CONTENT, true)) {
                                            $content = RecordType::contentWithPreference((string)$type, $content, $prio);
                                            $prio = 0;
                                        }

                                        if (!$ttl) {
                                            $ttl = $dns_ttl;
                                        }

                                        $stmt = $db->prepare("INSERT INTO $records_table (domain_id, name, type, content, ttl, prio) VALUES (:domain_id, :name, :type, :content, :ttl, :prio)");
                                        $stmt->execute([
                                            ':domain_id' => $domain_id,
                                            ':name' => $name,
                                            ':type' => $type,
                                            ':content' => $content,
                                            ':ttl' => $ttl,
                                            ':prio' => $prio
                                        ]);

                                        $record_id = $db->lastInsertId();

                                        $stmt = $db->prepare("INSERT INTO records_zone_templ (domain_id, record_id, zone_templ_id) VALUES (:domain_id, :record_id, :zone_templ_id)");
                                        $stmt->execute([
                                            ':domain_id' => $domain_id,
                                            ':record_id' => $record_id,
                                            ':zone_templ_id' => $r['zone_templ_id']
                                        ]);
                                    }
                                }
                            }
                            $db->commit();
                            return true;
                        } else {
                            $db->rollBack();
                            $this->messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s %s'), "addDomain", "could not create zone"));
                            return false;
                        }
                    }
                } catch (\Exception $e) {
                    $db->rollBack();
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

        $tableNameService = new TableNameService($this->config);
        $domains_table = $tableNameService->getTable(PdnsTable::DOMAINS);
        $records_table = $tableNameService->getTable(PdnsTable::RECORDS);
        $domainmetadata_table = $tableNameService->getTable(PdnsTable::DOMAINMETADATA);
        $cryptokeys_table = $tableNameService->getTable(PdnsTable::CRYPTOKEYS);

        if ($perm_delete == "all" || ($perm_delete == "own" && $user_is_zone_owner == "1")) {
            // Get zone_id before deleting zones record for sync cleanup
            $stmt = $this->db->prepare("SELECT id FROM zones WHERE domain_id = :id");
            $stmt->execute([':id' => $id]);
            $zoneId = $stmt->fetchColumn();

            // Clean up zone template sync records if zone exists
            if ($zoneId) {
                $syncService = new ZoneTemplateSyncService($this->db, $this->config);
                $syncService->cleanupZoneSyncRecords($zoneId);
            }

            $stmt = $this->db->prepare("DELETE FROM zones WHERE domain_id = :id");
            $stmt->execute([':id' => $id]);

            $stmt = $this->db->prepare("DELETE FROM $records_table WHERE domain_id = :id");
            $stmt->execute([':id' => $id]);

            $stmt = $this->db->prepare("DELETE FROM records_zone_templ WHERE domain_id = :id");
            $stmt->execute([':id' => $id]);

            $this->detachZoneLogs($id);

            $stmt = $this->db->prepare("DELETE FROM $domainmetadata_table WHERE domain_id = :id");
            $stmt->execute([':id' => $id]);

            $stmt = $this->db->prepare("DELETE FROM $cryptokeys_table WHERE domain_id = :id");
            $stmt->execute([':id' => $id]);

            $stmt = $this->db->prepare("DELETE FROM $domains_table WHERE id = :id");
            $stmt->execute([':id' => $id]);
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
        $tableNameService = new TableNameService($this->config);
        $domains_table = $tableNameService->getTable(PdnsTable::DOMAINS);
        $records_table = $tableNameService->getTable(PdnsTable::RECORDS);
        $domainmetadata_table = $tableNameService->getTable(PdnsTable::DOMAINMETADATA);
        $cryptokeys_table = $tableNameService->getTable(PdnsTable::CRYPTOKEYS);

        $this->db->beginTransaction();

        foreach ($domains as $id) {
            $perm_edit = Permission::getEditPermission($this->db);
            $user_is_zone_owner = UserManager::verifyUserIsOwnerZoneId($this->db, $id);

            if ($perm_edit == "all" || ($perm_edit == "own" && $user_is_zone_owner == "1")) {
                if (is_numeric($id)) {
                    // Get zone_id before deleting zones record for sync cleanup
                    $stmt = $this->db->prepare("SELECT id FROM zones WHERE domain_id = :id");
                    $stmt->execute([':id' => $id]);
                    $zoneId = $stmt->fetchColumn();

                    // Clean up zone template sync records if zone exists
                    if ($zoneId) {
                        $syncService = new ZoneTemplateSyncService($this->db, $this->config);
                        $syncService->cleanupZoneSyncRecords($zoneId);
                    }

                    $stmt = $this->db->prepare("DELETE FROM zones WHERE domain_id = :id");
                    $stmt->execute([':id' => $id]);

                    $stmt = $this->db->prepare("DELETE FROM $records_table WHERE domain_id = :id");
                    $stmt->execute([':id' => $id]);

                    $stmt = $this->db->prepare("DELETE FROM records_zone_templ WHERE domain_id = :id");
                    $stmt->execute([':id' => $id]);

                    $this->detachZoneLogs($id);

                    $stmt = $this->db->prepare("DELETE FROM $domainmetadata_table WHERE domain_id = :id");
                    $stmt->execute([':id' => $id]);

                    $stmt = $this->db->prepare("DELETE FROM $cryptokeys_table WHERE domain_id = :id");
                    $stmt->execute([':id' => $id]);

                    $stmt = $this->db->prepare("DELETE FROM $domains_table WHERE id = :id");
                    $stmt->execute([':id' => $id]);
                } else {
                    $this->messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s %s'), "deleteDomains", "id must be a number"));
                }
            } else {
                $this->messageService->addSystemError(_("You do not have the permission to delete a zone."));
            }
        }

        $this->db->commit();

        return true;
    }

    /** Keeps the history for admins but stops a later zone that reuses the id from inheriting it. */
    private function detachZoneLogs(int $zoneId): void
    {
        $this->db->prepare("UPDATE log_zones SET zone_id = NULL WHERE zone_id = :id")->execute([':id' => $zoneId]);
    }

    /**
     * Change Zone Type
     *
     * @param string $type New Zone Type [NATIVE,MASTER,SLAVE]
     * @param int $id Zone ID
     */
    public function changeZoneType(string $type, int $id): void
    {
        $tableNameService = new TableNameService($this->config);
        $domains_table = $tableNameService->getTable(PdnsTable::DOMAINS);

        $add = '';
        $params = array(':type' => $type, ':id' => $id);

        // It is not really necessary to clear the field that contains the IP address
        // of the master if the type changes from slave to something else. PowerDNS will
        // ignore the field if the type isn't something else then slave. But then again,
        // it's much clearer this way.
        if ($type != "SLAVE") {
            $add = ", master = :master";
            $params[':master'] = '';
        }
        $query = "UPDATE $domains_table SET type = :type" . $add . " WHERE id = :id";
        $stmt = $this->db->prepare($query);

        $stmt->execute($params);
    }

    /**
     * Change Slave Zone's Master IP Address
     *
     * @param int $zone_id Zone ID
     * @param string $ip_slave_master Master IP Address
     */
    public function changeZoneSlaveMaster(int $zone_id, string $ip_slave_master)
    {
        if ($this->ipAddressValidator->areMultipleValidIPs($ip_slave_master)) {
            $tableNameService = new TableNameService($this->config);
            $domains_table = $tableNameService->getTable(PdnsTable::DOMAINS);

            $stmt = $this->db->prepare("UPDATE $domains_table SET master = ? WHERE id = ?");
            $stmt->execute(array($ip_slave_master, $zone_id));
        } else {
            $this->messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s %s'), "changeZoneSlaveMaster", "This is not a valid IPv4 or IPv6 address: $ip_slave_master"));
        }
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
        // Authorise the zone this call actually writes, not whatever id the request
        // happens to carry.
        if ((UserManager::verifyPermission($db, 'zone_meta_edit_others')) || (UserManager::verifyPermission($db, 'zone_meta_edit_own')) && UserManager::verifyUserIsOwnerZoneId($db, $zone_id)) {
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
     * Delete owner from zone
     *
     * @param int $zone_id Zone ID
     * @param int $user_id User ID
     *
     * @return boolean true on success
     */
    public static function deleteOwnerFromZone($db, int $zone_id, int $user_id): bool
    {
        if ((UserManager::verifyPermission($db, 'zone_meta_edit_others')) || (UserManager::verifyPermission($db, 'zone_meta_edit_own')) && UserManager::verifyUserIsOwnerZoneId($db, $zone_id)) {
            if (UserManager::isValidUser($db, $user_id)) {
                $stmt = $db->prepare("SELECT COUNT(id) FROM zones WHERE domain_id = ?");
                $stmt->execute([$zone_id]);
                if ($stmt->fetchColumn() > 1) {
                    $stmt = $db->prepare("DELETE FROM zones WHERE owner = ? AND domain_id = ?");
                    $stmt->execute([$user_id, $zone_id]);
                } else {
                    $messageService = new MessageService();
                    $messageService->addSystemError(_('There must be at least one owner for a zone.'));
                }
                return true;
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

        $zone_master_add = UserManager::verifyPermission($this->db, 'zone_master_add');
        $zone_slave_add = UserManager::verifyPermission($this->db, 'zone_slave_add');

        // Records are rewritten only with zone add rights, so refuse before the delete
        // instead of dropping the template records and re-adding nothing.
        if ($zone_template_id != 0 && !($zone_master_add || $zone_slave_add)) {
            $this->messageService->addSystemError(_("You do not have the permission to edit this zone."));
            return false;
        }

        // Without edit rights on this zone, the records below must not be written either.
        if ($zone_template_id != 0 && !($perm_edit == "all" || ($perm_edit == "own" && $user_is_zone_owner == "1"))) {
            $this->messageService->addSystemError(_("You do not have the permission to edit this zone."));
            return false;
        }

        $soa_rec = $this->soaRecordManager->getSOARecord($zone_id);
        $this->db->beginTransaction();

        $tableNameService = new TableNameService($this->config);
        $records_table = $tableNameService->getTable(PdnsTable::RECORDS);

        if ($zone_template_id != 0) {
            if ($perm_edit == "all" || ($perm_edit == "own" && $user_is_zone_owner == "1")) {
                // Delete the template-applied records. Only MySQL can drop the record
                // and its mapping in one statement; the other backends delete records
                // here and the mapping is cleared uniformly below.
                if ($db_type == 'pgsql') {
                    $query = "DELETE FROM $records_table r USING records_zone_templ rzt WHERE rzt.domain_id = :zone_id AND rzt.zone_templ_id = :zone_template_id AND r.id = rzt.record_id";
                } elseif ($db_type == 'sqlite') {
                    $query = "DELETE FROM $records_table WHERE id IN (SELECT r.id FROM $records_table r LEFT JOIN records_zone_templ rzt ON r.id = rzt.record_id WHERE rzt.domain_id = :zone_id AND rzt.zone_templ_id = :zone_template_id)";
                } else {
                    $query = "DELETE r FROM $records_table r LEFT JOIN records_zone_templ rzt ON r.id = rzt.record_id WHERE rzt.domain_id = :zone_id AND rzt.zone_templ_id = :zone_template_id";
                }
                $stmt = $this->db->prepare($query);
                $stmt->execute(array(':zone_id' => $zone_id, ':zone_template_id' => $zone_template_id));

                // Clear the template->record mapping for every backend. Otherwise
                // pgsql/sqlite leave orphaned rows behind, and on SQLite a reused
                // rowid could later resolve a stale mapping to an unrelated record.
                $mappingStmt = $this->db->prepare("DELETE FROM records_zone_templ WHERE domain_id = :zone_id AND zone_templ_id = :zone_template_id");
                $mappingStmt->execute([':zone_id' => $zone_id, ':zone_template_id' => $zone_template_id]);
            } else {
                $this->messageService->addSystemError(_("You do not have the permission to delete a zone."));
            }

            // Use the permissions we already checked earlier
            if ($zone_master_add || $zone_slave_add) {
                $domain = $this->domainRepository->getDomainNameById($zone_id);

                // Get all records from the template
                $templ_records = ZoneTemplate::getZoneTemplRecords($this->db, $zone_template_id);
                $zoneTemplate = new ZoneTemplate($this->db, $this->config);

                // Process each template record
                foreach ($templ_records as $r) {
                    if (self::shouldApplyTemplateRecord($domain, $r["type"])) {
                        // A template name without a [ZONE] placeholder is a bare label and has to be qualified
                        $name = DnsHelper::restoreZoneSuffix($zoneTemplate->parseTemplateValue($r["name"], $domain), $domain);
                        $type = $r["type"];

                        if ($type == "SOA") {
                            // For SOA records, delete existing ones and use updated SOA record
                            $stmt = $this->db->prepare("DELETE FROM $records_table WHERE domain_id = :zone_id AND type = 'SOA'");
                            $stmt->execute([':zone_id' => $zone_id]);
                            $content = $this->soaRecordManager->getUpdatedSOARecord($soa_rec);
                            if ($content == "") {
                                $content = $zoneTemplate->parseTemplateValue($r["content"], $domain);
                            }
                        } else {
                            $content = $zoneTemplate->parseTemplateValue($r["content"], $domain);
                        }

                        $ttl = $r["ttl"];
                        $prio = intval($r["prio"]);
                        $unfoldedContent = $content;
                        // A template saved before AFSDB kept its subtype in the content still holds a bare hostname
                        if (in_array(strtoupper((string)$type), RecordType::PREFERENCE_IN_CONTENT, true)) {
                            $content = RecordType::contentWithPreference((string)$type, $content, $prio);
                            $prio = 0;
                        }

                        if (!$ttl) {
                            $ttl = $dns_ttl;
                        }

                        // Check if a record with the same name, type, and content already exists
                        $stmt = $this->db->prepare("SELECT COUNT(*) FROM $records_table 
                            WHERE domain_id = :zone_id
                            AND name = :name
                            AND type = :type
                            AND (content = :content OR content = :unfolded_content)");
                        // An older row may still hold the AFSDB hostname without its subtype
                        $stmt->execute([
                            ':zone_id' => $zone_id,
                            ':name' => $name,
                            ':type' => $type,
                            ':content' => $content,
                            ':unfolded_content' => $unfoldedContent
                        ]);
                        $recordExists = (int)$stmt->fetchColumn() > 0;

                        // Only insert if the record doesn't already exist
                        if (!$recordExists) {
                            // Insert the record
                            $stmt = $this->db->prepare("INSERT INTO $records_table (domain_id, name, type, content, ttl, prio) VALUES (:zone_id, :name, :type, :content, :ttl, :prio)");
                            $stmt->execute([
                                ':zone_id' => $zone_id,
                                ':name' => $name,
                                ':type' => $type,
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

                            // Link the record to the template in the mapping table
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
            $syncService = new ZoneTemplateSyncService($this->db, $this->config);
            foreach ($zonesIds as $zonesId) {
                $syncService->removeStaleSyncRecords((int)$zonesId, $zone_template_id);
                if ($zone_template_id !== 0) {
                    $syncService->createSyncRecord((int)$zonesId, $zone_template_id);
                    $syncService->markZoneAsSynced((int)$zonesId, $zone_template_id);
                }
            }
        }

        $this->db->commit();
        return true;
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
}
