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

use Poweradmin\Infrastructure\Database\PdoTransaction;
use Poweradmin\Domain\Port\TransactionInterface;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Repository\PermissionTemplateRepositoryInterface;
use Poweradmin\Domain\Service\User\PermissionTemplateDeleteResult;
use PDO;
use Throwable;
use Poweradmin\Domain\Enum\PermissionTemplateType;

/**
 * SQL persistence for permission templates in perm_templ and their perm_items links in perm_templ_items.
 */
final class DbPermissionTemplateRepository implements PermissionTemplateRepositoryInterface
{
    private object $db;
    private ?TransactionInterface $transactionPort = null;

    // $config is unused but kept so every Db*Repository is constructed alike.
    public function __construct($db, ConfigurationInterface $config)
    {
        $this->db = $db;
    }

    /**
     * Add a Permission Template
     *
     * Write through PermissionTemplateWriteService; it carries the content guard.
     *
     * @param array $details Permission template details [templ_name,templ_descr,template_type,perm_id]
     *
     * @return int The new template's id
     */
    public function addPermissionTemplate(array $details): int
    {
        $template_type = $details['template_type'] ?? 'user';

        $this->transaction()->begin();
        try {
            $stmt = $this->db->prepare("INSERT INTO perm_templ (name, descr, template_type) VALUES (:name, :descr, :template_type)");
            $stmt->execute([
                ':name' => $details['templ_name'],
                ':descr' => $details['templ_descr'],
                ':template_type' => $template_type
            ]);

            // Pass the Postgres sequence name explicitly; MySQL/SQLite ignore it.
            $perm_templ_id = $this->db->lastInsertId('perm_templ_id_seq');

            if (isset($details['perm_id'])) {
                $stmt = $this->db->prepare("INSERT INTO perm_templ_items (templ_id, perm_id) VALUES (:templ_id, :perm_id)");
                foreach ($details['perm_id'] as $perm_id) {
                    $stmt->bindValue(':templ_id', (int)$perm_templ_id, PDO::PARAM_INT);
                    $stmt->bindValue(':perm_id', (int)$perm_id, PDO::PARAM_INT);
                    $stmt->execute();
                }
            }

            $this->transaction()->commit();
            return (int)$perm_templ_id;
        } catch (Throwable $e) {
            $this->transaction()->rollBack();
            throw $e;
        }
    }

    /**
     * Get List of Permissions
     *
     * Get a list of permissions that are available. If first argument is "0", it
     * should return all available permissions. If the first argument is > "0", it
     * should return the permissions assigned to that particular template only. If
     * second argument is true, only the permission names are returned.
     *
     * @param int $templ_id Template ID (optional) [default=0]
     * @param boolean $return_name_only Return name only or all details (optional) [default=false]
     *
     * @return array array of permissions [id,name,descr] or permission names [name]
     */
    public function getPermissionsByTemplateId(int $templ_id = 0, bool $return_name_only = false): array
    {
        if ($templ_id > 0) {
            $query = "SELECT perm_items.id AS id,
			perm_items.name AS name,
			perm_items.descr AS descr
			FROM perm_items, perm_templ_items
			WHERE perm_templ_items.templ_id = :templ_id
			AND perm_templ_items.perm_id = perm_items.id
			ORDER BY name";
            $stmt = $this->db->prepare($query);
            $stmt->execute([':templ_id' => $templ_id]);
            $response = $stmt;
        } else {
            $query = "SELECT perm_items.id AS id,
			perm_items.name AS name,
			perm_items.descr AS descr
			FROM perm_items
			ORDER BY name";
            $response = $this->db->query($query);
        }

        $permission_list = array();
        while ($permission = $response->fetch()) {
            if (!$return_name_only) {
                $permission_list [] = array(
                    "id" => $permission ['id'],
                    "name" => $permission ['name'],
                    "descr" => $permission ['descr']
                );
            } else {
                $permission_list [] = $permission ['name'];
            }
        }
        return $permission_list;
    }

