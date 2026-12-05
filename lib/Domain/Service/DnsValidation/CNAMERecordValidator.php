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

namespace Poweradmin\Domain\Service\DnsValidation;

use Poweradmin\Domain\Port\RecordReadBackendInterface;
use Poweradmin\Domain\Service\Validation\RecordField;
use Poweradmin\Domain\Service\Validation\ValidationResult;

/**
 * Validator for CNAME DNS records
 *
 * Validates CNAME records according to:
 * - RFC 1034: Domain Names - Concepts and Facilities
 * - RFC 1035: Domain Names - Implementation and Specification
 * - RFC 2181: Clarifications to the DNS Specification (Section 10.1)
 *
 * CNAME records (Canonical Name) create an alias from one domain name to another.
 * According to RFC 1034 and RFC 2181, CNAME record names must be unique, cannot
 * coexist with other record types, and MX/NS records cannot point to a CNAME.
 */
class CNAMERecordValidator implements DnsRecordValidatorInterface
{
    private HostnameValidator $hostnameValidator;
    private TTLValidator $ttlValidator;
    private RecordReadBackendInterface $backendProvider;

    /**
     * Constructor
     *
     * @param HostnameValidator $hostnameValidator
     * @param RecordReadBackendInterface $backendProvider DNS backend the conflict lookups read from
     */
    public function __construct(HostnameValidator $hostnameValidator, RecordReadBackendInterface $backendProvider)
    {
        $this->hostnameValidator = $hostnameValidator;
        $this->ttlValidator = new TTLValidator();
        $this->backendProvider = $backendProvider;
    }

    /**
     * Validate CNAME record
     *
     * @param string $content Target hostname
     * @param string $name CNAME hostname
     * @param mixed $prio Priority (not used for CNAME records)
     * @param int|string|null $ttl TTL value
     * @param int $defaultTTL Default TTL value
     * @param mixed ...$args Additional parameters: [0] => int $rid, [1] => string $zone, [2] => list<string> $vacatedIds, [3] => int $zid
     *
     * @return ValidationResult ValidationResult containing validated data or error messages
     */
    public function validate(string $content, string $name, mixed $prio, $ttl, int $defaultTTL, ...$args): ValidationResult
    {
        // Extract optional parameters
        $rid = $args[0] ?? 0;
        $zone = $args[1] ?? '';
        $vacatedIds = $args[2] ?? [];
        $zid = isset($args[3]) ? (int)$args[3] : null;

        // 1. Check if CNAME unique (already exists as another record type)
        $uniqueResult = $this->validateCnameUnique($name, $rid, $vacatedIds, $zid);
        if (!$uniqueResult->isValid()) {
            return $uniqueResult;
        }

        // 2. Check if CNAME already exists
        $existenceResult = $this->validateCnameExistence($name, $rid, $vacatedIds, $zid);
        if (!$existenceResult->isValid()) {
            return $existenceResult;
        }

        // 3. Check for MX or NS records pointing to this CNAME
        $nameResult = $this->validateCnameName($name, $zid);
        if (!$nameResult->isValid()) {
            return $nameResult;
        }

        // 4. Validate the record on its own terms (hostname, target, TTL, priority)
        $syntaxResult = $this->validateSyntax($content, $name, $prio, $ttl, $defaultTTL);
        if (!$syntaxResult->isValid()) {
            return $syntaxResult;
        }
        $validated = $syntaxResult->getData();

        // 5. Check that zone does not have an empty CNAME RR
        if (!empty($zone)) {
            $emptyResult = $this->validateNotEmptyCnameRR($validated['name'], $zone);
            if (!$emptyResult->isValid()) {
                return $emptyResult;
            }
        }

        return $syntaxResult;
    }

