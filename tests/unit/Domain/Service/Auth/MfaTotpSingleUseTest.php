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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use PragmaRX\Google2FA\Google2FA;
use Poweradmin\Domain\Model\UserMfa;
use Poweradmin\Domain\Port\MfaVerificationMailerInterface;
use Poweradmin\Domain\Service\Auth\MfaService;
use Poweradmin\Infrastructure\Auth\BaconQrCodeRenderer;
use Poweradmin\Infrastructure\Auth\Google2FaTotp;
use Poweradmin\Infrastructure\Repository\DbUserMfaRepository;
use TestHelpers\FakeConfiguration;

#[CoversClass(MfaService::class)]
#[CoversClass(DbUserMfaRepository::class)]
class MfaTotpSingleUseTest extends TestCase
{
    private PDO $db;
    private DbUserMfaRepository $repository;
    private MfaService $service;
    private Google2FA $google2fa;
    private string $secret;
    private int $step;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE user_mfa (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 0,
            secret VARCHAR(255) NULL,
            recovery_codes TEXT NULL,
            type VARCHAR(20) NOT NULL DEFAULT 'app',
            last_used_at TIMESTAMP NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL,
            verification_data TEXT NULL
        )");

        $config = new FakeConfiguration(['database' => ['type' => 'sqlite']]);
        $this->repository = new DbUserMfaRepository($this->db, $config);
        $this->service = new MfaService(
            $this->repository,
            $config,
            $this->createMock(MfaVerificationMailerInterface::class),
            new Google2FaTotp(),
            new BaconQrCodeRenderer()
        );
        $this->google2fa = new Google2FA();
        $this->secret = $this->google2fa->generateSecretKey();
        $this->step = $this->google2fa->getTimestamp();

        $mfa = UserMfa::create(7, true, $this->secret);
        $mfa->generateRecoveryCodes(2, 5);
        $this->repository->save($mfa);
    }

    private function codeAt(int $stepOffset): string
    {
        return $this->google2fa->oathTotp($this->secret, $this->step + $stepOffset);
    }

    #[Test]
    public function testTheSameCodeIsRefusedTheSecondTime(): void
    {
        $code = $this->codeAt(0);

        $this->assertTrue($this->service->verifyCode(7, $code));
        $this->assertFalse($this->service->verifyCode(7, $code));
    }

    #[Test]
    public function testACodeFromTheNextStepIsAccepted(): void
    {
        $this->assertTrue($this->service->verifyCode(7, $this->codeAt(0)));
        $this->assertTrue($this->service->verifyCode(7, $this->codeAt(1)));
    }

    #[Test]
    public function testAnOlderCodeIsRefusedAfterANewerOneWasUsed(): void
    {
        $this->assertTrue($this->service->verifyCode(7, $this->codeAt(1)));
        $this->assertFalse($this->service->verifyCode(7, $this->codeAt(0)));
    }

    #[Test]
    public function testOnlyTheStepIsStoredNotTheCode(): void
    {
        $code = $this->codeAt(0);
        $this->service->verifyCode(7, $code);

        $stored = (string) $this->repository->findByUserId(7)->getVerificationData();
        $this->assertStringContainsString('totp_step', $stored);
        $this->assertStringNotContainsString($code, $stored);
    }

    #[Test]
    public function testClaimLosesWhenTheStoredValueChangedInBetween(): void
    {
        $mfa = $this->repository->findByUserId(7);
        $read = $mfa->getVerificationData();

        // A parallel request claims first
        $this->assertTrue($this->repository->claimTotpStep($mfa->getId(), $this->secret, $read, '{"totp_step":5}'));
        $this->assertFalse($this->repository->claimTotpStep($mfa->getId(), $this->secret, $read, '{"totp_step":5}'));
        $this->assertFalse($this->repository->claimTotpStep($mfa->getId(), $this->secret, null, '{"totp_step":6}'));
        $this->assertTrue($this->repository->claimTotpStep($mfa->getId(), $this->secret, '{"totp_step":5}', '{"totp_step":6}'));
    }

    #[Test]
    public function testClaimIsRefusedForAnotherSecret(): void
    {
        $mfa = $this->repository->findByUserId(7);

        $this->assertFalse($this->repository->claimTotpStep($mfa->getId(), 'OTHERSECRET', null, '{"totp_step":5}'));
    }

    #[Test]
    public function testRecoveryCodeStillWorksAfterARefusedReplay(): void
    {
        $recovery = $this->service->regenerateRecoveryCodes(7)[0];
        $code = $this->codeAt(0);

        $this->assertTrue($this->service->verifyCode(7, $code));
        $this->assertFalse($this->service->verifyCode(7, $code));
        $this->assertTrue($this->service->verifyCode(7, $recovery));
    }

    #[Test]
    public function testAStaleSaveDoesNotRollTheStepBack(): void
    {
        $stale = $this->repository->findByUserId(7);
        $code = $this->codeAt(0);
        $this->service->verifyCode(7, $code);

        $stale->updateLastUsed();
        $this->repository->save($stale);

        $this->assertFalse($this->service->verifyCode(7, $code));
    }

    #[Test]
    public function testAStoredStepFarInTheFutureIsIgnored(): void
    {
        $mfa = $this->repository->findByUserId(7);
        $this->assertTrue($this->repository->claimTotpStep($mfa->getId(), $this->secret, null, json_encode(['totp_step' => $this->step + 100000])));

        $this->assertTrue($this->service->verifyCode(7, $this->codeAt(0)));
        $this->assertSame($this->step, $this->repository->findByUserId(7)->getVerificationDataAsArray()['totp_step']);
    }

    #[Test]
    public function testANewSecretResetsTheStep(): void
    {
        $this->service->verifyCode(7, $this->codeAt(0));

        $mfa = $this->repository->findByUserId(7);
        $this->secret = $this->google2fa->generateSecretKey();
        $mfa->setSecret($this->secret);
        $this->repository->save($mfa);

        $this->assertNull($this->repository->findByUserId(7)->getVerificationData());
        $this->assertTrue($this->service->verifyCode(7, $this->codeAt(0)));
    }
}
