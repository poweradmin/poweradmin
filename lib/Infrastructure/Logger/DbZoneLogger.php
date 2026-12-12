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

namespace Poweradmin\Infrastructure\Logger;

use PDO;
use Poweradmin\Application\Service\DnsBackendProviderFactory;
use Poweradmin\Application\Service\RepositoryFactory;
use Poweradmin\Domain\Model\Constants;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Database\DbCompat;
use Poweradmin\Infrastructure\Database\CanonicalZoneSql;

class DbZoneLogger
{
    private PDO $db;
    private ConfigurationManager $config;
    private ?DnsBackendProvider $backendProvider;

    public function __construct($db, ?DnsBackendProvider $backendProvider = null)
    {
        $this->db = $db;
        $this->config = ConfigurationManager::getInstance();
        $this->config->initialize();
        $this->backendProvider = $backendProvider;
    }

    private function isApiBackend(): bool
    {
        return $this->backendProvider !== null && $this->backendProvider->isApiBackend();
    }

    // The event column is varchar(2048) on every database; an overlong message would fail the INSERT.
    private const EVENT_MAX_LENGTH = 2048;

    private function fitEvent($msg): string
    {
        $msg = (string) $msg;
        if (mb_strlen($msg, 'UTF-8') <= self::EVENT_MAX_LENGTH) {
            return $msg;
        }

        return mb_substr($msg, 0, self::EVENT_MAX_LENGTH - 3, 'UTF-8') . '...';
    }

    public function doLog($msg, $zone_id, $priority): void
    {
        $stmt = $this->db->prepare('INSERT INTO log_zones (zone_id, event, priority) VALUES (:zone_id, :msg, :priority)');
        $stmt->execute([
            ':msg' => $this->fitEvent($msg),
            ':zone_id' => $zone_id,
            ':priority' => $priority,
        ]);
    }

    public function countAllLogs()
    {
        $stmt = $this->db->query("SELECT count(*) AS number_of_logs FROM log_zones");
        return $stmt->fetch()['number_of_logs'];
    }

