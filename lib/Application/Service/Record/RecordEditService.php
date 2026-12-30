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

namespace Poweradmin\Application\Service\Record;

use Closure;
use Exception;
use Poweradmin\Application\Service\Zone\ChangeApprovalContext;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Model\RecordComment;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Port\AuditLoggerInterface;
use Poweradmin\Domain\Port\ZoneCacheFlusherInterface;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\RecordListingInterface;
use Poweradmin\Domain\Repository\RecordLookupInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Dns\DnsFormatter;
use Poweradmin\Domain\Service\Dns\RecordManager;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Domain\Service\Dns\ReverseRecordCreator;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\Zone\ChangeApprovalPolicy;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\DnsIdnService;
use Poweradmin\Domain\Utility\RecordIdHelper;
use Psr\Log\LoggerInterface;

/**
 * The single-record edit flow shared by the edit-record page and the API PUT:
 * name and content are stored as punycode with the zone suffix, the write goes
 * through the record manager, an SOA edit is bumped by the same rule, the PTR
 * follows when asked, the edit is audited and the record comment is stored or
 * carried along with a rename.
 */
class RecordEditService
{
    public function __construct(
        private readonly RecordManagerInterface $recordManager,
        private readonly RecordLookupInterface&RecordListingInterface $records,
        private readonly DomainRepositoryInterface $domains,
        private readonly SOARecordManagerInterface $soa,
        private readonly ReverseRecordCreator $reverseRecords,
        private readonly RecordCommentService $comments,
        private readonly RecordCommentSyncService $commentSync,
        private readonly AuditLoggerInterface $audit,
        private readonly ConfigurationInterface $config,
        private readonly LoggerInterface $logger,
        private readonly ChangeApprovalContext $approval,
        private readonly PermissionService $permissions,
        private readonly ?ZoneCacheFlusherInterface $zoneCacheFlusher = null
    ) {
    }

    public function edit(RecordEditRequest $request): RecordEditResult
    {
        if ($request->comment !== null && !mb_check_encoding($request->comment, 'UTF-8')) {
            return RecordEditResult::refused(RecordWriteResult::failure(sprintf(_('The %s field contains invalid characters.'), 'comment')));
        }
        if ($request->comment !== null && RecordComment::exceedsLimit($request->comment)) {
            return RecordEditResult::refused(RecordWriteResult::failure(RecordComment::tooLongMessage()));
        }

        $name = DnsHelper::restoreZoneSuffix(DnsIdnService::toPunycode($request->name), $request->zoneName);
        $content = DnsIdnService::convertContentToPunycode($request->type, $request->content);
        // Read before the write: the API drops the old RRset, comment included, with its last record
        $carried = $this->commentToCarry($request, $name);

        $written = $this->recordManager->editRecord([
            'rid' => $request->recordId,
            'zid' => $request->zoneId,
            'name' => $name,
            'type' => $request->type,
            'content' => $content,
            'ttl' => $request->ttl,
            'prio' => $request->prio,
            'disabled' => $request->disabled,
        ], true, $request->comment === null ? null : [
            'content' => $request->comment,
            'account' => $request->username,
        ]);
        if (!$written->success) {
            return RecordEditResult::refused($written);
        }

        // The manager bumps the serial for every other type; an edited SOA carries
        // its own serial, which is bumped here unless the install opted out of
        // bumping and the manager skipped an unchanged save
        if (
            $request->bumpSoaSerial
            && $request->type === RecordType::SOA
            && ($this->config->get('dns', 'bump_serial_on_unchanged_save', true) || $this->savedRecordDiffers($request))
        ) {
            $this->soa->updateSOASerial($request->zoneId);
            // The manager flushed before this bump, so the new serial needs its own flush
            $this->zoneCacheFlusher?->flushZone($request->zoneName);
        }

        $stored = $this->records->getRecordFromId($request->recordId);
        if ($stored !== null) {
            $recordId = $stored['id'] ?? $request->recordId;
        } else {
            // The API backend re-keys a record when name, type, content or prio change
            [$recordId, $stored] = $this->findReKeyedRecord($request, $name, DnsFormatter::quoteEch($request->type, $content), $written->key);
        }

        [$ptrUpdated, $ptrMessage] = $this->syncReverseRecord($request, $stored);

        if ($request->origin === AuditLoggerInterface::ORIGIN_API) {
            $this->audit->logApiRecordEdit($request->zoneId, $request->current, $stored);
        } else {
            $this->audit->logRecordEdit($request->zoneId, $request->current, $stored);
        }
        $this->storeComment($request, $stored, $recordId, $carried);

        return new RecordEditResult($written, $recordId, $stored, $ptrUpdated, $ptrMessage);
    }

