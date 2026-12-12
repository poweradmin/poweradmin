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

use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\ApiKeysController;
use Poweradmin\Domain\Model\ApiKey;
use Poweradmin\Domain\Service\ApiKeyService;
use Poweradmin\Domain\Service\SessionKeys;
use Poweradmin\Domain\Service\UserContextService;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/**
 * A new or regenerated secret is shown by a GET after a redirect and only once, so a reload
 * neither repeats the POST that made it nor shows the secret again.
 */
class ApiKeysControllerRevealOnceTest extends TestCase
{
    private array $savedSession = [];

    protected function setUp(): void
    {
        $this->savedSession = $_SESSION ?? [];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->savedSession;
    }

    private function stored(): ApiKey
    {
        return new ApiKey('ci key', '', 1, null, null, false, null, 7);
    }

    private function controller(?ApiKey $stored): object
    {
        $service = $this->createMock(ApiKeyService::class);
        $service->method('getApiKey')->willReturn($stored);

        $controller = new class (['id' => '7']) extends ApiKeysController {
            public array $rendered = [];

            public function __construct(array $request)
            {
                $this->requestData = $request;
            }

            protected function getUserContextService(): UserContextService
            {
                return new UserContextService();
            }

            public function redirect(string $url, array $args = []): void
            {
                throw new RuntimeException($url);
            }

            public function render(string $template, array $params): void
            {
                $this->rendered = [$template, $params];
            }
        };
        (new ReflectionProperty(ApiKeysController::class, 'apiKeyService'))->setValue($controller, $service);

        return $controller;
    }

    private function call(object $controller, string $method, mixed ...$args): ?string
    {
        try {
            (new ReflectionMethod($controller, $method))->invoke($controller, ...$args);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    public function testRevealingRedirectsAndParksTheSecret(): void
    {
        $controller = $this->controller(null);

        $target = $this->call($controller, 'revealOnce', new ApiKey('ci key', 'pwa_plain', 1, null, null, false, null, 7), 'created');

        $this->assertSame('/settings/api-keys/7/created', $target);
        $this->assertSame('pwa_plain', $_SESSION[SessionKeys::API_KEY_REVEAL][7]['secret']);
        $this->assertSame('created', $_SESSION[SessionKeys::API_KEY_REVEAL][7]['kind']);
    }

    public function testTheRedirectTargetShowsTheSecretOnceAndClearsIt(): void
    {
        $_SESSION[SessionKeys::API_KEY_REVEAL] = [7 => ['secret' => 'pwa_plain', 'kind' => 'created', 'at' => time()]];
        $controller = $this->controller($this->stored());

        $this->assertNull($this->call($controller, 'showRevealedKey', 'api_key_created.html', 'created'));

        $this->assertSame('api_key_created.html', $controller->rendered[0]);
        $this->assertSame('pwa_plain', $controller->rendered[1]['api_key']->getSecretKey());
        $this->assertSame('ci key', $controller->rendered[1]['api_key']->getName());
        $this->assertArrayNotHasKey(SessionKeys::API_KEY_REVEAL, $_SESSION);
    }

    public function testAReloadOpensTheListWithoutTheSecret(): void
    {
        $controller = $this->controller($this->stored());

        $this->assertSame('/settings/api-keys', $this->call($controller, 'showRevealedKey', 'api_key_created.html', 'created'));
        $this->assertSame([], $controller->rendered);
    }

    public function testAParkedSecretOfAnotherKeyIsNotShownAndStaysForItsOwnPage(): void
    {
        $other = [8 => ['secret' => 'pwa_other', 'kind' => 'created', 'at' => time()]];
        $_SESSION[SessionKeys::API_KEY_REVEAL] = $other;
        $controller = $this->controller($this->stored());

        $this->assertSame('/settings/api-keys', $this->call($controller, 'showRevealedKey', 'api_key_created.html', 'created'));
        $this->assertSame($other, $_SESSION[SessionKeys::API_KEY_REVEAL]);
    }

    public function testASecretParkedByACreateIsNotShownOnTheRegeneratedPage(): void
    {
        $_SESSION[SessionKeys::API_KEY_REVEAL] = [7 => ['secret' => 'pwa_plain', 'kind' => 'created', 'at' => time()]];
        $controller = $this->controller($this->stored());

        $this->assertSame('/settings/api-keys', $this->call($controller, 'showRevealedKey', 'api_key_regenerated.html', 'regenerated'));
        $this->assertSame([], $controller->rendered);
    }

    public function testAnExpiredParkedSecretIsNotShown(): void
    {
        $_SESSION[SessionKeys::API_KEY_REVEAL] = [7 => ['secret' => 'pwa_plain', 'kind' => 'created', 'at' => time() - 3600]];
        $controller = $this->controller($this->stored());

        $this->assertSame('/settings/api-keys', $this->call($controller, 'showRevealedKey', 'api_key_created.html', 'created'));
        $this->assertArrayNotHasKey(SessionKeys::API_KEY_REVEAL, $_SESSION);
    }

    public function testTheListDropsAnAbandonedSecret(): void
    {
        $_SESSION[SessionKeys::API_KEY_REVEAL] = [7 => ['secret' => 'pwa_plain', 'kind' => 'created', 'at' => time() - 3600]];
        $controller = $this->controller($this->stored());

        $this->call($controller, 'forgetExpiredReveals');

        $this->assertArrayNotHasKey(SessionKeys::API_KEY_REVEAL, $_SESSION);
    }
}
