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

use Poweradmin\Infrastructure\Utility\ResultPaginator;
use Poweradmin\Domain\Model\Constants;
use Poweradmin\Domain\Model\RecordRow;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;

/**
 * Record reads for the API backend mode, served from PowerDNS RRsets.
 */
final class ApiRecordRepository implements RecordRepositoryInterface
{
    private DnsBackendProviderInterface $backendProvider;

    public function __construct(DnsBackendProviderInterface $backendProvider)
    {
        $this->backendProvider = $backendProvider;
    }

    public function getZoneIdFromRecordId(int|string $rid): int
    {
        return $this->backendProvider->getZoneIdFromRecordId($rid);
    }

    public function countZoneRecords(int $zone_id): ?int
    {
        return $this->backendProvider->countZoneRecords($zone_id);
    }

    public function getRecordDetailsFromRecordId(int|string $rid): array
    {
        $record = $this->backendProvider->getRecordById($rid);
        if ($record === null) {
            return [];
        }
        return [
            'rid' => $record['id'],
            'zid' => $record['domain_id'],
            'name' => $record['name'],
            'type' => $record['type'],
            'content' => $record['content'],
            'ttl' => $record['ttl'],
            'prio' => $record['prio'],
            'disabled' => $record['disabled'] ?? 0,
        ];
    }

    public function getRecordFromId(int|string $id): ?array
    {
        $record = $this->backendProvider->getRecordById($id);
        if ($record === null) {
            return null;
        }
        $record['ordername'] = $record['ordername'] ?? '';
        $record['auth'] = $record['auth'] ?? 1;
        return $record;
    }

    public function getRecordsFromDomainId(int $id, int $rowstart = 0, int $rowamount = Constants::DEFAULT_MAX_ROWS, string $sortby = 'name', string $sortDirection = 'ASC', bool $fetchComments = false): array
    {
        $zoneName = $this->backendProvider->getZoneNameById($id);
        if ($zoneName === null) {
            return [];
        }

        $records = $this->backendProvider->getZoneRecords($id, $zoneName);

        // Sort, pinning SOA/NS/apex records to the top (issue #1250)
        $records = ResultPaginator::sortRecords($records, $sortby, $sortDirection, $zoneName);

        // Paginate
        if ($rowamount < Constants::DEFAULT_MAX_ROWS) {
            $records = ResultPaginator::paginate($records, $rowstart, $rowamount);
        }

        // The API always carries RRset comments; drop them unless asked, so the
        // two backends agree about what an unfetched comment looks like
        if (!$fetchComments) {
            $records = array_map(static function (array $record): array {
                unset($record['api_comment'], $record['api_comment_account'], $record['api_comment_modified_at']);
                return $record;
            }, $records);
        }

        return array_map(RecordRow::fromRow(...), $records);
    }

    public function recidToDomid(int|string $id): int
    {
        return $this->backendProvider->getZoneIdFromRecordId($id);
    }

    public function hasNonDelegationRecords(string $name): bool
    {
        foreach ($this->backendProvider->findRecordsByName($name) as $r) {
            if (!in_array($r['type'], RecordType::DELEGATION_POINT_TYPES, true)) {
                return true;
            }
        }
        return false;
    }

    public function hasSimilarRecords(int $domain_id, string $name, string $type, int|string $record_id): bool
    {
        foreach ($this->backendProvider->getRecordsByName($domain_id, $name, $type) as $r) {
            if (strcasecmp($r['name'], $name) === 0 && ($r['id'] ?? 0) != $record_id) {
                return true;
            }
        }
        return false;
    }

    public function recordExists(int $domain_id, string $name, string $type, string $content, ?int $prio = null): bool
    {
        return $this->backendProvider->recordExists($domain_id, $name, $type, $content, $prio);
    }

