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

namespace Poweradmin\Tests\Unit\Application\Service\User;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Http\ClientContext;
use Poweradmin\Application\Service\User\PasswordResetService;
use Poweradmin\Application\Service\Mail\MailService;
use Poweradmin\Application\Service\Web\UrlService;
use Poweradmin\Application\Service\Auth\UserAuthenticationService;
use Poweradmin\Domain\Repository\PasswordResetTokenRepositoryInterface;
use Poweradmin\Infrastructure\Repository\DbPasswordResetTokenRepository;
use Poweradmin\Domain\Repository\UserRepositoryInterface;
use Poweradmin\Infrastructure\Utility\ProtocolDetector;
use Psr\Log\LoggerInterface;
use TestHelpers\FakeConfiguration;

/**
 * Security tests for password reset functionality
 * Tests that OIDC and SAML users cannot reset their passwords
 */
class PasswordResetSecurityTest extends TestCase
{
    private $tokenRepository;
    private $userRepository;
    private $mailService;
    private FakeConfiguration $config;
    private $authService;
    private $logger;
    private PasswordResetService $passwordResetService;

    protected function setUp(): void
    {
        $this->tokenRepository = $this->createMock(PasswordResetTokenRepositoryInterface::class);
        $this->userRepository = $this->createMock(UserRepositoryInterface::class);
        $this->mailService = $this->createMock(MailService::class);
        $this->authService = $this->createMock(UserAuthenticationService::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->config = new FakeConfiguration([
            'security' => [
                'password_reset' => [
                    'enabled' => true,
                    'token_lifetime' => 3600,
                    'rate_limit_attempts' => 3,
                    'rate_limit_window' => 3600,
                    'min_time_between_requests' => 300
                ]
            ],
            'interface' => [
                'application_url' => 'https://test.example'
            ]
        ]);

        $this->passwordResetService = new PasswordResetService(
            $this->tokenRepository,
            $this->userRepository,
            $this->mailService,
            $this->config,
            $this->authService,
            new ClientContext('192.168.1.1', 'phpunit', 'Unknown', false),
            $this->logger,
            new UrlService($this->config, new ProtocolDetector(), $this->logger)
        );
    }

    public function testCleanupKeepsExpiredRowsForTheLongerOfTokenLifetimeAndThrottleWindow(): void
    {
        $this->config = new FakeConfiguration([
            'security' => ['password_reset' => ['token_lifetime' => 900, 'rate_limit_window' => 3600]],
        ]);
        $service = new PasswordResetService(
            $this->tokenRepository,
            $this->userRepository,
            $this->mailService,
            $this->config,
            $this->authService,
            new ClientContext('192.168.1.1', 'phpunit', 'Unknown', false),
            $this->logger,
            new UrlService($this->config, new ProtocolDetector(), $this->logger)
        );
        $this->tokenRepository->expects($this->once())->method('deleteExpired')->with(3600)->willReturn(0);

        $service->cleanupExpiredTokens();
    }

    /**
     * Test that OIDC users cannot request password reset
     */
    public function testOidcUserCannotResetPassword(): void
    {
        $email = 'oidc-user@example.com';

        // Mock rate limit checks
        $this->tokenRepository->method('countRecentAttempts')->willReturn(0);
        $this->tokenRepository->method('countRecentAttemptsByIp')->willReturn(0);

        // Mock user with OIDC auth method
        $this->userRepository->method('getUserByEmail')
            ->with($email)
            ->willReturn([
                'id' => 1,
                'username' => 'oidc-user',
                'email' => $email,
                'fullname' => 'OIDC User',
                'auth_method' => 'oidc'
            ]);

        // Expect warning to be logged
        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                'Password reset blocked for external auth user',
                $this->callback(function ($context) use ($email) {
                    return $context['email'] === $email
                        && $context['auth_method'] === 'oidc'
                        && isset($context['user_id']);
                })
            );

        // Token should NOT be created for OIDC users
        $this->tokenRepository->expects($this->never())
            ->method('create');

        // Email should NOT be sent to OIDC users
        $this->mailService->expects($this->never())
            ->method('sendMail');

        // Call should return true (to not reveal auth method)
        $result = $this->passwordResetService->createResetRequest($email);
        $this->assertTrue($result);
    }

