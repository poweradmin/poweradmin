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

namespace Poweradmin\Domain\Service\Zone;

use Closure;
use Poweradmin\Domain\Model\RecordComment;
use Poweradmin\Domain\Port\RecordCommentEditorInterface;
use Poweradmin\Domain\Repository\RecordLookupInterface;
use Poweradmin\Domain\Utility\RecordIdHelper;

/**
 * Takes the RRset comment along when a record is renamed or retyped and no comment was submitted.
 * One instance covers one save, so records it saw move do not count as each other's siblings.
 */
class RecordCommentCarrier
{
    /** @var array<string, list<string>> Ids of the records renamed to a name and type during this save */
    private array $arrived = [];

    public function __construct(
        private readonly RecordCommentEditorInterface $comments,
        private readonly RecordLookupInterface $records
    ) {
    }

    /**
     * The old RRset's comment, unless carrying it would replace the one the new name already has.
     * Call before the write: the API drops the old RRset, comment included, with its last record.
     *
     * @param Closure $newKey Returns the name and type to be stored, asked only when the old ones have a comment
     */
    public function commentToCarry(int $zoneId, string $oldName, string $oldType, Closure $newKey): ?RecordComment
    {
        $carried = $this->comments->findComment($zoneId, $oldName, $oldType);
        $key = $carried === null ? null : $newKey();
        if ($key === null || ($oldName === $key['name'] && $oldType === $key['type'])) {
            return null;
        }
        if ($this->comments->supportsPerRecordComments()) {
            return $carried;
        }

        return $this->comments->findComment($zoneId, $key['name'], $key['type']) === null ? $carried : null;
    }

    /**
     * Call after every successful write without a comment to store, renamed or not.
     *
     * @param RecordComment|null $carried What commentToCarry() returned before the write
     * @param int|string $recordId Id of the record as saved
     */
    public function carry(?RecordComment $carried, int $zoneId, string $oldName, string $oldType, string $newName, string $newType, int|string $recordId, ?string $account): void
    {
        if ($oldName === $newName && $oldType === $newType) {
            return;
        }
        // Per-record ids are stable; a record moved in earlier never shared the old name's comment
        $movedIn = $this->comments->supportsPerRecordComments() ? $this->arrived[self::key($oldName, $oldType)] ?? [] : [];
        $this->arrived[self::key($newName, $newType)][] = (string)$recordId;

        if ($carried === null || $carried->getComment() === '') {
            return;
        }

        $id = RecordIdHelper::normalizeId($recordId);
        // The record's own comment wins, the empty one that marks "none" included
        if ($this->comments->findCommentByRecordId($id) !== null) {
            return;
        }

        $remaining = $this->records->readRecordsByName($zoneId, $oldName, $oldType);
        $others = [(string)$recordId, ...$movedIn];
        // An unreadable zone counts as records left behind, so their comment is never removed
        $shared = $remaining === null || array_filter($remaining, static fn(array $row): bool => !in_array((string)$row['id'], $others, true)) !== [];
        if (!$shared && !$this->comments->supportsPerRecordComments()) {
            $this->comments->updateComment($zoneId, $oldName, $oldType, $newName, $newType, $carried->getComment(), $account);
            return;
        }

        $copy = $this->comments->updateCommentForRecord($zoneId, $newName, $newType, $carried->getComment(), $id, $account);
        // Only the unlinked comment goes: a record renamed earlier still has its own under the old name
        if (!$shared && $copy !== null) {
            $this->comments->deleteLegacyComment($zoneId, $oldName, $oldType);
        }
    }

    private static function key(string $name, string $type): string
    {
        return strtolower($name) . "\0" . strtoupper($type);
    }
}