    public function hasPtrRecord(int $domain_id, string $name): bool
    {
        foreach ($this->backendProvider->getRecordsByName($domain_id, $name, 'PTR') as $r) {
            if (strcasecmp($r['name'], $name) === 0) {
                return true;
            }
        }
        return false;
    }

    public function getSerialByZid(int $zid): string
    {
        $soa = $this->backendProvider->getSOARecord($zid);
        $fields = explode(' ', $soa);
        return $fields[2] ?? '';
    }

    public function getSerialsByZoneIds(array $zoneIds): array
    {
        if (empty($zoneIds)) {
            return [];
        }

        $serials = [];
        foreach ($zoneIds as $zid) {
            $soa = $this->backendProvider->getSOARecord($zid);
            $fields = explode(' ', $soa);
            $serials[$zid] = $fields[2] ?? '';
        }
        return $serials;
    }

    public function getRecordsByDomainId(int $domainId, ?string $recordType = null, bool $withComments = false): array
    {
        $records = $this->backendProvider->getRecordsByZoneId($domainId, $recordType);
        if (!$withComments) {
            return $records;
        }

        // The zone payload already carries each RRset's comments, so no second fetch
        return array_map(static function (array $record): array {
            $record['comment'] = ($record['api_comment'] ?? '') !== '' ? $record['api_comment'] : null;
            return $record;
        }, $records);
    }

    public function getRecordsPageByDomainId(int $domainId, ?string $recordType, bool $withComments, int $limit, int $offset): array
    {
        // PowerDNS returns the whole zone either way, so the page is cut here (#1812)
        return array_slice($this->listedRecords($domainId, $recordType, $withComments), $offset, $limit);
    }

    public function countRecordsByDomainId(int $domainId, ?string $recordType = null): int
    {
        return count($this->listedRecords($domainId, $recordType, false));
    }

    public function getRRSetPageRecords(int $domainId, ?string $recordType, int $limit, int $offset): array
    {
        $records = $this->listedRecords($domainId, $recordType, false);
        $keys = array_flip(array_slice(self::rrsetKeys($records), $offset, $limit));

        return array_values(array_filter(
            $records,
            static fn(array $record): bool => isset($keys[$record['name'] . '|' . $record['type']])
        ));
    }

    public function getRecordsByDomainIdContaining(int $domainId, ?string $recordType, bool $withComments, array $contains): array
    {
        // PowerDNS returns the whole zone either way; the caller's filter narrows it (#1812)
        return $this->getRecordsByDomainId($domainId, $recordType, $withComments);
    }

    public function getRRSetRecordsContaining(int $domainId, ?string $recordType, array $contains): array
    {
        return $this->getRecordsByDomainId($domainId, $recordType);
    }

