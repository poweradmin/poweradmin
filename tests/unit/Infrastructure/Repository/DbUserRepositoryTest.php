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

namespace Poweradmin\Tests\Unit\Infrastructure\Repository;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\User;
use Poweradmin\Domain\Service\User\CreateUserCommand;
use Poweradmin\Domain\Service\User\UpdateUserCommand;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use TestHelpers\FakeConfiguration;

#[CoversClass(DbUserRepository::class)]
class DbUserRepositoryTest extends TestCase
{
    private DbUserRepository $repository;
    private PDO&MockObject $db;
    private FakeConfiguration $config;
    private PDO $sqlite;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = $this->createMock(PDO::class);
        $this->db->method('getAttribute')->willReturn('mysql');
        $this->config = new FakeConfiguration();
        $this->repository = new DbUserRepository($this->db, $this->config, false);
    }

    private function createUserDbRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 1,
            'username' => 'testuser',
            'password' => '$2y$10$hashedpassword',
            'fullname' => 'Test User',
            'email' => 'test@example.com',
            'description' => 'Test description',
            'active' => 1,
            'perm_templ' => 1,
            'use_ldap' => 0
        ], $overrides);
    }

    // ========== findByUsername tests ==========

    #[Test]
    public function testFindByUsernameReturnsUserWhenFound(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn([
            'id' => 1,
            'password' => 'hashed_pw',
            'use_ldap' => 0
        ]);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->findByUsername('testuser');

        $this->assertInstanceOf(User::class, $result);
    }

    #[Test]
    public function testFindByUsernameReturnsNullWhenNotFound(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(false);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->findByUsername('nonexistent');

        $this->assertNull($result);
    }

    // ========== getUserById tests ==========

    #[Test]
    public function testGetUserByIdReturnsUserDataWhenFound(): void
    {
        $userData = $this->createUserDbRow();

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn($userData);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->getUserById(1);

        $this->assertIsArray($result);
        $this->assertEquals('testuser', $result['username']);
    }

    #[Test]
    public function testGetUserByIdReturnsNullWhenNotFound(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(false);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->getUserById(999);

        $this->assertNull($result);
    }

    // ========== getUserByUsername tests ==========

    #[Test]
    public function testGetUserByUsernameReturnsUserDataWhenFound(): void
    {
        $userData = $this->createUserDbRow();

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn($userData);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->getUserByUsername('testuser');

        $this->assertIsArray($result);
        $this->assertEquals(1, $result['id']);
    }

    #[Test]
    public function testGetUserByUsernameReturnsNullWhenNotFound(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(false);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->getUserByUsername('nonexistent');

        $this->assertNull($result);
    }

    // ========== createUser tests ==========

    #[Test]
    public function testCreateUserReturnsIdOnSuccess(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);

        $this->db->method('prepare')
            ->with($this->stringContains('INSERT INTO users'))
            ->willReturn($stmt);

        $this->db->method('lastInsertId')->willReturn('42');

        $user = new CreateUserCommand('newuser', 'hashed_password', 'New User', 'new@example.com', permissionTemplateId: 3);

        $result = $this->repository->createUser($user);

        $this->assertEquals(42, $result);
    }

    #[Test]
    public function testCreateUserSetsAuthMethodToLdapWhenUseLdapEnabled(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())
            ->method('execute')
            ->with($this->callback(function ($params) {
                return ($params[':use_ldap'] ?? null) === 1
                    && ($params[':auth_method'] ?? null) === 'ldap';
            }))
            ->willReturn(true);

        $this->db->method('prepare')
            ->with($this->stringContains('auth_method'))
            ->willReturn($stmt);
        $this->db->method('lastInsertId')->willReturn('43');

        $result = $this->repository->createUser(new CreateUserCommand('ldapuser', 'LDAP_USER', permissionTemplateId: 3, useLdap: true));

        $this->assertEquals(43, $result);
    }

    #[Test]
    public function testCreateUserSetsAuthMethodToSqlWhenUseLdapDisabled(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())
            ->method('execute')
            ->with($this->callback(function ($params) {
                return ($params[':use_ldap'] ?? null) === 0
                    && ($params[':auth_method'] ?? null) === 'sql';
            }))
            ->willReturn(true);

        $this->db->method('prepare')->willReturn($stmt);
        $this->db->method('lastInsertId')->willReturn('44');

        $result = $this->repository->createUser(new CreateUserCommand('sqluser', 'hashed', permissionTemplateId: 3));

        $this->assertEquals(44, $result);
    }

    #[Test]
    public function testCreateUserReturnsNullOnFailure(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(false);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->createUser(new CreateUserCommand('newuser', 'hashed_password', permissionTemplateId: 3));

        $this->assertNull($result);
    }

    // ========== updateUser tests ==========

    #[Test]
    public function testUpdateUserReturnsTrueWhenNoFieldsToUpdate(): void
    {
        // When no valid fields to update, should return true without DB call
        $result = $this->repository->updateUser(1, new UpdateUserCommand());

        $this->assertTrue($result);
    }

    // ========== getUserPermissions tests ==========

    #[Test]
    public function testGetUserPermissionsReturnsPermissionsArray(): void
    {
        $userStmt = $this->createMock(PDOStatement::class);
        $userStmt->method('execute')->willReturn(true);
        $userStmt->method('fetch')
            ->willReturnOnConsecutiveCalls(
                ['permission' => Permission::PERM_ZONE_CONTENT_VIEW_OWN],
                ['permission' => Permission::PERM_ZONE_CONTENT_EDIT_OWN],
                false
            );

        $this->db->method('prepare')->willReturn($userStmt);

        $result = $this->repository->getUserPermissions(1);

        $this->assertSame([Permission::PERM_ZONE_CONTENT_VIEW_OWN, Permission::PERM_ZONE_CONTENT_EDIT_OWN], $result);
    }

    #[Test]
    public function testGetUserPermissionsReturnsEmptyArrayWhenUserNotFound(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(false);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->getUserPermissions(999);

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    // ========== hasAdminPermission tests ==========

    #[Test]
    public function testHasAdminPermissionReturnsTrueForAdmin(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(['permission' => Permission::PERM_USER_IS_UEBERUSER]);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->hasAdminPermission(1);

        $this->assertTrue($result);
    }

    #[Test]
    public function testHasAdminPermissionReturnsFalseForNonAdmin(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(false);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->hasAdminPermission(2);

        $this->assertFalse($result);
    }

    // ========== isUberuser tests ==========

    #[Test]
    public function testIsUberuserReturnsTrueForUberuser(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetchColumn')->willReturn(1);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->isUberuser(1);

        $this->assertTrue($result);
    }

    #[Test]
    public function testIsUberuserReturnsFalseForNonUberuser(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetchColumn')->willReturn(0);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->isUberuser(2);

        $this->assertFalse($result);
    }

    // ========== countUberusers tests ==========

    #[Test]
    public function testCountUberusersReturnsCorrectCount(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetchColumn')->willReturn(3);

        $this->db->method('query')->willReturn($stmt);

        $result = $this->repository->countUberusers();

        $this->assertEquals(3, $result);
    }

    // ========== assignPermissionTemplate tests ==========

    #[Test]
    public function testAssignPermissionTemplateReturnsTrueOnSuccess(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);

        $this->db->method('prepare')
            ->with($this->stringContains('UPDATE users SET perm_templ'))
            ->willReturn($stmt);

        $result = $this->repository->assignPermissionTemplate(1, 5);

        $this->assertTrue($result);
    }

    // ========== permissionTemplateExists tests ==========

    #[Test]
    public function testPermissionTemplateExistsReturnsTrueWhenExists(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetchColumn')->willReturn(1);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->permissionTemplateExists(1);

        $this->assertTrue($result);
    }

    #[Test]
    public function testPermissionTemplateExistsReturnsFalseWhenNotExists(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetchColumn')->willReturn(0);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->permissionTemplateExists(999);

        $this->assertFalse($result);
    }

    // ========== Behaviour on a real SQLite database (schema from sql/) ==========

    private function sqliteRepository(?\Psr\Log\LoggerInterface $logger = null): DbUserRepository
    {
        $this->sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        // PostgreSQL LIKE is case-sensitive; make SQLite match so only LOWER() gives case-insensitivity
        $this->sqlite->exec('PRAGMA case_sensitive_like = ON');
        $this->assertSame(0, (int)$this->sqlite->query("SELECT 'a' LIKE 'A'")->fetchColumn(), 'SQLite must treat LIKE as case-sensitive here');
        $this->sqlite->exec((string)file_get_contents(dirname(__DIR__, 4) . '/sql/poweradmin-sqlite-db-structure.sql'));
        // PowerDNS's own table; ownership transfers lock the sender's domain rows
        $this->sqlite->exec('CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT)');

        return new DbUserRepository($this->sqlite, new FakeConfiguration(['database' => ['type' => 'sqlite']]), false, $logger);
    }

    private function seedUser(int $id, string $username, string $email = '', array $overrides = []): void
    {
        $row = array_merge([
            'id' => $id,
            'username' => $username,
            'password' => 'hash-' . $username,
            'fullname' => ucfirst($username),
            'email' => $email,
            'description' => '',
            'perm_templ' => 1,
            'perm_templ_source' => 'admin',
            'active' => 1,
            'use_ldap' => 0,
            'auth_method' => 'sql',
        ], $overrides);
        $columns = implode(', ', array_keys($row));
        $marks = implode(', ', array_fill(0, count($row), '?'));
        $this->sqlite->prepare("INSERT INTO users ($columns) VALUES ($marks)")->execute(array_values($row));
    }

    private function userRow(int $id): array
    {
        return $this->sqlite->query("SELECT * FROM users WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    }

    private function seedZone(int $id, int $domainId, int $owner, ?string $name): void
    {
        $this->sqlite->prepare('INSERT INTO zones (id, domain_id, owner, zone_name) VALUES (?, ?, ?, ?)')
            ->execute([$id, $domainId, $owner, $name]);
        $this->sqlite->prepare('INSERT OR IGNORE INTO domains (id, name) VALUES (?, ?)')->execute([$domainId, "d$domainId.example"]);
    }

    private function zoneOwners(): array
    {
        return $this->sqlite->query('SELECT id, owner FROM zones ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    #[Test]
    public function testGetUserByEmailIgnoresCaseButNotAccents(): void
    {
        $repository = $this->sqliteRepository();
        $this->seedUser(1, 'jose', 'josé@example.com');
        $this->seedUser(2, 'plain', 'Plain@Example.com', ['perm_templ' => 3]);

        $found = $repository->getUserByEmail('PLAIN@example.com');

        $this->assertSame(2, (int)$found['id']);
        $this->assertSame('Editor', $found['perm_templ_name']);
        $this->assertSame(1, (int)$repository->getUserByEmail('josé@example.com')['id']);
        // An accent-insensitive collation would let jose@ resolve josé@
        $this->assertNull($repository->getUserByEmail('jose@example.com'));
        $this->assertNull($repository->getUserByEmail('nonexistent@example.com'));
    }

    #[Test]
    public function testCountUsersByEmailCountsAddressesApartFromCase(): void
    {
        $repository = $this->sqliteRepository();
        $this->seedUser(1, 'one', 'Shared@Example.com');
        $this->seedUser(2, 'two', 'shared@example.com');
        $this->seedUser(3, 'three', 'josé@example.com');

        $this->assertSame(2, $repository->countUsersByEmail('SHARED@example.com'));
        $this->assertSame(0, $repository->countUsersByEmail('jose@example.com'));
        $this->assertSame(1, $repository->countUsersByEmail('josé@example.com'));
    }

    #[Test]
    public function testEmailUsedByOtherUserExcludesTheUsersOwnRow(): void
    {
        $repository = $this->sqliteRepository();
        $this->seedUser(1, 'one', 'Shared@Example.com');
        $this->seedUser(2, 'two', 'unique@example.com');
        $this->seedUser(3, 'three', 'josé@example.com');

        $this->assertFalse($repository->emailUsedByOtherUser(1, 'shared@example.com'));
        $this->assertTrue($repository->emailUsedByOtherUser(2, 'shared@example.com'));
        $this->assertFalse($repository->emailUsedByOtherUser(1, 'jose@example.com'));
        $this->assertTrue($repository->emailUsedByOtherUser(1, 'josé@example.com'));
    }

    /**
     * Driver-specific SQL text: the MySQL accent-exact compare cannot run on SQLite, so only
     * its text is checked here.
     */
    #[DataProvider('mysqlEmailQueries')]
    #[Test]
    public function testMysqlEmailLookupsUseAnAccentExactCompare(callable $call, string $expected): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(false);
        $stmt->method('fetchColumn')->willReturn(0);

        $this->db->expects($this->once())->method('prepare')->with($this->stringContains($expected))->willReturn($stmt);

        $call($this->repository);
    }

    public static function mysqlEmailQueries(): array
    {
        return [
            'getUserByEmail' => [
                static fn(DbUserRepository $r): ?array => $r->getUserByEmail('jose@example.com'),
                'WHERE LOWER(CONVERT(users.email USING utf8mb4)) COLLATE utf8mb4_bin = LOWER(:email) LIMIT 1',
            ],
            'countUsersByEmail' => [
                static fn(DbUserRepository $r): int => $r->countUsersByEmail('shared@example.com'),
                'SELECT COUNT(*) FROM users WHERE LOWER(CONVERT(email USING utf8mb4)) COLLATE utf8mb4_bin = LOWER(:email)',
            ],
            'emailUsedByOtherUser' => [
                static fn(DbUserRepository $r): bool => $r->emailUsedByOtherUser(7, 'shared@example.com'),
                'LOWER(CONVERT(email USING utf8mb4)) COLLATE utf8mb4_bin = LOWER(:email) AND id <> :id',
            ],
        ];
    }

    #[Test]
    public function testUpdatePasswordStoresTheHashAndSpendsTheOwnersResetLinks(): void
    {
        $repository = $this->sqliteRepository();
        $this->seedUser(1, 'alice', 'alice@example.com');
        $this->seedUser(2, 'bob', 'Shared@example.com');
        $this->seedUser(3, 'carol', 'shared@example.com');
        foreach (['alice@example.com', 'shared@example.com'] as $i => $email) {
            $this->sqlite->prepare('INSERT INTO password_reset_tokens (email, token, expires_at) VALUES (?, ?, ?)')
                ->execute([$email, "token$i", '2999-01-01 00:00:00']);
        }

        $this->assertTrue($repository->updatePassword(1, 'new-hash'));
        $this->assertSame('new-hash', $this->userRow(1)['password']);
        $this->assertTrue($repository->updatePassword(2, 'other-hash'));

        $used = $this->sqlite->query('SELECT email, used FROM password_reset_tokens ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        // The link is spent but the row stays; an address shared by two accounts is left alone
        $this->assertSame(['alice@example.com' => 1, 'shared@example.com' => 0], array_map('intval', $used));
    }

    #[Test]
    public function testUpdateUserWritesOnlyTheFieldsGiven(): void
    {
        $repository = $this->sqliteRepository();
        $this->seedUser(1, 'alice', 'alice@example.com', ['description' => 'keep me']);
        $before = $this->userRow(1);

        $this->assertTrue($repository->updateUser(1, new UpdateUserCommand(fullname: 'Updated Name', active: false)));

        $after = $this->userRow(1);
        $this->assertSame('Updated Name', $after['fullname']);
        $this->assertSame(0, (int)$after['active']);
        unset($before['fullname'], $before['active'], $after['fullname'], $after['active']);
        $this->assertSame($before, $after);
    }

    #[Test]
    public function testUpdateUserWithNoFieldsLeavesTheRowAlone(): void
    {
        $repository = $this->sqliteRepository();
        $this->seedUser(1, 'alice', 'alice@example.com');
        $before = $this->userRow(1);

        $this->assertTrue($repository->updateUser(1, new UpdateUserCommand()));
        $this->assertSame($before, $this->userRow(1));
    }

    #[Test]
    public function testUpdateUserMarksAHandPickedTemplateAsAdminAssigned(): void
    {
        $repository = $this->sqliteRepository();
        // Otherwise the SSO group mapping would treat the template as its own and revoke it on login
        $this->seedUser(1, 'alice', '', ['perm_templ_source' => 'sso']);

        $this->assertTrue($repository->updateUser(1, new UpdateUserCommand(permissionTemplateId: 3)));

        $row = $this->userRow(1);
        $this->assertSame(3, (int)$row['perm_templ']);
        $this->assertSame('admin', $row['perm_templ_source']);
    }

    #[Test]
    public function testUpdateUserSwitchingToLdapDropsSsoLinksOfThatUserOnly(): void
    {
        $repository = $this->sqliteRepository();
        $this->seedUser(1, 'alice');
        $this->seedUser(2, 'bob');
        foreach ([1, 2] as $userId) {
            $this->sqlite->prepare('INSERT INTO oidc_user_links (user_id, provider_id, oidc_subject, username) VALUES (?, ?, ?, ?)')
                ->execute([$userId, 'idp', "sub$userId", "user$userId"]);
        }

        $this->assertTrue($repository->updateUser(1, new UpdateUserCommand(useLdap: true)));

        $row = $this->userRow(1);
        $this->assertSame('ldap', $row['auth_method']);
        $this->assertSame(1, (int)$row['use_ldap']);
        $this->assertSame([2], array_map('intval', $this->sqlite->query('SELECT user_id FROM oidc_user_links')->fetchAll(PDO::FETCH_COLUMN)));
    }

    #[Test]
    public function testUpdateUserResetsAuthMethodToSqlWhenUseLdapDisabled(): void
    {
        $repository = $this->sqliteRepository();
        $this->seedUser(1, 'alice', '', ['auth_method' => 'ldap', 'use_ldap' => 1]);

        $this->assertTrue($repository->updateUser(1, new UpdateUserCommand(useLdap: false)));

        $row = $this->userRow(1);
        $this->assertSame('sql', $row['auth_method']);
        $this->assertSame(0, (int)$row['use_ldap']);
    }

    #[Test]
    public function testUpdateUserPreservesExternalAuthMethodWhenDisablingLdap(): void
    {
        $repository = $this->sqliteRepository();
        $this->seedUser(1, 'alice', '', ['auth_method' => 'oidc']);
        $this->sqlite->exec("INSERT INTO oidc_user_links (user_id, provider_id, oidc_subject, username) VALUES (1, 'idp', 'sub1', 'alice')");

        $this->assertTrue($repository->updateUser(1, new UpdateUserCommand(useLdap: false)));

        $row = $this->userRow(1);
        $this->assertSame('oidc', $row['auth_method']);
        $this->assertSame(0, (int)$row['use_ldap']);
        $this->assertSame(1, (int)$this->sqlite->query('SELECT COUNT(*) FROM oidc_user_links')->fetchColumn());
    }

    #[Test]
    public function testUpdateUserIgnoresEmptyPassword(): void
    {
        $repository = $this->sqliteRepository();
        $this->seedUser(1, 'alice');

        foreach (['' => 'Name One', 'null' => 'Name Two'] as $key => $fullname) {
            $empty = $key === 'null' ? null : '';
            $this->assertTrue($repository->updateUser(1, new UpdateUserCommand(fullname: $fullname, password: $empty)));
            $this->assertSame('hash-alice', $this->userRow(1)['password']);
            $this->assertSame($fullname, $this->userRow(1)['fullname']);
        }

        // An empty password alone changes nothing
        $before = $this->userRow(1);
        $this->assertTrue($repository->updateUser(1, new UpdateUserCommand(password: '')));
        $this->assertSame($before, $this->userRow(1));
    }

    #[Test]
    public function testUpdateUserStillWritesNonEmptyPassword(): void
    {
        $repository = $this->sqliteRepository();
        $this->seedUser(1, 'alice');

        $this->assertTrue($repository->updateUser(1, new UpdateUserCommand(password: 'hashed-value')));

        $this->assertSame('hashed-value', $this->userRow(1)['password']);
    }

    private function seedSearchableUsers(): DbUserRepository
    {
        $repository = $this->sqliteRepository();
        $this->seedUser(1, 'alice', 'alice@example.com', ['fullname' => 'Alice Anderson', 'description' => 'first admin']);
        $this->seedUser(2, 'bob', 'bob@example.org', ['fullname' => 'Bob']);
        $this->seedUser(3, 'literal', '', ['fullname' => '100% _admin']);
        $this->seedUser(4, 'lookalike', '', ['fullname' => '100 Xadmin']);

        return $repository;
    }

    #[Test]
    public function testGetTotalUserCountCountsEveryUserWithoutASearch(): void
    {
        $repository = $this->seedSearchableUsers();

        $this->assertSame(4, $repository->getTotalUserCount());
        $this->assertSame(1, $repository->getTotalUserCount(2));
    }

    #[Test]
    public function testGetTotalUserCountSearchMatchesAnyListedColumnIgnoringCase(): void
    {
        $repository = $this->seedSearchableUsers();

        $this->assertSame(1, $repository->getTotalUserCount(null, 'ALICE'));
        $this->assertSame(1, $repository->getTotalUserCount(null, 'example.org'));
        $this->assertSame(1, $repository->getTotalUserCount(null, 'first admin'));
        $this->assertSame(0, $repository->getTotalUserCount(null, 'nobody'));
    }

    #[Test]
    public function testGetTotalUserCountIgnoresBlankSearch(): void
    {
        // An untrimmed '   ' would be searched as '%   %' and match nobody
        $this->assertSame(4, $this->seedSearchableUsers()->getTotalUserCount(null, '   '));
    }

    #[Test]
    public function testGetTotalUserCountCombinesRestrictionAndSearch(): void
    {
        $repository = $this->seedSearchableUsers();

        $this->assertSame(1, $repository->getTotalUserCount(1, 'alice'));
        $this->assertSame(0, $repository->getTotalUserCount(2, 'alice'));
    }

    #[Test]
    public function testGetUserDetailListSearchTreatsLikeWildcardsLiterally(): void
    {
        $repository = $this->seedSearchableUsers();

        $names = array_column($repository->getUserDetailList(false, null, null, null, null, '100% _admin'), 'username');

        // Unescaped, % and _ would also match "100 Xadmin"
        $this->assertSame(['literal'], $names);
        $this->assertSame(['alice', 'bob', 'literal', 'lookalike'], array_column($repository->getUserDetailList(false, null), 'username'));
        $this->assertSame(['bob'], array_column($repository->getUserDetailList(false, null, null, null, null, 'BOB'), 'username'));
    }

    #[Test]
    public function testGetUserDetailListFlagsOnlyUsersWithMfaEnabled(): void
    {
        $repository = $this->seedSearchableUsers();
        $this->sqlite->exec("INSERT INTO user_mfa (user_id, enabled, type) VALUES (1, 1, 'app'), (2, 0, 'app')");

        $mfa = array_column($repository->getUserDetailList(false, null), 'mfa_enabled', 'username');

        $this->assertSame(['alice' => true, 'bob' => false, 'literal' => false, 'lookalike' => false], $mfa);
    }

    /** @return \Psr\Log\AbstractLogger&object{errors: list<array{mixed, mixed}>} */
    private function recordingLogger(): \Psr\Log\AbstractLogger
    {
        return new class extends \Psr\Log\AbstractLogger {
            /** @var list<array{mixed, mixed}> */
            public array $errors = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->errors[] = [$level, $context['message'] ?? ''];
            }
        };
    }

    #[Test]
    public function testGetUserDetailListStaysQuietWhenTheMfaTableIsMissing(): void
    {
        $logger = $this->recordingLogger();
        $repository = $this->sqliteRepository($logger);
        $this->seedUser(1, 'alice');
        $this->sqlite->exec('DROP TABLE user_mfa');

        $this->assertSame(['alice'], array_column($repository->getUserDetailList(false, null), 'username'));
        $this->assertSame([], $logger->errors);
    }

    #[Test]
    public function testGetUserDetailListLogsAFailingMfaLookup(): void
    {
        $logger = $this->recordingLogger();
        $repository = $this->sqliteRepository($logger);
        $this->seedUser(1, 'alice');
        $this->sqlite->exec('DROP TABLE user_mfa');
        $this->sqlite->exec('CREATE TABLE user_mfa (user_id INTEGER)');

        $this->assertSame(['alice'], array_column($repository->getUserDetailList(false, null), 'username'));
        $this->assertCount(1, $logger->errors);
        $this->assertSame('error', $logger->errors[0][0]);
        $this->assertStringContainsString('enabled', (string)$logger->errors[0][1]);
    }

    /** @return array<string, array{string, string, bool}> */
    public static function mfaLookupErrors(): array
    {
        return [
            'pgsql boolean = integer' => ['42883', 'operator does not exist: boolean = integer', false],
            'pgsql missing column' => ['42703', 'column "enabled" does not exist', false],
            'pgsql missing table' => ['42P01', 'relation "user_mfa" does not exist', true],
            'mysql missing table' => ['42S02', "Table 'x.user_mfa' doesn't exist", true],
            'sqlite missing table' => ['HY000', 'no such table: user_mfa', true],
            'sqlite missing column' => ['HY000', 'no such column: enabled', false],
        ];
    }

    #[Test]
    #[DataProvider('mfaLookupErrors')]
    public function testOnlyAMissingTableCountsAsAnExpectedMfaLookupError(string $code, string $message, bool $expected): void
    {
        $error = new class ($message, $code) extends \PDOException {
            public function __construct(string $message, string $code)
            {
                parent::__construct($message);
                $this->code = $code;
            }
        };

        $isMissing = new \ReflectionMethod(DbUserRepository::class, 'isMissingMfaTable');

        $this->assertSame($expected, $isMissing->invoke(null, $error));
    }

    #[Test]
    public function testGetUserZonesReturnsTheZonesTheUserOwns(): void
    {
        $repository = $this->sqliteRepository();
        $this->seedUser(1, 'alice');
        $this->seedZone(1, 100, 1, 'a.example');
        $this->seedZone(2, 101, 1, 'b.example');
        $this->seedZone(3, 102, 2, 'c.example');

        // getUserZones has no ORDER BY, so compare sorted by id
        $zones = $repository->getUserZones(1);
        usort($zones, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
        $this->assertSame([['id' => 1, 'domain_id' => 100], ['id' => 2, 'domain_id' => 101]], $zones);
    }

    #[Test]
    public function testSearchMatchesTheUsernameColumnOnItsOwn(): void
    {
        $repository = $this->seedSearchableUsers();
        $this->seedUser(5, 'zqhandle', '', ['fullname' => 'Plain Person']);

        $this->assertSame(1, $repository->getTotalUserCount(null, 'zqhandle'));
        $this->assertSame(['zqhandle'], array_column($repository->getUserDetailList(false, null, null, null, null, 'ZQHANDLE'), 'username'));
    }

    #[Test]
    public function testSearchTermWithAQuoteIsBoundNotInterpolated(): void
    {
        $repository = $this->seedSearchableUsers();
        $this->seedUser(5, 'obrien', '', ['fullname' => "Pat O'Brien"]);

        $this->assertSame(1, $repository->getTotalUserCount(null, "o'brien"));
        $this->assertSame(['obrien'], array_column($repository->getUserDetailList(false, null, null, null, null, "O'BRIEN"), 'username'));
    }

    /**
     * Driver-SQL text guard: SQLite has no row locks, so this only pins that mysql and pgsql
     * lock the sender's domains rows before the first zones write.
     */
    #[DataProvider('rowLockDriverProvider')]
    #[Test]
    public function testTransferUserZonesLocksDomainRowsBeforeWriting(string $driver): void
    {
        $db = $this->createMock(PDO::class);
        $db->method('getAttribute')->willReturn($driver);
        $executed = [];
        $db->method('prepare')->willReturnCallback(function (string $sql) use (&$executed) {
            $stmt = $this->createMock(PDOStatement::class);
            $stmt->method('execute')->willReturnCallback(function (?array $params = null) use ($sql, &$executed) {
                $executed[] = [$sql, $params];
                return true;
            });
            $stmt->method('fetchAll')->willReturn([10, 20]);
            return $stmt;
        });

        $this->assertTrue((new DbUserRepository($db, new FakeConfiguration(), false))->transferUserZones(1, 2));

        $locked = [];
        foreach ($executed as [$sql, $params]) {
            if (preg_match('/^\s*(DELETE|UPDATE)\b/', $sql)) {
                break;
            }
            if (str_contains($sql, 'SELECT id FROM domains')) {
                $this->assertStringEndsWith(' FOR UPDATE', $sql);
                $locked[] = $params[':id'];
            }
        }
        $this->assertSame([10, 20], $locked, 'every zone of the sender is locked before the first write');
    }

    public static function rowLockDriverProvider(): array
    {
        return ['mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    #[Test]
    public function testTransferUserZonesMovesZonesAndLeavesOneRowPerZone(): void
    {
        $repository = $this->sqliteRepository();
        $this->seedZone(1, 10, 1, 'a.example');   // plain move
        $this->seedZone(2, 11, 1, 'b.example');   // receiver holds an unnamed row: the name must survive
        $this->seedZone(3, 11, 2, null);
        $this->seedZone(4, 12, 1, null);          // receiver already owns it by name: sender row goes
        $this->seedZone(5, 12, 2, 'c.example');
        $this->seedZone(6, 13, 3, 'd.example');   // another user's zone is untouched

        $this->assertTrue($repository->transferUserZones(1, 2));

        $this->assertSame([1 => 2, 2 => 2, 5 => 2, 6 => 3], $this->zoneOwners());
        $this->assertSame('b.example', $this->sqlite->query('SELECT zone_name FROM zones WHERE id = 2')->fetchColumn());
        $this->assertSame([], $repository->getUserZones(1));
    }
}
