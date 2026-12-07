<?php

namespace Poweradmin\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Enum\AuthMethod;
use Poweradmin\Application\Service\Auth\UserAuthenticationService;

class UserAuthenticationServiceTest extends TestCase
{
    protected UserAuthenticationService $userAuthService;

    protected function setUp(): void
    {
        $passwordEncryption = 'bcrypt';
        $passwordEncryptionCost = 12;

        $this->userAuthService = new UserAuthenticationService($passwordEncryption, $passwordEncryptionCost);
    }

    public function testSaltLength(): void
    {
        $len = 5;
        $salt = $this->userAuthService->generateSalt($len);
        $this->assertEquals($len, strlen($salt), 'Generated salt length should match the input length');
    }

    public function testSaltCharacters(): void
    {
        $len = 10;
        $salt = $this->userAuthService->generateSalt($len);
        $valid_characters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ1234567890@#$%^*()_-!';

        for ($i = 0; $i < $len; $i++) {
            $this->assertTrue(str_contains($valid_characters, $salt[$i]), 'Generated salt should only contain valid characters');
        }
    }

    public function testSaltEdgeCaseZeroLength(): void
    {
        $len = 0;
        $salt = $this->userAuthService->generateSalt($len);
        $this->assertEquals($len, strlen($salt), 'Generated salt length should be 0 when input length is 0');
    }

    public function testSaltEdgeCaseNegativeLength(): void
    {
        $len = -5;
        $salt = $this->userAuthService->generateSalt($len);
        $this->assertEmpty($salt, 'Generated salt should be empty when input length is negative');
    }

    public function testSaltUniqueness(): void
    {
        $len = 10;
        $salt1 = $this->userAuthService->generateSalt($len);
        $salt2 = $this->userAuthService->generateSalt($len);

        $this->assertNotEquals($salt1, $salt2, 'Two generated salts should not be equal');
    }

