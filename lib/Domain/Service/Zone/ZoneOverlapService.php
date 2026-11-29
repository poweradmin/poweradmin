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

namespace Poweradmin\Domain\Service\Zone;

use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneOwnershipRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Utility\DnsHelper;

/**
 * Blocks creating a zone that overlaps an existing zone owned by another user.
 * The most-specific zone wins in PowerDNS, so an overlapping zone shadows the
 * other owner's data. Covers forward and reverse zones.
 */
class ZoneOverlapService
{
    private DomainRepositoryInterface $zones;
    private ConfigurationInterface $config;
    private PermissionService $permissionService;
    private ?ZoneOwnershipRepositoryInterface $ownership;

    /**
     * @param ZoneOwnershipRepositoryInterface|null $ownership Lets ownerless view variants be ignored; null counts every variant
     */
    public function __construct(
        DomainRepositoryInterface $zones,
        ConfigurationInterface $config,
        PermissionService $permissionService,
        ?ZoneOwnershipRepositoryInterface $ownership = null
    ) {
        $this->ownership = $ownership;
        $this->zones = $zones;
        $this->config = $config;
        $this->permissionService = $permissionService;
    }

    /**
     * Return the existing zone (owned by another user) that the new zone would
     * overlap as parent or child, or null when creation is allowed. Gated on
     * dns.parent_zone_ownership_check; ueberusers are exempt. Ownership is
     * evaluated for the acting user - the potential overrider.
     */
    public function findConflictingZone(string $zoneName, int $userId): ?string
    {
        if (!$this->config->get('dns', 'parent_zone_ownership_check', true)) {
            return null;
        }

        if ($this->permissionService->isAdmin($userId)) {
            return null;
        }

        $zoneName = DnsHelper::zoneApexName($zoneName);

        return $this->findConflictingAncestor($zoneName, $userId)
            ?? $this->findConflictingDescendant($zoneName, $userId);
    }

    /**
     * Closest ancestor zone owned by another user. Owning it is legitimate
     * sub-delegation; anyone else means the new zone would override it.
     */
    private function findConflictingAncestor(string $zoneName, int $userId): ?string
    {
        // A hosted root zone '.' is the last ancestor of every other name
        if ($this->normalizeName($zoneName) === '') {
            return null;
        }
        $ancestors = [...DnsHelper::ancestorNames($zoneName), '.'];

        // Key by the normalized apex so a case-insensitive DB collation returning a
        // mixed-case row, or a view variant ("name..view"), still matches the ancestor
        // lookup. A name can have several stored zones, one per view.
        $existing = [];
        foreach ($this->zones->findZoneIdsByNames($ancestors) as $name => $id) {
            $apex = $name === '.' ? '.' : $this->normalizeName(DnsHelper::zoneApexName((string)$name));
            $existing[$apex][] = ['name' => (string)$name, 'id' => $id];
        }

        // Closest-first. An ownerless variant is ignored and an owned-by-another row refuses;
        // only an exact-name row ends the walk, so variant-only levels continue upward.
        foreach ($ancestors as $name) {
            if (!isset($existing[$name])) {
                continue;
            }
            $hasBaseZone = false;
            foreach ($existing[$name] as $row) {
                $isVariant = DnsHelper::isViewVariant($row['name']);
                if ($isVariant && $this->ownership !== null && !$this->ownership->zoneHasOwner($row['id'])) {
                    continue;
                }
                if (!$this->permissionService->userOwnsZone($userId, $row['id'])) {
                    return $name;
                }
                $hasBaseZone = $hasBaseZone || !$isVariant;
            }
            if ($hasBaseZone) {
                return null;
            }
        }

        return null;
    }

    /**
     * First descendant zone under the new zone owned by another user. The user's
     * own descendant zones are legitimate.
     */
    private function findConflictingDescendant(string $zoneName, int $userId): ?string
    {
        $suffix = '.' . $this->normalizeName($zoneName);
        foreach ($this->zones->findZonesUnder($this->normalizeName($zoneName)) as $zone) {
            // A view name containing dots can end in the suffix without the zone being under it
            if (!str_ends_with($this->normalizeName(DnsHelper::zoneApexName($zone['name'])), $suffix)) {
                continue;
            }
            if (DnsHelper::isViewVariant($zone['name']) && $this->ownership !== null && !$this->ownership->zoneHasOwner($zone['id'])) {
                continue;
            }
            if (!$this->permissionService->userOwnsZone($userId, $zone['id'])) {
                return $zone['name'];
            }
        }

        return null;
    }

    private function normalizeName(string $name): string
    {
        return strtolower(rtrim($name, '.'));
    }
}
