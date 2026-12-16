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

namespace Poweradmin\Tests\Unit\Application\Controller\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\Api\AbstractApiController;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Service\PasswordChangeService;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\UserManagementService;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * PUT /api/v{1,2}/users/{id} by an API key on its own account: a new password, email or
 * username or sign-in method needs current_password, as the web form does. Basic auth is exempt.
 */
class UsersControllerOwnCredentialProofTest extends TestCase
{
    private const SELF = 7;
    private const OTHER = 8;
    private const CURRENT = 'Current-pass-1';

    /** @var UserManagementService&MockObject */
    private UserManagementService $users;

    private string $authMethod = 'sql';
    private int $storedUseLdap = 0;

    /** @return array<string, array{class-string}> */
    public static function controllers(): array
    {
        return [
            'v2' => [\Poweradmin\Application\Controller\Api\V2\UsersController::class],
            'v1' => [\Poweradmin\Application\Controller\Api\V1\UsersController::class],
        ];
    }

    protected function setUp(): void
    {
        $this->users = $this->createMock(UserManagementService::class);
    }

    #[DataProvider('controllers')]
    public function testAKeyChangingItsOwnPasswordWithoutTheCurrentOneIsRefused(string $class): void
    {
        $this->users->expects($this->never())->method('updateUser');

        $response = $this->put($class, ['password' => 'Brand-new-pass-9']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('current_password is required to change your own password, email or username', (string)$response->getContent());
    }

    #[DataProvider('controllers')]
    public function testTheCurrentPasswordLetsTheChangeThrough(string $class): void
    {
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => true, 'user_id' => self::SELF, 'message' => 'ok']);

