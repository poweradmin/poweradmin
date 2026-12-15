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

namespace Poweradmin\Application\Controller\Record;

use Exception;
use Poweradmin\Application\Controller\BaseController;
use Poweradmin\Application\Service\Zone\ChangeRequestMessages;
use Poweradmin\Application\Service\Record\RecordManagerService;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Service\Dns\BulkRecordParser;
use Poweradmin\Domain\Service\Zone\ChangeApprovalPolicy;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Dns\RecordTypeService;
use Poweradmin\Domain\Utility\DnsIdnService;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Utility\DnsHelper;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Handles the bulk add-records form for a zone: parses one record per line and saves them as one changeset.
 */
class BulkRecordAddController extends BaseController
{
    /** Most non-empty lines one submission may carry; a longer list is refused before anything is added. */
    public const MAX_LINES = 1000;

    /** Seconds allowed for one submission, enough for MAX_LINES records against a slow backend. */
    private const TIME_LIMIT_SECONDS = 300;

    private ?DomainRepositoryInterface $domainRepository = null;
    private ?RecordManagerService $recordManager = null;
    private ?RecordTypeService $recordTypeService = null;
    private ?PermissionService $permissionService = null;

    private function domainRepository(): DomainRepositoryInterface
    {
        return $this->domainRepository ??= $this->services()->domainRepository();
    }

    private function recordManager(): RecordManagerService
    {
        return $this->recordManager ??= $this->services()->recordManagerService();
    }

    private function recordTypeService(): RecordTypeService
    {
        return $this->recordTypeService ??= new RecordTypeService($this->getConfig());
    }

    private function permissionService(): PermissionService
    {
        return $this->permissionService ??= $this->services()->permissionService();
    }

    public function run(): void
    {
        $this->checkId();

        $zone_id = (int)$this->getSafeRequestValue('id');
        $zone_type = $this->domainRepository()->getDomainType($zone_id);
        $userId = $this->getUserContextService()->getLoggedInUserId();

        $perm_edit = $this->permissionService()->getEditPermissionLevelForZone($userId, $zone_id);

        // Bulk add stays direct-only: users whose changes need review use the zone editor
        $this->checkCondition(
            $this->changeApprovalModeForZone($zone_id) === ChangeApprovalPolicy::MODE_REQUEST,
            ChangeRequestMessages::requiresApproval()
        );
        $this->checkCondition(
            ZoneType::isReadOnly($zone_type) || $perm_edit === 'none',
            _('You do not have permission to add records to this zone.')
        );

        if ($this->isPost()) {
            $this->doBulkRecordAddition();
        } else {
            $this->showBulkRecordAdditionForm();
        }
    }

