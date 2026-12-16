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

namespace Poweradmin\Tests\Unit\Application\Controller\Api\V2;

use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\Api\AbstractApiController;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Controller\Api\V2\UsersController;
use Poweradmin\Application\Service\PasswordChangeService;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Repository\UserRepository;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\UserManagementService;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\JsonResponse;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * PUT /api/v2/users/{id} by an API key on its own account: a new password, email or
 * username needs current_password, as the web form does. Basic auth is exempt.
 */
class UsersControllerOwnCredentialProofTest extends TestCase
{
    private const SELF = 7;
    private const OTHER = 8;
    private const CURRENT = 'Current-pass-1';

    /** @var UserManagementService&MockObject */
    private UserManagementService $users;

    private string $authMethod = 'sql';

    protected function setUp(): void
    {
        $this->users = $this->createMock(UserManagementService::class);
    }

    public function testAKeyChangingItsOwnPasswordWithoutTheCurrentOneIsRefused(): void
    {
        $this->users->expects($this->never())->method('updateUser');

        $response = $this->put(['password' => 'Brand-new-pass-9']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('current_password is required to change your own password, email or username', $this->messageOf($response));
    }

    public function testTheCurrentPasswordLetsTheChangeThrough(): void
    {
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => true, 'user_id' => self::SELF, 'message' => 'ok']);

        $this->assertSame(200, $this->put(['password' => 'Brand-new-pass-9', 'current_password' => self::CURRENT])->getStatusCode());
    }

    public function testAWrongCurrentPasswordIsRefused(): void
    {
        $this->users->expects($this->never())->method('updateUser');

        $response = $this->put(['password' => 'Brand-new-pass-9', 'current_password' => 'guess']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('You did not enter the correct current password.', $this->messageOf($response));
    }

    public function testAPasswordResentUnchangedStillNeedsTheCurrentPassword(): void
    {
        $this->users->expects($this->never())->method('updateUser');

        $this->assertSame(403, $this->put(['password' => self::CURRENT, 'description' => 'edited'])->getStatusCode());
    }

    public function testNonCredentialFieldsNeedNoCurrentPassword(): void
    {
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => true, 'user_id' => self::SELF, 'message' => 'ok']);

        $this->assertSame(200, $this->put(['description' => 'edited'])->getStatusCode());
    }

    public function testAnEmailChangeNeedsTheCurrentPassword(): void
    {
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => true, 'user_id' => self::SELF, 'message' => 'ok']);

        $this->assertSame(403, $this->put(['email' => 'new@example.com'])->getStatusCode());
        $this->assertSame(200, $this->put(['email' => 'new@example.com', 'current_password' => self::CURRENT])->getStatusCode());
    }

    public function testAnUnchangedEmailNeedsNothing(): void
    {
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => true, 'user_id' => self::SELF, 'message' => 'ok']);

        $this->assertSame(200, $this->put(['email' => 'carol@example.com'])->getStatusCode());
    }

    public function testAnLdapAccountCannotChangeItsEmail(): void
    {
        $this->authMethod = 'ldap';
        $this->users->expects($this->never())->method('updateUser');

        $response = $this->put(['email' => 'new@example.com', 'current_password' => self::CURRENT]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('Authentication settings can only be changed by an administrator', $this->messageOf($response));
    }

    public function testAnAdminEditingAnotherUserIsUnaffected(): void
    {
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => true, 'user_id' => self::SELF, 'message' => 'ok']);

        $this->assertSame(200, $this->put(['password' => 'Brand-new-pass-9'], self::OTHER)->getStatusCode());
    }

    public function testBasicAuthIsUnaffected(): void
    {
        $this->users->expects($this->once())->method('updateUser')->willReturn(['success' => true, 'user_id' => self::SELF, 'message' => 'ok']);

        $this->assertSame(200, $this->put(['password' => 'Brand-new-pass-9', 'email' => 'new@example.com'], self::SELF, false)->getStatusCode());
    }

    private function messageOf(JsonResponse $response): string
    {
        return (string)(json_decode((string)$response->getContent(), true)['message'] ?? '');
    }

    /**
     * @param array<string, mixed> $body
     */
    private function put(array $body, int $target = self::SELF, bool $byKey = true): JsonResponse
    {
        $permissions = $this->createMock(ApiPermissionService::class);
        $permissions->method('canEditUser')->willReturn(true);
        $permissions->method('canEditUserPassword')->willReturn(true);

        $stored = ['id' => $target, 'username' => 'carol', 'email' => 'carol@example.com', 'auth_method' => $this->authMethod];
        $lookup = $this->createMock(UserRepository::class);
        $lookup->method('getUserById')->willReturn($stored);

        $passwords = $this->createMock(PasswordChangeService::class);
        $passwords->method('confirmPasswordOfUser')->willReturnCallback(
            static fn(int $id, string $password): array => $password === self::CURRENT
                ? [true, '']
                : [false, 'You did not enter the correct current password.']
        );

        // Only getAuthenticatedUsername() reads the database on this path
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('fetchColumn')->willReturn('admin');
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($statement);

        $controller = (new ReflectionClass(UsersController::class))->newInstanceWithoutConstructor();
        foreach (
            [
                [PublicApiController::class, 'authenticatedUserId', self::SELF],
                [BaseController::class, 'db', $db],
                [PublicApiController::class, 'logger', new NullLogger()],
                [PublicApiController::class, 'apiKeyScope', $byKey ? ApiKeyScope::unrestricted() : null],
                [PublicApiController::class, 'pathParameters', ['id' => $target]],
                [UsersController::class, 'apiPermissionService', $permissions],
                [UsersController::class, 'userManagementService', $this->users],
                [UsersController::class, 'userRepository', $lookup],
                [UsersController::class, 'passwordChangeService', $passwords],
                [AbstractApiController::class, 'request', new Request([], [], [], [], [], [], json_encode($body))],
            ] as [$class, $property, $value]
        ) {
            (new ReflectionProperty($class, $property))->setValue($controller, $value);
        }

        return (new ReflectionMethod(UsersController::class, 'updateUser'))->invoke($controller);
    }
}
