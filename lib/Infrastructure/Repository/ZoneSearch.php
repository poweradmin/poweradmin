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

namespace Poweradmin\Infrastructure\Repository;

use PDO;
use Poweradmin\Domain\Utility\DnsIdnService;
use Poweradmin\Infrastructure\Utility\SortHelper;
use Poweradmin\Infrastructure\Utility\ResultPaginator;
use Poweradmin\Domain\Database\TableNameService;
use Poweradmin\Domain\Database\PdnsTable;
use Poweradmin\Domain\Port\ZoneSearchInterface;

/**
 * Runs the zone search page query, counting and fetching the domains that match the search string.
 */
final class ZoneSearch extends BaseSearch implements ZoneSearchInterface
{
    /**
     * Search for zones based on specified parameters.
     *
     * @param array $parameters An array of search parameters.
     * @param string $permission_view The permission view for the search (e.g. 'all' or 'own' zones).
     * @param int|null $userId The user an 'own' view is limited to.
     * @param string $sort_zones_by The column to sort the zone results by.
     * @param string $zone_sort_direction
     * @param int $iface_rowamount The number of rows to display per page.
     * @param bool $iface_zone_comments The number of zone comments to display.
     * @param int $page The current page number.
     * @return array An array of found zones.
     */
    public function searchZones(array $parameters, string $permission_view, ?int $userId, string $sort_zones_by, string $zone_sort_direction, int $iface_rowamount, bool $iface_zone_comments, int $page): array
    {
        $foundZones = array();

        list($reverse_search_string, $parameters, $search_string) = $this->buildSearchString($parameters);

        if ($parameters['zones']) {
            $foundZones = $this->fetchZones($parameters, $search_string, $parameters['reverse'], $reverse_search_string, $permission_view, $userId, $sort_zones_by, $zone_sort_direction, $iface_rowamount, $iface_zone_comments, $page);
        }

        return $foundZones;
    }

    /**
     * Prepares the list of found zones by aggregating owner details and converting domain names to UTF-8.
     *
     * @param array $zones An array of zone data retrieved from the database.
     * @return array An array of prepared zone data with aggregated owner details and domain names converted to UTF-8.
     */
    public function prepareFoundZones(array $zones): array
    {
        $foundZones = [];

        if ($zones) {
            foreach ($zones as $zone_id => $zone_array) {
                $zone_owner_fullnames = [];
                $zone_owner_usernames = [];
                $zone_owner_ids = [];
                foreach ($zone_array as $zone_entry) {
                    $zone_owner_ids[] = $zone_entry['owner'];
                    $zone_owner_fullnames[] = $zone_entry['fullname'];
                    $zone_owner_usernames[] = $zone_entry['username'];
                }
                $zones[$zone_id][0]['owner'] = implode(', ', $zone_owner_ids);
                $zones[$zone_id][0]['owner_fullnames'] = $zone_owner_fullnames;
                $zones[$zone_id][0]['owner_usernames'] = $zone_owner_usernames;
                // Keep old fullname field for backwards compatibility (simple display)
                $zone_owner_displays = [];
                foreach ($zone_array as $zone_entry) {
                    if ($zone_entry['fullname'] != "") {
                        $zone_owner_displays[] = $zone_entry['fullname'] . ' (' . $zone_entry['username'] . ')';
                    } else {
                        $zone_owner_displays[] = $zone_entry['username'];
                    }
                }
                $zones[$zone_id][0]['fullname'] = implode(', ', $zone_owner_displays);
                $found_zone = $zones[$zone_id][0];
                $storedName = (string)($found_zone['name'] ?? '');
                $found_zone['punycode_name'] = DnsIdnService::isIdn($storedName) ? $storedName : '';
                $found_zone['name'] = DnsIdnService::toUtf8($storedName);
                $foundZones[] = $found_zone;
            }
        }
        return $foundZones;
    }

