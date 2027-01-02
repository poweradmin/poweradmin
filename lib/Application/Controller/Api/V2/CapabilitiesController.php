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

namespace Poweradmin\Application\Controller\Api\V2;

use OpenApi\Attributes as OA;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Version;
use Symfony\Component\HttpFoundation\JsonResponse;

class CapabilitiesController extends PublicApiController
{
    protected function acceptsZoneRestrictedKey(): bool
    {
        return false;
    }

    public function run(): void
    {
        $response = match ($this->request->getMethod()) {
            'GET' => $this->getCapabilities(),
            default => $this->methodNotAllowed(['GET']),
        };

        $this->sendAndHalt($response);
    }

    #[OA\Get(
        path: '/v2/capabilities',
        operationId: 'v2GetCapabilities',
        summary: 'Discover the Poweradmin version and API features',
        description: 'Returns the Poweradmin version and names of API features introduced after discovery was added. '
            . 'An empty list is normal for the initial release. Clients should ignore unknown names. '
            . 'The list is independent of the current credential and backend configuration.',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['server']
    )]
    #[OA\Response(
        response: 200,
        description: 'API capabilities retrieved successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string'),
                new OA\Property(
                    property: 'data',
                    required: ['version', 'features'],
                    properties: [
                        new OA\Property(property: 'version', type: 'string', example: Version::VERSION),
                        new OA\Property(
                            property: 'features',
                            description: 'Names of additional API features supported by this version.',
                            type: 'array',
                            items: new OA\Items(type: 'string'),
                            example: []
                        ),
                    ],
                    type: 'object'
                ),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    #[OA\Response(response: 403, description: 'API disabled, key restricted to specific zones or view operation not permitted')]
    protected function getCapabilities(): JsonResponse
    {
        return $this->returnApiResponse(
            [
                'version' => Version::VERSION,
                'features' => [],
            ],
            true,
            'API capabilities retrieved successfully',
            headers: ['Cache-Control' => 'private, no-store']
        );
    }
}
