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

namespace Poweradmin\Domain\Service;

use Exception;
use Poweradmin\Application\Service\DnsBackendProviderFactory;
use Poweradmin\Domain\Model\Constants;
use Poweradmin\Domain\Service\Dns\DomainManager;
use Poweradmin\Domain\Service\Dns\RecordManager;
use Poweradmin\Domain\Service\Dns\SOARecordManager;
use Poweradmin\Domain\Service\Dns\SupermasterManager;
use Poweradmin\Domain\Utility\DomainUtility;
use Poweradmin\Infrastructure\Service\DnsServiceFactory;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Database\CanonicalZoneSql;
use Poweradmin\Infrastructure\Database\PdnsTable;
use Poweradmin\Infrastructure\Database\TableNameService;
use PDO;

/**
 * DNS record functions
 *
 * @package Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 * @deprecated This class is being refactored into smaller services. Use the specific service classes instead.
 */
class DnsRecord
{
    private PDO $db;
    private ConfigurationManager $config;
    private DnsRecordValidationServiceInterface $validationService;

    // New service instances
    /** @var SOARecordManager */
    private $soaRecordManager;
    /** @var \Poweradmin\Domain\Repository\DomainRepositoryInterface */
    private $domainRepository;
    /** @var \Poweradmin\Domain\Repository\RecordRepositoryInterface */
    private $recordRepository;
    /** @var RecordManager */
    private $recordManager;
    /** @var DomainManager */
    private $domainManager;
    /** @var SupermasterManager */
    private $supermasterManager;

    public function __construct(PDO $db, ConfigurationManager $config)
    {
        $this->db = $db;
        $this->config = $config;

        // Create backend provider once and pass to all dependencies
        $backendProvider = DnsBackendProviderFactory::create($db, $config);

        $this->validationService = DnsServiceFactory::createDnsRecordValidationService($db, $config, $backendProvider);

        // Initialize the new service instances
        $this->initializeDependencies($backendProvider);
    }

    /**
     * Initialize the dependencies for the class
     */
    private function initializeDependencies(DnsBackendProvider $backendProvider): void
    {
        // Create the new service instances with backend provider
        $this->soaRecordManager = new SOARecordManager($this->db, $this->config, $backendProvider);
        $repositoryFactory = new \Poweradmin\Application\Service\RepositoryFactory($this->db, $this->config, $backendProvider);
        $this->domainRepository = $repositoryFactory->createDomainRepository();
        $this->recordRepository = $repositoryFactory->createRecordRepository();

        // Create services with dependencies on repositories
        $this->recordManager = new RecordManager(
            $this->db,
            $this->config,
            $this->validationService,
            $this->soaRecordManager,
            $this->domainRepository,
            $backendProvider
        );

        $this->domainManager = new DomainManager(
            $this->db,
            $this->config,
            $this->soaRecordManager,
            $this->domainRepository,
            $backendProvider
        );

        $this->supermasterManager = new SupermasterManager($this->db, $this->config, $backendProvider);
    }

    /** Check if Zone ID exists
     *
     * @param int $zid Zone ID
     *
     * @return int Domain count or false on failure
     */
    public function zoneIdExists(int $zid): int
    {
        return $this->domainRepository->zoneIdExists($zid);
    }

    /** Get Zone ID from Record ID
     *
     * @param int|string $rid Record ID
     *
     * @return int Zone ID
     */
    public function getZoneIdFromRecordId(int|string $rid): int
    {
        return $this->recordRepository->getZoneIdFromRecordId($rid);
    }

    /** Count Zone Records for Zone ID
     *
     * @param int $zone_id Zone ID
     *
     * @return int Record count
     */
    public function countZoneRecords(int $zone_id): int
    {
        return $this->recordRepository->countZoneRecords($zone_id);
    }

    /** Get SOA record content for Zone ID
     *
     * @param int $zone_id Zone ID
     *
     * @return string SOA content
     */
    public function getSOARecord(int $zone_id): string
    {
        return $this->soaRecordManager->getSOARecord($zone_id);
    }

    /** Get SOA Serial Number
     *
     * @param string $soa_rec SOA record content
     *
     * @return string|null SOA serial
     */
    public static function getSOASerial(string $soa_rec): ?string
    {
        return SOARecordManager::getSOASerial($soa_rec);
    }

