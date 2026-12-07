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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\AddZoneTemplController;
use Poweradmin\Application\Controller\EditZoneTemplController;
use Poweradmin\Application\Controller\SaveZoneAsTemplateController;
use Poweradmin\Application\Http\Request;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\ZoneTemplate;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Service\MessageService;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/**
 * A blank or whitespace-only zone template name is refused before anything is saved.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class ZoneTemplateBlankNameTest extends TestCase
{
    private const REQUIRED = 'The templ_name field is required.';

    private array $savedPost = [];

    protected function setUp(): void
    {
        $this->savedPost = $_POST;
    }

    protected function tearDown(): void
    {
        $_POST = $this->savedPost;
    }

    /** @return array<string, array{string}> */
    public static function blankNames(): array
    {
        return ['empty' => [''], 'spaces' => ['   ']];
    }

    #[DataProvider('blankNames')]
    public function testAddingATemplateWithABlankNameIsRefused(string $name): void
    {
        $controller = new class ([]) extends AddZoneTemplController {
            use ControllerTestStubs;
        };
        $this->prepare($controller, AddZoneTemplController::class, $name);

        try {
            $this->invoke($controller, 'addZoneTemplate');
            $this->fail('A blank name must be refused');
        } catch (RuntimeException $e) {
            $this->assertSame(self::REQUIRED, $e->getMessage());
        }
        $this->assertSame(0, $this->templateCount($controller));
    }

    #[DataProvider('blankNames')]
    public function testEditingATemplateToABlankNameIsRefused(string $name): void
    {
        $controller = new class ([]) extends EditZoneTemplController {
            use ControllerTestStubs;
        };
        $this->prepare($controller, EditZoneTemplController::class, $name);
        $zoneTemplate = $this->createMock(ZoneTemplate::class);
        $zoneTemplate->expects($this->never())->method('editZoneTempl');
        $this->setPrivate($controller, EditZoneTemplController::class, 'zoneTemplate', $zoneTemplate);

        try {
            $controller->updateZoneTemplateDetails(3);
            $this->fail('A blank name must be refused');
        } catch (RuntimeException $e) {
            $this->assertSame(self::REQUIRED, $e->getMessage());
        }
    }

    #[DataProvider('blankNames')]
    public function testSavingATemplateAsABlankNameIsRefused(string $name): void
    {
        $controller = new class ([]) extends EditZoneTemplController {
            use ControllerTestStubs;
        };
        $this->prepare($controller, EditZoneTemplController::class, $name);
        $controller->permissions = ['zone_templ_add'];
        $zoneTemplate = $this->createMock(ZoneTemplate::class);
        $zoneTemplate->expects($this->never())->method('addZoneTemplSaveAs');
        $this->setPrivate($controller, EditZoneTemplController::class, 'zoneTemplate', $zoneTemplate);

        try {
            $this->invoke($controller, 'saveTemplateAs', 3);
            $this->fail('A blank name must be refused');
        } catch (RuntimeException $e) {
            $this->assertSame(self::REQUIRED, $e->getMessage());
        }
        $this->assertSame(0, $this->templateCount($controller));
    }

    #[DataProvider('blankNames')]
    public function testSavingAZoneAsATemplateWithABlankNameIsRefused(string $name): void
    {
        $controller = new class ([]) extends SaveZoneAsTemplateController {
            use ControllerTestStubs;
        };
        $this->prepare($controller, SaveZoneAsTemplateController::class, $name);
        $messages = new MessageService();
        $this->setPrivate($controller, BaseController::class, 'messageService', $messages);

        $this->invoke($controller, 'saveAsTemplate', 5, 'example.com');

        $shown = $messages->getMessages('save-zone-template');
        $this->assertSame("Template name can't be an empty string.", $shown[0]['content'] ?? null);
        $this->assertSame(0, $this->templateCount($controller));
    }

    private function prepare(object $controller, string $class, string $name): void
    {
        $_POST = ['templ_name' => $name, 'templ_descr' => ''];
        $config = $this->createMock(ConfigurationManager::class);
        $controller->setConfig($config);
        $db = $this->db($controller);
        $db->exec('CREATE TABLE zone_templ (id INTEGER PRIMARY KEY, name TEXT, descr TEXT, owner INTEGER, created_by INTEGER)');
        $this->setPrivate($controller, $class, 'request', new Request());
    }

    private function db(object $controller): PDO
    {
        $prop = new ReflectionProperty(BaseController::class, 'db');
        return $prop->getValue($controller);
    }

    private function templateCount(object $controller): int
    {
        return (int)$this->db($controller)->query('SELECT COUNT(*) FROM zone_templ')->fetchColumn();
    }

    private function setPrivate(object $controller, string $class, string $property, mixed $value): void
    {
        (new ReflectionProperty($class, $property))->setValue($controller, $value);
    }

    private function invoke(object $controller, string $method, mixed ...$args): mixed
    {
        $m = new ReflectionMethod($controller, $method);
        return $m->invoke($controller, ...$args);
    }
}
