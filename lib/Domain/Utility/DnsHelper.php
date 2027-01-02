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
 *
 */

namespace Poweradmin\Domain\Utility;

/**
 * Static name helpers: reverse-zone detection, apex and in-zone tests, and stripping or restoring a zone suffix.
 */
class DnsHelper
{
    private const IPV4_REVERSE_ZONE_PATTERN = '/^(?:[\d\/]+\.){1,4}in-addr\.arpa$/i';
    private const IPV6_REVERSE_ZONE_PATTERN = '/^[0-9a-fA-F\/]+(?:\.[0-9a-fA-F\/]+)*\.ip6\.arpa$/i';

    /**
     * Tell whether a network can be derived from a reverse zone name.
     *
     * This is the strict test: the name must be a structured in-addr.arpa or
     * ip6.arpa name. It gates network derivation on the add-zone form via
     * resolveReverseZoneName(). For plain "is this a reverse zone at all"
     * classification use isReverseZoneName().
     */
    public static function isReverseZone(string $zoneName): bool
    {
        if (preg_match(self::IPV4_REVERSE_ZONE_PATTERN, $zoneName) === 1) {
            return true;
        }

        if (preg_match(self::IPV6_REVERSE_ZONE_PATTERN, $zoneName) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Tell whether a name belongs to the reverse-DNS namespace.
     *
     * This is the broad classification test: any name under in-addr.arpa or
     * ip6.arpa counts, including RFC 2317 classless names (e.g.
     * "0-25.2.0.192.in-addr.arpa") that the strict isReverseZone() rejects
     * because they carry no parsable network. Use this for listing, filtering
     * and "is this a reverse zone at all" decisions; use isReverseZone() only
     * when a network must be derived from the name.
     */
    public static function isReverseZoneName(string $name): bool
    {
        // A view variant "2.0.192.in-addr.arpa..internal" serves its apex name
        $name = strtolower(self::zoneApexName($name));

        return $name === 'in-addr.arpa'
            || $name === 'ip6.arpa'
            || str_ends_with($name, '.in-addr.arpa')
            || str_ends_with($name, '.ip6.arpa');
    }

    /**
     * Tell whether a record name falls within a zone: the zone apex itself or any
     * name under it. Comparison is case-insensitive and anchored on a label
     * boundary, so "testexample.com" is not treated as inside "example.com".
     *
     * Names are compared as given (no trailing-dot normalization); callers that
     * accept FQDN-dotted input must normalize it before matching.
     *
     * @param string $name Record name or hostname to test
     * @param string $zoneName Zone name
     * @return bool True if $name is the zone apex or a subdomain of the zone
     */
    public static function isWithinZone(string $name, string $zoneName): bool
    {
        // A view variant holds its records under its apex name; keep the caller's dot form
        if (self::isViewVariant($zoneName)) {
            $zoneName = self::zoneApexName($zoneName) . (str_ends_with($zoneName, '.') ? '.' : '');
        }

        $name = strtolower($name);
        $zoneName = strtolower($zoneName);

        return $name === $zoneName || str_ends_with($name, '.' . $zoneName);
    }

    /**
     * Check whether a record name is the zone apex.
     *
     * Comparison is case-insensitive and ignores a trailing dot on either side.
     *
     * @param string $recordName Record name (FQDN)
     * @param string $zoneName Zone name
     * @return bool True if the record name equals the zone apex
     */
    public static function isZoneApex(string $recordName, string $zoneName): bool
    {
        return strtolower(rtrim($recordName, '.')) === strtolower(self::zoneApexName($zoneName));
    }

    /**
     * Lowercased ancestor names of a zone, closest parent first, up to the
     * top-level label: sub.example.com gives example.com, then com.
     *
     * @return list<string>
     */
    public static function ancestorNames(string $zoneName): array
    {
        $labels = explode('.', strtolower(rtrim($zoneName, '.')));
        $ancestors = [];

        for ($i = 1, $count = count($labels); $i < $count; $i++) {
            $ancestors[] = implode('.', array_slice($labels, $i));
        }

        return $ancestors;
    }

    /**
     * The form PowerDNS stores in domains.catalog and matches members against:
     * lowercase, no trailing dot. Its lookup is an exact string match, so any
     * other spelling names a producer that is accepted and never published.
     */
    public static function canonicalZoneName(string $name): string
    {
        $trimmed = rtrim(trim($name), '.');

        return $trimmed === '' ? '' : strtolower($trimmed);
    }

    /**
     * The id PowerDNS gives a zone in API paths: every byte other than a letter, digit,
     * dot or hyphen becomes "=XX". Unlike %2F, it survives a proxy that decodes the path.
     *
     * @psalm-taint-escape file
     */
    public static function powerdnsZoneId(string $zoneName): string
    {
        // The root zone's id is "=2E"; a longer run of dots must not reach the URL as a ".." segment
        if ($zoneName !== '' && trim($zoneName, '.') === '') {
            return str_repeat('=2E', strlen($zoneName));
        }

        // A view variant's id has no trailing dot: PowerDNS rejects "example.com..internal."
        if (self::isViewVariant($zoneName)) {
            $zoneName = rtrim($zoneName, '.');
        }

        return preg_replace_callback(
            '/[^A-Za-z0-9.-]/',
            static fn(array $m): string => sprintf('=%02X', ord($m[0])),
            $zoneName
        ) ?? $zoneName;
    }

    /**
     * A PowerDNS 5 view variant ("example.com..internal"). Two dots in a row never occur
     * in a DNS name, so the form is unambiguous.
     */
    public static function isViewVariant(string $zoneName): bool
    {
        return str_contains(rtrim($zoneName, '.'), '..');
    }

    /**
     * The DNS name a zone serves, without the trailing dot. A view variant
     * "example.com..internal" holds its records under "example.com".
     */
    public static function zoneApexName(string $zoneName): string
    {
        $name = rtrim($zoneName, '.');
        $variantAt = strpos($name, '..');

        return $variantAt === false ? $name : substr($name, 0, $variantAt);
    }

    /**
     * Resolve user input on a reverse-zone form to a reverse zone name.
     *
     * Passes an already-valid reverse zone name through unchanged and converts
     * a network (e.g. 192.168.1.0/24, 2001:db8::/48) to its reverse zone name.
     * Returns null when the input is neither, so the caller can reject it
     * instead of silently creating a forward zone.
     *
     * Pass-through is gated on isReverseZone() (not a looser .arpa suffix)
     * because form input must be a canonical numeric reverse name or a parsable
     * network. RFC 2317 range-style names carry no network to derive and are
     * rejected here; the user enters the parent zone instead.
     */
    public static function resolveReverseZoneName(string $input): ?string
    {
        if (self::isReverseZone($input)) {
            return $input;
        }

        return IpHelper::networkToReverseZone($input);
    }

    public static function getSubDomainName(string $domain): string
    {
        $domainParts = explode('.', $domain);
        $domainPartsCount = count($domainParts);

        if ($domainPartsCount <= 2) {
            return $domain;
        }

        $domainNameParts = array_slice($domainParts, 0, $domainPartsCount - 2);
        return implode('.', $domainNameParts);
    }

    /**
     * Strip zone name from record name for display purposes
     *
     * @param string $recordName The full record name (FQDN)
     * @param string $zoneName The zone name to strip
     * @return string The hostname part without zone suffix, or '@' for zone apex
     */
    public static function stripZoneSuffix(string $recordName, string $zoneName): string
    {
        // Remove trailing dot if present (FQDN notation)
        $recordName = rtrim($recordName, '.');
        $zoneName = self::zoneApexName($zoneName);

        // If record name equals zone name (case-insensitive), it's the zone apex
        if (strcasecmp($recordName, $zoneName) === 0) {
            return '@';
        }

        // If record name ends with zone name preceded by a dot, strip it (case-insensitive)
        $suffix = '.' . $zoneName;
        $lowerRecordName = strtolower($recordName);
        $lowerSuffix = strtolower($suffix);

        if (str_ends_with($lowerRecordName, $lowerSuffix)) {
            return substr($recordName, 0, -strlen($suffix));
        }

        // Otherwise return as-is (shouldn't happen with valid records)
        return $recordName;
    }

    /**
     * Restore full record name from hostname and zone name
     *
     * @param string $hostname The hostname part (or '@' for zone apex)
     * @param string $zoneName The zone name
     * @return string The full record name (FQDN)
     */
    public static function restoreZoneSuffix(string $hostname, string $zoneName): string
    {
        // Strip one trailing dot (FQDN marker) only; repeated dots must reach validation and fail
        $hostname = str_ends_with($hostname, '.') ? substr($hostname, 0, -1) : $hostname;
        $zoneName = self::zoneApexName($zoneName);

        // Handle zone apex
        if ($hostname === '@' || $hostname === '') {
            return $zoneName;
        }

        // If hostname is already within the zone (case-insensitive), return as-is
        if (self::isWithinZone($hostname, $zoneName)) {
            return $hostname;
        }

        // Otherwise append zone name
        return $hostname . '.' . $zoneName;
    }
}
