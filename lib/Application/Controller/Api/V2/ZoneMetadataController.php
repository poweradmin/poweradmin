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

use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Model\MetadataDefinitions;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Service\Zone\ZoneMetadataOutcome;
use Poweradmin\Domain\Service\Zone\ZoneMetadataResult;
use Poweradmin\Domain\Service\Zone\ZoneMetadataService;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;
use Exception;

/**
 * /api/v2/zones/{id}/metadata: lists, reads, replaces and deletes PowerDNS metadata kinds on a zone.
 */
class ZoneMetadataController extends PublicApiController
{
    private DomainRepositoryInterface $domainRepository;
    private ApiPermissionService $apiPermissionService;
    private ZoneMetadataService $metadataService;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $this->domainRepository = $this->services()->domainRepository();
        $this->apiPermissionService = $this->services()->apiPermissionService();
        $this->metadataService = $this->services()->zoneMetadataService();
    }

    public function run(): void
    {
        $method = $this->request->getMethod();
        $hasKind = !empty($this->pathParameters['kind']);

        $response = match (true) {
            $method === 'GET' && !$hasKind => $this->listMetadata(),
            $method === 'GET' && $hasKind => $this->getMetadataKind(),
            $method === 'PUT' && $hasKind => $this->updateMetadataKind(),
            $method === 'DELETE' && $hasKind => $this->deleteMetadataKind(),
            default => $this->methodNotAllowed(['GET', 'PUT', 'DELETE']),
        };

        $this->sendAndHalt($response);
    }

    // Removing a metadata kind changes an existing zone, so it needs update rights as well as delete.
    protected function requiredApiKeyOperations(): array
    {
        return match (strtoupper($this->request->getMethod())) {
            'GET', 'HEAD' => [ApiKeyScope::OP_VIEW],
            'DELETE' => [ApiKeyScope::OP_UPDATE, ApiKeyScope::OP_DELETE],
            default => [ApiKeyScope::OP_UPDATE],
        };
    }

    #[OA\Get(
        path: '/v2/zones/{id}/metadata',
        operationId: 'v2ListZoneMetadata',
        description: 'Retrieves all metadata for a zone',
        summary: 'List zone metadata',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['zones'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Zone ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Metadata retrieved successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Metadata retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    required: ['metadata'],
                    properties: [
                        new OA\Property(
                            property: 'metadata',
                            type: 'array',
                            items: new OA\Items(
                                required: ['kind', 'values'],
                                properties: [
                                    new OA\Property(property: 'kind', type: 'string', example: 'ALLOW-AXFR-FROM'),
                                    new OA\Property(
                                        property: 'values',
                                        type: 'array',
                                        items: new OA\Items(type: 'string'),
                                        example: ['192.0.2.10', 'AUTO-NS']
                                    ),
                                ],
                                type: 'object'
                            )
                        )
                    ],
                    type: 'object'
                )
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(response: 404, description: 'Zone not found, or not visible to the caller')]
    private function listMetadata(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        $zoneName = $this->domainRepository->getDomainNameById($zoneId);
        if ($zoneName === null) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canViewZoneMetadata($this->authenticatedUserId, $zoneId)) {
            return $this->zoneAccessDenied($this->apiPermissionService, $this->authenticatedUserId, $zoneId, 'You do not have permission to view zone metadata');
        }

        try {
            $grouped = $this->groupMetadataByKind($this->metadataService->load($zoneId, $zoneName));

            return $this->returnApiResponse(['metadata' => $grouped], true, 'Metadata retrieved successfully');
        } catch (Exception $e) {
            return $this->handleException($e, 'ZoneMetadataController::listMetadata', 'Failed to retrieve metadata');
        }
    }

    #[OA\Get(
        path: '/v2/zones/{id}/metadata/{kind}',
        operationId: 'v2GetZoneMetadataKind',
        description: 'Retrieves metadata for a specific kind',
        summary: 'Get zone metadata by kind',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['zones'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Zone ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'kind',
                description: 'Metadata kind (e.g., ALLOW-AXFR-FROM)',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', maxLength: 32, pattern: '^[A-Za-z0-9_-]+$')
            )
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Metadata retrieved successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Metadata retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    required: ['kind', 'values'],
                    properties: [
                        new OA\Property(property: 'kind', type: 'string', example: 'ALLOW-AXFR-FROM'),
                        new OA\Property(
                            property: 'values',
                            type: 'array',
                            items: new OA\Items(type: 'string'),
                            example: ['192.0.2.10', 'AUTO-NS']
                        ),
                    ],
                    type: 'object'
                )
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(response: 404, description: 'Zone not found, not visible to the caller, or metadata kind not found')]
    private function getMetadataKind(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];
        $kind = strtoupper($this->pathParameters['kind']);

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        $zoneName = $this->domainRepository->getDomainNameById($zoneId);
        if ($zoneName === null) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canViewZoneMetadata($this->authenticatedUserId, $zoneId)) {
            return $this->zoneAccessDenied($this->apiPermissionService, $this->authenticatedUserId, $zoneId, 'You do not have permission to view zone metadata');
        }

        try {
            $values = [];
            foreach ($this->metadataService->load($zoneId, $zoneName) as $row) {
                if (strtoupper($row['kind']) === $kind) {
                    $values[] = $row['content'];
                }
            }

            if (empty($values)) {
                return $this->returnApiError('Metadata kind not found', 404);
            }

            return $this->returnApiResponse(
                ['kind' => $kind, 'values' => $values],
                true,
                'Metadata retrieved successfully'
            );
        } catch (Exception $e) {
            return $this->handleException($e, 'ZoneMetadataController::getMetadataKind', 'Failed to retrieve metadata');
        }
    }

    #[OA\Put(
        path: '/v2/zones/{id}/metadata/{kind}',
        operationId: 'v2UpdateZoneMetadataKind',
        description: 'Creates or replaces all values for a metadata kind',
        summary: 'Set zone metadata kind',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(
                        property: 'values',
                        type: 'array',
                        items: new OA\Items(type: 'string'),
                        example: ['192.0.2.10', 'AUTO-NS']
                    ),
                ]
            )
        ),
        tags: ['zones'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Zone ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'kind',
                description: 'Metadata kind (e.g., ALLOW-AXFR-FROM)',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', maxLength: 32, pattern: '^[A-Za-z0-9_-]+$')
            )
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Metadata updated successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Metadata updated successfully'),
                new OA\Property(property: 'data', type: 'object', nullable: true)
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid input')]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    #[OA\Response(response: 403, description: 'Forbidden or read-only metadata kind')]
    #[OA\Response(response: 404, description: 'Zone not found, or not visible to the caller')]
    #[OA\Response(response: 422, description: 'Value outside the kind vocabulary, missing companion kind, or custom kind without the X- prefix')]
    private function updateMetadataKind(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];
        $kind = strtoupper($this->pathParameters['kind']);

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        $zoneName = $this->domainRepository->getDomainNameById($zoneId);
        if ($zoneName === null) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canEditZoneMeta($this->authenticatedUserId, $zoneId)) {
            return $this->zoneAccessDenied($this->apiPermissionService, $this->authenticatedUserId, $zoneId, 'You do not have permission to edit zone metadata');
        }

        try {
            $data = $this->getValidatedJsonBody() ?? [];

            if (!isset($data['values']) || !is_array($data['values'])) {
                return $this->returnApiError('Missing required field: values (array)', 400);
            }

            if (array_filter($data['values'], static fn($value) => !is_scalar($value) && $value !== null) !== []) {
                return $this->returnApiError('Invalid field types in request body', 400);
            }

            $result = $this->metadataService->replaceKind($zoneId, $zoneName, $kind, array_map('strval', $data['values']), $this->authenticatedUserId);
            if (!$result->isOk()) {
                return $this->refusalResponse($result, 'Failed to update metadata');
            }

            return $this->returnApiResponse(null, true, 'Metadata updated successfully');
        } catch (Exception $e) {
            return $this->handleException($e, 'ZoneMetadataController::updateMetadataKind', 'Failed to update metadata');
        }
    }

    #[OA\Delete(
        path: '/v2/zones/{id}/metadata/{kind}',
        operationId: 'v2DeleteZoneMetadataKind',
        description: 'Deletes all values for a metadata kind',
        summary: 'Delete zone metadata kind',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['zones'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Zone ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'kind',
                description: 'Metadata kind (e.g., ALLOW-AXFR-FROM)',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', maxLength: 32, pattern: '^[A-Za-z0-9_-]+$')
            )
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Metadata deleted successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Metadata deleted successfully'),
                new OA\Property(property: 'data', type: 'object', nullable: true)
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid metadata kind')]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    #[OA\Response(response: 403, description: 'Forbidden or read-only metadata kind')]
    #[OA\Response(response: 404, description: 'Zone not found, or not visible to the caller')]
    #[OA\Response(response: 422, description: 'Another kind still depends on this one')]
    private function deleteMetadataKind(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];
        $kind = strtoupper($this->pathParameters['kind']);

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        $zoneName = $this->domainRepository->getDomainNameById($zoneId);
        if ($zoneName === null) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canEditZoneMeta($this->authenticatedUserId, $zoneId)) {
            return $this->zoneAccessDenied($this->apiPermissionService, $this->authenticatedUserId, $zoneId, 'You do not have permission to edit zone metadata');
        }

        try {
            $result = $this->metadataService->deleteKind($zoneId, $zoneName, $kind, $this->authenticatedUserId);
            if (!$result->isOk()) {
                return $this->refusalResponse($result, 'Failed to delete metadata');
            }

            return $this->returnApiResponse(null, true, 'Metadata deleted successfully');
        } catch (Exception $e) {
            return $this->handleException($e, 'ZoneMetadataController::deleteMetadataKind', 'Failed to delete metadata');
        }
    }

    /**
     * The API wording and status for a refused metadata write.
     */
    private function refusalResponse(ZoneMetadataResult $result, string $writeFailureText): JsonResponse
    {
        $kind = $result->kind;

        return match ($result->outcome) {
            ZoneMetadataOutcome::INVALID_KIND => $this->returnApiError('Invalid metadata kind', 400),
            ZoneMetadataOutcome::EMPTY_VALUES => $this->returnApiError('Values array must not be empty. Use DELETE to remove metadata.', 400),
            ZoneMetadataOutcome::SINGLE_VALUE_ONLY => $this->returnApiError('Metadata kind ' . $kind . ' accepts only a single value', 400),
            ZoneMetadataOutcome::TOO_MANY_VALUES => $this->returnApiError('Metadata kind ' . $kind . ' accepts at most ' . ZoneMetadataService::MAX_VALUES_PER_KIND . ' values', 400),
            ZoneMetadataOutcome::TOO_MANY_KINDS => $this->returnApiError('A zone accepts at most ' . ZoneMetadataService::MAX_KINDS_PER_ZONE . ' metadata kinds', 400),
            ZoneMetadataOutcome::VALUE_TOO_LONG => $this->returnApiError('A value of metadata kind ' . $kind . ' may be at most ' . ZoneMetadataService::MAX_VALUE_BYTES . ' bytes long', 400),
            ZoneMetadataOutcome::INVALID_VALUE => $this->returnApiError('Invalid value for ' . $kind . '. Allowed values: ' . implode(', ', $result->options ?? []), 422),
            ZoneMetadataOutcome::INVALID_TEXT => $this->returnApiError('The ' . $kind . ' field contains invalid characters.', 422),
            ZoneMetadataOutcome::COMPANION_REQUIRED => $this->returnApiError('Metadata kind ' . $kind . ' only takes effect together with ' . (string)$result->companion, 422),
            ZoneMetadataOutcome::OPERATOR_ONLY => $this->returnApiError('Metadata kind ' . $kind . ' can only be set by an administrator', 403),
            ZoneMetadataOutcome::DNSSEC_REQUIRED => $this->returnApiError('Metadata kind ' . $kind . ' needs the DNSSEC management permission on this zone', 403),
            ZoneMetadataOutcome::SERVER_MANAGED => $this->returnApiError('Metadata kind ' . $kind . ' is maintained by PowerDNS', 403),
            ZoneMetadataOutcome::NO_API_ROUTE => $this->returnApiError('Metadata kind ' . $kind . ' is read-only', 403),
            ZoneMetadataOutcome::CUSTOM_PREFIX => $this->returnApiError('Custom metadata kind ' . $kind . ' must start with ' . MetadataDefinitions::CUSTOM_KIND_API_PREFIX, 422),
            default => $this->returnApiError($writeFailureText, 500),
        };
    }

    /**
     * Group flat metadata rows into kind => values structure.
     *
     * @param array<int, array{kind: string, content: string}> $rows
     * @return array<int, array{kind: string, values: array<string>}>
     */
    private function groupMetadataByKind(array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            // Upper-cased as the per-kind endpoints match it
            $kind = strtoupper($row['kind']);
            if (!isset($grouped[$kind])) {
                $grouped[$kind] = [];
            }
            $grouped[$kind][] = $row['content'];
        }

        $result = [];
        foreach ($grouped as $kind => $values) {
            $result[] = ['kind' => $kind, 'values' => $values];
        }

        usort($result, fn($a, $b) => strcmp($a['kind'], $b['kind']));
        return $result;
    }
}
