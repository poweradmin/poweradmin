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

namespace Poweradmin\Tests\Unit\Domain\Service\Auth;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Infrastructure\Auth\BaconQrCodeRenderer;
use Poweradmin\Infrastructure\Auth\Google2FaTotp;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Port\MfaVerificationMailerInterface;
use Poweradmin\Domain\Model\UserMfa;
use Poweradmin\Domain\Repository\UserMfaRepositoryInterface;
use Poweradmin\Domain\Service\Auth\MfaService;
use Poweradmin\Domain\Service\Auth\UserContextService;
use RuntimeException;
use TestHelpers\FakeConfiguration;

#[CoversClass(MfaService::class)]
class MfaServiceTest extends TestCase
{
    private MfaService $service;
    private UserMfaRepositoryInterface&MockObject $userMfaRepository;
    private FakeConfiguration $configManager;
    private MfaVerificationMailerInterface&MockObject $mailService;

    private string $originalErrorLog;

    protected function setUp(): void
    {
        parent::setUp();

        // Suppress error_log output during tests
        $this->originalErrorLog = ini_get('error_log') ?: '';
        ini_set('error_log', '/dev/null');

        $this->userMfaRepository = $this->createMock(UserMfaRepositoryInterface::class);
        $this->mailService = $this->createMock(MfaVerificationMailerInterface::class);
        $this->configure([]);
    }

    private function configure(array $config): void
    {
        $this->configManager = new FakeConfiguration($config);
        $this->service = new MfaService(
            $this->userMfaRepository,
            $this->configManager,
            $this->mailService,
            new Google2FaTotp(),
            new BaconQrCodeRenderer()
        );
    }

    protected function tearDown(): void
    {
        // Restore original error_log setting
        ini_set('error_log', $this->originalErrorLog);
        parent::tearDown();
    }

    #[Test]
    public function testAValidEmailCodeDoesNotSpendRecoveryCodeHashing(): void
    {
        // Recovery codes are bcrypt hashes, so a valid factor code must not walk them
        $this->configure(['mail' => ['enabled' => true]]);
        $stored = json_encode(['aaaaaaaaaa', 'bbbbbbbbbb']);
        $verification = json_encode(['code' => '123456', 'generated_at' => time(), 'expires_at' => time() + 600, 'used' => false]);
        $this->userMfaRepository->method('findByUserId')->willReturnCallback(
            static function () use (&$stored, $verification): UserMfa {
                return UserMfa::create(7, true, '123456', $stored, UserMfa::TYPE_EMAIL, $verification);
            }
        );
        $this->userMfaRepository->method('save')->willReturnCallback(
            static function (UserMfa $mfa) use (&$stored): UserMfa {
                $stored = (string)$mfa->getRecoveryCodes();
                return $mfa;
            }
        );

        $this->assertTrue($this->service->verifyCode(7, '123456'));
        $this->assertSame(['aaaaaaaaaa', 'bbbbbbbbbb'], json_decode($stored, true));

        // A wrong factor code still tries the recovery codes, which migrates them
        $this->assertTrue($this->service->verifyCode(7, 'bbbbbbbbbb'));
        $left = json_decode($stored, true);
        $this->assertCount(1, $left);
        $this->assertStringStartsWith('$2y$', $left[0]);
    }

    public function testRecoveryCodesStayWithinTheBcryptInputLimit(): void
    {
        $this->configure(['security' => ['mfa.recovery_codes' => 1, 'mfa.recovery_code_length' => 200]]);
        $this->userMfaRepository->method('findByUserId')->willReturn(UserMfa::create(1, true, 'JBSWY3DPEHPK3PXP', null, UserMfa::TYPE_APP));

        foreach ($this->service->regenerateRecoveryCodes(1) as $code) {
            $this->assertSame(72, strlen($code));
        }
    }

    #[Test]
    public function testGetUserMfaRepositoryReturnsRepository(): void
    {
        $result = $this->service->getUserMfaRepository();
        $this->assertSame($this->userMfaRepository, $result);
    }

    #[Test]
    public function testSaveUserMfaDelegatesToRepository(): void
    {
        $userMfa = $this->createMock(UserMfa::class);

        $this->userMfaRepository->expects($this->once())
            ->method('save')
            ->with($userMfa)
            ->willReturn($userMfa);

        $result = $this->service->saveUserMfa($userMfa);
        $this->assertSame($userMfa, $result);
    }