    /** Get Next Date
     *
     * @param string $curr_date Current date in YYYYMMDD format
     *
     * @return string Date +1 day
     */
    public static function getNextDate(string $curr_date): string
    {
        return SOARecordManager::getNextDate($curr_date);
    }

    /** Get Next Serial
     *
     * @param int|string $curr_serial Current Serial No
     *
     * @return string|int Next serial number
     */
    public function getNextSerial(int|string $curr_serial): int|string
    {
        return $this->soaRecordManager->getNextSerial($curr_serial);
    }

    /** Return SOA record
     *
     * Returns SOA record with incremented serial number
     *
     * @param string $soa_rec Current SOA record
     *
     * @return string true if success
     */
    public function getUpdatedSOARecord(string $soa_rec): string
    {
        return $this->soaRecordManager->getUpdatedSOARecord($soa_rec);
    }

    /** Update SOA serial
     *
     * Increments SOA serial to next possible number
     *
     * @param int $domain_id Domain ID
     * @param bool $rrsetWritten Whether an RRset was written to the backend in this operation
     *
     * @return boolean true if the serial moved or the backend moved it with the write
     */
    public function updateSOASerial(int $domain_id, bool $rrsetWritten = true): bool
    {
        return $this->soaRecordManager->updateSOASerial($domain_id, $rrsetWritten);
    }

    /** Get Zone comment
     *
     * @param int $zone_id Zone ID
     *
     * @return string Zone Comment
     */
    public static function getZoneComment($db, int $zone_id): string
    {
        return RecordManager::getZoneComment($db, $zone_id);
    }

    /** Edit the zone comment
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
        return $this->recordManager->editZoneComment($zone_id, $comment);
    }

    /** Edit a record
     *
     * This function validates it if correct it inserts it into the database.
     *
     * @param array $record Record structure to update
     * @param array|null $comment RRset comment ['content' => string, 'account' => string], see RecordManager
     *
     * @return boolean true if successful
     */
    public function editRecord(array $record, ?array $comment = null): bool
    {
        return $this->recordManager->editRecord($record, $comment);
    }

    /** Add a record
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
        return $this->recordManager->addRecord($zone_id, $name, $type, $content, $ttl, $prio);
    }

    /**
     * Add a record and return its ID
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
        return $this->recordManager->addRecordGetId($zone_id, $name, $type, $content, $ttl, $prio, $comment, $disabled);
    }

    /**
     * Why addRecordGetId() would refuse this record, or null when it would pass; nothing is written.
     * $rid leaves one stored record out of the CNAME checks.
     */
    public function recordAddRefusal(int $zone_id, string $name, string $type, string $content, int $ttl, mixed $prio, int|string $rid = -1): ?string
    {
        return $this->recordManager->recordAddRefusal($zone_id, $name, $type, $content, $ttl, $prio, $rid);
    }

    /** Add Supermaster
     *
     * Add a trusted supermaster to the global supermasters table
     *
     * @param string $master_ip Supermaster IP address
     * @param string $ns_name Hostname of supermasterfound in NS records for domain
     * @param string $account Account name used for tracking
     *
     * @return boolean true on success
     */
    public function addSupermaster(string $master_ip, string $ns_name, string $account): bool
    {
        return $this->supermasterManager->addSupermaster($master_ip, $ns_name, $account);
    }

    /** Delete Supermaster
     *
     * Delete a supermaster from the global supermasters table
     *
     * @param string $master_ip Supermaster IP address
     * @param string $ns_name Hostname of supermaster
     *
     * @return boolean true on success
     */
    public function deleteSupermaster(string $master_ip, string $ns_name): bool
    {
        return $this->supermasterManager->deleteSupermaster($master_ip, $ns_name);
    }

    /** Update Supermaster
     *
     * Update a trusted supermaster in the global supermasters table
     *
     * @param string $old_master_ip Original supermaster IP address
     * @param string $old_ns_name Original hostname of supermaster
     * @param string $new_master_ip New supermaster IP address
     * @param string $new_ns_name New hostname of supermaster
     * @param string $account Account name used for tracking
     *
     * @return boolean true on success
     */
    public function updateSupermaster(string $old_master_ip, string $old_ns_name, string $new_master_ip, string $new_ns_name, string $account): bool
    {
        return $this->supermasterManager->updateSupermaster($old_master_ip, $old_ns_name, $new_master_ip, $new_ns_name, $account);
    }

