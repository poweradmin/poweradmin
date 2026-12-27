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
 *
 */

namespace Poweradmin\Domain\Utility;

use Pdp\CannotProcessHost;
use Pdp\Rules;
use Pdp\Domain;

class DnsHelper
{
    private const IPV4_REVERSE_ZONE_PATTERN = '/^(?:[\d\/]+\.){1,4}in-addr\.arpa$/i';
    private const IPV6_REVERSE_ZONE_PATTERN = '/^[0-9a-fA-F\/]+(?:\.[0-9a-fA-F\/]+)*\.ip6\.arpa$/i';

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
     * The id PowerDNS gives a zone in API paths: every byte other than a letter, digit,
     * dot or hyphen becomes "=XX". Unlike %2F, it survives a proxy that decodes the path.
     */
    public static function powerdnsZoneId(string $zoneName): string
    {
        if ($zoneName === '.') {
            return '=2E';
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
     * Tell whether a record name falls within a zone: the zone apex itself or any
     * name under it. Comparison is case-insensitive and anchored on a label
     * boundary, so "testexample.com" is not treated as inside "example.com".
     *
     * Names are compared as given (no trailing-dot normalization); callers that
     * accept FQDN-dotted input must normalize it before matching.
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
     * Resolve user input on a reverse-zone form to a reverse zone name.
     *
     * Passes an already-valid reverse zone name through unchanged and converts
     * a network (e.g. 192.168.1.0/24, 2001:db8::/48) to its reverse zone name.
     * Returns null when the input is neither, so the caller can reject it
     * instead of silently creating a forward zone.
     *
     * Pass-through is gated on isReverseZone() (not a looser .arpa suffix) so
     * every accepted value is one the post-create redirect and zone lists also
     * classify as reverse. RFC 2317 range-style names fall outside that and are
     * rejected; the user enters the parent zone instead.
     */
    public static function resolveReverseZoneName(string $input): ?string
    {
        if (self::isReverseZone($input)) {
            return $input;
        }

        return IpHelper::networkToReverseZone($input);
    }

    /**
     * @throws CannotProcessHost
     */
    public static function getRegisteredDomain(string $domain): string
    {
        $rules = Rules::fromPath(__DIR__ . '/../../../data/public_suffix_list.dat');

        $domain = Domain::fromIDNA2008($domain);
        $result = $rules->resolve($domain);

        return $result->registrableDomain()->toString();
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
     * The hostmaster as SOA content stores it: "dns.admin@example.com" becomes "dns\.admin.example.com".
     * A value without "@" is already a DNS name and is returned unchanged.
     */
    public static function hostmasterName(string $hostmaster): string
    {
        if (!str_contains($hostmaster, '@')) {
            return $hostmaster;
        }
        [$local, $domain] = explode('@', $hostmaster, 2);

        return str_replace('.', '\\.', $local) . '.' . preg_replace('/\.$/D', '', $domain);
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
        // Remove trailing dot if present (FQDN notation)
        $hostname = rtrim($hostname, '.');
        $zoneName = self::zoneApexName($zoneName);

        // Handle zone apex
        if ($hostname === '@' || $hostname === '') {
            return $zoneName;
        }

        // If hostname already contains zone name (case-insensitive), return as-is
        $lowerHostname = strtolower($hostname);
        $lowerZoneName = strtolower($zoneName);

        if ($lowerHostname === $lowerZoneName || str_ends_with($lowerHostname, '.' . $lowerZoneName)) {
            return $hostname;
        }

        // Otherwise append zone name
        return $hostname . '.' . $zoneName;
    }
}
