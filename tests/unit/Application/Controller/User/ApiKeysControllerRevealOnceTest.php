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
use Poweradmin\Application\Controller\User\ApiKeysController;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Domain\Model\ApiKey;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\Auth\ApiKeyService;
use Poweradmin\Domain\Service\Auth\ApiKeyWriteResult;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Auth\SessionKeys;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;

/**
 * A new or regenerated secret is shown by a GET after a redirect and only once, so a reload
 * neither repeats the POST that made it nor shows the secret again.
 */
#[CoversClass(ApiKeysController::class)]
class ApiKeysControllerRevealOnceTest extends SeamControllerTestCase
{
    /** @var ApiKeyService&MockObject */
    private ApiKeyService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = $this->createMock(ApiKeyService::class);
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('hasPermission')->willReturnCallback(
            fn(int $userId, string $permission): bool => $permission === Permission::PERM_API_MANAGE_KEYS
        );
        $zones = $this->createMock(ZoneRepositoryInterface::class);
        $zones->method('listZones')->willReturn([]);

        $this->factory->method('apiKeyService')->willReturn($this->service);
        $this->factory->method('permissionService')->willReturn($permissions);
        $this->factory->method('zoneRepository')->willReturn($zones);
        $this->factory->method('auditService')->willReturn($this->createMock(AuditService::class));
    }

    private function stored(): ApiKey
    {
        return new ApiKey('ci key', '', self::USER_ID, null, null, false, null, 7);
    }

    private function open(string $route): ?RequestHalted
    {
        $config = $this->configure(['api' => ['enabled' => true]]);

        try {
            (new ApiKeysController(['page' => $route, 'id' => '7'] + $this->requestData(), $this->environment($config)))->run();
        } catch (RequestHalted $halt) {
            return $halt;
        }

        return null;
    }

    public function testCreatingAKeyRedirectsInsteadOfRenderingTheSecret(): void
    {
        $this->service->method('createApiKey')->willReturn(ApiKeyWriteResult::ok(new ApiKey('ci key', 'pwa_plain', self::USER_ID, null, null, false, null, 7)));
        $this->post(['name' => 'ci key']);

        $halt = $this->open('api_keys_add');

        $this->assertSame('/settings/api-keys/7/created', $halt?->target);
        $this->assertNull($this->renderedTemplate());
        $parked = $this->session->get(SessionKeys::API_KEY_REVEAL);
        $this->assertSame('pwa_plain', $parked[7]['secret']);
        $this->assertSame('created', $parked[7]['kind']);
    }

    public function testTheRedirectTargetShowsTheSecretOnceAndClearsIt(): void
    {
        $this->session->set(SessionKeys::API_KEY_REVEAL, [7 => ['secret' => 'pwa_plain', 'kind' => 'created', 'at' => time()]]);
        $this->service->method('getApiKey')->with(7)->willReturn($this->stored());

        $this->assertNull($this->open('api_keys_created'));

        $this->assertSame('api_key_created.html', $this->renderedTemplate());
        $this->assertSame('pwa_plain', $this->renderedParams()['api_key']->getSecretKey());
        $this->assertSame('ci key', $this->renderedParams()['api_key']->getName());
        $this->assertNull($this->session->get(SessionKeys::API_KEY_REVEAL));
    }

    public function testAReloadOpensTheListWithoutTheSecret(): void
    {
        $this->service->method('getApiKey')->willReturn($this->stored());

        $halt = $this->open('api_keys_created');

        $this->assertSame('/settings/api-keys', $halt?->target);
        $this->assertNull($this->renderedTemplate());
    }

    public function testAParkedSecretOfAnotherKeyIsNotShownAndStaysForItsOwnPage(): void
    {
        $other = [8 => ['secret' => 'pwa_other', 'kind' => 'created', 'at' => time()]];
        $this->session->set(SessionKeys::API_KEY_REVEAL, $other);
        $this->service->method('getApiKey')->willReturn($this->stored());

        $halt = $this->open('api_keys_created');

        $this->assertSame('/settings/api-keys', $halt?->target);
        $this->assertSame($other, $this->session->get(SessionKeys::API_KEY_REVEAL));
    }

    public function testASecretParkedByACreateIsNotShownOnTheRegeneratedPage(): void
    {
        $this->session->set(SessionKeys::API_KEY_REVEAL, [7 => ['secret' => 'pwa_plain', 'kind' => 'created', 'at' => time()]]);
        $this->service->method('getApiKey')->willReturn($this->stored());

        $halt = $this->open('api_keys_regenerated');

        $this->assertSame('/settings/api-keys', $halt?->target);
        $this->assertNull($this->renderedTemplate());
    }

    public function testAnExpiredParkedSecretIsNotShown(): void
    {
        $this->session->set(SessionKeys::API_KEY_REVEAL, [7 => ['secret' => 'pwa_plain', 'kind' => 'created', 'at' => time() - 3600]]);
        $this->service->method('getApiKey')->willReturn($this->stored());

        $halt = $this->open('api_keys_created');

        $this->assertSame('/settings/api-keys', $halt?->target);
        $this->assertNull($this->session->get(SessionKeys::API_KEY_REVEAL));
    }

    public function testRegeneratingRedirectsAndTheTargetRendersTheRegeneratedPage(): void
    {
        $this->service->method('getApiKey')->willReturn($this->stored());
        $this->service->method('regenerateSecretKey')->willReturn(ApiKeyWriteResult::ok(new ApiKey('ci key', 'pwa_new', self::USER_ID, null, null, false, null, 7)));
        $this->post([]);

        $halt = $this->open('api_keys_regenerate');

        $this->assertSame('/settings/api-keys/7/regenerated', $halt?->target);
        $this->assertNull($this->renderedTemplate());

        $this->assertNull($this->open('api_keys_regenerated'));
        $this->assertSame('api_key_regenerated.html', $this->renderedTemplate());
        $this->assertSame('pwa_new', $this->renderedParams()['api_key']->getSecretKey());
    }
}