    /** Get Supermaster Info from IP
     *
     * Retrieve supermaster details from supermaster IP address
     *
     * @param string $master_ip Supermaster IP address
     * @param string|null $ns_name Supermaster NS name, to pick one row when an IP has several
     *
     * @return array array of supermaster details
     */
    public function getSupermasterInfoFromIp(string $master_ip, ?string $ns_name = null): array
    {
        return $this->supermasterManager->getSupermasterInfoFromIp($master_ip, $ns_name);
    }

    /** Delete a record by a given record id
     *
     * @param int|string $rid Record ID
     *
     * @return boolean true on success
     */
    public function deleteRecord(int|string $rid): bool
    {
        return $this->recordManager->deleteRecord($rid);
    }

    /** Delete record reference to zone template
     *
     * @param int|string $rid Record ID
     *
     * @return boolean true on success
     */
    public static function deleteRecordZoneTempl($db, int|string $rid): bool
    {
        return RecordManager::deleteRecordZoneTempl($db, $rid);
    }

    /**
     * Add a domain to the database
     *
     * @param string $domain A domain name
     * @param int|null $owner Owner ID for domain
     * @param string $type Type of domain ['NATIVE','MASTER','SLAVE']
     * @param string $slave_master Master server hostname for domain
     * @param int|string $zone_template ID of zone template ['none' or int]
     *
     * @return boolean true on success
     */
    public function addDomain($db, string $domain, ?int $owner, string $type, string $slave_master, int|string $zone_template, array $groupIds = []): bool
    {
        return $this->domainManager->addDomain($db, $domain, $owner, $type, $slave_master, $zone_template, $groupIds);
    }

    /** Deletes a domain by a given id
     *
     * Function always succeeds. If the field is not found in the database, that's what we want anyway.
     *
     * @param int $id Zone ID
     *
     * @return boolean true on success
     */
    public function deleteDomain(int $id): bool
    {
        return $this->domainManager->deleteDomain($id);
    }

    /** Record ID to Domain ID
     *
     * Gets the id of the domain by a given record id
     *
     * @param int|string $id Record ID
     * @return int Domain ID of record
     */
    public function recidToDomid(int|string $id): int
    {
        return $this->recordRepository->recidToDomid($id);
    }

    /** Change owner of a domain
     *
     * @param int $zone_id Zone ID
     * @param int $user_id User ID
     *
     * @return boolean true when successful
     */
    public static function addOwnerToZone($db, int $zone_id, int $user_id): bool
    {
        return DomainManager::addOwnerToZone($db, $zone_id, $user_id);
    }

    /** Delete owner from zone
     *
     * @param int $zone_id Zone ID
     * @param int $user_id User ID
     *
     * @return boolean true on success
     */
    public static function deleteOwnerFromZone($db, int $zone_id, int $user_id): bool
    {
        return DomainManager::deleteOwnerFromZone($db, $zone_id, $user_id);
    }

    /** Get Domain Name by domain ID
     *
     * @param int $id Domain ID
     *
     * @return string|null Domain name or null if not found
     */
    public function getDomainNameById(int $id): ?string
    {
        return $this->domainRepository->getDomainNameById($id);
    }

    public function getDomainIdByName(string $name): ?int
    {
        return $this->domainRepository->getDomainIdByName($name);
    }

    /** Get zone id from name
     *
     * @param string $zname Zone name
     * @return int|null Zone ID or null if not found
     */
    public function getZoneIdFromName(string $zname): ?int
    {
        return $this->domainRepository->getZoneIdFromName($zname);
    }

    /** Get Zone details from Zone ID
     *
     * @param int $zid Zone ID
     * @return array array of zone details [type,name,master_ip,record_count]
     */
    public function getZoneInfoFromId(int $zid): array
    {
        return $this->domainRepository->getZoneInfoFromId($zid);
    }

    /** Get Zone(s) details from Zone IDs
     *
     * @param array $zones Zone IDs
     * @return array
     */
    public function getZoneInfoFromIds(array $zones): array
    {
        return $this->domainRepository->getZoneInfoFromIds($zones);
    }

    /** Convert IPv4 Address to PTR
     *
     * @param string $ip IPv4 Address
     * @return string PTR form of address
     */
    public static function convertIPv4AddrToPtrRec(string $ip): string
    {
        return DomainUtility::convertIPv4AddrToPtrRec($ip);
    }

