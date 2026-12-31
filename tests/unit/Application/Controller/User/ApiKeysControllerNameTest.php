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

namespace Poweradmin\Tests\Unit\Application\Controller\User;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Poweradmin\Application\Controller\RequestHalted;
use Poweradmin\Application\Controller\User\ApiKeysController;
use Poweradmin\Domain\Model\ApiKey;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\Auth\ApiKeyService;
use Poweradmin\Domain\Service\Auth\ApiKeyWriteResult;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Validation\Refusal;
use Poweradmin\Tests\Unit\Application\Controller\SeamControllerTestCase;

/**
 * The key name is stored as typed; Twig escapes it on output. Pre-escaping it stored
 * entities, showed them in the edit field and grew them on every save.
 */
#[CoversClass(ApiKeysController::class)]
class ApiKeysControllerNameTest extends SeamControllerTestCase
{
    private const RAW_NAME = '<b>&"x"';

    public function testAddPassesTheNameUnescapedAndTrimmed(): void
    {
        $service = $this->service();
        $service->expects($this->once())->method('createApiKey')
            ->with(self::RAW_NAME)
            ->willReturn(ApiKeyWriteResult::refused(ApiKeyWriteResult::ERR_FORBIDDEN, 'Refused', Refusal::FORBIDDEN));

        $this->post(['name' => '  ' . self::RAW_NAME . ' ']);
        $config = $this->configure(['api' => ['enabled' => true]]);
        (new ApiKeysController(['page' => 'api_keys_add'] + $this->requestData(), $this->environment($config)))->run();
    }

    public function testEditPassesTheNameUnescaped(): void
    {
        $stored = new ApiKey(self::RAW_NAME, 'pwa_secret', self::USER_ID, null, null, false, null, 7);

        $service = $this->service();
        $service->method('getApiKey')->with(7)->willReturn($stored);
        $service->expects($this->once())->method('updateApiKey')
            ->with(7, self::RAW_NAME)
            ->willReturn(ApiKeyWriteResult::refused(ApiKeyWriteResult::ERR_FORBIDDEN, 'Refused', Refusal::FORBIDDEN));

        $this->post(['id' => '7', 'name' => self::RAW_NAME]);
        $config = $this->configure(['api' => ['enabled' => true]]);
        (new ApiKeysController(['page' => 'api_keys_edit'] + $this->requestData(), $this->environment($config)))->run();
    }

    public function testAddRefusesANameThatIsNotValidUtf8(): void
    {
        $service = $this->service();
        $service->expects($this->never())->method('createApiKey');

        $this->post(['name' => "a\xC3(b"]);
        $config = $this->configure(['api' => ['enabled' => true]]);
        try {
            (new ApiKeysController(['page' => 'api_keys_add'] + $this->requestData(), $this->environment($config)))->run();
        } catch (RequestHalted) {
            // showError halts the request
        }
    }

    public function testEditRefusesANameThatIsNotValidUtf8(): void
    {
        $service = $this->service();
        $service->method('getApiKey')->with(7)->willReturn(new ApiKey('ok', 'pwa_secret', self::USER_ID, null, null, false, null, 7));
        $service->expects($this->never())->method('updateApiKey');

        $this->post(['id' => '7', 'name' => "a\xC3(b"]);
        $config = $this->configure(['api' => ['enabled' => true]]);
        try {
            (new ApiKeysController(['page' => 'api_keys_edit'] + $this->requestData(), $this->environment($config)))->run();
        } catch (RequestHalted) {
            // showError halts the request
        }
    }

    /** @return array<string, array{string, string}> */
    public static function malformedRecordLists(): array
    {
        return [
            'names on add' => ['api_keys_add', 'record_names'],
            'types on add' => ['api_keys_add', 'record_types'],
            'names on edit' => ['api_keys_edit', 'record_names'],
            'types on edit' => ['api_keys_edit', 'record_types'],
        ];
    }

    #[DataProvider('malformedRecordLists')]
    public function testARecordListPostedAsAnArrayNeverSavesTheKey(string $page, string $field): void
    {
        $service = $this->service();
        $service->method('getApiKey')->with(7)->willReturn(new ApiKey('ok', 'pwa_secret', self::USER_ID, null, null, false, null, 7));
        $service->expects($this->never())->method('createApiKey');
        $service->expects($this->never())->method('updateApiKey');

        $this->post(['id' => '7', 'name' => 'ok', $field => ['www.example.org']]);
        $config = $this->configure(['api' => ['enabled' => true]]);
        $this->expectException(RequestHalted::class);
        (new ApiKeysController(['page' => $page] + $this->requestData(), $this->environment($config)))->run();
    }

    private function service(): ApiKeyService&MockObject
    {
        $service = $this->createMock(ApiKeyService::class);
        $service->method('zoneScopesReady')->willReturn(true);
        $this->factory->method('apiKeyService')->willReturn($service);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('hasPermission')->willReturnCallback(
            fn(int $userId, string $permission): bool => $permission === Permission::PERM_API_MANAGE_KEYS
        );
        $this->factory->method('permissionService')->willReturn($permissions);

        $zones = $this->createMock(ZoneRepositoryInterface::class);
        $zones->method('listZones')->willReturn([]);
        $this->factory->method('zoneRepository')->willReturn($zones);

        return $service;
    }
}
