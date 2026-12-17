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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\EditUserController;
use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Service\PasswordPolicyService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The password policy runs on whatever another user's password is set to, including "0",
 * which empty() treats as no password at all.
 */
#[CoversClass(EditUserController::class)]
class EditUserControllerPasswordPolicyTest extends TestCase
{
    private const CALLER = 5;
    private const TARGET = 9;

    /**
     * @return array{0: bool, 1: list<string>, 2: int} result, messages set, policy calls
     */
    private function check(mixed $posted, array $policyErrors = ['Password must be at least 8 characters long']): array
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, fullname TEXT, email TEXT, description TEXT, active INTEGER, perm_templ INTEGER, use_ldap INTEGER, auth_method TEXT)");
        $db->exec("CREATE TABLE perm_templ (id INTEGER PRIMARY KEY, name TEXT, descr TEXT, template_type TEXT)");
        $db->exec("CREATE TABLE user_groups (id INTEGER PRIMARY KEY, name TEXT, perm_templ INTEGER)");
        $db->exec("CREATE TABLE user_group_members (id INTEGER PRIMARY KEY, group_id INTEGER, user_id INTEGER)");
        $db->exec("INSERT INTO perm_templ (id, name, descr, template_type) VALUES (1, 'basic', '', 'user')");
        $db->exec("INSERT INTO users (id, username, fullname, email, description, active, perm_templ, use_ldap, auth_method) VALUES (9, 'jane', 'Jane', 'jane@example.org', '', 1, 1, 0, 'sql')");
        $_SESSION['userid'] = self::CALLER;

        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(static fn(string $group, string $key, mixed $default = null): mixed => $default);

        $request = $this->createMock(Request::class);
        $request->method('getPostParam')->willReturnCallback(static fn(string $key, mixed $default = null): mixed => $key === 'password' ? $posted : $default);

        $context = $this->createMock(UserContextService::class);
        $context->method('getLoggedInUserId')->willReturn(self::CALLER);

        $calls = 0;
        $policy = $this->createMock(PasswordPolicyService::class);
        $policy->method('validatePassword')->willReturnCallback(static function (string $password) use (&$calls, $policyErrors): array {
            $calls++;
            return $policyErrors;
        });

        $messages = [];
        /** @var EditUserController&MockObject $controller */
        $controller = $this->getMockBuilder(EditUserController::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['setMessage'])
            ->getMock();
        $controller->method('setMessage')->willReturnCallback(static function (string $script, string $type, string $content) use (&$messages): void {
            $messages[] = $content;
        });

        foreach (
            [
                [BaseController::class, 'db', $db],
                [BaseController::class, 'config', $config],
                [EditUserController::class, 'request', $request],
                [EditUserController::class, 'userContextService', $context],
                [EditUserController::class, 'policyService', $policy],
            ] as [$class, $property, $value]
        ) {
            (new ReflectionProperty($class, $property))->setValue($controller, $value);
        }

        $passed = (new ReflectionMethod(EditUserController::class, 'validatePasswordPolicy'))->invoke($controller, self::TARGET);

        return [$passed, $messages, $calls];
    }

    public function testAPasswordOfZeroIsRefusedByThePolicy(): void
    {
        [$passed, $messages, $calls] = $this->check('0');

        $this->assertFalse($passed);
        $this->assertSame(['Password must be at least 8 characters long'], $messages);
        $this->assertSame(1, $calls);
    }

    public function testAPasswordThatMeetsThePolicyPasses(): void
    {
        [$passed, , $calls] = $this->check('0', []);

        $this->assertTrue($passed);
        $this->assertSame(1, $calls);
    }

    public function testAnEmptyPasswordLeavesTheStoredOneAlone(): void
    {
        [$passed, , $calls] = $this->check('');

        $this->assertTrue($passed);
        $this->assertSame(0, $calls);
    }

    public function testAnAbsentPasswordLeavesTheStoredOneAlone(): void
    {
        [$passed, , $calls] = $this->check(null);

        $this->assertTrue($passed);
        $this->assertSame(0, $calls);
    }
}