    /**
     * Test that a reset is declined when the email is shared by multiple accounts,
     * since we cannot safely tell which account the request is for.
     */
    public function testSharedEmailDeclinesResetRequest(): void
    {
        $email = 'shared@example.com';

        $this->tokenRepository->method('countRecentAttempts')->willReturn(0);
        $this->tokenRepository->method('countRecentAttemptsByIp')->willReturn(0);

        $this->userRepository->method('getUserByEmail')
            ->with($email)
            ->willReturn([
                'id' => 1,
                'username' => 'first-user',
                'email' => $email,
                'fullname' => 'First User',
                'auth_method' => 'sql'
            ]);

        $this->userRepository->method('countUsersByEmail')
            ->with($email)
            ->willReturn(2);

        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                'Password reset declined for email shared by multiple accounts',
                $this->callback(fn ($context): bool => $context['email'] === $email)
            );

        // No token minted and no email sent for an ambiguous address.
        $this->tokenRepository->expects($this->never())->method('create');
        $this->mailService->expects($this->never())->method('sendMail');

        // Returns true so the response doesn't reveal the shared-email condition.
        $this->assertTrue($this->passwordResetService->createResetRequest($email));
    }

    /**
     * Test that SAML users cannot request password reset
     */
    public function testSamlUserCannotResetPassword(): void
    {
        $email = 'saml-user@example.com';

        // Mock rate limit checks
        $this->tokenRepository->method('countRecentAttempts')->willReturn(0);
        $this->tokenRepository->method('countRecentAttemptsByIp')->willReturn(0);

        // Mock user with SAML auth method
        $this->userRepository->method('getUserByEmail')
            ->with($email)
            ->willReturn([
                'id' => 2,
                'username' => 'saml-user',
                'email' => $email,
                'fullname' => 'SAML User',
                'auth_method' => 'saml'
            ]);

        // Expect warning to be logged
        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                'Password reset blocked for external auth user',
                $this->callback(function ($context) use ($email) {
                    return $context['email'] === $email
                        && $context['auth_method'] === 'saml'
                        && isset($context['user_id']);
                })
            );

        // Token should NOT be created for SAML users
        $this->tokenRepository->expects($this->never())
            ->method('create');

        // Email should NOT be sent to SAML users
        $this->mailService->expects($this->never())
            ->method('sendMail');

        // Call should return true (to not reveal auth method)
        $result = $this->passwordResetService->createResetRequest($email);
        $this->assertTrue($result);
    }

    /**
     * Test that LDAP users cannot request password reset
     */
    public function testLdapUserCannotResetPassword(): void
    {
        $email = 'ldap-user@example.com';

        // Mock rate limit checks
        $this->tokenRepository->method('countRecentAttempts')->willReturn(0);
        $this->tokenRepository->method('countRecentAttemptsByIp')->willReturn(0);

        // Mock user with LDAP auth method
        $this->userRepository->method('getUserByEmail')
            ->with($email)
            ->willReturn([
                'id' => 3,
                'username' => 'ldap-user',
                'email' => $email,
                'fullname' => 'LDAP User',
                'auth_method' => 'ldap'
            ]);

        // Expect warning to be logged
        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                'Password reset blocked for external auth user',
                $this->callback(function ($context) use ($email) {
                    return $context['email'] === $email
                        && $context['auth_method'] === 'ldap'
                        && isset($context['user_id']);
                })
            );

        // Token should NOT be created for LDAP users
        $this->tokenRepository->expects($this->never())
            ->method('create');

        // Email should NOT be sent to LDAP users
        $this->mailService->expects($this->never())
            ->method('sendMail');

        // Call should return true (to not reveal auth method)
        $result = $this->passwordResetService->createResetRequest($email);
        $this->assertTrue($result);
    }

    /**
     * Test that SQL users CAN request password reset
     */
    public function testSqlUserCanResetPassword(): void
    {
        $email = 'sql-user@example.com';

        // Mock rate limit checks
        $this->tokenRepository->method('countRecentAttempts')->willReturn(0);
        $this->tokenRepository->method('countRecentAttemptsByIp')->willReturn(0);

        // Mock user with SQL auth method
        $this->userRepository->method('getUserByEmail')
            ->with($email)
            ->willReturn([
                'id' => 3,
                'username' => 'sql-user',
                'email' => $email,
                'fullname' => 'SQL User',
                'auth_method' => 'sql'
            ]);

        // Token SHOULD be created for SQL users
        $this->tokenRepository->expects($this->once())
            ->method('create')
            ->willReturn(true);

        // Email SHOULD be sent to SQL users
        $this->mailService->expects($this->once())
            ->method('sendMail')
            ->willReturn(true);

        // Warning should NOT be logged for SQL users
        $this->logger->expects($this->never())
            ->method('warning')
            ->with('Password reset blocked for external auth user');

        $result = $this->passwordResetService->createResetRequest($email);
        $this->assertTrue($result);
    }

    /**
     * The link must go to the address on file, not to the spelling the requester typed.
     */
    public function testResetLinkGoesToStoredEmailNotSubmittedSpelling(): void
    {
        $submitted = 'jose@example.com';
        $stored = 'josé@example.com';

        $this->tokenRepository->method('countRecentAttempts')->willReturn(0);
        $this->tokenRepository->method('countRecentAttemptsByIp')->willReturn(0);

        $this->userRepository->method('getUserByEmail')
            ->with($submitted)
            ->willReturn([
                'id' => 7,
                'username' => 'jose',
                'email' => $stored,
                'fullname' => 'José',
                'auth_method' => 'sql'
            ]);
        $this->userRepository->method('countUsersByEmail')->willReturn(1);

        $this->tokenRepository->expects($this->once())
            ->method('create')
            ->with($this->callback(fn ($data): bool => $data['email'] === $stored))
            ->willReturn(true);

        $this->mailService->expects($this->once())
            ->method('sendMail')
            ->with($stored, $this->anything(), $this->anything(), $this->anything())
            ->willReturn(true);

        $this->assertTrue($this->passwordResetService->createResetRequest($submitted));
    }

    /**
     * expires_at is stored in UTC (#1850): local wall-clock time repeats or skips an hour at a
     * DST change, which expired fresh links early or revived expired ones.
     */
    #[RunInSeparateProcess]
    public function testTokenExpiryIsStoredInUtc(): void
    {
        date_default_timezone_set('Etc/GMT-8');

        $this->tokenRepository->method('countRecentAttempts')->willReturn(0);
        $this->tokenRepository->method('countRecentAttemptsByIp')->willReturn(0);
        $this->userRepository->method('getUserByEmail')->willReturn([
            'id' => 3,
            'username' => 'sql-user',
            'email' => 'sql-user@example.com',
            'fullname' => 'SQL User',
            'auth_method' => 'sql'
        ]);
        $this->userRepository->method('countUsersByEmail')->willReturn(1);
        $this->mailService->method('sendMail')->willReturn(true);

        $stored = null;
        $this->tokenRepository->expects($this->once())
            ->method('create')
            ->with($this->callback(function ($data) use (&$stored) {
                $stored = $data['expires_at'];
                return true;
            }))
            ->willReturn(true);

        $before = time();
        $this->assertTrue($this->passwordResetService->createResetRequest('sql-user@example.com'));

        $expiresAt = (new \DateTimeImmutable($stored, new \DateTimeZone('UTC')))->getTimestamp();
        $this->assertGreaterThanOrEqual($before + 3600, $expiresAt);
        $this->assertLessThanOrEqual(time() + 3600, $expiresAt);
    }

    /**
     * Test that users with missing auth_method (defaults to 'sql') can reset password
     */
    public function testUserWithMissingAuthMethodCanResetPassword(): void
    {
        $email = 'legacy-user@example.com';

        // Mock rate limit checks
        $this->tokenRepository->method('countRecentAttempts')->willReturn(0);
        $this->tokenRepository->method('countRecentAttemptsByIp')->willReturn(0);

        // Mock user without auth_method field (legacy user)
        $this->userRepository->method('getUserByEmail')
            ->with($email)
            ->willReturn([
                'id' => 4,
                'username' => 'legacy-user',
                'email' => $email,
                'fullname' => 'Legacy User'
                // auth_method is missing
            ]);

        // Token SHOULD be created (defaults to SQL)
        $this->tokenRepository->expects($this->once())
            ->method('create')
            ->willReturn(true);

        // Email SHOULD be sent
        $this->mailService->expects($this->once())
            ->method('sendMail')
            ->willReturn(true);

        $result = $this->passwordResetService->createResetRequest($email);
        $this->assertTrue($result);
    }

    /**
     * Test that OIDC users cannot use a valid token even if one exists
     */
    public function testOidcUserCannotValidateToken(): void
    {
        $token = 'valid-token-12345';
        $email = 'oidc-user@example.com';

        // Repository returns the row for the hashed candidate lookup.
        $this->tokenRepository->method('findByToken')
            ->with(DbPasswordResetTokenRepository::hashToken($token))
            ->willReturn([
                'id' => 1,
                'token' => DbPasswordResetTokenRepository::hashToken($token),
                'email' => $email,
                'expires_at' => date('Y-m-d H:i:s', time() + 3600),
                'used' => 0
            ]);

        // Mock OIDC user
        $this->userRepository->method('getUserByEmail')
            ->with($email)
            ->willReturn([
                'id' => 1,
                'username' => 'oidc-user',
                'email' => $email,
                'auth_method' => 'oidc'
            ]);

        // Expect warning to be logged
        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                'Password reset token validation blocked for external auth user',
                $this->callback(function ($context) use ($email) {
                    return $context['email'] === $email
                        && $context['auth_method'] === 'oidc';
                })
            );

        // Token validation should fail for OIDC users
        $result = $this->passwordResetService->validateToken($token);
        $this->assertNull($result);
    }

    /**
     * Test that SAML users cannot use a valid token even if one exists
     */
    public function testSamlUserCannotValidateToken(): void
    {
        $token = 'valid-token-67890';
        $email = 'saml-user@example.com';

        $this->tokenRepository->method('findByToken')
            ->with(DbPasswordResetTokenRepository::hashToken($token))
            ->willReturn([
                'id' => 2,
                'token' => DbPasswordResetTokenRepository::hashToken($token),
                'email' => $email,
                'expires_at' => date('Y-m-d H:i:s', time() + 3600),
                'used' => 0
            ]);

        // Mock SAML user
        $this->userRepository->method('getUserByEmail')
            ->with($email)
            ->willReturn([
                'id' => 2,
                'username' => 'saml-user',
                'email' => $email,
                'auth_method' => 'saml'
            ]);

        // Expect warning to be logged
        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                'Password reset token validation blocked for external auth user',
                $this->callback(function ($context) use ($email) {
                    return $context['email'] === $email
                        && $context['auth_method'] === 'saml';
                })
            );

        // Token validation should fail for SAML users
        $result = $this->passwordResetService->validateToken($token);
        $this->assertNull($result);
    }

    /**
     * Test that LDAP users cannot use a valid token even if one exists
     */
    public function testLdapUserCannotValidateToken(): void
    {
        $token = 'valid-token-11111';
        $email = 'ldap-user@example.com';

        $this->tokenRepository->method('findByToken')
            ->with(DbPasswordResetTokenRepository::hashToken($token))
            ->willReturn([
                'id' => 3,
                'token' => DbPasswordResetTokenRepository::hashToken($token),
                'email' => $email,
                'expires_at' => date('Y-m-d H:i:s', time() + 3600),
                'used' => 0
            ]);

        // Mock LDAP user
        $this->userRepository->method('getUserByEmail')
            ->with($email)
            ->willReturn([
                'id' => 3,
                'username' => 'ldap-user',
                'email' => $email,
                'auth_method' => 'ldap'
            ]);

        // Expect warning to be logged
        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                'Password reset token validation blocked for external auth user',
                $this->callback(function ($context) use ($email) {
                    return $context['email'] === $email
                        && $context['auth_method'] === 'ldap';
                })
            );

        // Token validation should fail for LDAP users
        $result = $this->passwordResetService->validateToken($token);
        $this->assertNull($result);
    }

    public function testDisabledAccountGetsNoResetLink(): void
    {
        $email = 'off@example.com';
        $this->tokenRepository->method('countRecentAttempts')->willReturn(0);
        $this->tokenRepository->method('countRecentAttemptsByIp')->willReturn(0);
        $this->userRepository->method('getUserByEmail')->willReturn([
            'id' => 9, 'username' => 'off', 'email' => $email, 'fullname' => 'Off', 'auth_method' => 'sql', 'active' => 0,
        ]);
        $this->tokenRepository->expects($this->never())->method('create');
        $this->mailService->expects($this->never())->method('sendMail');

        $this->assertTrue($this->passwordResetService->createResetRequest($email));
    }

    public function testTokenOfDisabledAccountIsRejected(): void
    {
        $token = str_repeat('b', 64);
        $email = 'off@example.com';
        $this->tokenRepository->method('findByToken')->willReturn([
            'id' => 11, 'token' => DbPasswordResetTokenRepository::hashToken($token), 'email' => $email,
            'expires_at' => date('Y-m-d H:i:s', time() + 3600), 'used' => 0,
        ]);
        $this->userRepository->method('getUserByEmail')->willReturn([
            'id' => 9, 'username' => 'off', 'email' => $email, 'auth_method' => 'sql', 'active' => 0,
        ]);

        $this->assertNull($this->passwordResetService->validateToken($token));
    }

    /**
     * Valid SQL-user token must successfully validate.
     */
    public function testValidateTokenReturnsUserForMatchingSqlToken(): void
    {
        $token = str_repeat('a', 64);
        $email = 'sql@example.com';

        $this->tokenRepository->method('findByToken')
            ->with(DbPasswordResetTokenRepository::hashToken($token))
            ->willReturn([
                'id' => 10,
                'token' => DbPasswordResetTokenRepository::hashToken($token),
                'email' => $email,
                'expires_at' => date('Y-m-d H:i:s', time() + 3600),
                'used' => 0,
            ]);

        $this->userRepository->method('getUserByEmail')
            ->with($email)
            ->willReturn([
                'id' => 7,
                'username' => 'sql',
                'email' => $email,
                'auth_method' => 'sql',
            ]);

        $result = $this->passwordResetService->validateToken($token);
        $this->assertIsArray($result);
        $this->assertSame(10, $result['token_id']);
        $this->assertSame(7, $result['user']['id']);
    }

    /**
     * Wrong token of the same length must NOT validate. Timing safety now
     * comes from a single indexed lookup on the hashed candidate rather
     * than a hash_equals scan, but the rejection contract is unchanged.
     */
    public function testValidateTokenRejectsSameLengthWrongToken(): void
    {
        $submittedToken = str_repeat('a', 63) . 'b';

        // Repository returns null because the hashed candidate doesn't match
        // any stored row - the previous full-scan + hash_equals iteration is gone.
        $this->tokenRepository->method('findByToken')
            ->with(DbPasswordResetTokenRepository::hashToken($submittedToken))
            ->willReturn(null);

        $this->userRepository->expects($this->never())->method('getUserByEmail');

        $result = $this->passwordResetService->validateToken($submittedToken);
        $this->assertNull($result);
    }

    /**
     * Wrong token of different length must also be rejected. With hashing,
     * candidate length no longer matters at the SQL layer - every input
     * collapses to a 64-hex digest - but the rejection contract still holds.
     */
    public function testValidateTokenRejectsDifferentLengthToken(): void
    {
        // Short candidate hashes to a 64-hex SHA-256 that no stored row matches.
        $this->tokenRepository->method('findByToken')
            ->with(DbPasswordResetTokenRepository::hashToken('short-token'))
            ->willReturn(null);

        $this->userRepository->expects($this->never())->method('getUserByEmail');

        $result = $this->passwordResetService->validateToken('short-token');
        $this->assertNull($result);
    }

    /**
     * Pass-the-hash defense: a candidate that already looks like the stored
     * hash format (sha256$ prefix) must be rejected before the lookup runs.
     * Blocks an attacker who read the column from authenticating.
     */
    public function testValidateTokenRejectsSubmittedHashCandidate(): void
    {
        $stolenHash = DbPasswordResetTokenRepository::hashToken(str_repeat('b', 64));

        $this->tokenRepository->expects($this->never())->method('findByToken');
        $this->userRepository->expects($this->never())->method('getUserByEmail');

        $result = $this->passwordResetService->validateToken($stolenHash);
        $this->assertNull($result);
    }

    /**
     * Confirms the hash helper produces a prefixed SHA-256 hex string.
     */
    public function testHashTokenProducesPrefixedFormat(): void
    {
        $hash = DbPasswordResetTokenRepository::hashToken('any-input');
        $this->assertStringStartsWith('sha256$', $hash);
        $this->assertSame(7 + 64, strlen($hash));
    }

    /**
     * Test canUserResetPassword method returns correct results
     */
    public function testCanUserResetPasswordMethod(): void
    {
        // Test OIDC user - should not be allowed
        $this->userRepository->method('getUserByEmail')
            ->willReturnMap([
                ['oidc@example.com', ['id' => 1, 'email' => 'oidc@example.com', 'auth_method' => 'oidc']],
                ['saml@example.com', ['id' => 2, 'email' => 'saml@example.com', 'auth_method' => 'saml']],
                ['ldap@example.com', ['id' => 3, 'email' => 'ldap@example.com', 'auth_method' => 'ldap']],
                ['sql@example.com', ['id' => 4, 'email' => 'sql@example.com', 'auth_method' => 'sql']],
                ['nonexistent@example.com', null]
            ]);

        // OIDC user
        $result = $this->passwordResetService->canUserResetPassword('oidc@example.com');
        $this->assertFalse($result['allowed']);
        $this->assertEquals('oidc', $result['auth_method']);

        // SAML user
        $result = $this->passwordResetService->canUserResetPassword('saml@example.com');
        $this->assertFalse($result['allowed']);
        $this->assertEquals('saml', $result['auth_method']);

        // LDAP user
        $result = $this->passwordResetService->canUserResetPassword('ldap@example.com');
        $this->assertFalse($result['allowed']);
        $this->assertEquals('ldap', $result['auth_method']);

        // SQL user - should be allowed
        $result = $this->passwordResetService->canUserResetPassword('sql@example.com');
        $this->assertTrue($result['allowed']);
        $this->assertArrayNotHasKey('auth_method', $result);

        // Non-existent user - should return allowed (timing safe)
        $result = $this->passwordResetService->canUserResetPassword('nonexistent@example.com');
        $this->assertTrue($result['allowed']);
    }

    /**
     * A shared email must stay neutral in the preflight even when the first row is
     * an external-auth account, so it doesn't leak the auth method and is left for
     * createResetRequest() to decline.
     */
    public function testCanUserResetPasswordNeutralForSharedEmail(): void
    {
        $email = 'shared@example.com';

        $this->userRepository->method('getUserByEmail')
            ->with($email)
            ->willReturn(['id' => 1, 'email' => $email, 'auth_method' => 'oidc']);

        $this->userRepository->method('countUsersByEmail')
            ->with($email)
            ->willReturn(2);

        $result = $this->passwordResetService->canUserResetPassword($email);

        $this->assertTrue($result['allowed']);
        $this->assertArrayNotHasKey('auth_method', $result);
    }

    /**
     * When the token was already claimed by another request, the password must stay unchanged.
     */
    public function testResetPasswordRefusesTokenAlreadyClaimed(): void
    {
        $token = str_repeat('b', 64);
        $email = 'sql@example.com';

        $this->tokenRepository->method('findByToken')->willReturn([
            'id' => 11,
            'token' => DbPasswordResetTokenRepository::hashToken($token),
            'email' => $email,
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'used' => 0,
        ]);
        $this->userRepository->method('getUserByEmail')->willReturn([
            'id' => 7, 'username' => 'sql', 'email' => $email, 'auth_method' => 'sql',
        ]);
        $this->tokenRepository->expects($this->once())->method('markAsUsed')->with(11)->willReturn(false);
        $this->userRepository->expects($this->never())->method('updatePassword');

        $this->assertFalse($this->serviceWithSingleUseClaim()->resetPassword($token, 'N3w-Passw0rd!'));
    }

    public function testAFailedPasswordSaveReleasesTheClaimSoTheLinkCanBeRetried(): void
    {
        $token = str_repeat('e', 64);
        $email = 'sql@example.com';

        $this->tokenRepository->method('findByToken')->willReturn([
            'id' => 14,
            'token' => DbPasswordResetTokenRepository::hashToken($token),
            'email' => $email,
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'used' => 0,
        ]);
        $this->userRepository->method('getUserByEmail')->willReturn([
            'id' => 7, 'username' => 'sql', 'email' => $email, 'auth_method' => 'sql',
        ]);
        $this->authService->method('hashPassword')->willReturn('hashed');
        $this->tokenRepository->method('markAsUsed')->willReturn(true);
        $this->userRepository->method('updatePassword')->willReturn(false);
        $this->tokenRepository->expects($this->once())->method('releaseClaim')->with(14);

        $this->assertFalse($this->serviceWithSingleUseClaim()->resetPassword($token, 'N3w-Passw0rd!'));
    }

    public function testAHashingFailureLeavesTheTokenUntouched(): void
    {
        $token = str_repeat('f', 64);
        $email = 'sql@example.com';

        $this->tokenRepository->method('findByToken')->willReturn([
            'id' => 15,
            'token' => DbPasswordResetTokenRepository::hashToken($token),
            'email' => $email,
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'used' => 0,
        ]);
        $this->userRepository->method('getUserByEmail')->willReturn([
            'id' => 7, 'username' => 'sql', 'email' => $email, 'auth_method' => 'sql',
        ]);
        $this->authService->method('hashPassword')->willThrowException(new \RuntimeException('hash failed'));
        $this->tokenRepository->expects($this->never())->method('markAsUsed');

        $this->expectException(\RuntimeException::class);
        $this->serviceWithSingleUseClaim()->resetPassword($token, 'N3w-Passw0rd!');
    }

    public function testWithoutSingleUseClaimThePasswordChangesBeforeTheTokenIsMarked(): void
    {
        $token = str_repeat('d', 64);
        $email = 'sql@example.com';
        $calls = [];

        $this->tokenRepository->method('findByToken')->willReturn([
            'id' => 13,
            'token' => DbPasswordResetTokenRepository::hashToken($token),
            'email' => $email,
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'used' => 0,
        ]);
        $this->userRepository->method('getUserByEmail')->willReturn([
            'id' => 7, 'username' => 'sql', 'email' => $email, 'auth_method' => 'sql',
        ]);
        $this->authService->method('hashPassword')->willReturn('hashed');
        $this->tokenRepository->method('markAsUsed')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'claim';
            return false;
        });
        $this->userRepository->method('updatePassword')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'update';
            return true;
        });

        $this->assertTrue($this->passwordResetService->resetPassword($token, 'N3w-Passw0rd!'));
        $this->assertSame(['update', 'claim'], $calls);
    }

    private function serviceWithSingleUseClaim(): PasswordResetService
    {
        $config = new FakeConfiguration([
            'security' => [
                'password_reset' => [
                    'enabled' => true,
                    'token_lifetime' => 3600,
                    'single_use_claim' => true,
                ]
            ],
            'interface' => [
                'application_url' => 'https://test.example'
            ]
        ]);

        return new PasswordResetService(
            $this->tokenRepository,
            $this->userRepository,
            $this->mailService,
            $config,
            $this->authService,
            new ClientContext('192.168.1.1', 'phpunit', 'Unknown', false),
            $this->logger,
            new UrlService($config, new ProtocolDetector(), $this->logger)
        );
    }

    public function testResetPasswordClaimsTokenBeforeChangingPassword(): void
    {
        $token = str_repeat('c', 64);
        $email = 'sql@example.com';
        $calls = [];

        $this->tokenRepository->method('findByToken')->willReturn([
            'id' => 12,
            'token' => DbPasswordResetTokenRepository::hashToken($token),
            'email' => $email,
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'used' => 0,
        ]);
        $this->userRepository->method('getUserByEmail')->willReturn([
            'id' => 7, 'username' => 'sql', 'email' => $email, 'auth_method' => 'sql',
        ]);
        $this->authService->method('hashPassword')->willReturn('hashed');
        $this->tokenRepository->method('markAsUsed')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'claim';
            return true;
        });
        $this->userRepository->method('updatePassword')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'update';
            return true;
        });

        $this->assertTrue($this->serviceWithSingleUseClaim()->resetPassword($token, 'N3w-Passw0rd!'));
        $this->assertSame(['claim', 'update'], $calls);
    }

    public function testDisabledAccountGetsNoResetLinkWhenActiveIsNull(): void
    {
        $email = 'off@example.com';
        $this->tokenRepository->method('countRecentAttempts')->willReturn(0);
        $this->tokenRepository->method('countRecentAttemptsByIp')->willReturn(0);
        $this->userRepository->method('getUserByEmail')->willReturn([
            'id' => 9, 'username' => 'off', 'email' => $email, 'fullname' => 'Off', 'auth_method' => 'sql', 'active' => null,
        ]);
        $this->tokenRepository->expects($this->never())->method('create');
        $this->mailService->expects($this->never())->method('sendMail');

        $this->assertTrue($this->passwordResetService->createResetRequest($email));
    }

    public function testTokenOfDisabledAccountIsRejectedWhenActiveIsNull(): void
    {
        $token = str_repeat('b', 64);
        $email = 'off@example.com';
        $this->tokenRepository->method('findByToken')->willReturn([
            'id' => 11, 'token' => DbPasswordResetTokenRepository::hashToken($token), 'email' => $email,
            'expires_at' => date('Y-m-d H:i:s', time() + 3600), 'used' => 0,
        ]);
        $this->userRepository->method('getUserByEmail')->willReturn([
            'id' => 9, 'username' => 'off', 'email' => $email, 'auth_method' => 'sql', 'active' => null,
        ]);

        $this->assertNull($this->passwordResetService->validateToken($token));
    }
}