    private function doBulkRecordAddition(): void
    {
        $constraints = [
            'records' => [
                new Assert\NotBlank(message: _('Provide at least one record'))
            ]
        ];

        $this->setValidationConstraints($constraints);

        $postParams = $this->httpRequest->getPostParams();
        if (!$this->doValidateRequest($postParams)) {
            $this->showFirstValidationError($postParams);
        }

        $zone_id = (int)$this->getSafeRequestValue('id');

        $change_comment = (string)($this->httpRequest->getPostParam('change_comment') ?? '');
        if (trim($change_comment) === '' && $this->services()->recordChangeLog()->changeCommentRequired()) {
            $this->setMessage('bulk_record_add', 'error', _('Describe why you are making this change.'));
            $this->showBulkRecordAdditionForm();
            return;
        }

        $records_text = $this->httpRequest->getPostParam('records');
        $records_text = is_string($records_text) ? $records_text : '';
        $lines = (new BulkRecordParser())->splitRecords($records_text);

        $lineCount = count(array_filter($lines, static fn(string $line): bool => trim($line) !== ''));
        if ($lineCount > self::MAX_LINES) {
            $this->setMessage('bulk_record_add', 'error', sprintf(_('At most %d records per bulk add; split the list.'), self::MAX_LINES));
            $this->showBulkRecordAdditionForm([], $records_text);
            return;
        }

        // PHP's default 30 s limit is wall-clock time under ZTS builds such as FrankenPHP
        if (function_exists('set_time_limit')) {
            set_time_limit(self::TIME_LIMIT_SECONDS);
        }

        $zone_name = $this->domainRepository()->getDomainNameById($zone_id);
        if ($zone_name === null) {
            $this->setMessage('bulk_record_add', 'error', _('Zone not found.'));
            $this->showBulkRecordAdditionForm([], $records_text);
            return;
        }

        // A SQL backend adds the whole list in one transaction: a fatal error or a timeout
        // mid-list leaves nothing behind. Refused lines are still reported and skipped.
        $useTransaction = $this->services()->dnsBackendProvider()->supportsLocalWriteTransaction();
        $transaction = $this->services()->transaction();
        $failedLine = '';
        $warnings = [];

        if ($useTransaction) {
            $transaction->begin();
        }
        try {
            // One submission, one changeset: every record added below is grouped under a
            // single entry in the change log carrying the reason the user gave.
            [$success_count, $failed_records] = $this->services()->recordChangeLog()->withChangeset(
                $zone_id,
                $change_comment,
                function () use ($lines, $zone_id, $zone_name, $useTransaction, &$failedLine, &$warnings): array {
                    return $this->addLines($lines, $zone_id, $zone_name, $useTransaction, $failedLine, $warnings);
                }
            );
            if ($useTransaction) {
                $transaction->commit();
            }
        } catch (Exception $e) {
            // Without a transaction the lines before it stay added, so this message would be wrong
            if (!$useTransaction) {
                throw $e;
            }
            if ($transaction->inTransaction()) {
                $transaction->rollBack();
            }
            $reason = $failedLine !== '' ? $failedLine . ' - ' . $e->getMessage() : $e->getMessage();
            $this->setMessage('bulk_record_add', 'error', sprintf(_('No records were added: %s'), $reason));
            $this->showBulkRecordAdditionForm([], $records_text);
            return;
        } catch (\Throwable $e) {
            if ($useTransaction && $transaction->inTransaction()) {
                $transaction->rollBack();
            }
            throw $e;
        }

        // Rectify and flush once for the whole list, after the commit: PowerDNS reads committed rows
        if ($success_count > 0) {
            $this->services()->recordManager()->finalizeZone($zone_id, false);
        }

        if (!$failed_records) {
            $added = sprintf(_('%d record(s) have been added successfully.'), $success_count);
            if ($warnings !== []) {
                $this->setMessage('edit', 'warning', $added . ' ' . implode(' ', array_unique($warnings)));
            } else {
                $this->setMessage('edit', 'success', $added);
            }
            $this->redirect('/zones/' . $zone_id . '/edit');
        } else {
            $this->setMessage('bulk_record_add', 'warning', _('Some record(s) could not be added.'));
            $this->showBulkRecordAdditionForm($failed_records);
        }
    }