    #[Test]
    public function testGetUserMfaReturnsUserMfaWhenFound(): void
    {
        $userId = 1;
        $userMfa = $this->createMock(UserMfa::class);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $result = $this->service->getUserMfa($userId);
        $this->assertSame($userMfa, $result);
    }

    #[Test]
    public function testGetUserMfaReturnsNullWhenNotFound(): void
    {
        $userId = 1;

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn(null);

        $result = $this->service->getUserMfa($userId);
        $this->assertNull($result);
    }

    #[Test]
    public function testGetUserMfaReturnsNullOnDatabaseError(): void
    {
        $userId = 1;

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willThrowException(new \PDOException('Database error'));

        $result = $this->service->getUserMfa($userId);
        $this->assertNull($result);
    }

    #[Test]
    public function testGenerateSecretKeyReturnsBase32EncodedString(): void
    {
        $secret = $this->service->generateSecretKey();

        $this->assertNotEmpty($secret);
        $this->assertMatchesRegularExpression('/^[A-Z2-7]+$/', $secret);
    }

    #[Test]
    public function testGenerateSecretKeyGeneratesUniqueValues(): void
    {
        $secret1 = $this->service->generateSecretKey();
        $secret2 = $this->service->generateSecretKey();

        $this->assertNotEquals($secret1, $secret2);
    }

    #[Test]
    public function testIsValidTotpSecretReturnsTrueForValidSecret(): void
    {
        $this->assertTrue($this->service->isValidTotpSecret('JBSWY3DPEHPK3PXP'));
        $this->assertTrue($this->service->isValidTotpSecret('ABCDEFGHIJKLMNOP'));
        $this->assertTrue($this->service->isValidTotpSecret('234567'));
    }

    #[Test]
    public function testIsValidTotpSecretReturnsFalseForInvalidSecret(): void
    {
        $this->assertFalse($this->service->isValidTotpSecret(null));
        $this->assertFalse($this->service->isValidTotpSecret(''));
        $this->assertFalse($this->service->isValidTotpSecret('invalid!@#$'));
        $this->assertFalse($this->service->isValidTotpSecret('abc')); // lowercase not allowed
        $this->assertFalse($this->service->isValidTotpSecret('01890')); // 0, 1, 8, 9 not in Base32
    }

    #[Test]
    public function testGenerateEmailVerificationCodeReturnsSixDigitCode(): void
    {
        $code = $this->service->generateEmailVerificationCode();

        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertGreaterThanOrEqual(100000, (int)$code);
        $this->assertLessThanOrEqual(999999, (int)$code);
    }

    #[Test]
    public function testGenerateEmailVerificationCodeGeneratesUniqueValues(): void
    {
        $codes = [];
        for ($i = 0; $i < 10; $i++) {
            $codes[] = $this->service->generateEmailVerificationCode();
        }

        // At least some codes should be different (statistically very likely)
        $uniqueCodes = array_unique($codes);
        $this->assertGreaterThan(1, count($uniqueCodes));
    }

    #[Test]
    public function testIsMfaEnabledReturnsTrueWhenEnabled(): void
    {
        $userId = 1;
        $userMfa = $this->createMock(UserMfa::class);
        $userMfa->method('isEnabled')->willReturn(true);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $result = $this->service->isMfaEnabled($userId);
        $this->assertTrue($result);
    }

    #[Test]
    public function testIsMfaEnabledReturnsFalseWhenDisabled(): void
    {
        $userId = 1;
        $userMfa = $this->createMock(UserMfa::class);
        $userMfa->method('isEnabled')->willReturn(false);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $result = $this->service->isMfaEnabled($userId);
        $this->assertFalse($result);
    }

    #[Test]
    public function testIsMfaEnabledReturnsFalseWhenUserNotFound(): void
    {
        $userId = 1;

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn(null);

        $result = $this->service->isMfaEnabled($userId);
        $this->assertFalse($result);
    }

    #[Test]
    public function testIsMfaEnabledDoesNotReportDisabledOnDatabaseError(): void
    {
        $userId = 1;

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willThrowException(new \PDOException('Database error'));

        $this->expectException(\PDOException::class);
        $this->service->isMfaEnabled($userId);
    }

    #[Test]
    public function testGetMfaTypeReturnsTypeWhenFound(): void
    {
        $userId = 1;
        $userMfa = $this->createMock(UserMfa::class);
        $userMfa->method('getType')->willReturn(UserMfa::TYPE_APP);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $result = $this->service->getMfaType($userId);
        $this->assertEquals(UserMfa::TYPE_APP, $result);
    }