    /**
     * Validate the parts of a CNAME record that do not depend on the zone it lives in.
     *
     * Callers holding a record with no zone context - zone template records, for
     * instance - use this to check the record itself without the existence lookups
     * that only make sense against a real zone.
     *
     * @param string $content Target hostname
     * @param string $name CNAME hostname
     * @param mixed $prio Priority (not used for CNAME records)
     * @param int|string|null $ttl TTL value
     * @param int $defaultTTL Default TTL value
     *
     * @return ValidationResult ValidationResult containing validated data or error messages
     */
    public function validateSyntax(string $content, string $name, mixed $prio, $ttl, int $defaultTTL): ValidationResult
    {
        // Validate CNAME hostname
        $hostnameResult = $this->hostnameValidator->validate($name, true);
        if (!$hostnameResult->isValid()) {
            return $hostnameResult->withField(RecordField::NAME);
        }
        $hostnameData = $hostnameResult->getData();
        $name = $hostnameData['hostname'];

        // Validate target hostname
        $contentHostnameResult = $this->hostnameValidator->validate($content, false);
        if (!$contentHostnameResult->isValid()) {
            return $contentHostnameResult;
        }
        $contentData = $contentHostnameResult->getData();
        $content = $contentData['hostname'];

        // Validate that target is a FQDN (RFC 1035 requirement)
        $fqdnResult = $this->validateTargetFqdn($content);
        if (!$fqdnResult->isValid()) {
            return $fqdnResult;
        }

        // Validate TTL
        $ttlResult = $this->ttlValidator->validate($ttl, $defaultTTL);
        if (!$ttlResult->isValid()) {
            return $ttlResult;
        }
        $ttlData = $ttlResult->getData();
        $validatedTtl = is_array($ttlData) && isset($ttlData['ttl']) ? $ttlData['ttl'] : $ttlData;

        // Validate priority (should be 0 for CNAME records)
        $prioResult = $this->validatePriority($prio);
        if (!$prioResult->isValid()) {
            return $prioResult;
        }
        $validatedPrio = $prioResult->getData();

        return ValidationResult::success([
            'content' => $content,
            'name' => $name,
            'prio' => $validatedPrio,
            'ttl' => $validatedTtl
        ]);
    }

    /**
     * Validate priority for CNAME records
     * CNAME records don't use priority, so it should be 0
     *
     * @param mixed $prio Priority value
     *
     * @return ValidationResult ValidationResult containing validated priority or error message
     */
    private function validatePriority(mixed $prio): ValidationResult
    {
        // If priority is not provided or empty, set it to 0
        if (!isset($prio) || $prio === "") {
            return ValidationResult::success(0);
        }

        // If provided, ensure it's 0 for CNAME records
        if (is_numeric($prio) && intval($prio) === 0) {
            return ValidationResult::success(0);
        }

        return ValidationResult::failure(_('Invalid value for priority field. CNAME records must have priority value of 0.'));
    }

    /**
     * Check if CNAME is unique (doesn't overlap other record types)
     *
     * @param string $name CNAME
     * @param int|string $rid Record ID
     * @param list<string> $vacatedIds Ids of records the same write removes first
     * @param int|null $zid Zone the record lives in; null looks across every zone
     *
     * @return ValidationResult ValidationResult containing success or error message
     */
    private function validateCnameUnique(string $name, int|string $rid, array $vacatedIds = [], ?int $zid = null): ValidationResult
    {
        // Existing-record edit: exclude the row being edited from the duplicate check.
        $isNewRecord = is_numeric($rid) && (int)$rid <= 0;
        foreach ($this->recordsAtName($name, null, $zid) as $r) {
            if (in_array((string)($r['id'] ?? ''), $vacatedIds, true)) {
                continue;
            }
            if ($r['type'] !== 'CNAME' && ($isNewRecord || (string)($r['id'] ?? '') !== (string)$rid)) {
                return ValidationResult::failure(_('This is not a valid CNAME. There already exists a record with this name.'))
                    ->withField(RecordField::DUPLICATE);
            }
        }
        return ValidationResult::success(true);
    }

