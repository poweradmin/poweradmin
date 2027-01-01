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

/**
 * RESTful API v2 controller for rectifying a DNSSEC signed zone
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller\Api\V2;

use Exception;
use OpenApi\Attributes as OA;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Service\Backend\DnsBackendProviderFactory;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Model\Zone;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Port\DnssecProviderInterface;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Symfony\Component\HttpFoundation\JsonResponse;

class ZoneDnssecRectifyController extends PublicApiController
{
    protected DomainRepositoryInterface $domainRepository;
    protected ApiPermissionService $apiPermissionService;
    protected DnssecProviderInterface $dnssecProvider;
    protected ?PowerdnsApiClient $apiClient = null;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $this->domainRepository = $this->services()->domainRepository();
        $this->apiPermissionService = $this->services()->apiPermissionService();
        $this->dnssecProvider = $this->services()->dnssecProvider();
        $this->apiClient = DnsBackendProviderFactory::createApiClient($this->config, $this->session(), $this->logger);
    }

    public function run(): void
    {
        $response = match ($this->request->getMethod()) {
            'POST' => $this->rectify(),
            default => $this->methodNotAllowed(['POST']),
        };

        $this->sendAndHalt($response);
    }

    // Rectifying changes an existing zone, so it needs update rather than create rights.
    protected function requiredApiKeyOperations(): array
    {
        return [ApiKeyScope::OP_UPDATE];
    }

    #[OA\Post(
        path: '/v2/zones/{id}/dnssec/rectify',
        operationId: 'v2RectifyZone',
        description: 'Rectifies a DNSSEC signed zone (recalculates ordername and auth fields). Only works for signed zones that are not secondary or catalog consumer zones.',
        summary: 'Rectify a DNSSEC signed zone',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['zones'],
        parameters: [
            new OA\Parameter(name: 'id', description: 'Zone ID', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Zone rectified successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'data', type: 'object', nullable: true, enum: [null]),
                new OA\Property(property: 'message', type: 'string', example: 'Zone rectified successfully'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 400, description: 'DNSSEC is not enabled on the server')]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(response: 404, description: 'Zone not found, or not visible to the caller')]
    #[OA\Response(response: 409, description: 'Zone is not DNSSEC signed, is presigned or is a secondary zone')]
    #[OA\Response(response: 500, description: 'Failed to rectify zone')]
    #[OA\Response(response: 501, description: 'Rectifying requires the PowerDNS API')]
    #[OA\Response(response: 502, description: 'The request to PowerDNS failed')]
    protected function rectify(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        $zoneName = $this->domainRepository->getDomainNameById($zoneId);
        if ($zoneName === null) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canManageDnssec($this->authenticatedUserId, $zoneId)) {
            return $this->zoneAccessDenied($this->apiPermissionService, $this->authenticatedUserId, $zoneId, 'You do not have permission to manage DNSSEC for this zone');
        }

        if (!$this->getConfig()->get('dnssec', 'enabled', false)) {
            return $this->returnApiError('DNSSEC is not enabled on the server', 400);
        }

        if ($this->apiClient === null) {
            return $this->returnApiError('Rectifying requires the PowerDNS API to be configured', 501);
        }

        // Secondary and consumer zones take their records from elsewhere, so there is nothing of ours to rectify
        if (ZoneType::isReadOnly($this->domainRepository->getDomainType($zoneId))) {
            return $this->returnApiError('Secondary and consumer zones cannot be rectified', 409);
        }

        // The signed and presigned checks read a failed PowerDNS request as "no", so rule that out first
        if ($this->apiClient->fetchZoneKeys(new Zone($zoneName)) === null) {
            return $this->returnApiError('Failed to retrieve DNSSEC keys from PowerDNS', 502);
        }

        try {
            if ($this->dnssecProvider->isZonePresigned($zoneName)) {
                return $this->returnApiError('DNSSEC for this zone is presigned and managed at the primary server', 409);
            }

            if (!$this->dnssecProvider->isZoneSecured($zoneName, $this->config)) {
                return $this->returnApiError('Zone is not DNSSEC signed', 409);
            }

            if (!$this->dnssecProvider->rectifyZone($zoneName)) {
                return $this->returnApiError('Failed to rectify zone', 500);
            }

            return $this->returnApiResponse(null, true, 'Zone rectified successfully');
        } catch (Exception $e) {
            return $this->handleException($e, 'ZoneDnssecRectifyController::rectify', 'Failed to rectify zone');
        }
    }
}
