<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2027 Poweradmin Development Team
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
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\RecordComment;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Model\ZoneChangeRequest;
use Poweradmin\Domain\Model\ZoneChangeRequestRowCodec;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Port\BackendCapabilitiesInterface;
use Poweradmin\Domain\Port\ChangeRequestNotifierInterface;
use Poweradmin\Domain\Port\TransactionInterface;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\RecordCommentRepositoryInterface;
use Poweradmin\Domain\Repository\RecordLinkedCommentRepositoryInterface;
use Poweradmin\Domain\Repository\RecordLookupInterface;
use Poweradmin\Domain\Repository\ZoneChangeRequestRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Dns\RecordManager;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Domain\Service\Dns\SOARecordManager;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\Dns\DnsFormatter;
use Poweradmin\Domain\Service\Dns\DnsRecordValidationService;
use Poweradmin\Domain\Service\Dns\DnsRecordValidationServiceInterface;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\RecordIdHelper;
use Poweradmin\Domain\ValueObject\RecordIdentifier;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Throwable;
use Poweradmin\Domain\Service\Validation\Refusal;

/**
 * Files zone change requests and applies the reviewer's decision.
 *
 * Filing validates the rows the way a direct save would and stores the diff
 * without writing to the zone. Approval replays the stored actions through
 * RecordManager as the reviewing user, so RecordManager's own permission
 * checks still apply. Who may file or review is decided by the caller.
 */
class ZoneChangeRequestService
{
    /** Same ceiling as the change log's snapshot column */
    public const MAX_PAYLOAD_BYTES = 60000;

    /** Characters of a request or review comment */
    public const MAX_COMMENT_LENGTH = 2000;

    private readonly DnsFormatter $formatter;

    /**
     * @param bool $recordCommentsEnabled Whether the comment of an approved addition is stored
     * @param bool $zoneCommentsEnabled Whether a changed zone comment is filed
     * @param RecordCommentRepositoryInterface|null $recordComments Omit to leave comments of approved additions unstored
     * @param Closure|null $changeset fn(?int $zoneId, ?string $comment, callable $work): mixed grouping the
     *        applied writes in the change log; omitted, the work runs ungrouped
     * @param PermissionService|null $permissions Gates zone deletion on the reviewer's delete permission; omitted, no gate
     * @param ChangeRequestNotifierInterface|null $notifier Told about filed and decided requests; omitted, nobody is
     * @param Closure|null $zoneSnapshot fn(int $zoneId, string $zoneName): ?string rendering the zone as a zone
     *        file, kept with the request before an approved deletion; omitted, nothing is kept
     * @param RecordLinkedCommentRepositoryInterface|null $linkedComments Per-record comment links; null on a
     *        backend without them, where a delete request carries no stored comment
     */
    public function __construct(
        private readonly ZoneChangeRequestRepositoryInterface $requests,
        private readonly ZoneEditService $zoneEdit,
        private readonly DnsRecordValidationServiceInterface $validator,
        private readonly RecordLookupInterface $records,
        private readonly DomainRepositoryInterface $domains,
        private readonly ZoneRepositoryInterface $zones,
        private readonly RecordManagerInterface $recordManager,
        private readonly SOARecordManagerInterface $soaRecords,
        private readonly ZoneManagementService $zoneManagement,
        private readonly BackendCapabilitiesInterface $backend,
        private readonly TransactionInterface $transaction,
        private readonly ConfigurationInterface $config,
        private readonly bool $recordCommentsEnabled,
        private readonly bool $zoneCommentsEnabled,
        private readonly ?RecordCommentRepositoryInterface $recordComments = null,
        private readonly ?Closure $changeset = null,
        private readonly ?PermissionService $permissions = null,
        private readonly ?ChangeRequestNotifierInterface $notifier = null,
        private readonly ?Closure $zoneSnapshot = null,
        private readonly ?RecordLinkedCommentRepositoryInterface $linkedComments = null
    ) {
        $this->formatter = new DnsFormatter($config);
    }

    /**
     * Files the rows of an editor submission that differ from the zone, plus the
     * zone comment when it changed. Nothing is written to the zone.
     */
    public function fileRecordEdits(ZoneEditSubmission $submission, ?string $comment = null): ZoneChangeRequestResult
    {
        $refused = $this->refuseReadOnlyZone($submission->zoneId);
        if ($refused !== null) {
            return $refused;
        }
        if ($submission->truncated) {
            return $this->truncated();
        }

        $actions = [];
        $errors = [];
        foreach ($submission->rows as $editRow) {
            $change = $this->zoneEdit->diffRow($submission, $this->onLiveSoa($submission, $editRow));
            if ($change === null) {
                continue;
            }
            $before = $change->before();
            if (!isset($before['id']) || (int)($before['domain_id'] ?? 0) !== $submission->zoneId) {
                $errors[] = sprintf('Record %s was not found in this zone.', (string)$editRow->rid);
                continue;
            }
            if ($this->differsOnlyInStoredForm($change, $before)) {
                continue;
            }

            $row = $change->record;
            // Uppercased after the change check, as the direct save does, so a lowercase stored type validates
            $row['type'] = strtoupper(trim((string)$row['type']));
            $forbidden = $this->refuseRestrictedType($submission->userId, $submission->zoneId, $submission->zoneName, (string)($before['type'] ?? ''), (string)($before['name'] ?? ''), 'edit')
                ?? $this->refuseRestrictedType($submission->userId, $submission->zoneId, $submission->zoneName, $row['type'], (string)$row['name'], 'edit');
            if ($forbidden !== null) {
                return $forbidden;
            }
            $row['content'] = $this->formatter->formatContent((string)$row['type'], (string)$row['content']);
            $error = $this->validate($row['rid'], $submission->zoneId, $row, strtoupper((string)($before['type'] ?? '')) === $row['type'] ? self::storedContentForms($this->formatter, $row['type'], (string)($before['content'] ?? '')) : []);
            if ($error !== null) {
                $errors[] = $error;
                continue;
            }

            $actions[] = [
                'op' => ZoneChangeRequest::OP_EDIT,
                'record_id' => (string)$row['rid'],
                'before' => ZoneChangeRequestRowCodec::snapshot($before, $submission->zoneName),
                'after' => ZoneChangeRequestRowCodec::afterState($row),
            ];
        }
        if ($errors !== []) {
            return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_VALIDATION, 'The request was not filed because some rows are invalid.', Refusal::INVALID_INPUT, $errors);
        }

