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

namespace Poweradmin\Module\ZoneImportExport\Service;

use LengthException;
use Poweradmin\Domain\Service\Dns\BindZoneFileGenerator;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\DnsIdnService;

/**
 * Parses BIND zone file text into records, handling $ORIGIN, $TTL and multi-line values.
 *
 * Parses standard BIND zone file format (RFC 1035) with Cloudflare extensions.
 * Informed by PowerDNS ZoneParserTNG patterns.
 */
final class BindZoneFileParser
{
    /** ctype_space() and \s also match byte 0xA0 on macOS, which is part of letters such as "à" in UTF-8 */
    private const WHITESPACE = " \t\n\r\v\f";

    /** Marks a relative name kept because the file had no $ORIGIN; resolveKeptName() qualifies it. */
    public const KEPT_RELATIVE = '.@';

    private const KNOWN_TYPES = [
        'A', 'AAAA', 'AFSDB', 'ALIAS', 'APL', 'BRID', 'CAA', 'CDNSKEY', 'CDS',
        'CERT', 'CNAME', 'CSYNC', 'DHCID', 'DLV', 'DNAME', 'DNSKEY', 'DS',
        'EUI48', 'EUI64', 'HHIT', 'HINFO', 'HTTPS', 'IPSECKEY', 'KEY', 'KX',
        'L32', 'L64', 'LOC', 'LP', 'LUA', 'MINFO', 'MR', 'MX', 'NAPTR', 'NID',
        'NS', 'NSEC', 'NSEC3', 'NSEC3PARAM', 'OPENPGPKEY', 'PTR', 'RESINFO',
        'RKEY', 'RP', 'RRSIG', 'SMIMEA', 'SOA', 'SPF', 'SRV', 'SSHFP', 'SVCB',
        'TKEY', 'TLSA', 'TSIG', 'TXT', 'URI', 'WALLET', 'ZONEMD',
    ];

    // Fits the comments.comment column on every supported database
    private const MAX_COMMENT_BYTES = 65535;

    private const MAX_NAME_LENGTH = 253;

    // Largest TTL PowerDNS accepts (signed 32-bit)
    private const MAX_TTL = 2147483647;

    private int $autoTtlValue;
    private int $cappedTtls = 0;
    private bool $legacyExport = false;

    public function __construct(int $autoTtlValue = 300)
    {
        $this->autoTtlValue = $autoTtlValue;
    }

    /** The origin is appended to every relative name, so an overlong one multiplies across the file. */
    private static function assertOriginLength(string $origin, int $lineNum): void
    {
        if (strlen($origin) > self::MAX_NAME_LENGTH) {
            throw new LengthException(sprintf('Line %d: $ORIGIN is longer than %d characters', $lineNum + 1, self::MAX_NAME_LENGTH));
        }
    }

    /** @throws LengthException when an $ORIGIN is too long to be a DNS name */
    public function parse(string $content): ParsedZoneFile
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        // A lone CR ends a line only in a file without any LF; elsewhere it is a stray character
        $lines = explode(str_contains($content, "\n") ? "\n" : "\r", str_replace("\r\n", "\n", $content));
        $this->legacyExport = $this->isLegacyExport($lines);
        $lines = $this->joinMultilineRecords($lines);

        $origin = null;
        $fullOrigins = [];
        $defaultTtl = 86400;
        $records = [];
        $warnings = [];
        $previousName = null;
        $isRootZone = false;
        $pendingComment = null;

