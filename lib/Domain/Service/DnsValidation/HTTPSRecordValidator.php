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

use Closure;
use Poweradmin\Domain\Service\Dns\DnsFormatter;
use Poweradmin\Domain\Service\Validation\RecordField;
use Poweradmin\Domain\Service\Validation\ValidationResult;

/**
 * HTTPS record validator
 *
 * Validates HTTPS records according to:
 * - RFC 9460: Service Binding and Parameter Specification via the DNS (DNS SVCB and HTTPS Resource Records)
 *
 * HTTPS records have the same format as SVCB but are specifically for HTTPS services.
 * Format: <priority> <target> [param1=value1 param2=value2 ...]
 */
class HTTPSRecordValidator implements DnsRecordValidatorInterface
{
    private HostnameValidator $hostnameValidator;
    private TTLValidator $ttlValidator;
    /** @var (Closure(string): bool)|null */
    private ?Closure $svcParamSupported;

    /**
     * @param (Closure(string): bool)|null $svcParamSupported Whether the connected PowerDNS knows a parameter name
     */
    public function __construct(HostnameValidator $hostnameValidator, ?Closure $svcParamSupported = null)
    {
        $this->hostnameValidator = $hostnameValidator;
        $this->ttlValidator = new TTLValidator();
        $this->svcParamSupported = $svcParamSupported;
    }

    /**
     * Validates HTTPS record content
     *
     * @param string $content The content of the HTTPS record (priority target [key=value...])
     * @param string $name The name of the record
     * @param mixed $prio The priority (unused for HTTPS records, priority is part of content)
     * @param int|string|null $ttl The TTL value
     * @param int $defaultTTL The default TTL to use if not specified
     * @param mixed ...$args Additional validator-specific parameters
     *
     * @return ValidationResult Validation result with data or errors
     */
    public function validate(string $content, string $name, mixed $prio, $ttl, int $defaultTTL, ...$args): ValidationResult
    {
        // Validate hostname/name
        $hostnameResult = $this->hostnameValidator->validate($name, true);
        if (!$hostnameResult->isValid()) {
            return $hostnameResult->withField(RecordField::NAME);
        }
        $hostnameData = $hostnameResult->getData();
        $name = $hostnameData['hostname'];

        // Validate content
        $contentResult = $this->validateHTTPSContent($content);
        if (!$contentResult->isValid()) {
            return $contentResult;
        }

        // Validate TTL
        $ttlResult = $this->ttlValidator->validate($ttl, $defaultTTL);
        if (!$ttlResult->isValid()) {
            return $ttlResult;
        }
        $ttlData = $ttlResult->getData();
        $validatedTtl = is_array($ttlData) && isset($ttlData['ttl']) ? $ttlData['ttl'] : $ttlData;

        // Check if priority was provided separately (it shouldn't be for HTTPS records)
        if (!empty($prio) && $prio != 0) {
            return ValidationResult::failure(_('Priority field should not be used for HTTPS records as priority is part of the content.'));
        }

        // Priority and port are stored as plain digits, as the validation read them
        $content = preg_replace_callback('/^\s*(\d+)/', fn($m): string => (string)(int)$m[1], $content);
        $content = preg_replace('/(\s)(port)=0+(?=\d)/i', '$1$2=', $content);

        return ValidationResult::success([
            'content' => DnsFormatter::quoteEch('HTTPS', $content),
            'name' => $name,
            'prio' => 0, // Priority is included in the content for HTTPS records
            'ttl' => $validatedTtl
        ]);
    }

