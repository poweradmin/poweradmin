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

namespace Poweradmin\Domain\Model;

use Poweradmin\Domain\Utility\DnsHelper;
use Exception;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\DnsFormatter;
use Poweradmin\Domain\Service\DomainParsingService;
use Poweradmin\Domain\Service\DnsValidation\DnsCommonValidator;
use Poweradmin\Domain\Service\DnsValidation\DnsValidatorRegistry;
use Poweradmin\Domain\Service\PermissionService;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Domain\Service\Validation\ValidationResult;
use Poweradmin\Domain\Service\ZoneTemplateRecordValidationService;
use Poweradmin\Infrastructure\Configuration\ConfigurationInterface;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use PDO;
use Poweradmin\Infrastructure\Database\DbCompat;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use Poweradmin\Infrastructure\Database\TableNameService;
use Poweradmin\Infrastructure\Database\PdnsTable;
use Poweradmin\Infrastructure\Logger\PhpErrorLogPsrLogger;
use Poweradmin\Infrastructure\Service\MessageService;
use Psr\Log\LoggerInterface;
use Poweradmin\Infrastructure\Database\CanonicalZoneSql;
use Poweradmin\Infrastructure\Database\SharedZoneIds;

/**
 * Template functions
 *
 * @package Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */
class ZoneTemplate
{
    private ConfigurationInterface $config;
    private PDO $db;
    private DnsFormatter $dnsFormatter;
    private MessageService $messageService;
    private DomainParsingService $domainParsingService;
    private TableNameService $tableNameService;
    private ?DnsBackendProvider $backendProvider;
    private LoggerInterface $logger;
    private ?PermissionService $permissionService = null;
    private ?ZoneTemplateRecordValidationService $recordValidationService = null;

    public function __construct(PDO $db, ConfigurationInterface $config, ?DnsBackendProvider $backendProvider = null, ?LoggerInterface $logger = null)
    {
        $this->db = $db;
        $this->config = $config;
        $this->dnsFormatter = new DnsFormatter($config);
        $this->messageService = new MessageService();
        $this->domainParsingService = new DomainParsingService();
        $this->tableNameService = new TableNameService($config);
        $this->backendProvider = $backendProvider;
        $this->logger = $logger ?? new PhpErrorLogPsrLogger();
    }

    /**
     * Check if the logged-in user has the given permission (admins always pass)
     */
    private function currentUserHasPermission(string $permission): bool
    {
        $userId = (new UserContextService())->getLoggedInUserId();
        if ($userId === null) {
            return false;
        }
        $this->permissionService ??= new PermissionService(new DbUserRepository($this->db, ConfigurationManager::getInstance()));
        return $this->permissionService->hasPermission($userId, $permission);
    }

    private function isApiBackend(): bool
    {
        return $this->backendProvider !== null && $this->backendProvider->isApiBackend();
    }

    /**
     * Check a template record against the validator for its type.
     *
     * Built on demand because the validator registry instantiates every record-type
     * validator, which is wasted work on the paths that never store a record.
     */
    private function validateTemplateRecord(string $name, string $type, string $content, mixed $ttl, mixed $prio): ValidationResult
    {
        $this->recordValidationService ??= new ZoneTemplateRecordValidationService(
            new DnsValidatorRegistry(ConfigurationManager::getInstance(), $this->db, $this->backendProvider)
        );

        return $this->recordValidationService->validate(
            $name,
            $type,
            $content,
            $ttl,
            $prio,
            (int)$this->config->get('dns', 'ttl', 3600)
        );
    }

    /**
     * Replace domain and specific placeholders in DNS records with template placeholders
     *
     * @param string $domain
     * @param array $record
     * @param array $options
     * @return array
     */
    public static function replaceWithTemplatePlaceholders(string $domain, array $record, array $options = []): array
    {
        if (empty($domain)) {
            return [$record['name'], $record['content']];
        }

        // Parse domain into its components
        $domainService = new DomainParsingService();
        $domainComponents = $domainService->parseDomain($domain);
        $domainName = $domainComponents['domain']; // Example: 'example' from 'example.com'
        $tld = $domainComponents['tld'];           // Example: 'com' from 'example.com'

        // Replace domain in name field
        // Not inside a longer label: "otherexample.com" is not a name in "example.com"
        $pattern = '/(?<![A-Za-z0-9_\-\x80-\xff])' . preg_quote($domain, '/') . '$/';
        $name = preg_replace($pattern, '[ZONE]', $record['name']);

        // Replace domain in content field - first handle direct matches
        $content = preg_replace($pattern, '[ZONE]', $record['content']);

        // Now handle cases like example-com.mail.protection.outlook.com
        // Look for domain parts that might be used in content like example-com or example-net
        if (!empty($domainName) && !empty($tld)) {
            $domainHyphenatedPattern = $domainName . '-' . $tld;

            // Replace example-com with [DOMAIN]-[TLD]
            if (strpos($content, $domainHyphenatedPattern) !== false) {
                $content = str_replace($domainHyphenatedPattern, '[DOMAIN]-[TLD]', $content);
            }

            // We'll only use [DOMAIN] and [TLD] placeholders for specific patterns
            // where we can't use [ZONE] directly, like domain-tld formats
            // We won't replace standalone domain and TLD components by default
        }

        // Special handling for SOA records
        if (isset($record['type']) && $record['type'] === 'SOA') {
            $parts = explode(' ', $content);

            if (isset($options['NS1']) && $parts[0] === $options['NS1']) {
                $parts[0] = '[NS1]';
            }

            if (isset($options['HOSTMASTER']) && in_array($parts[1] ?? null, [$options['HOSTMASTER'], DnsHelper::hostmasterName((string)$options['HOSTMASTER'])], true)) {
                $parts[1] = '[HOSTMASTER]';
            }

            // Any numeric serial becomes [SERIAL]; a literal serial in a template
            // would only stamp stale values into zones created from it. Serial 0
            // is kept: it means autoserial and getNextSerial() preserves it.
            if (isset($parts[2]) && ctype_digit($parts[2]) && $parts[2] !== '0') {
                $parts[2] = '[SERIAL]';
            }

            $content = implode(' ', $parts);
        }

        return [$name, $content];
    }

