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

namespace Poweradmin\Domain\Port;

/**
 * Record lookups by id, name or zone read from the DNS backend.
 */
interface RecordReadBackendInterface
{
    /**
     * Get a single record by ID.
     *
     * @param int|string $recordId Record ID (int for SQL mode, encoded string for API mode)
     * @return array|null Record data or null
     */
    public function getRecordById(int|string $recordId): ?array;

    /**
     * Get zone ID from a record ID.
     *
     * @param int|string $recordId Record ID (int for SQL mode, encoded string for API mode)
     * @return int Zone ID (0 if not found)
     */
    public function getZoneIdFromRecordId(int|string $recordId): int;

    /**
     * Check if a record with given attributes exists.
     *
     * @param int $domainId Domain ID
     * @param string $name Record name
     * @param string $type Record type
     * @param string $content Record content
     * @param int|null $prio For MX and SRV only a record at this priority counts; null matches any
     * @return bool
     */
    public function recordExists(int $domainId, string $name, string $type, string $content, ?int $prio = null): bool;

    /**
     * Get records by zone ID, optionally filtered by type.
     *
     * @param int $domainId Domain ID
     * @param string|null $type Optional record type filter
     * @return array Array of record data
     */
    public function getRecordsByZoneId(int $domainId, ?string $type = null): array;

    /**
     * Get the records at one name in a zone, optionally filtered by type.
     *
     * Names match case-insensitively, per RFC 4343.
     *
     * @param int $domainId Domain ID
     * @param string $name Record name, with or without a trailing dot
     * @param string|null $type Optional record type filter
     * @return array Array of record data
     */
    public function getRecordsByName(int $domainId, string $name, ?string $type = null): array;

    /**
     * Like getRecordsByName(), but null when the read itself failed, so a failure is not taken for
     * a name that holds no records. The SQL backend never fails this way.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function readRecordsByName(int $domainId, string $name, ?string $type = null): ?array;

    /**
     * Like getRecordsByZoneId(), but null when the read itself failed, so a failure is not taken for
     * an empty zone. The SQL backend never fails this way.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function readRecordsByZoneId(int $domainId): ?array;

    /**
     * The records of a zone this request has already downloaded; never reads.
     * Empty on the SQL backend and when the API zone body is not held.
     *
     * @return array Array of record data
     */
    public function getHeldZoneRecords(int $domainId, string $zoneName): array;

    /**
     * Find the records at one name across every zone, optionally filtered by type.
     *
     * Names match case-insensitively. The API backend reads the RRsets of the most
     * specific zone that holds the name.
     *
     * @param string $name Record name
     * @param string|null $type Optional record type filter
     * @return array Array of record data (id, domain_id, name, type, content, ttl, prio, disabled)
     */
    public function findRecordsByName(string $name, ?string $type = null): array;

    /**
     * Find the records whose content equals the given value across every zone,
     * optionally filtered by type. The API backend answers through the PowerDNS search
     * endpoint, which stops at 10,000 matches; use findAllRecordsByContent() when a
     * missed record would let a check pass.
     *
     * @param string $content Record content, exact match
     * @param string|null $type Optional record type filter
     * @return array Array of record data (id, domain_id, name, type, content, ttl, prio, disabled)
     */
    public function findRecordsByContent(string $content, ?string $type = null): array;

    /**
     * findRecordsByContent(), or null when the backend could not see every match.
     *
     * @param string $content Record content, exact match
     * @param string|null $type Optional record type filter
     * @return array|null Array of record data, or null when the lookup may be incomplete
     */
    public function findAllRecordsByContent(string $content, ?string $type = null): ?array;

    /**
     * The records of one zone whose content equals the given value, optionally filtered
     * by type; null when the backend could not see every match.
     *
     * @param int $domainId Domain ID
     * @param string $content Record content, exact match
     * @param string|null $type Optional record type filter
     * @return array|null Array of record data, or null when the lookup may be incomplete
     */
    public function findZoneRecordsByContent(int $domainId, string $content, ?string $type = null): ?array;

    /**
     * Whether the last findAllRecordsByContent() or findZoneRecordsByContent() returned null because
     * PowerDNS failed to answer, rather than because too many records match.
     */
    public function lastContentSearchFailed(): bool;

    /**
     * Get SOA record content for a zone.
     *
     * @param int $domainId Domain ID
     * @return string SOA content or empty string
     */
    public function getSOARecord(int $domainId): string;

    /**
     * Get all records for a zone from the DNS backend.
     *
     * Returns a flat array of record data. In SQL mode, records include
     * numeric IDs. In API mode, IDs are resolved from the database.
     * ENT records (null/empty type) are excluded.
     *
     * @param int $domainId Domain ID
     * @param string $zoneName Zone name (needed for API calls)
     * @return array Array of record data arrays
     */
    public function getZoneRecords(int $domainId, string $zoneName): array;
}
