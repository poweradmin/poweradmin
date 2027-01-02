<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2027 Poweradmin Development Team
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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\Auth\LoginAttemptService;
use Poweradmin\Application\Service\Auth\UserAuthenticationService;
use Poweradmin\Application\Service\User\PasswordChangeService;
use Poweradmin\Domain\Model\User;
use Poweradmin\Domain\Repository\UserCredentialWriterInterface;
use Poweradmin\Domain\Repository\UserLookupInterface;
use Poweradmin\Domain\Service\Auth\SessionKeys;
use Poweradmin\Domain\Service\Auth\UserContextService;
use Poweradmin\Infrastructure\Session\ArraySession;

/**
 * The password changed is the signed-in account's: a session that only passed the
 * password step of an MFA login, or whose login name names another account, changes nothing.
 */
#[CoversClass(PasswordChangeService::class)]
class PasswordChangeServiceTest extends TestCase
{
    private const USER_ID = 42;

    private UserLookupInterface&UserCredentialWriterInterface&MockObject $users;

    protected function setUp(): void
    {
        $users = $this->createMockForIntersectionOfInterfaces([UserLookupInterface::class, UserCredentialWriterInterface::class]);
        $this->assertInstanceOf(UserLookupInterface::class, $users);
        $this->assertInstanceOf(UserCredentialWriterInterface::class, $users);
        $this->users = $users;
        $this->users->method('findByUsername')->with('victim')->willReturn(new User(self::USER_ID, 'stored-hash', false));
    }

    public function testTheSignedInAccountChangesItsPassword(): void
    {
        $this->users->expects($this->once())->method('updatePassword')->with(self::USER_ID, 'new-hash')->willReturn(true);

        [$changed] = $this->service([SessionKeys::USERID => self::USER_ID, SessionKeys::USERLOGIN => 'victim'])->changePassword('old', 'new');

        $this->assertTrue($changed);
    }

    public function testASessionWaitingForItsSecondFactorChangesNothing(): void
    {
        $this->users->expects($this->never())->method('updatePassword');

        [$changed] = $this->service([SessionKeys::PENDING_USERID => self::USER_ID, SessionKeys::USERLOGIN => 'victim'])->changePassword('old', 'new');

        $this->assertFalse($changed);
    }

    public function testALoginNameOfAnotherAccountChangesNothing(): void
    {
        $this->users->expects($this->never())->method('updatePassword');

        [$changed] = $this->service([SessionKeys::USERID => 7, SessionKeys::USERLOGIN => 'victim'])->changePassword('old', 'new');

        $this->assertFalse($changed);
    }

    /** A borrowed session must not be able to guess the current password without limit */
    public function testAWrongCurrentPasswordStaysCountedOnTheReauthStage(): void
    {
        $attempts = $this->createMock(LoginAttemptService::class);
        $attempts->expects($this->once())->method('reserveAttempt')
            ->with('victim', '203.0.113.5', LoginAttemptService::STAGE_REAUTH, self::USER_ID)
            ->willReturn(true);
        $attempts->expects($this->once())->method('reportFailedProof')->with(LoginAttemptService::STAGE_REAUTH);
        // The reserved failure is the count; a clearing record would let guesses go free
        $attempts->expects($this->never())->method('recordAttempt');
        $this->users->expects($this->never())->method('updatePassword');

        [$changed] = $this->service([SessionKeys::USERID => self::USER_ID, SessionKeys::USERLOGIN => 'victim'], false, $attempts)->changePassword('guess', 'new');

        $this->assertFalse($changed);
    }

    public function testACorrectCurrentPasswordClearsTheReservedAttempt(): void
    {
        $attempts = $this->createMock(LoginAttemptService::class);
        $attempts->method('reserveAttempt')->willReturn(true);
        $attempts->expects($this->never())->method('reportFailedProof');
        $attempts->expects($this->once())->method('recordAttempt')
            ->with('victim', '203.0.113.5', true, LoginAttemptService::STAGE_REAUTH, self::USER_ID);
        $this->users->method('updatePassword')->willReturn(true);

        [$changed] = $this->service([SessionKeys::USERID => self::USER_ID, SessionKeys::USERLOGIN => 'victim'], true, $attempts)->changePassword('old', 'new');

        $this->assertTrue($changed);
    }