    /**
     * Validates HTTPS record content according to RFC 9460
     * Format: <priority> <target> [key=value...]
     *
     * The record has two modes (RFC 9460 Section 2.4.1):
     * - Alias Mode (priority = 0): Points to another SVCB or HTTPS record
     * - Service Mode (priority > 0): Provides connection information for the service
     *
     * @param string $content The content to validate
     * @return ValidationResult Validation result with success or error message
     */
    private function validateHTTPSContent(string $content): ValidationResult
    {
        // Split the content into parts
        $parts = preg_split('/\s+/', trim($content), 3);

        // Must have at least priority and target
        if (count($parts) < 2) {
            return ValidationResult::failure(_('HTTPS record must contain at least priority and target values.'));
        }

        [$priority, $target] = $parts;

        // Validate priority (must be a number between 0 and 65535)
        if (!ctype_digit($priority) || (int)$priority > 65535) {
            return ValidationResult::failure(_('HTTPS record priority must be a number between 0 and 65535.'));
        }

        $priorityValue = (int)$priority;

        // Validate target (must be either "." or a valid hostname)
        if ($target !== ".") {
            $targetResult = $this->hostnameValidator->validate($target, true);
            if (!$targetResult->isValid()) {
                return ValidationResult::failure(_('HTTPS record target must be either "." or a valid fully-qualified domain name.'));
            }
        }

        // RFC 9460 Section 2.4.1:
        // - AliasMode (priority=0): Directs clients to other SVCB/HTTPS records
        // - ServiceMode (priority>0): Contains connection information

        // PowerDNS cannot load an AliasMode record that carries parameters
        if ($priorityValue === 0 && count($parts) > 2 && trim($parts[2]) !== '') {
            return ValidationResult::failure(_('In Alias Mode (priority = 0), no SvcParams are allowed.'));
        }

        // If there are key-value parameters, validate them
        if (count($parts) > 2) {
            $params = $parts[2];

            // Basic check for parameter format
            $paramsResult = $this->validateHTTPSParams($params);
            if (!$paramsResult->isValid()) {
                return $paramsResult;
            }
        }

        return ValidationResult::success(true);
    }