    /** Convert IPv6 Address to PTR
     *
     * @param string $ip IPv6 Address
     * @return string PTR form of address
     */
    public static function convertIPv6AddrToPtrRec(string $ip): string
    {
        return DomainUtility::convertIPv6AddrToPtrRec($ip);
    }

    /** Get Best Matching in-addr.arpa Zone ID from Domain Name
     *
     * @param string $domain Domain name
     *
     * @return int Zone ID
     */
    public function getBestMatchingZoneIdFromName(string $domain): int
    {
        return $this->domainRepository->getBestMatchingZoneIdFromName($domain);
    }

    /**
     * Check whether a new zone would sit inside an existing zone the user does not own.
     *
     * PowerDNS answers from the most specific zone it holds, so a child zone takes
     * over that part of the parent's namespace. Gated on dns.parent_zone_ownership_check;
     * superusers and holders of zone_content_edit_others are exempt.
     */
    public function isInsideForeignZone(string $zoneName, int $userId, ?ApiPermissionService $permissionService = null): bool
    {
        if (!$this->config->get('dns', 'parent_zone_ownership_check', true)) {
            return false;
        }

        $permissionService ??= new ApiPermissionService($this->db);
        if (
            $permissionService->userHasPermission($userId, 'user_is_ueberuser')
            || $permissionService->userHasPermission($userId, 'zone_content_edit_others')
        ) {
            return false;
        }

        // Walk up from the closest parent. A view variant ("name..view") serves the same
        // name, so one owned by someone else refuses; unowned variants are ignored and owned
        // ones let the walk continue. Only an exact-name zone ends it: owning it is
        // legitimate sub-delegation, and a parent nobody owns blocks no one.
        $labels = explode('.', strtolower(rtrim($zoneName, '.')));
        for ($i = 1, $count = count($labels); $i < $count; $i++) {
            $parentName = implode('.', array_slice($labels, $i));
            $serving = $this->getZoneIdsServingName($parentName);
            foreach ($serving['variants'] as $variantId) {
                if (!$permissionService->userOwnsZone($userId, $variantId) && $this->zoneHasOwner($variantId, true)) {
                    return true;
                }
            }
            if ($serving['exact'] !== null) {
                return !$permissionService->userOwnsZone($userId, $serving['exact']) && $this->zoneHasOwner($serving['exact']);
            }
        }

        return false;
    }

    /**
     * Ids of the zone with this name and of its view variants ("name..view"), which serve the
     * same name. The exact zone is found the same way as everywhere else.
     *
     * @return array{exact: ?int, variants: list<int>}
     */
    private function getZoneIdsServingName(string $name): array
    {
        $exactId = $this->getDomainIdByName($name);

        if ($this->config->get('dns', 'backend') === 'api') {
            $table = 'zones';
            $nameColumn = 'zone_name';
            $idColumn = CanonicalZoneSql::canonicalIdColumn();
        } else {
            $table = (new TableNameService($this->config))->getTable(PdnsTable::DOMAINS);
            $nameColumn = 'name';
            $idColumn = 'id';
        }

        // '=' as the LIKE escape, because MySQL mangles backslashes in string literals
        $escaped = str_replace(['=', '%', '_'], ['==', '=%', '=_'], $name);
        $stmt = $this->db->prepare(
            "SELECT $idColumn AS id FROM $table WHERE LOWER($nameColumn) LIKE :pattern ESCAPE '=' ORDER BY $idColumn"
        );
        $stmt->execute([':pattern' => $escaped . '..%']);
        $variants = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $variants[] = (int)$row['id'];
        }

