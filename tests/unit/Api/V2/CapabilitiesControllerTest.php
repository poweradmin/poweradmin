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

namespace Poweradmin\Tests\Unit\Api\V2;

use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\Api\V2\CapabilitiesController;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Version;
use Symfony\Component\HttpFoundation\JsonResponse;

class CapabilitiesControllerTest extends TestCase
{
    private function response(ApiKeyScope $scope): JsonResponse
    {
        $controller = new class ($scope) extends CapabilitiesController {
            public function __construct(ApiKeyScope $scope)
            {
                $this->apiKeyScope = $scope;
            }

            public function capabilities(): JsonResponse
            {
                return $this->getCapabilities();
            }
        };

        return $controller->capabilities();
    }

    public function testDiscoveryReturnsVersionAndAnEmptyFeatureList(): void
    {
        $response = $this->response(ApiKeyScope::unrestricted());
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $content = json_decode((string)$response->getContent(), false, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($content->success);
        $this->assertSame(['version' => Version::VERSION, 'features' => []], (array)$content->data);
    }

    public function testDiscoveryIsIndependentOfKeyScope(): void
    {
        $full = $this->response(ApiKeyScope::unrestricted());
        $limited = $this->response(new ApiKeyScope(null, ['view'], true));
        $this->assertJsonStringEqualsJsonString((string)$full->getContent(), (string)$limited->getContent());
    }
}