    /**
     * Get a list of all available zone templates
     *
     * @param int $userid User ID
     *
     * @return array array of zone templates [id,name,descr]
     */
    public function getListZoneTempl(int $userid): array
    {
        $query = "SELECT zt.id, zt.name, zt.descr, zt.owner, zt.created_by, zt.is_default,
                      owner_user.username as owner_username,
                      owner_user.fullname as owner_fullname,
                      creator_user.username as creator_username,
                      creator_user.fullname as creator_fullname,
                      COUNT(z.zone_templ_id) as zones_linked
                FROM zone_templ zt
                LEFT JOIN users owner_user ON zt.owner = owner_user.id
                LEFT JOIN users creator_user ON zt.created_by = creator_user.id
                LEFT JOIN zones z ON zt.id = z.zone_templ_id";
        $params = [];

        if (!$this->currentUserHasPermission('user_is_ueberuser')) {
            $query .= " WHERE zt.owner = :userid OR zt.owner = 0";
            $params[':userid'] = $userid;
        }

        $query .= " GROUP BY zt.id, zt.name, zt.descr, zt.owner, zt.created_by, zt.is_default,
                           owner_user.username, owner_user.fullname,
                           creator_user.username, creator_user.fullname
                  ORDER BY zt.name";

        $stmt = $this->db->prepare($query);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * Resolve the system-wide default zone template
     *
     * Resolution order:
     *  1. The template with `is_default = 1` (global only, `owner = 0`)
     *  2. The `dns.default_zone_template` config setting (id or name)
     *  3. null (no default; the form falls back to "none")
     *
     * Names that resolve to multiple templates cause the config setting to be
     * skipped with a warning logged - operators must use the id or rename one
     * of the duplicates.
     *
     * @return int|null Template id, or null if no default is configured
     */
    public function getDefaultTemplateId(): ?int
    {
        $db_type = (string) $this->config->get('database', 'type');
        $boolTrue = DbCompat::boolTrue($db_type);
        $stmt = $this->db->prepare("SELECT id FROM zone_templ WHERE is_default = $boolTrue AND owner = 0 ORDER BY id LIMIT 1");
        $stmt->execute();
        $dbId = $stmt->fetchColumn();
        if ($dbId !== false && $dbId !== null) {
            return (int) $dbId;
        }

        $configured = $this->config->get('dns', 'default_zone_template', null);
        if ($configured === null || $configured === '') {
            return null;
        }

        if (is_int($configured) || (is_string($configured) && ctype_digit($configured))) {
            $id = (int) $configured;
            $check = $this->db->prepare("SELECT 1 FROM zone_templ WHERE id = :id AND owner = 0");
            $check->execute([':id' => $id]);
            if ($check->fetchColumn() === false) {
                $this->logger->warning(
                    'Poweradmin: dns.default_zone_template = {id} does not match any global zone template; falling back to "none".',
                    ['id' => $id]
                );
                return null;
            }
            return $id;
        }

        if (is_string($configured)) {
            $check = $this->db->prepare("SELECT id FROM zone_templ WHERE name = :name AND owner = 0");
            $check->execute([':name' => $configured]);
            $matches = $check->fetchAll(PDO::FETCH_COLUMN);
            if (count($matches) === 0) {
                $this->logger->warning(
                    'Poweradmin: dns.default_zone_template = "{name}" does not match any global zone template; falling back to "none".',
                    ['name' => $configured]
                );
                return null;
            }
            if (count($matches) > 1) {
                $this->logger->warning(
                    'Poweradmin: dns.default_zone_template = "{name}" matches {count} global zone templates; ignoring the setting. Use the template id or rename one of the duplicates.',
                    ['name' => $configured, 'count' => count($matches)]
                );
                return null;
            }
            return (int) $matches[0];
        }

        return null;
    }

    /**
     * Mark a template as the system-wide default. Clears `is_default` from all
     * other templates so only one is flagged at a time. Personal templates
     * (`owner != 0`) cannot be marked default.
     *
     * @param int $zone_templ_id Template id to flag default
     * @return bool True on success, false if the template is not global or does not exist
     */
    public function setDefaultTemplate(int $zone_templ_id): bool
    {
        $owner = $this->db->prepare("SELECT owner FROM zone_templ WHERE id = :id");
        $owner->execute([':id' => $zone_templ_id]);
        $ownerVal = $owner->fetchColumn();
        if ($ownerVal === false) {
            $this->messageService->addSystemError(_('Zone template not found.'));
            return false;
        }
        if ((int) $ownerVal !== 0) {
            $this->messageService->addSystemError(_('Only global zone templates can be set as the default.'));
            return false;
        }

        try {
            // Atomic CASE-WHEN: prevents concurrent writers from each leaving
            // their chosen row flagged.
            $db_type = (string) $this->config->get('database', 'type');
            $boolTrue = DbCompat::boolTrue($db_type);
            $boolFalse = DbCompat::boolFalse($db_type);
            $stmt = $this->db->prepare(
                "UPDATE zone_templ SET is_default = CASE WHEN id = :id THEN $boolTrue ELSE $boolFalse END WHERE owner = 0"
            );
            $stmt->execute([':id' => $zone_templ_id]);
            return true;
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Error setting default zone template: ') . $e->getMessage());
            return false;
        }
    }

    /**
     * Clear the system-wide default zone template flag.
     *
     * @return bool True on success
     */
    public function unsetDefaultTemplate(): bool
    {
        try {
            $db_type = (string) $this->config->get('database', 'type');
            $boolTrue = DbCompat::boolTrue($db_type);
            $boolFalse = DbCompat::boolFalse($db_type);
            $this->db->exec("UPDATE zone_templ SET is_default = $boolFalse WHERE is_default = $boolTrue");
            return true;
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Error clearing default zone template: ') . $e->getMessage());
            return false;
        }
    }

    /**
     * Add a zone template
     *
     * @param array $details zone template details
     * @param int $userid User ID that owns template
     *
     * @return boolean true on success, false otherwise
     */
    public function addZoneTempl(array $details, int $userid): bool
    {
        $zone_name_exists = $this->zoneTemplNameExists($details['templ_name']);

        if (!($this->currentUserHasPermission('zone_templ_add'))) {
            $this->messageService->addSystemError(_("You do not have the permission to add a zone template."));
            return false;
        } elseif ($zone_name_exists != '0') {
            $this->messageService->addSystemError(_('Zone template with this name already exists, please choose another one.'));
        } else {
            $this->db->beginTransaction();

            try {
                // Insert the zone template
                // Written explicitly: web-installer databases from 4.4 have is_default NOT NULL
                // without a default, so omitting it fails the insert.
                $stmt = $this->db->prepare("INSERT INTO zone_templ (name, descr, owner, created_by, is_default) VALUES (:name, :descr, :owner, :created_by, " . DbCompat::boolFalse((string) $this->config->get('database', 'type')) . ")");
                $stmt->execute([
                    ':name' => $details['templ_name'],
                    ':descr' => $details['templ_descr'],
                    // Only ueberusers may create a global template; others get a personal one.
                    ':owner' => $this->resolveTemplateOwner(isset($details['templ_global']), $userid),
                    ':created_by' => $userid // Always set created_by to current user
                ]);

                // Pass the Postgres sequence name explicitly; MySQL/SQLite ignore it.
                $zone_templ_id = $this->db->lastInsertId('zone_templ_id_seq');

                // Add a default SOA record to the template
                $this->addDefaultSOARecordToTemplate((int)$zone_templ_id);

                $this->db->commit();
                return true;
            } catch (Exception $e) {
                $this->db->rollBack();
                $this->messageService->addSystemError(_('Error creating zone template: ') . $e->getMessage());
                return false;
            }
        }
        return false;
    }

    /**
     * Add a default SOA record to a zone template
     *
     * @param int $zone_templ_id Zone template ID
     * @return bool True on success, false otherwise
     */
    private function addDefaultSOARecordToTemplate(int $zone_templ_id): bool
    {
        try {
            // Default values for SOA record
            $name = '[ZONE]';
            $type = 'SOA';
            $content = '[NS1] [HOSTMASTER] [SERIAL] 28800 7200 604800 86400';
            $ttl = (int)$this->config->get('dns', 'ttl');
            $prio = 0;

            // Insert the SOA record
            $stmt = $this->db->prepare("INSERT INTO zone_templ_records (zone_templ_id, name, type, content, ttl, prio) VALUES (:zone_templ_id, :name, :type, :content, :ttl, :prio)");
            $stmt->execute([
                ':zone_templ_id' => $zone_templ_id,
                ':name' => $name,
                ':type' => $type,
                ':content' => $content,
                ':ttl' => $ttl,
                ':prio' => $prio
            ]);

            return true;
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Error adding default SOA record to template: ') . $e->getMessage());
            return false;
        }
    }

    public static function getZoneTemplName($db, $zone_id)
    {
        $stmt = $db->prepare("SELECT zt.name FROM zones z JOIN zone_templ zt ON zt.id = z.zone_templ_id WHERE " . CanonicalZoneSql::canonicalIdColumn('z') . " = :zone_id");
        $stmt->bindValue(':zone_id', $zone_id, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();

        return $result ? $result['name'] : '';
    }

    /**
     * Get name and description of template based on template ID
     *
     * @param int $zone_templ_id Zone template ID
     *
     * @return array zone template details
     */
    public static function getZoneTemplDetails($db, int $zone_templ_id): array
    {
        $stmt = $db->prepare("SELECT * FROM zone_templ WHERE id = :id");
        $stmt->execute([':id' => $zone_templ_id]);
        return $stmt->fetch() ?: [];
    }

    /** Delete a zone template
     *
     * @param int $zone_templ_id Zone template ID
     *
     * @return boolean true on success, false otherwise
     */
    public function deleteZoneTempl(int $zone_templ_id): bool
    {
        if (!($this->currentUserHasPermission('zone_templ_edit'))) {
            $this->messageService->addSystemError(_("You do not have the permission to delete zone templates."));
            return false;
        } else {
            try {
                $this->db->beginTransaction();

                // Delete the zone template
                $stmt = $this->db->prepare("DELETE FROM zone_templ WHERE id = :zone_templ_id");
                $stmt->execute([':zone_templ_id' => $zone_templ_id]);

                // Delete the zone template records
                $stmt = $this->db->prepare("DELETE FROM zone_templ_records WHERE zone_templ_id = :zone_templ_id");
                $stmt->execute([':zone_templ_id' => $zone_templ_id]);

                // Delete references to zone template
                $stmt = $this->db->prepare("DELETE FROM records_zone_templ WHERE zone_templ_id = :zone_templ_id");
                $stmt->execute([':zone_templ_id' => $zone_templ_id]);

                $stmt = $this->db->prepare("DELETE FROM records_zone_templ_api WHERE zone_templ_id = :zone_templ_id");
                $stmt->execute([':zone_templ_id' => $zone_templ_id]);

                // Unlink the zones that used it. Leaving the id behind re-links them to
                // whichever template later reuses it (SQLite and MariaDB reuse ids).
                $stmt = $this->db->prepare("UPDATE zones SET zone_templ_id = 0 WHERE zone_templ_id = :zone_templ_id");
                $stmt->execute([':zone_templ_id' => $zone_templ_id]);

                $this->db->commit();
                return true;
            } catch (Exception $e) {
                $this->db->rollBack();
                $this->messageService->addSystemError(_('Error deleting zone template: ') . $e->getMessage());
                return false;
            }
        }
    }

    /**
     * Delete all zone templates for specific user
     *
     * @param int $userid User ID
     *
     * @return boolean true on success, false otherwise
     */
    public function deleteZoneTemplUserId(int $userid): bool
    {
        if (!($this->currentUserHasPermission('zone_templ_edit'))) {
            $this->messageService->addSystemError(_("You do not have the permission to delete zone templates."));
            return false;
        } else {
            try {
                $stmt = $this->db->prepare("DELETE FROM zone_templ WHERE owner = :owner");
                $stmt->execute([':owner' => $userid]);
                return true;
            } catch (Exception $e) {
                $this->messageService->addSystemError(_('Error deleting user zone templates: ') . $e->getMessage());
                return false;
            }
        }
    }

    /**
     * Count zone template records
     *
     * @param $db
     * @param int $zone_templ_id Zone template ID
     *
     * @return int number of records
     */
    public static function countZoneTemplRecords($db, int $zone_templ_id): int
    {
        $stmt = $db->prepare("SELECT COUNT(id) FROM zone_templ_records WHERE zone_templ_id = :zone_templ_id");
        $stmt->execute([':zone_templ_id' => $zone_templ_id]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Check if zone template exist
     *
     * @param int $zone_templ_id Zone template ID
     *
     * @return boolean true on success, false otherwise
     */
    public static function zoneTemplIdExists($db, int $zone_templ_id): bool
    {
        $stmt = $db->prepare("SELECT COUNT(id) FROM zone_templ WHERE id = :id");
        $stmt->execute([':id' => $zone_templ_id]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Get a zone template record from an id
     *
     * Retrieve all fields of the record and send it back to the function caller.
     *
     * @param int $id zone template record id
     * @param int|null $zone_templ_id restrict the lookup to this template; callers that
     *                                authorised a template must pass it so a record id
     *                                from another template cannot be read
     *
     * @return array zone template record
     * [id,zone_templ_id,name,type,content,ttl,prio] or an empty array if nothing is found
     */
    public static function getZoneTemplRecordFromId($db, int $id, ?int $zone_templ_id = null): array
    {
        $query = "SELECT id, zone_templ_id, name, type, content, ttl, prio FROM zone_templ_records WHERE id = :id";
        $params = [':id' => $id];

        if ($zone_templ_id !== null) {
            $query .= " AND zone_templ_id = :zone_templ_id";
            $params[':zone_templ_id'] = $zone_templ_id;
        }

        $stmt = $db->prepare($query);
        $stmt->execute($params);
        $result = $stmt->fetch();
        return $result ? array(
            "id" => $result["id"],
            "zone_templ_id" => $result["zone_templ_id"],
            "name" => $result["name"],
            "type" => $result["type"],
            "content" => $result["content"],
            "ttl" => $result["ttl"],
            "prio" => $result["prio"],
        ) : [];
    }

    /**
     * Get all zone template records from a zone template id
     *
     * Retrieve all fields of the records and send it back to the function caller.
     *
     * @param int $id zone template ID
     * @param int $rowstart Starting row (default=0)
     * @param int $rowamount Number of rows per query (default=9999)
     * @param string $sortby Column to sort by (default='name')
     *
     * @return array zone template records numerically indexed
     * [id,zone_templd_id,name,type,content,ttl,pro] or empty array if nothing is found
     */
    public static function getZoneTemplRecords($db, int $id, int $rowstart = 0, int $rowamount = Constants::DEFAULT_MAX_ROWS, string $sortby = 'name'): array
    {
        $allowedSortColumns = ['name', 'type', 'content', 'prio', 'ttl'];
        $sortby = in_array($sortby, $allowedSortColumns) ? htmlspecialchars($sortby) : 'name';

        $query = "SELECT id FROM zone_templ_records WHERE zone_templ_id = :id ORDER BY " . $sortby;
        if ($rowamount < Constants::DEFAULT_MAX_ROWS) {
            $query .= " LIMIT " . $rowamount;
            if ($rowstart > 0) {
                $query .= " OFFSET " . $rowstart;
            }
        }

        $stmt = $db->prepare($query);
        $stmt->execute([':id' => $id]);

        $ret = [];
        $retCount = 0;
        while ($r = $stmt->fetch()) {
            // Call get_record_from_id for each row.
            $ret[$retCount] = ZoneTemplate::getZoneTemplRecordFromId($db, $r["id"]);
            $retCount++;
        }
        return ($retCount > 0 ? $ret : []);
    }

    /**
     * Add a record for a zone template
     *
     * This function validates and if correct it inserts it into the database.
     *
     * @param int $zone_templ_id zone template ID
     * @param string $name name part of record
     * @param string $type record type
     * @param string $content record content
     * @param int $ttl TTL
     * @param int $prio Priority
     *
     * @return boolean true if successful, false otherwise
     */
    public function addZoneTemplRecord(int $zone_templ_id, string $name, string $type, string $content, int $ttl, int $prio): bool
    {
        if (!($this->currentUserHasPermission('zone_templ_edit'))) {
            $this->messageService->addSystemError(_("You do not have the permission to add a record to this zone template."));
            return false;
        }

        if (!$this->canStoreTemplateRecordType($type)) {
            $this->messageService->addSystemError(_('You do not have the permission to add this record type to a zone template.'));
            return false;
        }

        if ($content == '') {
            $this->messageService->addSystemError(_('Your content field doesnt have a legit value.'));
            return false;
        }

        if ($name == '') {
            $this->messageService->addSystemError(_('Invalid hostname.'));
            return false;
        }

        // Check if priority is valid for this record type
        if (DnsCommonValidator::parsePriority($prio) === null) {
            if ($type == 'MX' || $type == 'SRV') {
                $this->messageService->addSystemError(_('Priority for MX/SRV records must be a number between 0 and 65535.'));
                return false;
            }
        }

        // Add double quotes to content if it is a TXT record and dns_txt_auto_quote is enabled
        $content = $this->dnsFormatter->formatContent($type, $content);

        $validationResult = $this->validateTemplateRecord($name, $type, $content, $ttl, $prio);
        if (!$validationResult->isValid()) {
            $this->messageService->addSystemError($validationResult->getFirstError());
            return false;
        }

        $query = "INSERT INTO zone_templ_records (zone_templ_id, name, type, content, ttl, prio) VALUES (:zone_templ_id, :name, :type, :content, :ttl, :prio)";

        try {
            $stmt = $this->db->prepare($query);
            $stmt->execute([
                ':zone_templ_id' => $zone_templ_id,
                ':name' => $name,
                ':type' => $type,
                ':content' => $content,
                ':ttl' => $ttl,
                ':prio' => $prio
            ]);
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Error adding zone template record: ') . $e->getMessage());
            return false;
        }

        return true;
    }

    /**
     * Confirm the current user may store this record type in a zone template.
     *
     * @param string $type DNS record type
     *
     * @return boolean true when the type is allowed
     */
    private function canStoreTemplateRecordType(string $type): bool
    {
        return !Permission::isTemplateRecordTypeRestricted($type, Permission::getEditPermission($this->db));
    }

    /**
     * Resolve the owner column for a template. A global template (owner 0) is
     * reserved for ueberusers; anyone else owns the template personally.
     *
     * @param bool $requestedGlobal whether the request asked for a global template
     * @param int $userid the current user id
     *
     * @return int 0 for a permitted global template, otherwise the user id
     */
    private function resolveTemplateOwner(bool $requestedGlobal, int $userid): int
    {
        if ($requestedGlobal && $this->currentUserHasPermission('user_is_ueberuser')) {
            return 0;
        }

        return $userid;
    }

    /**
     * Modify zone template record
     *
     * Edit a record for a zone template.
     * This function validates it if correct it inserts it into the database.
     *
     * @param array $record zone record array
     * @param int $zone_templ_id template the caller is authorized to edit
     *
     * @return boolean true on success, false otherwise
     */
    public function editZoneTemplRecord(array $record, int $zone_templ_id): bool
    {
        if (!($this->currentUserHasPermission('zone_templ_edit'))) {
            $this->messageService->addSystemError(_("You do not have permission to edit this record."));
            return false;
        }

        // Reject a record id that lives in another template, even when the caller owns this one.
        $storedRecord = self::getZoneTemplRecordFromId($this->db, (int)($record['rid'] ?? 0), $zone_templ_id);
        if (empty($storedRecord)) {
            $this->messageService->addSystemError(_('The record does not belong to this zone template.'));
            return false;
        }

        // Both types are gated: checking only the submitted one would let a
        // protected record be overwritten by relabelling it as an allowed type.
        if (
            !$this->canStoreTemplateRecordType((string)$storedRecord['type'])
            || !$this->canStoreTemplateRecordType($record['type'] ?? '')
        ) {
            $this->messageService->addSystemError(_('You do not have the permission to add this record type to a zone template.'));
            return false;
        }

        if ($record['name'] == "") {
            $this->messageService->addSystemError(_('Invalid hostname.'));
            return false;
        }

        // Check if priority is valid for this record type
        if (DnsCommonValidator::parsePriority($record['prio']) === null) {
            if ($record['type'] == 'MX' || $record['type'] == 'SRV') {
                $this->messageService->addSystemError(_('Priority for MX/SRV records must be a number between 0 and 65535.'));
                return false;
            }
        }

        // Add double quotes to content if it is a TXT record and dns_txt_auto_quote is enabled
        $record['content'] = $this->dnsFormatter->formatContent($record['type'], $record['content']);

        $validationResult = $this->validateTemplateRecord(
            $record['name'],
            $record['type'],
            $record['content'],
            $record['ttl'],
            $record['prio'] ?? 0
        );
        if (!$validationResult->isValid()) {
            $this->messageService->addSystemError($validationResult->getFirstError());
            return false;
        }

        try {
            $stmt = $this->db->prepare("UPDATE zone_templ_records
                                SET name = :name,
                                type = :type,
                                content = :content,
                                ttl = :ttl,
                                prio = :prio
                                WHERE id = :id");

            $stmt->execute([
                ':name' => $record['name'],
                ':type' => $record['type'],
                ':content' => $record['content'],
                ':ttl' => $record['ttl'],
                ':prio' => $record['prio'] ?? 0,
                ':id' => $record['rid']
            ]);

            return true;
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Error updating zone template record: ') . $e->getMessage());
            return false;
        }
    }

    /**
     * Delete a record for a zone template by a given id
     *
     * @param int $rid template record id
     * @param int $zone_templ_id template the caller is authorized to edit
     *
     * @return boolean true on success, false otherwise
     */
    public function deleteZoneTemplRecord(int $rid, int $zone_templ_id): bool
    {
        if (!($this->currentUserHasPermission('zone_templ_edit'))) {
            $this->messageService->addSystemError(_("You do not have the permission to delete this record."));
            return false;
        }

        // Reject a record id that lives in another template, even when the caller owns this one.
        $storedRecord = self::getZoneTemplRecordFromId($this->db, $rid, $zone_templ_id);
        if (empty($storedRecord)) {
            $this->messageService->addSystemError(_('The record does not belong to this zone template.'));
            return false;
        }

        // A caller who may not create this type may not remove one either.
        if (!$this->canStoreTemplateRecordType((string)$storedRecord['type'])) {
            $this->messageService->addSystemError(_('You do not have the permission to delete this record type from a zone template.'));
            return false;
        }

        try {
            $stmt = $this->db->prepare("DELETE FROM zone_templ_records WHERE id = :id");
            $stmt->execute([':id' => $rid]);
            return true;
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Error deleting zone template record: ') . $e->getMessage());
            return false;
        }
    }

    /**
     * Check if the session user is the owner for the zone template
     *
     * @param int $zone_templ_id zone template id
     * @param int $userid user id
     *
     * @return boolean true on success, false otherwise
     */
    /**
     * Whether a posted template id may be applied to a zone.
     *
     * Follows the listing scope: no template, a global template (owner 0), the
     * user's own template, or any template for an administrator.
     *
     * @param mixed $zone_templ_id Posted template id ("none", "", 0 or an id)
     */
    public function canUseTemplate(mixed $zone_templ_id, int $userid, bool $isAdmin): bool
    {
        if ($zone_templ_id === null || $zone_templ_id === '' || $zone_templ_id === 'none') {
            return true;
        }
        if (!is_numeric($zone_templ_id)) {
            return false;
        }
        $zone_templ_id = (int)$zone_templ_id;
        if ($zone_templ_id === 0) {
            return true;
        }
        if ($isAdmin) {
            return true;
        }

        $stmt = $this->db->prepare("SELECT owner FROM zone_templ WHERE id = :id");
        $stmt->execute([':id' => $zone_templ_id]);
        $owner = $stmt->fetchColumn();
        if ($owner === false || $owner === null) {
            return false;
        }

        return (int)$owner === 0 || (int)$owner === $userid;
    }

    /**
     * canUseTemplate() for the logged-in user.
     */
    public function canCurrentUserUseTemplate(mixed $zone_templ_id): bool
    {
        $userId = (int)((new UserContextService())->getLoggedInUserId() ?? 0);

        return $this->canUseTemplate($zone_templ_id, $userId, $this->currentUserHasPermission('user_is_ueberuser'));
    }

    public function isUserOwnerOfTemplate(int $zone_templ_id, int $userid): bool
    {
        try {
            $stmt = $this->db->prepare("SELECT owner FROM zone_templ WHERE id = :id");
            $stmt->execute([':id' => $zone_templ_id]);
            $result = $stmt->fetchColumn();

            return ($result == $userid);
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Error checking template ownership: ') . $e->getMessage());
            return false;
        }
    }

    /**
     * Add a zone template from zone / another template
     *
     * @param string $template_name template name
     * @param string $description description
     * @param int $userid user id
     * @param array $records array of zone records
     * @param array $options
     * @param string $domain domain to substitute with '[ZONE]' (optional) [default=null]
     *
     * @return boolean true on success, false otherwise
     */
    public function addZoneTemplSaveAs(string $template_name, string $description, int $userid, array $records, array $options, string $domain = ''): bool
    {
        if (!($this->currentUserHasPermission('zone_templ_add'))) {
            $this->messageService->addSystemError(_("You do not have the permission to add a zone template."));
            return false;
        } else {
            try {
                $this->db->beginTransaction();

                // A global template (owner 0) is reserved for ueberusers.
                $isGlobal = isset($options['global']) && $options['global'] === true;
                $owner = $this->resolveTemplateOwner($isGlobal, $userid);

                // Written explicitly: web-installer databases from 4.4 have is_default NOT NULL
                // without a default, so omitting it fails the insert.
                $stmt = $this->db->prepare("INSERT INTO zone_templ (name, descr, owner, created_by, is_default) 
                    VALUES (:name, :descr, :owner, :created_by, " . DbCompat::boolFalse((string) $this->config->get('database', 'type')) . ")");

                $stmt->execute([
                    ':name' => $template_name,
                    ':descr' => $description,
                    ':owner' => $owner,
                    ':created_by' => $userid
                ]);

                // Pass the Postgres sequence name explicitly; MySQL/SQLite ignore it.
                $zone_templ_id = $this->db->lastInsertId('zone_templ_id_seq');

                // Check if the records include an SOA record
                $hasSOA = false;

                // Prepare statement once outside the loop for better performance
                $recordStmt = $this->db->prepare("INSERT INTO zone_templ_records 
                    (zone_templ_id, name, type, content, ttl, prio) 
                    VALUES (:zone_templ_id, :name, :type, :content, :ttl, :prio)");

                $skippedTypes = [];
                $invalidRecords = [];

                foreach ($records as $record) {
                    // Skip rather than fail: a saved zone legitimately carries records
                    // the caller may read but not author. Skipped types are reported below.
                    if (!$this->canStoreTemplateRecordType((string)$record['type'])) {
                        $skippedTypes[strtoupper((string)$record['type'])] = true;
                        continue;
                    }

                    list($name, $content) = self::replaceWithTemplatePlaceholders($domain, $record, $options);

                    // A saved zone can hold rows written outside Poweradmin that its validators refuse
                    $validation = $this->validateTemplateRecord($name, (string)$record['type'], (string)$content, $record['ttl'] ?? null, $record['prio'] ?? null);
                    if (!$validation->isValid()) {
                        $invalidRecords[] = $name . ' ' . $record['type'];
                        continue;
                    }

                    if ($record['type'] === 'SOA') {
                        $hasSOA = true;
                    }

                    $recordStmt->execute([
                        ':zone_templ_id' => $zone_templ_id,
                        ':name' => $name,
                        ':type' => $record['type'],
                        ':content' => $content,
                        ':ttl' => $record['ttl'],
                        ':prio' => $record['prio'] ?? 0
                    ]);
                }

                // If there's no SOA record, add one automatically
                if (!$hasSOA) {
                    $this->addDefaultSOARecordToTemplate((int)$zone_templ_id);
                }

                $this->db->commit();

                if ($skippedTypes !== []) {
                    $this->messageService->addSystemError(sprintf(
                        _('These record types were left out of the template because you may not add them: %s'),
                        implode(', ', array_keys($skippedTypes))
                    ));
                }

                if ($invalidRecords !== []) {
                    $this->messageService->addSystemError(sprintf(
                        _('These records were left out of the template because they are not valid: %s'),
                        implode(', ', array_slice($invalidRecords, 0, 10)) . (count($invalidRecords) > 10 ? sprintf(' (+%d)', count($invalidRecords) - 10) : '')
                    ));
                }

                return true;
            } catch (Exception $e) {
                $this->db->rollBack();
                $this->messageService->addSystemError(_('Error creating zone template: ') . $e->getMessage());
                return false;
            }
        }
    }

    /**
     * Get list of all zones using template
     *
     * @param int $zone_templ_id zone template id
     * @param int $userid user id
     *
     * @return array array of zones ids
     */
    public function getListZoneUseTempl(int $zone_templ_id, int $userid): array
    {
        if ($this->isApiBackend()) {
            $perm_edit = Permission::getEditPermission($this->db);
            $params = [':zone_templ_id' => $zone_templ_id];
            $sql_add = '';

            if ($perm_edit != "all") {
                $sql_add = " AND zones.owner = :userid";
                $params[':userid'] = $userid;
            }

            $query = "SELECT " . CanonicalZoneSql::canonicalIdColumn() . " AS domain_id FROM zones WHERE zone_templ_id = :zone_templ_id" . $sql_add;
            try {
                $stmt = $this->db->prepare($query);
                $stmt->execute($params);
                return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            } catch (Exception $e) {
                $this->messageService->addSystemError(_('Error retrieving zones using template: ') . $e->getMessage());
                return [];
            }
        }

        $perm_edit = Permission::getEditPermission($this->db);

        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $params = [':zone_templ_id' => $zone_templ_id];
        $sql_add = '';

        if ($perm_edit != "all") {
            $sql_add = " AND zones.domain_id = $domains_table.id AND zones.owner = :userid";
            $params[':userid'] = $userid;
        }

        $query = "SELECT zones.id,
            zones.domain_id,
            $domains_table.name,
            $domains_table.type,
            Record_Count.count_records
            FROM $domains_table
            INNER JOIN zones ON $domains_table.id=zones.domain_id
            LEFT JOIN (
                SELECT COUNT(domain_id) AS count_records, domain_id FROM $records_table GROUP BY domain_id
            ) Record_Count ON Record_Count.domain_id=$domains_table.id
            WHERE 1=1" . $sql_add . "
            AND zones.zone_templ_id = :zone_templ_id
            GROUP BY $domains_table.name, zones.id, zones.domain_id, $domains_table.type, Record_Count.count_records";

        try {
            $stmt = $this->db->prepare($query);
            $stmt->execute($params);

            $zone_list = [];
            while ($zone = $stmt->fetch()) {
                $zone_list[] = $zone['domain_id'];
            }
            return $zone_list;
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Error retrieving zones using template: ') . $e->getMessage());
            return [];
        }
    }

    /**
     * Get id pairs for zones using a template.
     *
     * Returns rows of ['zone_id' => zones.id, 'domain_id' => zones.domain_id] so callers
     * can pass the right value to PowerDNS-side operations (domain_id) and to
     * Poweradmin-native sync tracking (zone_id). On SQL backends the result is
     * inner-joined against the PowerDNS domains table to skip orphaned mappings
     * whose domain_id no longer exists (those would crash later in updateZoneRecords).
     *
     * @param int $zone_templ_id zone template id
     * @param int $userid user id
     *
     * @return array<int, array{zone_id:int, domain_id:int}>
     */
    public function getZoneAndDomainIdsByTemplate(int $zone_templ_id, int $userid): array
    {
        $perm_edit = Permission::getEditPermission($this->db);
        $params = [':zone_templ_id' => $zone_templ_id];

        if ($this->isApiBackend()) {
            $sql_add = '';
            if ($perm_edit != "all") {
                $sql_add = " AND owner = :userid";
                $params[':userid'] = $userid;
            }
            $query = "SELECT id AS zone_id, " . CanonicalZoneSql::canonicalIdColumn() . " AS domain_id FROM zones WHERE zone_templ_id = :zone_templ_id" . $sql_add;
        } else {
            $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
            $sql_add = '';
            if ($perm_edit != "all") {
                $sql_add = " AND zones.owner = :userid";
                $params[':userid'] = $userid;
            }
            $query = "SELECT zones.id AS zone_id, zones.domain_id
                      FROM zones
                      INNER JOIN $domains_table ON $domains_table.id = zones.domain_id
                      WHERE zones.zone_templ_id = :zone_templ_id" . $sql_add;
        }

        try {
            $stmt = $this->db->prepare($query);
            $stmt->execute($params);

            $rows = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $rows[] = [
                    'zone_id' => (int) $row['zone_id'],
                    'domain_id' => (int) $row['domain_id'],
                ];
            }
            return $rows;
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Error retrieving zones using template: ') . $e->getMessage());
            return [];
        }
    }

    /**
     * Get detailed information about zones using a specific template
     *
     * @param int $zone_templ_id zone template id
     * @param int $userid user id
     *
     * @return array array of zone details
     */
    public function getZonesUsingTemplate(int $zone_templ_id, int $userid): array
    {
        if ($this->isApiBackend()) {
            $perm_edit = Permission::getEditPermission($this->db);
            $params = [':zone_templ_id' => $zone_templ_id];
            $sql_add = '';

            if ($perm_edit != "all") {
                // A shared id stays off the list: its rows cannot be told apart (see SharedZoneIds)
                $sql_add = " AND zones.owner = :userid AND " . CanonicalZoneSql::canonicalIdColumn('zones')
                    . " NOT IN (" . SharedZoneIds::sharedIdsSql() . ")";
                $params[':userid'] = $userid;
            }

            try {
                $query = "SELECT " . CanonicalZoneSql::canonicalIdColumn('zones') . " AS domain_id, zones.owner, zones.comment,
                          u.username as owner_name, u.fullname as owner_fullname
                          FROM zones
                          LEFT JOIN users u ON zones.owner = u.id
                          WHERE zones.zone_templ_id = :zone_templ_id" . $sql_add . "
                          ORDER BY 1";
                $stmt = $this->db->prepare($query);
                $stmt->execute($params);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $result = [];
                foreach ($rows as $row) {
                    $zoneId = (int)$row['domain_id'];
                    $zoneData = $this->backendProvider->getZoneById($zoneId);
                    $countRecords = $this->backendProvider->countZoneRecords($zoneId);
                    $result[] = [
                        'id' => $zoneId,
                        'name' => $zoneData['name'] ?? '',
                        'type' => $zoneData['type'] ?? '',
                        'count_records' => $countRecords,
                        'owner' => $row['owner'],
                        'comment' => $row['comment'],
                        'owner_name' => $row['owner_name'],
                        'owner_fullname' => $row['owner_fullname'],
                    ];
                }

                usort($result, fn($a, $b) => strcasecmp($a['name'], $b['name']));
                return $result;
            } catch (Exception $e) {
                $this->messageService->addSystemError(_('Failed to get list of zones using template: ') . $e->getMessage());
                return [];
            }
        }

        $perm_edit = Permission::getEditPermission($this->db);

        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $params = [':zone_templ_id' => $zone_templ_id];
        $sql_add = '';

        if ($perm_edit != "all") {
            $sql_add = " AND zones.domain_id = $domains_table.id AND zones.owner = :userid";
            $params[':userid'] = $userid;
        }

        $query = "SELECT $domains_table.id,
                $domains_table.name,
                $domains_table.type,
                Record_Count.count_records,
                zones.owner,
                zones.comment,
                u.username as owner_name,
                u.fullname as owner_fullname
                FROM $domains_table
                LEFT JOIN zones ON $domains_table.id=zones.domain_id
                LEFT JOIN users u ON zones.owner=u.id
                LEFT JOIN (
                    SELECT COUNT(domain_id) AS count_records, domain_id FROM $records_table GROUP BY domain_id
                ) Record_Count ON Record_Count.domain_id=$domains_table.id
                WHERE 1=1" . $sql_add . "
                AND zone_templ_id = :zone_templ_id
                GROUP BY $domains_table.name, $domains_table.id, $domains_table.type,
                        Record_Count.count_records, zones.owner, zones.comment,
                        u.username, u.fullname
                ORDER BY $domains_table.name";

        try {
            $stmt = $this->db->prepare($query);
            $stmt->execute($params);
            return $stmt->fetchAll();
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Failed to get list of zones using template: ') . $e->getMessage());
            return [];
        }
    }

    /**
     * Modify zone template
     *
     * @param array $details array of new zone template details
     * @param int $zone_templ_id zone template id
     * @param int $user_id User ID that is editing the template
     *
     * @return boolean true on success, false otherwise
     */
    public function editZoneTempl(array $details, int $zone_templ_id, int $user_id): bool
    {
        $zone_name_exists = $this->zoneTemplNameAndIdExists($details['templ_name'], $zone_templ_id);
        if (!($this->currentUserHasPermission('zone_templ_edit'))) {
            $this->messageService->addSystemError(_("You do not have the permission to edit a zone template."));
            return false;
        } elseif ($zone_name_exists != '0') {
            $this->messageService->addSystemError(_('Zone template with this name already exists, please choose another one.'));
            return false;
        } else {
            $query = 'UPDATE zone_templ SET name=:templ_name, descr=:templ_descr';
            $params = [
                "templ_name" => $details['templ_name'],
                "templ_descr" => $details['templ_descr'],
                "templ_id" => $zone_templ_id
            ];

            // Making a template global (owner 0) is reserved for ueberusers; keep created_by intact.
            if ($this->resolveTemplateOwner(isset($details['templ_global']), $user_id) === 0) {
                $query .= ', owner=0';
            } else {
                // Private templates cannot be the default; clear the flag to
                // avoid leaving an orphan that the resolver would then ignore.
                $db_type = (string) $this->config->get('database', 'type');
                $boolFalse = DbCompat::boolFalse($db_type);
                $query .= ', owner=:templ_owner, is_default=' . $boolFalse;
                $params['templ_owner'] = $user_id;
            }

            $query .= ' WHERE id=:templ_id';
            $stmt = $this->db->prepare($query);

            $stmt->execute($params);

            return true;
        }
    }


    /**
     * Unlink a zone from its template
     *
     * @param int $zone_id Zone ID to unlink
     * @return bool True on success, false on failure
     */
    public function unlinkZoneFromTemplate(int $zone_id): bool
    {
        try {
            $stmt = $this->db->prepare("UPDATE zones SET zone_templ_id = 0 WHERE domain_id = ?");
            $stmt->bindValue(1, $zone_id, PDO::PARAM_INT);
            $stmt->execute();
            // Left behind, the sync rows keep counting the zone as out of date against the template (#1660)
            $stmt = $this->db->prepare("DELETE FROM zone_template_sync WHERE zone_id IN (SELECT id FROM zones WHERE domain_id = ?)");
            $stmt->bindValue(1, $zone_id, PDO::PARAM_INT);
            $stmt->execute();
            return true;
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Error unlinking zone from template: ') . $e->getMessage());
            return false;
        }
    }

    /**
     * Get zone details by zone IDs
     *
     * @param array $zone_ids Array of zone IDs
     * @return array Array of zone details
     */
    public function getZonesByIds(array $zone_ids): array
    {
        if (empty($zone_ids)) {
            return [];
        }

        if ($this->isApiBackend()) {
            try {
                $result = [];
                foreach ($zone_ids as $zid) {
                    $zoneData = $this->backendProvider->getZoneById((int)$zid);
                    if ($zoneData) {
                        $result[] = [
                            'id' => $zoneData['id'],
                            'name' => $zoneData['name'],
                            'type' => $zoneData['type'],
                        ];
                    }
                }
                usort($result, fn($a, $b) => strcasecmp($a['name'], $b['name']));
                return $result;
            } catch (Exception $e) {
                $this->messageService->addSystemError(_('Error retrieving zones: ') . $e->getMessage());
                return [];
            }
        }

        try {
            $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

            $placeholders = str_repeat('?,', count($zone_ids) - 1) . '?';
            $stmt = $this->db->prepare("SELECT d.id, d.name, d.type
                                        FROM $domains_table d
                                        WHERE d.id IN ($placeholders)
                                        ORDER BY d.name");
            $stmt->execute($zone_ids);
            return $stmt->fetchAll();
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Error retrieving zones: ') . $e->getMessage());
            return [];
        }
    }

    /**
     * Check if zone template name exists
     *
     * @param string $zone_templ_name zone template name
     *
     * @return bool number of matching templates
     */
    public function zoneTemplNameExists(string $zone_templ_name): bool
    {
        try {
            $stmt = $this->db->prepare("SELECT COUNT(id) FROM zone_templ WHERE name = :name");
            $stmt->execute([':name' => $zone_templ_name]);
            return (bool) $stmt->fetchColumn();
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Error checking template name existence: ') . $e->getMessage());
            return false;
        }
    }

    /**
     * Get zone template IDs by name
     *
     * Returns all template IDs matching the given name. Since template names
     * are not unique in the database, multiple IDs may be returned.
     *
     * @param string $name Zone template name
     * @return int[] Array of matching template IDs
     */
    public function getZoneTemplIdsByName(string $name): array
    {
        try {
            $stmt = $this->db->prepare("SELECT id FROM zone_templ WHERE name = :name");
            $stmt->execute([':name' => $name]);
            return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Error looking up template by name: ') . $e->getMessage());
            return [];
        }
    }

    /**
     * Check if zone template name and id exists
     *
     * @param string $zone_templ_name zone template name
     * @param int $zone_templ_id zone template id
     *
     * @return bool number of matching templates
     */
    public function zoneTemplNameAndIdExists(string $zone_templ_name, int $zone_templ_id): bool
    {
        try {
            $stmt = $this->db->prepare("SELECT COUNT(id) FROM zone_templ WHERE name = :name AND id != :id");
            $stmt->execute([
                ':name' => $zone_templ_name,
                ':id' => $zone_templ_id
            ]);
            return (bool) $stmt->fetchColumn();
        } catch (Exception $e) {
            $this->messageService->addSystemError(_('Error checking template existence: ') . $e->getMessage());
            return false;
        }
    }

    /**
     * Parse string and substitute domain and serial
     *
     * @param string $val string to parse containing tokens like '[ZONE]', '[SERIAL]', '[UNIXTIME]' or '[COUNTER]'
     * @param string $domain domain to substitute for '[ZONE]'
     * @param string|null $recordType record type of $val; when given it authoritatively
     *        decides SOA-timer completion. Legacy 2-arg callers fall back to a heuristic.
     *
     * @return string interpolated/parsed string
     */
    public function parseTemplateValue(string $val, string $domain, ?string $recordType = null): string
    {
        // A view variant "example.com..internal" fills the placeholders with the name it serves
        $domain = DnsHelper::zoneApexName($domain);
        $dns_ns1 = $this->config->get('dns', 'ns1');
        $dns_ns2 = $this->config->get('dns', 'ns2');
        $dns_ns3 = $this->config->get('dns', 'ns3');
        $dns_ns4 = $this->config->get('dns', 'ns4');
        $dns_hostmaster = (string)$this->config->get('dns', 'hostmaster');
        // Other types, such as a DMARC TXT with "mailto:[HOSTMASTER]", need the address as configured
        if ($recordType === RecordType::SOA) {
            $dns_hostmaster = DnsHelper::hostmasterName($dns_hostmaster);
        }

        // Get SOA parameters for SOA records
        $soa_refresh = $this->config->get('dns', 'soa_refresh');
        $soa_retry = $this->config->get('dns', 'soa_retry');
        $soa_expire = $this->config->get('dns', 'soa_expire');
        $soa_minimum = $this->config->get('dns', 'soa_minimum');

        $serial = date("Ymd");
        $serial .= "00";

        // Parse domain components
        $domainComponents = $this->domainParsingService->parseDomain($domain);
        $domainName = $domainComponents['domain'];
        $tld = $domainComponents['tld'];

        $val = str_replace('[ZONE]', $domain, $val);
        $val = str_replace('[DOMAIN]', $domainName, $val);
        $val = str_replace('[TLD]', $tld, $val);
        $val = str_replace('[SERIAL]', $serial, $val);
        // Alternative SOA serial formats: both stay below 1979999999, so
        // getNextSerial() treats them as plain counters and bumps them by 1.
        $val = str_replace('[UNIXTIME]', (string)time(), $val);
        $val = str_replace('[COUNTER]', '1', $val);
        $val = str_replace('[NS1]', $dns_ns1, $val);
        $val = str_replace('[NS2]', $dns_ns2, $val);
        $val = str_replace('[NS3]', $dns_ns3, $val);
        $val = str_replace('[NS4]', $dns_ns4, $val);
        $val = str_replace('[HOSTMASTER]', $dns_hostmaster, $val);

        // Add SOA value placeholders
        $val = str_replace('[SOA_REFRESH]', $soa_refresh, $val);
        $val = str_replace('[SOA_RETRY]', $soa_retry, $val);
        $val = str_replace('[SOA_EXPIRE]', $soa_expire, $val);
        $val = str_replace('[SOA_MINIMUM]', $soa_minimum, $val);

        // Only SOA content gets timer completion. With an explicit record type we
        // decide precisely; without one (legacy 2-arg callers) we keep the old
        // substring heuristic so behavior is unchanged for them.
        $isSoaValue = $recordType !== null
            ? $recordType === RecordType::SOA
            : str_contains($val, 'SOA');
        if ($isSoaValue) {
            // A complete SOA rdata has at least 7 fields:
            // primary hostmaster serial refresh retry expire minimum
            if (count(explode(' ', $val)) < 7) {
                $val .= " $soa_refresh $soa_retry $soa_expire $soa_minimum";
            }
        }

        if ($recordType === RecordType::TXT) {
            $val = self::quoteTxt($val);
        }

        return $recordType === null ? $val : DnsFormatter::quoteEch($recordType, $val);
    }

    /**
     * Template TXT content is stored as typed, but PowerDNS only accepts the
     * presentation form: an unquoted "v=spf1 mx -all" is three strings, and the
     * API refuses it outright.
     */
    private static function quoteTxt(string $content): string
    {
        $content = trim($content);
        if ($content === '' || (str_starts_with($content, '"') && str_ends_with($content, '"'))) {
            return $content;
        }

        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $content) . '"';
    }
}
