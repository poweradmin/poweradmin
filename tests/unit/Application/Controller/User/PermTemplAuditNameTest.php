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

namespace Poweradmin\Tests\Unit\Application\Controller\User;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use Poweradmin\Application\Controller\RequestHalted;
use Poweradmin\Application\Controller\User\AddPermTemplController;
use Poweradmin\Application\Controller\User\EditPermTemplController;
use Poweradmin\Application\Service\User\PermissionTemplateWriteService;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Domain\Repository\PermissionTemplateRepositoryInterface;
use Poweradmin\Domain\Repository\UserRepositoryInterface;
use Poweradmin\Domain\Service\User\LastSuperAdminGuard;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;
use ReflectionMethod;

/**
 * The template is saved from the raw request, so the audit line must carry the same
 * text; the HTML-escaped copy put entities such as &amp; into the stored log.
 */
#[CoversClass(AddPermTemplController::class)]
#[CoversClass(EditPermTemplController::class)]
class PermTemplAuditNameTest extends SeamControllerTestCase
{
    public function testAddLogsTheNameAsSaved(): void
    {
        $audit = $this->wire();
        $audit->expects($this->once())->method('logPermTemplateAdd')->with('a&b "q"');

        $controller = new AddPermTemplController(
            ['templ_name' => 'a&b "q"', 'template_type' => 'user', 'perm_id' => ['7']],
            true,
            $this->environment($this->configure(['security' => ['global_token_validation' => false]]))
        );

        $this->submit($controller);
    }

    public function testEditLogsTheNameAsSaved(): void
    {
        $audit = $this->wire();
        $audit->expects($this->once())->method('logPermTemplateEdit')
            ->with(5, 'a&b "q"', $this->anything(), $this->anything());

        $controller = new EditPermTemplController(
            [
                'id' => '5',
                'templ_name' => 'a&b "q"',
                'template_type' => 'user',
                'perm_id' => ['7'],
                'form_state' => EditPermTemplController::stateOf([], []),
            ],
            true,
            $this->environment($this->configure(['security' => ['global_token_validation' => false]]))
        );

        $this->submit($controller);
    }

    private function submit(object $controller): void
    {
        try {
            (new ReflectionMethod($controller, 'handleFormSubmission'))->invoke($controller);
        } catch (RequestHalted) {
            // The redirect after a successful save ends the request
        }
    }

    private function wire(): AuditService&MockObject
    {
        $repository = $this->createMock(PermissionTemplateRepositoryInterface::class);
        $repository->method('addPermissionTemplate')->willReturn(9);
        $repository->method('updatePermissionTemplateDetails')->willReturn(true);
        $userRepository = $this->createMock(UserRepositoryInterface::class);
        $userRepository->method('hasAdminPermission')->willReturn(true);
        $this->factory->method('permissionTemplateRepository')->willReturn($repository);
        $this->factory->method('permissionTemplateWriteService')
            ->willReturn(new PermissionTemplateWriteService($repository, $userRepository, new LastSuperAdminGuard($userRepository)));

        $audit = $this->createMock(AuditService::class);
        $this->factory->method('auditService')->willReturn($audit);

        return $audit;
    }
}