    public function testHashMd5Rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $userAuthService = new UserAuthenticationService('md5');
        $userAuthService->hashPassword('test_password');
    }

    public function testHashMd5SaltRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $userAuthService = new UserAuthenticationService('md5salt');
        $userAuthService->hashPassword('test_password');
    }

    public function testBcryptCostOutsideTheValidRangeHashesAtTheNearestValidCost(): void
    {
        $tooLow = new UserAuthenticationService('bcrypt', 1);
        $this->assertStringStartsWith('$2y$04$', $tooLow->hashPassword('secret'));

        $valid = new UserAuthenticationService('bcrypt', 13);
        $this->assertStringStartsWith('$2y$13$', $valid->hashPassword('secret'));
        $this->assertFalse($valid->requiresRehash($valid->hashPassword('secret')));
    }

    public function testHashBcrypt(): void
    {
        $password = 'test_password';

        $hash = $this->userAuthService->hashPassword($password);
        $this->assertTrue(password_verify($password, $hash), 'Generated hash should match bcrypt hash');
    }

    public function testHashEdgeCaseEmptyPassword(): void
    {
        $password = '';

        $hash = $this->userAuthService->hashPassword($password);
        $this->assertTrue(password_verify($password, $hash), 'Generated hash should match bcrypt hash for an empty password');
    }

    public function testVerifyLegacyMd5(): void
    {
        $password = 'test_password';
        // Pre-computed md5 hash simulating an existing database record
        $hash = '16ec1ebb01fe02ded9b7d5447d3dfc65';
        $result = $this->userAuthService->verifyPassword($password, $hash);

        $this->assertTrue($result, 'Password verification should be successful for legacy MD5 hash');
    }

    public function testVerifyLegacyMd5Salt(): void
    {
        $password = 'test_password';
        // Pre-computed md5salt hash simulating an existing database record
        $hash = $this->userAuthService->combineSalts('abcde', $password);
        $result = $this->userAuthService->verifyPassword($password, $hash);

        $this->assertTrue($result, 'Password verification should be successful for legacy MD5 hash with salt');
    }

    public function testVerifyBcrypt(): void
    {
        $password = 'test_password';

        $hash = $this->userAuthService->hashPassword($password);
        $result = $this->userAuthService->verifyPassword($password, $hash);

        $this->assertTrue($result, 'Password verification should be successful for bcrypt hash');
    }

    public function testVerifyEdgeCaseIncorrectPassword(): void
    {
        $password = 'test_password';
        $incorrect_password = 'wrong_password';

        $hash = $this->userAuthService->hashPassword($password);
        $result = $this->userAuthService->verifyPassword($incorrect_password, $hash);

        $this->assertFalse($result, 'Password verification should fail for an incorrect password');
    }

    public function testVerifyEdgeCaseEmptyPassword(): void
    {
        $password = 'test_password';
        $empty_password = '';

        $hash = $this->userAuthService->hashPassword($password);
        $result = $this->userAuthService->verifyPassword($empty_password, $hash);

        $this->assertFalse($result, 'Password verification should fail for an empty password');
    }

    public function testNeedsRehashBcrypt(): void
    {
        $password_encryption = 'bcrypt';
        $password_encryption_cost = 10;
        $password = 'test_password';

        $userAuthService = new UserAuthenticationService($password_encryption, $password_encryption_cost);
        $hash = $userAuthService->hashPassword($password);
        $result = $userAuthService->requiresRehash($hash);

        $this->assertFalse($result, 'Password hash should not need rehash for correct bcrypt cost');
    }

    public function testNeedsRehashBcryptChangedCost(): void
    {
        $userAuthServiceOld = new UserAuthenticationService('bcrypt', 10);
        $password = 'test_password';

        $hash = $userAuthServiceOld->hashPassword($password);

        $userAuthServiceNew = new UserAuthenticationService('bcrypt', 11);
        $result = $userAuthServiceNew->requiresRehash($hash);

        $this->assertTrue($result, 'Password hash should need rehash for changed bcrypt cost');
    }

    public function testNeedsRehashLegacyMd5(): void
    {
        $password = 'test_password';
        // Pre-computed md5 hash simulating an existing database record
        $hash = md5($password);

        $userAuthServiceNew = new UserAuthenticationService('bcrypt');
        $result = $userAuthServiceNew->requiresRehash($hash);

        $this->assertTrue($result, 'Legacy MD5 hash should need rehash when encryption is bcrypt');
    }

    public function testNeedsRehashEdgeCaseInvalidHash(): void
    {
        $invalid_hash = 'invalid_hash';

        $this->expectException(InvalidArgumentException::class);
        $this->userAuthService->requiresRehash($invalid_hash);
    }

    public function testDetermineHashAlgorithmMd5(): void
    {
        $md5_hash = md5('test_password');
        $hash_type = $this->userAuthService->identifyHashAlgorithm($md5_hash);

        $this->assertEquals('md5', $hash_type, 'Hash type should be determined as MD5');
    }

    public function testDetermineHashAlgorithmMd5Salt(): void
    {
        // Pre-computed md5salt hash simulating an existing database record
        $md5salt_hash = $this->userAuthService->combineSalts('abcde', 'test_password');
        $hash_type = $this->userAuthService->identifyHashAlgorithm($md5salt_hash);

        $this->assertEquals('md5salt', $hash_type, 'Hash type should be determined as MD5 with salt');
    }

    public function testDetermineHashAlgorithmBcrypt(): void
    {
        $password = 'test_password';

        $bcrypt_hash = $this->userAuthService->hashPassword($password);
        $hash_type = $this->userAuthService->identifyHashAlgorithm($bcrypt_hash);

        $this->assertEquals('bcrypt', $hash_type, 'Hash type should be determined as bcrypt');
    }

    public function testDetermineHashAlgorithmEdgeCaseInvalidHash(): void
    {
        $invalid_hash = 'invalid_hash';

        $this->expectException(InvalidArgumentException::class);
        $this->userAuthService->identifyHashAlgorithm($invalid_hash);
    }

    public function testGenMixSalt(): void
    {
        $password = 'test_password';

        $md5salt_hash = $this->userAuthService->generateCombinedSalt($password);
        $hash_parts = explode(':', $md5salt_hash);

        $this->assertCount(2, $hash_parts, 'MD5 with salt hash should contain two parts separated by a colon');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $hash_parts[0], 'First part of the hash should be a 32-character MD5 hash');
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9@#$%^*()_\-!]{5}$/', $hash_parts[1], 'Second part of the hash should be a 5-character salt');
    }

    public function testGenMixSaltEdgeCaseEmptyPassword(): void
    {
        $password = '';

        $md5salt_hash = $this->userAuthService->generateCombinedSalt($password);
        $hash_parts = explode(':', $md5salt_hash);

        $this->assertCount(2, $hash_parts, 'MD5 with salt hash should contain two parts separated by a colon');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $hash_parts[0], 'First part of the hash should be a 32-character MD5 hash');
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9@#$%^*()_\-!]{5}$/', $hash_parts[1], 'Second part of the hash should be a 5-character salt');
    }

    public function testMixSalt(): void
    {
        $password = 'test_password';
        $salt = 'abcde';

        $md5salt_hash = $this->userAuthService->combineSalts($salt, $password);
        $hash_parts = explode(':', $md5salt_hash);

        $this->assertCount(2, $hash_parts, 'MD5 with salt hash should contain two parts separated by a colon');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $hash_parts[0], 'First part of the hash should be a 32-character MD5 hash');
        $this->assertEquals($salt, $hash_parts[1], 'Second part of the hash should be the provided salt');
    }

    public function testMixSaltEdgeCaseEmptyPassword(): void
    {
        $password = '';
        $salt = 'abcde';

        $md5salt_hash = $this->userAuthService->combineSalts($salt, $password);
        $hash_parts = explode(':', $md5salt_hash);

        $this->assertCount(2, $hash_parts, 'MD5 with salt hash should contain two parts separated by a colon');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $hash_parts[0], 'First part of the hash should be a 32-character MD5 hash');
        $this->assertEquals($salt, $hash_parts[1], 'Second part of the hash should be the provided salt');
    }

    public function testMixSaltEdgeCaseEmptySalt(): void
    {
        $password = 'test_password';
        $salt = '';

        $md5salt_hash = $this->userAuthService->combineSalts($salt, $password);
        $hash_parts = explode(':', $md5salt_hash);

        $this->assertCount(2, $hash_parts, 'MD5 with salt hash should contain two parts separated by a colon');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $hash_parts[0], 'First part of the hash should be a 32-character MD5 hash');
        $this->assertEquals($salt, $hash_parts[1], 'Second part of the hash should be the provided salt');
    }

    public function testExtractSalt(): void
    {
        $md5salt_hash = '0cc175b9c0f1b6a831c399e269772661:abcde';

        $extracted_salt = $this->userAuthService->extractUserSalt($md5salt_hash);

        $this->assertEquals('abcde', $extracted_salt, 'Salt should be extracted correctly from the MD5 with salt hash');
    }

    public function testExtractSaltEdgeCaseNoSalt(): void
    {
        $md5_hash = '0cc175b9c0f1b6a831c399e269772661';

        $extracted_salt = $this->userAuthService->extractUserSalt($md5_hash);

        $this->assertEquals('', $extracted_salt, 'Empty salt should be returned if the hash does not contain a salt');
    }

    public function testExtractSaltEdgeCaseInvalidHash(): void
    {
        $invalid_hash = 'invalid_hash';

        $extracted_salt = $this->userAuthService->extractUserSalt($invalid_hash);

        $this->assertEquals('', $extracted_salt, 'Empty salt should be returned if the hash is invalid');
    }

    public function testHashAndVerifySpecialChars(): void
    {
        $password = 'test_p@$$w0rd!';

        $hash = $this->userAuthService->hashPassword($password);
        $result = $this->userAuthService->verifyPassword($password, $hash);

        $this->assertTrue($result, 'Password verification should be successful for a password containing special characters');
    }

    public function testHashAndVerifyLongPassword(): void
    {
        $password = str_repeat('a', 4096);

        $hash = $this->userAuthService->hashPassword($password);
        $result = $this->userAuthService->verifyPassword($password, $hash);

        $this->assertTrue($result, 'Password verification should be successful for a very long password');
    }

    public function testHashAndVerifyUnicodePassword(): void
    {
        $password = 'tést_pàsswórd';

        $hash = $this->userAuthService->hashPassword($password);
        $result = $this->userAuthService->verifyPassword($password, $hash);

        $this->assertTrue($result, 'Password verification should be successful for a unicode password');
    }

    /**
     * LDAP/OIDC/SAML-provisioned accounts store an empty hash. That must read as a
     * failed verification rather than throwing, which callers surface as a 500.
     */
    public function testVerifyPasswordReturnsFalseForEmptyHash(): void
    {
        $this->assertFalse($this->userAuthService->verifyPassword('any-password', ''));
    }

    public function testVerifyPasswordStillRejectsAnUnknownHashFormat(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->userAuthService->verifyPassword('any-password', 'not-a-recognised-hash');
    }

    /**
     * #[\SensitiveParameter] does not inherit, so this asserts the annotation is
     * on the frame that actually runs rather than only on a parent or interface.
     */
    public function testPasswordIsRedactedFromAStackTrace(): void
    {
        $ignoreArgs = (string) ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $service = new UserAuthenticationService('not-a-real-algorithm');
            $service->hashPassword('hunter2');
            $this->fail('Expected an unsupported encryption method to throw');
        } catch (InvalidArgumentException $e) {
            $trace = $e->getTraceAsString();
            $this->assertStringNotContainsString('hunter2', $trace);
            $this->assertStringContainsString('SensitiveParameterValue', $trace);
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArgs);
        }
    }

    public function testDummyVerificationHashIsAWellFormedBcryptHash(): void
    {
        $hash = (new UserAuthenticationService('bcrypt', 12))->dummyVerificationHash();

        $this->assertSame(60, strlen($hash));
        $this->assertStringStartsWith('$2y$12$', $hash);
        $this->assertNotFalse(password_get_info($hash)['algo']);
    }

    #[DataProvider('configuredCostProvider')]
    public function testDummyVerificationHashUsesTheConfiguredCost(int $cost, string $expectedPrefix): void
    {
        $hash = (new UserAuthenticationService('bcrypt', $cost))->dummyVerificationHash();

        $this->assertStringStartsWith($expectedPrefix, $hash);
        $this->assertSame($cost, password_get_info($hash)['options']['cost']);
    }

    public static function configuredCostProvider(): array
    {
        return [
            'cost 10' => [10, '$2y$10$'],
            'cost 12' => [12, '$2y$12$'],
            'cost 13' => [13, '$2y$13$'],
        ];
    }

    public function testDummyVerificationHashClampsAnOutOfRangeCost(): void
    {
        // A misconfigured cost must still yield a hash password_verify will run,
        // otherwise the equalising verification silently becomes a no-op.
        $this->assertStringStartsWith('$2y$04$', (new UserAuthenticationService('bcrypt', 1))->dummyVerificationHash());

        // Capped well under bcrypt's maximum of 31: at that cost a single verify
        // runs for hours, so a mistyped setting would hang every missing-user login.
        $this->assertStringStartsWith('$2y$15$', (new UserAuthenticationService('bcrypt', 99))->dummyVerificationHash());
        $this->assertLessThanOrEqual(15, password_get_info((new UserAuthenticationService('bcrypt', 31))->dummyVerificationHash())['options']['cost']);
    }

    public function testDummyVerificationHashDoesNotMatchAnyPassword(): void
    {
        $service = new UserAuthenticationService('bcrypt', 4);
        $hash = $service->dummyVerificationHash();

        foreach (['', 'password', 'hunter2', 'admin'] as $candidate) {
            $this->assertFalse($service->verifyPassword($candidate, $hash));
        }
    }

    public function testDummyVerificationHashCostsAboutTheSameAsARealVerification(): void
    {
        // The whole point is that a login for a missing user is not measurably
        // faster than one for a real user, so the two must stay within an order
        // of magnitude. Deliberately loose - this runs on shared CI hardware.
        $service = new UserAuthenticationService('bcrypt', 8);
        $realHash = $service->hashPassword('correct-horse');

        $start = microtime(true);
        $service->verifyPassword('wrong', $realHash);
        $real = microtime(true) - $start;

        $start = microtime(true);
        $service->verifyPassword('wrong', $service->dummyVerificationHash());
        $dummy = microtime(true) - $start;

        $this->assertGreaterThan($real / 10, $dummy);
        $this->assertLessThan($real * 10, $dummy);
    }

    public function testHashesThatVerifyInstantlyAreDetectableSoTheyCanBePadded(): void
    {
        // SqlAuthenticator pads these cases with a dummy verification. If this
        // detection ever stops working, an externally provisioned account becomes
        // distinguishable from a username that does not exist.
        $this->assertNull(password_get_info('')['algo']);
        $this->assertNull(password_get_info('0cc175b9c0f1b6a831c399e269772661:abcde')['algo']);

        $bcrypt = (new UserAuthenticationService('bcrypt', 4))->dummyVerificationHash();
        $this->assertNotNull(password_get_info($bcrypt)['algo']);
    }

    public function testDummyVerificationHashIsBcryptEvenForArgon(): void
    {
        // Argon installs still get a bcrypt delay rather than none; a constant per
        // parameter set is not worth it for the residual difference.
        $hash = (new UserAuthenticationService('argon2id', 12))->dummyVerificationHash();

        $this->assertStringStartsWith('$2y$', $hash);
    }

    /**
     * LDAP and web server accounts store a placeholder instead of a hash; a posted
     * password must fail against it rather than throw.
     */
    public function testPlaceholdersOfExternalAccountsNeverVerify(): void
    {
        $this->assertFalse($this->userAuthService->verifyPassword('LDAP_USER', AuthMethod::LDAP_PASSWORD_PLACEHOLDER));
        $this->assertFalse($this->userAuthService->verifyPassword('REMOTE_USER', AuthMethod::REMOTE_USER_PASSWORD_PLACEHOLDER));
    }

    /** Pins bcrypt's 72-byte limit: stored hashes of longer passwords must keep verifying */
    public function testBcryptIgnoresEverythingPastTheSeventySecondByte(): void
    {
        $prefix = str_repeat('a', 72);
        $hash = $this->userAuthService->hashPassword($prefix . 'first-tail');

        $this->assertTrue($this->userAuthService->verifyPassword($prefix . 'first-tail', $hash));
        $this->assertTrue($this->userAuthService->verifyPassword($prefix . 'other-tail', $hash));
        $this->assertFalse($this->userAuthService->verifyPassword(str_repeat('a', 71) . 'b', $hash));
    }

    public function testBcryptCountsBytesSoMultibyteTextReachesTheLimitSooner(): void
    {
        $prefix = str_repeat('ą', 36);
        $hash = $this->userAuthService->hashPassword($prefix . 'x');

        $this->assertSame(72, strlen($prefix));
        $this->assertTrue($this->userAuthService->verifyPassword($prefix . 'y', $hash));
    }

    public function testArgon2idHashesTheWholePassword(): void
    {
        if (!defined('PASSWORD_ARGON2ID')) {
            $this->markTestSkipped('PHP is built without Argon2');
        }
        $service = new UserAuthenticationService('argon2id', 12);
        $prefix = str_repeat('a', 72);
        $hash = $service->hashPassword($prefix . 'first-tail');

        $this->assertTrue($service->verifyPassword($prefix . 'first-tail', $hash));
        $this->assertFalse($service->verifyPassword($prefix . 'other-tail', $hash));
    }

    /** Switching password_encryption must not lock anyone out: old hashes verify, then get upgraded at login */
    public function testABcryptHashStillVerifiesAndAsksForRehashAfterSwitchingToArgon2id(): void
    {
        if (!defined('PASSWORD_ARGON2ID')) {
            $this->markTestSkipped('PHP is built without Argon2');
        }
        $password = str_repeat('a', 72) . 'tail';
        $bcryptHash = $this->userAuthService->hashPassword($password);
        $argon = new UserAuthenticationService('argon2id', 12);

        $this->assertTrue($argon->verifyPassword($password, $bcryptHash));
        $this->assertTrue($argon->requiresRehash($bcryptHash));

        $upgraded = $argon->hashPassword($password);
        $this->assertTrue($argon->verifyPassword($password, $upgraded));
        $this->assertFalse($argon->requiresRehash($upgraded));
    }

    public function testAnArgon2idHashStillVerifiesAfterSwitchingBackToBcrypt(): void
    {
        if (!defined('PASSWORD_ARGON2ID')) {
            $this->markTestSkipped('PHP is built without Argon2');
        }
        $argonHash = (new UserAuthenticationService('argon2id', 12))->hashPassword('test_password');

        $this->assertTrue($this->userAuthService->verifyPassword('test_password', $argonHash));
        $this->assertTrue($this->userAuthService->requiresRehash($argonHash));
    }
}
