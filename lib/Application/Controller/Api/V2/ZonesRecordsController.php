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
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Application\Http\ListSort;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Controller\Api\V2\Resource\RecordResource;
use Poweradmin\Application\Service\Record\RecordAddResult;
use Poweradmin\Application\Service\Record\RecordEditRequest;
use Poweradmin\Domain\Port\AuditLoggerInterface;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\RecordIdHelper;
use Poweradmin\Domain\Repository\ZoneReadRepositoryInterface;
use Poweradmin\Domain\Repository\RecordListingInterface;
use Poweradmin\Domain\Repository\RecordLookupInterface;
use Poweradmin\Domain\Service\Dns\ReverseTtlResolver;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;
use Poweradmin\Application\Http\RefusalStatus;
use Poweradmin\Domain\Service\Dns\DnsRecordValidationService;
use Poweradmin\Domain\Service\Validation\Refusal;

/**
 * /api/v2/zones/{id}/records: lists, creates, updates and deletes single records in a zone.
 */
class ZonesRecordsController extends PublicApiController
{
    /** Fields accepted by the `sort` parameter of GET /zones/{id}/records */
    private const RECORD_SORT_FIELDS = ['name', 'type', 'content', 'ttl', 'priority'];

    private ZoneReadRepositoryInterface $zoneRepository;
    private RecordLookupInterface&RecordListingInterface $recordRepository;
    private RecordManagerInterface $recordManager;
    private ApiPermissionService $apiPermissionService;
    private ReverseTtlResolver $reverseTtlResolver;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $this->reverseTtlResolver = $this->services()->reverseTtlResolver();
        $this->zoneRepository = $this->services()->zoneRepository();
        $this->recordRepository = $this->services()->recordRepository();
        $this->apiPermissionService = $this->services()->apiPermissionService();