    /**
     * Whether the stored row differs from its pre-edit copy. In API mode the record
     * ID changes with name, type, content or prio, so a missing row is itself a change.
     */
    private function savedRecordDiffers(RecordEditRequest $request): bool
    {
        $saved = $this->records->getRecordFromId($request->recordId);

        return $saved === null || RecordManager::recordFieldsDiffer($request->current, $saved);
    }

    /**
     * Moves the PTR of an A/AAAA record along with the edit, so it neither keeps
     * pointing at the old address nor leaves the new one without one.
     *
     * @param array<string, mixed> $stored
     * @return array{0: bool|null, 1: string|null} Whether the sync succeeded (null when not attempted) and its message
     */
    private function syncReverseRecord(RecordEditRequest $request, array $stored): array
    {
        $oldType = strtoupper((string)($request->current['type'] ?? ''));
        $newType = strtoupper($request->type);
        $addressTypes = [RecordType::A, RecordType::AAAA];
        if (!$request->syncPtr || (!in_array($oldType, $addressTypes, true) && !in_array($newType, $addressTypes, true))) {
            return [null, null];
        }

        try {
            $result = $this->reverseRecords->updateReverseRecord(
                $oldType,
                (string)($request->current['content'] ?? ''),
                (string)($request->current['name'] ?? ''),
                $request->type,
                (string)$stored['content'],
                (string)$stored['name'],
                $request->zoneId,
                (int)$stored['ttl'],
                (int)($stored['prio'] ?? 0),
                zoneAllowed: $this->ptrZoneGate($request),
                createZoneAllowed: fn(int $zoneId): bool => $this->permissions->canEditZoneContent($request->userId, $zoneId, $this->domains->getDomainType($zoneId))
            );
        } catch (Exception $e) {
            $this->logger->error('PTR record update failed: {error}', ['error' => $e->getMessage()]);

            return [false, $e->getMessage()];
        }

        $message = isset($result['message']) ? (string)$result['message'] : null;

        return [!empty($result['success']), $message];
    }

    /**
     * The PTR lives in another zone, so it must not skip that zone's review or the caller's own limit; edit rights are checked on the new PTR zone only.
     *
     * @return Closure(int): bool
     */
    private function ptrZoneGate(RecordEditRequest $request): Closure
    {
        return fn(int $zoneId): bool => $this->approval->modeForZone($request->userId, $zoneId) !== ChangeApprovalPolicy::MODE_REQUEST
            && ($request->ptrZoneAllowed === null || ($request->ptrZoneAllowed)($zoneId));
    }

