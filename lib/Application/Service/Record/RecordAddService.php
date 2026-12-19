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
use Poweradmin\Domain\Model\RecordComment;
use Poweradmin\Domain\Port\AuditLoggerInterface;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Zone\ChangeApprovalPolicy;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Domain\Utility\DnsIdnService;
use Poweradmin\Domain\Utility\DomainUtility;
use Poweradmin\Domain\Service\Validation\RecordField;
use Poweradmin\Domain\Service\Validation\Refusal;
use Poweradmin\Domain\Service\Dns\DomainRecordCreator;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Dns\ReverseRecordCreator;
use Poweradmin\Domain\Service\Dns\ReverseTtlResolver;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Application\Service\Zone\ChangeApprovalContext;

/**
 * The add-record flow shared by the add-record page, the inline form on the
 * zone editor and the record wizards: open() applies the same gates in the
 * same order, and add() normalises name, content and TTL the same way and
 * follows the same rules for the companion PTR or A record.
 */
class RecordAddService
{
    public function __construct(
        private readonly RecordManagerService $records,
        private readonly ReverseRecordCreator $reverseRecords,
        private readonly DomainRecordCreator $domainRecords,
        private readonly ReverseTtlResolver $ttlResolver,
        private readonly PermissionService $permissions,
        private readonly DomainRepositoryInterface $domains,
        private readonly ChangeApprovalContext $approval
    ) {
    }

    /**
     * Whether the user may add records to the zone directly: the user must have
     * some edit or request access to it, the zone must exist, the user's changes
     * must not be routed through review (those go through the zone editor), and
     * the zone must be writable by them.
     */
    public function open(int $zoneId, int $userId): RecordAddAccess
    {
        // Refused before the lookup, so a missing id answers like a zone the user cannot touch
        $mode = $this->approval->modeForZone($userId, $zoneId);
        if ($mode === ChangeApprovalPolicy::MODE_NONE) {
            return RecordAddAccess::refused(RecordAddAccess::FORBIDDEN, '', '');
        }

        $zoneName = $this->domains->getDomainNameById($zoneId);
        if ($zoneName === null) {
            return RecordAddAccess::zoneNotFound();
        }
        $zoneType = $this->domains->getDomainType($zoneId);

        if ($mode === ChangeApprovalPolicy::MODE_REQUEST) {
            return RecordAddAccess::refused(RecordAddAccess::REQUIRES_APPROVAL, $zoneName, $zoneType);
        }
        if (!$this->permissions->canEditZoneContent($userId, $zoneId, $zoneType)) {
            return RecordAddAccess::refused(RecordAddAccess::FORBIDDEN, $zoneName, $zoneType);
        }

        return RecordAddAccess::granted($zoneName, $zoneType);
    }

