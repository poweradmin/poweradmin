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

use Poweradmin\Domain\Model\RecordRow;
use Poweradmin\Domain\Model\RecordType;

/**
 * Generates standard BIND zone files from DNS records.
 * Output is compatible with Cloudflare import and pdnsutil load-zone.
 */
class BindZoneFileGenerator
{
    /** Prefix of the comment lines that carry a record's Poweradmin comment; the importer reads them back */
    public const COMMENT_MARKER = '; poweradmin-comment:';

    /** Prefix of the comment lines that carry a disabled record; the importer restores it as disabled */
    public const DISABLED_MARKER = '; poweradmin-disabled:';

    /** Header lines of every export; an export without a FORMAT_PREFIX line predates qualified ALIAS/SVCB/HTTPS/RP targets. */
    public const ZONE_HEADER = ';; Zone: ';
    public const EXPORTED_HEADER = ';; Exported:';

    /** Marks an export that writes ALIAS/SVCB/HTTPS/RP targets and the AFSDB hostname with a trailing dot. */
    public const FORMAT_PREFIX = ';; Format:';
    public const FORMAT_LINE = self::FORMAT_PREFIX . ' 2';

    /**
     * @param list<array<string, mixed>|RecordRow> $records The zone's records, as the listing returns them
     * @param bool $includeComments Write each record's comment as marker lines directly above it
     * @param bool $keepDisabled Write disabled records as marker lines instead of leaving them out
     * @return string The zone file, or '' when no record is left to write
     */
    public function generate(string $zoneName, array $records, bool $includeComments = false, bool $keepDisabled = false): string
    {
        // A zone file cannot mark a record disabled, so leave them out as PowerDNS's own export does
        if (!$keepDisabled) {
            $records = array_values(array_filter($records, fn(array|RecordRow $record): bool => !$this->isDisabled($record)));
        }
        if ($records === []) {
            return '';
        }

        $output = [];

        // Header comment
        $output[] = sprintf('%s%s.', self::ZONE_HEADER, $zoneName);
        $output[] = sprintf('%s %s', self::EXPORTED_HEADER, date('Y-m-d H:i:s'));
        $output[] = self::FORMAT_LINE;
        $output[] = ';;';

        // Find SOA record for default TTL
        $soaRecord = null;
        $defaultTtl = 86400;
        foreach ($records as $record) {
            if ($record['type'] === 'SOA') {
                $soaRecord = $record;
                $defaultTtl = (int)$record['ttl'];
                break;
            }
        }

        $output[] = sprintf('$ORIGIN %s.', $zoneName);
        $output[] = sprintf('$TTL %d', $defaultTtl);
        $output[] = '';

        // Group records by type for organized output
        $typeOrder = ['SOA', 'NS', 'MX', 'A', 'AAAA', 'CNAME', 'TXT', 'SRV', 'CAA'];
        $grouped = [];
        $otherRecords = [];

        foreach ($records as $record) {
            $type = $record['type'];
            if (in_array($type, $typeOrder, true)) {
                $grouped[$type][] = $record;
            } else {
                $otherRecords[] = $record;
            }
        }

        // Output records in order
        foreach ($typeOrder as $type) {
            if (!isset($grouped[$type])) {
                continue;
            }

            $output[] = sprintf('; %s Records', $type);
            foreach ($grouped[$type] as $record) {
                array_push($output, ...$this->commentLines($record, $includeComments));
                $output[] = $this->recordLine($record, $zoneName);
            }
            $output[] = '';
        }

        // Output remaining records
        if (!empty($otherRecords)) {
            $output[] = '; Other Records';
            foreach ($otherRecords as $record) {
                array_push($output, ...$this->commentLines($record, $includeComments));
                $output[] = $this->recordLine($record, $zoneName);
            }
            $output[] = '';
        }

        return implode("\n", $output) . "\n";
    }

    /**
     * RecordRow carries a bool; a raw row may hold the database's 0/1 or PostgreSQL's t/f.
     *
     * @param array<string, mixed>|RecordRow $record
     */
    private function isDisabled(array|RecordRow $record): bool
    {
        return in_array($record['disabled'] ?? false, [true, 1, '1', 't', 'true'], true);
    }