    public function countLogsByDomain($domain)
    {
        if ($this->isApiBackend()) {
            $stmt = $this->db->prepare("
                SELECT count(zones.id) as number_of_logs
                FROM log_zones
                INNER JOIN zones ON " . CanonicalZoneSql::canonicalIdColumn('zones') . " = log_zones.zone_id
                WHERE zones.zone_name IS NOT NULL AND zones.zone_name " . DbCompat::caseInsensitiveLike((string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)) . " :search_by ESCAPE '!'
            ");
        } else {
            $pdns_db_name = $this->config->get('database', 'pdns_db_name');
            $domains_table = $pdns_db_name ? "$pdns_db_name.domains" : "domains";

            $stmt = $this->db->prepare("
                SELECT count($domains_table.id) as number_of_logs
                FROM log_zones
                INNER JOIN $domains_table ON $domains_table.id = log_zones.zone_id
                WHERE $domains_table.name " . DbCompat::caseInsensitiveLike((string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)) . " :search_by ESCAPE '!'
            ");
        }

        $name = "%" . DbCompat::escapeLike($domain) . "%";
        $stmt->execute(['search_by' => $name]);
        return $stmt->fetch()['number_of_logs'];
    }

    public function getAllLogs($limit, $offset): array
    {
        $stmt = $this->db->prepare("
                    SELECT * FROM log_zones
                    ORDER BY created_at DESC
                    LIMIT :limit
                    OFFSET :offset
        ");

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $records = $stmt->fetchAll();
        return $this->processFetchedLogs($records);
    }

    public function getLogsForDomain($domain, $limit, $offset): array
    {
        if (!($this->checkIfDomainExist($domain))) {
            return array();
        }

        if ($this->isApiBackend()) {
            $stmt = $this->db->prepare("
                SELECT log_zones.id, log_zones.event, log_zones.created_at, zones.zone_name as name
                FROM log_zones
                INNER JOIN zones ON " . CanonicalZoneSql::canonicalIdColumn('zones') . " = log_zones.zone_id
                WHERE zones.zone_name IS NOT NULL AND zones.zone_name " . DbCompat::caseInsensitiveLike((string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)) . " :search_by ESCAPE '!'
                ORDER BY log_zones.created_at DESC
                LIMIT :limit
                OFFSET :offset");
        } else {
            $pdns_db_name = $this->config->get('database', 'pdns_db_name');
            $domains_table = $pdns_db_name ? "$pdns_db_name.domains" : "domains";

            $stmt = $this->db->prepare("
                SELECT log_zones.id, log_zones.event, log_zones.created_at, $domains_table.name
                FROM log_zones
                INNER JOIN $domains_table ON $domains_table.id = log_zones.zone_id
                WHERE $domains_table.name " . DbCompat::caseInsensitiveLike((string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)) . " :search_by ESCAPE '!'
                ORDER BY log_zones.created_at DESC
                LIMIT :limit
                OFFSET :offset");
        }

        $domain = "%" . DbCompat::escapeLike($domain) . "%";
        $stmt->bindValue(':search_by', $domain, PDO::PARAM_STR);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $records = $stmt->fetchAll();
        return $this->processFetchedLogs($records);
    }

    public function checkIfDomainExist($domain_searched): bool
    {
        if ($domain_searched == "") {
            return false;
        }

        $backendProvider = $this->backendProvider ?? DnsBackendProviderFactory::create($this->db, $this->config);
        $repositoryFactory = new RepositoryFactory($this->db, $this->config, $backendProvider);
        $domainRepository = $repositoryFactory->createDomainRepository();
        // Only zone names are read here, and this runs unpaginated, so neither
        // health badges nor record counts may trigger their per-zone lookups
        $zones = $domainRepository->getZones('all', 0, 'all', 0, Constants::DEFAULT_MAX_ROWS, 'name', 'ASC', false, null, null, false, false);
        foreach ($zones as $zone) {
            if (str_contains($zone['name'], $domain_searched)) {
                return true;
            }
        }
        return false;
    }

    public function getDistinctOperations(): array
    {
        return [
            'add_record',
            'add_zone',
            'api_add_record',
            'api_add_zone',
            'api_delete_record',
            'api_delete_zone',
            'api_edit_record',
            'delete_record',
            'delete_zone',
            'dnssec_add_key',
            'dnssec_delete_key',
            'dnssec_sign_zone',
            'dnssec_toggle_key',
            'dnssec_unsign_zone',
            'edit_record',
            'edit_zone_comment',
            'edit_zone_metadata',
            'unlink_zone_template',
            'zone_catalog_assign',
            'zone_catalog_clear',
            'zone_group_add',
            'zone_group_remove',
            'zone_import',
            'zone_owner_add',
            'zone_owner_remove',
        ];
    }

    public function getDistinctUsers(): array
    {
        $stmt = $this->db->query("SELECT DISTINCT username FROM users ORDER BY username");
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Distinct usernames that appear inside log_zones events for the given zone IDs.
     * Empty zone list short-circuits to [] to avoid IN ().
     *
     * @param int[] $zoneIds Domain IDs to scope the search to
     * @return string[]
     */
    public function getDistinctUsersForZones(array $zoneIds): array
    {
        if (empty($zoneIds)) {
            return [];
        }

        // Cast integer literals: one placeholder per id fails past the driver's bind limit
        $idList = implode(', ', array_unique(array_map('intval', $zoneIds)));

        $dbType = $this->config->get('database', 'type', 'mysql');
        // The user: field stores colon and space encoded (LegacyLogger::userField); the % they add must not act as a wildcard
        $escapedName = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(u.username, ':', '%3A'), ' ', '%20'), '!', '!!'), '%', '!%'), '_', '!_')";
        $userPattern = DbCompat::concat($dbType, ["'user:'", $escapedName, "' %'"]);
        $userPatternInner = DbCompat::concat($dbType, ["'% user:'", $escapedName, "' %'"]);

        $sql = "SELECT DISTINCT u.username FROM users u
                WHERE EXISTS (
                    SELECT 1 FROM log_zones lz
                    WHERE lz.zone_id IN (" . $idList . ")
                      AND (lz.event LIKE " . $userPattern . " ESCAPE '!' OR lz.event LIKE " . $userPatternInner . " ESCAPE '!')
                )
                ORDER BY u.username";

        $stmt = $this->db->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * @param int[]|null $zoneIds Optional whitelist of log_zones.zone_id values.
     *   null = no filter (admin); [] = no zones (returns 0); non-empty = restrict to listed IDs.
     */
    public function countFilteredLogs(array $filters, ?array $zoneIds = null): int
    {
        if ($zoneIds !== null && empty($zoneIds)) {
            return 0;
        }

        $query = "SELECT COUNT(*) AS number_of_logs FROM log_zones";
        $conditions = [];
        $params = [];

        $this->buildFilterConditions($filters, $query, $conditions, $params, $zoneIds);

        if (!empty($conditions)) {
            $query .= " WHERE " . implode(" AND ", $conditions);
        }

        $stmt = $this->db->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value[0], $value[1]);
        }
        $stmt->execute();
        return (int) $stmt->fetch()['number_of_logs'];
    }

    /**
     * @param int[]|null $zoneIds Optional whitelist of log_zones.zone_id values.
     *   null = no filter (admin); [] = no zones (returns []); non-empty = restrict to listed IDs.
     */
    public function getFilteredLogs(array $filters, int $limit, int $offset, ?array $zoneIds = null): array
    {
        if ($zoneIds !== null && empty($zoneIds)) {
            return [];
        }

        $query = "SELECT log_zones.id, log_zones.event, log_zones.created_at FROM log_zones";
        $conditions = [];
        $params = [];

        $this->buildFilterConditions($filters, $query, $conditions, $params, $zoneIds);

        if (!empty($conditions)) {
            $query .= " WHERE " . implode(" AND ", $conditions);
        }

        $query .= " ORDER BY log_zones.created_at DESC LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value[0], $value[1]);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $records = $stmt->fetchAll();
        return $this->processFetchedLogs($records);
    }

    private function buildFilterConditions(array $filters, string &$query, array &$conditions, array &$params, ?array $zoneIds = null): void
    {
        if (!empty($filters['name'])) {
            if ($this->isApiBackend()) {
                $query = str_replace('FROM log_zones', 'FROM log_zones INNER JOIN zones ON ' . CanonicalZoneSql::canonicalIdColumn('zones') . ' = log_zones.zone_id', $query);
                $conditions[] = "zones.zone_name " . DbCompat::caseInsensitiveLike((string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)) . " :search_by ESCAPE '!'";
            } else {
                $pdns_db_name = $this->config->get('database', 'pdns_db_name');
                $domains_table = $pdns_db_name ? "$pdns_db_name.domains" : "domains";
                $query = str_replace('FROM log_zones', "FROM log_zones INNER JOIN $domains_table ON $domains_table.id = log_zones.zone_id", $query);
                $conditions[] = "$domains_table.name " . DbCompat::caseInsensitiveLike((string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)) . " :search_by ESCAPE '!'";
            }
            $params[':search_by'] = ["%" . DbCompat::escapeLike($filters['name']) . "%", PDO::PARAM_STR];
        }

        if (!empty($filters['operation'])) {
            [$condition, $binds] = DbCompat::wholeFieldLike('log_zones.event', 'operation', "operation:" . DbCompat::escapeLike($filters['operation']));
            $conditions[] = $condition;
            foreach ($binds as $key => $value) {
                $params[$key] = [$value, PDO::PARAM_STR];
            }
        }

        if (!empty($filters['user'])) {
            [$condition, $binds] = DbCompat::wholeFieldLike('log_zones.event', 'user_filter', "user:" . DbCompat::escapeLike(LegacyLogger::userField($filters['user'])));
            $conditions[] = $condition;
            foreach ($binds as $key => $value) {
                $params[$key] = [$value, PDO::PARAM_STR];
            }
        }

        if (!empty($filters['date_from'])) {
            $conditions[] = "log_zones.created_at >= :date_from";
            $params[':date_from'] = [$filters['date_from'] . " 00:00:00", PDO::PARAM_STR];
        }

        if (!empty($filters['date_to'])) {
            $conditions[] = "log_zones.created_at <= :date_to";
            $params[':date_to'] = [$filters['date_to'] . " 23:59:59", PDO::PARAM_STR];
        }

        if ($zoneIds !== null && !empty($zoneIds)) {
            $conditions[] = 'log_zones.zone_id IN (' . implode(', ', array_unique(array_map('intval', $zoneIds))) . ')';
        }
    }

    private function processDetails($event): string
    {
        // Escape the stored event before adding line-break markup, so record
        // values logged verbatim cannot be rendered as markup in the details view.
        $escaped = htmlspecialchars($event, ENT_QUOTES, 'UTF-8');
        return strtr($escaped, [" " => "<br>", ":" => ": "]);
    }

    private function processFetchedLogs(array $records): array
    {
        foreach ($records as $key => $record) {
            $records[$key]['details'] = $this->processDetails($record['event']);
        }

        return $records;
    }
}