    /**
     * @param int|null $ttl The submitted TTL, or null for the configured default of the type
     * @param string $companion One of the RecordAddResult::COMPANION_* constants, or '' for none
     * @param int $disabled 1 to create the record disabled (API callers); the forms always pass 0
     * @param string $origin One of the AuditLoggerInterface::ORIGIN_* values; the API writes api_add_record
     * @param (Closure(int): bool)|null $companionZoneAllowed Whether the caller may write the companion or its synced comment into the other zone (an API key's zone scope)
     */
    public function add(
        int $zoneId,
        string $zoneName,
        string $name,
        string $type,
        string $content,
        ?int $ttl,
        int $prio,
        string $comment,
        int $userId,
        string $username,
        string $companion = '',
        int $disabled = 0,
        string $origin = AuditLoggerInterface::ORIGIN_WEB,
        ?Closure $companionZoneAllowed = null
    ): RecordAddResult {
        if (!mb_check_encoding($comment, 'UTF-8')) {
            return RecordAddResult::refused(RecordWriteResult::failure(sprintf(_('The %s field contains invalid characters.'), 'comment')));
        }
        if (RecordComment::exceedsLimit($comment)) {
            return RecordAddResult::refused(RecordWriteResult::failure(RecordComment::tooLongMessage()));
        }

        $ttl ??= $this->ttlResolver->resolveTtlForType($type, DnsHelper::isReverseZoneName($zoneName));
        $name = DnsHelper::restoreZoneSuffix(DnsIdnService::toPunycode($name), $zoneName);
        $content = DnsIdnService::convertContentToPunycode($type, $content);

        // Callers gate the page, but the write defends itself: edit level, zone
        // read-only state and the own_as_client type restriction are re-checked here
        if (!$this->permissions->canEditZoneRecord($userId, $zoneId, $type, $this->domains->getDomainType($zoneId), $name, $zoneName)) {
            return RecordAddResult::refused(RecordWriteResult::forbidden(
                _('You do not have the permission to add a record to this zone.')
            ));
        }

        $written = $this->records->createRecord($zoneId, $name, $type, $content, $ttl, $prio, $comment, $username, $disabled, $origin, $userId, syncZoneAllowed: $companionZoneAllowed);
        if (!$written->success) {
            return RecordAddResult::refused($written);
        }

        if ($companion === RecordAddResult::COMPANION_PTR) {
            // A configured dns.ttl_reverse always wins for the PTR; otherwise it inherits the forward TTL
            $ptr = $this->reverseRecords->createReverseRecord(
                $name,
                $type,
                $content,
                $zoneId,
                $this->ttlResolver->resolvePtrTtl($ttl),
                $prio,
                $comment,
                $username,
                zoneAllowed: $this->companionZoneGate($userId, $companionZoneAllowed)
            );
            if (!empty($ptr['success'])) {
                $this->records->syncCompanionComment($zoneId, $name, $type, $content, $comment, $username, $userId, $companionZoneAllowed);
            }

            return new RecordAddResult(
                $written,
                RecordAddResult::COMPANION_PTR,
                !empty($ptr['success']),
                ($ptr['type'] ?? '') === 'warning',
                isset($ptr['message']) ? (string)$ptr['message'] : null
            );
        }

        if ($companion === RecordAddResult::COMPANION_A) {
            $a = $this->domainRecords->addDomainRecord($name, $type, $content, $zoneId, $comment, $username, $this->companionZoneGate($userId, $companionZoneAllowed));
            if (!empty($a['success'])) {
                $this->records->syncCompanionComment($zoneId, $name, $type, $content, $comment, $username, $userId, $companionZoneAllowed);
            }

            return new RecordAddResult(
                $written,
                RecordAddResult::COMPANION_A,
                !empty($a['success']),
                false,
                empty($a['success']) && isset($a['message']) ? (string)$a['message'] : null
            );
        }

        return new RecordAddResult($written);
    }

    /**
     * The companion lands in another zone, so it must not skip that zone's edit rights, review or the caller's own limit.
     *
     * @param (Closure(int): bool)|null $callerAllows
     * @return Closure(int): bool
     */
    private function companionZoneGate(int $userId, ?Closure $callerAllows): Closure
    {
        return fn(int $zoneId): bool => $this->permissions->canEditZoneContent($userId, $zoneId, $this->domains->getDomainType($zoneId))
            && $this->approval->modeForZone($userId, $zoneId) !== ChangeApprovalPolicy::MODE_REQUEST
            && ($callerAllows === null || $callerAllows($zoneId));
    }

    /**
     * add() for the web forms, where an IP address typed as the name in a reverse
     * zone stands for its PTR name and one outside the zone is refused.
     *
     * @param int|null $ttl The submitted TTL, or null for the configured default of the type
     * @param string $companion One of the RecordAddResult::COMPANION_* constants, or '' for none
     */
    public function addFromForm(
        int $zoneId,
        string $zoneName,
        string $name,
        string $type,
        string $content,
        ?int $ttl,
        int $prio,
        string $comment,
        int $userId,
        string $username,
        string $companion = ''
    ): RecordAddResult {
        $resolved = DomainUtility::resolveAddressAsRecordName($name, $zoneName);
        if ($resolved['error'] !== null) {
            return RecordAddResult::refused(RecordWriteResult::failure($resolved['error'], Refusal::INVALID_INPUT, RecordField::NAME));
        }

        return $this->add($zoneId, $zoneName, $resolved['name'], $type, $content, $ttl, $prio, $comment, $userId, $username, $companion);
    }
}