    /**
     * Fetch zones based on specified search criteria and pagination.
     *
     * @param array $parameters Search parameters
     * @param mixed $search_string Search string for matching zones
     * @param bool $reverse Whether to perform a reverse search
     * @param mixed $reverse_search_string Reverse search string for matching zones
     * @param string $permission_view Permission view for the search
     * @param int|null $userId The user an 'own' view is limited to
     * @param string $sort_zones_by Column to sort zones by
     * @param string $zone_sort_direction Sort direction
     * @param int $iface_rowamount Rows per page
     * @param bool $iface_zone_comments Whether to display zone comments
     * @param int $page Current page number
     * @return array Found zones
     */
    public function fetchZones(
        array $parameters,
        mixed $search_string,
        bool $reverse,
        mixed $reverse_search_string,
        string $permission_view,
        ?int $userId,
        string $sort_zones_by,
        string $zone_sort_direction,
        int $iface_rowamount,
        bool $iface_zone_comments,
        int $page
    ): array {
        $offset = ResultPaginator::offset($page, $iface_rowamount);

        $tableNameService = new TableNameService($this->config);
        $domains_table = $tableNameService->getTable(PdnsTable::DOMAINS);
        $records_table = $tableNameService->getTable(PdnsTable::RECORDS);

        $db_type = $this->config->get('database', 'type');
        $sort_zones_by = $sort_zones_by === 'name' ? SortHelper::getNaturalSortOrder($domains_table, $db_type, $zone_sort_direction) : "$sort_zones_by $zone_sort_direction";

        $comment_field = $iface_zone_comments ? ', z.comment' : '';

        // Prepare query parameters
        $params = [];

        // Build WHERE conditions
        $whereConditions = $this->buildWhereConditionsFetch($domains_table, $search_string, $reverse, $reverse_search_string, $iface_zone_comments, $parameters, $permission_view, $userId, $params);

        $joins = "
            LEFT JOIN zones z ON $domains_table.id = z.domain_id
            LEFT JOIN users u ON z.owner = u.id";

        // Counting every zone's records is only needed to sort by that count; otherwise
        // only the zones on the page are counted, below
        $sortsOnCount = $sort_zones_by === 'count_records ' . $zone_sort_direction;
        $countJoin = $sortsOnCount
            ? " LEFT JOIN (SELECT COUNT(domain_id) AS count_records, domain_id FROM $records_table WHERE type IS NOT NULL GROUP BY domain_id) record_count ON record_count.domain_id = $domains_table.id"
            : '';

        // Page over zones, not joined rows: a zone with several owners is one row per owner,
        // so LIMIT on the joined rows gave short pages and split zones across pages
        $pageSort = $sort_zones_by === 'fullname ' . $zone_sort_direction ? "MIN(u.fullname) $zone_sort_direction" : $sort_zones_by;
        $pageQuery = "SELECT $domains_table.id FROM $domains_table $joins$countJoin
            WHERE $whereConditions
            GROUP BY $domains_table.id, $domains_table.name, $domains_table.type" . ($sortsOnCount ? ', record_count.count_records' : '') . "
            ORDER BY $pageSort, $domains_table.id
            LIMIT $iface_rowamount OFFSET $offset";
        $stmt = $this->db->prepare($pageQuery);
        $stmt->execute($params);
        $pageIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if ($pageIds === []) {
            return [];
        }

        $idPlaceholders = [];
        foreach ($pageIds as $i => $id) {
            $idPlaceholders[] = ":page_id_$i";
            $params[":page_id_$i"] = $id;
        }

        // The same conditions again, so each zone keeps exactly the owner rows the search allows
        $zonesQuery = "
            SELECT
                $domains_table.id,
                $domains_table.name,
                $domains_table.type,
                z.id as zone_id,
                z.domain_id,
                z.owner,
                u.id as user_id,
                u.fullname,
                u.username,
                NULLIF((SELECT COUNT(r.domain_id) FROM $records_table r WHERE r.domain_id = $domains_table.id AND r.type IS NOT NULL), 0) AS count_records
                $comment_field
            FROM $domains_table $joins
            WHERE ($whereConditions) AND $domains_table.id IN (" . implode(', ', $idPlaceholders) . ")
            ORDER BY $sort_zones_by, z.owner";

        $stmt = $this->db->prepare($zonesQuery);
        $stmt->execute($params);

        $zones = array_fill_keys($pageIds, []);
        while ($zone = $stmt->fetch()) {
            $zones[(int)$zone['id']][] = $zone;
        }
        $zones = array_filter($zones);

        return $this->prepareFoundZones($zones);
    }

    /**
     * Get the total number of zones based on the specified search criteria.
     *
     * @param array $parameters Array of parameters to configure the search.
     * @param string $permission_view The permission view for the search (e.g. 'all' or 'own' zones).
     * @param int|null $userId The user an 'own' view is limited to.
     * @return int The total number of zones found.
     */
    public function getTotalZones(array $parameters, string $permission_view, ?int $userId): int
    {
        list($reverse_search_string, $parameters, $search_string) = $this->buildSearchString($parameters);

        return $this->getFoundZones($parameters, $search_string, $parameters['reverse'], $reverse_search_string, $permission_view, $userId);
    }

