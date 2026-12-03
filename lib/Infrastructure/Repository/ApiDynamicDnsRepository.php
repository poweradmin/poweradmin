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

namespace Poweradmin\Infrastructure\Repository;

use Closure;
use Poweradmin\Infrastructure\Database\SharedZoneIds;
use PDO;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\User;
use Poweradmin\Domain\Repository\DynamicDnsRepositoryInterface;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Port\BackendCapabilitiesInterface;
use Poweradmin\Domain\Port\RecordReadBackendInterface;
use Poweradmin\Domain\Port\RecordWriteBackendInterface;
use Poweradmin\Domain\Port\ZoneReadBackendInterface;
use Poweradmin\Domain\ValueObject\HostnameValue;
use Poweradmin\Domain\Database\CanonicalZoneSql;

/**
 * Dynamic DNS persistence for the API backend mode.
 */
final readonly class ApiDynamicDnsRepository implements DynamicDnsRepositoryInterface
{
    public function __construct(
        private PDO $db,
        private SOARecordManagerInterface $soaRecordManager,
        private RecordReadBackendInterface&RecordWriteBackendInterface&ZoneReadBackendInterface&BackendCapabilitiesInterface $backendProvider
    ) {
    }

    public function findUserByUsernameWithDynamicDnsPermissions(string $username): ?User
    {
        // DDNS auth needs an explicit zone_content_edit_* grant (own template or a group),
        // matching the web UI. Admin/ueberuser is intentionally not auto-authorized: DDNS
        // passwords sit in plaintext client configs, so use a scoped user - do not add a bypass.
        $query = $this->db->prepare("
            SELECT users.id, users.password, users.use_ldap
            FROM users
            WHERE users.username = :username
                AND users.active = 1
                AND (
                    EXISTS (
                        SELECT 1 FROM perm_templ_items pti
                        JOIN perm_items pi ON pi.id = pti.perm_id
                        WHERE pti.templ_id = users.perm_templ
                            AND pi.name IN ('" . Permission::PERM_ZONE_CONTENT_EDIT_OWN . "', '" . Permission::PERM_ZONE_CONTENT_EDIT_OWN_AS_CLIENT . "', '" . Permission::PERM_ZONE_CONTENT_EDIT_OTHERS . "')
                    )
                    OR EXISTS (
                        SELECT 1 FROM user_group_members ugm
                        JOIN user_groups ug ON ug.id = ugm.group_id
                        JOIN perm_templ_items pti ON pti.templ_id = ug.perm_templ
                        JOIN perm_items pi ON pi.id = pti.perm_id
                        WHERE ugm.user_id = users.id
                            AND pi.name IN ('" . Permission::PERM_ZONE_CONTENT_EDIT_OWN . "', '" . Permission::PERM_ZONE_CONTENT_EDIT_OWN_AS_CLIENT . "', '" . Permission::PERM_ZONE_CONTENT_EDIT_OTHERS . "')
                    )
                )
        ");

        $query->execute([':username' => $username]);
        $userData = $query->fetch(PDO::FETCH_ASSOC);

        if (!$userData) {
            return null;
        }

        return new User(
            (int)$userData['id'],
            $userData['password'],
            (bool)$userData['use_ldap']
        );
    }

    public function getUserZones(User $user): array
    {
        // SQL stays inside Poweradmin-native tables; zone names come from the API.
        // Edit permission is source-specific, stricter than the web (which unions the user's
        // and groups' templates): a zone is only returned when the template of the owner (the
        // user, or the owning group) grants zone_content_edit_*.
        $query = $this->db->prepare("
            SELECT DISTINCT " . CanonicalZoneSql::canonicalIdColumn('z', $this->backendProvider->allocatesZoneIdsLocally()) . " AS domain_id, 'user' AS source
            FROM zones z
            INNER JOIN users u ON u.id = z.owner
            WHERE z.owner = :user_id
                AND EXISTS (
                    SELECT 1 FROM perm_templ_items pti
                    JOIN perm_items pi ON pi.id = pti.perm_id
                    WHERE pti.templ_id = u.perm_templ
                        AND pi.name IN ('" . Permission::PERM_ZONE_CONTENT_EDIT_OWN . "', '" . Permission::PERM_ZONE_CONTENT_EDIT_OWN_AS_CLIENT . "', '" . Permission::PERM_ZONE_CONTENT_EDIT_OTHERS . "')
                )

            UNION

            SELECT DISTINCT zg.domain_id, 'group' AS source
            FROM zones_groups zg
            INNER JOIN user_group_members ugm ON ugm.group_id = zg.group_id
            INNER JOIN user_groups ug ON ug.id = zg.group_id
            WHERE ugm.user_id = :user_id2
                AND EXISTS (
                    SELECT 1 FROM perm_templ_items pti
                    JOIN perm_items pi ON pi.id = pti.perm_id
                    WHERE pti.templ_id = ug.perm_templ
                        AND pi.name IN ('" . Permission::PERM_ZONE_CONTENT_EDIT_OWN . "', '" . Permission::PERM_ZONE_CONTENT_EDIT_OWN_AS_CLIENT . "', '" . Permission::PERM_ZONE_CONTENT_EDIT_OTHERS . "')
                )
        ");
        $query->execute([
            ':user_id' => $user->getId(),
            ':user_id2' => $user->getId(),
        ]);

        $bySource = ['user' => [], 'group' => []];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $bySource[$row['source']][] = (int)$row['domain_id'];
        }
        // Group grants on a shared zone id are not honoured, so they never supply the edit right there
        $zoneIds = array_unique(array_merge(
            SharedZoneIds::filterOwned($this->db, $user->getId(), $bySource['user']),
            array_diff($bySource['group'], SharedZoneIds::sharedAmong($this->db, $bySource['group']))
        ));

        $zones = [];
        foreach ($zoneIds as $zoneId) {
            $name = $this->backendProvider->getZoneNameById($zoneId);
            if ($name !== null) {
                $zones[$zoneId] = $name;
            }
        }

        return $zones;
    }

    public function getZoneType(int $zoneId): ?string
    {
        // Read zone kind via the API; this repository never queries PowerDNS tables
        return $this->backendProvider->getZoneTypeById($zoneId) ?: null;
    }

    public function getDnsRecords(int $zoneId, HostnameValue $hostname, string $recordType): array
    {
        $allRecords = $this->backendProvider->getRecordsByName($zoneId, $hostname->getValue(), $recordType);
        $records = [];
        foreach ($allRecords as $r) {
            if (($r['name'] ?? '') === $hostname->getValue()) {
                $records[$r['content'] ?? ''] = $r['id'] ?? 0;
            }
        }
        return $records;
    }

    public function hasCnameRecord(int $zoneId, HostnameValue $hostname): bool
    {
        return $this->getDnsRecords($zoneId, $hostname, 'CNAME') !== [];
    }

    public function insertDnsRecord(int $zoneId, HostnameValue $hostname, string $recordType, string $content): int|string
    {
        $recordId = $this->backendProvider->addRecordGetId($zoneId, $hostname->getValue(), $recordType, $content, 60, 0);
        if ($recordId === null) {
            throw new \RuntimeException("Failed to add DNS record via API for zone $zoneId");
        }

        return $recordId;
    }

    public function deleteDnsRecord(int|string $recordId): void
    {
        $result = $this->backendProvider->deleteRecord($recordId);
        if (!$result) {
            throw new \RuntimeException("Failed to delete DNS record via API for record $recordId");
        }
    }

    public function updateSOASerial(int $zoneId): void
    {
        $this->soaRecordManager->updateSOASerial($zoneId);
    }

    public function atomically(Closure $work): mixed
    {
        return $work();
    }
}