    /**
     * Finds a record the API backend re-keyed and returns its new id and row, or the old id
     * and a row rebuilt from the submitted values when it cannot be found.
     *
     * @param array{name: string, type: string, content: string}|null $writtenKey
     * @return array{0: int|string, 1: array<string, mixed>}
     */
    private function findReKeyedRecord(RecordEditRequest $request, string $name, string $content, ?array $writtenKey): array
    {
        $validated = (string)($writtenKey['content'] ?? '');
        $forms = array_values(array_unique(array_filter([$validated, $content], fn(string $form): bool => $form !== '')));
        $newId = null;
        if ($request->type === RecordType::SOA) {
            // A zone holds one SOA, and its serial moves after the write, so it is read back by name
            $newId = $this->records->getRecordsByName($request->zoneId, $name, RecordType::SOA)[0]['id'] ?? null;
        } elseif (RecordType::hasPriority($request->type)) {
            // Siblings of these types can share content and differ only in prio, so both have to match
            foreach ($this->records->getRecordsByName($request->zoneId, $name, $request->type) as $candidate) {
                if (in_array((string)$candidate['content'], $forms, true) && (int)$candidate['prio'] === (int)$request->prio) {
                    $newId = $candidate['id'] ?? null;
                    break;
                }
            }
        } else {
            // The record is stored in its validated form, which validation may have changed
            foreach ($forms as $form) {
                $newId = $this->records->getNewRecordId($request->zoneId, $name, $request->type, $form);
                if ($newId !== null) {
                    break;
                }
            }
        }

        $row = $newId === null ? null : $this->records->getRecordFromId($newId);

        return [$newId ?? $request->recordId, $row ?? [
            'type' => $request->type,
            'name' => $name,
            'content' => $content,
            'ttl' => $request->ttl,
            'prio' => $request->prio,
            'disabled' => $request->disabled,
        ]];
    }

    /**
     * Stores the supplied comment against the record (and its PTR/A counterpart when
     * the install syncs them); without one, a renamed record takes its RRset comment along.
     *
     * @param array<string, mixed> $stored
     */
    private function storeComment(RecordEditRequest $request, array $stored, int|string $recordId, ?RecordComment $carried): void
    {
        if ($request->comment !== null) {
            $this->comments->updateCommentForRecord(
                $request->zoneId,
                (string)$stored['name'],
                (string)$stored['type'],
                $request->comment,
                RecordIdHelper::normalizeId($recordId),
                $request->username
            );
            if ($this->config->get('misc', 'record_comments_sync')) {
                $this->commentSync->updateRelatedRecordComments($this->domains, $stored, $request->comment, $request->username, $request->userId, $request->ptrZoneAllowed);
            }

            return;
        }

        $oldName = (string)($request->current['name'] ?? '');
        $oldType = (string)($request->current['type'] ?? '');
        $newName = (string)$stored['name'];
        $newType = (string)$stored['type'];
        if ($carried === null || $carried->getComment() === '' || ($oldName === $newName && $oldType === $newType)) {
            return;
        }

        $id = RecordIdHelper::normalizeId($recordId);
        // The record's own comment wins, the empty one that marks "none" included
        if ($this->comments->findCommentByRecordId($id) !== null) {
            return;
        }

        $remaining = $this->records->readRecordsByName($request->zoneId, $oldName, $oldType);
        // An unreadable zone counts as records left behind, so their comment is never removed
        $shared = $remaining === null || array_filter($remaining, static fn(array $row): bool => (string)$row['id'] !== (string)$recordId) !== [];
        if (!$shared && !$this->comments->supportsPerRecordComments()) {
            $this->comments->updateComment($request->zoneId, $oldName, $oldType, $newName, $newType, $carried->getComment(), $request->username);
            return;
        }

        $copy = $this->comments->updateCommentForRecord($request->zoneId, $newName, $newType, $carried->getComment(), $id, $request->username);
        // Only the unlinked comment goes: a record renamed earlier still has its own under the old name
        if (!$shared && $copy !== null) {
            $this->comments->deleteLegacyComment($request->zoneId, $oldName, $oldType);
        }
    }

    /** The old RRset's comment, unless carrying it would replace the one the new name already has. */
    private function commentToCarry(RecordEditRequest $request, string $newName): ?RecordComment
    {
        $oldName = (string)($request->current['name'] ?? '');
        $oldType = (string)($request->current['type'] ?? '');
        if ($request->comment !== null || ($oldName === $newName && $oldType === $request->type)) {
            return null;
        }

        $carried = $this->comments->findComment($request->zoneId, $oldName, $oldType);
        if ($carried === null || $this->comments->supportsPerRecordComments()) {
            return $carried;
        }

        return $this->comments->findComment($request->zoneId, $newName, $request->type) === null ? $carried : null;
    }
}
