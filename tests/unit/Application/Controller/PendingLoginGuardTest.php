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

namespace Poweradmin\Tests\Unit\Application\Controller;

use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\ListGroupsController;
use Poweradmin\Application\Controller\UserAgreementController;
use Poweradmin\Domain\Service\UserContextService;
use ReflectionProperty;
use RuntimeException;

/**
 * A session still waiting for its second factor has no user id, so these pages
 * must send it to the login page instead of failing on a null id.
 */
class PendingLoginGuardTest extends TestCase
{
    public function testListGroupsRedirectsAnUnauthenticatedSession(): void
    {
        $controller = new class ($this->anonymousContext()) extends ListGroupsController {
            public function __construct(private UserContextService $context)
            {
            }

            protected function getUserContextService(): UserContextService
            {
                return $this->context;
            }

            public function redirect(string $url, array $args = []): void
            {
                throw new RuntimeException('redirect:' . $url);
            }
        };

        $this->expectExceptionMessage('redirect:/login');
        $controller->run();
    }

    public function testUserAgreementRedirectsAnUnauthenticatedSession(): void
    {
        $controller = new class () extends UserAgreementController {
            public function __construct()
            {
            }

            public function redirect(string $url, array $args = []): void
            {
                throw new RuntimeException('redirect:' . $url);
            }
        };
        (new ReflectionProperty(UserAgreementController::class, 'userContextService'))
            ->setValue($controller, $this->anonymousContext());

        $this->expectExceptionMessage('redirect:/login');
        $controller->run();
    }

    private function anonymousContext(): UserContextService
    {
        $context = $this->createMock(UserContextService::class);
        $context->method('isAuthenticated')->willReturn(false);
        $context->method('getLoggedInUserId')->willReturn(null);
        return $context;
    }
}
