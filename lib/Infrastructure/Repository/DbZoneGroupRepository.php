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
 */

namespace Poweradmin\Infrastructure\Repository;

use Poweradmin\Infrastructure\Webhook\WebhookOutbox;
use Poweradmin\Infrastructure\Database\SharedZoneIds;
use Poweradmin\Infrastructure\Database\SqlZoneNames;
use PDO;
use Poweradmin\Domain\Model\ZoneGroup;
use Poweradmin\Domain\Repository\ZoneGroupRepositoryInterface;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Database\PdnsTable;
use Poweradmin\Domain\Database\TableNameService;
use Poweradmin\Domain\Database\CanonicalZoneSql;
use Poweradmin\Domain\Database\DbCompat;

/**
 * SQL persistence for zone-to-group links in zones_groups; joins domains, or the zones table under the API backend.
 */
final class DbZoneGroupRepository implements ZoneGroupRepositoryInterface
{
    private PDO $db;
    private ?TableNameService $tableNameService;
    private bool $isApiBackend;
    private string $dbType;

    public function __construct(PDO $db, ?ConfigurationInterface $config = null, bool $isApiBackend = false, private readonly ?WebhookOutbox $outbox = null)
    {
        $this->db = $db;
        $this->tableNameService = $config !== null ? new TableNameService($config) : null;
        $this->isApiBackend = $isApiBackend;
        $this->dbType = (string)($config?->get('database', 'type') ?? '');
    }

    public function lockZoneGroups(int $domainId): void
    {
        $stmt = $this->db->prepare(
            "SELECT id FROM zones_groups WHERE domain_id = :domain_id" . DbCompat::rowLock($this->dbType)
        );
        $stmt->bindValue(':domain_id', $domainId, PDO::PARAM_INT);
        $stmt->execute();
        $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findByDomainId(int $domainId): array
    {
        $query = "SELECT zg.* FROM zones_groups zg INNER JOIN user_groups ug ON ug.id = zg.group_id WHERE zg.domain_id = :domain_id ORDER BY zg.created_at DESC";
        $stmt = $this->db->prepare($query);
        $stmt->execute([':domain_id' => $domainId]);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn($row) => $this->mapRowToEntity($row), $results);
    }

    public function findGroupIdsByDomainIds(array $domainIds): array
    {
        if ($domainIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($domainIds), '?'));
        $stmt = $this->db->prepare("SELECT zg.domain_id, zg.group_id FROM zones_groups zg INNER JOIN user_groups ug ON ug.id = zg.group_id WHERE zg.domain_id IN ($placeholders)");
        foreach (array_values($domainIds) as $i => $domainId) {
            $stmt->bindValue($i + 1, (int)$domainId, PDO::PARAM_INT);
        }
        $stmt->execute();

