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

use Poweradmin\Domain\Utility\DnsIdnService;
use Poweradmin\Domain\Database\DbCompat;
use Poweradmin\Infrastructure\Utility\SortHelper;
use Poweradmin\Infrastructure\Utility\ResultPaginator;
use Poweradmin\Domain\Database\TableNameService;
use Poweradmin\Domain\Database\PdnsTable;
use Poweradmin\Domain\Port\RecordSearchInterface;

// TODO: search_group_records relies on MySQL sql_mode hacks plus per-backend
// MIN() workarounds; rewrite with proper cross-database GROUP BY.
/**
 * Runs the record search page query with grouping, comments, sorting and pagination.
 */
final class RecordSearch extends BaseSearch implements RecordSearchInterface
{
    /**
     * Search for records based on specified parameters.
     *
     * @param array $parameters An array of search parameters.
     * @param string $permission_view The permission view for the search.
     * @param int|null $userId The user an 'own' view is limited to.
     * @param string $sort_records_by The column to sort the records by.
     * @param string $record_sort_direction
     * @param bool $iface_search_group_records Whether to group records or not.
     * @param int $iface_rowamount The number of rows to display per page.
     * @param bool $iface_record_comments Whether to display record comments or not.
     * @param int $page The current page number (default is 1).
     * @return array An array of found records; `disabled` is a bool.
     */
    public function searchRecords(
        array $parameters,
        string $permission_view,
        ?int $userId,
        string $sort_records_by,
        string $record_sort_direction,
        bool $iface_search_group_records,
        int $iface_rowamount,
        bool $iface_record_comments,
        int $page = 1
    ): array {
        $foundRecords = array();

        list($reverse_search_string, $parameters, $search_string) = $this->buildSearchString($parameters);

        $originalSqlMode = $this->handleSqlMode();

        if ($parameters['records']) {
            $foundRecords = $this->fetchRecords(
                $parameters,
                $search_string,
                $parameters['reverse'],
                $reverse_search_string,
                $permission_view,
                $userId,
                $iface_search_group_records,
                $sort_records_by,
                $record_sort_direction,
                $iface_rowamount,
                $iface_record_comments,
                $page
            );
        }

        $this->restoreSqlMode($originalSqlMode);

        return $foundRecords;
    }

    /**
     * Fetch records based on the given search criteria.
     *
     * @param array $parameters Search parameters
     * @param mixed $search_string Search string for matching records
     * @param bool $reverse Whether to perform a reverse search
     * @param mixed $reverse_search_string Reverse search string for matching records
     * @param string $permission_view Permission view for the search
     * @param int|null $userId The user an 'own' view is limited to
     * @param bool $iface_search_group_records Whether to search group records
     * @param string $sort_records_by Column to sort records by
     * @param string $record_sort_direction Sort direction
     * @param int $iface_rowamount Rows per page
     * @param bool $iface_record_comments Whether to display record comments
     * @param int $page Current page number
     * @return array Found records
     */
    public function fetchRecords(
        array $parameters,
        mixed $search_string,
        bool $reverse,
        mixed $reverse_search_string,
        string $permission_view,
        ?int $userId,
        bool $iface_search_group_records,
        string $sort_records_by,
        string $record_sort_direction,
        int $iface_rowamount,
        bool $iface_record_comments,
        int $page
    ): array {
        $offset = ResultPaginator::offset($page, $iface_rowamount);

        $tableNameService = new TableNameService($this->config);
        $records_table = $tableNameService->getTable(PdnsTable::RECORDS);
        $comments_table = $tableNameService->getTable(PdnsTable::COMMENTS);

        $db_type = $this->config->get('database', 'type');
        // Grouped results expose ttl/prio as aggregates, so sort by the result column
        // name there; qualify it otherwise to keep the column unambiguous (#1224).
        $sortColumn = $iface_search_group_records ? $sort_records_by : "$records_table.$sort_records_by";
        $sort_records_by = $sort_records_by === 'name' ? SortHelper::getNaturalSortOrder($records_table, $db_type, $record_sort_direction) : "$sortColumn $record_sort_direction";

        // Prepare query parameters
        $params = [];

        // Build query with new type and content filters
        $typeFilter = '';
        if (!empty($parameters['type_filter'])) {
            $typeFilter = " AND $records_table.type = :type_filter";
            $params[':type_filter'] = $parameters['type_filter'];
        }

        $contentFilter = '';
        if (!empty($parameters['content_filter'])) {
            // Add wildcards automatically if they're not already present
            $content = $parameters['content_filter'];
            if (strpos($content, '%') === false) {
                $content = '%' . $content . '%';
            }
            $like = $this->likeOperator();
            $contentFilter = " AND $records_table.content $like :content_filter";
            $params[':content_filter'] = $content;
        }

        // Per-record comments via linking table, with fallback to RRset-based comments for legacy data
        // Uses COALESCE with two subqueries; their ORDER BY must not reference
        // the outer table.
        $links_table = 'record_comment_links';
        $castId = DbCompat::castToString($db_type, "$records_table.id");
        $commentExpr = '';
        if ($iface_record_comments) {
            $commentExpr = "COALESCE(
                (
                    SELECT c.comment
                    FROM $links_table rcl
                    JOIN $comments_table c ON c.id = rcl.comment_id
                    WHERE rcl.record_id = $castId
                    LIMIT 1
                ),
                (
                    SELECT c.comment
                    FROM $comments_table c
                    WHERE c.domain_id = $records_table.domain_id
                      AND c.name = $records_table.name
                      AND c.type = $records_table.type
                      AND NOT EXISTS (
                          SELECT 1 FROM $links_table rcl2
                          WHERE rcl2.comment_id = c.id
                      )
                    ORDER BY c.id
                    LIMIT 1
                )
            )";
        }