    public function countRRSetsByDomainId(int $domainId, ?string $recordType = null): int
    {
        return count(self::rrsetKeys($this->listedRecords($domainId, $recordType, false)));
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return list<string> name|type of each RRset, in the order it first appears
     */
    private static function rrsetKeys(array $records): array
    {
        $keys = [];
        foreach ($records as $record) {
            $keys[$record['name'] . '|' . $record['type']] = true;
        }

        return array_keys($keys);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listedRecords(int $domainId, ?string $recordType, bool $withComments): array
    {
        return array_values(array_filter(
            $this->getRecordsByDomainId($domainId, $recordType, $withComments),
            static fn(array $record): bool => !empty($record['type']) && !empty($record['name'])
        ));
    }

    public function getCommentForRecord(int|string $recordId, int $domainId, string $name, string $type): ?string
    {
        foreach ($this->backendProvider->getRecordsByName($domainId, $name, $type) as $record) {
            if (($record['api_comment'] ?? '') !== '') {
                return (string)$record['api_comment'];
            }
        }

        return null;
    }

    public function getRecordsByName(int $domainId, string $name, ?string $type = null): array
    {
        return $this->backendProvider->getRecordsByName($domainId, $name, $type);
    }

    public function readRecordsByName(int $domainId, string $name, ?string $type = null): ?array
    {
        return $this->backendProvider->readRecordsByName($domainId, $name, $type);
    }

    public function getRecordsAtOrUnder(int $domainId, string $name): array
    {
        $name = rtrim($name, '.');
        // The API has no subtree filter, so the whole zone is fetched and narrowed here
        $records = array_filter(
            $this->backendProvider->getRecordsByZoneId($domainId),
            fn(array $r): bool => empty($r['disabled']) && DnsHelper::isWithinZone(rtrim((string)$r['name'], '.'), $name)
        );
        usort($records, fn(array $a, array $b): int => [strtolower($a['name']), $a['type']] <=> [strtolower($b['name']), $b['type']]);

        return array_map(fn(array $r): array => ['name' => $r['name'], 'type' => $r['type'], 'content' => $r['content']], $records);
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
        $records = $this->fetchAndFilterRecords($zone_id, $search_term, $type_filter, $content_filter);

        // Sort, pinning SOA/NS/apex records to the top to match the unfiltered listing (issue #1250)
        $zoneName = $this->backendProvider->getZoneNameById($zone_id) ?? '';
        $records = ResultPaginator::sortRecords($records, $sort_by, $sort_direction, $zoneName);

        // Paginate
        $records = ResultPaginator::paginate($records, $row_start, $row_amount);

        // RecordRow reads either comment naming, so the rows only need the
        // API keys dropped when the caller did not ask for comments
        if (!$include_comments) {
            $records = array_map(static function (array $record): array {
                unset($record['api_comment'], $record['api_comment_account'], $record['api_comment_modified_at']);
                return $record;
            }, $records);
        }

        return array_map(RecordRow::fromRow(...), $records);
    }

    public function getFilteredRecordCount(
        int $zone_id,
        bool $include_comments,
        string $search_term = '',
        string $type_filter = '',
        string $content_filter = ''
    ): int {
        $records = $this->fetchAndFilterRecords($zone_id, $search_term, $type_filter, $content_filter);
        return count($records);
    }

    public function getNewRecordId(int $domainId, string $name, string $type, string $content): int|string|null
    {
        // The write dotted an SVCB, HTTPS, LP or MINFO target, and PowerDNS reads it back that way
        $content = ApiDnsBackendProvider::withServiceTargetDot($type, $content);
        $records = $this->backendProvider->getRecordsByName($domainId, $name, $type);
        foreach ($records as $r) {
            if (strtolower($r['name']) === strtolower($name) && $r['type'] === $type && $r['content'] === $content) {
                return $r['id'] ?? null;
            }
        }
        return null;
    }

    public function getRecordById(int|string $recordId): ?array
    {
        $record = $this->backendProvider->getRecordById($recordId);
        if ($record === null) {
            return null;
        }
        $record['ordername'] = $record['ordername'] ?? '';
        $record['auth'] = $record['auth'] ?? 1;
        return $record;
    }

    public function getRRSetRecords(int $domainId, string $name, string $type): array
    {
        $result = $this->backendProvider->getRecordsByName($domainId, $name, $type);
        usort($result, fn($a, $b) => strcmp($a['content'] ?? '', $b['content'] ?? ''));
        return $result;
    }

    private function fetchAndFilterRecords(
        int $zone_id,
        string $search_term,
        string $type_filter,
        string $content_filter
    ): array {
        $records = $this->backendProvider->getRecordsByZoneId($zone_id, $type_filter ?: null);

        // Filter ENT records (empty type)
        $records = array_filter($records, fn($r) => !empty($r['type']));
        $records = array_values($records);

        // Apply search term filter
        if (!empty($search_term)) {
            $records = ResultPaginator::filterByPattern($records, $search_term, ['name', 'content']);
        }

        // Apply content filter
        if (!empty($content_filter)) {
            $records = ResultPaginator::filterByPattern($records, $content_filter, ['content']);
        }

        return $records;
    }
}
