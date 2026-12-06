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

use Exception;

/**
 * Interface for DNS record management operations
 */
interface RecordManagerInterface
{
    /**
     * Add a record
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
    public function addRecord(int $zone_id, string $name, string $type, string $content, int $ttl, mixed $prio): bool;

    /**
     * Add a record and return its ID
     *
     * @param int $zone_id Zone ID
     * @param string $name Name part of record
     * @param string $type Type of record
     * @param string $content Content of record
     * @param int $ttl Time-To-Live of record
     * @param mixed $prio Priority of record
     * @param int $disabled Whether the record is created in disabled state (0 or 1)
     * @param array|null $comment RRset comment ['content' => string, 'account' => string]; the API
     *                            backend writes it in the same PATCH as the record, SQL ignores it
     *
     * @return int|string|null The new record ID, or null on failure
     * @throws Exception
     */
    public function addRecordGetId(int $zone_id, string $name, string $type, string $content, int $ttl, mixed $prio, int $disabled = 0, ?array $comment = null): int|string|null;

    /**
     * Why addRecordGetId() would refuse this record on a permission or validation check, or null
     * when it would pass; nothing is written. $rid leaves one stored record out of the CNAME checks.
     */
    public function recordAddRefusal(int $zone_id, string $name, string $type, string $content, int $ttl, mixed $prio, int|string $rid = -1): ?string;

    /**
     * Edit a record
     *
     * @param array $record Record structure to update
     * @param array|null $comment RRset comment ['content' => string, 'account' => string] to
     *                            store with the record where the backend keeps them together
     *
     * @return boolean true if successful
     */
    public function editRecord(array $record, ?array $comment = null): bool;

    /**
     * Delete a record by a given record id
     *
     * @param int|string $rid Record ID
     *
     * @return boolean true on success
     */
    public function deleteRecord(int|string $rid): bool;

    /**
     * Replace records in one backend write: run the delete checks of deleteRecord() for
     * every id, then $write, and log the deletes once it succeeds.
     *
     * @param list<int|string> $recordIds The stored records being replaced
     * @param callable(): (list<int|string>|null) $write Writes the new set; the new ids, or null on failure
     * @return array{ids: list<int|string>|null, refused: int|string|null} 'refused' names the record a check refused
     */
    public function replaceRecords(array $recordIds, callable $write): array;

    /**
     * Delete record reference to zone template
     *
     * @param int $rid Record ID
     *
     * @return boolean true on success
     */
    public static function deleteRecordZoneTempl($db, int|string $rid): bool;

    /**
     * Get Zone comment
     *
     * @param int $zone_id Zone ID
     *
     * @return string Zone Comment
     */
    public static function getZoneComment($db, int $zone_id): string;

    /**
     * Edit the zone comment
     *
     * @param int $zone_id Zone ID
     * @param string $comment Comment to set
     *
     * @return boolean true on success
     */
    public function editZoneComment(int $zone_id, string $comment): bool;
}