        // Use aggregate functions when grouping to ensure SQL standard compliance (PostgreSQL)
        if ($iface_search_group_records) {
            $selectColumns = "
                MIN($records_table.id) as id,
                MIN($records_table.domain_id) as domain_id,
                $records_table.name,
                $records_table.type,
                $records_table.content,
                MIN($records_table.ttl) as ttl,
                MIN($records_table.prio) as prio,
                $records_table.disabled,
                MIN(z.id) as zone_id,
                MIN(z.owner) as owner,
                MIN(u.id) as user_id,
                MIN(u.fullname) as fullname" .
                ($commentExpr ? ", MIN($commentExpr) AS comment" : "");
        } else {
            $selectColumns = "
                $records_table.id,
                $records_table.domain_id,
                $records_table.name,
                $records_table.type,
                $records_table.content,
                $records_table.ttl,
                $records_table.prio,
                $records_table.disabled,
                z.id as zone_id,
                z.owner,
                u.id as user_id,
                u.fullname" .
                ($commentExpr ? ", $commentExpr AS comment" : "");
        }

        $groupByClause = $iface_search_group_records
            ? " GROUP BY $records_table.name, $records_table.type, $records_table.content, $records_table.disabled "
            : '';

        $recordsQuery = "
        SELECT $selectColumns
        FROM
            $records_table
        LEFT JOIN zones z on $records_table.domain_id = z.domain_id
        LEFT JOIN users u on z.owner = u.id
        WHERE
            " . $this->buildWhereConditionsFetch($records_table, $search_string, $reverse, $reverse_search_string, $iface_record_comments, $parameters, $permission_view, $userId, $params) .
            $typeFilter .
            $contentFilter .
            $groupByClause .
            ' ORDER BY ' . $sort_records_by .
            ' LIMIT ' . $iface_rowamount . ' OFFSET ' . $offset;

        $stmt = $this->db->prepare($recordsQuery);
        $stmt->execute($params);
        $recordsResponse = $stmt;

        $foundRecords = array();
        while ($record = $recordsResponse->fetch()) {
            $found_record = $record;
            $found_record['punycode_name'] = DnsIdnService::isIdn($found_record['name']) ? $found_record['name'] : '';
            $found_record['name'] = DnsIdnService::toUtf8($found_record['name']);
            $found_record['disabled'] = (bool)DbCompat::boolFromDb($found_record['disabled']);
            $foundRecords[] = $found_record;
        }

