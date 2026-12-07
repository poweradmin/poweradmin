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

namespace Poweradmin\Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use TestHelpers\FakeConfiguration;

/**
 * The user list reads user_mfa.enabled, a boolean column on PostgreSQL. Runs in a
 * rolled-back transaction against the devcontainer; skipped when it is unreachable.
 */
class UserListMfaStatusIntegrationTest extends TestCase
{
    #[DataProvider('engines')]
    public function testUserListFlagsOnlyUsersWithMfaEnabled(string $engine): void
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        try {
            $db = $engine === 'mysql'
                ? new PDO('mysql:host=127.0.0.1;port=3306;dbname=poweradmin', 'pdns', 'poweradmin', $options)
                : new PDO('pgsql:host=127.0.0.1;port=5432;dbname=pdns', 'pdns', 'poweradmin', $options);
        } catch (PDOException $e) {
            $this->markTestSkipped("$engine is not reachable: " . $e->getMessage());
        }

        $db->beginTransaction();
        try {
            $insertUser = $db->prepare("INSERT INTO users (username, password, fullname, email, description, perm_templ, active, use_ldap, auth_method) VALUES (?, 'x', ?, '', '', 1, 1, 0, 'sql')");
            $insertMfa = $db->prepare("INSERT INTO user_mfa (user_id, enabled, type) VALUES (?, ?, 'app')");
            $ids = [];
            foreach (['zz_mfa_on' => true, 'zz_mfa_off' => false] as $name => $on) {
                $insertUser->execute([$name, $name]);
                $id = (int)$db->query("SELECT id FROM users WHERE username = '$name'")->fetchColumn();
                $insertMfa->bindValue(1, $id, PDO::PARAM_INT);
                $insertMfa->bindValue(2, $on, PDO::PARAM_BOOL);
                $insertMfa->execute();
                $ids[$name] = $id;
            }

            $repository = new DbUserRepository($db, new FakeConfiguration(['database' => ['type' => $engine, 'pdns_db_name' => '']]), false);
            $mfa = array_column($repository->getUserDetailList(false, null, null, null, null, 'zz_mfa_'), 'mfa_enabled', 'username');

            $this->assertSame(['zz_mfa_off' => false, 'zz_mfa_on' => true], $mfa);
        } finally {
            $db->rollBack();
        }
    }

    /** @return array<string, array{string}> */
    public static function engines(): array
    {
        return ['mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }
}