    /**
     * One marker line per line of the comment, so no comment text can start a zone file line of its own.
     *
     * @param array<string, mixed>|RecordRow $record
     * @return list<string>
     */
    private function commentLines(array|RecordRow $record, bool $includeComments): array
    {
        $comment = $includeComments ? (string)($record['comment'] ?? '') : '';
        if (trim($comment) === '') {
            return [];
        }

        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $comment));
        return array_map(static fn(string $line): string => $line === '' ? self::COMMENT_MARKER : self::COMMENT_MARKER . ' ' . $line, $lines);
    }

    /**
     * Only a disabled record that survived the filter in generate() gets here with the flag set.
     *
     * @param array<string, mixed>|RecordRow $record
     */
    private function recordLine(array|RecordRow $record, string $zoneName): string
    {
        $line = $this->formatRecord($record, $zoneName);
        return $this->isDisabled($record) ? self::DISABLED_MARKER . ' ' . $line : $line;
    }

    /**
     * @param array<string, mixed>|RecordRow $record
     */
    private function formatRecord(array|RecordRow $record, string $zoneName): string
    {
        $name = $record['name'];
        $ttl = (int)$record['ttl'];
        $type = $record['type'];
        $content = $record['content'];
        $prio = isset($record['prio']) ? (int)$record['prio'] : 0;

        // Make name a FQDN with trailing dot
        if (!str_ends_with($name, '.')) {
            $name .= '.';
        }

        // Format content based on type
        $formattedContent = $this->formatContent($type, $content, $prio, $zoneName);

        return sprintf('%s %d IN %s %s', $name, $ttl, $type, $formattedContent);
    }

    private function formatContent(string $type, string $content, int $prio, string $zoneName): string
    {
        switch ($type) {
            case 'MX':
                $target = $this->ensureTrailingDot($content);
                return sprintf('%d %s', $prio, $target);

            case 'SRV':
                // PowerDNS stores SRV as "weight port target" with priority separate
                $parts = preg_split('/\s+/', $content);
                if (count($parts) >= 3) {
                    $target = $this->ensureTrailingDot($parts[2]);
                    return sprintf('%d %s %s %s', $prio, $parts[0], $parts[1], $target);
                }
                return sprintf('%d %s', $prio, $content);

            case 'NS':
            case 'CNAME':
            case 'PTR':
            case 'DNAME':
                return $this->ensureTrailingDot($content);

            case 'SOA':
                $parts = preg_split('/\s+/', $content);
                if (count($parts) >= 7) {
                    $parts[0] = $this->ensureTrailingDot($parts[0]);
                    $parts[1] = $this->ensureTrailingDot($parts[1]);
                    return implode(' ', $parts);
                }
                return $content;

            case 'NAPTR':
                $content = $this->foldLineBreaks($content);
                // The quoted fields may hold spaces, so only the last field, the replacement, is touched
                if (preg_match('/^((?:\S+\s+){4}.*\s)([^\s"]+)\s*$/s', $content, $match)) {
                    return $match[1] . $this->ensureTrailingDot($match[2]);
                }
                return $content;

            case 'ALIAS':
                return $this->ensureTrailingDot($content);

            case 'MR':
                // Generic RFC 3597 content (\# <length> <hex>) holds no name
                return str_starts_with($content, '\\#') ? $content : $this->ensureTrailingDot($content);

            case 'AFSDB':
            case 'KX':
                // An older row kept the subtype or preference only in prio
                $parts = preg_split('/\s+/', RecordType::contentWithPreference($type, $content, $prio));
                if (count($parts) === 2) {
                    return $parts[0] . ' ' . $this->ensureTrailingDot($parts[1]);
                }
                return $content;

            case 'SVCB':
            case 'HTTPS':
                $content = $this->foldLineBreaks($content);
                // Quoted parameter values may hold spaces, so everything after the target stays as stored
                if (preg_match('/^(\S+\s+)(\S+)(.*)$/s', $content, $match)) {
                    return $match[1] . $this->ensureTrailingDot($match[2]) . $match[3];
                }
                return $content;

            case 'LP':
                $parts = preg_split('/\s+/', $content);
                return count($parts) === 2 ? $parts[0] . ' ' . $this->ensureTrailingDot($parts[1]) : $content;

            case 'RP':
            case 'MINFO':
                $parts = preg_split('/\s+/', $content);
                if (count($parts) === 2) {
                    return $this->ensureTrailingDot($parts[0]) . ' ' . $this->ensureTrailingDot($parts[1]);
                }
                return $content;

            default:
                return $content;
        }
    }

    /**
     * A row written outside Poweradmin may hold a line break, which would split the record in the file.
     */
    private function foldLineBreaks(string $content): string
    {
        return str_replace(["\r\n", "\r", "\n"], ' ', $content);
    }

    private function ensureTrailingDot(string $name): string
    {
        if ($name === '' || $name === '.') {
            return '.';
        }
        return str_ends_with($name, '.') ? $name : $name . '.';
    }
}