    /**
     * Check if CNAME is valid
     *
     * Check if any MX or NS entries exist which invalidate CNAME
     *
     * @param string $name CNAME to lookup
     * @param int|null $zid Zone the record lives in; null looks across every zone
     *
     * @return ValidationResult ValidationResult containing success or error message
     */
    private function validateCnameName(string $name, ?int $zid = null): ValidationResult
    {
        $pointingHere = $zid === null
            ? $this->backendProvider->findAllRecordsByContent($name)
            : $this->backendProvider->findZoneRecordsByContent($zid, $name);
        if ($pointingHere === null) {
            if ($this->backendProvider->lastContentSearchFailed()) {
                return ValidationResult::failure(_('This CNAME cannot be checked: the records could not be read from the PowerDNS API.'))
                    ->withField(RecordField::NAME);
            }

            return ValidationResult::failure(_('This CNAME cannot be checked: too many records point to this name.'))
                ->withField(RecordField::NAME);
        }
        foreach ($pointingHere as $r) {
            if (in_array($r['type'], ['MX', 'NS'], true)) {
                return ValidationResult::failure(_('This is not a valid CNAME. Did you assign an MX or NS record to the record?'))
                    ->withField(RecordField::NAME);
            }
        }
        return ValidationResult::success(true);
    }

    /**
     * Check that the zone does not have an empty CNAME RR
     *
     * @param string $name Hostname
     * @param string $zone Zone name
     *
     * @return ValidationResult ValidationResult containing success or error message
     */
    private function validateNotEmptyCnameRR(string $name, string $zone): ValidationResult
    {
        if ($name == $zone) {
            return ValidationResult::failure(_('Empty CNAME records are not allowed.'))->withField(RecordField::NAME);
        }
        return ValidationResult::success(true);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recordsAtName(string $name, ?string $type, ?int $zid): array
    {
        return $zid === null
            ? $this->backendProvider->findRecordsByName($name, $type)
            : $this->backendProvider->getRecordsByName($zid, $name, $type);
    }

    /**
     * Check if CNAME already exists
     *
     * @param string $name CNAME
     * @param int|string $rid Record ID (-1 for new records, string in API backend mode)
     * @param list<string> $vacatedIds Ids of records the same write removes first
     * @param int|null $zid Zone the record lives in; null looks across every zone
     *
     * @return ValidationResult ValidationResult containing success or error message
     */
    public function validateCnameExistence(string $name, int|string $rid, array $vacatedIds = [], ?int $zid = null): ValidationResult
    {
        // Existing-record edit: exclude the row being edited from the duplicate check.
        foreach ($this->recordsAtName($name, 'CNAME', $zid) as $r) {
            if (in_array((string)($r['id'] ?? ''), $vacatedIds, true)) {
                continue;
            }
            if ($rid === -1 || (string)($r['id'] ?? '') !== (string)$rid) {
                return ValidationResult::failure(_('This is not a valid record. There already exists a CNAME with this name.'))
                    ->withField(RecordField::DUPLICATE);
            }
        }
        return ValidationResult::success(true);
    }

    /**
     * Validate that CNAME target is a Fully Qualified Domain Name (FQDN)
     *
     * According to RFC 1035, CNAME targets should be FQDNs to ensure proper DNS resolution.
     * This prevents incomplete domain names like "www" which cannot be resolved.
     *
     * @param string $target CNAME target hostname
     *
     * @return ValidationResult ValidationResult containing success or error message
     */
    private function validateTargetFqdn(string $target): ValidationResult
    {
        // Special case: root zone (.) is valid
        if ($target === '.') {
            return ValidationResult::success(true);
        }

        // Split hostname into labels
        $labels = explode('.', $target);
        $labelCount = count($labels);

        // HostnameValidator already rejected this when dns.top_level_tld_check
        // is on, so reaching here means single-label names are permitted.
        if ($labelCount < 2) {
            return ValidationResult::success(true);
        }

        // Check if last label looks like a valid TLD
        $tld = end($labels);

        // Check custom TLD whitelist first
        if ($this->hostnameValidator->policy()->allowsCustomTld($tld)) {
            return ValidationResult::success(true);
        }

        // Standard validation: TLD must be at least 2 chars and all alphabetic
        if (strlen($tld) < 2 || !ctype_alpha($tld)) {
            return ValidationResult::failure(_('CNAME target must be a fully qualified domain name (FQDN) with a valid top-level domain.'))
                ->withField(RecordField::CONTENT);
        }

        return ValidationResult::success(true);
    }
}