    /**
     * Validate HTTPS parameters according to RFC 9460
     *
     * @param string $params The parameter string to validate
     * @return ValidationResult Validation result with success or error message
     */
    private function validateHTTPSParams(string $params): ValidationResult
    {
        // Split the params string by space
        $paramsList = preg_split('/\s+/', trim($params));

        // Define valid parameter keys according to RFC 9460 section 7
        $validKeys = [
            'alpn' => true,            // 1: Alt-Svc Alternative Protocol Negotiation
            'no-default-alpn' => true, // 2: No support for default protocol
            'port' => true,            // 3: Port for alternative endpoint
            'ipv4hint' => true,        // 4: IPv4 address hints
            'ech' => true,             // 5: Encrypted ClientHello
            'ipv6hint' => true,        // 6: IPv6 address hints
            'dohpath' => true,         // 7: DNS over HTTPS path template
            'ohttp' => true,           // 8: Oblivious HTTP gateway
            'tls-supported-groups' => true, // 9: TLS key exchange groups
            'mandatory' => true        // 9: Parameters that must be understood (RFC 9460 Section 8)
        ];

        // Track which parameters have been seen
        $seenParams = [];
        $mandatoryParams = [];

        foreach ($paramsList as $param) {
            // key=value, except the flag keys PowerDNS only reads bare
            if (!preg_match('/^([a-zA-Z0-9_-]+)(=(.*))?$/', $param, $matches)) {
                return ValidationResult::failure(_('HTTPS record parameters must be in key=value format separated by spaces.'));
            }

            $key = strtolower($matches[1]);
            $value = $matches[3] ?? '';
            $hasEquals = isset($matches[2]) && $matches[2] !== '';
            if (in_array($key, ['no-default-alpn', 'ohttp'], true) === $hasEquals) {
                if (!$hasEquals) {
                    return ValidationResult::failure(_('HTTPS record parameters must be in key=value format separated by spaces.'));
                }
                return ValidationResult::failure(sprintf(_('The %s parameter is written without a value or "=".'), $key));
            }

            // Check if the parameter key is allowed
            // PowerDNS cannot load a record with a key it does not know
            if (preg_match('/^key[0-6]$/', $key)) {
                return ValidationResult::failure(sprintf(_('Use the parameter name instead of "%s".'), $key));
            }
            if (!isset($validKeys[$key]) && !SVCBRecordValidator::isGenericKey($key)) {
                return ValidationResult::failure(sprintf(_('Unknown HTTPS parameter key: "%s". See RFC 9460 for valid keys.'), $key));
            }
            if ($this->svcParamSupported !== null && !($this->svcParamSupported)($key)) {
                return ValidationResult::failure(sprintf(_('The connected PowerDNS version cannot load the %s parameter.'), $key));
            }

            // Check for duplicate keys (not allowed as per RFC)
            if (isset($seenParams[$key])) {
                return ValidationResult::failure(sprintf(_('Duplicate HTTPS parameter key: "%s". Each key can only appear once.'), $key));
            }
            $seenParams[$key] = true;

            // Track mandatory parameters
            if ($key === 'mandatory') {
                $mandatoryParams = explode(',', $value);
            }

            // Validate specific parameters according to their format
            switch ($key) {
                case 'alpn':
                    // ALPN values should be a comma-separated list of protocol identifiers
                    if (!preg_match('/^[a-zA-Z0-9,_-]+$/', $value) || !self::alpnEntriesValid($value)) {
                        return ValidationResult::failure(_('ALPN value must be a comma-separated list of protocol identifiers.'));
                    }
                    break;

                case 'port':
                    // Must be a valid port number (1-65535)
                    if (!ctype_digit($value) || (int)$value < 1 || (int)$value > 65535) {
                        return ValidationResult::failure(_('Port value must be a number between 1 and 65535.'));
                    }
                    break;

                case 'ipv4hint':
                    // Must be valid IPv4 addresses separated by commas
                    $ipValidator = new IPAddressValidator();
                    $ipAddresses = explode(',', $value);
                    foreach ($ipAddresses as $ip) {
                        if (!$ipValidator->isValidIPv4(trim($ip))) {
                            return ValidationResult::failure(sprintf(_('Invalid IPv4 address in ipv4hint: "%s".'), $ip));
                        }
                    }
                    break;

                case 'ipv6hint':
                    // Must be valid IPv6 addresses separated by commas
                    $ipValidator = new IPAddressValidator();
                    $ipAddresses = explode(',', $value);
                    foreach ($ipAddresses as $ip) {
                        if (!$ipValidator->isValidIPv6(trim($ip))) {
                            return ValidationResult::failure(sprintf(_('Invalid IPv6 address in ipv6hint: "%s".'), $ip));
                        }
                    }
                    break;

                case 'dohpath':
                    // DNS over HTTPS path should start with a slash and contain valid URL path characters
                    if (!str_starts_with($value, '/')) {
                        return ValidationResult::failure(_('DoH path must start with a forward slash (/).'));
                    }
                    break;

                case 'ech':
                    if (!SVCBRecordValidator::isBase64($value)) {
                        return ValidationResult::failure(_('The ech value must be base64 encoded.'));
                    }
                    break;

                case 'tls-supported-groups':
                    if (!SVCBRecordValidator::isUint16List($value)) {
                        return ValidationResult::failure(_('The tls-supported-groups value must be a comma-separated list of numbers between 0 and 65535.'));
                    }
                    break;
            }
        }

        // Verify all mandatory parameters are present
        foreach ($mandatoryParams as $mandatoryParam) {
            $param = strtolower(trim($mandatoryParam));
            if ($param === 'mandatory') {
                return ValidationResult::failure(_('The mandatory parameter cannot list itself.'));
            }
            if ($param === '' || !isset($seenParams[$param])) {
                return ValidationResult::failure(sprintf(
                    _('Parameter "%s" is marked as mandatory but not included in the record.'),
                    $param
                ));
            }
        }

        return ValidationResult::success(true);
    }

    /**
     * PowerDNS refuses an empty alpn entry and one longer than 255 bytes.
     */
    private static function alpnEntriesValid(string $value): bool
    {
        foreach (explode(',', $value) as $entry) {
            if ($entry === '' || strlen($entry) > 255) {
                return false;
            }
        }
        return true;
    }
}
