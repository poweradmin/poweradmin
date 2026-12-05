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

namespace Poweradmin\Domain\Model;

use Poweradmin\Domain\Model\PdnsCapabilities;

/**
 * PowerDNS DNSSEC algorithm names, the subset offered for new keys, and version-gating against the server.
 */
final class DnssecAlgorithmName
{
    public const RSAMD5 = 'rsamd5';
    public const DH = 'dh';
    public const DSA = 'dsa';
    public const ECC = 'ecc';
    public const RSASHA1 = 'rsasha1';
    public const RSASHA1_NSEC3_SHA1 = 'rsasha1-nsec3-sha1';
    public const RSASHA256 = 'rsasha256';
    public const RSASHA512 = 'rsasha512';
    public const GOST = 'gost';
    public const ECDSA256 = 'ecdsa256';
    public const ECDSA384 = 'ecdsa384';
    public const ED25519 = 'ed25519';
    public const ED448 = 'ed448';

    public const ALGORITHM_NAMES = [
        self::RSAMD5 => 'RSAMD5',
        self::DH => 'DH',
        self::DSA => 'DSA',
        self::ECC => 'ECC',
        self::RSASHA1 => 'RSASHA1',
        self::RSASHA1_NSEC3_SHA1 => 'RSASHA1-NSEC3-SHA1',
        self::RSASHA256 => 'RSASHA256',
        self::RSASHA512 => 'RSASHA512',
        self::GOST => 'ECC-GOST',
        self::ECDSA256 => 'ECDSAP256SHA256',
        self::ECDSA384 => 'ECDSAP384SHA384',
        self::ED25519 => 'ED25519',
        self::ED448 => 'ED448',
    ];

    /**
     * Algorithms the Poweradmin DNSSEC flows accept on creation/import. The
     * obsolete ones in ALGORITHM_NAMES (RSAMD5, DH, DSA, ECC, GOST) are
     * rejected by modern PowerDNS builds and would only frustrate users.
     */
    public const SUPPORTED_ALGORITHMS = [
        self::RSASHA1,
        self::RSASHA1_NSEC3_SHA1,
        self::RSASHA256,
        self::RSASHA512,
        self::ECDSA256,
        self::ECDSA384,
        self::ED25519,
        self::ED448,
    ];

    /**
     * Algorithms still accepted for compatibility but flagged on the forms: RFC 9904
     * marks them NOT RECOMMENDED for signing and NIST SP 800-81r3 table 1 omits them.
     */
    public const NOT_RECOMMENDED_ALGORITHMS = [
        self::RSASHA1,
        self::RSASHA1_NSEC3_SHA1,
        self::RSASHA512,
    ];

    /** RSA sizes below this are accepted but not recommended (SP 800-81r3, RFC 8624). */
    public const RECOMMENDED_RSA_BITS = 2048;

    /**
     * Key sizes each supported algorithm accepts. The curve algorithms have one
     * fixed size; RSA is capped at 2048 because larger keys bloat responses.
     */
    public const ALGORITHM_BITS = [
        self::RSASHA1 => [1024, 2048],
        self::RSASHA1_NSEC3_SHA1 => [1024, 2048],
        self::RSASHA256 => [1024, 2048],
        self::RSASHA512 => [1024, 2048],
        self::ECDSA256 => [256],
        self::ECDSA384 => [384],
        self::ED25519 => [256],
        self::ED448 => [456],
    ];

    /**
     * Algorithms that only became available from a particular PowerDNS
     * release. Anything not listed here has been supported for as long as
     * the API has existed, so we don't gate it.
     */
    private const ALGORITHM_MIN_VERSION = [
        self::ED448 => '4.5.0',
    ];

    /**
     * Algorithm IDs the connected server is expected to accept. Algorithms
     * with a min PowerDNS version are dropped when the connected server is
     * too old (or its version cannot be confirmed). Pass null for $caps to
     * skip version filtering.
     *
     * @return array<int, string>
     */
    public static function getSupportedAlgorithmsForCapabilities(?PdnsCapabilities $caps): array
    {
        if ($caps === null) {
            return self::SUPPORTED_ALGORITHMS;
        }
        $out = [];
        foreach (self::SUPPORTED_ALGORITHMS as $alg) {
            $minVer = self::ALGORITHM_MIN_VERSION[$alg] ?? null;
            if ($minVer === null || $caps->isAtLeast($minVer)) {
                $out[] = $alg;
            }
        }
        return $out;
    }

    /**
     * algorithm => accepted key sizes, for the algorithms the connected server
     * offers, so the form's bit list and the server-side check share one source.
     *
     * @return array<string, array<int, int>>
     */
    public static function getAlgorithmBitsForCapabilities(?PdnsCapabilities $caps): array
    {
        $out = [];
        foreach (self::getSupportedAlgorithmsForCapabilities($caps) as $alg) {
            $out[$alg] = self::ALGORITHM_BITS[$alg];
        }
        return $out;
    }

    /**
     * The PowerDNS name of an algorithm number, for the algorithms offered for
     * new keys only; null for any other number.
     */
    public static function fromAlgorithmId(int $id): ?string
    {
        $displayName = DnssecAlgorithm::ALGORITHMS[$id] ?? null;
        foreach (self::SUPPORTED_ALGORITHMS as $alg) {
            if (self::ALGORITHM_NAMES[$alg] === $displayName) {
                return $alg;
            }
        }
        return null;
    }

    /**
     * id => display-name map for use in dropdowns. Mirrors
     * getSupportedAlgorithmsForCapabilities() so the dropdown and the
     * controller allowlist never drift.
     *
     * @return array<string, string>
     */
    public static function getSupportedAlgorithmNamesForCapabilities(?PdnsCapabilities $caps): array
    {
        $out = [];
        foreach (self::getSupportedAlgorithmsForCapabilities($caps) as $alg) {
            $out[$alg] = self::ALGORITHM_NAMES[$alg];
        }
        return $out;
    }

    /**
     * algorithm => sizes to suggest on the form: the largest accepted size for
     * RSA, the one fixed size for curve algorithms.
     *
     * @param array<string, array<int, int>> $algorithmBits
     * @return array<string, array<int, int>>
     */
    public static function recommendedBits(array $algorithmBits): array
    {
        $out = [];
        foreach ($algorithmBits as $alg => $sizes) {
            $out[$alg] = in_array(self::RECOMMENDED_RSA_BITS, $sizes, true) ? [self::RECOMMENDED_RSA_BITS] : $sizes;
        }
        return $out;
    }
}
