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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\EditUserController;
use Poweradmin\Application\Http\Request;
use Poweradmin\Application\Service\PasswordChangeService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Repository\UserRepository;
use Poweradmin\Domain\Service\PermissionService;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Repository\DbPermissionTemplateRepository;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Own-profile save of the edit user form: the submitted sign-in method is judged against the
 * stored one, and a move needs the current password (or is refused for non-local accounts).
 */
#[CoversClass(EditUserController::class)]
class EditUserControllerOwnSignInMethodTest extends TestCase
{
    private const SELF = 5;
    private const PASSWORD = 'Current-pass-1';

    /**
     * @param array<string, string> $post
     * @param list<string> $granted
     * @return array{0: ?string, 1: array<string, mixed>} refusal message and the prepared params
     */
    private function save(string $authType, array $post, bool $ldapEnabled, array $granted = ['user_edit_own']): array
    {
        $controller = $this->controller($authType, $post, $ldapEnabled, $granted);

        $params = (new ReflectionMethod(EditUserController::class, 'prepareUserData'))->invoke($controller, self::SELF);
        $params['password'] = '';
        $error = (new ReflectionMethod(EditUserController::class, 'ownIdentityChangeError'))->invoke($controller, self::SELF, $params);

        return [$error, $params];
    }

    /**
     * @param array<string, string> $post
     * @param list<string> $granted
     * @return EditUserController&MockObject
     */
    private function controller(string $authType, array $post, bool $ldapEnabled, array $granted, bool $syncUserInfo = false): EditUserController
    {
        $stored = [
            'uid' => self::SELF, 'username' => 'jane', 'fullname' => 'Jane', 'email' => 'jane@example.org',
            'tpl_id' => 2, 'auth_type' => $authType, 'use_ldap' => $ldapEnabled && $authType === 'ldap' ? 1 : 0,
        ];

        $repository = $this->createMock(UserRepository::class);
        $repository->method('getUserDetailList')->willReturn([$stored]);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('hasPermission')->willReturnCallback(
            static fn (int $id, string $permission): bool => in_array($permission, $granted, true)
        );

        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(
            static fn (string $group, string $key, mixed $default = null): mixed => match (true) {
                $group === 'ldap' && $key === 'enabled' => $ldapEnabled,
                $group === 'ldap' && $key === 'sync_user_info' => $syncUserInfo,
                default => $default,
            }
        );

        $fields = $post + ['username' => 'jane', 'fullname' => 'Jane Q', 'email' => 'jane@example.org', 'description' => ''];
        $request = $this->createMock(Request::class);
        $request->method('getPostParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $fields[$key] ?? $default
        );

        $context = $this->createMock(UserContextService::class);
        $context->method('getLoggedInUserId')->willReturn(self::SELF);

        $passwords = $this->createMock(PasswordChangeService::class);
        $passwords->method('confirmCurrentPassword')->willReturnCallback(
            static fn (string $given): array => $given === self::PASSWORD ? [true, ''] : [false, 'You did not enter the correct current password.']
        );

        $templates = $this->createMock(DbPermissionTemplateRepository::class);

        /** @var EditUserController&MockObject $controller */
        $controller = $this->getMockBuilder(EditUserController::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['createUserRepository', 'createPermissionService', 'setValidationConstraints', 'doValidateRequest'])
            ->getMock();
        $controller->method('createUserRepository')->willReturn($repository);
        $controller->method('createPermissionService')->willReturn($permissions);

        foreach (
            [
                [BaseController::class, 'config', $config],
                [BaseController::class, 'userContextService', $context],
                [EditUserController::class, 'request', $request],
                [EditUserController::class, 'userContextService', $context],
                [EditUserController::class, 'passwordChangeService', $passwords],
                [EditUserController::class, 'permissionTemplateRepository', $templates],
            ] as [$class, $property, $value]
        ) {
            (new ReflectionProperty($class, $property))->setValue($controller, $value);
        }

        return $controller;
    }

