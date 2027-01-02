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

/**
 * RESTful API controller for zone RRSet (Resource Record Set) operations
 *
 * RRSets represent DNS-correct grouping of records: all records with the same
 * name and type are managed as a single set, matching PowerDNS behavior.
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2025 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller\Api\V2;

use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Infrastructure\Service\DnsServiceFactory;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Database\DbCompat;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\ReverseTtlResolver;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;

class ZonesRRSetsController extends PublicApiController
{
    private ZoneRepositoryInterface $zoneRepository;
    private RecordRepositoryInterface $recordRepository;
    private RecordCommentService $recordCommentService;
    private RecordManagerInterface $recordManager;
    private SOARecordManagerInterface $soaRecordManager;
    private ApiPermissionService $permissionService;
    private DnsBackendProvider $backendProvider;
    private RecordChangeLogger $changeLogger;
    private LegacyLogger $auditLogger;
    private IpAddressRetriever $ipAddressRetriever;
    private ReverseTtlResolver $reverseTtlResolver;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $this->backendProvider = $this->createDnsBackendProvider();
        $this->reverseTtlResolver = $this->createReverseTtlResolver();
        $repositoryFactory = $this->getRepositoryFactory($this->backendProvider);
        $this->zoneRepository = $this->createZoneRepository();
        $this->recordRepository = $repositoryFactory->createRecordRepository();
        $this->recordCommentService = new RecordCommentService($repositoryFactory->createRecordCommentRepository());
        $this->permissionService = new ApiPermissionService($this->db);

        $this->soaRecordManager = DnsServiceFactory::createSOARecordManager($this->db, $this->getConfig(), $this->backendProvider);
        $this->recordManager = DnsServiceFactory::createRecordManager($this->db, $this->getConfig(), $this->backendProvider);
        $this->changeLogger = new RecordChangeLogger($this->db);
        $this->auditLogger = new LegacyLogger($this->db);
        $this->ipAddressRetriever = new IpAddressRetriever($_SERVER);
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
            default => $this->returnApiError('Method not allowed', 405),
        };

        $response->send();
        exit;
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
     * Whether the API key may replace the existing RRSet with the given contents. A
     * replace that leaves fewer records than the set has now removes records, so it
     * also needs the delete operation; same-size or larger replaces only add or change.
     *
     * @param array<int, array<string, mixed>> $existingRecords
     * @param string[] $contents
     */
    private function mayReplaceRRSet(array $existingRecords, array $contents): bool
    {
        return count($existingRecords) <= count(array_unique($contents))
            || $this->getApiKeyScope()->isOperationTypeAllowed(ApiKeyScope::OP_DELETE);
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
    #[OA\Response(
        response: 200,
        description: 'RRSets retrieved successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'RRSets retrieved successfully'),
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
            if (!$zone) {
                return $this->returnApiError('Zone not found', 404);
            }

            // Check if user has permission to view this zone
            if (!$this->permissionService->canViewZone($userId, $zoneId)) {
                return $this->returnApiError('You do not have permission to view this zone', 403);
            }

            // Get records for the zone
            $records = $this->recordRepository->getRecordsByDomainId($zoneId, $recordType);

            // Group records into RRSets (by name + type)
            $rrsets = $this->groupIntoRRSets($records);

            return $this->returnApiResponse(['rrsets' => $rrsets], true, 'RRSets retrieved successfully', 200);
        } catch (\Throwable $e) {
            return $this->returnApiError('Failed to retrieve RRSets: ' . $e->getMessage(), 500);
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
        description: 'RRSet not found'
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
            if (!$zone) {
                return $this->returnApiError('Zone not found', 404);
            }

            // Check if user has permission to view this zone
            if (!$this->permissionService->canViewZone($userId, $zoneId)) {
                return $this->returnApiError('You do not have permission to view this zone', 403);
            }

            // Get zone name for FQDN construction
            $repositoryFactory = $this->getRepositoryFactory($this->backendProvider);
            $domainRepository = $repositoryFactory->createDomainRepository();
            $zoneName = $domainRepository->getDomainNameById($zoneId);

            // Convert name to FQDN
            $fqdn = $this->normalizeV2RecordName($name, $zoneName);

            // Get all records matching this name and type
            $records = $this->recordRepository->getRRSetRecords($zoneId, $fqdn, $type);

            if (empty($records)) {
                return $this->returnApiError('RRSet not found', 404);
            }

            // Format as RRSet
            $rrset = $this->formatRRSet($records, $zoneName);

            return $this->returnApiResponse(['rrset' => $rrset], true, 'RRSet retrieved successfully', 200);
        } catch (\Throwable $e) {
            return $this->returnApiError('Failed to retrieve RRSet: ' . $e->getMessage(), 500);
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
    #[OA\Response(
        response: 200,
        description: 'RRSet replaced successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'RRSet replaced successfully'),
                new OA\Property(
                    property: 'data',
                    type: 'object',
                    properties: [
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
            if (!$zone) {
                return $this->returnApiError('Zone not found', 404);
            }

            // Check if user has permission to edit this zone
            if (!$this->permissionService->canEditZoneContent($userId, $zoneId, $zone['type'] ?? null)) {
                return $this->returnApiError($this->zoneEditDeniedMessage($zone['type'] ?? null), 403);
            }

            $input = json_decode($this->request->getContent(), true);
            if (!$input) {
                return $this->returnApiError('Invalid JSON in request body', 400);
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

            foreach ($input['records'] as $recordData) {
                if (!is_array($recordData) || (isset($recordData['content']) && is_array($recordData['content']))) {
                    return $this->returnApiError('Invalid field types in request body', 400);
                }
                $disabledFlag = $this->inputIntFromBool($recordData, 'disabled', 0);
                if ($disabledFlag !== null && $disabledFlag !== 0 && $disabledFlag !== 1) {
                    return $this->returnApiError('Disabled field must be 0 or 1', 400);
                }
            }

            $nameRaw = $this->inputString($input, 'name', '');
            $typeRaw = $this->inputString($input, 'type', '');
            if ($nameRaw === null || $typeRaw === null) {
                return $this->returnApiError('Invalid field types in request body', 400);
            }
            $name = trim($nameRaw);
            $type = strtoupper(trim($typeRaw));

            // Get zone name
            $repositoryFactory = $this->getRepositoryFactory($this->backendProvider);
            $domainRepository = $repositoryFactory->createDomainRepository();
            $zoneName = $domainRepository->getDomainNameById($zoneId);
            if ($zoneName === null) {
                return $this->returnApiError('Zone not found', 404);
            }
            $isReverseZone = DnsHelper::isReverseZoneName($zoneName);

            $ttl = $this->inputInt($input, 'ttl', $this->reverseTtlResolver->resolveTtlForType($type, $isReverseZone));
            if ($ttl === null) {
                return $this->returnApiError('Invalid field types in request body', 400);
            }

            // Validate TTL
            if ($ttl < 1) {
                return $this->returnApiError('TTL must be greater than 0', 400);
            }

            // Convert name to FQDN
            $fqdn = $this->normalizeV2RecordName($name, $zoneName);

            // Block SOA/NS RRSet edits for users limited to zone_content_edit_own_as_client;
            // checked after FQDN conversion so the subzone NS exemption sees the full name
            if (!$this->permissionService->canEditZoneRecord($userId, $zoneId, $type, $zone['type'] ?? null, $fqdn, $zoneName)) {
                return $this->returnApiError('You do not have permission to edit this record type', 403);
            }

            // Start transaction (SQL backend only).
            // API backend polls the DB for new record IDs after HTTP calls;
            // an open transaction hides those rows due to MVCC snapshot isolation.
            $useTransaction = !$this->backendProvider->isApiBackend();
            if ($useTransaction) {
                $this->db->beginTransaction();
            }

            try {
                // Validate all records BEFORE any destructive operations.
                // This prevents data loss when validation fails after records have been deleted.
                $validationService = DnsServiceFactory::createDnsRecordValidationService($this->db, $this->getConfig(), $this->backendProvider);
                $hostnameValidator = new HostnameValidator($this->getConfig());
                $normalizedName = $hostnameValidator->normalizeRecordName($fqdn, $zoneName);
                $dns_hostmaster = $this->getConfig()->get('dns', 'hostmaster');
                $dns_ttl = $this->getConfig()->get('dns', 'ttl');

                $replacedCnameId = $this->replacedCnameId($zoneId, $fqdn, $type, count($input['records']));
                $validatedRecords = [];
                foreach ($input['records'] as $recordData) {
                    if (!isset($recordData['content'])) {
                        continue;
                    }

                    $content = trim($recordData['content']);
                    $disabled = $this->inputIntFromBool($recordData, 'disabled', 0);
                    $priority = $this->inputInt($recordData, 'priority', 0);

                    // Reject non-coercible disabled/priority here, before the RRSet is
                    // deleted: on the API backend there is no transaction, so a later
                    // typed-insert failure would leave the RRSet gone (audit H5).
                    if ($disabled === null || $priority === null) {
                        if ($useTransaction) {
                            $this->db->rollBack();
                        }
                        return $this->returnApiError("Invalid 'disabled' or 'priority' value in record", 400);
                    }

                    $content = $this->formatV2RecordContent($type, $content);

                    $validationResult = $validationService->validateRecord(
                        $replacedCnameId,
                        $zoneId,
                        $type,
                        $content,
                        $normalizedName,
                        $priority,
                        $ttl,
                        $dns_hostmaster,
                        (int)$dns_ttl
                    );

                    if (!$validationResult->isValid()) {
                        if ($useTransaction) {
                            $this->db->rollBack();
                        }
                        return $this->returnApiError($validationResult->getFirstError(), 400);
                    }

                    $validatedData = $validationResult->getData();
                    $validatedRecords[] = [
                        'content' => $validatedData['content'] ?? $content,
                        'ttl' => $validatedData['ttl'] ?? $ttl,
                        'priority' => $validatedData['prio'] ?? $priority,
                        'disabled' => $disabled,
                    ];
                }

                if (empty($validatedRecords)) {
                    if ($useTransaction) {
                        $this->db->rollBack();
                    }
                    return $this->returnApiError('No valid records to create', 400);
                }

                // No transaction in API mode: a record PowerDNS refuses after the deletes loses the stored RRset
                $refusal = $this->backendProvider->isApiBackend() ? self::apiReplaceRefusal($type, $validatedRecords) : null;
                if ($refusal !== null) {
                    return $this->returnApiError($refusal['message'], $refusal['status']);
                }

                $existingRecords = $this->readStoredRRSet($zoneId, $fqdn, $type);
                if ($existingRecords === null) {
                    return $this->returnApiError('Failed to read the stored RRSet from the DNS backend', 500);
                }
                if (!$this->mayReplaceRRSet($existingRecords, array_column($validatedRecords, 'content'))) {
                    if ($useTransaction) {
                        $this->db->rollBack();
                    }
                    return $this->returnApiError('Forbidden: this API key is not permitted to perform the delete operation', 403);
                }

                // No transaction to undo a half-done swap in API mode, so the set goes in one write
                if ($this->backendProvider instanceof ApiDnsBackendProvider) {
                    $backend = $this->backendProvider;
                    $last = $validatedRecords[array_key_last($validatedRecords)];
                    $replaced = $this->recordManager->replaceRecords(
                        array_column($existingRecords, 'id'),
                        static fn(): ?array => $backend->replaceRRSet(
                            $zoneId,
                            $normalizedName,
                            $type,
                            (int)$last['ttl'],
                            array_map(static fn(array $vr): array => ['content' => (string)$vr['content'], 'prio' => (int)$vr['priority'], 'disabled' => (int)$vr['disabled']], $validatedRecords),
                            count($existingRecords)
                        )
                    );
                    if ($replaced['refused'] !== null) {
                        return $this->returnApiError('Failed to delete existing record with ID ' . $replaced['refused'], 500);
                    }
                    if ($replaced['ids'] === null) {
                        $failed = count($validatedRecords) === 1 ? $validatedRecords[0]['content'] : sprintf('%d records', count($validatedRecords));
                        return $this->returnApiError('Failed to insert record: ' . $failed, 500);
                    }
                    $createdForLog = [];
                    foreach ($validatedRecords as $i => $vr) {
                        $createdForLog[] = ['id' => $replaced['ids'][$i] ?? null, 'vr' => $vr];
                    }
                    $recordsCreated = count($createdForLog);
                } else {
                    // All validation passed - now safe to delete existing records
                    foreach ($existingRecords as $record) {
                        $deleteResult = $this->recordManager->deleteRecord($record['id']);
                        if (!$deleteResult) {
                            if ($useTransaction) {
                                $this->db->rollBack();
                            }
                            return $this->returnApiError('Failed to delete existing record with ID ' . $record['id'], 500);
                        }
                    }

                    // Insert validated records
                    $recordsCreated = 0;
                    $createdForLog = [];
                    foreach ($validatedRecords as $vr) {
                        $newRecordId = $this->insertRecordViaBackend($zoneId, $normalizedName, $type, $vr['content'], $vr['ttl'], $vr['priority'], $vr['disabled']);
                        if ($newRecordId === null) {
                            if ($useTransaction) {
                                $this->db->rollBack();
                            }
                            return $this->returnApiError('Failed to insert record: ' . $vr['content'], 500);
                        }
                        $recordsCreated++;
                        $createdForLog[] = ['id' => $newRecordId, 'vr' => $vr];
                    }
                }

                foreach ($createdForLog as $entry) {
                    try {
                        $this->changeLogger->logRecordCreate([
                            'id' => $entry['id'],
                            'name' => $normalizedName,
                            'type' => $type,
                            'content' => ApiDnsBackendProvider::loggedContent($this->backendProvider, $type, (string)$entry['vr']['content']),
                            'ttl' => $entry['vr']['ttl'],
                            'prio' => $entry['vr']['priority'],
                            'disabled' => (bool) $entry['vr']['disabled'],
                            'zone_name' => $zoneName,
                        ], $zoneId);
                    } catch (\Throwable $e) {
                        $this->logger->warning('Failed to write RRSet record create log: {error}', ['error' => $e->getMessage()]);
                    }
                }

                // Update SOA serial
                if ($type !== 'SOA') {
                    $this->soaRecordManager->updateSOASerial($zoneId);
                }

                if ($useTransaction) {
                    $this->db->commit();
                }
                $this->rectifyZoneAfterWrite($zoneName);

                $this->auditLogger->logInfo(sprintf(
                    'client_ip:%s user:%s operation:api_replace_rrset name:%s type:%s records:%d',
                    $this->ipAddressRetriever->getClientIp(),
                    $this->getAuthenticatedUsername(),
                    $normalizedName,
                    $type,
                    $recordsCreated
                ), $zoneId);
            } catch (\Throwable $e) {
                if ($useTransaction) {
                    $this->db->rollBack();
                }
                throw $e;
            }

            // Fetch and return the full RRSet (outside transaction block so readback
            // failures don't trigger rollback or mask the successful write)
            try {
                $rrsetRecords = $this->recordRepository->getRRSetRecords($zoneId, $fqdn, $type);
                $rrset = $this->formatRRSet($rrsetRecords, $zoneName);
                return $this->returnApiResponse(['rrset' => $rrset], true, 'RRSet replaced successfully', 200);
            } catch (\Throwable $e) {
                // Readback failed but write succeeded - reconstruct from validated input
                // using the same transformations as formatRRSet()
                $fallbackRecords = array_map(function ($vr) use ($type) {
                    return [
                        'content' => $this->stripTxtQuotes($vr['content'], $type),
                        'priority' => (int)$vr['priority'],
                        'disabled' => (bool)$vr['disabled'],
                    ];
                }, $validatedRecords);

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
            return $this->returnApiError('Failed to replace RRSet: ' . $e->getMessage(), 500);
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
        description: 'RRSet deleted successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'RRSet deleted successfully'),
                new OA\Property(property: 'data', properties: [
                    new OA\Property(property: 'records_deleted', type: 'integer', example: 2)
                ], type: 'object')
            ]
        )
    )]
    #[OA\Response(
        response: 404,
        description: 'RRSet not found'
    )]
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
            if (!$zone) {
                return $this->returnApiError('Zone not found', 404);
            }

            // Check if user has permission to edit this zone
            if (!$this->permissionService->canEditZoneContent($userId, $zoneId, $zone['type'] ?? null)) {
                return $this->returnApiError($this->zoneEditDeniedMessage($zone['type'] ?? null), 403);
            }

            // Get zone name
            $repositoryFactory = $this->getRepositoryFactory($this->backendProvider);
            $domainRepository = $repositoryFactory->createDomainRepository();
            $zoneName = $domainRepository->getDomainNameById($zoneId);

            // Convert name to FQDN
            $fqdn = $this->normalizeV2RecordName($name, $zoneName);

            // Block SOA/NS RRSet deletes for users limited to zone_content_edit_own_as_client;
            // checked after FQDN conversion so the subzone NS exemption sees the full name
            if (!$this->permissionService->canEditZoneRecord($userId, $zoneId, $type, $zone['type'] ?? null, $fqdn, $zoneName)) {
                return $this->returnApiError('You do not have permission to delete this record type', 403);
            }

            // Get all records matching this name and type
            $records = $this->recordRepository->getRRSetRecords($zoneId, $fqdn, $type);

            if (empty($records)) {
                return $this->returnApiError('RRSet not found', 404);
            }

            // Start transaction
            $this->db->beginTransaction();

            try {
                $recordsDeleted = 0;
                $totalRecords = count($records);

                foreach ($records as $record) {
                    $deleteResult = $this->recordManager->deleteRecord($record['id']);
                    if (!$deleteResult) {
                        $this->db->rollBack();
                        return $this->returnApiError(
                            'Failed to delete record with ID ' . $record['id'] . ' (name: ' . $record['name'] . ', type: ' . $type . ')',
                            500
                        );
                    }
                    $recordsDeleted++;
                }

                // Verify all records were deleted
                if ($recordsDeleted !== $totalRecords) {
                    $this->db->rollBack();
                    return $this->returnApiError(
                        'RRSet deletion incomplete: deleted ' . $recordsDeleted . ' of ' . $totalRecords . ' records',
                        500
                    );
                }

                if (!$this->backendProvider->isApiBackend()) {
                    $this->recordCommentService->deleteLeftoverComment($this->recordRepository, $zoneId, (string)$records[0]['name'], (string)$records[0]['type']);
                }

                // Update SOA serial
                if ($type !== 'SOA') {
                    $this->soaRecordManager->updateSOASerial($zoneId);
                }

                $this->db->commit();
                $this->rectifyZoneAfterWrite($zoneName);

                $this->auditLogger->logInfo(sprintf(
                    'client_ip:%s user:%s operation:api_delete_rrset name:%s type:%s records:%d',
                    $this->ipAddressRetriever->getClientIp(),
                    $this->getAuthenticatedUsername(),
                    $fqdn,
                    $type,
                    $recordsDeleted
                ), $zoneId);

                return $this->returnApiResponse(
                    ['records_deleted' => $recordsDeleted],
                    true,
                    'RRSet deleted successfully',
                    204
                );
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        } catch (\Throwable $e) {
            return $this->returnApiError('Failed to delete RRSet: ' . $e->getMessage(), 500);
        }
    }

    /**
     * The stored records of the set a replace swaps out, or null when the API read fails.
     * The listing turns a failed API read into no records, which would let the set shrink unchecked.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function readStoredRRSet(int $zoneId, string $fqdn, string $type): ?array
    {
        if ($this->backendProvider instanceof ApiDnsBackendProvider) {
            return $this->backendProvider->readRecordsByName($zoneId, strtolower($fqdn), $type);
        }
        return $this->recordRepository->getRRSetRecords($zoneId, $fqdn, $type);
    }

    /**
     * The id of the one stored CNAME a one-record CNAME RRset replace swaps out, or -1. The CNAME
     * existence check skips that record, so a PUT can replace it; any other CNAME conflicts.
     */
    private function replacedCnameId(int $zoneId, string $fqdn, string $type, int $bodyRecords): int|string
    {
        // Each body record is checked against stored state, so skipping the stored CNAME for a
        // multi-record body would let several CNAMEs in at one name
        if ($type !== RecordType::CNAME || $bodyRecords !== 1) {
            return -1;
        }
        $stored = $this->recordRepository->getRRSetRecords($zoneId, $fqdn, $type);

        return count($stored) === 1 ? $stored[0]['id'] : -1;
    }

    /**
     * Why PowerDNS would refuse this replace body in API backend mode, or null: a record
     * listed twice (in any spelling PowerDNS stores as one) or a second SOA, CNAME or DNAME.
     *
     * @param array<int, array{content: string, priority: int|string}> $records
     * @return array{message: string, status: int}|null
     */
    private static function apiReplaceRefusal(string $type, array $records): ?array
    {
        if (count($records) > 1 && in_array($type, [RecordType::SOA, RecordType::CNAME, RecordType::DNAME], true)) {
            return ['message' => sprintf('A %s RRSet holds exactly one record', $type), 'status' => 400];
        }
        $records = array_values($records);
        foreach ($records as $i => $record) {
            foreach (array_slice($records, $i + 1) as $other) {
                if (ApiDnsBackendProvider::sameStoredRecord($type, $record['content'], (int)$record['priority'], $other['content'], (int)$other['priority'])) {
                    return ['message' => 'A record with this hostname, type, and content already exists', 'status' => 409];
                }
            }
        }

        return null;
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

            $rrsets[$key]['records'][] = [
                'content' => $this->stripTxtQuotes($record['content'], $record['type']),
                'priority' => isset($record['prio']) ? (int)$record['prio'] : 0,
                'disabled' => isset($record['disabled']) ? (bool)DbCompat::boolFromDb($record['disabled']) : false
            ];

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
        // Filter out ENT (Empty Non-Terminal) records created by PowerDNS for RFC 8020 compliance
        $validRecords = array_filter($records, function ($record) {
            return !empty($record['type']) && !empty($record['name']);
        });

        if (empty($validRecords)) {
            return [];
        }

        $firstRecord = reset($validRecords);

        return [
            'name' => DnsHelper::stripZoneSuffix($firstRecord['name'], $zoneName),
            'type' => $firstRecord['type'],
            'ttl' => (int)$firstRecord['ttl'],
            'records' => array_map(function ($record) {
                return [
                    'content' => $this->stripTxtQuotes($record['content'] ?? '', $record['type'] ?? ''),
                    'priority' => isset($record['prio']) ? (int)$record['prio'] : 0,
                    'disabled' => isset($record['disabled']) ? (bool)DbCompat::boolFromDb($record['disabled']) : false
                ];
            }, $validRecords)
        ];
    }

    /**
     * Insert a validated record via the DNS backend provider
     *
     * @param int $zoneId Zone ID
     * @param string $name Record name (already normalized)
     * @param string $type Record type
     * @param string $content Record content (already validated)
     * @param int $ttl TTL value
     * @param int $priority Priority value
     * @param int $disabled Disabled flag (0 = enabled, 1 = disabled)
     * @return int|string|null Record ID if successful (int for SQL, encoded string for API mode), null on failure
     */
    private function insertRecordViaBackend(int $zoneId, string $name, string $type, string $content, int $ttl, int $priority, int $disabled = 0): int|string|null
    {
        try {
            return $this->backendProvider->createRecordAtomic($zoneId, $name, $type, $content, $ttl, $priority, $disabled);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to insert record: {message}', ['message' => $e->getMessage()]);
            return null;
        }
    }
}
