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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\EditUserController;
use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Service\PasswordPolicyService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Repository\UserRepository;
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
        $repository = $this->createMock(UserRepository::class);
        $repository->method('getUserDetailList')->willReturn([['uid' => self::TARGET, 'username' => 'jane', 'auth_type' => 'sql', 'use_ldap' => 0]]);

        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(static fn (string $group, string $key, mixed $default = null): mixed => $default);

        $request = $this->createMock(Request::class);
        $request->method('getPostParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $key === 'password' ? $posted : $default);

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
            ->onlyMethods(['createUserRepository', 'setMessage'])
            ->getMock();
        $controller->method('createUserRepository')->willReturn($repository);
        $controller->method('setMessage')->willReturnCallback(static function (string $script, string $type, string $content) use (&$messages): void {
            $messages[] = $content;
        });

        foreach (
            [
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