        $groups = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $groups[(int)$row['domain_id']][] = (int)$row['group_id'];
        }
        // Group grants on a shared zone id are not honoured (see SharedZoneIds)
        if ($this->isApiBackend) {
            foreach (SharedZoneIds::sharedAmong($this->db, array_keys($groups)) as $sharedId) {
                unset($groups[$sharedId]);
            }
        }

        return $groups;
    }

    public function countGrantedZones(int $groupId): int
    {
        $stmt = $this->db->prepare('SELECT DISTINCT zg.domain_id FROM zones_groups zg INNER JOIN user_groups ug ON ug.id = zg.group_id WHERE zg.group_id = :group_id');
        $stmt->bindValue(':group_id', $groupId, PDO::PARAM_INT);
        $stmt->execute();
        $zoneIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        // Group grants on a shared zone id are not honoured (see SharedZoneIds)
        return $this->isApiBackend
            ? count(array_diff($zoneIds, SharedZoneIds::sharedAmong($this->db, $zoneIds)))
            : count($zoneIds);
    }

    public function findByGroupId(int $groupId): array
    {
        if (!$this->isApiBackend && $this->tableNameService !== null) {
            $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);
            $query = "SELECT zg.*, d.name as zone_name, d.type as zone_type
                      FROM zones_groups zg
                      INNER JOIN user_groups ug ON ug.id = zg.group_id
                      LEFT JOIN $domainsTable d ON zg.domain_id = d.id
                      WHERE zg.group_id = :group_id
                      ORDER BY zg.created_at DESC";
        } else {
            $query = "SELECT zg.*, z.zone_name, z.zone_type
                      FROM zones_groups zg
                      INNER JOIN user_groups ug ON ug.id = zg.group_id
                      LEFT JOIN zones z ON zg.domain_id = " . CanonicalZoneSql::canonicalIdColumn('z', $this->isApiBackend) . "
                        AND z.zone_name IS NOT NULL
                        AND z.id = (SELECT MIN(z2.id) FROM zones z2 WHERE " . CanonicalZoneSql::canonicalIdColumn('z2', $this->isApiBackend) . " = zg.domain_id AND z2.zone_name IS NOT NULL)
                      WHERE zg.group_id = :group_id
                      ORDER BY zg.created_at DESC";
        }

        $stmt = $this->db->prepare($query);
        $stmt->execute([':group_id' => $groupId]);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn($row) => $this->mapRowToEntity($row), $results);
    }

    public function add(int $domainId, int $groupId): ZoneGroup
    {
        if ($this->outbox?->subscribes('zone_group_')) {
            return $this->outbox->transaction(fn() => $this->addRow($domainId, $groupId));
        }
        return $this->addRow($domainId, $groupId);
    }

    private function addRow(int $domainId, int $groupId): ZoneGroup
    {
        // Check if ownership already exists
        if ($this->exists($domainId, $groupId)) {
            // Return existing ownership
            $query = "SELECT * FROM zones_groups WHERE domain_id = :domain_id AND group_id = :group_id";
            $stmt = $this->db->prepare($query);
            $stmt->execute([':domain_id' => $domainId, ':group_id' => $groupId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $this->mapRowToEntity($row);
        }

        if (!$this->isApiBackend) {
            // A zone owned only through groups has no owner row; named now, it keeps its id when the API backend takes over.
            // Named before the grant is stored, so a naming failure leaves no grant behind
            $domainsTable = $this->tableNameService?->getTable(PdnsTable::DOMAINS) ?? 'domains';
            SqlZoneNames::ensureNamed($this->db, $domainsTable, $domainId, true);
        }

        $query = "INSERT INTO zones_groups (domain_id, group_id, created_at)
                  VALUES (:domain_id, :group_id, CURRENT_TIMESTAMP)";

        $stmt = $this->db->prepare($query);
        $stmt->execute([
            ':domain_id' => $domainId,
            ':group_id' => $groupId
        ]);

        $id = (int)$this->db->lastInsertId('zones_groups_id_seq');

        $this->outbox?->enqueue('zone_group_add', null, ['group_id' => $groupId], $domainId);
        return new ZoneGroup($id, $domainId, $groupId, null, null, null);
    }

    public function remove(int $domainId, int $groupId): bool
    {
        if ($this->outbox?->subscribes('zone_group_')) {
            return $this->outbox->transaction(fn() => $this->removeRow($domainId, $groupId));
        }
        return $this->removeRow($domainId, $groupId);
    }

    private function removeRow(int $domainId, int $groupId): bool
    {
        $query = "DELETE FROM zones_groups WHERE domain_id = :domain_id AND group_id = :group_id";
        $stmt = $this->db->prepare($query);
        $stmt->execute([
            ':domain_id' => $domainId,
            ':group_id' => $groupId
        ]);

        if ($stmt->rowCount() === 0) {
            return false;
        }
        $this->outbox?->enqueue('zone_group_remove', ['group_id' => $groupId], null, $domainId);
        return true;
    }

    public function removeAllForDomain(int $domainId): void
    {
        $this->db->prepare("DELETE FROM zones_groups WHERE domain_id = :did")->execute([':did' => $domainId]);
    }

    public function exists(int $domainId, int $groupId): bool
    {
        $query = "SELECT COUNT(*) FROM zones_groups WHERE domain_id = :domain_id AND group_id = :group_id";
        $stmt = $this->db->prepare($query);
        $stmt->execute([
            ':domain_id' => $domainId,
            ':group_id' => $groupId
        ]);

        return (int)$stmt->fetchColumn() > 0;
    }

    private function mapRowToEntity(array $row): ZoneGroup
    {
        return new ZoneGroup(
            (int)$row['id'],
            (int)$row['domain_id'],
            (int)$row['group_id'],
            $row['created_at'] ?? null,
            $row['zone_name'] ?? null,
            $row['zone_type'] ?? null
        );
    }
}
