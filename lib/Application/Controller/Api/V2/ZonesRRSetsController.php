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

use Poweradmin\Application\Http\ListPaging;
use Poweradmin\Application\Http\ListSort;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Controller\Api\V2\Resource\RecordResource;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Port\BackendCapabilitiesInterface;
use Poweradmin\Domain\Port\RecordReadBackendInterface;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\RRSetReplaceService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Repository\ZoneReadRepositoryInterface;
use Poweradmin\Domain\Repository\RecordListingInterface;
use Poweradmin\Domain\Service\Dns\ReverseTtlResolver;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;
use Poweradmin\Application\Http\RefusalStatus;
use Poweradmin\Domain\Service\Validation\Refusal;

/**
 * /api/v2/zones/{id}/rrsets: lists, replaces and deletes records grouped by name and type.
 */
class ZonesRRSetsController extends PublicApiController
{
    /** Fields accepted by the `sort` parameter of GET /zones/{id}/rrsets */
    private const RRSET_SORT_FIELDS = ['name', 'type', 'ttl'];

    private ZoneReadRepositoryInterface $zoneRepository;
    private RecordListingInterface $recordRepository;
    private RecordManagerInterface $recordManager;
    private ApiPermissionService $apiPermissionService;
    private ReverseTtlResolver $reverseTtlResolver;
    private RRSetReplaceService $rrsetReplaceService;
    private BackendCapabilitiesInterface $backendProvider;
    private ?RecordReadBackendInterface $recordReader = null;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $this->backendProvider = $this->services()->dnsBackendProvider();
        $this->recordReader = $this->services()->dnsBackendProvider();
        $this->reverseTtlResolver = $this->services()->reverseTtlResolver();
        $this->zoneRepository = $this->services()->zoneRepository();
        $this->recordRepository = $this->services()->recordRepository();
        $this->apiPermissionService = $this->services()->apiPermissionService();

