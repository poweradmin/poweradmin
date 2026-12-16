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
namespace Poweradmin\Tests\Unit\Application\Controller;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\EditUserController;
use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Service\PasswordChangeService;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Own-profile gate of EditUserController::updateUser(), called through reflection as the
 * controller has no test seam on this branch: moving your own sign-in method needs the password.
 */
class EditUserControllerOwnSignInMethodTest extends TestCase
{
    private const CURRENT = 'Current-pass-1';
    private const REFUSAL = 'Authentication settings can only be changed by an administrator';

    /** @param array<string, mixed> $stored */
    private function gate(array $stored, bool $useLdap, ?string $currentPassword, bool $expectProofCheck): ?string
    {
        $controller = (new ReflectionClass(EditUserController::class))->newInstanceWithoutConstructor();

        $request = $this->createMock(Request::class);
        $request->method('getPostParam')->willReturnCallback(
            static fn(string $key, mixed $default = null): mixed => $key === 'current_password' && $currentPassword !== null ? $currentPassword : $default
        );
        $passwords = $this->createMock(PasswordChangeService::class);
        $passwords->expects($expectProofCheck ? $this->once() : $this->never())->method('confirmCurrentPassword')->willReturnCallback(
            static fn(string $password): array => $password === self::CURRENT ? [true, ''] : [false, 'You did not enter the correct current password.']
        );

        (new ReflectionProperty(EditUserController::class, 'request'))->setValue($controller, $request);
        (new ReflectionProperty(EditUserController::class, 'passwordChangeService'))->setValue($controller, $passwords);

        $params = ['username' => 'jane', 'email' => 'jane@example.org', 'use_ldap' => $useLdap];

        return (new ReflectionMethod(EditUserController::class, 'ownIdentityChangeError'))->invoke($controller, $stored, $params);
    }

    /** @return array<string, mixed> */
    private static function stored(string $method): array
    {
        return ['username' => 'jane', 'email' => 'jane@example.org', 'auth_type' => $method, 'use_ldap' => $method === 'ldap' ? 1 : 0];
    }

    public function testASqlAccountTurningLdapOnNeedsTheCurrentPassword(): void
    {
        $this->assertSame('You did not enter the correct current password.', $this->gate(self::stored('sql'), true, null, true));
    }

    public function testASqlAccountTurningLdapOnWithAWrongPasswordIsRefused(): void
    {
        $this->assertSame('You did not enter the correct current password.', $this->gate(self::stored('sql'), true, 'guess', true));
    }

    public function testASqlAccountTurningLdapOnWithTheRightPasswordPasses(): void
    {
        $this->assertNull($this->gate(self::stored('sql'), true, self::CURRENT, true));
    }

    public function testASqlAccountKeepingSqlNeedsNoPassword(): void
    {
        $this->assertNull($this->gate(self::stored('sql'), false, null, false));
    }

    /** @return array<string, array{string, bool}> */
    public static function nonLocalSwitches(): array
    {
        return ['ldap to sql' => ['ldap', false], 'oidc to ldap' => ['oidc', true], 'saml to ldap' => ['saml', true]];
    }

    #[DataProvider('nonLocalSwitches')]
    public function testAnAccountWithoutALocalPasswordCannotMoveItsMethod(string $method, bool $useLdap): void
    {
        $this->assertSame(self::REFUSAL, $this->gate(self::stored($method), $useLdap, self::CURRENT, false));
    }

    public function testAnLdapAccountKeepingLdapPasses(): void
    {
        $this->assertNull($this->gate(self::stored('ldap'), true, null, false));
    }

    public function testAnLdapSuperuserOwnProfileWithNoCheckboxPostedKeepsLdapAndSaves(): void
    {
        $stored = self::stored('ldap');
        $useLdap = EditUserController::submittedUseLdap($stored, true, false, false);

        $this->assertTrue($useLdap);
        $this->assertNull($this->gate($stored, $useLdap, null, false));
    }

    public function testAnOwnProfileWithoutTheCheckboxKeepsASqlMethodToo(): void
    {
        $this->assertFalse(EditUserController::submittedUseLdap(self::stored('sql'), true, false, true));
    }

    public function testTheCheckboxIsHonouredWhenOffered(): void
    {
        $this->assertTrue(EditUserController::submittedUseLdap(self::stored('sql'), true, true, true));
        $this->assertFalse(EditUserController::submittedUseLdap(self::stored('ldap'), true, true, false));
    }

    public function testAnotherUsersProfileTakesThePostedFlag(): void
    {
        $this->assertFalse(EditUserController::submittedUseLdap(self::stored('ldap'), false, false, false));
    }

    /**
     * A restricted user whose stored use_ldap reads 0 while LDAP is disabled must still
     * keep the ldap method through prepareUserData(). Separate process: verifyPermission() caches in a static.
     */
    #[RunInSeparateProcess]
    public function testARestrictedLdapUserKeepsLdapThroughPrepareUserDataWhileLdapIsDisabled(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, fullname TEXT, email TEXT, description TEXT, active INTEGER, perm_templ INTEGER, use_ldap INTEGER, auth_method TEXT)");
        $db->exec("CREATE TABLE perm_items (id INTEGER PRIMARY KEY, name TEXT)");
        $db->exec("CREATE TABLE perm_templ (id INTEGER PRIMARY KEY, name TEXT, descr TEXT, template_type TEXT)");
        $db->exec("CREATE TABLE perm_templ_items (id INTEGER PRIMARY KEY, templ_id INTEGER, perm_id INTEGER)");
        $db->exec("CREATE TABLE user_groups (id INTEGER PRIMARY KEY, name TEXT, perm_templ INTEGER)");
        $db->exec("CREATE TABLE user_group_members (id INTEGER PRIMARY KEY, group_id INTEGER, user_id INTEGER)");
        $db->exec("INSERT INTO perm_items (id, name) VALUES (1, 'user_edit_own')");
        $db->exec("INSERT INTO perm_templ (id, name, descr, template_type) VALUES (1, 'self', '', 'user')");
        $db->exec("INSERT INTO perm_templ_items (templ_id, perm_id) VALUES (1, 1)");
        $db->exec("INSERT INTO users (id, username, fullname, email, description, active, perm_templ, use_ldap, auth_method) VALUES (2, 'jane', 'Jane', 'jane@example.org', '', 1, 1, 1, 'ldap')");
        $_SESSION['userid'] = 2;

        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(static fn(string $group, string $key, mixed $default = null): mixed => $default);
        $request = $this->createMock(Request::class);
        $post = ['username' => 'jane', 'fullname' => 'Jane Q', 'email' => 'jane@example.org', 'description' => ''];
        $request->method('getPostParam')->willReturnCallback(static fn(string $key, mixed $default = null): mixed => $post[$key] ?? $default);

        $controller = (new ReflectionClass(EditUserController::class))->newInstanceWithoutConstructor();
        foreach (['db' => $db, 'config' => $config, 'request' => $request, 'userContextService' => new UserContextService()] as $property => $value) {
            (new ReflectionProperty(EditUserController::class, $property))->setValue($controller, $value);
        }

        $params = (new ReflectionMethod(EditUserController::class, 'prepareUserData'))->invoke($controller, 2);
        $stored = ['username' => 'jane', 'email' => 'jane@example.org', 'auth_type' => 'ldap'];

        $this->assertTrue($params['use_ldap']);
        $this->assertFalse(EditUserController::changesSignInMethod($stored, $params));
    }
}
