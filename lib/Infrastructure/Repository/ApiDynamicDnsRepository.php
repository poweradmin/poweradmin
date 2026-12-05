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

use PDO;
use Poweradmin\Domain\Model\User;
use Poweradmin\Domain\Repository\DynamicDnsRepositoryInterface;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\DnsRecord;
use Poweradmin\Domain\ValueObject\HostnameValue;
use Poweradmin\Infrastructure\Database\CanonicalZoneSql;

/**
 * API-backend dynamic DNS repository.
 * Uses PowerDNS REST API for DNS operations, Poweradmin DB for user/zone queries.
 */
class ApiDynamicDnsRepository implements DynamicDnsRepositoryInterface
{
    private PDO $db;
    private DnsRecord $dnsRecord;
    private DnsBackendProvider $backendProvider;

    public function __construct(PDO $db, DnsRecord $dnsRecord, DnsBackendProvider $backendProvider)
    {
        $this->db = $db;
        $this->dnsRecord = $dnsRecord;
        $this->backendProvider = $backendProvider;
    }

    public function findUserByUsernameWithDynamicDnsPermissions(string $username): ?User
    {
        // User/permission queries always go to Poweradmin DB
        $query = $this->db->prepare("
            SELECT users.id, users.password, users.use_ldap
            FROM users, perm_templ, perm_templ_items, perm_items
            WHERE users.username = :username
                AND users.active = 1
                AND perm_templ.id = users.perm_templ
                AND perm_templ_items.templ_id = perm_templ.id
                AND perm_items.id = perm_templ_items.perm_id
                AND (
                    perm_items.name = 'zone_content_edit_own'
                    OR perm_items.name = 'zone_content_edit_own_as_client'
                    OR perm_items.name = 'zone_content_edit_others'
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
        // Extra-ownership rows carry no zone_name and point at the zone through domain_id,
        // so filtering them out would drop zones the user owns as a secondary owner.
        $query = $this->db->prepare("SELECT DISTINCT " . CanonicalZoneSql::canonicalIdColumn() . " AS domain_id FROM zones WHERE owner = :user_id");
        $query->execute([':user_id' => $user->getId()]);

        // SQL stays inside Poweradmin-native tables; zone names come from the API
        $zones = [];
        while ($zone = $query->fetch(PDO::FETCH_ASSOC)) {
            $zoneId = (int)$zone['domain_id'];
            $name = $this->backendProvider->getZoneNameById($zoneId);
            if ($name !== null) {
                $zones[$zoneId] = $name;
            }
        }

        return $zones;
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

    public function insertDnsRecord(int $zoneId, HostnameValue $hostname, string $recordType, string $content): void
    {
        $result = $this->backendProvider->addRecord($zoneId, $hostname->getValue(), $recordType, $content, 60, 0);
        if (!$result) {
            throw new \RuntimeException("Failed to add DNS record via API for zone $zoneId");
        }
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
        $this->dnsRecord->updateSOASerial($zoneId);
    }
}
