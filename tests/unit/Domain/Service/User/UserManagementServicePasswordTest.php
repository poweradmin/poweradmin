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

namespace Poweradmin\Tests\Unit\Domain\Service\User;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\User\PasswordPolicyService;
use Poweradmin\Application\Service\User\UserCommandFactory;
use Poweradmin\Application\Service\Auth\UserAuthenticationService;
use Poweradmin\Domain\Repository\UserGroupRepositoryInterface;
use Poweradmin\Domain\Service\Dns\DomainManagerInterface;
use Poweradmin\Domain\Service\User\UpdateUserCommand;
use Poweradmin\Domain\Service\User\UserManagementService;
use Poweradmin\Domain\Service\Zone\ZoneManagementService;
use Poweradmin\Domain\Service\User\UserProfileAssembler;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use Poweradmin\Domain\Service\Validation\Refusal;

/**
 * Security tests for password updates in UserManagementService
 * Tests that OIDC, SAML, and LDAP users cannot have passwords set via updateUser
 */
class UserManagementServicePasswordTest extends TestCase
{
    private $userRepository;
    private $permissionService;
    private $groupRepository;
    private UserManagementService $userManagementService;

    protected function setUp(): void
    {
        $this->userRepository = $this->createMock(DbUserRepository::class);
        $this->permissionService = $this->createMock(PermissionService::class);
        $this->groupRepository = $this->createMock(UserGroupRepositoryInterface::class);
        $passwordPolicy = $this->createMock(PasswordPolicyService::class);
        $passwordPolicy->method('validatePassword')->willReturn([]);
        $this->userManagementService = new UserManagementService(
            $this->userRepository,
            $this->permissionService,
            new UserProfileAssembler($this->permissionService, $this->groupRepository),
            new UserAuthenticationService('bcrypt', 4),
            $passwordPolicy,
            false,
            $this->createMock(DomainManagerInterface::class),
            $this->createMock(ZoneManagementService::class)
        );
    }

    /**
     * Test that OIDC users cannot have passwords set
     */
    public function testCannotSetPasswordForOidcUser(): void
    {
        $userId = 1;
        $userData = ['password' => 'newpassword123'];

        // Mock user exists check
        $this->userRepository->method('getUserById')
            ->with($userId)
            ->willReturn([
                'id' => $userId,
                'username' => 'oidc-user',
                'email' => 'oidc@example.com',
                'auth_method' => 'oidc'
            ]);

        // updateUser should never be called since validation fails
        $this->userRepository->expects($this->never())
            ->method('updateUser');

        $result = $this->updateUser($userId, $userData);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Cannot set password for OIDC authenticated users', $result['message']);
        $this->assertStringContainsString('OIDC', $result['message']);
    }

    /**
     * Test that SAML users cannot have passwords set
     */
    public function testCannotSetPasswordForSamlUser(): void
    {
        $userId = 2;
        $userData = ['password' => 'newpassword456'];

        $this->userRepository->method('getUserById')
            ->with($userId)
            ->willReturn([
                'id' => $userId,
                'username' => 'saml-user',
                'email' => 'saml@example.com',
                'auth_method' => 'saml'
            ]);

        $this->userRepository->expects($this->never())
            ->method('updateUser');

        $result = $this->updateUser($userId, $userData);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Cannot set password for SAML authenticated users', $result['message']);
        $this->assertStringContainsString('SAML', $result['message']);
    }

    /**
     * Test that LDAP users cannot have passwords set
     */
    public function testCannotSetPasswordForLdapUser(): void
    {
        $userId = 3;
        $userData = ['password' => 'newpassword789'];

        $this->userRepository->method('getUserById')
            ->with($userId)
            ->willReturn([
                'id' => $userId,
                'username' => 'ldap-user',
                'email' => 'ldap@example.com',
                'auth_method' => 'ldap'
            ]);

        $this->userRepository->expects($this->never())
            ->method('updateUser');

        $result = $this->updateUser($userId, $userData);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Cannot set password for LDAP authenticated users', $result['message']);
        $this->assertStringContainsString('LDAP', $result['message']);
    }

    /**
     * Test that SQL users CAN have passwords set
     */
    public function testCanSetPasswordForSqlUser(): void
    {
        $userId = 4;
        $userData = ['password' => 'sqlpassword123'];

        $this->userRepository->method('getUserById')
            ->with($userId)
            ->willReturn([
                'id' => $userId,
                'username' => 'sql-user',
                'email' => 'sql@example.com',
                'auth_method' => 'sql'
            ]);

        // Mock successful update
        $this->userRepository->expects($this->once())
            ->method('updateUser')
            ->with($userId, $this->callback(function (UpdateUserCommand $changes) {
                // Verify password was hashed
                return $changes->password !== null
                    && $changes->password !== 'sqlpassword123' // Not plain text
                    && password_verify('sqlpassword123', $changes->password); // But verifies correctly
            }))
            ->willReturn(true);

        $result = $this->updateUser($userId, $userData);

        $this->assertTrue($result['success']);
        $this->assertEquals('User updated successfully', $result['message']);
    }

    /**
     * Test that users with missing auth_method (defaults to SQL) CAN have passwords set
     */
    public function testCanSetPasswordForUserWithMissingAuthMethod(): void
    {
        $userId = 5;
        $userData = ['password' => 'legacypassword123'];

        // User without auth_method field (legacy user)
        $this->userRepository->method('getUserById')
            ->with($userId)
            ->willReturn([
                'id' => $userId,
                'username' => 'legacy-user',
                'email' => 'legacy@example.com'
                // auth_method is missing
            ]);

        // Should be allowed to update (defaults to SQL)
        $this->userRepository->expects($this->once())
            ->method('updateUser')
            ->willReturn(true);

        $result = $this->updateUser($userId, $userData);

        $this->assertTrue($result['success']);
    }