    public function testALockedOrBlacklistedReauthStageRefusesWithoutAddingAnAttempt(): void
    {
        $attempts = $this->createMock(LoginAttemptService::class);
        $attempts->method('isAccountLocked')->willReturn(true);
        $attempts->expects($this->never())->method('reserveAttempt');
        $attempts->expects($this->never())->method('recordAttempt');
        $this->users->expects($this->never())->method('updatePassword');

        [$changed, $message] = $this->service([SessionKeys::USERID => self::USER_ID, SessionKeys::USERLOGIN => 'victim'], true, $attempts)->changePassword('old', 'new');

        $this->assertFalse($changed);
        $this->assertSame('Too many failed attempts. Please try again later.', $message);
    }

    public function testAnExhaustedReauthStageRefusesWithoutCheckingThePassword(): void
    {
        $attempts = $this->createMock(LoginAttemptService::class);
        $attempts->method('reserveAttempt')->willReturn(false);
        $attempts->expects($this->never())->method('recordAttempt');
        $this->users->expects($this->never())->method('updatePassword');

        $auth = $this->createMock(UserAuthenticationService::class);
        $auth->expects($this->never())->method('verifyPassword');
        $service = new PasswordChangeService($this->users, $auth, new UserContextService(new ArraySession([SessionKeys::USERID => self::USER_ID, SessionKeys::USERLOGIN => 'victim'])), $attempts, '203.0.113.5');

        [$changed, $message] = $service->changePassword('old', 'new');

        $this->assertFalse($changed);
        $this->assertSame('Too many failed attempts. Please try again later.', $message);
    }

    public function testConfirmingTheCurrentPasswordReservesEveryAttemptAndWritesNothing(): void
    {
        $attempts = $this->createMock(LoginAttemptService::class);
        $attempts->expects($this->exactly(2))->method('reserveAttempt')->willReturn(true);
        $attempts->expects($this->once())->method('recordAttempt')
            ->with('victim', '203.0.113.5', true, LoginAttemptService::STAGE_REAUTH, self::USER_ID);
        $this->users->expects($this->never())->method('updatePassword');
        $session = [SessionKeys::USERID => self::USER_ID, SessionKeys::USERLOGIN => 'victim'];

        [$wrong] = $this->service($session, false, $attempts)->confirmCurrentPassword('guess');
        [$right] = $this->service($session, true, $attempts)->confirmCurrentPassword('old');

        $this->assertFalse($wrong);
        $this->assertTrue($right);
    }

    /** An API key has no session: the account comes from the id and is counted on the same stage */
    public function testConfirmingAnAccountByIdCountsOnTheReauthStageWithoutASession(): void
    {
        $this->users->method('getUserById')->with(self::USER_ID)->willReturn(['id' => self::USER_ID, 'username' => 'victim']);
        $attempts = $this->createMock(LoginAttemptService::class);
        $attempts->expects($this->exactly(2))->method('reserveAttempt')
            ->with('victim', '203.0.113.5', LoginAttemptService::STAGE_REAUTH, self::USER_ID)
            ->willReturn(true);
        $attempts->expects($this->once())->method('recordAttempt')
            ->with('victim', '203.0.113.5', true, LoginAttemptService::STAGE_REAUTH, self::USER_ID);

        [$wrong] = $this->service([], false, $attempts)->confirmPasswordOfUser(self::USER_ID, 'guess');
        [$right] = $this->service([], true, $attempts)->confirmPasswordOfUser(self::USER_ID, 'old');

        $this->assertFalse($wrong);
        $this->assertTrue($right);
    }

    public function testConfirmingAnUnknownAccountByIdFails(): void
    {
        $this->users->method('getUserById')->willReturn(null);

        [$confirmed] = $this->service([])->confirmPasswordOfUser(self::USER_ID, 'old');

        $this->assertFalse($confirmed);
    }

    /** @param array<string, mixed> $session */
    private function service(array $session, bool $passwordMatches = true, ?LoginAttemptService $attempts = null): PasswordChangeService
    {
        $auth = $this->createMock(UserAuthenticationService::class);
        $auth->method('verifyPassword')->willReturn($passwordMatches);
        $auth->method('hashPassword')->willReturn('new-hash');

        return new PasswordChangeService($this->users, $auth, new UserContextService(new ArraySession($session)), $attempts, '203.0.113.5');
    }
}
