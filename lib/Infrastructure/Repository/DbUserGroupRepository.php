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
use PDO;
use Poweradmin\Domain\Database\DbCompat;
use Poweradmin\Domain\Model\UserGroup;
use Poweradmin\Domain\Repository\UserGroupRepositoryInterface;

/**
 * SQL persistence for user groups in the user_groups table, with member and zone counts.
 */
final class DbUserGroupRepository implements UserGroupRepositoryInterface
{
    private PDO $db;

    public function __construct(PDO $db, private readonly ?WebhookOutbox $outbox = null)
    {
        $this->db = $db;
    }

    public function findAll(): array
    {
        $query = "SELECT * FROM user_groups ORDER BY name ASC";
        $stmt = $this->db->query($query);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn($row) => $this->mapRowToEntity($row), $results);
    }

    public function findByUserId(int $userId): array
    {
        $query = "SELECT ug.*
                  FROM user_groups ug
                  INNER JOIN user_group_members ugm ON ug.id = ugm.group_id
                  WHERE ugm.user_id = :user_id
                  ORDER BY ug.name ASC";

        $stmt = $this->db->prepare($query);
        $stmt->execute([':user_id' => $userId]);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn($row) => $this->mapRowToEntity($row), $results);
    }

    /**
     * @param array<int> $userIds
     * @return array<int, UserGroup[]>
     */
    public function findByUserIds(array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if (empty($userIds)) {
            return [];
        }

        // Chunked because the caller may pass every user in the install and both MySQL
        // and PostgreSQL cap a prepared statement at 65535 parameters.
        $groupsByUser = [];
        foreach (array_chunk($userIds, 1000) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $query = "SELECT ugm.user_id, ug.*
                      FROM user_groups ug
                      INNER JOIN user_group_members ugm ON ug.id = ugm.group_id
                      WHERE ugm.user_id IN ($placeholders)
                      ORDER BY ugm.user_id, ug.name ASC";

            $stmt = $this->db->prepare($query);
            foreach ($chunk as $i => $id) {
                $stmt->bindValue($i + 1, $id, PDO::PARAM_INT);
            }
            $stmt->execute();

            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $groupsByUser[(int)$row['user_id']][] = $this->mapRowToEntity($row);
            }
        }

        return $groupsByUser;
    }

    public function getGroupIdsForUser(int $userId): array
    {
        return array_map(fn($group) => (int) $group->getId(), $this->findByUserId($userId));
    }

    public function findById(int $id): ?UserGroup
    {
        $query = "SELECT * FROM user_groups WHERE id = :id";
        $stmt = $this->db->prepare($query);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->mapRowToEntity($row) : null;
    }

    public function findByName(string $name): ?UserGroup
    {
        $query = "SELECT * FROM user_groups WHERE name = :name";
        $stmt = $this->db->prepare($query);
        $stmt->execute([':name' => $name]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->mapRowToEntity($row) : null;
    }

    public function findIdByExactName(string $name): ?int
    {
        $match = DbCompat::accentSensitiveEquals($this->db->getAttribute(PDO::ATTR_DRIVER_NAME), 'name');
        $stmt = $this->db->prepare("SELECT id FROM user_groups WHERE $match");
        $stmt->execute([$name]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ? (int)$result['id'] : null;
    }

    /**
     * Return the subset of supplied IDs that actually exist in user_groups.
     *
     * @param array<int> $ids
     * @return array<int, int>
     */
    public function findExistingIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare("SELECT id FROM user_groups WHERE id IN ($placeholders)");
        $stmt->execute(array_values($ids));
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return array_map('intval', $rows ?: []);
    }

    public function save(UserGroup $group): UserGroup
    {
        if ($this->outbox?->subscribes('group_')) {
            return $this->outbox->transaction(fn() => $this->saveRow($group));
        }
        return $this->saveRow($group);
    }

    private function saveRow(UserGroup $group): UserGroup
    {
        $id = $group->getId();
        $before = $id === null ? null : $this->outbox?->snapshot('group', $id);
        $saved = $id === null ? $this->insert($group) : $this->update($group);
        $this->outbox?->account('group', (int)$saved->getId(), $before);
        return $saved;
    }

    public function delete(int $id): bool
    {
        if ($this->outbox?->subscribes('group_')) {
            return $this->outbox->transaction(fn() => $this->deleteRow($id));
        }
        return $this->deleteRow($id);
    }

    private function deleteRow(int $id): bool
    {
        $before = $this->outbox?->snapshot('group', $id);
        // The installer adds no foreign keys on SQLite, so the cascade cannot be relied on
        foreach (['zone_templ_groups', 'user_group_members', 'zones_groups'] as $table) {
            $this->db->prepare("DELETE FROM $table WHERE group_id = :id")->execute([':id' => $id]);
        }

        $query = "DELETE FROM user_groups WHERE id = :id";
        $stmt = $this->db->prepare($query);
        $stmt->execute([':id' => $id]);

        if ($stmt->rowCount() === 0) {
            return false;
        }
        $this->outbox?->account('group', $id, $before);
        return true;
    }

    public function countAll(): int
    {
        $query = "SELECT COUNT(*) FROM user_groups";
        $stmt = $this->db->query($query);
        return (int)$stmt->fetchColumn();
    }

    public function getMemberCountsByGroupIds(array $groupIds): array
    {
        if (empty($groupIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($groupIds), '?'));
        $query = "SELECT group_id, COUNT(*) as member_count FROM user_group_members WHERE group_id IN ($placeholders) GROUP BY group_id";
        $stmt = $this->db->prepare($query);
        foreach ($groupIds as $i => $id) {
            $stmt->bindValue((int)$i + 1, $id, PDO::PARAM_INT);
        }
        $stmt->execute();

        $counts = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $counts[(int)$row['group_id']] = (int)$row['member_count'];
        }
        return $counts;
    }

    public function countMembers(int $groupId): int
    {
        $query = "SELECT COUNT(*) FROM user_group_members WHERE group_id = :group_id";
        $stmt = $this->db->prepare($query);
        $stmt->execute([':group_id' => $groupId]);
        return (int)$stmt->fetchColumn();
    }

    public function countZones(int $groupId): int
    {
        $query = "SELECT COUNT(*) FROM zones_groups WHERE group_id = :group_id";
        $stmt = $this->db->prepare($query);
        $stmt->execute([':group_id' => $groupId]);
        return (int)$stmt->fetchColumn();
    }

    public function lockForZoneLimit(int $groupId): void
    {
        $lock = DbCompat::rowLock((string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME));
        $stmt = $this->db->prepare("SELECT id FROM user_groups WHERE id = :id$lock");
        $stmt->bindValue(':id', $groupId, PDO::PARAM_INT);
        $stmt->execute();
        $stmt->fetchAll();
    }

    public function setZoneLimit(int $groupId, ?int $limit): bool
    {
        if ($this->outbox?->subscribes('group_')) {
            return $this->outbox->transaction(fn() => $this->setZoneLimitRow($groupId, $limit));
        }
        return $this->setZoneLimitRow($groupId, $limit);
    }

    private function setZoneLimitRow(int $groupId, ?int $limit): bool
    {
        $before = $this->outbox?->snapshot('group', $groupId);
        $stmt = $this->db->prepare('UPDATE user_groups SET max_zones = :max_zones WHERE id = :id');
        $stmt->bindValue(':max_zones', $limit, $limit === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':id', $groupId, PDO::PARAM_INT);

        $written = $stmt->execute();
        if ($written) {
            $this->outbox?->account('group', $groupId, $before);
        }
        return $written;
    }

    private function insert(UserGroup $group): UserGroup
    {
        $query = "INSERT INTO user_groups (name, description, perm_templ, created_by, created_at, updated_at)
                  VALUES (:name, :description, :perm_templ, :created_by, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)";

        $stmt = $this->db->prepare($query);
        $stmt->execute([
            ':name' => $group->getName(),
            ':description' => $group->getDescription(),
            ':perm_templ' => $group->getPermTemplId(),
            ':created_by' => $group->getCreatedBy()
        ]);

        $id = (int)$this->db->lastInsertId('user_groups_id_seq');

        return new UserGroup(
            $id,
            $group->getName(),
            $group->getDescription(),
            $group->getPermTemplId(),
            $group->getCreatedBy(),
            null, // createdAt will be fetched if needed
            null  // updatedAt will be fetched if needed
        );
    }

    private function update(UserGroup $group): UserGroup
    {
        $query = "UPDATE user_groups
                  SET name = :name,
                      description = :description,
                      perm_templ = :perm_templ
                  WHERE id = :id";

        $stmt = $this->db->prepare($query);
        $stmt->execute([
            ':id' => $group->getId(),
            ':name' => $group->getName(),
            ':description' => $group->getDescription(),
            ':perm_templ' => $group->getPermTemplId()
        ]);

        return $this->findById($group->getId()) ?? $group;
    }

    private function mapRowToEntity(array $row): UserGroup
    {
        return new UserGroup(
            (int)$row['id'],
            $row['name'],
            $row['description'],
            (int)$row['perm_templ'],
            $row['created_by'] !== null ? (int)$row['created_by'] : null,
            $row['created_at'] ?? null,
            $row['updated_at'] ?? null,
            isset($row['max_zones']) ? (int)$row['max_zones'] : null
        );
    }
}