    #[Test]
    public function testGetMfaTypeReturnsNullWhenNotFound(): void
    {
        $userId = 1;

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn(null);

        $result = $this->service->getMfaType($userId);
        $this->assertNull($result);
    }

    #[Test]
    public function testGetMfaTypeReturnsNullOnDatabaseError(): void
    {
        $userId = 1;

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willThrowException(new \PDOException('Database error'));

        $result = $this->service->getMfaType($userId);
        $this->assertNull($result);
    }

    #[Test]
    public function testGetRecoveryCodesReturnsCodesWhenFound(): void
    {
        $userId = 1;
        $codes = ['code1', 'code2', 'code3'];
        $userMfa = $this->createMock(UserMfa::class);
        $userMfa->method('getRecoveryCodesAsArray')->willReturn($codes);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $result = $this->service->getRecoveryCodes($userId);
        $this->assertEquals($codes, $result);
    }

    #[Test]
    public function testGetRecoveryCodesReturnsEmptyArrayWhenNotFound(): void
    {
        $userId = 1;

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn(null);

        $result = $this->service->getRecoveryCodes($userId);
        $this->assertEquals([], $result);
    }

    #[Test]
    public function testDisableMfaReturnsNullWhenUserNotFound(): void
    {
        $userId = 1;

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn(null);

        $result = $this->service->disableMfa($userId);
        $this->assertNull($result);
    }

    #[Test]
    public function testDisableMfaDisablesAndSaves(): void
    {
        $userId = 1;
        $userMfa = $this->createMock(UserMfa::class);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $userMfa->expects($this->once())->method('disable');

        $this->userMfaRepository->expects($this->once())
            ->method('save')
            ->with($userMfa)
            ->willReturn($userMfa);

        $result = $this->service->disableMfa($userId);
        $this->assertSame($userMfa, $result);
    }

    #[Test]
    public function testReEnablingAfterDisableIssuesNewSecretAndRecoveryCodes(): void
    {
        $userId = 1;
        $userMfa = UserMfa::create($userId, true, 'JBSWY3DPEHPK3PXP', json_encode(['oldcode0001']), UserMfa::TYPE_APP);
        $this->userMfaRepository->method('findByUserId')->with($userId)->willReturn($userMfa);
        $this->userMfaRepository->method('save')->willReturnArgument(0);

        $this->service->disableMfa($userId);
        $this->assertNull($userMfa->getSecret());

        $enabled = $this->service->enableMfa($userId, UserMfa::TYPE_APP);

        $this->assertTrue($enabled->isEnabled());
        $this->assertNotSame('JBSWY3DPEHPK3PXP', $enabled->getSecret());
        $this->assertNotEmpty($enabled->getSecret());
        $this->assertNotEmpty($enabled->getRecoveryCodesAsArray());
        $this->assertNotContains('oldcode0001', $enabled->getRecoveryCodesAsArray());
        $this->assertFalse($enabled->validateRecoveryCode('oldcode0001'));
    }

    #[Test]
    public function testVerifyCodeReturnsFalseWhenUserNotFound(): void
    {
        $userId = 1;

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn(null);

        $result = $this->service->verifyCode($userId, '123456');
        $this->assertFalse($result);
    }

    #[Test]
    public function testVerifyCodeReturnsFalseWhenNoSecret(): void
    {
        $userId = 1;
        $userMfa = $this->createMock(UserMfa::class);
        $userMfa->method('getSecret')->willReturn(null);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $result = $this->service->verifyCode($userId, '123456');
        $this->assertFalse($result);
    }

    #[Test]
    public function testNewTotpSecretsCarry160Bits(): void
    {
        $secret = $this->service->generateSecretKey();

        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
    }

    public function testRecoveryCodesNeverGetShorterThanTheFloor(): void
    {
        $this->configure(['security' => ['mfa.recovery_codes' => 3, 'mfa.recovery_code_length' => 2]]);
        $this->userMfaRepository->method('findByUserId')->willReturn(UserMfa::create(1, true, 'JBSWY3DPEHPK3PXP', null, UserMfa::TYPE_APP));

        $codes = $this->service->regenerateRecoveryCodes(1);

        $this->assertCount(3, $codes);
        foreach ($codes as $code) {
            $this->assertSame(10, strlen($code));
        }
    }

