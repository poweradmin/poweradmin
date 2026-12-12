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

namespace Poweradmin\Tests\Unit\Application\Controller;

use PDO;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\DeletePermTemplController;
use Poweradmin\Application\Controller\DeleteUserController;
use Poweradmin\Application\Controller\DeleteZoneTemplController;
use Poweradmin\Domain\Repository\UserRepository;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Repository\DbPermissionTemplateRepository;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/**
 * Going back to a delete confirmation after the zone template, permission template or
 * user is gone lands on the list with an error, not on a page that breaks.
 */
class DeleteConfirmationGoneTest extends TestCase
{
    public function testGoneZoneTemplateRedirectsToTheTemplateList(): void
    {
        $controller = new class (['id' => '7'], $this->database()) extends DeleteZoneTemplController {
            use GoneRedirectStubs;
        };

        $this->assertSame('/zones/templates', $this->redirectOf($controller, 'showDeleteZoneTempl'));
        $this->assertSame([['list_zone_templ', 'error', 'There is no zone template with this ID.']], $controller->messages);
    }

    public function testGonePermissionTemplateRedirectsToTheTemplateList(): void
    {
        $controller = new class (['id' => '7']) extends DeletePermTemplController {
            use GoneRedirectStubs;
        };
        $repository = new DbPermissionTemplateRepository($this->database(), $this->createMock(ConfigurationManager::class));
        $property = new ReflectionProperty(DeletePermTemplController::class, 'permissionTemplate');
        $property->setValue($controller, $repository);

        $this->assertSame('/permissions/templates', $this->redirectOf($controller, 'showForm'));
        $this->assertSame([['list_perm_templ', 'error', 'Template does not exist.']], $controller->messages);
    }

    public function testGoneUserRedirectsToTheUserList(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->method('getUserById')->willReturn(null);
        $controller = new class (['id' => '7']) extends DeleteUserController {
            use GoneRedirectStubs;

            public ?UserRepository $users = null;

            protected function createUserRepository(): UserRepository
            {
                return $this->users;
            }
        };
        $controller->users = $users;

        try {
            $controller->showQuestion('7');
            $this->fail('Expected a redirect.');
        } catch (RuntimeException $e) {
            $this->assertSame('/users', $e->getMessage());
        }
        $this->assertSame([['users', 'error', 'User does not exist.']], $controller->messages);
    }

    private function redirectOf(object $controller, string $method): string
    {
        try {
            (new ReflectionMethod($controller, $method))->invoke($controller);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
        $this->fail('Expected a redirect.');
    }

    private function database(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('CREATE TABLE zone_templ (id INTEGER PRIMARY KEY, name TEXT)');
        $db->exec('CREATE TABLE perm_templ (id INTEGER PRIMARY KEY, name TEXT)');
        return $db;
    }
}
