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
 * RESTful API v2 controller for zone metadata operations
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller\Api\V2;

use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Service\DnsBackendProviderFactory;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Model\MetadataDefinitions;
use Poweradmin\Domain\Model\Zone;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;
use Exception;

class ZoneMetadataController extends PublicApiController
{
    private ZoneRepositoryInterface $zoneRepository;
    private ApiPermissionService $apiPermissionService;
    private ?PowerdnsApiClient $apiClient = null;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $this->zoneRepository = $this->createZoneRepository();
        $this->apiPermissionService = new ApiPermissionService($this->db);
        if (DnsBackendProviderFactory::isApiBackend($this->config)) {
            $this->apiClient = DnsBackendProviderFactory::createApiClient($this->config, $this->logger);
        }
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
            default => $this->returnApiError('Method not allowed', 405),
        };

        $response->send();
        exit;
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
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Metadata retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    properties: [
                        new OA\Property(
                            property: 'metadata',
                            type: 'array',
                            items: new OA\Items(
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
    #[OA\Response(response: 404, description: 'Zone not found')]
    private function listMetadata(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        if (!$this->zoneRepository->zoneExists($zoneId)) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canViewZoneMetadata($this->authenticatedUserId, $zoneId)) {
            return $this->returnApiError('You do not have permission to view zone metadata', 403);
        }

        try {
            $rows = $this->loadMetadata($zoneId);
            $grouped = $this->groupMetadataByKind($rows);

            return $this->returnApiResponse(['metadata' => $grouped], true, 'Metadata retrieved successfully');
        } catch (Exception $e) {
            return $this->returnApiError($e->getMessage(), 500);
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
                schema: new OA\Schema(type: 'string', pattern: '^[A-Za-z0-9_-]+$')
            )
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Metadata retrieved successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Metadata retrieved successfully'),
                new OA\Property(
                    property: 'data',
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
    #[OA\Response(response: 404, description: 'Zone or metadata kind not found')]
    private function getMetadataKind(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];
        $kind = strtoupper($this->pathParameters['kind']);

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        if (!$this->zoneRepository->zoneExists($zoneId)) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canViewZoneMetadata($this->authenticatedUserId, $zoneId)) {
            return $this->returnApiError('You do not have permission to view zone metadata', 403);
        }

        try {
            $rows = $this->loadMetadata($zoneId);
            $values = [];
            foreach ($rows as $row) {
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
            return $this->returnApiError($e->getMessage(), 500);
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
                schema: new OA\Schema(type: 'string', pattern: '^[A-Za-z0-9_-]+$')
            )
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Metadata updated successfully',
        content: new OA\JsonContent(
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
    #[OA\Response(response: 404, description: 'Zone not found')]
    private function updateMetadataKind(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];
        $kind = strtoupper($this->pathParameters['kind']);

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        if (!$this->zoneRepository->zoneExists($zoneId)) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canEditZoneMeta($this->authenticatedUserId, $zoneId)) {
            return $this->returnApiError('You do not have permission to edit zone metadata', 403);
        }

        if (($rejection = $this->kindWriteRejection($kind)) !== null) {
            return $rejection;
        }

        if (
            MetadataDefinitions::isOperatorOnly($kind)
            && !$this->apiPermissionService->userHasPermission($this->authenticatedUserId, 'user_is_ueberuser')
        ) {
            return $this->returnApiError('Metadata kind ' . $kind . ' can only be set by an administrator', 403);
        }

        if (
            MetadataDefinitions::isDnssecState($kind)
            && !$this->apiPermissionService->canManageDnssec($this->authenticatedUserId, $zoneId)
        ) {
            return $this->returnApiError('You do not have permission to change DNSSEC metadata kind ' . $kind, 403);
        }

        try {
            $data = json_decode($this->request->getContent(), true);

            if (!isset($data['values']) || !is_array($data['values'])) {
                return $this->returnApiError('Missing required field: values (array)', 400);
            }

            if (array_filter($data['values'], static fn($value) => !is_scalar($value) && $value !== null) !== []) {
                return $this->returnApiError('Invalid field types in request body', 400);
            }

            $values = array_map('strval', $data['values']);

            if (empty($values)) {
                return $this->returnApiError('Values array must not be empty. Use DELETE to remove metadata.', 400);
            }

            if (!MetadataDefinitions::isMultiValue($kind) && count($values) > 1) {
                return $this->returnApiError('Metadata kind ' . $kind . ' accepts only a single value', 400);
            }

            if (($valueError = $this->invalidValueError($kind, $values, fn(): array => $this->loadMetadata($zoneId))) !== null) {
                return $valueError;
            }

            // Loaded last: in API backend mode this reads PowerDNS, so a bad request fails first
            $beforeMetadata = $this->loadMetadata($zoneId);

            if (($limitError = $this->limitError($kind, $values, $beforeMetadata)) !== null) {
                return $limitError;
            }

            $companion = MetadataDefinitions::requiredCompanionKind($kind, $values[0]);
            if ($companion !== null && !in_array($companion, array_column($beforeMetadata, 'kind'), true)) {
                return $this->returnApiError(
                    'Metadata kind ' . $kind . ' only takes effect together with ' . $companion,
                    422
                );
            }

            if (!$this->saveMetadataKind($zoneId, $kind, $values)) {
                return $this->returnApiError('Failed to update metadata', 500);
            }

            $afterMetadata = self::replaceMetadataKind($beforeMetadata, $kind, $values);
            $this->writeMetadataChangeLog($zoneId, $beforeMetadata, $afterMetadata);

            return $this->returnApiResponse(null, true, 'Metadata updated successfully');
        } catch (Exception $e) {
            return $this->returnApiError($e->getMessage(), 500);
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
                schema: new OA\Schema(type: 'string', pattern: '^[A-Za-z0-9_-]+$')
            )
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Metadata deleted successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Metadata deleted successfully'),
                new OA\Property(property: 'data', type: 'object', nullable: true)
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    #[OA\Response(response: 403, description: 'Forbidden or read-only metadata kind')]
    #[OA\Response(response: 404, description: 'Zone not found')]
    private function deleteMetadataKind(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];
        $kind = strtoupper($this->pathParameters['kind']);

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        if (!$this->zoneRepository->zoneExists($zoneId)) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canEditZoneMeta($this->authenticatedUserId, $zoneId)) {
            return $this->returnApiError('You do not have permission to edit zone metadata', 403);
        }

        if (($rejection = $this->kindWriteRejection($kind)) !== null) {
            return $rejection;
        }

        if (
            MetadataDefinitions::isOperatorOnly($kind)
            && !$this->apiPermissionService->userHasPermission($this->authenticatedUserId, 'user_is_ueberuser')
        ) {
            return $this->returnApiError('Metadata kind ' . $kind . ' can only be set by an administrator', 403);
        }

        if (
            MetadataDefinitions::isDnssecState($kind)
            && !$this->apiPermissionService->canManageDnssec($this->authenticatedUserId, $zoneId)
        ) {
            return $this->returnApiError('You do not have permission to change DNSSEC metadata kind ' . $kind, 403);
        }

        try {
            $beforeMetadata = $this->loadMetadata($zoneId);

            if (!$this->deleteMetadataKindStorage($zoneId, $kind)) {
                return $this->returnApiError('Failed to delete metadata', 500);
            }

            $afterMetadata = self::replaceMetadataKind($beforeMetadata, $kind, []);
            $this->writeMetadataChangeLog($zoneId, $beforeMetadata, $afterMetadata);

            return $this->returnApiResponse(null, true, 'Metadata deleted successfully');
        } catch (Exception $e) {
            return $this->returnApiError($e->getMessage(), 500);
        }
    }

    /**
     * Reject a write for kinds the active backend cannot store.
     */
    private function kindWriteRejection(string $kind): ?JsonResponse
    {
        // Deletes too: the single-kind delete matches by collation and could hit the real kind
        if (!MetadataDefinitions::isValidKind($kind)) {
            return $this->returnApiError('Invalid metadata kind', 400);
        }

        return match (MetadataDefinitions::writeRejection($kind, $this->apiClient !== null)) {
            MetadataDefinitions::REJECT_SERVER_MANAGED =>
                $this->returnApiError('Metadata kind ' . $kind . ' is maintained by PowerDNS', 403),
            MetadataDefinitions::REJECT_NO_API_ROUTE =>
                $this->returnApiError('Metadata kind ' . $kind . ' is read-only', 403),
            MetadataDefinitions::REJECT_CUSTOM_PREFIX => $this->returnApiError(
                'Custom metadata kind ' . $kind . ' must start with ' . MetadataDefinitions::CUSTOM_KIND_API_PREFIX,
                422
            ),
            default => null,
        };
    }

    /**
     * Reject values outside a kind's vocabulary.
     *
     * PowerDNS stores an unknown serial policy without complaint and then skips
     * every serial bump, so the check has to happen here.
     *
     * @param array<int, string> $values
     * @param callable|null $loadStored Loads the stored rows, only when every option of the kind is disabled
     */
    private function invalidValueError(string $kind, array $values, ?callable $loadStored = null): ?JsonResponse
    {
        $options = MetadataDefinitions::getAllowedValues($kind, $this->config);
        if ($options === null) {
            return null;
        }

        if (MetadataDefinitions::getOfferedOptions($kind, $this->config) === []) {
            // Every option is disabled by configuration: only a stored value may be written again
            $options = [];
            foreach ($loadStored === null ? [] : $loadStored() as $row) {
                if (strtoupper((string)$row['kind']) === strtoupper($kind)) {
                    $options[] = (string)$row['content'];
                }
            }
        }

        foreach ($values as $value) {
            if (!in_array($value, $options, true)) {
                return $this->returnApiError(
                    'Invalid value for ' . $kind . '. Allowed values: ' . implode(', ', $options),
                    422
                );
            }
        }

        return null;
    }

    /**
     * Refuse a write that passes the per-kind value cap, the per-zone kind cap or the value
     * length cap. A zone or kind already stored over a cap may be re-saved or shrunk, never grown.
     *
     * @param array<int, string> $values
     * @param array<int, array{kind: string, content: string}> $stored
     */
    private function limitError(string $kind, array $values, array $stored): ?JsonResponse
    {
        $storedValues = [];
        $storedKinds = [];
        foreach ($stored as $row) {
            $rowKind = strtoupper((string)$row['kind']);
            $storedKinds[$rowKind] = true;
            if ($rowKind === $kind) {
                $storedValues[] = (string)$row['content'];
            }
        }

        $cap = MetadataDefinitions::MAX_VALUES_PER_KIND;
        if (count($values) > max($cap, count($storedValues))) {
            return $this->returnApiError('Metadata kind ' . $kind . ' accepts at most ' . $cap . ' values', 400);
        }

        $kindCap = MetadataDefinitions::MAX_KINDS_PER_ZONE;
        if (!isset($storedKinds[$kind]) && count($storedKinds) + 1 > max($kindCap, count($storedKinds))) {
            return $this->returnApiError('A zone accepts at most ' . $kindCap . ' metadata kinds', 400);
        }

        // Each stored copy of a long value may be kept once; extra copies are new values
        $heldCopies = array_count_values($storedValues);
        foreach ($values as $value) {
            if (strlen($value) <= MetadataDefinitions::MAX_VALUE_BYTES) {
                continue;
            }
            if (($heldCopies[$value] ?? 0) <= 0) {
                return $this->returnApiError('A metadata value may be at most ' . MetadataDefinitions::MAX_VALUE_BYTES . ' bytes', 400);
            }
            $heldCopies[$value]--;
        }

        return null;
    }

    /**
     * Load all metadata rows for a zone.
     *
     * @return array<int, array{kind: string, content: string}>
     */
    private function loadMetadata(int $zoneId): array
    {
        if ($this->apiClient === null) {
            // Upper-cased as the per-kind delete matches UPPER(kind), so a row
            // stored in another case counts as its kind
            return array_map(
                fn(array $row): array => ['kind' => strtoupper((string)$row['kind']), 'content' => (string)$row['content']],
                $this->zoneRepository->getDomainMetadata($zoneId)
            );
        }

        $zone = $this->zoneRepository->getZone($zoneId);
        if ($zone === null) {
            return [];
        }

        return MetadataDefinitions::rowsFromApiPayload(
            $this->apiClient->getZoneMetadata(new Zone($zone['name'])),
            $this->apiClient->getZone($zone['name'], false)
        );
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

    /**
     * Save metadata values for a specific kind.
     *
     * @param array<string> $values
     * @return bool True on success
     */
    private function saveMetadataKind(int $zoneId, string $kind, array $values): bool
    {
        if ($this->apiClient !== null) {
            $zone = $this->zoneRepository->getZone($zoneId);
            if ($zone === null) {
                return false;
            }
            $property = MetadataDefinitions::ZONE_PROPERTY_KINDS[$kind] ?? null;
            if ($property !== null) {
                return $this->apiClient->updateZoneProperties($zone['name'], [
                    $property => MetadataDefinitions::toZonePropertyValue($kind, $values[0] ?? ''),
                ]);
            }

            $removed = $this->deleteKindStoredInAnotherCase(new Zone($zone['name']), $kind);
            return $this->apiClient->updateZoneMetadata(new Zone($zone['name']), $kind, $values) && $removed;
        }

        // Only this kind's rows: rewriting every row would drop a kind another request wrote meanwhile
        $newRows = [];
        foreach ($values as $value) {
            $newRows[] = ['kind' => $kind, 'content' => $value];
        }
        return $this->zoneRepository->replaceDomainMetadata($zoneId, $newRows, $kind);
    }

    /**
     * Delete all metadata values for a specific kind.
     *
     * @return bool True on success
     */
    private function deleteMetadataKindStorage(int $zoneId, string $kind): bool
    {
        if ($this->apiClient !== null) {
            $zone = $this->zoneRepository->getZone($zoneId);
            if ($zone === null) {
                return false;
            }

            $property = MetadataDefinitions::ZONE_PROPERTY_KINDS[$kind] ?? null;
            if ($property !== null) {
                return $this->apiClient->updateZoneProperties($zone['name'], [
                    $property => MetadataDefinitions::toZonePropertyValue($kind, ''),
                ]);
            }

            $removed = $this->deleteKindStoredInAnotherCase(new Zone($zone['name']), $kind);
            return $this->apiClient->deleteZoneMetadata(new Zone($zone['name']), $kind) && $removed;
        }

        return $this->zoneRepository->replaceDomainMetadata($zoneId, [], $kind);
    }

    /**
     * Delete rows of this kind PowerDNS stores in another case (X-note for X-NOTE),
     * before the write, as a case-insensitive backend would drop the new values too.
     */
    private function deleteKindStoredInAnotherCase(Zone $zone, string $kind): bool
    {
        $success = true;
        foreach ($this->apiClient?->getZoneMetadata($zone) ?? [] as $entry) {
            $stored = (string)($entry['kind'] ?? '');
            if ($stored !== $kind && strtoupper(trim($stored)) === $kind && MetadataDefinitions::writeRejection($stored, true) === null) {
                $success = $this->apiClient->deleteZoneMetadata($zone, $stored) && $success;
            }
        }

        return $success;
    }

    /**
     * Replace all rows of a given kind in a metadata array. Used to compute the
     * after-snapshot for the change log without re-fetching from the backend.
     *
     * @param array<int, array{kind: string, content: string}> $rows
     * @param array<int, string> $newValues
     * @return array<int, array{kind: string, content: string}>
     */
    private static function replaceMetadataKind(array $rows, string $kind, array $newValues): array
    {
        $kept = [];
        foreach ($rows as $row) {
            if (strtoupper($row['kind'] ?? '') !== $kind) {
                $kept[] = $row;
            }
        }
        foreach ($newValues as $value) {
            $kept[] = ['kind' => $kind, 'content' => (string) $value];
        }
        return $kept;
    }

    /**
     * @param array<int, array{kind: string, content: string}> $before
     * @param array<int, array{kind: string, content: string}> $after
     */
    private function writeMetadataChangeLog(int $zoneId, array $before, array $after): void
    {
        try {
            $zone = $this->zoneRepository->getZone($zoneId);
            $zoneName = is_array($zone) && isset($zone['name']) ? (string) $zone['name'] : null;
            (new RecordChangeLogger($this->db))->logZoneMetadataEdit(
                ['id' => $zoneId, 'name' => $zoneName, 'metadata' => $before],
                ['id' => $zoneId, 'name' => $zoneName, 'metadata' => $after]
            );

            // The web path writes both logs; without this the zone's activity feed
            // shows nothing for metadata changed through the API.
            $kinds = array_unique(array_column($after, 'kind'));
            (new LegacyLogger($this->db))->logInfo(sprintf(
                'client_ip:%s user:%s operation:edit_zone_metadata zone:%s kinds:%s',
                (new IpAddressRetriever($_SERVER))->getClientIp(),
                $this->getAuthenticatedUsername(),
                (string) $zoneName,
                implode(',', $kinds)
            ), $zoneId);
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to write zone metadata edit log: {error}', ['error' => $e->getMessage()]);
        }
    }
}
