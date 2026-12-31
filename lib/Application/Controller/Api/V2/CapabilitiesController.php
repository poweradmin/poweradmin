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

namespace Poweradmin\Application\Controller\Api\V2;

use OpenApi\Attributes as OA;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Service\Backend\PowerdnsStatusService;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Symfony\Component\HttpFoundation\JsonResponse;

class CapabilitiesController extends PublicApiController
{
    protected ApiPermissionService $apiPermissionService;
    protected PowerdnsStatusService $statusService;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);
        $this->apiPermissionService = $this->services()->apiPermissionService();
        $this->statusService = $this->services()->powerdnsStatusService();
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
        summary: 'Discover supported API features',
        description: 'Returns stable feature identifiers and availability where it can be determined without targeting a zone. '
            . 'Clients should treat missing or false features as unsupported and ignore unknown identifiers. '
            . 'Availability is not a guarantee of zone-specific authorization, backend health or successful writes.',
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
                    required: ['schema_version', 'features', 'availability'],
                    properties: [
                        new OA\Property(property: 'schema_version', type: 'integer', example: 1),
                        new OA\Property(
                            property: 'features',
                            description: 'Implemented API features, independent of the current credential.',
                            type: 'object',
                            additionalProperties: new OA\AdditionalProperties(type: 'boolean'),
                            example: ['rrsets' => true, 'records.bulk.dry_run' => true]
                        ),
                        new OA\Property(
                            property: 'availability',
                            description: 'Feature eligibility based on configuration and current key scope (and global permission where applicable). Omitted means not determined globally.',
                            type: 'object',
                            additionalProperties: new OA\AdditionalProperties(type: 'boolean'),
                            example: ['server.status' => false, 'dnssec.keys' => true, 'dnssec.keys.import' => false]
                        ),
                    ],
                    type: 'object'
                ),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    #[OA\Response(response: 403, description: 'API disabled or credential does not permit the view operation')]
    protected function getCapabilities(): JsonResponse
    {
        $scope = $this->getApiKeyScope();
        // This probes configuration only; never contact PowerDNS or return its URL or credentials.
        $apiConfigured = $this->statusService->isApiEnabled();

        return $this->returnApiResponse(
            [
                'schema_version' => 1,
                'features' => [
                    'zones.filter.name' => true,
                    'rrsets' => true,
                    'records.bulk' => true,
                    'records.bulk.dry_run' => true,
                    'dnssec.keys' => true,
                    'dnssec.keys.import' => true,
                    'server.status' => true,
                ],
                'availability' => [
                    'dnssec.keys' => $apiConfigured && $scope->isOperationTypeAllowed(ApiKeyScope::OP_VIEW),
                    'dnssec.keys.import' => $apiConfigured && $scope->isOperationTypeAllowed(ApiKeyScope::OP_UPDATE),
                    'server.status' => $apiConfigured
                        && !$scope->hasZoneRestriction()
                        && $scope->isOperationTypeAllowed(ApiKeyScope::OP_VIEW)
                        && $this->apiPermissionService->userHasPermission($this->authenticatedUserId, Permission::PERM_SERVER_STATUS_VIEW),
                ],
            ],
            true,
            'API capabilities retrieved successfully',
            headers: ['Cache-Control' => 'private, no-store']
        );
    }
}
