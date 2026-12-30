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
use Poweradmin\Domain\Model\Constants;
use Poweradmin\Domain\Model\RecordRow;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Database\DbCompat;
use Poweradmin\Domain\Database\PdnsTable;
use Poweradmin\Domain\Database\TableNameService;
use Poweradmin\Infrastructure\Utility\SortHelper;

/**
 * Record reads on the records table.
 */
final class SqlRecordRepository implements RecordRepositoryInterface
{
    private PDO $db;
    private TableNameService $tableNameService;
    private string $dbType;

    public function __construct(PDO $db, ConfigurationInterface $config)
    {
        $this->db = $db;
        $this->tableNameService = new TableNameService($config);
        $this->dbType = (string)$config->get('database', 'type', 'mysql');
    }

    public function getZoneIdFromRecordId(int|string $rid): int
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $stmt = $this->db->prepare("SELECT domain_id FROM $records_table WHERE id = :id");
        $stmt->execute([':id' => $rid]);
        return (int)($stmt->fetchColumn() ?: 0);
    }

    public function countZoneRecords(int $zone_id): int
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $stmt = $this->db->prepare("SELECT COUNT(id) FROM $records_table WHERE domain_id = :zone_id AND type IS NOT NULL AND type != ''");
        $stmt->execute([':zone_id' => $zone_id]);
        return (int)($stmt->fetchColumn() ?: 0);
    }

    public function getRecordDetailsFromRecordId(int|string $rid): array
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $stmt = $this->db->prepare("SELECT id AS rid, domain_id AS zid, name, type, content, ttl, prio, disabled FROM $records_table WHERE id = :id");
        $stmt->execute([':id' => $rid]);
        $row = $stmt->fetch();
        return $row ? self::decodeFlags($row) : [];
    }

    public function getRecordFromId(int|string $id): ?array
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $stmt = $this->db->prepare("SELECT * FROM $records_table WHERE id = :id AND type IS NOT NULL AND type != ''");
        $stmt->execute([':id' => $id]);
        $result = $stmt->fetch();
        if ($result) {
            if ($result["content"] == "") {
                return null;
            }

            return array(
                "id" => $result["id"],
                "domain_id" => $result["domain_id"],
                "name" => $result["name"],
                "type" => $result["type"],
                "content" => $result["content"],
                "ttl" => $result["ttl"],
                "prio" => $result["prio"],
                "disabled" => (bool)DbCompat::boolFromDb($result["disabled"]),
                "ordername" => $result["ordername"],
                "auth" => (bool)DbCompat::boolFromDb($result["auth"]),
            );
        } else {
            return null;
        }
    }

    public function getRecordsFromDomainId(int $id, int $rowstart = 0, int $rowamount = Constants::DEFAULT_MAX_ROWS, string $sortby = 'name', string $sortDirection = 'ASC', bool $fetchComments = false): array
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $comments_table = $this->tableNameService->getTable(PdnsTable::COMMENTS);
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        if ($sortby == 'name') {
            $sortby = "$records_table.name";
        }
        $sql_sortby = $sortby == "$records_table.name" ? $this->nameSortOrder($id, $records_table, $this->dbType, $sortDirection) : $sortby . " " . $sortDirection;
        // Pin SOA, NS, and apex records to the top regardless of column or direction so
        // zone-level metadata stays grouped above the body the user is sorting through.
        $sql_sortby = "$records_table.type = 'SOA' DESC, $records_table.type = 'NS' DESC, " .
                     "$records_table.name = (SELECT name FROM $domains_table WHERE id = :domain_id_apex) DESC, " .
                     $sql_sortby;

        $query = "SELECT $records_table.*,
            " . ($fetchComments
                ? "rc.comment AS comment, rc.account AS comment_account, rc.modified_at AS comment_modified_at"
                : "NULL AS comment, NULL AS comment_account, NULL AS comment_modified_at") . "
            FROM $records_table
            " . ($fetchComments ? $this->buildCommentJoin($this->dbType, $records_table, $comments_table) : "") . "
            WHERE $records_table.domain_id = :domain_id
            AND $records_table.type IS NOT NULL AND $records_table.type != ''
            ORDER BY " . $sql_sortby;

        if ($rowamount < Constants::DEFAULT_MAX_ROWS) {
            $query .= " LIMIT " . $rowamount;
            if ($rowstart > 0) {
                $query .= " OFFSET " . $rowstart;
            }
        }

        $stmt = $this->db->prepare($query);
        $params = [':domain_id' => $id, ':domain_id_apex' => $id];
        $stmt->execute($params);

        return array_map(
            static fn(array $row): RecordRow => RecordRow::fromRow(self::decodeFlags($row)),
            $stmt->fetchAll() ?: []
        );
    }

    /**
     * Name order for a zone's record list: IP order in an in-addr.arpa zone, natural order elsewhere.
     */
    private function nameSortOrder(int $zoneId, string $recordsTable, string $dbType, string $direction): string
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $stmt = $this->db->prepare("SELECT name FROM $domainsTable WHERE id = :id");
        $stmt->bindValue(':id', $zoneId, PDO::PARAM_INT);
        $stmt->execute();
        $zoneName = (string)$stmt->fetchColumn();

        return SortHelper::isIpv4ReverseZone($zoneName)
            ? SortHelper::getReverseRecordNameSortOrder($recordsTable, $dbType, $direction, $zoneName)
            : SortHelper::getNaturalSortOrder($recordsTable, $dbType, $direction);
    }

    /**
     * The disabled and auth columns come back as 0/1 on MySQL and SQLite but
     * 't'/'f' on PostgreSQL; callers get PHP bools either way.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decodeFlags(array $row): array
    {
        foreach (['disabled', 'auth'] as $flag) {
            if (array_key_exists($flag, $row)) {
                $row[$flag] = (bool)DbCompat::boolFromDb($row[$flag]);
            }
        }

        return $row;
    }

    /**
     * Join the single comment for each record so text, author, and timestamp
     * come from the same row: a linked comment wins, otherwise an unlinked
     * RRset-level comment matching domain/name/type.
     */
    private function buildCommentJoin(string $db_type, string $records_table, string $comments_table): string
    {
        $links_table = 'record_comment_links';
        $castId = DbCompat::castToString($db_type, "$records_table.id");

        return "LEFT JOIN $comments_table rc ON rc.id = COALESCE(
                (
                    SELECT lc.id
                    FROM $links_table rcl
                    JOIN $comments_table lc ON lc.id = rcl.comment_id
                    WHERE rcl.record_id = $castId
                    LIMIT 1
                ),
                (
                    SELECT c.id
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

    public function recidToDomid(int|string $id): int
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $stmt = $this->db->prepare("SELECT domain_id FROM $records_table WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $r = $stmt->fetch();
        return $r["domain_id"] ?? 0;
    }

    public function hasNonDelegationRecords(string $name): bool
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $types = RecordType::DELEGATION_POINT_TYPES;
        $placeholders = implode(', ', array_fill(0, count($types), '?'));

        $stmt = $this->db->prepare(
            "SELECT COUNT(id) FROM $records_table
             WHERE name = ?
             AND type NOT IN ($placeholders)"
        );
        $stmt->execute([$name, ...$types]);
        $count = $stmt->fetchColumn();
        return $count > 0;
    }

    public function hasSimilarRecords(int $domain_id, string $name, string $type, int|string $record_id): bool
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $query = "SELECT COUNT(*) FROM $records_table
              WHERE domain_id = :domain_id AND name = :name AND type = :type AND id != :record_id";
        $stmt = $this->db->prepare($query);
        $stmt->execute([
            ':domain_id' => $domain_id,
            ':name' => $name,
            ':type' => $type,
            ':record_id' => $record_id
        ]);
        return (bool)$stmt->fetchColumn();
    }

    public function recordExists(int $domain_id, string $name, string $type, string $content, ?int $prio = null): bool
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $byPrio = $prio !== null && RecordType::hasPriority(strtoupper($type));

        // An older KX, AFSDB or NID row holds the same record as a bare value with its number in prio
        $legacy = RecordType::legacyPreferenceRow($type, $content);
        $contentMatch = $legacy === null ? "content = :content" : "(content = :content OR (content = :legacy_content AND COALESCE(prio, 0) IN (:legacy_prio, :legacy_prio_alt)))";

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM $records_table
                  WHERE domain_id = :domain_id
                  AND name = :name
                  AND type = :type
                  AND $contentMatch" . ($byPrio ? " AND COALESCE(prio, 0) = :prio" : ""));
        $stmt->bindValue(':domain_id', $domain_id, PDO::PARAM_INT);
        $stmt->bindValue(':name', strtolower($name), PDO::PARAM_STR);
        $stmt->bindValue(':type', $type, PDO::PARAM_STR);
        $stmt->bindValue(':content', $content, PDO::PARAM_STR);
        if ($byPrio) {
            $stmt->bindValue(':prio', $prio, PDO::PARAM_INT);
        }
        if ($legacy !== null) {
            $stmt->bindValue(':legacy_content', $legacy[0], PDO::PARAM_STR);
            $stmt->bindValue(':legacy_prio', $legacy[1][0], PDO::PARAM_INT);
            $stmt->bindValue(':legacy_prio_alt', $legacy[1][1] ?? $legacy[1][0], PDO::PARAM_INT);
        }
        $stmt->execute();
        return (int)$stmt->fetchColumn() > 0;
    }

    public function hasPtrRecord(int $domain_id, string $name): bool
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM $records_table
                  WHERE domain_id = :domain_id
                  AND name = :name
                  AND type = 'PTR'");
        $stmt->execute([
            ':domain_id' => $domain_id,
            ':name' => $name
        ]);
        return (int)$stmt->fetchColumn() > 0;
    }

    public function getSerialByZid(int $zid): string
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $stmt = $this->db->prepare("SELECT content FROM $records_table WHERE type = :type AND domain_id = :domain_id");
        $stmt->execute([
            ':type' => 'SOA',
            ':domain_id' => $zid
        ]);
        $rr_soa = $stmt->fetchColumn();
        $rr_soa_fields = explode(" ", $rr_soa);
        return $rr_soa_fields[2] ?? '';
    }

    public function getSerialsByZoneIds(array $zoneIds): array
    {
        if (empty($zoneIds)) {
            return [];
        }

        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $placeholders = implode(',', array_fill(0, count($zoneIds), '?'));

        $stmt = $this->db->prepare("SELECT domain_id, content FROM $records_table WHERE type = 'SOA' AND domain_id IN ($placeholders)");

        $paramIndex = 1;
        foreach ($zoneIds as $zoneId) {
            $stmt->bindValue($paramIndex, $zoneId, PDO::PARAM_INT);
            $paramIndex++;
        }
        $stmt->execute();

        $serials = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rr_soa_fields = explode(" ", $row['content']);
            $serials[$row['domain_id']] = $rr_soa_fields[2] ?? '';
        }

        return $serials;
    }

    public function getRecordsByDomainId(int $domainId, ?string $recordType = null, bool $withComments = false): array
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $comments_table = $this->tableNameService->getTable(PdnsTable::COMMENTS);

        $columns = "$records_table.id, $records_table.domain_id, $records_table.name, $records_table.type, $records_table.content, "
            . "$records_table.ttl, $records_table.prio, $records_table.disabled, $records_table.ordername, $records_table.auth";
        if ($withComments) {
            $columns .= ", rc.comment AS comment";
        }

        $query = "SELECT $columns
                  FROM $records_table
                  " . ($withComments ? $this->buildCommentJoin($this->dbType, $records_table, $comments_table) : "") . "
                  WHERE $records_table.domain_id = :domain_id
                  AND $records_table.type IS NOT NULL AND $records_table.type != ''";

        $params = [':domain_id' => $domainId];

        if ($recordType !== null) {
            $query .= " AND $records_table.type = :type";
            $params[':type'] = $recordType;
        }

        $query .= " ORDER BY $records_table.type, $records_table.name, $records_table.id";

        $stmt = $this->db->prepare($query);
        $stmt->execute($params);

        $records = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $records[] = self::decodeFlags($row);
        }

        return $records;
    }

    public function getRecordsPageByDomainId(int $domainId, ?string $recordType, bool $withComments, int $limit, int $offset): array
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $comments_table = $this->tableNameService->getTable(PdnsTable::COMMENTS);
        [$where, $params] = $this->listedRecordsCondition($records_table, $domainId, $recordType);

        $columns = "$records_table.id, $records_table.domain_id, $records_table.name, $records_table.type, $records_table.content, "
            . "$records_table.ttl, $records_table.prio, $records_table.disabled, $records_table.ordername, $records_table.auth";
        if ($withComments) {
            $columns .= ", rc.comment AS comment";
        }

        // The page is picked first, so the per-row comment lookups run for this page only
        $query = "SELECT $columns
                  FROM (
                      SELECT $records_table.id FROM $records_table
                      WHERE $where
                      ORDER BY $records_table.type, $records_table.name, $records_table.id
                      LIMIT :limit OFFSET :offset
                  ) page
                  JOIN $records_table ON $records_table.id = page.id
                  " . ($withComments ? $this->buildCommentJoin($this->dbType, $records_table, $comments_table) : "") . "
                  ORDER BY $records_table.type, $records_table.name, $records_table.id";

        $stmt = $this->db->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $records = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $records[] = self::decodeFlags($row);
        }

        return $records;
    }

    public function countRecordsByDomainId(int $domainId, ?string $recordType = null): int
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        [$where, $params] = $this->listedRecordsCondition($records_table, $domainId, $recordType);

        $stmt = $this->db->prepare("SELECT COUNT($records_table.id) FROM $records_table WHERE $where");
        $stmt->execute($params);

        return (int)($stmt->fetchColumn() ?: 0);
    }

    public function getRRSetPageRecords(int $domainId, ?string $recordType, int $limit, int $offset): array
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        [$where, $params] = $this->listedRecordsCondition($records_table, $domainId, $recordType);

        $query = "SELECT $records_table.id, $records_table.domain_id, $records_table.name, $records_table.type, $records_table.content,
                         $records_table.ttl, $records_table.prio, $records_table.disabled, $records_table.ordername, $records_table.auth
                  FROM (
                      SELECT DISTINCT $records_table.type, $records_table.name FROM $records_table
                      WHERE $where
                      ORDER BY $records_table.type, $records_table.name
                      LIMIT :limit OFFSET :offset
                  ) rrset
                  JOIN $records_table ON $records_table.domain_id = :member_domain_id
                      AND $records_table.type = rrset.type AND $records_table.name = rrset.name
                  ORDER BY $records_table.type, $records_table.name, $records_table.id";

        $stmt = $this->db->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':member_domain_id', $domainId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $records = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $records[] = self::decodeFlags($row);
        }

        return $records;
    }

    public function countRRSetsByDomainId(int $domainId, ?string $recordType = null): int
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        [$where, $params] = $this->listedRecordsCondition($records_table, $domainId, $recordType);

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM (SELECT DISTINCT $records_table.type, $records_table.name FROM $records_table WHERE $where) rrsets");
        $stmt->execute($params);

        return (int)($stmt->fetchColumn() ?: 0);
    }

    public function getRecordsByDomainIdContaining(int $domainId, ?string $recordType, bool $withComments, array $contains): array
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $comments_table = $this->tableNameService->getTable(PdnsTable::COMMENTS);
        [$where, $params] = $this->listedRecordsCondition($records_table, $domainId, $recordType);
        [$filter, $filterParams] = $this->containsCondition($records_table, $contains);

        $columns = "$records_table.id, $records_table.domain_id, $records_table.name, $records_table.type, $records_table.content, "
            . "$records_table.ttl, $records_table.prio, $records_table.disabled, $records_table.ordername, $records_table.auth";
        if ($withComments) {
            $columns .= ", rc.comment AS comment";
        }

        $query = "SELECT $columns
                  FROM $records_table
                  " . ($withComments ? $this->buildCommentJoin($this->dbType, $records_table, $comments_table) : "") . "
                  WHERE $where $filter
                  ORDER BY $records_table.type, $records_table.name, $records_table.id";

        return $this->fetchDecoded($query, $params + $filterParams);
    }

    public function getRRSetRecordsContaining(int $domainId, ?string $recordType, array $contains): array
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        [$where, $params] = $this->listedRecordsCondition($records_table, $domainId, $recordType);
        [$filter, $filterParams] = $this->containsCondition('m', $contains);

        // An RRset matches when any member does, and then every member is listed
        $members = $filter === '' ? '' : "AND EXISTS (
                      SELECT 1 FROM $records_table m
                      WHERE m.domain_id = $records_table.domain_id AND m.name = $records_table.name
                        AND m.type = $records_table.type $filter
                  )";
        $query = "SELECT $records_table.id, $records_table.domain_id, $records_table.name, $records_table.type, $records_table.content,
                         $records_table.ttl, $records_table.prio, $records_table.disabled, $records_table.ordername, $records_table.auth
                  FROM $records_table
                  WHERE $where $members
                  ORDER BY $records_table.type, $records_table.name, $records_table.id";

        return $this->fetchDecoded($query, $params + $filterParams);
    }

    /**
     * A case-insensitive substring pre-filter that keeps every row the API's PHP filter
     * (mb_stripos) keeps. For printable-ASCII values both fold A-Z alike; a value with any
     * other byte is kept unconditionally and left to the PHP filter, since mb_stripos folds
     * some non-ASCII letters to ASCII ones that SQL LOWER does not. A needle SQL cannot
     * match the same way (LIKE wildcards, non-ASCII) adds no condition.
     *
     * @param array<string, string> $contains Query parameter => needle: name, content, q
     * @return array{string, array<string, string>} An "AND ..." clause or '', and its parameters
     */
    private function containsCondition(string $table, array $contains): array
    {
        $clauses = [];
        $params = [];
        foreach (['name' => ["$table.name"], 'content' => ["$table.content"], 'q' => ["$table.name", "$table.content"]] as $key => $columns) {
            $needle = trim((string)($contains[$key] ?? ''));
            if ($needle === '' || strpbrk($needle, '%_\\') !== false || preg_match('/[^\x20-\x7e]/', $needle) === 1) {
                continue;
            }
            // One placeholder per column: native prepares refuse a reused name
            $likes = [];
            foreach ($columns as $i => $column) {
                $params[":contains_{$key}_$i"] = '%' . strtolower($needle) . '%';
                $likes[] = "(" . $this->foldAscii($column) . " LIKE :contains_{$key}_$i OR " . $this->hasNonPrintableAscii($column) . ")";
            }
            $clauses[] = '(' . implode(' OR ', $likes) . ')';
        }

        return [$clauses === [] ? '' : 'AND ' . implode(' AND ', $clauses), $params];
    }

    /**
     * Lower-case A-Z only. PostgreSQL's lower() follows the cluster locale (tr_TR turns I
     * into a dotless i), so it maps the letters explicitly.
     */
    private function foldAscii(string $column): string
    {
        return $this->dbType === 'pgsql'
            ? "translate($column, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')"
            : "LOWER($column)";
    }

    /**
     * Whether the column holds a byte outside printable ASCII (space to tilde). SQLite has
     * no built-in REGEXP, so it uses GLOB.
     */
    private function hasNonPrintableAscii(string $column): string
    {
        return match ($this->dbType) {
            'pgsql' => "$column ~ '[^ -~]'",
            'sqlite', 'sqlite3' => "$column GLOB '*[^ -~]*'",
            default => "$column REGEXP '[^ -~]'",
        };
    }

    /**
     * @param array<string, int|string> $params
     * @return list<array<string, mixed>>
     */
    private function fetchDecoded(string $query, array $params): array
    {
        $stmt = $this->db->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        $records = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $records[] = self::decodeFlags($row);
        }

        return $records;
    }

    /**
     * The records an API list shows: no empty non-terminals, which have no type or no name.
     *
     * @return array{string, array<string, int|string>}
     */
    private function listedRecordsCondition(string $records_table, int $domainId, ?string $recordType): array
    {
        $where = "$records_table.domain_id = :domain_id
                  AND $records_table.type IS NOT NULL AND $records_table.type != ''
                  AND $records_table.name IS NOT NULL AND $records_table.name != ''";
        $params = [':domain_id' => $domainId];
        if ($recordType !== null) {
            $where .= " AND $records_table.type = :type";
            $params[':type'] = $recordType;
        }

        return [$where, $params];
    }

    public function getCommentForRecord(int|string $recordId, int $domainId, string $name, string $type): ?string
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $comments_table = $this->tableNameService->getTable(PdnsTable::COMMENTS);

        $stmt = $this->db->prepare(
            "SELECT rc.comment AS comment
             FROM $records_table
             " . $this->buildCommentJoin($this->dbType, $records_table, $comments_table) . "
             WHERE $records_table.id = :id"
        );
        $stmt->execute([':id' => $recordId]);
        $comment = $stmt->fetchColumn();

        return ($comment === false || $comment === null || $comment === '') ? null : (string)$comment;
    }

    public function readRecordsByName(int $domainId, string $name, ?string $type = null): array
    {
        return $this->getRecordsByName($domainId, $name, $type);
    }

    public function getRecordsByName(int $domainId, string $name, ?string $type = null): array
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        // Names are stored lowercase (PowerDNS only serves lowercase names), so lowering
        // the input keeps the match case-insensitive and lets the name index serve it
        $query = "SELECT id, domain_id, name, type, content, ttl, prio, disabled, ordername, auth
                  FROM $records_table
                  WHERE domain_id = :domain_id
                  AND name = :name
                  AND type IS NOT NULL AND type != ''";

        $params = [':domain_id' => $domainId, ':name' => strtolower(rtrim($name, '.'))];

        if ($type !== null) {
            $query .= " AND type = :type";
            $params[':type'] = $type;
        }

        $query .= " ORDER BY type, content";

        $stmt = $this->db->prepare($query);
        $stmt->execute($params);

        return array_map(self::decodeFlags(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function getRecordsAtOrUnder(int $domainId, string $name): array
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $name = strtolower(rtrim($name, '.'));

        // Escape LIKE wildcards with '=' (not backslash, which MySQL mangles in
        // string literals) so an underscore label such as _dmarc matches literally.
        $pattern = '%.' . str_replace(['=', '%', '_'], ['==', '=%', '=_'], $name);

        $stmt = $this->db->prepare(
            "SELECT name, type, content FROM $records_table
             WHERE domain_id = :domain_id
             AND (LOWER(name) = :name OR LOWER(name) LIKE :pattern ESCAPE '=')
             AND type IS NOT NULL AND type != ''
             AND disabled = " . DbCompat::boolFalse($this->dbType) . "
             ORDER BY LOWER(name), type"
        );
        $stmt->bindValue(':domain_id', $domainId, PDO::PARAM_INT);
        $stmt->bindValue(':name', $name);
        $stmt->bindValue(':pattern', $pattern);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getFilteredRecords(
        int $zone_id,
        int $row_start,
        int $row_amount,
        string $sort_by,
        string $sort_direction,
        bool $include_comments,
        string $search_term = '',
        string $type_filter = '',
        string $content_filter = ''
    ): array {
        // Validate sort parameters
        $allowedSortColumns = ['id', 'name', 'type', 'content', 'ttl', 'prio', 'disabled'];
        $sort_by = $this->tableNameService->validateOrderBy($sort_by, $allowedSortColumns);
        $sort_direction = $this->tableNameService->validateDirection($sort_direction);

        // Validate limit/offset parameters
        $row_amount = $this->tableNameService->validateLimit($row_amount);
        $row_start = $this->tableNameService->validateOffset($row_start);

        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $comments_table = $this->tableNameService->getTable(PdnsTable::COMMENTS);
        $domains_table = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $driver = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sort_by_qualified = $sort_by === 'name'
            ? $this->nameSortOrder($zone_id, $records_table, $driver, $sort_direction)
            : $records_table . '.' . $sort_by . ' ' . $sort_direction;
        // Pin SOA, NS, and apex records to the top regardless of column or direction,
        // matching the unfiltered listing so filtering does not scatter zone metadata.
        $sort_by_qualified = "$records_table.type = 'SOA' DESC, $records_table.type = 'NS' DESC, " .
                     "$records_table.name = (SELECT name FROM $domains_table WHERE id = :domain_id_apex) DESC, " .
                     $sort_by_qualified;

        $params = [':zone_id' => $zone_id, ':domain_id_apex' => $zone_id];

        $like = DbCompat::caseInsensitiveLike($this->dbType);
        $search_condition = '';
        if (!empty($search_term)) {
            if (strpos($search_term, '%') === false) {
                $search_term = '%' . $search_term . '%';
            }
            $search_condition = " AND ($records_table.name $like :search_term1 OR $records_table.content $like :search_term2)";
            $params[':search_term1'] = $search_term;
            $params[':search_term2'] = $search_term;
        }

        $type_condition = '';
        if (!empty($type_filter)) {
            $type_condition = " AND $records_table.type = :type_filter";
            $params[':type_filter'] = $type_filter;
        }

        $content_condition = '';
        if (!empty($content_filter)) {
            if (strpos($content_filter, '%') === false) {
                $content_filter = '%' . $content_filter . '%';
            }
            $content_condition = " AND $records_table.content $like :content_filter";
            $params[':content_filter'] = $content_filter;
        }

        $query = "SELECT $records_table.id, $records_table.domain_id, $records_table.name, $records_table.type,
                 $records_table.content, $records_table.ttl, $records_table.prio, $records_table.disabled, $records_table.auth";

        if ($include_comments) {
            $query .= ", rc.comment AS comment, rc.account AS comment_account, rc.modified_at AS comment_modified_at";
        }

        $query .= " FROM $records_table";

        if ($include_comments) {
            $query .= " " . $this->buildCommentJoin($driver, $records_table, $comments_table);
        }

        $query .= " WHERE $records_table.domain_id = :zone_id AND $records_table.type IS NOT NULL AND $records_table.type != ''" .
                 $search_condition . $type_condition . $content_condition;

        $query .= " ORDER BY $sort_by_qualified";

        if ($driver === 'sqlite') {
            $query .= " LIMIT $row_amount OFFSET $row_start";
        } else {
            $query .= " LIMIT :row_amount OFFSET :row_start";
        }

        $stmt = $this->db->prepare($query);

        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        if ($driver !== 'sqlite') {
            $stmt->bindValue(':row_amount', $row_amount, PDO::PARAM_INT);
            $stmt->bindValue(':row_start', $row_start, PDO::PARAM_INT);
        }

        $stmt->execute();
        $records = [];

        while ($record = $stmt->fetch()) {
            $records[] = RecordRow::fromRow(self::decodeFlags($record));
        }

        return $records;
    }

    public function getFilteredRecordCount(
        int $zone_id,
        bool $include_comments,
        string $search_term = '',
        string $type_filter = '',
        string $content_filter = ''
    ): int {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $params = [':zone_id' => $zone_id];

        $like = DbCompat::caseInsensitiveLike($this->dbType);
        $search_condition = '';
        if (!empty($search_term)) {
            if (strpos($search_term, '%') === false) {
                $search_term = '%' . $search_term . '%';
            }
            $search_condition = " AND ($records_table.name $like :search_term1 OR $records_table.content $like :search_term2)";
            $params[':search_term1'] = $search_term;
            $params[':search_term2'] = $search_term;
        }

        $type_condition = '';
        if (!empty($type_filter)) {
            $type_condition = " AND $records_table.type = :type_filter";
            $params[':type_filter'] = $type_filter;
        }

        $content_condition = '';
        if (!empty($content_filter)) {
            if (strpos($content_filter, '%') === false) {
                $content_filter = '%' . $content_filter . '%';
            }
            $content_condition = " AND $records_table.content $like :content_filter";
            $params[':content_filter'] = $content_filter;
        }

        $query = "SELECT COUNT(*) FROM $records_table WHERE domain_id = :zone_id AND type IS NOT NULL AND type != ''";

        $query .= $search_condition . $type_condition . $content_condition;

        $stmt = $this->db->prepare($query);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    public function getNewRecordId(int $domainId, string $name, string $type, string $content): ?int
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $query = "SELECT id FROM $records_table
                 WHERE domain_id = :domain_id
                 AND name = :name
                 AND type = :type
                 AND content = :content
                 ORDER BY id DESC LIMIT 1";

        $stmt = $this->db->prepare($query);
        $stmt->execute([
            ':domain_id' => $domainId,
            ':name' => strtolower($name),
            ':type' => $type,
            ':content' => $content
        ]);

        $result = $stmt->fetchColumn();
        return $result ? (int)$result : null;
    }

    public function getRecordById(int|string $recordId): ?array
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $query = "SELECT id, domain_id, name, type, content, ttl, prio, disabled, ordername, auth
                  FROM $records_table
                  WHERE id = :id";

        $stmt = $this->db->prepare($query);
        $stmt->execute([':id' => $recordId]);

        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ? self::decodeFlags($result) : null;
    }

    public function getRRSetRecords(int $domainId, string $name, string $type): array
    {
        $records_table = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $name = strtolower($name);

        $query = "SELECT id, domain_id, name, type, content, ttl, prio, disabled, ordername, auth
                  FROM $records_table
                  WHERE domain_id = :domain_id
                    AND name = :name
                    AND type = :type
                  ORDER BY content";

        $stmt = $this->db->prepare($query);
        $stmt->execute([
            ':domain_id' => $domainId,
            ':name' => $name,
            ':type' => $type
        ]);

        return array_map(self::decodeFlags(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}
