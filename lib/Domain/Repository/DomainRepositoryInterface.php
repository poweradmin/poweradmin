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

namespace Poweradmin\Domain\Repository;

use Poweradmin\Domain\Model\Constants;
use Poweradmin\Domain\Model\ZoneSummary;

/**
 * Lookups on the domains table; implemented for SQL and for the API backend mode.
 */
interface DomainRepositoryInterface
{
    /**
     * Check if Zone ID exists. Answered from the local database only (the
     * domains table, or the zones table in API backend mode); PowerDNS is not asked.
     *
     * @param int $zid Zone ID
     *
     * @return bool Whether a local row with this id exists
     */
    public function zoneIdExists(int $zid): bool;

    /**
     * Get Domain Name by domain ID
     *
     * @param int $id Domain ID
     *
     * @return string|null Domain name or null if not found
     */
    public function getDomainNameById(int $id): ?string;

    /**
     * Get Domain ID by name
     *
     * @param string $name Domain name
     *
     * @return int|null Domain ID or null if not found
     */
    public function getDomainIdByName(string $name): ?int;

    /**
     * Get the kind of a domain. In API backend mode a zones row without a cached kind
     * costs one round trip to PowerDNS.
     *
     * @param int $id Domain ID
     *
     * @return string One of the ZoneKind values (NATIVE, MASTER, SLAVE, PRODUCER, CONSUMER); NATIVE when unknown
     */
    public function getDomainType(int $id): string;

    /**
     * Get the master (primary) server stored for a domain, whatever its kind.
     * SLAVE and CONSUMER zones both replicate from one; callers that need SLAVE only check the type.
     * In API backend mode a zones row without a cached kind costs one round trip to PowerDNS.
     *
     * @param int $id Domain ID
     *
     * @return string|null Master server or null if none is stored
     */
    public function getDomainMaster(int $id): ?string;

    /**
     * Check if a domain is already existing. An invalid zone name never exists.
     *
     * @param string $domain Domain name
     * @return boolean true if existing, false if it doesn't exist.
     */
    public function domainExists(string $domain): bool;

    /**
     * Get Zones
     *
     * @param string $perm View Zone Permissions ['own','all','none']
     * @param int $userid Requesting User ID
     * @param string $letterstart Starting letters to match [default='all']
     * @param int $rowstart Start from row in set [default=0]
     * @param int $rowamount Max number of rows to fetch for this query when not 'all' [default=9999]
     * @param string $sortby Column to sort results by [default='name']
     * @param string $sortDirection Sort direction [default='ASC']
     *
     * @return array<string, ZoneSummary> Keyed by zone name (empty array if none found)
     */
    public function getZones(
        string $perm,
        int $userid = 0,
        string $letterstart = 'all',
        int $rowstart = 0,
        int $rowamount = Constants::DEFAULT_MAX_ROWS,
        string $sortby = 'name',
        string $sortDirection = 'ASC',
        bool $excludeReverse = false,
        ?bool $showSerial = null,
        ?bool $showTemplate = null,
        bool $includeHealth = true,
        bool $includeRecordCount = true
    ): array;

    /**
     * Get Zone details from Zone ID
     *
     * @param int $zid Zone ID
     * @return array array of zone details [type,name,master_ip,record_count], or [] when not found
     */
    public function getZoneInfoFromId(int $zid): array;

    /**
     * Get Zone(s) details from Zone IDs
     *
     * @param array $zones Zone IDs
     * @return array
     */
    public function getZoneInfoFromIds(array $zones): array;

    /**
     * Every zone as a picker entry, sorted by name, regardless of who owns it.
     *
     * @return list<array{id: int, name: string, type: string}>
     */
    public function listZoneNames(): array;

    /**
     * Get Best Matching in-addr.arpa Zone ID from Domain Name
     *
     * @param string $domain Domain name
     *
     * @return int Zone ID
     */
    public function getBestMatchingZoneIdFromName(string $domain): int;

    /**
     * Zone ids for the given lowercased names, matched case-insensitively. A view
     * variant ("example.com..internal") is returned for the name its apex spells.
     *
     * @param list<string> $names Lowercased zone names
     * @return array<string,int> Stored zone name => zone id, for the names that exist
     */
    public function findZoneIdsByNames(array $names): array;

    /**
     * Zones whose name ends in ".$suffix", matched case-insensitively and ordered by name.
     * View variants ("a.example.com..internal") are included; the caller filters on the apex.
     *
     * @param string $suffix Lowercased zone name without a trailing dot
     * @return list<array{id:int,name:string}>
     */
    public function findZonesUnder(string $suffix): array;
}
