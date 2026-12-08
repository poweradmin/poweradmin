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
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Poweradmin\Application\Controller\AddZoneTemplController;
use Poweradmin\Application\Controller\EditZoneTemplController;
use Poweradmin\Application\Controller\SaveZoneAsTemplateController;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Service\MessageService;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use TestHelpers\SqliteIntegrationTestCase;

/**
 * A blank or whitespace-only zone template name is refused before anything is saved.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class ZoneTemplateBlankNameTest extends SqliteIntegrationTestCase
{
    private const REQUIRED = 'The templ_name field is required.';

    private array $savedPost = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedPost = $_POST;
    }

    protected function tearDown(): void
    {
        $_POST = $this->savedPost;
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function blankNames(): array
    {
        return ['empty' => [''], 'spaces' => ['   '], 'tab and newline' => ["\t\n"]];
    }

    #[DataProvider('blankNames')]
    public function testAddingATemplateWithABlankNameIsRefused(string $name): void
    {
        $_POST = ['templ_name' => $name, 'templ_descr' => ''];
        $controller = new class ([], new PDO('sqlite::memory:'), $this->createMock(ConfigurationManager::class)) extends AddZoneTemplController {
            use ControllerTestStubs;
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(self::REQUIRED);
        (new ReflectionMethod(AddZoneTemplController::class, 'addZoneTemplate'))->invoke($controller);
    }

    #[DataProvider('blankNames')]
    public function testEditingATemplateToABlankNameIsRefused(string $name): void
    {
        $_POST = ['templ_name' => $name, 'templ_descr' => ''];
        $controller = new class ([], new PDO('sqlite::memory:'), $this->createMock(ConfigurationManager::class)) extends EditZoneTemplController {
            use ControllerTestStubs;
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(self::REQUIRED);
        $controller->updateZoneTemplateDetails(3);
    }

    /**
     * UserManager::verifyPermission() caches the permission set in a static, so these
     * run in their own process with the seeded super user.
     */
    #[RunInSeparateProcess]
    #[DataProvider('blankNames')]
    public function testSavingATemplateAsACopyWithABlankNameIsRefused(string $name): void
    {
        $this->db->exec("CREATE TABLE zone_templ (id INTEGER PRIMARY KEY, name TEXT NOT NULL, descr TEXT NOT NULL, owner INTEGER NOT NULL, created_by INTEGER, is_default INTEGER NOT NULL DEFAULT 0)");
        $_POST = ['templ_name' => $name, 'templ_descr' => ''];
        $controller = new class ([], $this->db, $this->primeConfig()) extends EditZoneTemplController {
            use ControllerTestStubs;
        };

        try {
            (new ReflectionMethod(EditZoneTemplController::class, 'saveTemplateAs'))->invoke($controller, 3);
            $this->fail('Expected the blank name to be refused.');
        } catch (RuntimeException $refusal) {
            $this->assertSame(self::REQUIRED, $refusal->getMessage());
        }

        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM zone_templ')->fetchColumn());
    }

    #[RunInSeparateProcess]
    #[DataProvider('blankNames')]
    public function testSavingAZoneAsATemplateWithABlankNameIsRefused(string $name): void
    {
        $this->db->exec("CREATE TABLE zone_templ (id INTEGER PRIMARY KEY, name TEXT NOT NULL, descr TEXT NOT NULL, owner INTEGER NOT NULL, created_by INTEGER, is_default INTEGER NOT NULL DEFAULT 0)");
        $_POST = ['templ_name' => $name, 'templ_descr' => ''];
        $controller = new class ([], $this->db, $this->primeConfig()) extends SaveZoneAsTemplateController {
            use ControllerTestStubs;
        };

        (new ReflectionMethod(SaveZoneAsTemplateController::class, 'saveAsTemplate'))->invoke($controller, 7, 'example.com');

        $this->assertSame(
            [['type' => 'error', 'content' => "Template name can't be an empty string."]],
            (new MessageService())->getMessages('save-zone-template')
        );
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM zone_templ')->fetchColumn());
    }

    private function primeConfig(): ConfigurationManager
    {
        $config = ConfigurationManager::getInstance();
        $reflection = new ReflectionClass(ConfigurationManager::class);
        $reflection->getProperty('settings')->setValue($config, [
            'database' => ['type' => 'sqlite', 'pdns_db_name' => ''],
        ]);
        $reflection->getProperty('initialized')->setValue($config, true);

        return $config;
    }
}