        $zoneComment = $this->changedZoneComment($submission->zoneId, $submission->zoneComment);
        if ($actions === [] && $zoneComment === null) {
            return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_NO_CHANGES, 'Nothing differs from the zone, so no request was filed.');
        }

        return $this->store($submission->zoneId, $submission->zoneName, ZoneChangeRequest::KIND_RECORDS, $submission->userId, $submission->username, $comment, $submission->serial, $actions, $zoneComment);
    }

    /** An SOA row from a form opened before another write, as an edit of the current SOA. */
    private function onLiveSoa(ZoneEditSubmission $submission, ZoneEditRow $row): ZoneEditRow
    {
        $serial = $submission->serial;
        if (RecordIdentifier::isEncoded($row->rid)) {
            $rendered = RecordIdentifier::decode((string)$row->rid);
            // Another record retyped to SOA must not land on the zone's SOA
            if (strtoupper($rendered['type']) !== 'SOA') {
                return $row;
            }
            // The single record form sends no serial, but the id holds the SOA it was opened with
            $serial ??= SOARecordManager::getSOASerial($rendered['content']);
        }

        return $this->zoneEdit->followLiveSoa(
            new ZoneEditSubmission($submission->zoneId, $submission->zoneName, $submission->userId, $submission->username, [], false, $serial, false, null),
            $row
        );
    }

    /**
     * The API backend stores one form of a name, so a row that only adds or drops its dot changes nothing.
     *
     * @param array<string, mixed> $before
     */
    private function differsOnlyInStoredForm(ZoneEditRowChange $change, array $before): bool
    {
        $type = strtoupper(trim((string)$change->record['type']));
        $typed = (string)$change->record['content'];
        $stored = (string)($before['content'] ?? '');

        // A name ending in two dots is invalid, so it goes on to validation
        return $this->backend->isApiBackend()
            && !str_ends_with($typed, '..')
            && self::storedForm($type, $typed) === self::storedForm($type, $stored)
            && !$change->log->hasChanged(['content' => $stored] + $change->record);
    }

    private static function storedForm(string $type, string $content): string
    {
        // PowerDNS dots both SOA names; content with fields missing goes on to validation as typed
        return $type === 'SOA'
            ? (string)preg_replace('/^(\S*[^\s.])\.? (\S*[^\s.])\.? (?=(?:\S+ ){4}\S+$)/', '$1. $2. ', $content)
            : DnsFormatter::apiStoredForm($type, $content);
    }

    /**
     * @param array<string, mixed> $record name, type, content, ttl, prio and optionally disabled (0/1) and comment
     */
    public function fileRecordAdd(int $zoneId, string $zoneName, array $record, int $userId, string $username, ?string $comment = null): ZoneChangeRequestResult
    {
        $refused = $this->refuseReadOnlyZone($zoneId);
        if ($refused !== null) {
            return $refused;
        }

        $row = [
            'name' => DnsHelper::restoreZoneSuffix((string)($record['name'] ?? ''), $zoneName),
            'type' => (string)($record['type'] ?? ''),
            'content' => $this->formatter->formatContent((string)($record['type'] ?? ''), (string)($record['content'] ?? '')),
            'ttl' => $record['ttl'] ?? $this->config->get('dns', 'ttl'),
            'prio' => $record['prio'] ?? 0,
            'disabled' => !empty($record['disabled']) ? 1 : 0,
            'comment' => (string)($record['comment'] ?? ''),
        ];
        $forbidden = $this->refuseRestrictedType($userId, $zoneId, $zoneName, trim($row['type']), $row['name'], 'add');
        if ($forbidden !== null) {
            return $forbidden;
        }
        $error = $this->validate(-1, $zoneId, $row);
        if ($error !== null) {
            return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_VALIDATION, $error, Refusal::INVALID_INPUT, [$error]);
        }
        if ($this->zoneHolds($zoneId, $row['name'], $row['type'], $row['content'], (int)$row['prio'])) {
            $error = 'A record with this hostname, type, and content already exists.';
            return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_VALIDATION, $error, Refusal::CONFLICT, [$error]);
        }

        $actions = [['op' => ZoneChangeRequest::OP_ADD, 'after' => ZoneChangeRequestRowCodec::afterState($row)]];

        return $this->store($zoneId, $zoneName, ZoneChangeRequest::KIND_RECORDS, $userId, $username, $comment, null, $actions, null);
    }

    public function fileRecordDelete(int $zoneId, int|string $recordId, int $userId, string $username, ?string $comment = null): ZoneChangeRequestResult
    {
        $refused = $this->refuseReadOnlyZone($zoneId);
        if ($refused !== null) {
            return $refused;
        }

        $recordId = RecordIdHelper::normalizeId($recordId);
        $stored = $this->records->getRecordFromId($recordId);
        if ($stored === null || (int)($stored['domain_id'] ?? 0) !== $zoneId) {
            return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_RECORD_NOT_FOUND, 'Record not found.', Refusal::NOT_FOUND);
        }
        $zoneName = $this->domains->getDomainNameById($zoneId) ?? '';
        $forbidden = $this->refuseRestrictedType($userId, $zoneId, $zoneName, (string)($stored['type'] ?? ''), (string)($stored['name'] ?? ''), 'delete');
        if ($forbidden !== null) {
            return $forbidden;
        }
        $stored['comment'] = $this->linkedComments?->findByRecordId($recordId)?->getComment();

        $actions = [[
            'op' => ZoneChangeRequest::OP_DELETE,
            'record_id' => (string)$recordId,
            'before' => ZoneChangeRequestRowCodec::snapshot($stored, $zoneName),
        ]];

        return $this->store($zoneId, $zoneName, ZoneChangeRequest::KIND_RECORDS, $userId, $username, $comment, null, $actions, null);
    }

    public function fileZoneDelete(int $zoneId, int $userId, string $username, ?string $comment = null): ZoneChangeRequestResult
    {
        $zoneName = $this->domains->getDomainNameById($zoneId);
        if ($zoneName === null) {
            return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_NOT_FOUND, 'Zone not found.', Refusal::NOT_FOUND);
        }

        $actions = [['op' => ZoneChangeRequest::OP_ZONE_DELETE]];

        return $this->store($zoneId, $zoneName, ZoneChangeRequest::KIND_ZONE_DELETE, $userId, $username, $comment, null, $actions, null);
    }

    /**
     * Applies a pending request as the reviewing user. A refused or failed write
     * leaves the request in the failed state with the reason in its error field.
     */
    public function approve(int $requestId, int $reviewerId, string $reviewerName, ?string $comment = null): ZoneChangeRequestResult
    {
        $comment = $this->normalisedComment($comment);
        if ($tooLong = $this->refuseLongComment($comment)) {
            return $tooLong;
        }
        $request = $this->pending($requestId, allowFailed: true);
        if ($request instanceof ZoneChangeRequestResult) {
            return $request;
        }
        if ($request->requesterId === $reviewerId && !$this->config->get('approval', 'allow_self_approval', true)) {
            return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_SELF_APPROVAL, 'You cannot approve your own change request.', Refusal::FORBIDDEN, [], $requestId);
        }
        // A zone deleted outside Poweradmin frees its id for another zone, which must not receive this request
        $currentName = $this->domains->getDomainNameById($request->zoneId);
        if ($currentName === null || strcasecmp(rtrim($currentName, '.'), rtrim($request->zoneName, '.')) !== 0) {
            return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_ZONE_GONE, 'The zone this request was filed for no longer exists.', Refusal::CONFLICT, [], $requestId);
        }

        // A failed request may be tried again once the reviewer has fixed what refused it
        $from = [ZoneChangeRequest::STATUS_PENDING, ZoneChangeRequest::STATUS_FAILED];
        if (!$this->requests->markReviewed($requestId, ZoneChangeRequest::STATUS_APPROVED, $reviewerId, $reviewerName, $comment, $from)) {
            return $this->decidedMeanwhile($requestId);
        }

        $failure = $this->apply($request, $reviewerId, $reviewerName, $comment);
        if ($failure !== null) {
            [$error, $refusal] = $failure;
            $this->requests->markFailed($requestId, $error);
            $this->notify($requestId, fn(ZoneChangeRequest $r) => $this->notifier?->requestDecided($r));

            return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_APPLY_FAILED, $error, $refusal, [], $requestId);
        }

        $this->requests->markApplied($requestId);
        $this->notify($requestId, fn(ZoneChangeRequest $r) => $this->notifier?->requestDecided($r));

        return ZoneChangeRequestResult::ok($requestId, 'Change request approved and applied.');
    }

    public function reject(int $requestId, int $reviewerId, string $reviewerName, ?string $comment = null): ZoneChangeRequestResult
    {
        $comment = $this->normalisedComment($comment);
        if ($tooLong = $this->refuseLongComment($comment)) {
            return $tooLong;
        }
        $request = $this->pending($requestId);
        if ($request instanceof ZoneChangeRequestResult) {
            return $request;
        }

        if (!$this->requests->markReviewed($requestId, ZoneChangeRequest::STATUS_REJECTED, $reviewerId, $reviewerName, $comment)) {
            return $this->decidedMeanwhile($requestId);
        }
        $this->notify($requestId, fn(ZoneChangeRequest $r) => $this->notifier?->requestDecided($r));

        return ZoneChangeRequestResult::ok($requestId, 'Change request rejected.');
    }

    /**
     * Withdraws the caller's own pending request.
     */
    public function cancel(int $requestId, int $userId): ZoneChangeRequestResult
    {
        $request = $this->pending($requestId);
        if ($request instanceof ZoneChangeRequestResult) {
            return $request;
        }
        if ($request->requesterId !== $userId) {
            return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_NOT_REQUESTER, 'Only the requester can cancel this request.', Refusal::FORBIDDEN);
        }

        if (!$this->requests->cancel($requestId)) {
            return $this->decidedMeanwhile($requestId);
        }
        $this->notify($requestId, fn(ZoneChangeRequest $r) => $this->notifier?->requestCancelled($r));

        return ZoneChangeRequestResult::ok($requestId, 'Change request cancelled.');
    }

    /**
     * Indexes of the actions the zone has moved away from: an edited or deleted
     * record whose stored row no longer matches the filed "before" state (or is
     * gone), and an addition the zone already holds.
     *
     * @return list<int>
     */
    public function staleActions(ZoneChangeRequest $request): array
    {
        $stale = [];
        foreach ($request->actions as $index => $action) {
            $op = $action['op'] ?? null;
            if ($op === ZoneChangeRequest::OP_ADD) {
                $after = is_array($action['after'] ?? null) ? $action['after'] : [];
                if ($this->zoneHolds($request->zoneId, (string)($after['name'] ?? ''), (string)($after['type'] ?? ''), (string)($after['content'] ?? ''), (int)($after['prio'] ?? 0))) {
                    $stale[] = $index;
                }
                continue;
            }
            if ($op !== ZoneChangeRequest::OP_EDIT && $op !== ZoneChangeRequest::OP_DELETE) {
                continue;
            }
            $before = is_array($action['before'] ?? null) ? $action['before'] : [];
            $current = $this->currentRow($request->zoneId, $action);
            if ($current === null || RecordManager::recordFieldsDiffer($before, $current)) {
                $stale[] = $index;
            }
        }

        return $stale;
    }

    /**
     * Whether the zone already holds this record, compared the way RecordManager's duplicate
     * checks compare it (in PHP, so a MySQL _ci collation does not decide). MX and SRV at
     * another priority are another record.
     */
    private function zoneHolds(int $zoneId, string $name, string $type, string $content, int $prio): bool
    {
        foreach ($this->records->getRecordsByName($zoneId, $name, $type) as $stored) {
            if (RecordType::hasPriority(strtoupper($type)) && (int)($stored['prio'] ?? 0) !== $prio) {
                continue;
            }
            $storedContent = (string)($stored['content'] ?? '');
            if (RecordManager::sameContent($type, $content, $storedContent)) {
                return true;
            }
            // The API backend stores one form of a name, so a filed one without its dot is the same record
            if ($this->backend->isApiBackend() && RecordManager::sameContent($type, DnsFormatter::apiStoredForm($type, $content), DnsFormatter::apiStoredForm($type, $storedContent))) {
                return true;
            }
            // An older KX, AFSDB or NID row kept its number only in prio
            $folded = RecordType::contentWithPreference($type, $storedContent, (int)($stored['prio'] ?? 0));
            if ($folded !== $storedContent && RecordManager::sameContent($type, $content, $folded)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the zone's SOA serial moved since the request's form was rendered.
     */
    public function baseSerialMismatch(ZoneChangeRequest $request): bool
    {
        if ($request->baseSerial === null) {
            return false;
        }
        $current = SOARecordManager::getSOASerial($this->soaRecords->getSOARecord($request->zoneId));

        return $current === null || (string)$current !== $request->baseSerial;
    }

    /**
     * @return array{0: string, 1: Refusal}|null The failure text and refusal, or null when everything applied
     */
    private function apply(ZoneChangeRequest $request, int $reviewerId, string $reviewerName, ?string $reviewComment): ?array
    {
        $work = fn(): ?array => $request->isZoneDelete()
            ? $this->applyZoneDelete($request, $reviewerId)
            : $this->applyRecords($request, $reviewerId, $reviewerName);

        // The change log names the requester, since the reviewer is the session user who writes
        $reason = sprintf('Change request #%d from %s', $request->id, $request->requesterName);
        $comment = $request->requestComment ?? $reviewComment;
        if ($comment !== null && $comment !== '') {
            $reason .= ': ' . $comment;
        }

        try {
            return $this->changeset === null ? $work() : ($this->changeset)($request->zoneId, $reason, $work);
        } catch (Throwable $e) {
            return [$e->getMessage(), Refusal::BACKEND_FAILURE];
        }
    }

    /** @return array{0: string, 1: Refusal}|null */
    private function applyZoneDelete(ZoneChangeRequest $request, int $reviewerId): ?array
    {
        // deleteZone() has no gate of its own, so the reviewer needs the same delete right as a direct delete
        if ($this->permissions !== null && !$this->permissions->canPerformZoneAction($reviewerId, $request->zoneId, Permission::PERM_ZONE_DELETE_OWN) && !$this->permissions->hasPermission($reviewerId, Permission::PERM_ZONE_DELETE_OTHERS)) {
            return ['You do not have the permission to delete a zone.', Refusal::FORBIDDEN];
        }

        $this->keepSnapshot($request);
        $result = $this->zoneManagement->deleteZone($request->zoneId);
        if (!($result['success'] ?? false)) {
            return [(string)($result['message'] ?? 'Failed to delete zone'), $result['refusal'] ?? Refusal::BACKEND_FAILURE];
        }

        return null;
    }

    /**
     * A copy of the zone the reviewer is about to delete, so it can be re-imported by
     * hand. Skipped when it does not fit the column, which has the change log's ceiling.
     */
    private function keepSnapshot(ZoneChangeRequest $request): void
    {
        if ($this->zoneSnapshot === null) {
            return;
        }
        $snapshot = ($this->zoneSnapshot)($request->zoneId, $request->zoneName);
        if (is_string($snapshot) && $snapshot !== '' && strlen($snapshot) <= self::MAX_PAYLOAD_BYTES) {
            $this->requests->storeSnapshot($request->id, $snapshot);
        }
    }

    /**
     * Replays the actions in order and bumps the serial once, unless no record was
     * written and dns.bump_serial_on_unchanged_save is off. On a backend with
     * local transactions a failure leaves the zone untouched; otherwise the
     * error names the actions that had already landed.
     *
     * @return array{0: string, 1: Refusal}|null
     */
    private function applyRecords(ZoneChangeRequest $request, int $reviewerId, string $reviewerName): ?array
    {
        $zoneId = $request->zoneId;
        $transactional = $this->backend->supportsLocalWriteTransaction() && !$this->transaction->inTransaction();
        $committed = false;
        if ($transactional) {
            $this->transaction->begin();
            $this->zoneEdit->holdAudit();
        }

        try {
            $recordsWritten = false;
            $serialBefore = $transactional ? null : SOARecordManager::getSOASerial($this->soaRecords->getSOARecord($zoneId));
            // Only a transaction undoes the writes when one refused row was skipped as vacated
            $vacated = $transactional ? $this->vacatedByEdits($request, $reviewerId, $reviewerName) : [];
            $failure = $this->replayActions($request, $reviewerId, $reviewerName, $transactional, $recordsWritten, $vacated);
            if ($failure !== null) {
                if ($transactional) {
                    $this->transaction->rollBack();
                }

                return $failure;
            }

            // Comment-only edits write no record and keep the serial when the install opted out
            $bump = $recordsWritten || $this->config->get('dns', 'bump_serial_on_unchanged_save', true);
            if ($transactional) {
                // The serial moves with the rows; rectify reads committed rows, so it follows the commit
                if ($bump) {
                    $this->soaRecords->updateSOASerial($zoneId);
                }
                $this->transaction->commit();
                $committed = true;
                if ($bump) {
                    $this->recordManager->finalizeZone($zoneId, false);
                }
            } elseif ($bump) {
                // A serial that already moved was bumped by the backend for an RRset it was sent
                $moved = SOARecordManager::getSOASerial($this->soaRecords->getSOARecord($zoneId)) !== $serialBefore;
                $this->recordManager->finalizeZone($zoneId, true, $moved);
            }
        } catch (Throwable $e) {
            if ($transactional) {
                $this->rollBackIfOpen();
            }
            throw $e;
        } finally {
            // After the rectify, so a failing audit sink cannot leave a committed zone unrectified
            if ($transactional) {
                $this->zoneEdit->releaseAudit($committed);
            }
        }

        return null;
    }

    /**
     * Runs every action and the zone comment write, stopping at the first refusal.
     *
     * @param bool $recordsWritten Set when an action wrote a record or the zone comment was written; a record comment-only edit writes none
     * @param array<int|string, string> $vacated Stored content by id of the records the edits move away
     * @return array{0: string, 1: Refusal}|null The failure text and refusal, or null when all landed
     */
    private function replayActions(ZoneChangeRequest $request, int $reviewerId, string $reviewerName, bool $rolledBackOnFailure, bool &$recordsWritten, array $vacated = []): ?array
    {
        $applied = [];
        $this->zoneEdit->startSave();
        foreach ($request->actions as $index => $action) {
            $result = $this->applyAction($request, $action, $reviewerId, $reviewerName, $vacated);
            if (!$result->success) {
                return [$this->describeFailure($index, $action, (string)$result->message, $applied, $rolledBackOnFailure), $result->refusal ?? Refusal::BACKEND_FAILURE];
            }
            // An action that found its target state already in place reports ok(), which counts as written
            $recordsWritten = $recordsWritten || $result->changed;
            $applied[] = $index;
        }

        if ($request->zoneComment !== null) {
            $written = $this->recordManager->editZoneComment($request->zoneId, $request->zoneComment);
            if (!$written->success) {
                return [$this->describeFailure(count($request->actions), ['op' => 'zone_comment'], (string)$written->message, $applied, $rolledBackOnFailure), $written->refusal ?? Refusal::BACKEND_FAILURE];
            }
            $recordsWritten = true;
        }

        return null;
    }

    /**
     * A commit that threw may already have closed the transaction.
     */
    private function rollBackIfOpen(): void
    {
        if ($this->transaction->inTransaction()) {
            $this->transaction->rollBack();
        }
    }

    /**
     * The stored content of the records the request's edits really move away, so a swap
     * inside one request replays.
     *
     * @return array<int|string, string> Stored content by record id
     */
    private function vacatedByEdits(ZoneChangeRequest $request, int $reviewerId, string $reviewerName): array
    {
        $submission = new ZoneEditSubmission($request->zoneId, $request->zoneName, $reviewerId, $reviewerName, [], false, null, false, null);
        $changes = [];
        foreach ($request->actions as $action) {
            $row = ($action['op'] ?? null) === ZoneChangeRequest::OP_EDIT ? $this->editedRow($request, $action, $submission) : null;
            if ($row === null) {
                continue;
            }
            $change = $this->zoneEdit->diffRow($submission, $row);
            if ($change !== null) {
                $changes[] = $change;
            }
        }

        return $this->zoneEdit->vacatedRecords($changes);
    }

    /**
     * @param array<string, mixed> $action
     * @param array<int|string, string> $vacated
     */
    private function applyAction(ZoneChangeRequest $request, array $action, int $reviewerId, string $reviewerName, array $vacated = []): RecordWriteResult
    {
        $zoneId = $request->zoneId;
        $after = is_array($action['after'] ?? null) ? $action['after'] : [];

        switch ($action['op'] ?? null) {
            case ZoneChangeRequest::OP_ADD:
                // Already there in full (a retry after a partial apply): the request asked for exactly this
                if ($this->rowMatching($zoneId, $after) !== null) {
                    return RecordWriteResult::ok();
                }

                $added = $this->applyAdd($zoneId, $after, $reviewerName);
                if ($added->success) {
                    $this->zoneEdit->auditAddedRecord($zoneId, (string)($after['type'] ?? ''), (string)($after['name'] ?? ''), (string)($after['content'] ?? ''), (int)($after['ttl'] ?? 0), (int)($after['prio'] ?? 0));
                }

                return $added;

            case ZoneChangeRequest::OP_EDIT:
                $submission = new ZoneEditSubmission($zoneId, $request->zoneName, $reviewerId, $reviewerName, [], false, null, false, null);
                $row = $this->editedRow($request, $action, $submission);
                if ($row === null) {
                    // The previous attempt may have written it before failing later; API ids change with the content
                    return $this->rowMatching($zoneId, $after) !== null
                        ? RecordWriteResult::ok()
                        : RecordWriteResult::notFound('Record not found.');
                }
                $change = $this->zoneEdit->diffRow($submission, $row);

                // The zone already holds this state, so there is nothing left to write
                return $change === null ? RecordWriteResult::ok() : $this->zoneEdit->writeRow($submission, $change, $vacated);

            case ZoneChangeRequest::OP_DELETE:
                $recordId = $this->resolveRecordId($zoneId, $action);

                // Already gone: the request asked for exactly this
                if ($recordId === null) {
                    return RecordWriteResult::ok();
                }
                $before = $this->records->getRecordFromId($recordId);
                $deleted = $this->recordManager->deleteRecord($recordId, false);
                if ($deleted->success && $before !== null) {
                    $this->zoneEdit->auditDeletedRecord($zoneId, $before);
                }

                return $deleted;

            default:
                return RecordWriteResult::failure(sprintf('Unknown action "%s".', (string)($action['op'] ?? '')));
        }
    }

    /** @param array<string, mixed> $after */
    private function applyAdd(int $zoneId, array $after, string $reviewerName): RecordWriteResult
    {
        $comment = (string)($after['comment'] ?? '');
        $name = (string)($after['name'] ?? '');
        $type = (string)($after['type'] ?? '');
        $result = $this->recordManager->addRecordGetId(
            $zoneId,
            $name,
            $type,
            (string)($after['content'] ?? ''),
            (int)($after['ttl'] ?? 0),
            (int)($after['prio'] ?? 0),
            (int)($after['disabled'] ?? 0),
            false,
            $comment === '' ? null : ['content' => $comment, 'account' => $reviewerName]
        );
        if (
            $result->success
            && $result->recordId !== null
            && $comment !== ''
            && $this->recordComments !== null
            && $this->recordCommentsEnabled
        ) {
            $this->recordComments->addForRecord($result->recordId, RecordComment::create($zoneId, strtolower($name), $type, $comment, $reviewerName));
        }

        return $result;
    }

    /**
     * The stored row an edit or delete action refers to, by id first and by the
     * filed name, type and content when the id no longer resolves (API-backend
     * ids are encoded from those fields and change with them).
     *
     * @param array<string, mixed> $action
     * @return array<string, mixed>|null
     */
    private function currentRow(int $zoneId, array $action): ?array
    {
        $recordId = $action['record_id'] ?? null;
        if ((is_string($recordId) && $recordId !== '') || is_int($recordId)) {
            $stored = $this->records->getRecordFromId(RecordIdHelper::normalizeId($recordId));
            if ($stored !== null && (int)($stored['domain_id'] ?? 0) === $zoneId) {
                return $stored;
            }
        }

        $before = is_array($action['before'] ?? null) ? $action['before'] : [];
        $name = (string)($before['name'] ?? '');
        $type = (string)($before['type'] ?? '');
        if ($name === '' || $type === '') {
            return null;
        }
        foreach ($this->records->getRecordsByName($zoneId, $name, $type) as $row) {
            if ((string)($row['content'] ?? '') === (string)($before['content'] ?? '')) {
                return $row;
            }
        }

        return null;
    }

    /**
     * A stored row equal to the wanted state in name, type, content, ttl, prio and disabled.
     *
     * @param array<string, mixed> $wanted
     * @return array<string, mixed>|null
     */
    private function rowMatching(int $zoneId, array $wanted): ?array
    {
        $name = (string)($wanted['name'] ?? '');
        $type = (string)($wanted['type'] ?? '');
        if ($name === '' || $type === '') {
            return null;
        }
        foreach ($this->records->getRecordsByName($zoneId, $name, $type) as $row) {
            if (!RecordManager::recordFieldsDiffer($wanted, $row, $this->backend->isApiBackend())) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The filed edit as a row to write now. An SOA edit follows the live SOA, since any
     * write in between moved its serial and, on the API backend, its id.
     *
     * @param array<string, mixed> $action
     * @return ZoneEditRow|null Null when the record is gone
     */
    private function editedRow(ZoneChangeRequest $request, array $action, ZoneEditSubmission $submission): ?ZoneEditRow
    {
        $before = is_array($action['before'] ?? null) ? $action['before'] : [];
        $after = is_array($action['after'] ?? null) ? $action['after'] : [];
        $recordId = $this->resolveRecordId($request->zoneId, $action);
        if (strtoupper((string)($before['type'] ?? '')) !== 'SOA' || strtoupper((string)($after['type'] ?? '')) !== 'SOA') {
            return $recordId === null ? null : ZoneChangeRequestRowCodec::rowFromAfter($recordId, $after);
        }

        $filedId = $recordId ?? RecordIdHelper::normalizeId($action['record_id'] ?? '');
        $filedSerial = SOARecordManager::getSOASerial((string)($after['content'] ?? ''));
        // A form that was already stale when filed carries the base serial, not the stored one
        $unedited = in_array($filedSerial, [SOARecordManager::getSOASerial((string)($before['content'] ?? '')), $request->baseSerial], true);
        $row = $this->zoneEdit->followLiveSoa(
            new ZoneEditSubmission($request->zoneId, $request->zoneName, $submission->userId, $submission->username, [], false, $unedited ? $filedSerial : null, false, null),
            ZoneChangeRequestRowCodec::rowFromAfter($filedId, $after)
        );

        return $recordId === null && $row->rid === $filedId ? null : $row;
    }

    /** @param array<string, mixed> $action */
    private function resolveRecordId(int $zoneId, array $action): int|string|null
    {
        $row = $this->currentRow($zoneId, $action);

        return $row === null || !isset($row['id']) ? null : RecordIdHelper::normalizeId($row['id']);
    }

    /**
     * On success the row's content is replaced with the validated form, which is what the save writes.
     *
     * @param array<string, mixed> $row
     * @param list<string> $storedContents Stored content of the row's type it replaces
     * @return string|null The first validation error, or null when the row is valid
     */
    private function validate(int|string $recordId, int $zoneId, array &$row, array $storedContents = []): ?string
    {
        $result = $this->validator->validateRecord(
            $recordId,
            $zoneId,
            (string)$row['type'],
            (string)$row['content'],
            (string)$row['name'],
            (int)($row['prio'] ?? 0),
            (int)($row['ttl'] ?? 0),
            (string)$this->config->get('dns', 'hostmaster'),
            (int)$this->config->get('dns', 'ttl'),
            [],
            $storedContents
        );

        if (!$result->isValid()) {
            return $result->getFirstError();
        }
        $data = $result->getData();
        // A row that keeps its stored content stays as stored, so approval sees no content change
        $keepsStored = array_filter($storedContents, fn(string $stored): bool => RecordManager::sameContent((string)$row['type'], (string)$row['content'], $stored)) !== [];
        if (!$keepsStored && is_array($data) && isset($data['content'])) {
            $row['content'] = (string)$data['content'];
        }

        return null;
    }

    /**
     * The stored content raw and in the healed, formatted form an unchanged row is validated in.
     *
     * @return list<string>
     */
    private static function storedContentForms(DnsFormatter $formatter, string $type, string $content): array
    {
        return array_values(array_unique([$content, $formatter->formatContent($type, DnsRecordValidationService::healStoredContent($content))]));
    }

    private function normalisedComment(?string $comment): ?string
    {
        return $comment !== null && trim($comment) !== '' ? trim($comment) : null;
    }

    /** The comment is mailed to reviewers and the SOA contact, so its size is bounded. */
    private function refuseLongComment(?string $comment): ?ZoneChangeRequestResult
    {
        if ($comment !== null && !mb_check_encoding($comment, 'UTF-8')) {
            return $this->refuseInvalidText('comment');
        }
        if ($comment === null || mb_strlen($comment) <= self::MAX_COMMENT_LENGTH) {
            return null;
        }

        $error = sprintf(_('The %s field must be at most %d characters.'), 'comment', self::MAX_COMMENT_LENGTH);
        return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_VALIDATION, $error, Refusal::INVALID_INPUT, [$error]);
    }

    private function refuseInvalidText(string $field): ZoneChangeRequestResult
    {
        $error = sprintf(_('The %s field contains invalid characters.'), $field);
        return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_VALIDATION, $error, Refusal::INVALID_INPUT, [$error]);
    }

    /** The stored payload is JSON, which cannot carry bytes that are not UTF-8. */
    private function refuseInvalidPayload(array $actions, ?string $zoneComment): ?ZoneChangeRequestResult
    {
        if ($zoneComment !== null && !mb_check_encoding($zoneComment, 'UTF-8')) {
            return $this->refuseInvalidText('comment');
        }

        $valid = true;
        array_walk_recursive($actions, static function ($value) use (&$valid): void {
            if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                $valid = false;
            }
        });

        return $valid ? null : $this->refuseInvalidText('record');
    }

    /**
     * @param list<array<string, mixed>> $actions
     */
    private function store(int $zoneId, string $zoneName, string $kind, int $userId, string $username, ?string $comment, ?string $baseSerial, array $actions, ?string $zoneComment): ZoneChangeRequestResult
    {
        $comment = $this->normalisedComment($comment);
        if ($tooLong = $this->refuseLongComment($comment)) {
            return $tooLong;
        }
        // The same rule the change log applies to direct bulk edits, checked before the request exists
        if ($comment === null && $this->config->get('logging', 'require_change_comment', false)) {
            $error = 'A reason for this change is required.';
            return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_VALIDATION, $error, Refusal::INVALID_INPUT, [$error]);
        }
        if ($invalid = $this->refuseInvalidPayload($actions, $zoneComment)) {
            return $invalid;
        }
        if (strlen(ZoneChangeRequest::encodePayload($actions, $zoneComment)) > self::MAX_PAYLOAD_BYTES) {
            return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_PAYLOAD_TOO_LARGE, 'The request is too large to store; submit it as several smaller changes.', Refusal::PAYLOAD_TOO_LARGE);
        }

        $id = $this->requests->create($zoneId, $zoneName, $kind, $userId, $username, $comment, $baseSerial, $actions, $zoneComment);
        $this->notify($id, fn(ZoneChangeRequest $r) => $this->notifier?->requestFiled($r));

        return ZoneChangeRequestResult::ok($id, 'Change request filed for review.');
    }

    private function changedZoneComment(int $zoneId, ?string $posted): ?string
    {
        if ($posted === null || !$this->zoneCommentsEnabled) {
            return null;
        }

        return $this->zones->getZoneComment($zoneId) == $posted ? null : $posted;
    }

    /**
     * The SOA/NS/LUA rule the API applies when filing; $permissions omitted, no gate.
     *
     * @param 'add'|'edit'|'delete' $action
     */
    private function refuseRestrictedType(int $userId, int $zoneId, string $zoneName, string $type, string $name, string $action): ?ZoneChangeRequestResult
    {
        if ($this->permissions === null || $this->permissions->canRequestZoneRecord($userId, $zoneId, $type, $name, $zoneName)) {
            return null;
        }

        return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_FORBIDDEN, Permission::restrictedRecordTypeMessage($type, $action), Refusal::FORBIDDEN);
    }

    private function refuseReadOnlyZone(int $zoneId): ?ZoneChangeRequestResult
    {
        if (!ZoneType::isReadOnly($this->domains->getDomainType($zoneId))) {
            return null;
        }

        return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_READ_ONLY_ZONE, 'This zone replicates from a primary and cannot be edited.', Refusal::FORBIDDEN);
    }

    /**
     * The request when it can still be decided, otherwise the refusal to relay.
     */
    private function pending(int $requestId, bool $allowFailed = false): ZoneChangeRequest|ZoneChangeRequestResult
    {
        $request = $this->requests->find($requestId);
        if ($request === null) {
            return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_NOT_FOUND, 'Change request not found.', Refusal::NOT_FOUND);
        }
        if (!($allowFailed ? $request->canBeApplied() : $request->isPending())) {
            return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_NOT_PENDING, 'This change request has already been decided.', Refusal::CONFLICT, [], $request->id);
        }

        return $request;
    }

    /**
     * A notification failure must not undo the event it announces.
     */
    private function notify(int $requestId, Closure $tell): void
    {
        if ($this->notifier === null) {
            return;
        }
        try {
            $request = $this->requests->find($requestId);
            if ($request !== null) {
                $tell($request);
            }
        } catch (Throwable) {
        }
    }

    private function decidedMeanwhile(int $requestId): ZoneChangeRequestResult
    {
        return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_NOT_PENDING, 'This change request has already been decided.', Refusal::CONFLICT, [], $requestId);
    }

    private function truncated(): ZoneChangeRequestResult
    {
        return ZoneChangeRequestResult::failure(ZoneChangeRequestResult::CODE_TRUNCATED, 'The form was truncated by the server, so nothing was filed. Submit fewer changes at once.');
    }

    /**
     * @param array<string, mixed> $action
     * @param list<int> $applied
     */
    private function describeFailure(int $index, array $action, string $message, array $applied, bool $rolledBack): string
    {
        $text = sprintf('Action %d (%s) failed: %s.', $index + 1, (string)($action['op'] ?? '?'), rtrim(trim($message), '.'));
        if ($rolledBack) {
            return $text . ' Nothing was applied.';
        }
        if ($applied === []) {
            return $text . ' No action was applied.';
        }

        return $text . sprintf(' Applied before the failure: %s.', implode(', ', array_map(fn(int $i): string => (string)($i + 1), $applied)));
    }
}
