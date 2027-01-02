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

namespace Poweradmin\Domain\Service\Dns;

use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Repository\RecordListingInterface;
use Poweradmin\Domain\Port\AuditLoggerInterface;
use Poweradmin\Domain\Port\BackendCapabilitiesInterface;
use Poweradmin\Domain\Port\TransactionInterface;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Port\RecordReadBackendInterface;
use Throwable;
use Poweradmin\Domain\Service\Validation\Refusal;

/**
 * Replaces every record of one name and type with a new set: validate all, delete the old set, insert the new one.
 */
class RRSetReplaceService
{
    /** Types a name holds at most one record of; the PowerDNS API also refuses a second DNAME */
    private const SINGLE_RECORD_TYPES = [RecordType::CNAME, RecordType::SOA];

    private HostnameValidator $hostnameValidator;

    public function __construct(
        private readonly TransactionInterface $transaction,
        private readonly ConfigurationInterface $config,
        private readonly BackendCapabilitiesInterface&RecordReadBackendInterface $backend,
        private readonly DnsRecordValidationServiceInterface $validationService,
        private readonly RecordListingInterface $recordRepository,
        private readonly RecordManagerInterface $recordManager,
        private readonly SOARecordManagerInterface $soaRecordManager,
        private readonly AuditLoggerInterface $audit
    ) {
        $this->hostnameValidator = new HostnameValidator(HostnamePolicy::fromConfig($config));
    }

