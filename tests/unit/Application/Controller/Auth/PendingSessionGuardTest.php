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
declare(strict_types=1);

namespace Poweradmin\Tests\Unit\Application\Controller\Auth;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Poweradmin\Application\Controller\Auth\UserAgreementController;
use Poweradmin\Application\Controller\RequestHalted;
use Poweradmin\Application\Controller\User\ListGroupsController;
use Poweradmin\Domain\Service\Auth\SessionKeys;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;

/**
 * A session that passed the password but still owes its second factor has no user
 * id, so pages that need one send it to the login page instead of failing.
 */
#[CoversClass(ListGroupsController::class)]
#[CoversClass(UserAgreementController::class)]
class PendingSessionGuardTest extends SeamControllerTestCase
{
    /**
     * @return array<string, array{class-string}>
     */
    public static function controllers(): array
    {
        return [
            'groups list' => [ListGroupsController::class],
            'user agreement' => [UserAgreementController::class],
        ];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('controllers')]
    public function testASessionWithoutAUserIdIsSentToTheLoginPage(string $class): void
    {
        $this->session->remove(SessionKeys::USERID);
        $this->session->set(SessionKeys::PENDING_USERID, self::USER_ID);
        $config = $this->configure(['permissions' => ['show_group_access_templates' => true]]);

        try {
            (new $class([], true, $this->environment($config)))->run();
            $this->fail('A session without a user id must be redirected');
        } catch (RequestHalted $halt) {
            $this->assertSame(RequestHalted::KIND_REDIRECT, $halt->kind);
            $this->assertStringContainsString('/login', (string)$halt->target);
        }
    }

    public function testAnAgreementAcceptanceWithoutAUserIdIsSentToTheLoginPage(): void
    {
        $this->session->remove(SessionKeys::USERID);
        $this->session->set(SessionKeys::PENDING_USERID, self::USER_ID);
        $this->post(['accept_agreement' => '1']);
        $config = $this->configure(['user_agreement' => ['enabled' => true]]);

        try {
            (new UserAgreementController([], true, $this->environment($config)))->run();
            $this->fail('An acceptance without a user id must be redirected');
        } catch (RequestHalted $halt) {
            $this->assertSame(RequestHalted::KIND_REDIRECT, $halt->kind);
            $this->assertStringContainsString('/login', (string)$halt->target);
        }
    }
}
