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
namespace Poweradmin\Tests\Unit\Domain\Model;

use PDO;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;

/**
 * A superuser saving the users list does not move their own row to another sign-in
 * method without the password; other rows still take it. Separate process because
 * verifyPermission() caches the caller's permissions in a static.
 */
class UserManagerOwnRowSignInMethodTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, fullname TEXT, email TEXT, description TEXT, active INTEGER, perm_templ INTEGER, use_ldap INTEGER, auth_method TEXT, password TEXT, perm_templ_source TEXT)");
        $this->db->exec("CREATE TABLE perm_items (id INTEGER PRIMARY KEY, name TEXT)");
        $this->db->exec("CREATE TABLE perm_templ (id INTEGER PRIMARY KEY, name TEXT)");
        $this->db->exec("CREATE TABLE perm_templ_items (id INTEGER PRIMARY KEY, templ_id INTEGER, perm_id INTEGER)");
        $this->db->exec("CREATE TABLE user_groups (id INTEGER PRIMARY KEY, perm_templ INTEGER)");
        $this->db->exec("CREATE TABLE user_group_members (id INTEGER PRIMARY KEY, group_id INTEGER, user_id INTEGER)");
        $this->db->exec("INSERT INTO perm_items (id, name) VALUES (1, 'user_edit_own'), (2, 'user_edit_others'), (3, 'user_is_ueberuser')");
        $this->db->exec("INSERT INTO perm_templ (id, name) VALUES (1, 'admin')");
        $this->db->exec("INSERT INTO perm_templ_items (templ_id, perm_id) VALUES (1, 1), (1, 2), (1, 3)");
        $this->db->exec("INSERT INTO users (id, username, email, active, perm_templ, use_ldap, auth_method) VALUES (2, 'root', 'a@example.com', 1, 1, 1, 'ldap')");
        $this->db->exec("INSERT INTO users (id, username, email, active, perm_templ, use_ldap, auth_method) VALUES (3, 'bob', 'b@example.com', 1, 1, 1, 'ldap')");
    }

    protected function tearDown(): void
    {
        unset($_SESSION['userid'], $_SESSION['messages']);
        parent::tearDown();
    }

    private function save(int $uid, string $username, string $email): bool
    {
        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(fn(string $group, string $key, mixed $default = null) => $default);

        return (new UserManager($this->db, $config))->updateUserDetails([
            'uid' => $uid,
            'username' => $username,
            'fullname' => '',
            'email' => $email,
            'templ_id' => 1,
            'descr' => '',
            'active' => 'on',
        ]);
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        return $this->db->query("SELECT use_ldap, auth_method FROM users WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    }

    #[RunInSeparateProcess]
    public function testTheOwnRowKeepsItsSignInMethodWhenUseLdapIsNotPosted(): void
    {
        $_SESSION['userid'] = 2;

        $this->assertTrue($this->save(2, 'root', 'a@example.com'));

        $this->assertEquals(['use_ldap' => 1, 'auth_method' => 'ldap'], $this->row(2));
    }

    #[RunInSeparateProcess]
    public function testAnotherRowStillTakesTheSignInMethod(): void
    {
        $_SESSION['userid'] = 2;

        $this->assertTrue($this->save(3, 'bob', 'b@example.com'));

        $this->assertEquals(['use_ldap' => 0, 'auth_method' => 'sql'], $this->row(3));
    }
}