    /**
     * Validation runs before the old set is touched so a refused record never costs the caller its RRSet.
     * The serial bump shares the transaction; the rectify runs after the commit.
     *
     * @param list<array{content: string, priority: int, disabled: int}> $records Parsed and content-formatted input records
     * @return array{success: bool, message: string, refusal?: Refusal, name?: string, records?: list<array{content: string, ttl: int, priority: int, disabled: int}>, write?: RecordWriteResult, content?: string, changes?: array}
     *   On failure 'write' carries the refused record write and 'content' the record it was for, so the caller can word the refusal.
     */
    public function replace(int $zoneId, string $zoneName, string $fqdn, string $type, int $ttl, array $records, bool $dryRun = false): array
    {
        $useTransaction = !$dryRun && $this->backend->supportsLocalWriteTransaction();
        if ($useTransaction) {
            $this->transaction->begin();
        }

        try {
            $normalizedName = $this->hostnameValidator->normalizeRecordName($fqdn, $zoneName);

            if ($dryRun && $this->backend->isApiBackend()) {
                $existing = $this->backend->readRecordsByName($zoneId, $fqdn, $type);
                if ($existing === null) {
                    return self::failure('Failed to read the stored RRSet from the DNS backend', Refusal::BACKEND_FAILURE);
                }
            } else {
                $existing = $this->recordRepository->getRRSetRecords($zoneId, $fqdn, $type);
            }
            // The old set is deleted before the new one is written, so it must not conflict with it
            $vacatedIds = array_map(static fn(array $record): string => (string)$record['id'], $existing);

            $storedContents = array_map(static fn(array $record): string => (string)($record['content'] ?? ''), $existing);
            $validation = $this->validateRecords($zoneId, $normalizedName, $type, $ttl, $records, $vacatedIds, $storedContents);
            if ($validation['error'] !== null) {
                return $this->rollBack($useTransaction, $validation['error']);
            }

            $validated = $validation['records'];
            if (empty($validated)) {
                return $this->rollBack($useTransaction, self::failure('No valid records to create', Refusal::INVALID_INPUT));
            }

            // A second record would be refused on insert, after the API backend deleted the old set
            $singleRecord = in_array($type, self::SINGLE_RECORD_TYPES, true) || ($type === RecordType::DNAME && $this->backend->isApiBackend());
            if ($singleRecord && count($validated) > 1) {
                return $this->rollBack($useTransaction, self::failure(sprintf('A %s RRSet holds exactly one record', $type), Refusal::INVALID_INPUT));
            }

            // The manager refuses a duplicate on insert; on the API backend that would
            // land after the old set is gone, so refuse a repeated record up front.
            if (self::listsARecordTwice($type, $validated, $this->backend->isApiBackend())) {
                return $this->rollBack($useTransaction, self::failure('A record with this hostname, type, and content already exists', Refusal::CONFLICT));
            }

            // A replace with the stored set would still make PowerDNS bump the serial on
            // the API backend, so an install that opted out of bumping skips the writes
            if (!$dryRun && !$this->config->get('dns', 'bump_serial_on_unchanged_save', true) && self::sameRecordSet($type, $existing, $validated, $this->backend->isApiBackend())) {
                if ($useTransaction) {
                    $this->transaction->commit();
                }
                $this->audit->logApiRrsetReplace($zoneId, $normalizedName, $type, count($validated));

                return ['success' => true, 'message' => 'RRSet replaced successfully', 'name' => $normalizedName, 'records' => $validated];
            }

            // The API backend has no transaction to undo a half-done swap, so the set goes in one write
            if (!$useTransaction) {
                $replaced = $this->recordManager->replaceRRSet($zoneId, $normalizedName, $type, $ttl, $existing, $validated, $dryRun);
                $write = $replaced['write'];
                if (!$write->success) {
                    // A refusal of a stored record (permission) is worded from its message, not the content
                    return self::failure((string)$write->message, $write->refusal ?? Refusal::BACKEND_FAILURE) + ['write' => $write, 'content' => $replaced['content'] ?? ''];
                }
                if ($dryRun) {
                    return ['success' => true, 'message' => 'RRSet preview', 'name' => $normalizedName, 'records' => $validated, 'changes' => self::diff($type, $existing, $validated, $this->backend->isApiBackend())];
                }
                if ($type !== 'SOA') {
                    $this->soaRecordManager->updateSOASerial($zoneId);
                }
                $this->recordManager->finalizeZone($zoneId, false);
                $this->audit->logApiRrsetReplace($zoneId, $normalizedName, $type, count($validated));

                return ['success' => true, 'message' => 'RRSet replaced successfully', 'name' => $normalizedName, 'records' => $validated];
            }

            foreach ($existing as $record) {
                $deleted = $this->recordManager->deleteRecord($record['id'], false);
                if (!$deleted->success) {
                    // A verdict from the backend carries its reason; any other fault keeps the generic text
                    $failure = $deleted->refusal === Refusal::BACKEND_REJECTED
                        ? self::failure('Failed to delete record: ' . $deleted->reason, Refusal::BACKEND_REJECTED)
                        : self::failure('Failed to delete existing record with ID ' . $record['id'], Refusal::BACKEND_FAILURE);

                    return $this->rollBack($useTransaction, $failure);
                }
            }

            // The manager writes the change log per record; the serial and rectify happen once below
            $recordsCreated = 0;
            foreach ($validated as $vr) {
                $created = $this->recordManager->addRecordGetId($zoneId, $normalizedName, $type, $vr['content'], $vr['ttl'], $vr['priority'], $vr['disabled'], false, null, false, [], [...$storedContents, $vr['content']]);
                if (!$created->success) {
                    return $this->rollBack($useTransaction, self::failure((string)$created->message, $created->refusal) + ['write' => $created, 'content' => $vr['content']]);
                }
                $recordsCreated++;
            }

            if ($type !== 'SOA') {
                $this->soaRecordManager->updateSOASerial($zoneId);
            }
            $this->transaction->commit();
            $this->recordManager->finalizeZone($zoneId, false);

            $this->audit->logApiRrsetReplace($zoneId, $normalizedName, $type, $recordsCreated);
        } catch (Throwable $e) {
            if ($useTransaction) {
                $this->transaction->rollBack();
            }
            throw $e;
        }

        return [
            'success' => true,
            'message' => 'RRSet replaced successfully',
            'name' => $normalizedName,
            'records' => $validated,
        ];
    }

