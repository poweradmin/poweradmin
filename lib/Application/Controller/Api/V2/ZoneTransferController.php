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
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Model\ZoneType;
use Symfony\Component\HttpFoundation\JsonResponse;

#[OA\Schema(
    schema: 'ZoneTransferAccepted',
    required: ['success', 'data', 'message'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(
            property: 'data',
            required: ['zone_id'],
            properties: [new OA\Property(property: 'zone_id', type: 'integer')],
            type: 'object'
        ),
        new OA\Property(property: 'message', type: 'string'),
    ],
    type: 'object'
)]
class ZoneTransferController extends PublicApiController
{
    // Both POSTs act on an existing zone.
    protected function requiredApiKeyOperations(): array
    {
        return [ApiKeyScope::OP_UPDATE];
    }

    protected function mutatesZoneSettings(): bool
    {
        return true;
    }

    public function run(): void
    {
        $response = $this->request->isMethod('POST') ? $this->transfer() : $this->methodNotAllowed(['POST']);
        $this->sendAndHalt($response);
    }

    private function transfer(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];
        if (($error = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $error;
        }

        try {
            $permissions = $this->services()->apiPermissionService();
            $backend = $this->services()->dnsBackendProvider();
            if (!$permissions->canViewZone($this->authenticatedUserId, $zoneId) || $backend->getZoneNameById($zoneId) === null) {
                return $this->returnApiError('Zone not found', 404);
            }
            if (!$permissions->canEditZoneMeta($this->authenticatedUserId, $zoneId)) {
                return $this->returnApiError('You do not have permission to edit zone settings', 403);
            }

            return match ($this->pathParameters['action']) {
                'notify' => $this->notify($zoneId),
                'retrieve' => $this->retrieve($zoneId),
                default => $this->returnApiError('Unknown zone operation', 404),
            };
        } catch (\Exception $e) {
            return $this->handleException($e, 'ZoneTransferController::transfer', 'Failed to request zone transfer operation');
        }
    }

    #[OA\Post(
        path: '/v2/zones/{id}/notify',
        operationId: 'v2NotifyZone',
        summary: 'Ask PowerDNS to send NOTIFY to the secondaries of a primary or producer zone',
        description: 'Requires zone view and metadata edit permissions and the update operation. Acceptance does not guarantee completion.',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['zones'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 202, description: 'PowerDNS accepted the NOTIFY request', content: new OA\JsonContent(ref: '#/components/schemas/ZoneTransferAccepted')),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Insufficient permissions or API key scope'),
            new OA\Response(response: 404, description: 'Zone not found, or not visible to the caller'),
            new OA\Response(response: 409, description: 'Only primary and producer zones can send NOTIFY'),
            new OA\Response(response: 500, description: 'Internal error'),
            new OA\Response(response: 501, description: 'PowerDNS API not configured'),
            new OA\Response(response: 502, description: 'PowerDNS request failed'),
        ]
    )]
    private function notify(int $zoneId): JsonResponse
    {
        $backend = $this->services()->dnsBackendProvider();
        if (!$backend->supportsZoneNotify()) {
            return $this->returnApiError('This operation requires the PowerDNS API to be configured', 501);
        }
        if (!ZoneType::notifies($backend->getZoneTypeById($zoneId))) {
            return $this->returnApiError('Only primary and producer zones can send NOTIFY', 409);
        }
        if (!$this->services()->domainManager()->notifyZone($zoneId)) {
            return $this->returnApiError('PowerDNS failed to accept the notify request', 502);
        }

        return $this->returnApiResponse(['zone_id' => $zoneId], true, 'PowerDNS accepted the NOTIFY request', 202);
    }

    #[OA\Post(
        path: '/v2/zones/{id}/retrieve',
        operationId: 'v2RetrieveZone',
        summary: 'Ask PowerDNS to retrieve a secondary zone from its primary',
        description: 'Requires zone view and metadata edit permissions and the update operation. Acceptance does not guarantee completion.',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['zones'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 202, description: 'PowerDNS accepted the zone transfer request', content: new OA\JsonContent(ref: '#/components/schemas/ZoneTransferAccepted')),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Insufficient permissions or API key scope'),
            new OA\Response(response: 404, description: 'Zone not found, or not visible to the caller'),
            new OA\Response(response: 409, description: 'Only secondary zones with a configured primary can be retrieved'),
            new OA\Response(response: 500, description: 'Internal error'),
            new OA\Response(response: 501, description: 'PowerDNS API not configured'),
            new OA\Response(response: 502, description: 'PowerDNS request failed'),
        ]
    )]
    private function retrieve(int $zoneId): JsonResponse
    {
        $backend = $this->services()->dnsBackendProvider();
        if (!$backend->supportsZoneRetrieve()) {
            return $this->returnApiError('This operation requires the PowerDNS API to be configured', 501);
        }
        if ($backend->getZoneTypeById($zoneId) !== ZoneType::SLAVE || trim((string)$backend->getZoneMasterById($zoneId)) === '') {
            return $this->returnApiError('Only secondary zones with a configured primary can be retrieved', 409);
        }
        if (!$this->services()->domainManager()->retrieveZone($zoneId)) {
            return $this->returnApiError('PowerDNS failed to accept the retrieve request', 502);
        }

        return $this->returnApiResponse(['zone_id' => $zoneId], true, 'PowerDNS accepted the zone transfer request', 202);
    }
}