        return $foundRecords;
    }

    /**
     * Get the total number of records based on the specified parameters.
     *
     * @param array $parameters An array of search parameters.
     * @param string $permission_view The permission view for the search.
     * @param int|null $userId The user an 'own' view is limited to.
     * @param bool $iface_search_group_records Whether to search group records or not.
     * @return int The total number of found records.
     */
    public function getTotalRecords(array $parameters, string $permission_view, ?int $userId, bool $iface_search_group_records): int
    {
        list($reverse_search_string, $parameters, $search_string) = $this->buildSearchString($parameters);

        $originalSqlMode = $this->handleSqlMode();
        $foundRecords = $this->getFoundRecords($parameters, $search_string, $parameters['reverse'], $reverse_search_string, $permission_view, $userId, $iface_search_group_records);
        $this->restoreSqlMode($originalSqlMode);

        return $foundRecords;
    }

    public function commentMatchesTruncated(): bool
    {
        return false;
    }

    /**
     * Get the total number of found records based on the given search criteria.
     *
     * @param array $parameters An array of search parameters.
     * @param mixed $search_string The search string to use for matching records.
     * @param bool $reverse Whether to perform a reverse search or not.
     * @param mixed $reverse_search_string The reverse search string to use for matching records.
     * @param string $permission_view The permission view for the search.
     * @param int|null $userId The user an 'own' view is limited to.
     * @param bool $iface_search_group_records Whether to search group records or not.
     * @return int The total number of found records.
     */
    public function getFoundRecords(array $parameters, mixed $search_string, bool $reverse, mixed $reverse_search_string, string $permission_view, ?int $userId, bool $iface_search_group_records): int
    {
        $tableNameService = new TableNameService($this->config);
        $records_table = $tableNameService->getTable(PdnsTable::RECORDS);
        $groupByClause = $iface_search_group_records
            ? "GROUP BY $records_table.name, $records_table.type, $records_table.content, $records_table.disabled"
            : '';

        // Prepare query parameters
        $params = [];

        // Add type and content filters
        $typeFilter = '';
        if (!empty($parameters['type_filter'])) {
            $typeFilter = " AND $records_table.type = :type_filter";
            $params[':type_filter'] = $parameters['type_filter'];
        }

        $contentFilter = '';
        if (!empty($parameters['content_filter'])) {
            // Add wildcards automatically if they're not already present
            $content = $parameters['content_filter'];
            if (strpos($content, '%') === false) {
                $content = '%' . $content . '%';
            }
            $like = $this->likeOperator();
            $contentFilter = " AND $records_table.content $like :content_filter";
            $params[':content_filter'] = $content;
        }

        // Use MIN() aggregate in subquery for SQL standard compliance (PostgreSQL)
        $innerSelect = $iface_search_group_records
            ? "MIN($records_table.id)"
            : "$records_table.id";

        // Build a query that correctly applies permission filters for accurate counting
        $recordsQuery = "
        SELECT
            COUNT(*)
        FROM (
            SELECT
                $innerSelect
            FROM
                $records_table
            LEFT JOIN zones z on $records_table.domain_id = z.domain_id
            LEFT JOIN users u on z.owner = u.id
            WHERE
                " . $this->buildWhereConditionsCount($records_table, $search_string, $reverse, $reverse_search_string, $parameters, $permission_view, $userId, $params) .
            $typeFilter .
            $contentFilter .
            " $groupByClause
        ) as grouped_records";

        $stmt = $this->db->prepare($recordsQuery);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /**
     * OR-ed comment condition for the record search. A record matches its linked
     * comment, or, when it has none, the one unlinked RRset comment the result
     * list displays (lowest id), so a match never hides behind another comment.
     */
    private function commentSearchCondition(string $records_table): string
    {
        $tableNameService = new TableNameService($this->config);
        $comments_table = $tableNameService->getTable(PdnsTable::COMMENTS);
        $links_table = 'record_comment_links';
        $castId = DbCompat::castToString($this->db_type, "$records_table.id");
        $like = $this->likeOperator();

        return " OR EXISTS (
                SELECT 1 FROM $comments_table c
                WHERE c.comment $like :search_string_comment
                AND (EXISTS (
                        SELECT 1 FROM $links_table rcl
                        WHERE rcl.comment_id = c.id AND rcl.record_id = $castId
                    )
                    OR (c.id = (
                            SELECT c2.id FROM $comments_table c2
                            WHERE c2.domain_id = $records_table.domain_id AND c2.name = $records_table.name AND c2.type = $records_table.type
                            AND NOT EXISTS (
                                SELECT 1 FROM $links_table rcl2
                                WHERE rcl2.comment_id = c2.id
                            )
                            ORDER BY c2.id
                            LIMIT 1
                        )
                        AND NOT EXISTS (
                            SELECT 1 FROM $links_table rcl3
                            WHERE rcl3.record_id = $castId
                        )))
            )";
    }

    /**
     * Build WHERE conditions for fetch records query
     */
    private function buildWhereConditionsFetch(string $records_table, mixed $search_string, bool $reverse, mixed $reverse_search_string, bool $iface_record_comments, array $parameters, string $permission_view, ?int $userId, array &$params): string
    {
        // Add main search parameters. Content holds free text, so it takes the raw
        // query; only the name column stores punycode.
        $params[':search_string1'] = $search_string;
        $params[':search_string2'] = $this->buildRawSearchString($parameters);

        // Build WHERE conditions
        $like = $this->likeOperator();
        $whereConditions = "($records_table.name $like :search_string1 OR $records_table.content $like :search_string2";
        $whereConditions .= $this->idnNameCondition($records_table, "$records_table.name", (string)($parameters['query'] ?? ''), 'idnrec', $params);

        if ($reverse) {
            $whereConditions .= " OR $records_table.name $like :reverse_search_string1 OR $records_table.content $like :reverse_search_string2";
            $params[':reverse_search_string1'] = $reverse_search_string;
            $params[':reverse_search_string2'] = $reverse_search_string;
        }

        if ($iface_record_comments && $parameters['comments']) {
            $whereConditions .= $this->commentSearchCondition($records_table);
            $params[':search_string_comment'] = $this->buildRawSearchString($parameters);
        }

        $whereConditions .= ')';

        if ($permission_view == 'own') {
            // Check both direct ownership and group ownership
            $whereConditions .= ' AND (z.owner = :user_id OR EXISTS (
                SELECT 1 FROM zones_groups zg
                INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                WHERE zg.domain_id = ' . $records_table . '.domain_id AND ugm.user_id = :user_id_group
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
     * Build WHERE conditions for count records query
     */
    private function buildWhereConditionsCount(string $records_table, mixed $search_string, bool $reverse, mixed $reverse_search_string, array $parameters, string $permission_view, ?int $userId, array &$params): string
    {
        // Add main search parameters. Content holds free text, so it takes the raw
        // query; only the name column stores punycode.
        $params[':search_string1'] = $search_string;
        $params[':search_string2'] = $this->buildRawSearchString($parameters);

        // Build WHERE conditions
        $like = $this->likeOperator();
        $whereConditions = "($records_table.name $like :search_string1 OR $records_table.content $like :search_string2";
        $whereConditions .= $this->idnNameCondition($records_table, "$records_table.name", (string)($parameters['query'] ?? ''), 'idnrec', $params);

        if ($reverse) {
            $whereConditions .= " OR $records_table.name $like :reverse_search_string1 OR $records_table.content $like :reverse_search_string2";
            $params[':reverse_search_string1'] = $reverse_search_string;
            $params[':reverse_search_string2'] = $reverse_search_string;
        }

        if ($this->config->get('interface', 'show_record_comments', false) && $parameters['comments']) {
            $whereConditions .= $this->commentSearchCondition($records_table);
            $params[':search_string_comment'] = $this->buildRawSearchString($parameters);
        }

        $whereConditions .= ')';

        if ($permission_view == 'own') {
            // Check both direct ownership and group ownership
            $whereConditions .= ' AND (z.owner = :user_id_count OR EXISTS (
                SELECT 1 FROM zones_groups zg
                INNER JOIN user_group_members ugm ON zg.group_id = ugm.group_id
                INNER JOIN user_groups ugo ON ugo.id = zg.group_id
                WHERE zg.domain_id = ' . $records_table . '.domain_id AND ugm.user_id = :user_id_count_group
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
