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

use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Service\DnsValidation\DnsValidatorRegistry;
use Poweradmin\Domain\Service\DnsValidation\DnsCommonValidator;
use Poweradmin\Domain\Service\DnsValidation\DNSViolationValidator;
use Poweradmin\Domain\Service\DnsValidation\CNAMERecordValidator;
use Poweradmin\Domain\Service\DnsValidation\SOARecordValidator;
use Poweradmin\Domain\Service\Validation\ValidationResult;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;

/**
 * Validates a record by dispatching to the validator for its type.
 *
 * Responsible only for validating DNS records according to their type
 */
class DnsRecordValidationService implements DnsRecordValidationServiceInterface
{
    private DnsCommonValidator $dnsCommonValidator;
    private DnsValidatorRegistry $validatorRegistry;
    private DomainRepositoryInterface $domainRepository;
    private DNSViolationValidator $dnsViolationValidator;

    public function __construct(
        DnsValidatorRegistry $validatorRegistry,
        DnsCommonValidator $dnsCommonValidator,
        DomainRepositoryInterface $domainRepository,
        DNSViolationValidator $dnsViolationValidator
    ) {
        $this->validatorRegistry = $validatorRegistry;
        $this->dnsCommonValidator = $dnsCommonValidator;
        $this->domainRepository = $domainRepository;
        $this->dnsViolationValidator = $dnsViolationValidator;
    }

    /**
     * Replace the control characters the content check refuses with a space, for stored
     * content a caller keeps unchanged. Bytes that are not UTF-8 are scrubbed, so an update
     * that leaves the content out (a TTL change, say) still saves a legacy record.
     */
    /**
     * @param list<string> $storedContents
     */
    private static function keepsStoredContent(string $type, string $content, array $storedContents): bool
    {
        foreach ($storedContents as $stored) {
            if (RecordManager::sameContent($type, $content, (string)$stored)) {
                return true;
            }
        }

        return false;
    }

    public static function healStoredContent(string $content): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F-\x{9F}]+/u', ' ', mb_scrub($content, 'UTF-8')));
    }

    /**
     * Validate DNS record input
     *
     * @param int|string $rid Record ID (-1 for new records, string in API backend mode)
     * @param int $zid Zone ID
     * @param string $type Record Type
     * @param string $content content part of record
     * @param string $name Name part of record
     * @param int|null $prio Priority
     * @param int|null $ttl TTL
     * @param string $dns_hostmaster DNS hostmaster email
     * @param int $dns_ttl Default TTL value
     * @param list<string> $vacatedIds Ids of records the same write removes first; they no longer conflict
     * @param list<string> $storedContents Stored content of this type the write replaces; keeping one passes the type lists
     *
     * @return ValidationResult Returns ValidationResult with validated data or error messages
     */
    public function validateRecord(
        int|string $rid,
        int $zid,
        string $type,
        string $content,
        string $name,
        ?int $prio,
        ?int $ttl,
        string $dns_hostmaster,
        int $dns_ttl,
        array $vacatedIds = [],
        array $storedContents = []
    ): ValidationResult {
        $zone = $this->domainRepository->getDomainNameById($zid);
        if (!$zone) {
            return ValidationResult::failure(_('Unable to find domain with the given ID.'));
        }

        if (!$this->validatorRegistry->isKnownType($type)) {
            return ValidationResult::failure(_('Invalid record type.'));
        }
        // The lists narrow the type picker, so a crafted save must not get past them; a stored
        // record that keeps its content may still change TTL, priority or state after the list narrowed
        if (!$this->validatorRegistry->isAllowedByTypeLists($type, $zone) && !self::keepsStoredContent($type, $content, $storedContents)) {
            return ValidationResult::failure(_('Invalid record type.'));
        }
        if (!$this->validatorRegistry->isTypeSupportedByServer($type)) {
            return ValidationResult::failure(sprintf(_('The connected PowerDNS version cannot load %s records.'), $type));
        }

        // Content is stored and exported untrimmed, so a raw line break would split a zone file line.
        // C1 controls and bytes that are not UTF-8 are refused with the C0 range.
        if (preg_match('/[\x00-\x1F\x7F-\x{9F}]/u', $content) !== 0) {
            return ValidationResult::failure(_('Invalid characters in content field.'));
        }

        // Get the appropriate validator for this record type
        $validator = $this->validatorRegistry->getValidator($type);

        // Perform common validation for all record types
        $cnameValidator = $this->validatorRegistry->getValidator(RecordType::CNAME);
        if ($type != RecordType::CNAME && $cnameValidator instanceof CNAMERecordValidator) {
            $cnameResult = $cnameValidator->validateCnameExistence($name, $rid, $vacatedIds, $zid);
            if (!$cnameResult->isValid()) {
                return $cnameResult;
            }
        }

        // Check for DNS violations (like multiple CNAMEs with the same name)
        $violationResult = $this->dnsViolationValidator->validate($rid, $zid, $type, $name, $content, $vacatedIds);
        if (!$violationResult->isValid()) {
            return $violationResult;
        }

        // Perform validation using the appropriate validator
        if ($type === RecordType::CNAME) {
            // CNAME validator expects: $rid, $zone, $vacatedIds, $zid
            $validationResult = $validator->validate($content, $name, $prio, $ttl, $dns_ttl, $rid, $zone, $vacatedIds, $zid);
        } elseif ($type === RecordType::ALIAS) {
            // ALIAS validator expects: $rid, $zone, $vacatedIds, $zid
            $validationResult = $validator->validate($content, $name, $prio, $ttl, $dns_ttl, $rid, $zone, $vacatedIds, $zid);
        } elseif ($type === RecordType::SOA && $validator instanceof SOARecordValidator) {
            $validationResult = $validator->validateSoa($content, $name, $prio, $ttl, $dns_ttl, $dns_hostmaster, $zone);
        } else {
            // Other validators don't need additional parameters
            $validationResult = $validator->validate($content, $name, $prio, $ttl, $dns_ttl);
        }

        // If validation failed, return the errors
        if (!$validationResult->isValid()) {
            return $validationResult;
        }

        // Extract validated data
        $validatedData = $validationResult->getData();
        $content = $validatedData['content'];
        $name = $validatedData['name'];
        $prio = $validatedData['prio'];
        $ttl = $validatedData['ttl'];

        // Perform additional validation for specific record types
        if ($type === RecordType::NS || $type === RecordType::MX) {
            // For NS/MX, check that target is not a CNAME
            $aliasResult = $this->dnsCommonValidator->validateNonAliasTarget($content, $zid);
            if (!$aliasResult->isValid()) {
                return $aliasResult;
            }
        }

        // Other validators emit informational notes on every valid record; only the ALIAS ones are meant for users
        return ValidationResult::success([
            'content' => $content,
            'name' => $name,
            'prio' => $prio,
            'ttl' => $ttl
        ], $type === RecordType::ALIAS ? $validationResult->getWarnings() : []);
    }
}