        foreach ($lines as $lineNum => $line) {
            $commentLine = $this->markerCommentLine($line, BindZoneFileGenerator::COMMENT_MARKER);
            if ($commentLine !== null) {
                $pendingComment = $pendingComment === null ? $commentLine : $pendingComment . "\n" . $commentLine;
                continue;
            }

            $disabledLine = $this->markerCommentLine($line, BindZoneFileGenerator::DISABLED_MARKER);
            $line = $this->stripComment($disabledLine ?? $line);
            // A marker line skips joinMultilineRecords(), so one-line grouping is stripped here
            if ($disabledLine !== null && $this->hasParenOutsideQuotes($line, '(') && $this->hasParenOutsideQuotes($line, ')')) {
                $line = $this->stripParensOutsideQuotes($line);
            }
            $trimmed = trim($line);

            // A disabled marker always holds a record line, so a blank or directive one fails as a malformed record
            if ($disabledLine === null && ($trimmed === '' || $trimmed[0] === ';')) {
                // The export writes markers directly above their record, so anything in between orphans them
                if ($pendingComment !== null) {
                    $warnings[] = sprintf('Line %d: Poweradmin comment not followed by a record, skipped', $lineNum + 1);
                    $pendingComment = null;
                }
                continue;
            }

            // Handle directives
            if ($disabledLine === null && $trimmed[0] === '$') {
                $parts = preg_split('/[' . self::WHITESPACE . ']+/', $trimmed);
                $directive = strtoupper($parts[0]);

                if ($pendingComment !== null) {
                    $warnings[] = sprintf('Line %d: Poweradmin comment not followed by a record, skipped', $lineNum + 1);
                    $pendingComment = null;
                }

                if ($directive === '$ORIGIN') {
                    $stated = $parts[1] ?? null;
                    if ($stated !== null && $origin !== null && self::isRelativeOrigin($stated, $origin, $fullOrigins)) {
                        // A branch of the zone, so the zone keeps its name
                        $origin = $stated . '.' . $origin;
                        self::assertOriginLength($origin, $lineNum);
                        continue;
                    }
                    $origin = $stated === null ? null : rtrim($stated, '.');
                    self::assertOriginLength((string)$origin, $lineNum);
                    if ($origin !== null && $origin !== '') {
                        $fullOrigins[] = $origin;
                    }
                    continue;
                }

                if ($directive === '$TTL') {
                    $cappedBefore = $this->cappedTtls;
                    $defaultTtl = isset($parts[1]) ? $this->parseTtl($parts[1]) : 86400;
                    if ($this->cappedTtls > $cappedBefore) {
                        $warnings[] = sprintf('Line %d: TTL is too large, capped at %d', $lineNum + 1, self::MAX_TTL);
                    }
                    continue;
                }

                // Skip unsupported directives ($GENERATE, $INCLUDE)
                $warnings[] = sprintf('Line %d: Unsupported directive "%s", skipped', $lineNum + 1, $directive);
                continue;
            }

            // Parse record line
            $cappedBefore = $this->cappedTtls;
            $parsed = $this->parseRecordLine($line, $origin, $defaultTtl, $previousName);
            if ($parsed !== null && $this->cappedTtls > $cappedBefore) {
                $warnings[] = sprintf('Line %d: TTL is too large, capped at %d', $lineNum + 1, self::MAX_TTL);
            }
            if ($parsed === null) {
                $warnings[] = sprintf('Line %d: Could not parse record, skipped', $lineNum + 1);
                $pendingComment = null;
                // Indented lines below still belong to the owner this line named
                if ($line !== '' && $line[0] !== ' ' && $line[0] !== "\t") {
                    $previousName = $this->ownerName(self::splitTokens($line)[0] ?? '', $origin);
                }
                continue;
            }

            if ($pendingComment !== null && strlen($pendingComment) > self::MAX_COMMENT_BYTES) {
                $warnings[] = sprintf('Line %d: Poweradmin comment is too long, skipped', $lineNum + 1);
            } elseif ($pendingComment !== null && preg_match('//u', $pendingComment) !== 1) {
                $warnings[] = sprintf('Line %d: Poweradmin comment is not valid UTF-8, skipped', $lineNum + 1);
            } elseif ($pendingComment !== null) {
                $parsed->comment = $pendingComment;
            }
            $pendingComment = null;
            $parsed->disabled = $disabledLine !== null;

            // Map Cloudflare TTL=1 (auto) to configured default
            if ($parsed->ttl === 1) {
                $parsed->ttl = $this->autoTtlValue;
            }

            $previousName = $parsed->name;
            $isRootZone = $isRootZone || ($parsed->type === 'SOA' && $parsed->name === '' && $origin === '');
            $records[] = $parsed;
        }

        if ($pendingComment !== null) {
            $warnings[] = 'Poweradmin comment at the end of the file is not followed by a record, skipped';
        }

        $zoneOrigin = self::viewVariantOrigin($fullOrigins) ?? self::soaOwner($records, $fullOrigins);
        // The root zone has no name to suggest, and its records would give a wrong guess
        if ($zoneOrigin === null && !$isRootZone) {
            $zoneOrigin = self::topOrigin($fullOrigins) ?? $this->inferOrigin($records);
        }