        $this->recordManager = $this->services()->recordManager();
    }

    /**
     * Handle zone records requests
     */
    public function run(): void
    {
        $method = $this->request->getMethod();

        $response = match ($method) {
            'GET' => isset($this->pathParameters['record_id']) ? $this->getRecord() : $this->listRecords(),
            'POST' => $this->createRecord(),
            'PUT' => $this->updateRecord(),
            'DELETE' => $this->deleteRecord(),
            default => $this->methodNotAllowed(['GET', 'POST', 'PUT', 'DELETE']),
        };

        $this->sendAndHalt($response);
    }

    /** A failed readback must not turn a committed write into an error. */
    private function recordHeaders(int $zoneId, string $name, string $type, ?array $member = null): array
    {
        try {
            $rows = $this->recordRepository->getRRSetRecords($zoneId, $name, $type);
            // Do not pair an old record with a newer version if it changed between reads.
            if ($member !== null) {
                $matches = false;
                foreach ($rows as $row) {
                    if ((string)$row['id'] === (string)$member['id'] && RecordResource::rrsetEtag($zoneId, [$row]) === RecordResource::rrsetEtag($zoneId, [$member])) {
                        $matches = true;
                        break;
                    }
                }
                if (!$matches) {
                    return [];
                }
            }
            return $this->rrsetHeaders($zoneId, $rows);
        } catch (\Throwable) {
            return [];
        }
    }

    private function checkRecordPrecondition(int $zoneId, string $name, string $type): ?JsonResponse
    {
        if (!$this->request->headers->has('If-Match')) {
            return null;
        }
        $backend = $this->services()->dnsBackendProvider();
        $records = $backend->isApiBackend()
            ? $backend->readRecordsByName($zoneId, $name, $type)
            : $this->recordRepository->getRRSetRecords($zoneId, $name, $type);
        if ($records === null) {
            return $this->returnApiError('Failed to read the stored RRSet from the DNS backend', 500);
        }
        return $this->checkRRSetPrecondition($zoneId, $records);
    }

    /**
     * List all records in a zone
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Get(
        path: '/v2/zones/{id}/records',
        operationId: 'v2ListZoneRecords',
        summary: 'List all records in a zone',
        description: 'Record names in the listing are fully qualified (www.example.com); the single-record endpoints (GET, POST, PUT /zones/{id}/records/{record_id}) report the name relative to the zone (www, or @ for the apex).',
        tags: ['records'],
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
        description: 'Filter by record type',
        schema: new OA\Schema(type: 'string', example: 'A')
    )]
    #[OA\Parameter(
        name: 'name',
        in: 'query',
        description: 'Case-insensitive substring filter on the record name',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'www')
    )]
    #[OA\Parameter(
        name: 'content',
        in: 'query',
        description: 'Case-insensitive substring filter on the record content',
        required: false,
        schema: new OA\Schema(type: 'string', example: '192.0.2.')
    )]
    #[OA\Parameter(
        name: 'comment',
        in: 'query',
        description: 'Case-insensitive substring filter on the record comment; records without a comment never match',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'web server')
    )]
    #[OA\Parameter(
        name: 'q',
        in: 'query',
        description: 'Case-insensitive substring filter on the record name or content',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'www')
    )]
    #[OA\Parameter(
        name: 'sort',
        in: 'query',
        description: 'Sort order: comma-separated fields, each optionally suffixed with :asc or :desc. Allowed fields: name, type, content, ttl, priority. Default: type, then name (PowerDNS order in API backend mode)',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'type,name')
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
        description: 'Records retrieved successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Records retrieved successfully'),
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
                    properties: [
                        new OA\Property(
                            property: 'records',
                            type: 'array',
                            items: new OA\Items(
                                properties: [
                                    new OA\Property(property: 'id', oneOf: [new OA\Schema(type: 'integer'), new OA\Schema(type: 'string')], example: 1),
                                    new OA\Property(property: 'name', type: 'string', example: 'www.example.com', description: 'Fully qualified name, unlike the relative name of the single-record endpoints'),
                                    new OA\Property(property: 'type', type: 'string', example: 'A'),
                                    new OA\Property(property: 'content', type: 'string', example: '192.168.1.1'),
                                    new OA\Property(property: 'ttl', type: 'integer', example: 3600),
                                    new OA\Property(property: 'priority', type: 'integer', example: 10),
                                    new OA\Property(property: 'disabled', type: 'boolean', example: false, description: 'Disabled flag (false = enabled, true = disabled)'),
                                    new OA\Property(property: 'auth', type: 'boolean', example: true, description: 'Authoritative flag (true = authoritative, false = non-authoritative/glue record)'),
                                    new OA\Property(property: 'comment', type: 'string', nullable: true, description: 'Linked record comment, else the name and type comment (SQL); the shared RRset comment (API backend). Null when none')
                                ],
                                type: 'object'
                            )
                        )
                    ],
                    type: 'object'
                )
            ]
        )
    )]
    private function listRecords(): JsonResponse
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

            $sort = ListSort::fromQuery($this->request->query->get('sort'), self::RECORD_SORT_FIELDS);
            if ($sort->error !== null) {
                return $this->returnApiError($sort->error, 400);
            }
            $filters = [
                'name' => static fn(array $r): array => [$r['name']],
                'content' => static fn(array $r): array => [$r['content']],
                'comment' => static fn(array $r): array => [$r['comment']],
                'q' => static fn(array $r): array => [$r['name'], $r['content']],
            ];

            // A plain page keeps the repository order, so the repository can cut it
            // without loading the whole zone (#1814)
            [$page, $perPage] = $this->pagingParameters();
            if (!$this->getApiKeyScope()->hasRecordRestriction() && $perPage > 0 && $sort->fields() === [] && !$this->anyQueryParameter(array_keys($filters))) {
                $total = $this->recordRepository->countRecordsByDomainId((int)$zoneId, $recordType);
                $extra = ListPaging::extra($page, $perPage, $total);
                $rows = ListPaging::isPastEnd($page, $perPage, $total)
                    ? []
                    : $this->recordRepository->getRecordsPageByDomainId((int)$zoneId, $recordType, true, $perPage, ($page - 1) * $perPage);
                $formattedRecords = array_map(fn(array $record): array => RecordResource::listItem($record, $this->formatRecordId(...)), $rows);

                return $this->returnApiResponse(['records' => $formattedRecords], true, 'Records retrieved successfully', 200, $extra);
            }

            // Skip ENT (Empty Non-Terminal) rows, which have no type or no name and are
            // not user-manageable; one pass, so the raw rows are not held twice.
            // The repository narrows by name and content first; the exact filter still runs below
            $needles = $this->queryNeedles(['name', 'content', 'q']);
            $records = $needles === []
                ? $this->recordRepository->getRecordsByDomainId($zoneId, $recordType, true)
                : $this->recordRepository->getRecordsByDomainIdContaining((int)$zoneId, $recordType, true, $needles);
            $formattedRecords = [];
            foreach ($records as $record) {
                if (
                    !empty($record['type']) && !empty($record['name'])
                    && $this->getApiKeyScope()->isRecordAllowed($record['name'], $record['type'], $zone['name'])
                ) {
                    $formattedRecords[] = RecordResource::listItem($record, $this->formatRecordId(...));
                }
            }

            // Records come from the database or the PowerDNS API depending on the
            // backend, so filtering, sorting and paging happen here, on the values
            // the client sees, and behave the same for both.
            [$formattedRecords, $extra] = $this->filterSortAndPage($formattedRecords, $sort, $filters);

            return $this->returnApiResponse(['records' => $formattedRecords], true, 'Records retrieved successfully', 200, $extra);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZonesRecordsController::listRecords', 'Failed to retrieve records');
        }
    }

    /**
     * Get a specific record
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Get(
        path: '/v2/zones/{id}/records/{record_id}',
        operationId: 'v2GetZoneRecord',
        summary: 'Get a specific record',
        tags: ['records'],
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
        name: 'record_id',
        in: 'path',
        description: 'Record ID',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(
        response: 200,
        description: 'Record retrieved successfully',
        headers: [new OA\Header(header: 'ETag', description: 'Version of the complete RRSet when available. Covers DNS data, not comments or row IDs.', schema: new OA\Schema(type: 'string'))],
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Record retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    properties: [
                        new OA\Property(
                            property: 'record',
                            properties: [
                                new OA\Property(property: 'id', oneOf: [new OA\Schema(type: 'integer'), new OA\Schema(type: 'string')], example: 1),
                                new OA\Property(property: 'zone_id', type: 'integer', example: 1),
                                new OA\Property(property: 'name', type: 'string', example: 'www'),
                                new OA\Property(property: 'type', type: 'string', example: 'A'),
                                new OA\Property(property: 'content', type: 'string', example: '192.168.1.1'),
                                new OA\Property(property: 'ttl', type: 'integer', example: 3600),
                                new OA\Property(property: 'priority', type: 'integer', example: 10),
                                new OA\Property(property: 'disabled', type: 'boolean', example: false, description: 'Disabled flag (false = enabled, true = disabled)'),
                                new OA\Property(property: 'auth', type: 'boolean', example: true, description: 'Authoritative flag (true = authoritative, false = non-authoritative/glue record). Automatically managed by PowerDNS.'),
                                new OA\Property(property: 'comment', type: 'string', nullable: true, description: 'Linked record comment, else the name and type comment (SQL); the shared RRset comment (API backend). Null when none')
                            ],
                            type: 'object'
                        )
                    ],
                    type: 'object'
                )
            ]
        )
    )]
    #[OA\Response(
        response: 404,
        description: 'Zone not visible to the caller, or record not found'
    )]
    private function getRecord(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();
            $zoneId = (int)$this->pathParameters['id'];
            $recordId = RecordIdHelper::normalizeId($this->pathParameters['record_id']);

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

            // Get specific record
            $record = $this->recordRepository->getRecordById($recordId);
            if (!$record || !$this->recordBelongsToZone($record, $zoneId, $zone['name'] ?? null)) {
                return $this->returnApiError('Record not found in this zone', 404);
            }

            if (!$this->getApiKeyScope()->isRecordAllowed((string)$record['name'], (string)$record['type'], (string)$zone['name'])) {
                return $this->returnApiError('Record not found in this zone', 404);
            }
            $zoneName = $this->services()->domainRepository()->getDomainNameById($zoneId);
            $record['comment'] = $this->recordRepository->getCommentForRecord($recordId, $zoneId, (string)$record['name'], (string)$record['type']);
            $formattedRecord = RecordResource::item($record, $zoneId, $zoneName, $this->formatRecordId(...));

            $headers = $this->recordHeaders($zoneId, (string)$record['name'], (string)$record['type'], $record);
            return $this->returnApiResponse(['record' => $formattedRecord], true, 'Record retrieved successfully', 200, headers: $headers);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZonesRecordsController::getRecord', 'Failed to retrieve record');
        }
    }

    /**
     * Create a new record in a zone
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Post(
        path: '/v2/zones/{id}/records',
        operationId: 'v2CreateZoneRecord',
        summary: 'Create a new record in a zone',
        tags: ['records'],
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
        description: 'Record data',
        required: true,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'name', type: 'string', example: 'www.example.com', description: 'Record name (FQDN)'),
                new OA\Property(property: 'type', type: 'string', example: 'A', description: 'Record type (A, AAAA, CNAME, MX, etc.)'),
                new OA\Property(property: 'content', type: 'string', example: '192.168.1.1', description: 'Record content/value'),
                new OA\Property(property: 'ttl', type: 'integer', example: 3600, description: 'Time to live (TTL) in seconds'),
                new OA\Property(property: 'priority', type: 'integer', example: 10, description: 'Priority (for MX, SRV records, etc.)'),
                new OA\Property(property: 'disabled', type: 'boolean', example: false, description: 'Disabled flag (false = enabled, true = disabled). Default: false'),
                new OA\Property(property: 'create_ptr', type: 'boolean', example: false, description: 'Automatically create PTR record (reverse DNS). Only applicable for A and AAAA records. Requires matching reverse zone. Default: false'),
                new OA\Property(property: 'comment', type: 'string', example: 'web server', description: 'Optional change-log/RRset comment stored with the record')
            ]
        )
    )]
    #[OA\Response(response: 422, description: 'PowerDNS refused the write in API backend mode; the message carries its reason')]
    #[OA\Response(
        response: 201,
        description: 'Record created successfully',
        headers: [new OA\Header(header: 'ETag', description: 'Version of the complete RRSet when available. Covers DNS data, not comments or row IDs.', schema: new OA\Schema(type: 'string'))],
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Record created successfully'),
                new OA\Property(
                    property: 'data',
                    type: 'object',
                    properties: [
                        new OA\Property(
                            property: 'record',
                            properties: [
                                new OA\Property(property: 'id', oneOf: [new OA\Schema(type: 'integer'), new OA\Schema(type: 'string')], example: 456, nullable: true),
                                new OA\Property(property: 'zone_id', type: 'integer', example: 1),
                                new OA\Property(property: 'name', type: 'string', example: 'www'),
                                new OA\Property(property: 'type', type: 'string', example: 'A'),
                                new OA\Property(property: 'content', type: 'string', example: '192.168.1.1'),
                                new OA\Property(property: 'ttl', type: 'integer', example: 3600),
                                new OA\Property(property: 'priority', type: 'integer', example: 10),
                                new OA\Property(property: 'disabled', type: 'boolean', example: false, description: 'Disabled flag (false = enabled, true = disabled)'),
                                new OA\Property(property: 'auth', type: 'boolean', example: true),
                                new OA\Property(property: 'comment', type: 'string', nullable: true, description: 'Linked record comment, else the name and type comment (SQL); the shared RRset comment (API backend). Null when none'),
                                new OA\Property(property: 'ptr_created', type: 'boolean', example: false, description: 'Whether a PTR record was created (create_ptr)')
                            ],
                            type: 'object'
                        )
                    ]
                )
            ]
        )
    )]
    #[OA\Response(
        response: 400,
        description: 'Bad request - validation failed',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'Invalid record type'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    #[OA\Response(
        response: 404,
        description: 'Zone not found, or not visible to the caller',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'Zone not found'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    #[OA\Response(
        response: 409,
        description: 'An identical record (name, type and content) already exists',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'A record with this hostname, type, and content already exists'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    private function createRecord(): JsonResponse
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

            // Validate required fields
            $requiredFields = ['name', 'type', 'content'];
            foreach ($requiredFields as $field) {
                $value = $this->inputString($input, $field);
                if ($value === null || trim($value) === '') {
                    return $this->returnApiError("Field '$field' is required", 400);
                }
            }

            // Extract and validate input
            $name = trim($this->inputString($input, 'name', ''));
            $type = strtoupper(trim($this->inputString($input, 'type', '')));
            $originalContent = trim($this->inputString($input, 'content', ''));
            $content = $originalContent;
            $zoneName = $this->services()->domainRepository()->getDomainNameById($zoneId);
            if ($zoneName === null) {
                return $this->returnApiError('Zone not found', 404);
            }
            $isReverseZone = DnsHelper::isReverseZoneName($zoneName);
            $ttl = $this->inputInt($input, 'ttl', $this->reverseTtlResolver->resolveTtlForType($type, $isReverseZone));
            $priority = $this->inputInt($input, 'priority', 0);
            $disabled = $this->inputIntFromBool($input, 'disabled', 0);
            $createPtr = $this->inputBool($input, 'create_ptr', false);

            if ($ttl === null || $priority === null || $disabled === null) {
                return $this->returnApiError('Fields ttl, priority, and disabled must be numeric', 400);
            }

            // Validate TTL
            // 0 is RFC-valid ("do not cache") and TTLValidator accepts it
            if ($ttl < 0) {
                return $this->returnApiError('TTL must not be negative', 400);
            }

            // Validate disabled field
            if ($disabled !== 0 && $disabled !== 1) {
                return $this->returnApiError('Disabled field must be 0 or 1', 400);
            }

            // Punycode plus the zone suffix, so @ becomes the apex and IDN labels match storage
            $name = $this->normalizeV2RecordName($name, $zoneName);

            // Normalize the hostname so the record-type permission check sees the FQDN
            $hostnameValidator = new HostnameValidator(HostnamePolicy::fromConfig($this->getConfig()));
            $normalizedName = strtolower($hostnameValidator->normalizeRecordName($name, $zoneName));
            if (($createPtr && $this->getApiKeyScope()->hasRecordRestriction()) || !$this->getApiKeyScope()->isRecordAllowed($normalizedName, $type, $zoneName)) {
                return $this->recordScopeDenied();
            }

            // Block SOA/NS edits for users limited to zone_content_edit_own_as_client;
            // checked after normalization so the subzone NS exemption sees the FQDN
            if (!$this->apiPermissionService->canEditZoneRecord($userId, $zoneId, $type, $zone['type'] ?? null, $normalizedName, $zoneName)) {
                return $this->returnApiError('You do not have permission to edit this record type', 403);
            }

            if (($failed = $this->checkRecordPrecondition($zoneId, $normalizedName, $type)) !== null) {
                return $failed;
            }

            // Format content, with V2 API always auto-quoting TXT records
            $content = $this->formatV2RecordContent($type, $content);

            $comment = trim((string)$this->inputString($input, 'comment', ''));

            // The same add flow as the web forms: validation, the duplicate check, the
            // serial bump, the change log, rectify, the record comment and the companion
            // PTR (whose TTL honours dns.ttl_reverse) all follow the shared rules.
            $companion = ($createPtr && ($type === 'A' || $type === 'AAAA')) ? RecordAddResult::COMPANION_PTR : '';
            $added = $this->services()->recordAddService()->add(
                $zoneId,
                $zoneName,
                $normalizedName,
                $type,
                $content,
                $ttl,
                $priority,
                $comment,
                $userId,
                $this->getAuthenticatedUsername(),
                $companion,
                $disabled,
                AuditLoggerInterface::ORIGIN_API,
                $this->apiKeyZoneGate()
            );
            if (!$added->isOk()) {
                return $this->returnApiError($this->recordWriteErrorMessage($added->record, 'Failed to create record'), RefusalStatus::of($added->record->refusal));
            }
            $newRecordId = $added->record->recordId;

            // Fetch the newly created record; the stored values are what the manager validated
            $newRecord = $this->recordRepository->getRecordById($newRecordId);

            $ptrCreated = $added->companionCreated;
            $ptrMessage = '';
            if ($companion === RecordAddResult::COMPANION_PTR) {
                if ($ptrCreated) {
                    $ptrMessage = ' PTR record created successfully.';
                    if ($added->companionWarning && $added->companionMessage !== null) {
                        $ptrMessage .= ' ' . $added->companionMessage;
                    }
                } else {
                    // PTR creation failed but the record itself is in, as before
                    $ptrMessage = ' PTR record creation failed: ' . ($added->companionMessage ?? '');
                }
            }

            // The stored content, ttl and priority (not the raw input) so POST and GET
            // agree; the name and the disabled flag are the submitted ones.
            $responseData = RecordResource::item([
                'id' => $newRecord['id'] ?? null,
                'name' => $name,
                'type' => $type,
                'content' => $newRecord['content'] ?? $originalContent,
                'ttl' => $newRecord['ttl'] ?? $ttl,
                'prio' => $newRecord['prio'] ?? $priority,
                'disabled' => $disabled,
                'auth' => true,
                'comment' => $this->recordRepository->getCommentForRecord($newRecord['id'] ?? $newRecordId ?? 0, $zoneId, $name, $type),
            ], $zoneId, $zoneName, $this->formatRecordId(...)) + ['ptr_created' => $ptrCreated];

            $message = 'Record created successfully' . $ptrMessage;
            $headers = $this->recordHeaders($zoneId, $normalizedName, $type);
            return $this->returnApiResponse(['record' => $responseData] + ($added->record->warnings !== [] ? ['warnings' => $added->record->warnings] : []), true, $message, 201, headers: $headers);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZonesRecordsController::createRecord', 'Failed to create record');
        }
    }

    /**
     * Update an existing record
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Put(
        path: '/v2/zones/{id}/records/{record_id}',
        operationId: 'v2UpdateZoneRecord',
        summary: 'Update an existing record',
        tags: ['records'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]]
    )]
    #[OA\Parameter(
        name: 'If-Match',
        in: 'header',
        description: 'Optional strong ETag of the current RRSet, a list of tags, or * for an existing set. On a rename or type change, only the original RRSet is checked, not the destination RRSet.',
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
        name: 'record_id',
        in: 'path',
        description: 'Record ID',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\RequestBody(
        description: 'Record update data',
        required: true,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'name', type: 'string', example: 'www.example.com'),
                new OA\Property(property: 'type', type: 'string', example: 'A'),
                new OA\Property(property: 'content', type: 'string', example: '192.168.1.1'),
                new OA\Property(property: 'ttl', type: 'integer', example: 3600),
                new OA\Property(property: 'priority', type: 'integer', example: 10),
                new OA\Property(property: 'disabled', type: 'boolean', example: false, description: 'Disabled flag (false = enabled, true = disabled)'),
                new OA\Property(property: 'update_ptr', type: 'boolean', example: false, description: 'Sync PTR record with new value (A/AAAA only). Default: false'),
                new OA\Property(property: 'comment', type: 'string', example: 'Web server', description: 'Record comment to store; an empty string clears it. Omit to leave the comment unchanged')
            ]
        )
    )]
    #[OA\Response(response: 422, description: 'PowerDNS refused the write in API backend mode; the message carries its reason')]
    #[OA\Response(
        response: 200,
        description: 'Record updated successfully',
        headers: [new OA\Header(header: 'ETag', description: 'Version of the complete RRSet when available. Covers DNS data, not comments or row IDs.', schema: new OA\Schema(type: 'string'))],
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Record updated successfully'),
                new OA\Property(
                    property: 'data',
                    properties: [
                        new OA\Property(
                            property: 'record',
                            properties: [
                                new OA\Property(property: 'id', oneOf: [new OA\Schema(type: 'integer'), new OA\Schema(type: 'string')], example: 1),
                                new OA\Property(property: 'zone_id', type: 'integer', example: 1),
                                new OA\Property(property: 'name', type: 'string', example: 'www'),
                                new OA\Property(property: 'type', type: 'string', example: 'A'),
                                new OA\Property(property: 'content', type: 'string', example: '192.168.1.1'),
                                new OA\Property(property: 'ttl', type: 'integer', example: 3600),
                                new OA\Property(property: 'priority', type: 'integer', example: 10),
                                new OA\Property(property: 'disabled', type: 'boolean', example: false, description: 'Disabled flag (false = enabled, true = disabled)'),
                                new OA\Property(property: 'auth', type: 'boolean', example: true, description: 'Authoritative flag (true = authoritative, false = non-authoritative/glue record)'),
                                new OA\Property(property: 'comment', type: 'string', nullable: true, description: 'Linked record comment, else the name and type comment (SQL); the shared RRset comment (API backend). Null when none'),
                                new OA\Property(property: 'ptr_updated', type: 'boolean', example: false, description: 'Whether the matching PTR record was updated as well'),
                            ],
                            type: 'object'
                        )
                    ],
                    type: 'object'
                )
            ]
        )
    )]
    #[OA\Response(
        response: 404,
        description: 'Zone not visible to the caller, or record not found',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'Record not found'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    #[OA\Response(
        response: 409,
        description: 'Another record with the same name, type and content already exists',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'A record with this hostname, type, and content already exists'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    private function updateRecord(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();
            $zoneId = (int)($this->pathParameters['id'] ?? 0);
            $recordId = RecordIdHelper::normalizeId($this->pathParameters['record_id'] ?? '');

            if ($zoneId <= 0 || !$recordId) {
                return $this->returnApiError('Valid zone ID and record ID are required', 400);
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

            // Get existing record
            $existingRecord = $this->recordRepository->getRecordById($recordId);
            // An out-of-scope record must answer exactly like a missing one, If-Match included
            if (
                !$existingRecord || !$this->recordBelongsToZone($existingRecord, $zoneId, $zone['name'] ?? null)
                || !$this->getApiKeyScope()->isRecordAllowed((string)$existingRecord['name'], (string)$existingRecord['type'], (string)$zone['name'])
            ) {
                if (($failed = $this->checkRRSetPrecondition($zoneId, [])) !== null) {
                    return $failed;
                }
                return $this->returnApiError('Record not found in this zone', 404);
            }

            // Block SOA/NS edits for users limited to zone_content_edit_own_as_client
            if (!$this->apiPermissionService->canEditZoneRecord($userId, $zoneId, (string)$existingRecord['type'], $zone['type'] ?? null, (string)$existingRecord['name'], $zone['name'] ?? null)) {
                return $this->returnApiError('You do not have permission to edit this record type', 403);
            }

            $input = $this->getValidatedJsonBody();
            if ($input === null) {
                return $this->returnApiError('Invalid JSON in request body', 400);
            }

            // Prepare record data for update - use existing values if not provided
            $name = $this->inputString($input, 'name', $existingRecord['name']);
            $type = $this->inputString($input, 'type', $existingRecord['type']);
            $content = $this->inputString($input, 'content', $existingRecord['content']);
            $ttl = $this->inputInt($input, 'ttl', (int)$existingRecord['ttl']);
            $prio = $this->inputInt($input, 'priority', (int)($existingRecord['prio'] ?? 0));
            $disabled = $this->inputIntFromBool($input, 'disabled', !empty($existingRecord['disabled']) ? 1 : 0);
            $updatePtr = $this->inputBool($input, 'update_ptr', false);
            // A comment in the body is stored the way the edit form stores one;
            // without it the record's comment is left alone (a rename carries it along)
            $comment = $this->inputString($input, 'comment');
            if (
                $name === null || $type === null || $content === null || $ttl === null || $prio === null || $disabled === null
                || ($comment === null && array_key_exists('comment', $input))
            ) {
                return $this->returnApiError('Invalid field types in request body', 400);
            }
            // Trimmed as on create; whitespace-only becomes '' and clears the comment
            $comment = $comment === null ? null : trim($comment);
            // Stored content may predate the control character check; heal it when it is the fallback
            $content = array_key_exists('content', $input)
                ? trim($content)
                : DnsRecordValidationService::healStoredContent($content);
            // A KX, AFSDB or NID keeps its number in the content, so a lone priority or bare value updates that
            [$content, $prio] = RecordType::mergePreferenceUpdate($type, $existingRecord, $content, $prio, array_key_exists('content', $input), array_key_exists('priority', $input));

            // Block changing the record into one the user may not manage, e.g.
            // retyping to SOA/NS or renaming a subzone NS onto the zone apex
            $hostnameValidator = new HostnameValidator(HostnamePolicy::fromConfig($this->getConfig()));
            $newType = strtoupper(trim($type));
            $newName = $hostnameValidator->normalizeRecordName(trim($name), (string)$zone['name']);
            if (!$this->apiPermissionService->canEditZoneRecord($userId, $zoneId, $newType, $zone['type'] ?? null, $newName, $zone['name'] ?? null)) {
                return $this->returnApiError('You do not have permission to edit this record type', 403);
            }
            $name = $this->normalizeV2RecordName($name, (string)$zone['name']);
            if (($updatePtr && $this->getApiKeyScope()->hasRecordRestriction()) || !$this->getApiKeyScope()->isRecordAllowed($name, $newType, (string)$zone['name'])) {
                return $this->recordScopeDenied();
            }

            // Format content the same way create does so TXT records round-trip
            // (GET strips the quotes V2 adds; a PUT echoing GET output must re-quote).
            $content = $this->formatV2RecordContent($type, $content);

            // Validate TTL
            // 0 is RFC-valid ("do not cache") and TTLValidator accepts it
            if ($ttl < 0) {
                return $this->returnApiError('TTL must not be negative', 400);
            }

            // Validate disabled field
            if ($disabled !== 0 && $disabled !== 1) {
                return $this->returnApiError('Disabled field must be 0 or 1', 400);
            }

            if (($failed = $this->checkRecordPrecondition($zoneId, (string)$existingRecord['name'], (string)$existingRecord['type'])) !== null) {
                return $failed;
            }

            // The same edit flow as the edit-record page: the write, the PTR sync,
            // the audit line and the record comment follow the shared rules
            $edited = $this->services()->recordEditService()->edit(new RecordEditRequest(
                $zoneId,
                (string)$zone['name'],
                $recordId,
                $existingRecord,
                $name,
                $newType,
                $content,
                $ttl,
                $prio,
                $disabled,
                $comment,
                $updatePtr,
                false,
                $this->getAuthenticatedUserId(),
                $this->getAuthenticatedUsername(),
                AuditLoggerInterface::ORIGIN_API,
                $this->apiKeyZoneGate()
            ));
            if (!$edited->isOk()) {
                return $this->returnApiError($this->recordWriteErrorMessage($edited->write, 'Failed to update record'), RefusalStatus::of($edited->write->refusal));
            }

            $ptrMessage = '';
            if ($edited->ptrUpdated === true) {
                $ptrMessage = ' ' . $edited->ptrMessage;
            } elseif ($edited->ptrFailed()) {
                $ptrMessage = ' PTR record update failed: ' . $edited->ptrMessage;
            }

            // Get zone name for stripping suffix
            $zoneName = $this->services()->domainRepository()->getDomainNameById($zoneId);

            $savedId = $edited->recordId ?? $recordId;
            $storedComment = $this->recordRepository->getCommentForRecord($savedId, $zoneId, (string)($edited->record['name'] ?? $name), (string)($edited->record['type'] ?? $newType));
            $formattedRecord = RecordResource::item(
                ['id' => $savedId, 'comment' => $storedComment] + $edited->record,
                $zoneId,
                $zoneName,
                $this->formatRecordId(...)
            ) + ['ptr_updated' => $edited->ptrUpdated === true];

            $headers = $this->recordHeaders($zoneId, (string)($edited->record['name'] ?? $name), (string)($edited->record['type'] ?? $newType));
            return $this->returnApiResponse(['record' => $formattedRecord] + ($edited->write->warnings !== [] ? ['warnings' => $edited->write->warnings] : []), true, 'Record updated successfully' . $ptrMessage, 200, headers: $headers);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZonesRecordsController::updateRecord', 'Failed to update record');
        }
    }

    /**
     * Delete a record
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Delete(
        path: '/v2/zones/{id}/records/{record_id}',
        operationId: 'v2DeleteZoneRecord',
        summary: 'Delete a record',
        tags: ['records'],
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
        name: 'record_id',
        in: 'path',
        description: 'Record ID',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(response: 422, description: 'PowerDNS refused the write in API backend mode; the message carries its reason')]
    #[OA\Response(
        response: 204,
        description: 'Record deleted successfully'
    )]
    #[OA\Response(
        response: 404,
        description: 'Zone not visible to the caller, or record not found',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'Record not found'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    private function deleteRecord(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();
            $zoneId = (int)($this->pathParameters['id'] ?? 0);
            $recordId = RecordIdHelper::normalizeId($this->pathParameters['record_id'] ?? '');

            if ($zoneId <= 0 || !$recordId) {
                return $this->returnApiError('Valid zone ID and record ID are required', 400);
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

            // Verify record exists in this zone
            $existingRecord = $this->recordRepository->getRecordById($recordId);
            // An out-of-scope record must answer exactly like a missing one, If-Match included
            if (
                !$existingRecord || !$this->recordBelongsToZone($existingRecord, $zoneId, $zone['name'] ?? null)
                || !$this->getApiKeyScope()->isRecordAllowed((string)$existingRecord['name'], (string)$existingRecord['type'], (string)$zone['name'])
            ) {
                if (($failed = $this->checkRRSetPrecondition($zoneId, [])) !== null) {
                    return $failed;
                }
                return $this->returnApiError('Record not found in this zone', 404);
            }

            // The stored type decides which records a client-limited caller may touch
            $recordType = $existingRecord['type'];

            // Block SOA/NS deletes for users limited to zone_content_edit_own_as_client
            if (!$this->apiPermissionService->canEditZoneRecord($userId, $zoneId, (string)$recordType, $zone['type'] ?? null, (string)$existingRecord['name'], $zone['name'] ?? null)) {
                return $this->returnApiError('You do not have permission to delete this record type', 403);
            }

            if (($failed = $this->checkRecordPrecondition($zoneId, (string)$existingRecord['name'], (string)$existingRecord['type'])) !== null) {
                return $failed;
            }

            $result = $this->recordManager->deleteRecord($recordId);
            if (!$result->success) {
                // Backend faults keep the generic contract string; refusals carry their reason
                $backendRefusal = $result->refusal === Refusal::BACKEND_FAILURE || $result->refusal === Refusal::BACKEND_REJECTED;

                return $this->returnApiError($backendRefusal ? $this->recordWriteErrorMessage($result, 'Failed to delete record') : (string)$result->message, RefusalStatus::of($result->refusal));
            }

            $this->services()->auditService()->logApiRecordDelete($zoneId, $existingRecord['name'] ?? '', $existingRecord['type'] ?? '', $existingRecord['content'] ?? '');

            return $this->returnApiResponse(null, true, 'Record deleted successfully', 204);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'ZonesRecordsController::deleteRecord', 'Failed to delete record');
        }
    }

    /**
     * Format a record ID preserving encoded string IDs from API backend.
     *
     * @param mixed $id Record ID (int for SQL, encoded string for API)
     * @return int|string
     */
    private function formatRecordId(mixed $id): int|string
    {
        return RecordIdHelper::normalizeId($id);
    }

    protected function acceptsRecordRestrictedKey(): bool
    {
        return true;
    }
}
