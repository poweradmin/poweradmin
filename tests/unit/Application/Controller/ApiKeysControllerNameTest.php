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

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\ApiKeysController;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\ApiKey;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\ApiKeyService;
use Poweradmin\Domain\Service\UserContextService;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Service\MessageService;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The key name is stored as typed; Twig escapes it on output. Pre-escaping it stored
 * entities, showed them in the edit field and grew them on every save.
 */
class ApiKeysControllerNameTest extends TestCase
{
    private const RAW_NAME = '<b>&"x"';

    private ?string $requestMethod = null;

    protected function setUp(): void
    {
        $this->requestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';
    }

    protected function tearDown(): void
    {
        if ($this->requestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->requestMethod;
        }
    }

    public function testAddPassesTheNameUnescapedAndTrimmed(): void
    {
        $service = $this->service();
        $service->expects($this->once())->method('createApiKey')
            ->with(self::RAW_NAME)
            ->willReturn(null);

        $controller = $this->controller($service);
        $controller->setRequestData(['name' => '  ' . self::RAW_NAME . ' ']);

        $this->invoke($controller, 'addApiKey');
    }

    public function testEditPassesTheNameUnescaped(): void
    {
        $stored = new ApiKey('stored', 'pwa_secret', 1, null, null, false, null, 7);

        $service = $this->service();
        $service->method('getApiKey')->with(7)->willReturn($stored);
        $service->expects($this->once())->method('updateApiKey')
            ->with(7, self::RAW_NAME)
            ->willReturn($stored);

        $controller = $this->controller($service);
        $controller->setRequestData(['id' => '7', 'name' => self::RAW_NAME]);

        $this->invoke($controller, 'editApiKey');
    }

    public function testAddRefusesANameThatIsNotValidUtf8(): void
    {
        $service = $this->service();
        $service->expects($this->never())->method('createApiKey');

        $controller = $this->controller($service);
        $controller->setRequestData(['name' => "a\xC3(b"]);

        $this->invoke($controller, 'addApiKey');

        $this->assertSame(['API key name is required.'], $controller->errors);
    }

    public function testEditRefusesANameThatIsNotValidUtf8(): void
    {
        $service = $this->service();
        $service->method('getApiKey')->with(7)->willReturn(new ApiKey('ok', 'pwa_secret', 1, null, null, false, null, 7));
        $service->expects($this->never())->method('updateApiKey');

        $controller = $this->controller($service);
        $controller->setRequestData(['id' => '7', 'name' => "a\xC3(b"]);

        $this->invoke($controller, 'editApiKey');

        $this->assertSame(['API key name is required.'], $controller->errors);
    }

    private function service(): ApiKeyService&MockObject
    {
        $service = $this->createMock(ApiKeyService::class);
        $service->method('zoneScopesReady')->willReturn(true);

        return $service;
    }

    private function controller(ApiKeyService&MockObject $service): TestableApiKeysController
    {
        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(
            fn(string $group, string $key, mixed $default = null): mixed => $key === 'global_token_validation' ? false : $default
        );
        $userContext = $this->createMock(UserContextService::class);
        $userContext->method('getLoggedInUserId')->willReturn(1);
        $zones = $this->createMock(ZoneRepositoryInterface::class);
        $zones->method('listZones')->willReturn([]);

        $controller = new TestableApiKeysController();
        $controller->setConfig($config);
        $controller->userContext = $userContext;
        (new ReflectionProperty(ApiKeysController::class, 'apiKeyService'))->setValue($controller, $service);
        (new ReflectionProperty(ApiKeysController::class, 'zoneRepository'))->setValue($controller, $zones);
        (new ReflectionProperty(ApiKeysController::class, 'auditLogger'))->setValue($controller, $this->createMock(LegacyLogger::class));
        (new ReflectionProperty(ApiKeysController::class, 'ipAddressRetriever'))->setValue($controller, new IpAddressRetriever([]));
        (new ReflectionProperty(BaseController::class, 'messageService'))->setValue($controller, $this->createMock(MessageService::class));

        return $controller;
    }

    private function invoke(TestableApiKeysController $controller, string $method): void
    {
        (new ReflectionMethod(ApiKeysController::class, $method))->invoke($controller);
    }
}