        return new ParsedZoneFile($zoneOrigin, $defaultTtl, $records, $warnings);
    }

    /**
     * An export of a view variant (example.com..internal) names it only in $ORIGIN; its SOA owner is example.com.
     *
     * @param list<string> $fullOrigins
     */
    private static function viewVariantOrigin(array $fullOrigins): ?string
    {
        foreach ($fullOrigins as $origin) {
            if (DnsHelper::isViewVariant($origin)) {
                return $origin;
            }
        }

        return null;
    }

    /**
     * The SOA sits at the zone apex, so its owner names the zone whatever $ORIGIN lines the file has.
     *
     * @param ParsedRecord[] $records
     * @param list<string> $fullOrigins
     */
    private static function soaOwner(array $records, array $fullOrigins): ?string
    {
        // An owner that lost its trailing dot repeats the origin (example.com.example.com)
        $doubled = array_map(static fn(string $origin): string => strtolower($origin . '.' . $origin), $fullOrigins);

        foreach ($records as $record) {
            $name = rtrim($record->name, '.');
            if ($record->type === 'SOA' && $name !== '' && $name !== '@' && !str_ends_with($name, self::KEPT_RELATIVE) && !in_array(strtolower($name), $doubled, true)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The first full $ORIGIN, or a parent of it stated later. A bare TLD is no parent zone.
     *
     * @param list<string> $fullOrigins
     */
    private static function topOrigin(array $fullOrigins): ?string
    {
        $top = $fullOrigins[0] ?? null;
        foreach ($fullOrigins as $origin) {
            if (str_contains($origin, '.') && str_ends_with(strtolower((string)$top), '.' . strtolower($origin))) {
                $top = $origin;
            }
        }

        return $top;
    }

    /**
     * Infer zone origin from record names when no $ORIGIN directive is present.
     *
     * Finds the longest common suffix of all record FQDNs. For example,
     * records like a.example.com, b.example.com → inferred origin: example.com.
     *
     * @param ParsedRecord[] $records
     */
    public function inferOrigin(array $records): ?string
    {
        $names = array_unique(array_map(fn($r) => rtrim($r->name, '.'), $records));
        // Only consider names with at least 2 labels (contain a dot) that the file qualified
        $names = array_values(array_filter($names, fn($n) => $n !== '' && str_contains($n, '.') && !str_ends_with($n, self::KEPT_RELATIVE)));

        if (empty($names)) {
            return null;
        }

        // Split each name into labels and reverse for prefix comparison
        $reversedLabelSets = array_map(
            fn($n) => array_reverse(explode('.', strtolower($n))),
            $names
        );

        // Find the longest common prefix of reversed label arrays
        $common = $reversedLabelSets[0];
        $setCount = count($reversedLabelSets);
        for ($i = 1; $i < $setCount; $i++) {
            $newCommon = [];
            $currentSet = $reversedLabelSets[$i];
            $limit = min(count($common), count($currentSet));
            for ($j = 0; $j < $limit; $j++) {
                /** @psalm-suppress InvalidArrayOffset */
                if ($common[$j] === $currentSet[$j]) {
                    $newCommon[] = $common[$j];
                } else {
                    break;
                }
            }
            $common = $newCommon;
            if (empty($common)) {
                return null;
            }
        }

        // Need at least 2 labels for a valid zone name (e.g., example.com)
        if (count($common) < 2) {
            return null;
        }

        $suffix = implode('.', array_reverse($common));

        // If all unique names are identical (e.g., all records at example.com),
        // the suffix IS the zone apex
        if (count($names) === 1) {
            return $suffix;
        }

        return $suffix;
    }

    /**
     * Join multi-line records (parenthesized).
     *
     * @param string[] $lines
     * @return string[]
     */
    private function joinMultilineRecords(array $lines): array
    {
        $result = [];
        $buffer = '';
        $inParens = false;

        foreach ($lines as $line) {
            $stripped = $this->stripComment($line);

            if ($inParens) {
                $buffer .= ' ' . trim($stripped);
                if ($this->hasParenOutsideQuotes($stripped, ')')) {
                    $inParens = false;
                    $buffer = $this->stripParensOutsideQuotes($buffer);
                    $result[] = $buffer;
                    $buffer = '';
                }
            } else {
                $opens = $this->hasParenOutsideQuotes($stripped, '(');
                $closes = $this->hasParenOutsideQuotes($stripped, ')');
                if ($opens && !$closes) {
                    $inParens = true;
                    $buffer = $stripped;
                } elseif ($opens) {
                    // Grouping on one line: "@ SOA ns1 hostmaster ( 1 7200 3600 1209600 3600 )"
                    $result[] = $this->stripParensOutsideQuotes($stripped);
                } else {
                    $result[] = $line;
                }
            }
        }

        // Handle unclosed parens
        if ($buffer !== '') {
            $result[] = self::luaScriptOffset($buffer) !== null
                ? $this->stripParensOutsideQuotes($buffer)
                : str_replace(['(', ')'], '', $buffer);
        }

        return $result;
    }

    /**
     * The text after one of the marker prefixes the zone file export writes, or null for any other line.
     * Exactly one space after the marker is part of the format, so leading spaces of the text survive.
     */
    private function markerCommentLine(string $line, string $marker): ?string
    {
        $line = ltrim($line, " \t");
        if (!str_starts_with($line, $marker)) {
            return null;
        }

        $text = rtrim(substr($line, strlen($marker)), "\r");
        return str_starts_with($text, ' ') ? substr($text, 1) : $text;
    }

    /**
     * Strip comments from a line, respecting quoted strings.
     */
    private function stripComment(string $line): string
    {
        $inQuote = false;
        $len = strlen($line);
        for ($i = 0; $i < $len; $i++) {
            $char = $line[$i];
            if ($char === '\\') {
                $i++;
            } elseif ($char === '"') {
                $inQuote = !$inQuote;
            } elseif ($char === ';' && !$inQuote) {
                return substr($line, 0, $i);
            }
        }
        return $line;
    }

    /**
     * Whether the line holds the given parenthesis outside quoted strings.
     */
    private function hasParenOutsideQuotes(string $line, string $paren): bool
    {
        $inQuote = false;
        $len = strlen($line);
        for ($i = 0; $i < $len; $i++) {
            $char = $line[$i];
            if ($char === '\\') {
                $i++;
            } elseif ($char === '"') {
                $inQuote = !$inQuote;
            } elseif ($char === $paren && !$inQuote) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an $ORIGIN value extends the current origin. One without the trailing dot that names
     * a parent of it, or an origin already stated in full or a name under that, is a full name.
     *
     * @param list<string> $fullOrigins
     */
    private static function isRelativeOrigin(string $stated, string $origin, array $fullOrigins): bool
    {
        if ($origin === '' || str_ends_with($stated, '.') || str_ends_with('.' . strtolower($origin), '.' . strtolower($stated))) {
            return false;
        }

        foreach ($fullOrigins as $full) {
            if (str_ends_with('.' . strtolower($stated), '.' . strtolower($full))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Split on whitespace outside quoted strings; the quotes stay in the tokens.
     *
     * @return list<string>
     */
    private static function splitTokens(string $line): array
    {
        $tokens = [];
        $token = '';
        $inQuote = false;
        $len = strlen($line);
        for ($i = 0; $i < $len; $i++) {
            $char = $line[$i];
            if (!$inQuote && strspn($char, self::WHITESPACE) > 0) {
                if ($token !== '') {
                    $tokens[] = $token;
                    $token = '';
                }
                continue;
            }
            // Record validation refuses these raw, and SPF and CAA values also in escaped form
            if ($inQuote && preg_match('/\G\\\\?[\t\f\x0B\r]/', $line, $match, 0, $i)) {
                $token .= ' ';
                $i += strlen($match[0]) - 1;
                continue;
            }
            if ($char === '\\' && $i + 1 < $len && ($inQuote || strspn($line[$i + 1], self::WHITESPACE) === 0)) {
                $token .= $char . $line[++$i];
                continue;
            }
            if ($char === '"') {
                $inQuote = !$inQuote;
            }
            $token .= $char;
        }
        if ($token !== '') {
            $tokens[] = $token;
        }

        return $tokens;
    }

    private function parseRecordLine(string $line, ?string $origin, int $defaultTtl, ?string $previousName): ?ParsedRecord
    {
        // Leading whitespace means reuse previous name
        $hasLeadingWhitespace = $line !== '' && ($line[0] === ' ' || $line[0] === "\t");
        $tokens = self::splitTokens($line);

        if (count($tokens) < 2) {
            return null;
        }

        $pos = 0;

        // Determine record name
        if ($hasLeadingWhitespace) {
            $name = $previousName ?? ($origin ? $origin . '.' : '');
        } else {
            $name = $this->ownerName($tokens[$pos], $origin);
            $pos++;
        }

        // Parse optional TTL and class (can be in either order)
        $ttl = null;
        $foundClass = false;
        $type = null;

        // Look for TTL and/or class before the record type
        for ($i = 0; $i < 2 && ($pos + $i) < count($tokens); $i++) {
            /** @psalm-suppress InvalidArrayOffset */
            $token = $tokens[$pos];

            if (!$foundClass && strtoupper($token) === 'IN') {
                $foundClass = true;
                $pos++;
                continue;
            }

            if ($ttl === null && $this->isTtlValue($token)) {
                $ttl = $this->parseTtl($token);
                $pos++;
                continue;
            }

            break;
        }

        if ($ttl === null) {
            $ttl = $defaultTtl;
        }

        // Next token should be the record type
        if ($pos >= count($tokens)) {
            return null;
        }

        /** @psalm-suppress InvalidArrayOffset */
        $type = strtoupper($tokens[$pos]);
        $pos++;

        if (!in_array($type, self::KNOWN_TYPES, true)) {
            return null;
        }

        // Remaining tokens are rdata
        $rdataTokens = array_slice($tokens, $pos);
        if (empty($rdataTokens)) {
            return null;
        }

        // Parse type-specific content
        return $this->buildRecord($name, $ttl, $type, $rdataTokens, $origin);
    }

    private function buildRecord(string $name, int $ttl, string $type, array $rdataTokens, ?string $origin): ?ParsedRecord
    {
        $priority = 0;

        switch ($type) {
            case 'MX':
                if (count($rdataTokens) < 2) {
                    return null;
                }
                $priority = (int)$rdataTokens[0];
                $target = $this->makeAbsolute($rdataTokens[1], $origin);
                $content = $target;
                break;

            case 'KX':
                // PowerDNS reads the KX preference from the content
                if (count($rdataTokens) < 2) {
                    return null;
                }
                $content = $rdataTokens[0] . ' ' . $this->makeAbsolute($rdataTokens[1], $origin);
                break;

            case 'SRV':
                if (count($rdataTokens) < 4) {
                    return null;
                }
                $priority = (int)$rdataTokens[0];
                $weight = $rdataTokens[1];
                $port = $rdataTokens[2];
                $target = $this->makeAbsolute($rdataTokens[3], $origin);
                $content = "$weight $port $target";
                break;

            case 'SOA':
                if (count($rdataTokens) < 7) {
                    return null;
                }
                $mname = $this->makeAbsolute($rdataTokens[0], $origin);
                $rname = $this->makeAbsolute($rdataTokens[1], $origin);
                $content = sprintf(
                    '%s %s %s %s %s %s %s',
                    $mname,
                    $rname,
                    $rdataTokens[2],
                    $rdataTokens[3],
                    $rdataTokens[4],
                    $rdataTokens[5],
                    $rdataTokens[6]
                );
                break;

            case 'NS':
            case 'CNAME':
            case 'PTR':
            case 'DNAME':
                $content = $this->makeAbsolute($rdataTokens[0], $origin);
                break;

            case 'AFSDB':
                // PowerDNS reads the subtype from the content; older exports wrote the hostname alone
                if (count($rdataTokens) >= 2) {
                    $hostname = $this->legacyExport ? $rdataTokens[1] : $this->makeAbsolute($rdataTokens[1], $origin);
                    $content = $rdataTokens[0] . ' ' . ($hostname === '.' ? $hostname : rtrim($hostname, '.'));
                } else {
                    $hostname = $this->legacyExport ? $rdataTokens[0] : $this->makeAbsolute($rdataTokens[0], $origin);
                    $content = '1 ' . $hostname;
                }
                break;

            case 'TXT':
            case 'SPF':
                $content = $this->parseTxtRdata($rdataTokens);
                break;

            case 'RESINFO':
            case 'WALLET':
                // Generic RFC 3597 content is not a list of strings
                $content = ($rdataTokens[0] ?? '') === '\\#' ? implode(' ', $rdataTokens) : $this->parseTxtRdata($rdataTokens);
                break;

            case 'CAA':
                if (count($rdataTokens) < 3) {
                    return null;
                }
                $flags = $rdataTokens[0];
                $tag = $rdataTokens[1];
                $value = implode(' ', array_slice($rdataTokens, 2));
                $content = "$flags $tag $value";
                break;

            case 'NAPTR':
                if (count($rdataTokens) < 6) {
                    return null;
                }
                $replacement = $this->makeAbsolute($rdataTokens[5], $origin);
                $parts = array_slice($rdataTokens, 0, 5);
                $parts[] = $replacement;
                $content = implode(' ', $parts);
                break;

            case 'ALIAS':
                // Older Poweradmin exports wrote these targets as stored, full names without the dot
                if ($this->legacyExport) {
                    $content = implode(' ', $rdataTokens);
                    break;
                }
                if ($rdataTokens === []) {
                    return null;
                }
                $content = $this->makeAbsoluteTarget($rdataTokens[0], $origin);
                break;

            case 'SVCB':
            case 'HTTPS':
                if (!$this->legacyExport && count($rdataTokens) >= 2) {
                    $rdataTokens[1] = $this->makeAbsoluteTarget($rdataTokens[1], $origin, true);
                }
                $content = implode(' ', $rdataTokens);
                break;

            case 'RP':
                if (!$this->legacyExport && count($rdataTokens) >= 2) {
                    $rdataTokens[0] = $this->makeAbsoluteTarget($rdataTokens[0], $origin, true);
                    $rdataTokens[1] = $this->makeAbsoluteTarget($rdataTokens[1], $origin, true);
                }
                $content = implode(' ', $rdataTokens);
                break;

            // The count checks leave generic RFC 3597 content (\# <length> <hex>) as written
            case 'LP':
                if (!$this->legacyExport && count($rdataTokens) === 2) {
                    $rdataTokens[1] = $this->makeAbsoluteTarget($rdataTokens[1], $origin, true);
                }
                $content = implode(' ', $rdataTokens);
                break;

            case 'MR':
                if (!$this->legacyExport && count($rdataTokens) === 1) {
                    $rdataTokens[0] = $this->makeAbsoluteTarget($rdataTokens[0], $origin, true);
                }
                $content = implode(' ', $rdataTokens);
                break;

            case 'MINFO':
                // Without the dots, unlike RP; the API backend adds them back when it writes
                if (!$this->legacyExport && count($rdataTokens) === 2) {
                    $rdataTokens[0] = $this->makeAbsolute($rdataTokens[0], $origin);
                    $rdataTokens[1] = $this->makeAbsolute($rdataTokens[1], $origin);
                }
                $content = implode(' ', $rdataTokens);
                break;

            default:
                $content = implode(' ', $rdataTokens);
                break;
        }

        return new ParsedRecord($name, $ttl, $type, $content, $priority);
    }

    /**
     * Parse concatenated TXT rdata tokens, handling quoted strings.
     */
    private function parseTxtRdata(array $tokens): string
    {
        $raw = implode(' ', $tokens);
        $parts = [];
        $len = strlen($raw);
        $i = 0;

        while ($i < $len) {
            // Skip whitespace
            while ($i < $len && ($raw[$i] === ' ' || $raw[$i] === "\t")) {
                $i++;
            }

            if ($i >= $len) {
                break;
            }

            if ($raw[$i] === '"') {
                // Quoted string
                $i++;
                $part = '';
                while ($i < $len && $raw[$i] !== '"') {
                    if ($raw[$i] === '\\' && ($i + 1) < $len) {
                        $part .= $raw[$i] . $raw[$i + 1];
                        $i += 2;
                    } else {
                        $part .= $raw[$i];
                        $i++;
                    }
                }
                $parts[] = '"' . $part . '"';
                if ($i < $len) {
                    $i++; // skip closing quote
                }
            } else {
                // Unquoted token
                $part = '';
                while ($i < $len && $raw[$i] !== ' ' && $raw[$i] !== "\t") {
                    $part .= $raw[$i];
                    $i++;
                }
                $parts[] = '"' . $part . '"';
            }
        }

        return implode(' ', $parts);
    }

    /**
     * Resolve the names kept relative in the name fields of record content (the file had no
     * $ORIGIN) against the zone name. Free-text types are returned unchanged.
     */
    public static function resolveKeptOrigin(string $type, string $content, string $zoneName): string
    {
        $positions = match (strtoupper($type)) {
            'MX', 'NS', 'CNAME', 'PTR', 'DNAME' => [0],
            'AFSDB', 'KX' => [1],
            'SRV' => [2],
            'SOA' => [0, 1],
            'NAPTR' => [5],
            'ALIAS' => [0],
            'SVCB', 'HTTPS', 'LP' => [1],
            'RP', 'MINFO' => [0, 1],
            'MR' => [0],
            default => [],
        };
        if ($positions === [] || !str_contains($content, '@')) {
            return $content;
        }

        $dotted = in_array(strtoupper($type), ['SVCB', 'HTTPS', 'RP', 'LP', 'MR'], true);
        $tokens = self::splitTokens($content);
        foreach ($positions as $i) {
            if (isset($tokens[$i])) {
                $resolved = self::resolveKeptName($tokens[$i], $zoneName);
                // These types are stored with the dot, as the parser writes a qualified name for them
                if ($dotted && $resolved !== $tokens[$i] && !str_ends_with($resolved, '.')) {
                    $resolved .= '.';
                }
                $tokens[$i] = $resolved;
            }
        }

        return implode(' ', $tokens);
    }

    /**
     * Whether two contents of an SVCB, HTTPS, RP, LP, MINFO or MR record differ at most in the trailing dots of
     * their names: a stored row may hold them in either form, while the import writes one.
     */
    public static function sameButNameDots(string $type, string $content, string $stored): bool
    {
        $positions = match (strtoupper($type)) {
            'SVCB', 'HTTPS', 'LP' => [1],
            'RP', 'MINFO' => [0, 1],
            'MR' => [0],
            default => null,
        };
        if ($positions === null) {
            return false;
        }
        $undot = static function (string $value) use ($positions): string {
            $tokens = self::splitTokens($value);
            foreach ($positions as $i) {
                if (isset($tokens[$i]) && $tokens[$i] !== '.') {
                    $tokens[$i] = rtrim($tokens[$i], '.');
                }
            }
            return implode(' ', $tokens);
        };

        return $undot($content) === $undot($stored);
    }

    /**
     * Qualify a name kept relative because the file had no $ORIGIN: "@" becomes the zone
     * name and "mail.@" becomes "mail.<zone>". Any other name is returned unchanged.
     */
    public static function resolveKeptName(string $name, string $zoneName): string
    {
        if ($name !== '@' && !str_ends_with($name, self::KEPT_RELATIVE)) {
            return $name;
        }

        // A view variant (example.com..internal) holds its records under its apex, as owners do
        $origin = DnsHelper::zoneApexName($zoneName);
        if ($name === '@') {
            return $origin === '' ? '.' : $origin;
        }

        $relative = substr($name, 0, -strlen(self::KEPT_RELATIVE));
        // A full name written without the trailing dot already names the zone
        // Compared as punycode: record content keeps UTF-8 names while the zone name is stored encoded
        $ascii = strtolower(DnsIdnService::toPunycode($relative));
        $apex = strtolower($origin);
        if ($origin === '' || $ascii === $apex || str_ends_with($ascii, '.' . $apex)) {
            return $relative;
        }

        return $relative . '.' . $origin;
    }

    private function ownerName(string $token, ?string $origin): string
    {
        // The root owns records under the empty name
        return match ($token) {
            '@' => $origin ?? '',
            '.' => '',
            default => $this->makeAbsolute($token, $origin),
        };
    }

    /**
     * Make a name fully qualified, without the trailing dot for PowerDNS storage. The root stays ".".
     */
    private function makeAbsolute(string $name, ?string $origin): string
    {
        if ($name === '') {
            return $origin ?? '';
        }

        // @ means the origin; without one it stays for resolveKeptName() at import
        if ($name === '@') {
            return $origin === '' ? '.' : $origin ?? $name;
        }

        if ($name === '.') {
            return $name;
        }

        // Already fully qualified
        if (str_ends_with($name, '.')) {
            return rtrim($name, '.');
        }

        // Relative name - append origin; without one it is marked for resolveKeptName() at import
        if ($origin !== null) {
            return $name . '.' . $origin;
        }

        return $name . self::KEPT_RELATIVE;
    }

    /**
     * Whether the leading comment block is a Poweradmin export header written before FORMAT_LINE existed.
     * Those wrote ALIAS, SVCB, HTTPS and RP targets and the AFSDB hostname as stored, without the dot.
     *
     * @param string[] $lines
     */
    private function isLegacyExport(array $lines): bool
    {
        $zone = false;
        $exported = false;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if ($line[0] !== ';') {
                break;
            }
            if (str_starts_with($line, BindZoneFileGenerator::FORMAT_PREFIX)) {
                return false;
            }
            // Cloudflare also writes ";; Exported:", under ";; Domain:" instead of ";; Zone: "
            $zone = $zone || str_starts_with($line, BindZoneFileGenerator::ZONE_HEADER);
            $exported = $exported || str_starts_with($line, BindZoneFileGenerator::EXPORTED_HEADER);
        }

        return $zone && $exported;
    }

    /**
     * Like makeAbsolute(), but the root name "." stays "." (SVCB service mode, RP with no TXT name).
     * With $keepDot a qualified name ends in a dot: the stored form of RP and MR, and of SVCB, HTTPS and LP in API mode.
     */
    private function makeAbsoluteTarget(string $name, ?string $origin, bool $keepDot = false): string
    {
        if ($name === '.' || ($keepDot && str_ends_with($name, '.'))) {
            return $name;
        }
        $absolute = $this->makeAbsolute($name, $origin);
        $kept = $absolute === '@' || str_ends_with($absolute, self::KEPT_RELATIVE);

        // An empty origin ($ORIGIN .) already leaves the name ending in a dot
        return $keepDot && !$kept && !str_ends_with($absolute, '.') ? $absolute . '.' : $absolute;
    }

    /**
     * Strip grouping parentheses outside quoted strings (multiline syntax markers); those of an unquoted LUA script stay.
     */
    private function stripParensOutsideQuotes(string $line): string
    {
        $scriptOffset = self::luaScriptOffset($line);
        $result = '';
        $inQuote = false;
        $grouping = 0;
        $script = 0;
        $len = strlen($line);
        for ($i = 0; $i < $len; $i++) {
            $char = $line[$i];
            if ($char === '\\' && ($i + 1) < $len) {
                $result .= $char . $line[++$i];
            } elseif ($char === '"') {
                $inQuote = !$inQuote;
                $result .= $char;
            } elseif ($char === '(' && !$inQuote && $scriptOffset !== null && $i >= $scriptOffset) {
                $script++;
                $result .= $char;
            } elseif ($char === ')' && !$inQuote && $scriptOffset !== null && $i >= $scriptOffset && ($script > 0 || $grouping === 0)) {
                $script = max(0, $script - 1);
                $result .= $char;
            } elseif (($char === '(' || $char === ')') && !$inQuote) {
                $grouping = $char === '(' ? $grouping + 1 : max(0, $grouping - 1);
                // A grouping paren separates tokens, so foo(bar) does not fuse into foobar
                $result .= ' ';
            } else {
                $result .= $char;
            }
        }

        return $result;
    }

    /**
     * Where the unquoted script of a LUA record line starts, or null when the line has none.
     */
    private static function luaScriptOffset(string $line): ?int
    {
        if (stripos($line, 'LUA') === false) {
            return null;
        }

        $gap = '[()' . self::WHITESPACE . ']';
        // Only a space or tab leaves the owner out, and a backslash does not escape whitespace, as in parseRecordLine()
        $owner = '(?:(?=[ \t])|(?:[^()"\\\\' . self::WHITESPACE . ']|\\\\[^' . self::WHITESPACE . '])++)';
        $ttlOrClass = '(?:' . $gap . '++(?:IN|\d+(?:[smhdwy]\d*)*)(?=' . $gap . ')){0,2}+';
        $recordType = '(?:(?:' . implode('|', self::KNOWN_TYPES) . ')(?=[()"' . self::WHITESPACE . ']|$)' . $gap . '*+)?+';
        $quoted = '(?:"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"' . $gap . '*+)*+';
        // Generic RFC 3597 content (\# <length> <hex>) is not a script
        $script = '(?!\\\\#)([^()"' . self::WHITESPACE . '])';
        $pattern = '/^' . $owner . $ttlOrClass . $gap . '++LUA' . $gap . '++' . $recordType . $quoted . $script . '/is';

        return preg_match($pattern, $line, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[1][1] : null;
    }

    private function isTtlValue(string $token): bool
    {
        return (bool)preg_match('/^\d+(?:[smhdwy]\d*)*$/i', $token);
    }

    /**
     * Parse TTL value with optional time suffix.
     * Supports: s (seconds), m (minutes), h (hours), d (days), w (weeks), y (years)
     */
    public function parseTtl(string $value): int
    {
        $value = strtolower(trim($value));

        if (is_numeric($value)) {
            if ((float)$value > self::MAX_TTL) {
                $this->cappedTtls++;
                return self::MAX_TTL;
            }

            return (int)$value;
        }

        $total = 0;
        $current = '';
        $multipliers = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800, 'y' => 31536000];

        for ($i = 0; $i < strlen($value); $i++) {
            $char = $value[$i];

            if (ctype_digit($char)) {
                $current .= $char;
            } else {
                if (isset($multipliers[$char])) {
                    $total += $this->capTtl($current, $multipliers[$char]);
                }
                $current = '';
            }
            if ($total > self::MAX_TTL) {
                $this->cappedTtls++;
                return self::MAX_TTL;
            }
        }

        // Handle trailing number without suffix
        $total += $this->capTtl($current, 1);

        if ($total > self::MAX_TTL) {
            $this->cappedTtls++;
            return self::MAX_TTL;
        }

        return $total;
    }

    /**
     * Digits times a unit as an int, held at the TTL ceiling so the arithmetic never reaches float.
     */
    private function capTtl(string $digits, int $multiplier): int
    {
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return 0;
        }
        if (strlen($digits) > 10 || (int)$digits > intdiv(self::MAX_TTL, $multiplier) + 1) {
            $this->cappedTtls++;
            return self::MAX_TTL;
        }

        return (int)$digits * $multiplier;
    }
}