        $this->assertSame(200, $this->put($class, ['password' => 'Brand-new-pass-9', 'current_password' => self::CURRENT])->getStatusCode());
    }

    #[DataProvider('controllers')]
    public function testAWrongCurrentPasswordIsRefused(string $class): void
    {
        $this->users->expects($this->never())->method('updateUser');

        $response = $this->put($class, ['password' => 'Brand-new-pass-9', 'current_password' => 'guess']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('You did not enter the correct current password.', (string)$response->getContent());
    }

    #[DataProvider('controllers')]
    public function testAPasswordResentUnchangedStillNeedsTheCurrentPassword(string $class): void
    {
        $this->users->expects($this->never())->method('updateUser');

        $this->assertSame(403, $this->put($class, ['password' => self::CURRENT, 'description' => 'edited'])->getStatusCode());
    }

    /** @return array<string, array{class-string, mixed}> */
    public static function falsyPasswords(): array
    {
        $out = [];
        foreach (self::controllers() as $name => [$class]) {
            foreach (['string zero' => '0', 'int zero' => 0, 'empty array' => []] as $label => $value) {
                $out[$name . ' ' . $label] = [$class, $value];
            }
        }

        return $out;
    }

    #[DataProvider('falsyPasswords')]
    public function testFalsyPasswordValuesStillNeedTheCurrentPassword(string $class, mixed $value): void
    {
        $this->users->expects($this->never())->method('updateUser');

        $this->assertSame(403, $this->put($class, ['password' => $value])->getStatusCode());
    }

    #[DataProvider('controllers')]
    public function testAnLdapAccountSettingAPasswordStillNeedsTheCurrentPassword(string $class): void
    {
        $this->authMethod = 'ldap';
        $this->users->expects($this->never())->method('updateUser');

        $this->assertSame(403, $this->put($class, ['password' => 'Brand-new-pass-9'])->getStatusCode());
    }

    #[DataProvider('controllers')]
    public function testAnLdapAccountSettingAFalsyPasswordStillNeedsTheCurrentPassword(string $class): void
    {
        $this->authMethod = 'ldap';
        $this->users->expects($this->never())->method('updateUser');

        $this->assertSame(403, $this->put($class, ['password' => '0'])->getStatusCode());
    }

    #[DataProvider('controllers')]
    public function testAnOidcAccountIsNotAskedForACurrentPassword(string $class): void
    {
        $this->authMethod = 'oidc';
        // A refusal from the service proves the gate let the request reach it
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => false, 'message' => 'reached', 'status' => 409]);

        $this->assertSame(409, $this->put($class, ['password' => 'Brand-new-pass-9'])->getStatusCode());
    }

    #[DataProvider('controllers')]
    public function testNonCredentialFieldsNeedNoCurrentPassword(string $class): void
    {
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => true, 'user_id' => self::SELF, 'message' => 'ok']);

        $this->assertSame(200, $this->put($class, ['description' => 'edited'])->getStatusCode());
    }

    #[DataProvider('controllers')]
    public function testAnEmailChangeNeedsTheCurrentPassword(string $class): void
    {
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => true, 'user_id' => self::SELF, 'message' => 'ok']);

        $this->assertSame(403, $this->put($class, ['email' => 'new@example.com'])->getStatusCode());
        $this->assertSame(200, $this->put($class, ['email' => 'new@example.com', 'current_password' => self::CURRENT])->getStatusCode());
    }

    #[DataProvider('controllers')]
    public function testAnUnchangedEmailNeedsNothing(string $class): void
    {
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => true, 'user_id' => self::SELF, 'message' => 'ok']);

        $this->assertSame(200, $this->put($class, ['email' => 'carol@example.com'])->getStatusCode());
    }

    #[DataProvider('controllers')]
    public function testAnLdapAccountCannotChangeItsEmail(string $class): void
    {
        $this->authMethod = 'ldap';
        $this->users->expects($this->never())->method('updateUser');

        $response = $this->put($class, ['email' => 'new@example.com', 'current_password' => self::CURRENT]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('Authentication settings can only be changed by an administrator', (string)$response->getContent());
    }

    #[DataProvider('controllers')]
    public function testAnLdapAccountCannotTurnLdapOffAndSetAPasswordWithoutProof(string $class): void
    {
        $this->authMethod = 'ldap';
        $this->storedUseLdap = 1;
        $this->users->expects($this->never())->method('updateUser');

        $response = $this->put($class, ['use_ldap' => false, 'password' => 'Attacker-pass-1']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('Authentication settings can only be changed by an administrator', (string)$response->getContent());
    }

    #[DataProvider('controllers')]
    public function testASqlAccountTurningLdapOnNeedsTheCurrentPassword(string $class): void
    {
        $this->users->expects($this->never())->method('updateUser');

        $response = $this->put($class, ['use_ldap' => true]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('current_password is required to change your own password, email or username', (string)$response->getContent());
    }

    #[DataProvider('controllers')]
    public function testASqlAccountTurningLdapOnWithTheCurrentPasswordReachesTheService(string $class): void
    {
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => true, 'user_id' => self::SELF, 'message' => 'ok']);

        $this->assertSame(200, $this->put($class, ['use_ldap' => true, 'current_password' => self::CURRENT])->getStatusCode());
    }

    #[DataProvider('controllers')]
    public function testASqlAccountTurningLdapOnWithAWrongCurrentPasswordIsRefused(string $class): void
    {
        $this->users->expects($this->never())->method('updateUser');

        $this->assertSame(403, $this->put($class, ['use_ldap' => true, 'current_password' => 'guess'])->getStatusCode());
    }

    #[DataProvider('controllers')]
    public function testAnUnchangedUseLdapValueIsNotGated(string $class): void
    {
        $this->users->expects($this->exactly(2))->method('updateUser')->willReturn(['success' => true, 'user_id' => self::SELF, 'message' => 'ok']);

        $this->assertSame(200, $this->put($class, ['use_ldap' => false, 'description' => 'edited'])->getStatusCode());

        $this->authMethod = 'ldap';
        $this->storedUseLdap = 1;
        $this->assertSame(200, $this->put($class, ['use_ldap' => true, 'description' => 'edited'])->getStatusCode());
    }

    #[DataProvider('controllers')]
    public function testAnUnparseableUseLdapOnAnLdapAccountIsAChange(string $class): void
    {
        $this->authMethod = 'ldap';
        $this->storedUseLdap = 1;
        $this->users->expects($this->never())->method('updateUser');

        foreach (['maybe', null, ['x']] as $value) {
            $response = $this->put($class, ['use_ldap' => $value]);
            $this->assertSame(403, $response->getStatusCode());
            $this->assertStringContainsString('Authentication settings can only be changed by an administrator', (string)$response->getContent());
        }
    }

    #[DataProvider('controllers')]
    public function testAnLdapMethodWithAClearedStoredFlagIsStillAChangeWhenTheFlagIsSet(string $class): void
    {
        $this->authMethod = 'ldap';
        $this->storedUseLdap = 0;
        $this->users->expects($this->never())->method('updateUser');

        $response = $this->put($class, ['use_ldap' => true]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('Authentication settings can only be changed by an administrator', (string)$response->getContent());
    }

    #[DataProvider('controllers')]
    public function testAUseLdapOfTwoDiffersFromTheStoredFlag(string $class): void
    {
        $this->authMethod = 'ldap';
        $this->storedUseLdap = 1;
        $this->users->expects($this->never())->method('updateUser');

        $this->assertSame(403, $this->put($class, ['use_ldap' => 2])->getStatusCode());
    }

    #[DataProvider('controllers')]
    public function testAnArrayUseLdapOnASqlAccountNeedsTheCurrentPassword(string $class): void
    {
        $this->users->expects($this->never())->method('updateUser');

        $this->assertSame(403, $this->put($class, ['use_ldap' => ['x']])->getStatusCode());
    }

    /** @return array<string, array{string}> */
    public static function externalMethods(): array
    {
        return ['oidc' => ['oidc'], 'saml' => ['saml']];
    }

    /** @return array<string, array{class-string, string}> */
    public static function externalMethodsPerController(): array
    {
        $out = [];
        foreach (self::controllers() as $name => [$class]) {
            foreach (self::externalMethods() as $method => [$m]) {
                $out[$name . ' ' . $method] = [$class, $m];
            }
        }

        return $out;
    }

    #[DataProvider('externalMethodsPerController')]
    public function testAnExternalAccountCannotBeMovedToLdapByItsKey(string $class, string $method): void
    {
        $this->authMethod = $method;
        $this->users->expects($this->never())->method('updateUser');

        $response = $this->put($class, ['use_ldap' => true]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('Authentication settings can only be changed by an administrator', (string)$response->getContent());
    }

    #[DataProvider('externalMethodsPerController')]
    public function testTurningLdapOffOnAnExternalAccountIsNotGated(string $class, string $method): void
    {
        $this->authMethod = $method;
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => true, 'user_id' => self::SELF, 'message' => 'ok']);

        $this->assertSame(200, $this->put($class, ['use_ldap' => false])->getStatusCode());
    }

    #[DataProvider('controllers')]
    public function testAnAdminEditingAnotherUserIsUnaffected(string $class): void
    {
        // A refusal from the service proves the gate let the request reach it
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => false, 'message' => 'reached', 'status' => 409]);

        $this->assertSame(409, $this->put($class, ['password' => 'Brand-new-pass-9', 'email' => 'new@example.com'], target: self::OTHER)->getStatusCode());
    }

    #[DataProvider('controllers')]
    public function testBasicAuthIsUnaffected(string $class): void
    {
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => true, 'user_id' => self::SELF, 'message' => 'ok']);

        $this->assertSame(200, $this->put($class, ['password' => 'Brand-new-pass-9', 'email' => 'new@example.com'], byKey: false)->getStatusCode());
    }

    /**
     * @param class-string $class
     * @param array<string, mixed> $body
     */
    private function put(string $class, array $body, int $target = self::SELF, bool $byKey = true): JsonResponse
    {
        $controller = (new ReflectionClass($class))->newInstanceWithoutConstructor();

        $permissions = $this->createMock(ApiPermissionService::class);
        $permissions->method('canEditUser')->willReturn(true);
        $permissions->method('canEditUserPassword')->willReturn(true);
        // The key's owner holds user_edit_others, so SelfEditFieldGuard lets use_ldap through
        $permissions->method('userHasPermission')->willReturn(true);

        $stored = ['id' => $target, 'username' => 'carol', 'email' => 'carol@example.com', 'auth_method' => $this->authMethod, 'use_ldap' => $this->storedUseLdap];
        $lookup = $this->createMock(DbUserRepository::class);
        $lookup->method('getUserById')->willReturn($stored);

        $passwords = $this->createMock(PasswordChangeService::class);
        $passwords->method('confirmPasswordOfUser')->willReturnCallback(
            static fn(int $id, string $password): array => $password === self::CURRENT
                ? [true, '']
                : [false, 'You did not enter the correct current password.']
        );

        foreach (
            [
                [$class, 'apiPermissionService', $permissions],
                [$class, 'userManagementService', $this->users],
                [$class, 'userRepository', $lookup],
                [PublicApiController::class, 'passwordChangeService', $passwords],
                [PublicApiController::class, 'pathParameters', ['id' => $target]],
                [PublicApiController::class, 'authenticatedUserId', self::SELF],
                [PublicApiController::class, 'authenticatedByApiKey', $byKey],
                [AbstractApiController::class, 'request', new Request([], [], [], [], [], [], json_encode($body))],
            ] as [$owner, $property, $value]
        ) {
            (new ReflectionProperty($owner, $property))->setValue($controller, $value);
        }

        return (new ReflectionMethod($class, 'updateUser'))->invoke($controller);
    }
}