    /**
     * Test that non-password updates work for external auth users
     */
    public function testCanUpdateNonPasswordFieldsForExternalAuthUsers(): void
    {
        $userId = 6;
        $userData = [
            'fullname' => 'Updated Name',
            'email' => 'newemail@example.com'
            // No password field
        ];

        $this->userRepository->method('getUserById')
            ->with($userId)
            ->willReturn([
                'id' => $userId,
                'username' => 'oidc-user',
                'email' => 'oidc@example.com',
                'auth_method' => 'oidc'
            ]);

        // Should be allowed since no password is being set
        $this->userRepository->expects($this->once())
            ->method('updateUser')
            ->with($userId, new UpdateUserCommand(fullname: 'Updated Name', email: 'newemail@example.com'))
            ->willReturn(true);

        $result = $this->updateUser($userId, $userData);

        $this->assertTrue($result['success']);
    }

    /**
     * Test that empty password doesn't trigger auth validation
     */
    public function testEmptyPasswordDoesNotTriggerAuthValidation(): void
    {
        $userId = 7;
        $userData = [
            'fullname' => 'Updated Name',
            'password' => '' // Empty password
        ];

        // getUserById will be called by userExists() but not for password validation
        $this->userRepository->method('getUserById')
            ->with($userId)
            ->willReturn([
                'id' => $userId,
                'username' => 'oidc-user',
                'email' => 'oidc@example.com',
                'auth_method' => 'oidc' // External auth user
            ]);

        // updateUser should be called since empty password skips auth method check
        $this->userRepository->expects($this->once())
            ->method('updateUser')
            ->with($userId, new UpdateUserCommand(fullname: 'Updated Name'))
            ->willReturn(true);

        $result = $this->updateUser($userId, $userData);

        // Should succeed even for OIDC user since no password is being set
        $this->assertTrue($result['success']);
    }

    /**
     * An empty username skips the uniqueness check, so it must be rejected outright -
     * writing it would leave an account that can never authenticate.
     */
    public function testEmptyUsernameIsRejected(): void
    {
        $userId = 8;

        $this->userRepository->method('getUserById')
            ->with($userId)
            ->willReturn(['id' => $userId, 'username' => 'alice', 'email' => 'alice@example.com']);

        $this->userRepository->expects($this->never())
            ->method('updateUser');

        $result = $this->updateUser($userId, ['username' => '']);

        $this->assertFalse($result['success']);
        $this->assertSame(Refusal::INVALID_INPUT, $result['refusal']);
        $this->assertStringContainsString('cannot be empty', $result['message']);
    }

    public function testWhitespaceOnlyUsernameIsRejected(): void
    {
        $userId = 9;

        $this->userRepository->method('getUserById')
            ->with($userId)
            ->willReturn(['id' => $userId, 'username' => 'alice', 'email' => 'alice@example.com']);

        $this->userRepository->expects($this->never())
            ->method('updateUser');

        $result = $this->updateUser($userId, ['username' => '   ']);

        $this->assertFalse($result['success']);
        $this->assertSame(Refusal::INVALID_INPUT, $result['refusal']);
        $this->assertStringContainsString('cannot be empty', $result['message']);
    }

    /**
     * IdP-managed accounts legitimately carry an empty email, so a client echoing the
     * current value back must still be able to update other fields.
     */
    public function testEmptyEmailIsAcceptedForExternallyManagedUser(): void
    {
        $userId = 10;
        $userData = ['fullname' => 'Updated Name', 'email' => ''];

        $this->userRepository->method('getUserById')
            ->with($userId)
            ->willReturn([
                'id' => $userId,
                'username' => 'oidc-user',
                'email' => '',
                'auth_method' => 'oidc'
            ]);

        $this->userRepository->expects($this->once())
            ->method('updateUser')
            ->with($userId, new UpdateUserCommand(fullname: 'Updated Name', email: ''))
            ->willReturn(true);

        $result = $this->updateUser($userId, $userData);

        $this->assertTrue($result['success']);
    }

    public static function falsyPasswordsOnExternalAccounts(): array
    {
        $cases = [];
        foreach (['oidc' => 'OIDC', 'saml' => 'SAML'] as $method => $label) {
            $cases["{$method} string zero"] = [$method, '0', "Cannot set password for {$label} authenticated users"];
            $cases["{$method} int zero"] = [$method, 0, "Cannot set password for {$label} authenticated users"];
            $cases["{$method} empty array"] = [$method, [], 'Invalid field types in request body'];
        }

        return $cases;
    }

    /** A password of "0", 0 or [] is a supplied password, not an absent one. */
    #[DataProvider('falsyPasswordsOnExternalAccounts')]
    public function testFalsyPasswordIsNotTreatedAsAbsentOnExternalAccount(string $method, mixed $password, string $message): void
    {
        $this->userRepository->method('getUserById')
            ->willReturn(['id' => 5, 'username' => 'ext-user', 'email' => 'ext@example.com', 'auth_method' => $method]);
        $this->userRepository->expects($this->never())->method('updateUser');

        $result = $this->updateUser(5, ['password' => $password]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString($message, $result['message']);
        $this->assertSame(Refusal::INVALID_INPUT, $result['refusal']);
    }

    /** Runs the request through the controllers mapping so the wire outcomes stay pinned. */
    private function updateUser(int $userId, array $input): array
    {
        $command = UserCommandFactory::update($input);

        return is_array($command) ? $command : $this->userManagementService->updateUser($userId, $command);
    }
}