    /**
     * Adds each line without the per-record serial bump and rectify, then bumps the serial
     * once. A write that throws ends the list; inside a transaction it is rolled back whole,
     * since a failed SQL statement leaves a PostgreSQL transaction unusable.
     *
     * @param list<string> $lines
     * @param string $failedLine Set to the line whose write threw
     * @param list<string> $warnings Collects the validators' non-blocking warnings of the added lines
     * @return array{0: int, 1: list<array{line: string, message: string}>} Records added, and the refused lines with their reasons
     */
    private function addLines(array $lines, int $zone_id, string $zone_name, bool $useTransaction, string &$failedLine, array &$warnings): array
    {
        $parser = new BulkRecordParser();

        // Validate record type. Filter by the connected server's capabilities so bulk
        // import matches the add/edit dropdowns - otherwise users would get the same
        // SVCB/HTTPS/WALLET line accepted here and rejected by PowerDNS later.
        $isReverseZone = DnsHelper::isReverseZoneName($zone_name);
        $isDnsSecEnabled = $this->config->get('dnssec', 'enabled', false);
        $caps = $this->getRecordTypeCapabilities();
        $valid_types = $isReverseZone
            ? $this->recordTypeService()->getReverseZoneTypes($isDnsSecEnabled, $caps, false)
            : $this->recordTypeService()->getDomainZoneTypes($isDnsSecEnabled, $caps, false);
        // The type-aware default for a line that omits its TTL, read once for the list
        $defaultTtls = $this->services()->reverseTtlResolver()->resolveTtlsForTypes($valid_types, $isReverseZone);

        $username = $this->getUserContextService()->getLoggedInUsername();
        $userId = $this->getUserContextService()->getLoggedInUserId();

        $success_count = 0;
        $failed_records = [];
        $nonSoaAdded = false;
        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line)) {
                continue;
            }

            $result = $parser->parseLine($line);
            if (is_string($result)) {
                $failed_records[] = ['line' => $line, 'message' => $result];
                continue;
            }

            $name = DnsIdnService::toPunycode($result['name']);
            $type = $result['type'];
            $content = $result['content'];
            $prio = $result['prio'];
            $ttl = $result['ttl'];
            $disabled = $result['disabled'];
            $comment = $result['comment'];

            // Convert IDN content to punycode after full content assembly
            $content = DnsIdnService::convertContentToPunycode($type, $content);

            // Normalize record name to full FQDN (always, regardless of display setting)
            // This converts @ to zone apex and ensures proper zone suffix
            $name = DnsHelper::restoreZoneSuffix($name, $zone_name);

            if (!in_array($type, $valid_types)) {
                $failed_records[] = ['line' => $line, 'message' => _('Invalid record type.')];
                continue;
            }

            $ttl ??= $defaultTtls[strtoupper($type)];

            // For CNAME, MX, SRV, and similar records, ensure content ends with a dot
            if (in_array($type, ['CNAME', 'MX', 'SRV', 'NS']) && !empty($content) && !str_ends_with($content, '.')) {
                $content .= '.';
            }

            try {
                $result = $this->recordManager()->createRecord(
                    $zone_id,
                    $name,
                    $type,
                    $content,
                    $ttl,
                    $prio,
                    $comment,
                    $username,
                    $disabled,
                    userId: $userId,
                    finalizeZone: false
                );
            } catch (Exception $e) {
                if ($useTransaction) {
                    $failedLine = $line;
                    throw $e;
                }
                $failed_records[] = ['line' => $line, 'message' => $e->getMessage()];
                continue;
            }

            if ($result->success) {
                $success_count++;
                array_push($warnings, ...$result->warnings);
                $nonSoaAdded = $nonSoaAdded || $type !== 'SOA';
            } else {
                $failed_records[] = ['line' => $line, 'message' => (string)$result->message];
            }
        }

        // The serial moves with the records, inside the transaction
        if ($nonSoaAdded) {
            $this->services()->soaRecordManager()->updateSOASerial($zone_id);
        }

        return [$success_count, $failed_records];
    }

    /**
     * @param string|null $records_text The submitted list, shown again in full when the whole submission was refused
     */
    private function showBulkRecordAdditionForm(array $failed_records = [], ?string $records_text = null): void
    {
        $zone_id = (int)$this->getSafeRequestValue('id');
        $zone_name = $this->domainRepository()->getDomainNameById($zone_id);

        // For internationalized domain names
        $idn_zone_name = DnsIdnService::toIdnAlias($zone_name);

        $this->setPageTitle(_('Bulk add records'));
        $this->render('bulk_record_add.html', [
            'zone_id' => $zone_id,
            'zone_name' => $zone_name,
            'idn_zone_name' => $idn_zone_name,
            'zone_display_name' => DnsIdnService::toDisplay($zone_name),
            'failed_records' => $failed_records,
            'records_text' => $records_text,
            'change_comment' => (string)($this->httpRequest->getPostParam('change_comment') ?? ''),
            'require_change_comment' => (bool)$this->config->get('logging', 'require_change_comment', false),
            'default_ttl' => $this->config->get('dns', 'ttl', 3600),
            'iface_record_comments' => $this->config->get('interface', 'show_record_comments', true),
            'is_reverse_zone' => $zone_name !== null && DnsHelper::isReverseZoneName($zone_name),
            'display_hostname_only' => $this->services()->userPreferenceService()->getDisplayHostnameOnly(
                $this->getUserContextService()->getLoggedInUserId()
            ),
            'api_escape_warning' => $this->apiEscapeWarningApplies(),
            'api_escape_rrsets' => $zone_name !== null ? $this->apiEscapeRiskRrsets($zone_id, $zone_name) : [],
        ]);
    }

    public function checkId(): void
    {
        $constraints = [
            'id' => [
                new Assert\NotBlank(message: _('Zone ID is required.'))
            ]
        ];

        $this->setValidationConstraints($constraints);

        if (!$this->doValidateRequest($this->requestData)) {
            $this->showFirstValidationError($this->requestData);
        }
    }
}