    /**
     * Update permission template details
     *
     * Write through PermissionTemplateWriteService; it carries the content guard.
     *
     * @param array $details Permission Template Details
     *
     * @return boolean true on success, false otherwise
     */
    public function updatePermissionTemplateDetails(array $details): bool
    {
        $template_type = $details['template_type'] ?? 'user';

        // A caller holding the last-super-admin lock owns the transaction; this write only joins it
        $owned = !$this->transaction()->inTransaction();
        if ($owned) {
            $this->transaction()->begin();
        }
        try {
            $stmt = $this->db->prepare("UPDATE perm_templ SET name = :name, descr = :descr, template_type = :template_type WHERE id = :id");
            $stmt->execute([
                ':name' => $details['templ_name'],
                ':descr' => $details['templ_descr'],
                ':template_type' => $template_type,
                ':id' => $details['templ_id']
            ]);

            // Only rewrite the permission list when the caller supplied it. An
            // absent perm_id key means "leave permissions untouched" (e.g. a
            // rename); an empty array means "remove all permissions".
            if (array_key_exists('perm_id', $details)) {
                $stmt = $this->db->prepare("DELETE FROM perm_templ_items WHERE templ_id = :templ_id");
                $stmt->execute([':templ_id' => $details['templ_id']]);

                $stmt = $this->db->prepare("INSERT INTO perm_templ_items (templ_id, perm_id) VALUES (:templ_id, :perm_id)");
                foreach ($details['perm_id'] as $perm_id) {
                    $stmt->bindValue(':templ_id', (int)$details['templ_id'], PDO::PARAM_INT);
                    $stmt->bindValue(':perm_id', (int)$perm_id, PDO::PARAM_INT);
                    $stmt->execute();
                }
            }

            if ($owned) {
                $this->transaction()->commit();
            }
            return true;
        } catch (Throwable $e) {
            if ($owned) {
                $this->transaction()->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Get name and description of template from Template ID
     *
     * @param int $templ_id Template ID
     *
     * @return array|false Template details or false if not found
     */
    public function getPermissionTemplateDetails(int $templ_id): array|false
    {
        $stmt = $this->db->prepare("SELECT * FROM perm_templ WHERE perm_templ.id = :id");
        $stmt->execute([':id' => $templ_id]);
        return $stmt->fetch();
    }

    /**
     * Validate that a template has the expected type
     *
     * @param int $templ_id Template ID to validate
     * @param string $expected_type Expected template type ('user' or 'group')
     * @return bool true if template exists and has expected type, false otherwise
     */
    public function validateTemplateType(int $templ_id, string $expected_type): bool
    {
        $stmt = $this->db->prepare("SELECT template_type FROM perm_templ WHERE id = :id");
        $stmt->execute([':id' => $templ_id]);
        $result = $stmt->fetch();

        if (!$result) {
            return false;
        }

        return $result['template_type'] === $expected_type;
    }

    /**
     * Get a list of all available permission templates
     *
     * @param string|null $filter_type Filter by template type ('user', 'group', or null for all)
     * @return array array of templates [id, name, descr, template_type]
     */
    public function listPermissionTemplates(?string $filter_type = null): array
    {
        if ($filter_type !== null && PermissionTemplateType::isValid($filter_type)) {
            $query = "SELECT * FROM perm_templ WHERE template_type = :template_type ORDER BY name";
            $stmt = $this->db->prepare($query);
            $stmt->execute([':template_type' => $filter_type]);
            $response = $stmt;
        } else {
            $query = "SELECT * FROM perm_templ ORDER BY name";
            $response = $this->db->query($query);
        }

        $template_list = array();
        while ($template = $response->fetch()) {
            $template_list [] = array(
                "id" => $template ['id'],
                "name" => $template ['name'],
                "descr" => $template ['descr'],
                "template_type" => $template ['template_type'] ?? 'user'
            );
        }
        return $template_list;
    }

    /**
     * Get the permission template with the fewest permissions assigned.
     * Useful for setting a secure default when creating new users or groups.
     *
     * Superuser templates are excluded outright: user_is_ueberuser is a single
     * row, so the bundled Administrator template ranks as one of the smallest
     * and would otherwise win this query whenever an emptier template (such as
     * the bundled Guest) is renamed or removed.
     *
     * @param string|null $templateType Restrict to 'user' or 'group' templates; null = no filter
     * @return int|null Template ID with minimal permissions, or null if none qualify
     */
    public function getMinimalPermissionTemplateId(?string $templateType = null): ?int
    {
        $query = "SELECT pt.id, pt.name, COUNT(pti.perm_id) as perm_count
                  FROM perm_templ pt
                  LEFT JOIN perm_templ_items pti ON pt.id = pti.templ_id
                  WHERE NOT EXISTS (
                      SELECT 1
                      FROM perm_templ_items sup
                      INNER JOIN perm_items spi ON sup.perm_id = spi.id
                      WHERE sup.templ_id = pt.id AND spi.name = '" . Permission::PERM_USER_IS_UEBERUSER . "'
                  )";

        if ($templateType !== null) {
            $query .= " AND pt.template_type = :template_type";
        }

        $query .= " GROUP BY pt.id, pt.name
                  ORDER BY perm_count ASC, pt.name ASC
                  LIMIT 1";

        $stmt = $this->db->prepare($query);
        if ($templateType !== null) {
            $stmt->bindValue(':template_type', $templateType);
        }
        $stmt->execute();
        $result = $stmt->fetch();

        return $result ? (int)$result['id'] : null;
    }

    /**
     * Delete a permission template and its items, unless a user or group still holds it.
     */
    public function deletePermissionTemplate(int $id): PermissionTemplateDeleteResult
    {
        $stmt = $this->db->prepare("SELECT id FROM users WHERE perm_templ = :id");
        $stmt->execute([':id' => $id]);
        $usedByUsers = (bool)$stmt->fetchColumn();

        $stmt = $this->db->prepare("SELECT id FROM user_groups WHERE perm_templ = :id");
        $stmt->execute([':id' => $id]);
        $usedByGroups = (bool)$stmt->fetchColumn();

        if ($usedByUsers || $usedByGroups) {
            return PermissionTemplateDeleteResult::inUse($usedByUsers, $usedByGroups);
        }

        if ($this->validateTemplateType($id, PermissionTemplateType::API_KEY->value)) {
            $stmt = $this->db->prepare("SELECT id FROM api_keys WHERE permission_template_id = :id");
            $stmt->execute([':id' => $id]);
            if ($stmt->fetchColumn() !== false) {
                return PermissionTemplateDeleteResult::IN_USE_BY_API_KEYS;
            }
        }

        // Delete both rows atomically. A concurrent key assignment may trigger the FK restriction.
        $owned = !$this->transaction()->inTransaction();
        if ($owned) {
            $this->transaction()->begin();
        }
        try {
            $stmt = $this->db->prepare("DELETE FROM perm_templ_items WHERE templ_id = :id");
            $stmt->execute([':id' => $id]);
            $stmt = $this->db->prepare("DELETE FROM perm_templ WHERE id = :id");
            $stmt->execute([':id' => $id]);
            if ($owned) {
                $this->transaction()->commit();
            }
        } catch (Throwable $e) {
            if ($owned) {
                $this->transaction()->rollBack();
            }
            throw $e;
        }

        return PermissionTemplateDeleteResult::DELETED;
    }

    /**
     * Transactions go through the port: on SQLite one can be open without PDO
     * knowing, and opening a second one on the same handle then fails.
     */
    private function transaction(): TransactionInterface
    {
        return $this->transactionPort ??= new PdoTransaction($this->db);
    }
}