        return ['exact' => $exactId, 'variants' => array_values(array_unique($variants))];
    }

    /**
     * Check whether a zone has any owner, a user or a group. Keyed by the same zone id
     * as ApiPermissionService::userOwnsZone().
     */
    private function zoneHasOwner(int $zoneId, bool $ownerZeroIsNobody = false): bool
    {
        $zoneIdColumn = CanonicalZoneSql::canonicalIdColumn('zones');
        // Zone sync stores view variants with owner 0; plain parents keep the stricter 4.4 rule.
        $ownerClause = $ownerZeroIsNobody ? 'zones.owner IS NOT NULL AND zones.owner > 0' : 'zones.owner IS NOT NULL';
        $stmt = $this->db->prepare("
            SELECT (SELECT COUNT(*) FROM zones WHERE $zoneIdColumn = :zone_id AND $ownerClause)
                + (SELECT COUNT(*) FROM zones_groups WHERE zones_groups.domain_id = :group_zone_id)
        ");
        $stmt->bindValue(':zone_id', $zoneId, PDO::PARAM_INT);
        $stmt->bindValue(':group_zone_id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();

        return (int)$stmt->fetchColumn() > 0;
    }

    /**
     * Check whether the logged-in user may edit records in a zone (direct or group
     * ownership, never a SLAVE zone). Used before writing to a zone the user did not pick.
     */
    public function currentUserMayEditZoneContent(int $zoneId): bool
    {
        $userId = (new UserContextService())->getLoggedInUserId();
        if ($userId === null) {
            return false;
        }

        return (new ApiPermissionService($this->db))->canEditZoneContent($userId, $zoneId, $this->getDomainType($zoneId));
    }

    /** Check if Domain Exists
     *
     * Check if a domain is already existing.
     *
     * @param string $domain Domain name
     * @return boolean true if existing, false if it doesn't exist.
     */
    public function domainExists(string $domain): bool
    {
        return $this->domainRepository->domainExists($domain);
    }

    /** Get All Supermasters
     *
     * Gets an array of arrays of supermaster details
     *
     * @return array[] supermasters detail [master_ip,ns_name,account]s
     */
    public function getSupermasters(): array
    {
        return $this->supermasterManager->getSupermasters();
    }

    /** Check if Supermaster IP address exists
     *
     * @param string $master_ip Supermaster IP
     *
     * @return boolean true if exists, otherwise false
     */
    public function supermasterExists(string $master_ip): bool
    {
        return $this->supermasterManager->supermasterExists($master_ip);
    }

    /** Check if Supermaster IP Address and NS Name combo exists
     *
     * @param string $master_ip Supermaster IP Address
     * @param string $ns_name Supermaster NS Name
     *
     * @return boolean true if exists, false otherwise
     */
    public function supermasterIpNameExists(string $master_ip, string $ns_name): bool
    {
        return $this->supermasterManager->supermasterIpNameExists($master_ip, $ns_name);
    }

    /** Get a Record from a Record ID
     *
     * Retrieve all fields of the record and send it back to the function caller.
     *
     * @param int|string $id Record ID (numeric for SQL backend, encoded string for API backend)
     * @return array|null array of record detail, or null if nothing found
     */
    public function getRecordFromId(int|string $id): ?array
    {
        return $this->recordRepository->getRecordFromId($id);
    }

    /** Get all records from a domain id.
     *
     * Retrieve all fields of the records and send it back to the function caller.
     *
     * @param int $id Domain ID
     * @param int $rowstart Starting row [default=0]
     * @param int $rowamount Number of rows to return in this query [default=9999]
     * @param string $sortby Column to sort by [default='name']
     * @param string $sortDirection Sort direction [default='ASC']
     * @param bool $fetchComments Whether to fetch record comments [default=false]
     *
     * @return array array of record details (empty array if nothing found)
     */
    public function getRecordsFromDomainId(string $db_type, int $id, int $rowstart = 0, int $rowamount = Constants::DEFAULT_MAX_ROWS, string $sortby = 'name', string $sortDirection = 'ASC', bool $fetchComments = false): array
    {
        return $this->recordRepository->getRecordsFromDomainId($db_type, $id, $rowstart, $rowamount, $sortby, $sortDirection, $fetchComments);
    }

    /** Get list of owners for Domain ID
     *
     * @param int $id Domain ID
     *
     * @return array array of owners [id,fullname]
     */
    public static function getUsersFromDomainId($db, int $id): array
    {
        $owners = array();

        $stmt = $db->prepare("SELECT owner FROM zones WHERE domain_id = ?");
        $stmt->execute([$id]);
        $id_owners = $stmt;
        if ($id_owners) {
            while ($r = $id_owners->fetch()) {
                $userStmt = $db->prepare("SELECT username, fullname FROM users WHERE id = ?");
                $userStmt->execute([$r['owner']]);
                $result = $userStmt->fetch();
                if ($result) {
                    $owners[] = array(
                        "id" => $r['owner'],
                        "fullname" => $result["fullname"],
                        "username" => $result["username"],
                    );
                }
            }
        } else {
            return [];
        }
        return $owners;
    }

    /** Get Domain Type for Domain ID
     *
     * @param int $id Domain ID
     *
     * @return string Domain Type [NATIVE,MASTER,SLAVE]
     */
    public function getDomainType(int $id): string
    {
        return $this->domainRepository->getDomainType($id);
    }

    /** Get Slave Domain's Master
     *
     * @param int $id Domain ID
     *
     * @return string|null Master server
     */
    public function getDomainSlaveMaster(int $id)
    {
        return $this->domainRepository->getDomainSlaveMaster($id);
    }

    /** Change Zone Type
     *
     * @param string $type New Zone Type [NATIVE,MASTER,SLAVE]
     * @param int $id Zone ID
     *
     * @return bool
     */
    public function changeZoneType(string $type, int $id): bool
    {
        return $this->domainManager->changeZoneType($type, $id);
    }

    /** Change Slave Zone's Master IP Address
     *
     * @param int $zone_id Zone ID
     * @param string $ip_slave_master Master IP Address
     *
     * @return bool
     */
    public function changeZoneSlaveMaster(int $zone_id, string $ip_slave_master): bool
    {
        return $this->domainManager->changeZoneSlaveMaster($zone_id, $ip_slave_master);
    }

    /** Get Zone Template ID for Zone ID
     *
     * @param $db
     * @param int $zone_id Zone ID
     *
     * @return int Zone Template ID
     */
    public static function getZoneTemplate($db, int $zone_id): int
    {
        return DomainManager::getZoneTemplate($db, $zone_id);
    }

    /** Update All Zone Records for Zone ID with Zone Template
     *
     * @param string $db_type Database type
     * @param int $dns_ttl Default TTL
     * @param int $zone_id Zone ID to update
     * @param int $zone_template_id Zone Template ID to use for update
     *
     * @return bool False when the template was refused or could not be applied
     */
    public function updateZoneRecords(string $db_type, int $dns_ttl, int $zone_id, int $zone_template_id): bool
    {
        return $this->domainManager->updateZoneRecords($db_type, $dns_ttl, $zone_id, $zone_template_id);
    }

    /** Delete array of domains
     *
     * Deletes a domain by a given id.
     * Function always succeeds. If the field is not found in the database, that's what we want anyway.
     *
     * @param int[] $domains Array of Domain IDs to delete
     *
     * @return boolean true on success, false otherwise
     */
    public function deleteDomains(array $domains): bool
    {
        return $this->domainManager->deleteDomains($domains);
    }

    /**
     * Deletes domains and reports which ids were removed and which failed.
     *
     * @param int[] $domains Array of Domain IDs to delete
     *
     * @return array{deleted: int[], failed: int[]}
     */
    public function deleteDomainsReporting(array $domains): array
    {
        return $this->domainManager->deleteDomainsReporting($domains);
    }

    /** Check if record exists
     *
     * @param string $name Record name
     *
     * @return boolean true on success, false on failure
     */
    public function recordNameExists(string $name): bool
    {
        return $this->recordRepository->recordNameExists($name);
    }

    /**
     * Check if non-delegation records exist for a given name
     *
     * Delegation-point data in the parent (NS, DS, and the NSEC and RRSIGs a signed
     * parent keeps there, RFC 4035 section 2.2) is not authoritative data and does
     * not prevent creating a zone at that name.
     *
     * @param string $name Record name
     * @return bool True if non-delegation records exist, false otherwise
     */
    public function hasNonDelegationRecords(string $name): bool
    {
        return $this->recordRepository->hasNonDelegationRecords($name);
    }

    /** Return domain level for given name
     *
     * @param string $name Zone name
     *
     * @return int domain level
     */
    public static function getDomainLevel(string $name): int
    {
        return DomainUtility::getDomainLevel($name);
    }

    /** Return domain second level domain for given name
     *
     * @param string $name Zone name
     *
     * @return string 2nd level domain name
     */
    public static function getSecondLevelDomain(string $name): string
    {
        return DomainUtility::getSecondLevelDomain($name);
    }

    public function hasSimilarRecords($domain_id, $name, $type, $record_id): bool
    {
        return $this->recordRepository->hasSimilarRecords($domain_id, $name, $type, $record_id);
    }

    /**
     * Check if a record with the given parameters already exists
     *
     * @param int $domain_id Domain ID
     * @param string $name Record name
     * @param string $type Record type
     * @param string $content Record content
     * @return bool True if record exists, false otherwise
     */
    public function recordExists(int $domain_id, string $name, string $type, string $content): bool
    {
        return $this->recordRepository->recordExists($domain_id, $name, $type, $content);
    }
}