    /**
     * Get the number of found zones based on the search criteria.
     *
     * @param array $parameters An array of search parameters.
     * @param mixed $search_string The search string to be used in the query.
     * @param bool $reverse Whether to perform a reverse search or not.
     * @param mixed $reverse_search_string The reversed search string to be used in the query.
     * @param string $permission_view The permission view for the search (e.g. 'all' or 'own' zones).
     * @param int|null $userId The user an 'own' view is limited to.
     * @return int The number of zones found.
     */
    public function getFoundZones(array $parameters, mixed $search_string, bool $reverse, mixed $reverse_search_string, string $permission_view, ?int $userId): int
    {
        $tableNameService = new TableNameService($this->config);
        $domains_table = $tableNameService->getTable(PdnsTable::DOMAINS);

        // Prepare query parameters
        $params = [];

        // Build WHERE conditions
        $whereConditions = $this->buildWhereConditionsCount($domains_table, $search_string, $reverse, $reverse_search_string, $parameters, $permission_view, $userId, $params);

        // Build a query that correctly applies permission filters for accurate counting
        $zonesQuery = "
        SELECT
            COUNT(DISTINCT $domains_table.id)
        FROM
            $domains_table
        LEFT JOIN zones z on $domains_table.id = z.domain_id
        LEFT JOIN users u on z.owner = u.id
        WHERE
            " . $whereConditions;

        $stmt = $this->db->prepare($zonesQuery);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Build WHERE conditions for fetch zones query
     */
    private function buildWhereConditionsFetch(string $domains_table, mixed $search_string, bool $reverse, mixed $reverse_search_string, bool $iface_zone_comments, array $parameters, string $permission_view, ?int $userId, array &$params): string
    {
        // Add main search parameters
        $params[':search_string1'] = $search_string;

        // Build WHERE conditions
        $like = $this->likeOperator();
        $whereConditions = "(($domains_table.name $like :search_string1";
        $whereConditions .= $this->idnNameCondition($domains_table, "$domains_table.name", (string)($parameters['query'] ?? ''), 'idnzone', $params);

        if ($reverse) {
            $whereConditions .= " OR $domains_table.name $like :reverse_search_string";
            $params[':reverse_search_string'] = $reverse_search_string;
        }

        $whereConditions .= ')';

        if ($iface_zone_comments && $parameters['comments']) {
            $whereConditions .= " OR z.comment $like :search_string_comment";
            $params[':search_string_comment'] = $this->buildRawSearchString($parameters);
        }

        $whereConditions .= ')';

        if ($permission_view == 'own') {
            // Check both direct ownership and group ownership
            $whereConditions .= ' AND (z.owner = :user_id OR EXISTS (
                SELECT 1 FROM zones_groups zg
                INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                WHERE zg.domain_id = ' . $domains_table . '.id AND ugm.user_id = :user_id_group
            ))';
            $params[':user_id'] = $userId;
            $params[':user_id_group'] = $userId;
        } elseif ($permission_view != 'all') {
            // Only 'all' and 'own' grant visibility; any other level matches
            // nothing rather than falling through unfiltered.
            $whereConditions .= ' AND 1=0';
        }

        return $whereConditions;
    }

    /**
     * Build WHERE conditions for count zones query
     */
    private function buildWhereConditionsCount(string $domains_table, mixed $search_string, bool $reverse, mixed $reverse_search_string, array $parameters, string $permission_view, ?int $userId, array &$params): string
    {
        // Add main search parameters
        $params[':search_string1'] = $search_string;

        // Build WHERE conditions
        $like = $this->likeOperator();
        $whereConditions = "(($domains_table.name $like :search_string1";
        $whereConditions .= $this->idnNameCondition($domains_table, "$domains_table.name", (string)($parameters['query'] ?? ''), 'idnzone', $params);

        if ($reverse) {
            $whereConditions .= " OR $domains_table.name $like :reverse_search_string";
            $params[':reverse_search_string'] = $reverse_search_string;
        }

        $whereConditions .= ')';

        // Same gate as the row query, or the total counts comment matches the rows hide
        if ($this->config->get('interface', 'show_zone_comments', true) && $parameters['comments']) {
            $whereConditions .= " OR z.comment $like :search_string_comment";
            $params[':search_string_comment'] = $this->buildRawSearchString($parameters);
        }

        $whereConditions .= ')';

        if ($permission_view == 'own') {
            // Check both direct ownership and group ownership
            $whereConditions .= ' AND (z.owner = :user_id_count OR EXISTS (
                SELECT 1 FROM zones_groups zg
                INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                WHERE zg.domain_id = ' . $domains_table . '.id AND ugm.user_id = :user_id_count_group
            ))';
            $params[':user_id_count'] = $userId;
            $params[':user_id_count_group'] = $userId;
        } elseif ($permission_view != 'all') {
            // Only 'all' and 'own' grant visibility; any other level matches
            // nothing rather than falling through unfiltered.
            $whereConditions .= ' AND 1=0';
        }

        return $whereConditions;
    }
}