    public function testDefaultRecoveryCodesAreTenCharacters(): void
    {
        // 40 bits, stored salted with bcrypt; online guessing is rate-limited
        $this->configure(['security' => ['mfa.recovery_codes' => 2]]);
        $this->userMfaRepository->method('findByUserId')->willReturn(UserMfa::create(1, true, 'JBSWY3DPEHPK3PXP', null, UserMfa::TYPE_APP));

        foreach ($this->service->regenerateRecoveryCodes(1) as $code) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{10}$/', $code);
        }
    }

    public function testConsumeRecoveryCodeAcceptsAPrintedCodeOnce(): void
    {
        $userId = 1;
        $userMfa = UserMfa::create(
            $userId,
            true,
            'JBSWY3DPEHPK3PXP',
            json_encode(['recovery-one', 'recovery-two']),
            UserMfa::TYPE_APP
        );

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);
        $this->userMfaRepository->expects($this->once())->method('save');

        // The printed code is the only way back into a locked account, so it must be
        // accepted on its own and spent afterwards
        $this->assertTrue($this->service->consumeRecoveryCode($userId, 'recovery-one'));
        $this->assertFalse($this->service->consumeRecoveryCode($userId, 'recovery-one'));
    }

    public function testAFailedAttemptSavesLegacyPlaintextCodesAsHashes(): void
    {
        $userMfa = UserMfa::create(1, true, 'JBSWY3DPEHPK3PXP', json_encode(['recovery-one']), UserMfa::TYPE_APP);
        $this->userMfaRepository->method('findByUserId')->willReturn($userMfa);
        $this->userMfaRepository->expects($this->once())->method('save')
            ->with($this->callback(fn(UserMfa $saved): bool => !str_contains((string)$saved->getRecoveryCodes(), 'recovery-one')));

        $this->assertFalse($this->service->consumeRecoveryCode(1, 'wrong-code'));
        $this->assertFalse($this->service->consumeRecoveryCode(1, 'wrong-code'));
    }

    public function testConsumeRecoveryCodeRefusesATotpCode(): void
    {
        $userId = 1;
        $userMfa = UserMfa::create(
            $userId,
            true,
            'JBSWY3DPEHPK3PXP',
            json_encode(['recovery-one']),
            UserMfa::TYPE_APP
        );

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $this->assertFalse($this->service->consumeRecoveryCode($userId, '123456'));
    }

    public function testVerifyCodeReturnsTrueForValidRecoveryCode(): void
    {
        $userId = 1;
        $userMfa = $this->createMock(UserMfa::class);
        $userMfa->method('getSecret')->willReturn('JBSWY3DPEHPK3PXP');
        $userMfa->method('getType')->willReturn(UserMfa::TYPE_APP);
        $userMfa->method('validateRecoveryCode')
            ->with('recovery123')
            ->willReturn(true);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $this->userMfaRepository->expects($this->once())
            ->method('save')
            ->with($userMfa)
            ->willReturn($userMfa);

        $result = $this->service->verifyCode($userId, 'recovery123');
        $this->assertTrue($result);
    }

    #[Test]
    public function testVerifyCodeReturnsTrueForValidEmailCode(): void
    {
        $userId = 1;
        $verificationCode = '123456';
        $metadata = json_encode([
            'expires_at' => time() + 600, // 10 minutes in the future
            'used' => false
        ]);

        $userMfa = $this->createMock(UserMfa::class);
        $userMfa->method('getSecret')->willReturn($verificationCode);
        $userMfa->method('getType')->willReturn(UserMfa::TYPE_EMAIL);
        $userMfa->method('validateRecoveryCode')->willReturn(false);
        $userMfa->method('getVerificationData')->willReturn($metadata);

        $this->configure(['mail' => ['enabled' => true]]);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $this->userMfaRepository->expects($this->once())
            ->method('save')
            ->with($userMfa)
            ->willReturn($userMfa);

        $result = $this->service->verifyCode($userId, $verificationCode);
        $this->assertTrue($result);
    }

    #[Test]
    public function testAnEmailCodeIsRefusedWhenTheEmailMethodIsDisabledButRecoveryCodesStillWork(): void
    {
        $metadata = json_encode(['expires_at' => time() + 600, 'used' => false]);
        $userMfa = $this->createMock(UserMfa::class);
        $userMfa->method('getSecret')->willReturn('123456');
        $userMfa->method('getType')->willReturn(UserMfa::TYPE_EMAIL);
        $userMfa->method('getVerificationData')->willReturn($metadata);
        $userMfa->method('validateRecoveryCode')->willReturnCallback(fn(string $code): bool => $code === 'recovery123');

        $this->configure(['mail' => ['enabled' => true], 'security' => ['mfa.email_enabled' => false]]);
        $this->userMfaRepository->method('findByUserId')->willReturn($userMfa);
        $this->userMfaRepository->method('save')->willReturn($userMfa);

        $this->assertFalse($this->service->verifyCode(1, '123456'));
        $this->assertTrue($this->service->verifyCode(1, 'recovery123'));
    }

    #[Test]
    public function testNoCodeIsMailedWhenTheEmailMethodIsDisabled(): void
    {
        $this->configure(['mail' => ['enabled' => true], 'security' => ['mfa.email_enabled' => false]]);
        $this->mailService->expects($this->never())->method('sendVerificationCode');

        $sends = [
            fn(): string => $this->service->sendEmailVerificationCode(1, 'test@example.com'),
            fn(): ?string => $this->service->refreshEmailVerificationCodeIfNeeded(1, 'test@example.com'),
        ];
        foreach ($sends as $send) {
            try {
                $send();
                $this->fail('A RuntimeException was expected');
            } catch (RuntimeException $e) {
                $this->assertSame('Email verification is not available because the email method is disabled.', $e->getMessage());
            }
        }
    }

    #[Test]
    public function testVerifyCodeReturnsFalseForExpiredEmailCode(): void
    {
        $userId = 1;
        $verificationCode = '123456';
        $metadata = json_encode([
            'expires_at' => time() - 600, // 10 minutes in the past (expired)
            'used' => false
        ]);

        $userMfa = $this->createMock(UserMfa::class);
        $userMfa->method('getSecret')->willReturn($verificationCode);
        $userMfa->method('getType')->willReturn(UserMfa::TYPE_EMAIL);
        $userMfa->method('validateRecoveryCode')->willReturn(false);
        $userMfa->method('getVerificationData')->willReturn($metadata);

        $this->configure(['mail' => ['enabled' => true]]);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $result = $this->service->verifyCode($userId, $verificationCode);
        $this->assertFalse($result);
    }

    #[Test]
    public function testVerifyCodeReturnsFalseForUsedEmailCode(): void
    {
        $userId = 1;
        $verificationCode = '123456';
        $metadata = json_encode([
            'expires_at' => time() + 600,
            'used' => true // Already used
        ]);

        $userMfa = $this->createMock(UserMfa::class);
        $userMfa->method('getSecret')->willReturn($verificationCode);
        $userMfa->method('getType')->willReturn(UserMfa::TYPE_EMAIL);
        $userMfa->method('validateRecoveryCode')->willReturn(false);
        $userMfa->method('getVerificationData')->willReturn($metadata);

        $this->configure(['mail' => ['enabled' => true]]);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $result = $this->service->verifyCode($userId, $verificationCode);
        $this->assertFalse($result);
    }

    #[Test]
    public function testSendEmailVerificationCodeThrowsWhenMailDisabled(): void
    {
        $this->configure(['mail' => ['enabled' => false]]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Email verification is not available because mail service is disabled.');

        $this->service->sendEmailVerificationCode(1, 'test@example.com');
    }

    #[Test]
    public function testSendEmailVerificationCodeThrowsWhenEmailEmpty(): void
    {
        $this->configure(['mail' => ['enabled' => true]]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Email address is required for email verification.');

        $this->service->sendEmailVerificationCode(1, '');
    }

    #[Test]
    public function testRefreshEmailVerificationCodeIfNeededThrowsWhenMailDisabled(): void
    {
        $this->configure(['mail' => ['enabled' => false]]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Email verification is not available because mail service is disabled.');

        $this->service->refreshEmailVerificationCodeIfNeeded(1, 'test@example.com');
    }

    #[Test]
    public function testRefreshEmailVerificationCodeIfNeededReturnsNullForAppType(): void
    {
        $userId = 1;
        $userMfa = $this->createMock(UserMfa::class);
        $userMfa->method('getType')->willReturn(UserMfa::TYPE_APP);

        $this->configure(['mail' => ['enabled' => true]]);

        // Mock isMailConfigurationValid to return true to bypass the validation check
        $this->mailService->method('isMailConfigurationValid')
            ->willReturn(true);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $result = $this->service->refreshEmailVerificationCodeIfNeeded($userId, 'test@example.com');
        $this->assertNull($result);
    }

    #[Test]
    public function testAnUndeliveredEmailCodeIsNotLeftPending(): void
    {
        $userMfa = UserMfa::create(1, true, null, null, UserMfa::TYPE_EMAIL);
        $this->configure(['mail' => ['enabled' => true]]);
        $this->mailService->method('isMailConfigurationValid')->willReturn(true);
        $this->mailService->method('sendVerificationCode')->willReturn(false);
        $this->userMfaRepository->method('findByUserId')->willReturn($userMfa);

        try {
            $this->service->sendEmailVerificationCode(1, 'test@example.com');
            $this->fail('A failed send must be reported');
        } catch (RuntimeException $e) {
            $this->assertSame('Could not send the verification code by email.', $e->getMessage());
        }

        // The stored code is spent, so the next refresh sends a new one instead of trusting it
        $this->assertTrue($userMfa->getVerificationDataAsArray()['used']);
        $this->assertFalse($this->service->verifyCode(1, (string)$userMfa->getSecret()));
    }

    #[Test]
    public function testAFailedSendLeavesANewerCodeAlone(): void
    {
        $sending = UserMfa::create(1, true, null, null, UserMfa::TYPE_EMAIL);
        // Another request stored and delivered its own code while this send was failing
        $newer = UserMfa::create(1, true, '654321', null, UserMfa::TYPE_EMAIL, '{"code":"654321","expires_at":' . (time() + 600) . ',"used":false}');
        $this->configure(['mail' => ['enabled' => true]]);
        $this->mailService->method('isMailConfigurationValid')->willReturn(true);
        $this->mailService->method('sendVerificationCode')->willReturn(false);
        $this->userMfaRepository->method('findByUserId')->willReturnOnConsecutiveCalls($sending, $newer);
        $this->userMfaRepository->expects($this->once())->method('save')->with($sending);

        try {
            $this->service->sendEmailVerificationCode(1, 'test@example.com');
            $this->fail('A failed send must be reported');
        } catch (RuntimeException) {
        }

        $this->assertFalse($newer->getVerificationDataAsArray()['used']);
    }

    #[Test]
    public function testRefreshReportsAFailedSendInsteadOfReturningNull(): void
    {
        $userMfa = UserMfa::create(1, true, null, null, UserMfa::TYPE_EMAIL);
        $this->configure(['mail' => ['enabled' => true]]);
        $this->mailService->method('isMailConfigurationValid')->willReturn(true);
        $this->mailService->method('sendVerificationCode')->willThrowException(new RuntimeException('SMTP down'));
        $this->userMfaRepository->method('findByUserId')->willReturn($userMfa);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not send the verification code by email.');

        $this->service->refreshEmailVerificationCodeIfNeeded(1, 'test@example.com');
    }

    #[Test]
    public function testGenerateQrCodeSvgReturnsSvgString(): void
    {
        $this->configure(['interface' => ['title' => 'TestApp']]);

        $email = 'test@example.com';
        $secret = $this->service->generateSecretKey();

        $result = $this->service->generateQrCodeSvg($email, $secret);

        $this->assertStringContainsString('<svg', $result);
        $this->assertStringContainsString('</svg>', $result);
    }

    #[Test]
    public function testVerifyCodeRejectsSameLengthWrongEmailCode(): void
    {
        $userId = 1;
        $storedCode = '123456';
        $wrongCode = '123455';
        $metadata = json_encode([
            'expires_at' => time() + 600,
            'used' => false,
        ]);

        $userMfa = $this->createMock(UserMfa::class);
        $userMfa->method('getSecret')->willReturn($storedCode);
        $userMfa->method('getType')->willReturn(UserMfa::TYPE_EMAIL);
        $userMfa->method('validateRecoveryCode')->willReturn(false);
        $userMfa->method('getVerificationData')->willReturn($metadata);

        $this->configure(['mail' => ['enabled' => true]]);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $this->userMfaRepository->expects($this->never())->method('save');

        $this->assertFalse($this->service->verifyCode($userId, $wrongCode));
    }

    #[Test]
    public function testVerifyCodeAcceptsEmailCodeWithSurroundingWhitespace(): void
    {
        $userId = 1;
        $storedCode = '123456';
        $metadata = json_encode([
            'expires_at' => time() + 600,
            'used' => false,
        ]);

        $userMfa = $this->createMock(UserMfa::class);
        $userMfa->method('getSecret')->willReturn($storedCode);
        $userMfa->method('getType')->willReturn(UserMfa::TYPE_EMAIL);
        $userMfa->method('validateRecoveryCode')->willReturn(false);
        $userMfa->method('getVerificationData')->willReturn($metadata);

        $this->configure(['mail' => ['enabled' => true]]);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $this->userMfaRepository->expects($this->once())
            ->method('save')
            ->willReturn($userMfa);

        $this->assertTrue($this->service->verifyCode($userId, "  $storedCode  "));
    }

    #[Test]
    public function testVerifyCodeReturnsFalseForInvalidTotpSecretFormat(): void
    {
        $userId = 1;
        $userMfa = $this->createMock(UserMfa::class);
        $userMfa->method('getSecret')->willReturn('invalid!secret'); // Invalid Base32
        $userMfa->method('getType')->willReturn(UserMfa::TYPE_APP);
        $userMfa->method('validateRecoveryCode')->willReturn(false);

        $this->userMfaRepository->method('findByUserId')
            ->with($userId)
            ->willReturn($userMfa);

        $result = $this->service->verifyCode($userId, '123456');
        $this->assertFalse($result);
    }

    private function configureMfaEnforcementSettings(bool $enabled, bool $enforced, bool $skipForExternalAuth): void
    {
        $this->configure(['security' => [
            'mfa.enabled' => $enabled,
            'mfa.enforced' => $enforced,
            'mfa.skip_for_external_auth' => $skipForExternalAuth,
        ]]);
    }

    private function createDbWithEnforcementPermission(bool $hasPermission): PDO
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn($hasPermission ? ['permission' => Permission::PERM_USER_ENFORCE_MFA] : false);

        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($stmt);

        return $db;
    }

    #[Test]
    public function testIsMfaEnforcedReturnsFalseWhenMfaDisabled(): void
    {
        $this->configureMfaEnforcementSettings(false, true, false);

        $this->assertFalse($this->service->isMfaEnforced(1, new \stdClass()));
    }

    #[Test]
    public function testIsMfaEnforcedReturnsFalseWhenNotEnforcedGlobally(): void
    {
        $this->configureMfaEnforcementSettings(true, false, false);

        $this->assertFalse($this->service->isMfaEnforced(1, new \stdClass()));
    }

    #[Test]
    public function testIsMfaEnforcedSkipsExternalAuthMethodsWhenConfigured(): void
    {
        $this->configureMfaEnforcementSettings(true, true, true);

        // stdClass as db proves the permission query is never reached
        foreach (UserContextService::EXTERNAL_AUTH_METHODS as $authMethod) {
            $this->assertFalse($this->service->isMfaEnforced(1, new \stdClass(), $authMethod));
        }
    }

    #[Test]
    public function testIsMfaEnforcedDoesNotSkipInternalAuth(): void
    {
        $this->configureMfaEnforcementSettings(true, true, true);
        $db = $this->createDbWithEnforcementPermission(true);

        $this->assertTrue($this->service->isMfaEnforced(1, $db, 'internal'));
        $this->assertTrue($this->service->isMfaEnforced(1, $db, 'basic_auth'));
        $this->assertTrue($this->service->isMfaEnforced(1, $db, null));
    }

    #[Test]
    public function testIsMfaEnforcedDoesNotSkipExternalAuthWhenSettingDisabled(): void
    {
        $this->configureMfaEnforcementSettings(true, true, false);
        $db = $this->createDbWithEnforcementPermission(true);

        $this->assertTrue($this->service->isMfaEnforced(1, $db, 'ldap'));
    }

    #[Test]
    public function testIsMfaEnforcedReturnsFalseWithoutEnforcementPermission(): void
    {
        $this->configureMfaEnforcementSettings(true, true, false);
        $db = $this->createDbWithEnforcementPermission(false);

        $this->assertFalse($this->service->isMfaEnforced(1, $db, 'internal'));
    }

    #[Test]
    public function testIsMfaEnforcedRethrowsDatabaseErrors(): void
    {
        $this->configureMfaEnforcementSettings(true, true, false);
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willThrowException(new \PDOException('Database error'));

        $this->expectException(\PDOException::class);
        $this->service->isMfaEnforced(1, $db, 'internal');
    }
}