    /**
     * Whether two records are one as the insert's duplicate check sees them. On the API
     * backend the form it writes and reads back is compared.
     *
     * @param list<array{content: string, priority: int}> $records
     */
    private static function listsARecordTwice(string $type, array $records, bool $apiBackend): bool
    {
        $records = array_values($records);
        $contents = array_map(static fn(array $record): string => (string)$record['content'], $records);
        if ($apiBackend) {
            $contents = array_map(static fn(string $content): string => DnsFormatter::apiStoredForm($type, $content), $contents);
        }
        foreach ($contents as $i => $content) {
            for ($j = $i + 1; $j < count($contents); $j++) {
                // MX and SRV at another priority are another record
                if (RecordType::hasPriority($type) && (int)$records[$i]['priority'] !== (int)$records[$j]['priority']) {
                    continue;
                }
                if (RecordManager::sameContent($type, $content, $contents[$j])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<string> $vacatedIds Ids of the stored records the replace deletes first
     * @param list<string> $storedContents Content of those records
     * @return array{records: list<array{content: string, ttl: int, priority: int, disabled: int}>, error: array{success: false, message: string, refusal: Refusal}|null}
     */
    private function validateRecords(int $zoneId, string $normalizedName, string $type, int $ttl, array $records, array $vacatedIds, array $storedContents): array
    {
        $hostmaster = $this->config->get('dns', 'hostmaster');
        $defaultTtl = (int)$this->config->get('dns', 'ttl');

        $validated = [];
        foreach ($records as $record) {
            $result = $this->validationService->validateRecord(-1, $zoneId, $type, $record['content'], $normalizedName, $record['priority'], $ttl, $hostmaster, $defaultTtl, $vacatedIds, $storedContents);
            if (!$result->isValid()) {
                return ['records' => [], 'error' => self::failure($result->getFirstError(), Refusal::INVALID_INPUT)];
            }

            $data = $result->getData();
            $validated[] = [
                'content' => $data['content'] ?? $record['content'],
                'ttl' => $data['ttl'] ?? $ttl,
                'priority' => $data['prio'] ?? $record['priority'],
                'disabled' => $record['disabled'],
            ];
        }

        return ['records' => $validated, 'error' => null];
    }

    private function rollBack(bool $useTransaction, array $failure): array
    {
        if ($useTransaction) {
            $this->transaction->rollBack();
        }

        return $failure;
    }

    /**
     * Whether the validated set equals the stored one in every field PowerDNS serves. On the
     * API backend content is compared in the form it writes and reads back.
     *
     * @param array<int, array<string, mixed>> $existing Stored rows of the RRSet
     * @param list<array{content: string, ttl: int, priority: int, disabled: int}> $validated
     */
    private static function sameRecordSet(string $type, array $existing, array $validated, bool $apiBackend): bool
    {
        $changes = self::diff($type, $existing, $validated, $apiBackend);
        return !$changes['added'] && !$changes['removed'];
    }

    /** Compare as a multiset so duplicate stored rows are accounted for individually. */
    private static function diff(string $type, array $existing, array $validated, bool $apiBackend): array
    {
        $key = static fn(array $r): string => implode("\0", [$apiBackend ? DnsFormatter::apiStoredForm($type, $r['content']) : $r['content'], $r['ttl'], $r['priority'], (int)$r['disabled']]);
        $stored = [];
        foreach ($existing as $record) {
            $row = [
                'content' => (string)($record['content'] ?? ''),
                'ttl' => (int)($record['ttl'] ?? 0),
                'priority' => (int)($record['prio'] ?? 0),
                'disabled' => (bool)($record['disabled'] ?? false),
            ];
            $stored[$key($row)][] = $row;
        }

        $added = $unchanged = $removed = [];
        foreach ($validated as $row) {
            $row['disabled'] = (bool)$row['disabled'];
            $id = $key($row);
            if (empty($stored[$id])) {
                $added[] = ['content' => $apiBackend ? DnsFormatter::apiStoredForm($type, $row['content']) : $row['content']] + $row;
            } else {
                $unchanged[] = array_pop($stored[$id]);
            }
        }
        foreach ($stored as $rows) {
            foreach ($rows as $row) {
                $removed[] = $row;
            }
        }
        return compact('added', 'removed', 'unchanged');
    }

    /**
     * @return array{success: false, message: string, refusal: Refusal}
     */
    private static function failure(string $message, Refusal $refusal): array
    {
        return ['success' => false, 'message' => $message, 'refusal' => $refusal];
    }
}