        $this->recordManager = $this->services()->recordManager();
        $this->rrsetReplaceService = $this->services()->rrsetReplaceService();
    }

    /**
     * Handle zone RRSet requests
     */
    public function run(): void
    {
        $method = $this->request->getMethod();

        $response = match ($method) {
            'GET' => isset($this->pathParameters['name'], $this->pathParameters['type'])
                ? $this->getRRSet()
                : $this->listRRSets(),
            'POST', 'PUT', 'PATCH' => $this->replaceRRSet(),
            'DELETE' => $this->deleteRRSet(),
            default => $this->methodNotAllowed(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']),
        };

        $this->sendAndHalt($response);
    }

    // POST/PUT/PATCH all replace an RRSet (an upsert that may create or update), so
    // writes require both; a replace that shrinks the set also needs delete (see replaceRRSet).
    protected function requiredApiKeyOperations(): array
    {
        return match (strtoupper($this->request->getMethod())) {
            'GET', 'HEAD' => [ApiKeyScope::OP_VIEW],
            'DELETE' => [ApiKeyScope::OP_DELETE],
            default => [ApiKeyScope::OP_CREATE, ApiKeyScope::OP_UPDATE],
        };
    }

    /**
     * A shrinking replacement requires delete permission. Use one snapshot for both checks.
     *
     * @param string[] $contents
     */
    private function checkReplacement(int $zoneId, string $fqdn, string $type, array $contents): ?JsonResponse
    {
        $canDelete = $this->getApiKeyScope()->isOperationTypeAllowed(ApiKeyScope::OP_DELETE);
        if ($canDelete && !$this->request->headers->has('If-Match')) {
            return null;
        }

        $existing = $this->readForWrite($zoneId, $fqdn, $type);
        if ($existing === null) {
            return $this->returnApiError('Failed to read the stored RRSet from the DNS backend', 500);
        }
        if (!$canDelete && count($existing) > count(array_unique($contents))) {
            return $this->returnApiError('Forbidden: this API key is not permitted to perform the delete operation', 403);
        }
        return $this->checkRRSetPrecondition($zoneId, $existing);
    }

    private function readForWrite(int $zoneId, string $fqdn, string $type): ?array
    {
        if ($this->recordReader !== null && $this->backendProvider->isApiBackend()) {
            return $this->recordReader->readRecordsByName($zoneId, $fqdn, $type);
        }
        return $this->recordRepository->getRRSetRecords($zoneId, $fqdn, $type);
    }

    /**
     * List all RRSets in a zone
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Get(
        path: '/v2/zones/{id}/rrsets',
        operationId: 'v2ListZoneRRSets',
        summary: 'List all RRSets (Resource Record Sets) in a zone',
        description: 'Returns DNS records grouped by name and type. Each RRSet contains all records with the same name and type.',
        tags: ['rrsets'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]]
    )]
    #[OA\Parameter(
        name: 'id',
        in: 'path',
        description: 'Zone ID',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Parameter(
        name: 'type',
        in: 'query',
        description: 'Filter by record type (e.g., A, AAAA, CNAME)',
        schema: new OA\Schema(type: 'string', example: 'A')
    )]
    #[OA\Parameter(
        name: 'name',
        in: 'query',
        description: 'Case-insensitive substring filter on the RRSet name',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'www')
    )]
    #[OA\Parameter(
        name: 'content',
        in: 'query',
        description: 'Case-insensitive substring filter: keeps RRSets with at least one record whose content matches',
        required: false,
        schema: new OA\Schema(type: 'string', example: '192.0.2.')
    )]
    #[OA\Parameter(
        name: 'q',
        in: 'query',
        description: 'Case-insensitive substring filter: keeps RRSets whose name or any record content matches',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'www')
    )]
    #[OA\Parameter(
        name: 'sort',
        in: 'query',
        description: 'Sort order: comma-separated fields, each optionally suffixed with :asc or :desc. Allowed fields: name, type, ttl. Default: type, then name (PowerDNS order in API backend mode)',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'name,type')
    )]
    #[OA\Parameter(
        name: 'page',
        in: 'query',
        description: 'Page number, starting at 1 (only used together with per_page)',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 1, minimum: 1)
    )]
    #[OA\Parameter(
        name: 'per_page',
        in: 'query',
        description: 'Items per page, capped at 10000. Omit or set to 0 to return all items without a pagination object',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 0, minimum: 0)
    )]
    #[OA\Response(response: 400, description: 'Invalid sort parameter')]
    #[OA\Response(
        response: 200,
        description: 'RRSets retrieved successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'RRSets retrieved successfully'),
                new OA\Property(
                    property: 'pagination',
                    description: 'Only present when per_page is given',
                    properties: [
                        new OA\Property(property: 'current_page', type: 'integer', example: 1),
                        new OA\Property(property: 'per_page', type: 'integer', example: 100),
                        new OA\Property(property: 'total', type: 'integer', example: 250),
                        new OA\Property(property: 'last_page', type: 'integer', example: 3),
                    ],
                    type: 'object'
                ),
                new OA\Property(
                    property: 'data',
                    type: 'object',
                    properties: [
                        new OA\Property(
                            property: 'rrsets',
                            type: 'array',
                            items: new OA\Items(
                                properties: [
                                    new OA\Property(property: 'name', type: 'string', example: 'www', description: 'Name relative to the zone'),
                                    new OA\Property(property: 'type', type: 'string', example: 'A', description: 'Record type'),
                                    new OA\Property(property: 'ttl', type: 'integer', example: 3600, description: 'Time to live in seconds'),
                                    new OA\Property(
                                        property: 'records',
                                        type: 'array',
                                        items: new OA\Items(
                                            properties: [
                                                new OA\Property(property: 'content', type: 'string', example: '192.168.1.1', description: 'Record content/value'),
                                                new OA\Property(property: 'priority', type: 'integer', example: 10, description: 'Priority (for MX, SRV records, etc.)'),
                                                new OA\Property(property: 'disabled', type: 'boolean', example: false, description: 'Disabled flag')
                                            ],
                                            type: 'object'
                                        ),
                                        description: 'Array of record data with same name and type'
                                    )
                                ],
                                type: 'object'
                            ),
                            description: 'Array of RRSets in the zone'
                        )
                    ]
                )
            ]
        )
    )]
    private function listRRSets(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();
            $zoneId = $this->pathParameters['id'];
            $recordType = $this->request->query->get('type');

            if (($scopeError = $this->enforceApiKeyZoneScope((int)$zoneId)) !== null) {
                return $scopeError;
            }

            // Verify zone exists
            $zone = $this->zoneRepository->getZoneById($zoneId);
            if (!$zone || !$this->getApiKeyScope()->isZoneNameAllowed((string)($zone['name'] ?? ''))) {
                return $this->returnApiError('Zone not found', 404);
            }

            // Check if user has permission to view this zone
            if (!$this->apiPermissionService->canViewZone($userId, $zoneId)) {
                return $this->returnApiError('Zone not found', 404);
            }

            $sort = ListSort::fromQuery($this->request->query->get('sort'), self::RRSET_SORT_FIELDS);
            if ($sort->error !== null) {
                return $this->returnApiError($sort->error, 400);
            }
            $filters = [
                'name' => static fn(array $r): array => [$r['name']],
                'content' => static fn(array $r): array => array_column($r['records'], 'content'),
                'q' => static fn(array $r): array => [$r['name'], ...array_column($r['records'], 'content')],
            ];

            // A plain page keeps the repository order, so the repository can cut it
            // without loading the whole zone (#1814)
            [$page, $perPage] = $this->pagingParameters();
            if (!$this->getApiKeyScope()->hasRecordRestriction() && $perPage > 0 && $sort->fields() === [] && !$this->anyQueryParameter(array_keys($filters))) {
                $total = $this->recordRepository->countRRSetsByDomainId((int)$zoneId, $recordType);
                $extra = ListPaging::extra($page, $perPage, $total);
                $rrsets = ListPaging::isPastEnd($page, $perPage, $total)
                    ? []
                    : $this->groupIntoRRSets($this->recordRepository->getRRSetPageRecords((int)$zoneId, $recordType, $perPage, ($page - 1) * $perPage));

                return $this->returnApiResponse(['rrsets' => $rrsets], true, 'RRSets retrieved successfully', 200, $extra);
            }

            // The repository keeps whole RRsets with a member that may match; the exact filter still runs below
            $needles = $this->queryNeedles(['name', 'content', 'q']);
            $rrsets = $this->groupIntoRRSets($needles === []
                ? $this->recordRepository->getRecordsByDomainId($zoneId, $recordType)
                : $this->recordRepository->getRRSetRecordsContaining((int)$zoneId, $recordType, $needles));

            $scope = $this->getApiKeyScope();
            if ($scope->hasRecordRestriction()) {
                $rrsets = array_values(array_filter($rrsets, static fn(array $set): bool => $scope->isRecordAllowed($set['name'], $set['type'], $zone['name'])));
            }

            // Records may come from the PowerDNS API, so filtering, sorting and
            // paging happen here and behave the same for every backend.
            [$rrsets, $extra] = $this->filterSortAndPage($rrsets, $sort, $filters);

            return $this->returnApiResponse(['rrsets' => $rrsets], true, 'RRSets retrieved successfully', 200, $extra);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZonesRRSetsController::listRRSets', 'Failed to retrieve RRSets');
        }
    }

    /**
     * Get a specific RRSet by name and type
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Get(
        path: '/v2/zones/{id}/rrsets/{name}/{type}',
        operationId: 'v2GetZoneRRSet',
        summary: 'Get a specific RRSet by name and type',
        description: 'Returns all records with the specified name and type as a single RRSet',
        tags: ['rrsets'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]]
    )]
    #[OA\Parameter(
        name: 'id',
        in: 'path',
        description: 'Zone ID',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Parameter(
        name: 'name',
        in: 'path',
        description: 'Record name (use @ for zone apex)',
        required: true,
        schema: new OA\Schema(type: 'string', example: 'www')
    )]
    #[OA\Parameter(
        name: 'type',
        in: 'path',
        description: 'Record type',
        required: true,
        schema: new OA\Schema(type: 'string', example: 'A')
    )]
    #[OA\Response(
        response: 200,
        description: 'RRSet retrieved successfully',
        headers: [new OA\Header(header: 'ETag', description: 'Version of the complete RRSet when available. Covers DNS data, not comments or row IDs.', schema: new OA\Schema(type: 'string'))],
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'RRSet retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    properties: [
                        new OA\Property(
                            property: 'rrset',
                            properties: [
                                new OA\Property(property: 'name', type: 'string', example: 'www', description: 'Record name without zone suffix'),
                                new OA\Property(property: 'type', type: 'string', example: 'A', description: 'Record type'),
                                new OA\Property(property: 'ttl', type: 'integer', example: 3600, description: 'Time to live in seconds'),
                                new OA\Property(
                                    property: 'records',
                                    type: 'array',
                                    items: new OA\Items(
                                        properties: [
                                            new OA\Property(property: 'content', type: 'string', example: '192.168.1.1', description: 'Record content/value'),
                                            new OA\Property(property: 'priority', type: 'integer', example: 10, description: 'Priority (for MX, SRV records, etc.)'),
                                            new OA\Property(property: 'disabled', type: 'boolean', example: false, description: 'Disabled flag')
                                        ],
                                        type: 'object'
                                    ),
                                    description: 'Array of record data with same name and type'
                                )
                            ],
                            type: 'object',
                            description: 'RRSet object containing all records with the same name and type'
                        )
                    ],
                    type: 'object'
                )
            ]
        )
    )]
    #[OA\Response(
        response: 404,
        description: 'Zone not visible to the caller, or RRSet not found'
    )]
    private function getRRSet(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();
            $zoneId = (int)$this->pathParameters['id'];
            $name = $this->pathParameters['name'];
            $type = strtoupper($this->pathParameters['type']);

            if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
                return $scopeError;
            }

            // Verify zone exists
            $zone = $this->zoneRepository->getZoneById($zoneId);
            if (!$zone || !$this->getApiKeyScope()->isZoneNameAllowed((string)($zone['name'] ?? ''))) {
                return $this->returnApiError('Zone not found', 404);
            }

            // Check if user has permission to view this zone
            if (!$this->apiPermissionService->canViewZone($userId, $zoneId)) {
                return $this->returnApiError('Zone not found', 404);
            }

            // Get zone name for FQDN construction
            $zoneName = $this->services()->domainRepository()->getDomainNameById($zoneId);

            // Convert name to FQDN
            $fqdn = $this->normalizeV2RecordName($name, $zoneName);
            if (!$this->getApiKeyScope()->isRecordAllowed($fqdn, $type, $zoneName)) {
                return $this->returnApiError('RRSet not found', 404);
            }

            // Get all records matching this name and type
            $records = $this->recordRepository->getRRSetRecords($zoneId, $fqdn, $type);

            if (empty($records)) {
                return $this->returnApiError('RRSet not found', 404);
            }

            // Format as RRSet
            $rrset = $this->formatRRSet($records, $zoneName);

            return $this->returnApiResponse(['rrset' => $rrset], true, 'RRSet retrieved successfully', 200, headers: $this->rrsetHeaders($zoneId, $records));
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZonesRRSetsController::getRRSet', 'Failed to retrieve RRSet');
        }
    }

    /**
     * Replace/Create an RRSet (PUT/POST/PATCH)
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Put(
        path: '/v2/zones/{id}/rrsets',
        operationId: 'v2ReplaceZoneRRSet',
        summary: 'Replace or create an RRSet',
        description: 'Replaces all records with the specified name and type. If the RRSet doesn\'t exist, it will be created. An API key needs create and update, plus delete when the new set has fewer records than the current one.',
        tags: ['rrsets'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]]
    )]
    #[OA\Post(
        path: '/v2/zones/{id}/rrsets',
        operationId: 'v2CreateZoneRRSet',
        summary: 'Replace or create an RRSet',
        description: 'Alias of PUT on this path.',
        tags: ['rrsets'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]]
    )]
    #[OA\Patch(
        path: '/v2/zones/{id}/rrsets',
        operationId: 'v2PatchZoneRRSet',
        summary: 'Replace or create an RRSet',
        description: 'Alias of PUT on this path.',
        tags: ['rrsets'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]]
    )]
    #[OA\Parameter(
        name: 'If-Match',
        in: 'header',
        description: 'Optional strong ETag of the current RRSet, a list of tags, or * for an existing set.',
        required: false,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(response: 412, description: 'The RRSet is absent or its DNS data has changed. Fetch it again before retrying.')]
    #[OA\Parameter(
        name: 'id',
        in: 'path',
        description: 'Zone ID',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\RequestBody(
        description: 'RRSet data',
        required: true,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'dry_run', type: 'boolean', default: false, description: 'Validate and preview the changes without writing. Requires read and write access. PowerDNS write-time checks do not run.'),
                new OA\Property(property: 'name', type: 'string', example: 'www', description: 'Record name (use @ for zone apex)'),
                new OA\Property(property: 'type', type: 'string', example: 'A', description: 'Record type'),
                new OA\Property(property: 'ttl', type: 'integer', example: 3600, description: 'Time to live in seconds'),
                new OA\Property(
                    property: 'records',
                    type: 'array',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'content', type: 'string', example: '192.168.1.1', description: 'Record content/value'),
                            new OA\Property(property: 'priority', type: 'integer', example: 10, description: 'Priority (for MX, SRV records, etc.). Default: 0'),
                            new OA\Property(property: 'disabled', type: 'boolean', example: false, description: 'Disabled flag (default: false)')
                        ],
                        type: 'object'
                    ),
                    description: 'Array of record data'
                )
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid request, or more records than api.bulk_max_operations')]
    #[OA\Response(response: 422, description: 'PowerDNS refused the write in API backend mode; the message carries its reason')]
    #[OA\Response(
        headers: [new OA\Header(header: 'ETag', description: 'Version of the complete RRSet when available. Covers DNS data, not comments or row IDs.', schema: new OA\Schema(type: 'string'))],
        response: 200,
        description: 'Replacement returns rrset. Preview returns dry_run and changes. Modified records appear as removed and added.',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'RRSet replaced successfully'),
                new OA\Property(
                    property: 'data',
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'dry_run', type: 'boolean', description: 'Only present for previews'),
                        new OA\Property(
                            property: 'changes',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'added', type: 'array', items: new OA\Items(type: 'object', properties: [
                                    new OA\Property(property: 'content', type: 'string'),
                                    new OA\Property(property: 'ttl', type: 'integer'),
                                    new OA\Property(property: 'priority', type: 'integer'),
                                    new OA\Property(property: 'disabled', type: 'boolean'),
                                ])),
                                new OA\Property(property: 'removed', type: 'array', items: new OA\Items(type: 'object', properties: [
                                    new OA\Property(property: 'content', type: 'string'),
                                    new OA\Property(property: 'ttl', type: 'integer'),
                                    new OA\Property(property: 'priority', type: 'integer'),
                                    new OA\Property(property: 'disabled', type: 'boolean'),
                                ])),
                                new OA\Property(property: 'unchanged', type: 'array', items: new OA\Items(type: 'object', properties: [
                                    new OA\Property(property: 'content', type: 'string'),
                                    new OA\Property(property: 'ttl', type: 'integer'),
                                    new OA\Property(property: 'priority', type: 'integer'),
                                    new OA\Property(property: 'disabled', type: 'boolean'),
                                ])),
                            ]
                        ),
                        new OA\Property(
                            property: 'rrset',
                            properties: [
                                new OA\Property(property: 'name', type: 'string', example: 'www'),
                                new OA\Property(property: 'type', type: 'string', example: 'A'),
                                new OA\Property(property: 'ttl', type: 'integer', example: 3600),
                                new OA\Property(
                                    property: 'records',
                                    type: 'array',
                                    items: new OA\Items(
                                        properties: [
                                            new OA\Property(property: 'content', type: 'string', example: '192.168.1.1'),
                                            new OA\Property(property: 'priority', type: 'integer', example: 0),
                                            new OA\Property(property: 'disabled', type: 'boolean', example: false)
                                        ],
                                        type: 'object'
                                    )
                                )
                            ],
                            type: 'object'
                        )
                    ]
                )
            ]
        )
    )]
    #[OA\Response(response: 403, description: 'Not permitted to edit this RRSet, or the API key lacks the delete operation for a replace that removes records')]
    private function replaceRRSet(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();
            $zoneId = (int)($this->pathParameters['id'] ?? 0);

            if ($zoneId <= 0) {
                return $this->returnApiError('Valid zone ID is required', 400);
            }

            if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
                return $scopeError;
            }

            // Verify zone exists
            $zone = $this->zoneRepository->getZoneById($zoneId);
            if (!$zone || !$this->getApiKeyScope()->isZoneNameAllowed((string)($zone['name'] ?? ''))) {
                return $this->returnApiError('Zone not found', 404);
            }

            // Check if user has permission to edit this zone
            if (!$this->apiPermissionService->canEditZoneContent($userId, $zoneId, $zone['type'] ?? null)) {
                return $this->zoneAccessDenied($this->apiPermissionService, $userId, $zoneId, $this->zoneEditDeniedMessage($zone['type'] ?? null));
            }

            if (($approval = $this->refuseWhenChangeRequestRequired($this->apiPermissionService, $userId, $zoneId)) !== null) {
                return $approval;
            }

            $input = $this->getValidatedJsonBody();
            if ($input === null) {
                return $this->returnApiError('Invalid JSON in request body', 400);
            }

            $dryRun = $this->inputBool($input, 'dry_run', false);
            if ($dryRun === null) {
                return $this->returnApiError("Field 'dry_run' must be a boolean", 400);
            }
            if ($dryRun && (!$this->getApiKeyScope()->isOperationTypeAllowed(ApiKeyScope::OP_VIEW) || !$this->apiPermissionService->canViewZone($userId, $zoneId))) {
                return $this->returnApiError('Forbidden: preview requires read access to the zone', 403);
            }

            // Validate required fields
            $requiredFields = ['name', 'type', 'records'];
            foreach ($requiredFields as $field) {
                if (!isset($input[$field])) {
                    return $this->returnApiError("Field '$field' is required", 400);
                }
            }

            if (!is_array($input['records']) || empty($input['records'])) {
                return $this->returnApiError("Field 'records' must be a non-empty array", 400);
            }

            // The whole RRset is replaced in one transaction, so an unbounded list ties up the database
            $maxOperations = (int)$this->getConfig()->get('api', 'bulk_max_operations', 1000);
            if ($maxOperations > 0 && count($input['records']) > $maxOperations) {
                return $this->returnApiError(sprintf('Too many operations: at most %d per request', $maxOperations), 400);
            }

            $nameRaw = $this->inputString($input, 'name', '');
            $typeRaw = $this->inputString($input, 'type', '');
            if ($nameRaw === null || $typeRaw === null) {
                return $this->returnApiError('Invalid field types in request body', 400);
            }
            $name = trim($nameRaw);
            $type = strtoupper(trim($typeRaw));

            // Get zone name
            $zoneName = $this->services()->domainRepository()->getDomainNameById($zoneId);
            if ($zoneName === null) {
                return $this->returnApiError('Zone not found', 404);
            }
            $isReverseZone = DnsHelper::isReverseZoneName($zoneName);

            $ttl = $this->inputInt($input, 'ttl', $this->reverseTtlResolver->resolveTtlForType($type, $isReverseZone));
            if ($ttl === null) {
                return $this->returnApiError('Invalid field types in request body', 400);
            }

            // Validate TTL
            // 0 is RFC-valid ("do not cache") and TTLValidator accepts it
            if ($ttl < 0) {
                return $this->returnApiError('TTL must not be negative', 400);
            }

            // Convert name to FQDN
            $fqdn = $this->normalizeV2RecordName($name, $zoneName);
            if (!$this->getApiKeyScope()->isRecordAllowed($fqdn, $type, $zoneName)) {
                return $this->recordScopeDenied();
            }

            // Block SOA/NS RRSet edits for users limited to zone_content_edit_own_as_client;
            // checked after FQDN conversion so the subzone NS exemption sees the full name
            if (!$this->apiPermissionService->canEditZoneRecord($userId, $zoneId, $type, $zone['type'] ?? null, $fqdn, $zoneName)) {
                return $this->returnApiError('You do not have permission to edit this record type', 403);
            }

            // Parsed up front: on the API backend there is no transaction, so a bad
            // 'disabled' or 'priority' must be refused before the old set is gone (audit H5).
            $records = [];
            foreach ($input['records'] as $recordData) {
                if (!is_array($recordData) || (isset($recordData['content']) && is_array($recordData['content']))) {
                    return $this->returnApiError('Invalid field types in request body', 400);
                }
                if (!isset($recordData['content'])) {
                    continue;
                }

                $disabled = $this->inputIntFromBool($recordData, 'disabled', 0);
                $priority = $this->inputInt($recordData, 'priority', 0);
                if ($disabled === null || $priority === null) {
                    return $this->returnApiError("Invalid 'disabled' or 'priority' value in record", 400);
                }
                if ($disabled !== 0 && $disabled !== 1) {
                    return $this->returnApiError('Disabled field must be 0 or 1', 400);
                }

                $records[] = [
                    'content' => $this->formatV2RecordContent($type, trim($recordData['content'])),
                    'priority' => $priority,
                    'disabled' => $disabled,
                ];
            }

            if (($failed = $this->checkReplacement($zoneId, $fqdn, $type, array_column($records, 'content'))) !== null) {
                return $failed;
            }

            $result = $this->rrsetReplaceService->replace($zoneId, $zoneName, $fqdn, $type, $ttl, $records, $dryRun);
            if (!$result['success']) {
                $message = isset($result['write'])
                    ? $this->recordWriteErrorMessage($result['write'], 'Failed to insert record: ' . $result['content'])
                    : $result['message'];
                return $this->returnApiError($message, RefusalStatus::of($result['refusal']));
            }
            if ($dryRun) {
                $changes = array_map(static fn(array $rows): array => array_map(static fn(array $row): array => RecordResource::rrsetMember([
                    'type' => $type,
                    'content' => $row['content'],
                    'prio' => $row['priority'],
                    'disabled' => $row['disabled'],
                ]) + ['ttl' => (int)$row['ttl']], $rows), $result['changes']);
                return $this->returnApiResponse(['dry_run' => true, 'changes' => $changes], true, $result['message'], 200);
            }
            $normalizedName = $result['name'];
            $validatedRecords = $result['records'];

            // Fetch and return the full RRSet (outside transaction block so readback
            // failures don't trigger rollback or mask the successful write)
            try {
                $rrsetRecords = $this->recordRepository->getRRSetRecords($zoneId, $fqdn, $type);
                $rrset = $this->formatRRSet($rrsetRecords, $zoneName);
                return $this->returnApiResponse(['rrset' => $rrset], true, 'RRSet replaced successfully', 200, headers: $this->rrsetHeaders($zoneId, $rrsetRecords));
            } catch (\Throwable $e) {
                // Readback failed but write succeeded - reconstruct from validated input
                // using the same transformations as formatRRSet()
                $fallbackRecords = array_map(fn(array $vr): array => RecordResource::rrsetMember([
                    'type' => $type,
                    'content' => $vr['content'],
                    'prio' => $vr['priority'],
                    'disabled' => $vr['disabled'],
                ]), $validatedRecords);

                return $this->returnApiResponse(
                    ['rrset' => [
                        'name' => DnsHelper::stripZoneSuffix($normalizedName, $zoneName),
                        'type' => $type,
                        'ttl' => $ttl,
                        'records' => $fallbackRecords,
                    ]],
                    true,
                    'RRSet replaced successfully',
                    200
                );
            }
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZonesRRSetsController::replaceRRSet', 'Failed to replace RRSet');
        }
    }

    /**
     * Delete an RRSet
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Delete(
        path: '/v2/zones/{id}/rrsets/{name}/{type}',
        operationId: 'v2DeleteZoneRRSet',
        summary: 'Delete an RRSet',
        description: 'Deletes all records with the specified name and type',
        tags: ['rrsets'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]]
    )]
    #[OA\Parameter(
        name: 'If-Match',
        in: 'header',
        description: 'Optional strong ETag of the current RRSet, a list of tags, or * for an existing set.',
        required: false,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(response: 412, description: 'The RRSet is absent or its DNS data has changed. Fetch it again before retrying.')]
    #[OA\Parameter(
        name: 'id',
        in: 'path',
        description: 'Zone ID',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\Parameter(
        name: 'name',
        in: 'path',
        description: 'Record name',
        required: true,
        schema: new OA\Schema(type: 'string', example: 'www')
    )]
    #[OA\Parameter(
        name: 'type',
        in: 'path',
        description: 'Record type',
        required: true,
        schema: new OA\Schema(type: 'string', example: 'A')
    )]
    #[OA\Response(
        response: 204,
        description: 'RRSet deleted successfully'
    )]
    #[OA\Response(
        response: 400,
        description: 'Unknown record type'
    )]
    #[OA\Response(
        response: 404,
        description: 'Zone not visible to the caller, or RRSet not found'
    )]
    #[OA\Response(response: 422, description: 'PowerDNS refused the write in API backend mode; the message carries its reason')]
    private function deleteRRSet(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();
            $zoneId = (int)($this->pathParameters['id'] ?? 0);
            $name = $this->pathParameters['name'] ?? '';
            $type = strtoupper($this->pathParameters['type'] ?? '');

            if ($zoneId <= 0) {
                return $this->returnApiError('Valid zone ID is required', 400);
            }

            if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
                return $scopeError;
            }

            // Verify zone exists
            $zone = $this->zoneRepository->getZoneById($zoneId);
            if (!$zone || !$this->getApiKeyScope()->isZoneNameAllowed((string)($zone['name'] ?? ''))) {
                return $this->returnApiError('Zone not found', 404);
            }

            // Check if user has permission to edit this zone
            if (!$this->apiPermissionService->canEditZoneContent($userId, $zoneId, $zone['type'] ?? null)) {
                return $this->zoneAccessDenied($this->apiPermissionService, $userId, $zoneId, $this->zoneEditDeniedMessage($zone['type'] ?? null));
            }

            if (($approval = $this->refuseWhenChangeRequestRequired($this->apiPermissionService, $userId, $zoneId)) !== null) {
                return $approval;
            }

            // Same check as create and replace, so a misspelled type is a 400 rather than "RRSet not found"
            if (!$this->services()->dnsValidatorRegistry()->isKnownType($type)) {
                return $this->returnApiError('Invalid record type.', 400);
            }

            // Get zone name
            $zoneName = $this->services()->domainRepository()->getDomainNameById($zoneId);

            // Convert name to FQDN
            $fqdn = $this->normalizeV2RecordName($name, $zoneName);
            if (!$this->getApiKeyScope()->isRecordAllowed($fqdn, $type, $zoneName)) {
                return $this->recordScopeDenied();
            }

            // Block SOA/NS RRSet deletes for users limited to zone_content_edit_own_as_client;
            // checked after FQDN conversion so the subzone NS exemption sees the full name
            if (!$this->apiPermissionService->canEditZoneRecord($userId, $zoneId, $type, $zone['type'] ?? null, $fqdn, $zoneName)) {
                return $this->returnApiError('You do not have permission to delete this record type', 403);
            }

            // Get all records matching this name and type
            $records = $this->request->headers->has('If-Match')
                ? $this->readForWrite($zoneId, $fqdn, $type)
                : $this->recordRepository->getRRSetRecords($zoneId, $fqdn, $type);
            if ($records === null) {
                return $this->returnApiError('Failed to read the stored RRSet from the DNS backend', 500);
            }
            if (($failed = $this->checkRRSetPrecondition($zoneId, $records)) !== null) {
                return $failed;
            }

            if (empty($records)) {
                return $this->returnApiError('RRSet not found', 404);
            }

            // On the API backend the deletes are already sent by the time a local
            // transaction could roll back, so it is only opened where it can undo them
            $useTransaction = $this->backendProvider->supportsLocalWriteTransaction();
            if ($useTransaction) {
                $this->services()->transaction()->begin();
            }

            try {
                $recordsDeleted = 0;
                $totalRecords = count($records);

                foreach ($records as $record) {
                    $deleted = $this->recordManager->deleteRecord($record['id'], false);
                    if (!$deleted->success) {
                        if ($useTransaction) {
                            $this->services()->transaction()->rollBack();
                        }
                        if ($deleted->refusal === Refusal::BACKEND_REJECTED) {
                            return $this->returnApiError($this->recordWriteErrorMessage($deleted, 'Failed to delete record'), RefusalStatus::of($deleted->refusal));
                        }
                        return $this->returnApiError(
                            'Failed to delete record with ID ' . $record['id'] . ' (name: ' . $record['name'] . ', type: ' . $type . ')',
                            500
                        );
                    }
                    $recordsDeleted++;
                }

                // Verify all records were deleted
                if ($recordsDeleted !== $totalRecords) {
                    if ($useTransaction) {
                        $this->services()->transaction()->rollBack();
                    }
                    return $this->returnApiError(
                        'RRSet deletion incomplete: deleted ' . $recordsDeleted . ' of ' . $totalRecords . ' records',
                        500
                    );
                }

                if ($type !== 'SOA') {
                    $this->services()->soaRecordManager()->updateSOASerial($zoneId);
                }
                if ($useTransaction) {
                    $this->services()->transaction()->commit();
                }
                $this->recordManager->finalizeZone($zoneId, false);

                $this->services()->auditService()->logApiRrsetDelete($zoneId, $fqdn, $type, $recordsDeleted);

                return $this->returnApiResponse(
                    ['records_deleted' => $recordsDeleted],
                    true,
                    'RRSet deleted successfully',
                    204
                );
            } catch (\Throwable $e) {
                if ($useTransaction) {
                    $this->services()->transaction()->rollBack();
                }
                throw $e;
            }
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZonesRRSetsController::deleteRRSet', 'Failed to delete RRSet');
        }
    }

    /**
     * Group individual records into RRSets (by name + type)
     *
     * @param array $records Individual records from database
     * @return array RRSets grouped by name and type
     */
    private function groupIntoRRSets(array $records): array
    {
        $rrsets = [];

        foreach ($records as $record) {
            // Skip ENT (Empty Non-Terminal) records created by PowerDNS for RFC 8020 compliance
            if (empty($record['type']) || empty($record['name'])) {
                continue;
            }

            $key = $record['name'] . '|' . $record['type'];

            if (!isset($rrsets[$key])) {
                $rrsets[$key] = [
                    'name' => $record['name'],
                    'type' => $record['type'],
                    'ttl' => (int)$record['ttl'],
                    'records' => []
                ];
            }

            $rrsets[$key]['records'][] = RecordResource::rrsetMember($record);

            // Use the lowest TTL if records have different TTLs (shouldn't happen but be safe)
            if ((int)$record['ttl'] < $rrsets[$key]['ttl']) {
                $rrsets[$key]['ttl'] = (int)$record['ttl'];
            }
        }

        return array_values($rrsets);
    }

    /**
     * Format a group of records as a single RRSet
     *
     * @param array $records Records with same name and type
     * @param string $zoneName Zone name for stripping suffix
     * @return array Formatted RRSet
     */
    private function formatRRSet(array $records, string $zoneName): array
    {
        // Filter out ENT (Empty Non-Terminal) records created by PowerDNS for RFC 8020 compliance.
        // array_values() so dropped rows cannot leave gaps in the keys, which would
        // serialize the records list as a JSON object instead of an array.
        $validRecords = array_values(array_filter($records, function ($record) {
            return !empty($record['type']) && !empty($record['name']);
        }));

        if (empty($validRecords)) {
            return [];
        }

        $firstRecord = reset($validRecords);

        return [
            'name' => DnsHelper::stripZoneSuffix($firstRecord['name'], $zoneName),
            'type' => $firstRecord['type'],
            'ttl' => (int)$firstRecord['ttl'],
            'records' => array_map(RecordResource::rrsetMember(...), $validRecords)
        ];
    }

    protected function acceptsRecordRestrictedKey(): bool
    {
        return true;
    }
}