    public function testAnLdapSuperuserWithAnEmptySyncedEmailPassesValidationWithoutTheCheckbox(): void
    {
        $controller = $this->controller('ldap', ['email' => ''], true, ['user_edit_own', 'user_edit_others', 'user_is_ueberuser'], true);
        $constraints = null;
        $controller->method('setValidationConstraints')->willReturnCallback(static function (array $given) use (&$constraints): void {
            $constraints = $given;
        });
        $controller->method('doValidateRequest')->willReturn(true);

        (new ReflectionMethod(EditUserController::class, 'validateInput'))->invoke($controller, self::SELF);

        $this->assertIsArray($constraints);
        $this->assertArrayNotHasKey('email', $constraints);
    }

    public function testAnLdapAccountWithAnEmptySyncedEmailStillNeedsOneWhenTheCheckboxIsOfferedAndCleared(): void
    {
        $controller = $this->controller('ldap', ['email' => ''], true, ['user_edit_own', 'user_edit_others'], true);
        $constraints = null;
        $controller->method('setValidationConstraints')->willReturnCallback(static function (array $given) use (&$constraints): void {
            $constraints = $given;
        });
        $controller->method('doValidateRequest')->willReturn(true);

        (new ReflectionMethod(EditUserController::class, 'validateInput'))->invoke($controller, self::SELF);

        $this->assertArrayHasKey('email', $constraints);
    }

    public function testAnLdapAccountWithoutTheCheckboxSavesOtherFields(): void
    {
        [$error, $params] = $this->save('ldap', [], true, ['user_edit_own', 'user_edit_others', 'user_is_ueberuser']);

        $this->assertNull($error);
        $this->assertSame('Jane Q', $params['fullname']);
        $this->assertTrue((bool)$params['use_ldap']);
    }

    public function testAnLdapAccountWhileLdapIsDisabledInConfigSavesOtherFields(): void
    {
        [$error, $params] = $this->save('ldap', [], false);

        $this->assertNull($error);
        $this->assertTrue((bool)$params['use_ldap']);
    }

    public function testASqlAccountTurningLdapOnNeedsTheCurrentPassword(): void
    {
        [$error] = $this->save('sql', ['use_ldap' => '1'], true, ['user_edit_own', 'user_edit_others']);

        $this->assertSame('You did not enter the correct current password.', $error);
    }

    public function testASqlAccountTurningLdapOnWithAWrongPasswordIsRefused(): void
    {
        [$error] = $this->save('sql', ['use_ldap' => '1', 'current_password' => 'guess'], true, ['user_edit_own', 'user_edit_others']);

        $this->assertSame('You did not enter the correct current password.', $error);
    }

    public function testASqlAccountTurningLdapOnWithTheCurrentPasswordIsAccepted(): void
    {
        [$error, $params] = $this->save('sql', ['use_ldap' => '1', 'current_password' => self::PASSWORD], true, ['user_edit_own', 'user_edit_others']);

        $this->assertNull($error);
        $this->assertTrue((bool)$params['use_ldap']);
    }

    public function testASqlAccountKeepingItsMethodNeedsNoPassword(): void
    {
        [$error] = $this->save('sql', [], true, ['user_edit_own', 'user_edit_others']);

        $this->assertNull($error);
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    public static function nonLocalMoves(): array
    {
        return [
            'ldap to sql' => ['ldap', []],
            'oidc to ldap' => ['oidc', ['use_ldap' => '1']],
            'saml to ldap' => ['saml', ['use_ldap' => '1']],
        ];
    }

    /** @param array<string, string> $post */
    #[DataProvider('nonLocalMoves')]
    public function testAnAccountThatIsNotLocalCannotMoveItsOwnMethod(string $authType, array $post): void
    {
        [$error] = $this->save($authType, $post, true, ['user_edit_own', 'user_edit_others']);

        $this->assertSame('Authentication settings can only be changed by an administrator', $error);
    }
}
