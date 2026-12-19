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

namespace Poweradmin\Tests\Unit\Domain\Service;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\MailService;
use Poweradmin\Domain\Model\UserMfa;
use Poweradmin\Domain\Repository\UserMfaRepositoryInterface;
use Poweradmin\Domain\Service\MfaService;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Repository\DbUserMfaRepository;
use PragmaRX\Google2FA\Google2FA;

#[CoversClass(MfaService::class)]
#[CoversClass(DbUserMfaRepository::class)]
#[CoversClass(UserMfa::class)]
class MfaServiceTotpSingleUseTest extends TestCase
{
    private const SECRET = 'JBSWY3DPEHPK3PXP';
    private const RECOVERY = 'abcdef0123';

    private Google2FA $google2fa;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/InMemoryMfaRepository.php';
    }

    protected function setUp(): void
    {
        $this->google2fa = new Google2FA();
    }

    private function inMemoryRepository(): InMemoryMfaRepository
    {
        return new InMemoryMfaRepository(self::SECRET, self::RECOVERY);
    }

    private function service(UserMfaRepositoryInterface $repository): MfaService
    {
        return new MfaService(
            $repository,
            $this->createMock(ConfigurationManager::class),
            $this->createMock(MailService::class)
        );
    }

    private function codeForStep(int $step): string
    {
        return $this->google2fa->oathTotp(self::SECRET, $step);
    }

    private function currentStep(): int
    {
        return $this->google2fa->getTimestamp();
    }

    #[Test]
    public function testSameCodeIsRefusedTheSecondTime(): void
    {
        $step = $this->currentStep();
        $service = $this->service($this->inMemoryRepository());
        $code = $this->codeForStep($step);

        $this->assertTrue($service->verifyCode(1, $code));
        $this->assertFalse($service->verifyCode(1, $code));
    }

    #[Test]
    public function testEarlierStepIsRefusedAfterALaterOneWasAccepted(): void
    {
        $step = $this->currentStep();
        $service = $this->service($this->inMemoryRepository());

        $this->assertTrue($service->verifyCode(1, $this->codeForStep($step)));
        $this->assertFalse($service->verifyCode(1, $this->codeForStep($step - 1)));
    }

    #[Test]
    public function testNextStepCodeIsAccepted(): void
    {
        $step = $this->currentStep();
        $service = $this->service($this->inMemoryRepository());

        $this->assertTrue($service->verifyCode(1, $this->codeForStep($step)));
        $this->assertTrue($service->verifyCode(1, $this->codeForStep($step + 1)));
    }

    #[Test]
    public function testStepEqualToTheStoredOneAndEarlierAreRefused(): void
    {
        $step = $this->currentStep();
        $service = $this->service($this->inMemoryRepository());

        $this->assertTrue($service->verifyCode(1, $this->codeForStep($step + 1)));
        $this->assertFalse($service->verifyCode(1, $this->codeForStep($step + 1)));
        $this->assertFalse($service->verifyCode(1, $this->codeForStep($step)));
    }

    #[Test]
    public function testOnlyTheStepCounterIsStored(): void
    {
        $step = $this->currentStep();
        $repository = $this->inMemoryRepository();
        $code = $this->codeForStep($step);

        $this->service($repository)->verifyCode(1, $code);

        $this->assertStringNotContainsString($code, (string) $repository->row['verification_data']);
        $this->assertSame($step, json_decode($repository->row['verification_data'], true)['totp_step']);
    }

    #[Test]
    public function testParallelClaimLosesAndIsRefused(): void
    {
        $step = $this->currentStep();
        $repository = $this->inMemoryRepository();
        $service = $this->service($repository);
        $code = $this->codeForStep($step);

        // A second request claims the same step between this request's read and its claim.
        $repository->beforeClaim = function () use ($repository, $service, $code): void {
            $repository->beforeClaim = null;
            $this->assertTrue($service->verifyCode(1, $code));
        };

        $this->assertFalse($service->verifyCode(1, $code));
    }

    #[Test]
    public function testClaimLostToUnrelatedWriteIsRetried(): void
    {
        $step = $this->currentStep();
        $repository = $this->inMemoryRepository();
        $service = $this->service($repository);
        $code = $this->codeForStep($step);

        // Another request bumps the failure counter, which changes the stored value but not the step.
        $repository->beforeClaim = function () use ($repository): void {
            $repository->beforeClaim = null;
            $repository->row['verification_data'] = json_encode(['failed_attempts' => 1]);
        };

        $this->assertTrue($service->verifyCode(1, $code));
        $this->assertSame($step, json_decode($repository->row['verification_data'], true)['totp_step']);
    }

    #[Test]
    public function testRecoveryCodeWorksAfterRefusedReplay(): void
    {
        $step = $this->currentStep();
        $service = $this->service($this->inMemoryRepository());
        $code = $this->codeForStep($step);

        $this->assertTrue($service->verifyCode(1, $code));
        $this->assertFalse($service->verifyCode(1, $code));
        $this->assertTrue($service->verifyCode(1, self::RECOVERY));
    }

    #[Test]
    public function testStoredStepFromAFutureClockIsIgnored(): void
    {
        $step = $this->currentStep();
        $repository = $this->inMemoryRepository();
        $repository->row['verification_data'] = json_encode(['totp_step' => $step + 500]);

        $this->assertTrue($this->service($repository)->verifyCode(1, $this->codeForStep($step)));
        $this->assertSame($step, json_decode($repository->row['verification_data'], true)['totp_step']);
    }

    #[Test]
    public function testNewSecretClearsTheStoredStep(): void
    {
        $userMfa = UserMfa::create(1, true, self::SECRET, null, UserMfa::TYPE_APP, json_encode(['totp_step' => 99, 'failed_attempts' => 2]));

        $userMfa->setSecret(self::SECRET);
        $this->assertSame(99, $userMfa->getVerificationDataAsArray()['totp_step']);

        $userMfa->setSecret('KRSXG5CTMVRXEZLU');
        $this->assertSame(['failed_attempts' => 2], $userMfa->getVerificationDataAsArray());
    }

    #[Test]
    public function testDatabaseClaimIsAtomicAndAppOnly(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE user_mfa (id INTEGER PRIMARY KEY, user_id INTEGER, enabled INTEGER, secret TEXT, recovery_codes TEXT, type TEXT, last_used_at TEXT, created_at TEXT, updated_at TEXT, verification_data TEXT NULL)');
        $pdo->exec("INSERT INTO user_mfa (id, user_id, enabled, secret, type, created_at) VALUES (1, 1, 1, 's', 'app', '2026-01-01 00:00:00')");
        $pdo->exec("INSERT INTO user_mfa (id, user_id, enabled, secret, type, created_at) VALUES (2, 2, 1, 's', 'email', '2026-01-01 00:00:00')");
        $repository = new DbUserMfaRepository($pdo, $this->createMock(ConfigurationManager::class));

        $this->assertTrue($repository->claimAppVerificationData(1, null, '{"totp_step":5}'));
        $this->assertFalse($repository->claimAppVerificationData(1, null, '{"totp_step":5}'));
        $this->assertFalse($repository->claimAppVerificationData(1, '{"totp_step":4}', '{"totp_step":6}'));
        $this->assertTrue($repository->claimAppVerificationData(1, '{"totp_step":5}', '{"totp_step":6}'));
        $this->assertFalse($repository->claimAppVerificationData(2, null, '{"totp_step":6}'));
        $this->assertNotNull($repository->findById(1)->getLastUsedAt());
    }

    #[Test]
    public function testStaleWholeRowSaveKeepsTheStoredStepOfAnAppRow(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE user_mfa (id INTEGER PRIMARY KEY, user_id INTEGER, enabled INTEGER, secret TEXT, recovery_codes TEXT, type TEXT, last_used_at TEXT, created_at TEXT, updated_at TEXT, verification_data TEXT NULL)');
        $pdo->exec("INSERT INTO user_mfa (id, user_id, enabled, secret, type, created_at, verification_data) VALUES (1, 1, 1, 's', 'app', '2026-01-01 00:00:00', '{\"totp_step\":4}')");
        $repository = new DbUserMfaRepository($pdo, $this->createMock(ConfigurationManager::class));

        $stale = $repository->findById(1);
        $this->assertTrue($repository->claimAppVerificationData(1, '{"totp_step":4}', '{"totp_step":6}'));

        $stale->updateLastUsed();
        $repository->save($stale);
        $this->assertSame(6, $repository->findById(1)->getVerificationDataAsArray()['totp_step']);

        // A new secret, or a switch to email, still writes the submitted data.
        $stale->setSecret('t');
        $repository->save($stale);
        $this->assertSame([], $repository->findById(1)->getVerificationDataAsArray());
    }

    #[Test]
    public function testClearingFailuresKeepsTheStoredStep(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE user_mfa (id INTEGER PRIMARY KEY, user_id INTEGER, enabled INTEGER, secret TEXT, recovery_codes TEXT, type TEXT, last_used_at TEXT, created_at TEXT, updated_at TEXT, verification_data TEXT NULL)');
        $pdo->exec("INSERT INTO user_mfa (id, user_id, enabled, secret, type, created_at, verification_data) VALUES (1, 1, 1, 's', 'app', '2026-01-01 00:00:00', '{\"totp_step\":4,\"failed_attempts\":3}')");
        $repository = new DbUserMfaRepository($pdo, $this->createMock(ConfigurationManager::class));

        $repository->clearVerificationFailures(1);

        $this->assertSame(['totp_step' => 4], $repository->findById(1)->getVerificationDataAsArray());
    }
}
