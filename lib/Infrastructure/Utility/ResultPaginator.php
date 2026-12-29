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

namespace Poweradmin\Infrastructure\Utility;

use Poweradmin\Domain\Model\ZoneStartingLetter;
use Poweradmin\Domain\Utility\DnsHelper;

/**
 * In-memory sorting, filtering, and pagination for datasets.
 *
 * Used when the DNS backend (API) returns all results at once and
 * pagination/sorting must be handled in PHP rather than SQL.
 */
final class ResultPaginator
{
    private const MAX_OFFSET = 2147483647;

    /**
     * Sort an array of associative arrays by a given key.
     *
     * @param array $data Dataset to sort
     * @param string $sortBy Key to sort by
     * @param string $direction 'ASC' or 'DESC'
     * @return array Sorted dataset
     */
    public static function sort(array $data, string $sortBy, string $direction = 'ASC'): array
    {
        if (empty($data) || $sortBy === '') {
            return $data;
        }

        $dir = strtoupper($direction) === 'DESC' ? -1 : 1;

        usort($data, function ($a, $b) use ($sortBy, $dir) {
            $va = $a[$sortBy] ?? '';
            $vb = $b[$sortBy] ?? '';

            if (is_numeric($va) && is_numeric($vb)) {
                return ($va - $vb) * $dir;
            }

            return strnatcasecmp((string)$va, (string)$vb) * $dir;
        });

        return $data;
    }

    /**
     * Sort records while keeping zone-level metadata grouped at the top.
     *
     * SOA, NS, and apex records are pinned above the rest regardless of the
     * sort column or direction, so the zone header stays together while the
     * user sorts through the body. Mirrors the SQL backend ordering for #1250.
     *
     * @param array $data Records to sort
     * @param string $sortBy Key to sort by
     * @param string $direction 'ASC' or 'DESC'
     * @param string $apexName Zone apex name used to detect apex records
     * @return array Sorted dataset
     */
    public static function sortRecords(array $data, string $sortBy, string $direction = 'ASC', string $apexName = ''): array
    {
        if (empty($data)) {
            return $data;
        }

        $apex = strtolower(DnsHelper::zoneApexName($apexName));
        $dir = strtoupper($direction) === 'DESC' ? -1 : 1;

        $byIp = $sortBy === 'name' && SortHelper::sortsByAddress($apex);

        usort($data, function ($a, $b) use ($sortBy, $dir, $apex, $byIp) {
            $rankA = self::recordTopRank($a, $apex);
            $rankB = self::recordTopRank($b, $apex);
            if ($rankA !== $rankB) {
                return $rankA - $rankB;
            }

            if ($sortBy === '') {
                return 0;
            }

            $va = $a[$sortBy] ?? '';
            $vb = $b[$sortBy] ?? '';

            if ($byIp) {
                $byAddress = SortHelper::compareReverseRecordNames((string)$va, (string)$vb, $apex);
                if ($byAddress !== 0) {
                    return $byAddress * $dir;
                }
            }

            if (is_numeric($va) && is_numeric($vb)) {
                return ($va - $vb) * $dir;
            }

            return strnatcasecmp((string)$va, (string)$vb) * $dir;
        });

        return $data;
    }

    /**
     * Rank a record for top-of-list pinning: SOA, apex NS, other NS, other apex records, the rest.
     * Apex NS leads other NS in both directions, as the SQL pin on the apex name does.
     */
    private static function recordTopRank(array $record, string $apex): int
    {
        $type = strtoupper((string)($record['type'] ?? ''));
        $atApex = $apex !== '' && strtolower(rtrim((string)($record['name'] ?? ''), '.')) === $apex;
        if ($type === 'SOA') {
            return 0;
        }
        if ($type === 'NS') {
            return $atApex ? 1 : 2;
        }

        return $atApex ? 3 : 4;
    }

    /**
     * Filter dataset by starting letter of a field.
     *
     * @param array $data Dataset to filter
     * @param string $letter Starting letter ('all' for no filter, '1' for digits, 'idn' for punycode names)
     * @param string $field Field name to check
     * @return array Filtered dataset
     */
    public static function filterByLetter(array $data, string $letter, string $field = 'name'): array
    {
        if ($letter === ZoneStartingLetter::ALL || $letter === '') {
            return $data;
        }

        return array_values(array_filter($data, fn($item): bool => ZoneStartingLetter::matches((string)($item[$field] ?? ''), $letter)));
    }

    /**
     * Filter dataset by pattern match across multiple fields.
     *
     * @param array $data Dataset to filter
     * @param string $pattern Search pattern (case-insensitive substring)
     * @param array $fields Fields to search in
     * @return array Filtered dataset
     */
    public static function filterByPattern(array $data, string $pattern, array $fields): array
    {
        if ($pattern === '' || empty($fields)) {
            return $data;
        }

        $pattern = strtolower($pattern);

        return array_values(array_filter($data, function ($item) use ($pattern, $fields) {
            foreach ($fields as $field) {
                $value = strtolower((string)($item[$field] ?? ''));
                if (str_contains($value, $pattern)) {
                    return true;
                }
            }
            return false;
        }));
    }

    /**
     * Filter dataset by exact value of a field.
     *
     * @param array $data Dataset to filter
     * @param string $field Field name
     * @param string $value Value to match (case-insensitive)
     * @return array Filtered dataset
     */
    public static function filterByValue(array $data, string $field, string $value): array
    {
        if ($value === '') {
            return $data;
        }

        $value = strtolower($value);

        return array_values(array_filter($data, function ($item) use ($field, $value) {
            return strtolower((string)($item[$field] ?? '')) === $value;
        }));
    }

    /**
     * Row offset of a 1-based page, kept an int so a huge page number reads past the end instead of overflowing.
     */
    public static function offset(int $page, int $rowAmount): int
    {
        $rowAmount = max(1, $rowAmount);
        $zeroBased = max(0, $page - 1);
        if ($zeroBased > intdiv(self::MAX_OFFSET, $rowAmount)) {
            return self::MAX_OFFSET;
        }

        return $zeroBased * $rowAmount;
    }

    /**
     * Row offset of the last page of $total rows, for a request that asks for a page past the end.
     */
    public static function lastPageOffset(int $total, int $rowAmount): int
    {
        $rowAmount = max(1, $rowAmount);

        return $total > 0 ? intdiv($total - 1, $rowAmount) * $rowAmount : 0;
    }

    /**
     * Apply offset and limit to a dataset.
     *
     * @param array $data Dataset to paginate
     * @param int $offset Starting index
     * @param int $limit Maximum items to return
     * @return array Paginated subset
     */
    public static function paginate(array $data, int $offset, int $limit): array
    {
        return array_slice($data, $offset, $limit);
    }

    /**
     * Get distinct starting letters from a dataset field.
     *
     * @param array $data Dataset
     * @param string $field Field to extract letters from
     * @return array Unique starting letters (lowercase)
     */
    public static function getDistinctLetters(array $data, string $field = 'name'): array
    {
        $letters = [];
        foreach ($data as $item) {
            $value = $item[$field] ?? '';
            if ($value !== '') {
                $letters[strtolower($value[0])] = true;
            }
        }

        $result = array_keys($letters);
        sort($result);
        return $result;
    }
}
