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
 * RESTful API controller for zone records operations
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller\Api\V2;

use Poweradmin\Domain\Model\RecordType;
use Exception;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\Dns\RecordManager;
use Poweradmin\Domain\Service\Dns\RecordManagerInterface;
use Poweradmin\Domain\Service\Dns\SOARecordManager;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Service\DnsFormatter;
use Poweradmin\Domain\Service\DnsRecord;
use Poweradmin\Domain\Service\ReverseRecordCreator;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\RecordIdHelper;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Infrastructure\Service\DnsServiceFactory;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Application\Service\DnsBackendProviderFactory;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Infrastructure\Database\DbCompat;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;

class ZonesRecordsController extends PublicApiController
{
    private ZoneRepositoryInterface $zoneRepository;
    private RecordRepositoryInterface $recordRepository;
    private RecordManagerInterface $recordManager;
    private SOARecordManager $soaRecordManager;
    private ApiPermissionService $permissionService;
    private RecordCommentService $recordCommentService;
    private DnsBackendProvider $backendProvider;
    private LegacyLogger $auditLogger;
    private IpAddressRetriever $ipAddressRetriever;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $this->backendProvider = DnsBackendProviderFactory::create($this->db, $this->getConfig(), $this->logger);
        $repositoryFactory = $this->getRepositoryFactory($this->backendProvider);
        $this->zoneRepository = $this->createZoneRepository();
        $this->recordRepository = $repositoryFactory->createRecordRepository();
        $this->permissionService = new ApiPermissionService($this->db);

        $recordCommentRepository = $repositoryFactory->createRecordCommentRepository();
        $this->recordCommentService = new RecordCommentService($recordCommentRepository);

        // Initialize services using factory
        $validationService = DnsServiceFactory::createDnsRecordValidationService($this->db, $this->getConfig(), $this->backendProvider);
        $this->soaRecordManager = new SOARecordManager($this->db, $this->getConfig(), $this->backendProvider);
        $domainRepository = $repositoryFactory->createDomainRepository();
        $this->recordManager = new RecordManager(
            $this->db,
            $this->getConfig(),
            $validationService,
            $this->soaRecordManager,
            $domainRepository,
            $this->backendProvider
        );

        $this->auditLogger = new LegacyLogger($this->db);
        $this->ipAddressRetriever = new IpAddressRetriever($_SERVER);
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
            default => $this->returnApiError('Method not allowed', 405),
        };

        $response->send();
        exit;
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
    #[OA\Response(
        response: 200,
        description: 'Records retrieved successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Records retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    properties: [
                        new OA\Property(
                            property: 'records',
                            type: 'array',
                            items: new OA\Items(
                                properties: [
                                    new OA\Property(property: 'id', oneOf: [new OA\Schema(type: 'integer'), new OA\Schema(type: 'string')], example: 1),
                                    new OA\Property(property: 'name', type: 'string', example: 'www.example.com'),
                                    new OA\Property(property: 'type', type: 'string', example: 'A'),
                                    new OA\Property(property: 'content', type: 'string', example: '192.168.1.1'),
                                    new OA\Property(property: 'ttl', type: 'integer', example: 3600),
                                    new OA\Property(property: 'priority', type: 'integer', example: 10),
                                    new OA\Property(property: 'disabled', type: 'boolean', example: false, description: 'Disabled flag (false = enabled, true = disabled)'),
                                    new OA\Property(property: 'auth', type: 'boolean', example: true, description: 'Authoritative flag (true = authoritative, false = non-authoritative/glue record)')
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

            // Filter out ENT (Empty Non-Terminal) records created by PowerDNS for RFC 8020 compliance.
            // These records have NULL/empty type and are not user-manageable.
            // Note: Repository already filters these, but kept as defensive measure.
            $validRecords = array_filter($records, function ($record) {
                return !empty($record['type']) && !empty($record['name']);
            });

            // Format record data
            $formattedRecords = array_map(function ($record) {
                return [
                    'id' => $this->formatRecordId($record['id']),
                    'name' => $record['name'],
                    'type' => $record['type'],
                    'content' => $this->stripTxtQuotes($record['content'], $record['type']),
                    'ttl' => (int)$record['ttl'],
                    'priority' => isset($record['prio']) ? (int)$record['prio'] : null,
                    'disabled' => isset($record['disabled']) ? (bool)DbCompat::boolFromDb($record['disabled']) : false,
                    'auth' => isset($record['auth']) ? (bool)DbCompat::boolFromDb($record['auth']) : true
                ];
            }, $validRecords);

            return $this->returnApiResponse(['records' => $formattedRecords], true, 'Records retrieved successfully', 200);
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
        path: '/v2/zones/{id}/records/{recordId}',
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
        name: 'recordId',
        in: 'path',
        description: 'Record ID',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(
        response: 200,
        description: 'Record retrieved successfully',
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
                                new OA\Property(property: 'name', type: 'string', example: 'www.example.com'),
                                new OA\Property(property: 'type', type: 'string', example: 'A'),
                                new OA\Property(property: 'content', type: 'string', example: '192.168.1.1'),
                                new OA\Property(property: 'ttl', type: 'integer', example: 3600),
                                new OA\Property(property: 'priority', type: 'integer', example: 10),
                                new OA\Property(property: 'disabled', type: 'boolean', example: false, description: 'Disabled flag (false = enabled, true = disabled)'),
                                new OA\Property(property: 'auth', type: 'boolean', example: true, description: 'Authoritative flag (true = authoritative, false = non-authoritative/glue record). Automatically managed by PowerDNS.')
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
        description: 'Record not found'
    )]
    private function getRecord(): JsonResponse
    {
        try {
            $userId = $this->getAuthenticatedUserId();
            $zoneId = (int)$this->pathParameters['id'];
            $recordId = RecordIdHelper::normalizeId($this->pathParameters['record_id']);

            // Verify zone exists
            $zone = $this->zoneRepository->getZoneById($zoneId);
            if (!$zone) {
                return $this->returnApiError('Zone not found', 404);
            }

            // Check if user has permission to view this zone
            if (!$this->permissionService->canViewZone($userId, $zoneId)) {
                return $this->returnApiError('You do not have permission to view this zone', 403);
            }

            // Get specific record
            $record = $this->recordRepository->getRecordById($recordId);
            if (!$record || !$this->recordBelongsToZone($record, $zoneId, $zone['name'] ?? null)) {
                return $this->returnApiError('Record not found in this zone', 404);
            }

            $repositoryFactory = $this->getRepositoryFactory($this->backendProvider);
            $domainRepository = $repositoryFactory->createDomainRepository();
            $zoneName = $domainRepository->getDomainNameById($zoneId);

            $formattedRecord = [
                'id' => $this->formatRecordId($record['id']),
                'zone_id' => $zoneId,
                'name' => DnsHelper::stripZoneSuffix($record['name'], $zoneName),
                'type' => $record['type'],
                'content' => $this->stripTxtQuotes($record['content'], $record['type']),
                'ttl' => (int)$record['ttl'],
                'priority' => isset($record['prio']) ? (int)$record['prio'] : 0,
                'disabled' => isset($record['disabled']) ? (bool)DbCompat::boolFromDb($record['disabled']) : false,
                'auth' => isset($record['auth']) ? (bool)DbCompat::boolFromDb($record['auth']) : true
            ];

            return $this->returnApiResponse(['record' => $formattedRecord], true, 'Record retrieved successfully', 200);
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
                new OA\Property(property: 'create_ptr', type: 'boolean', example: false, description: 'Automatically create PTR record (reverse DNS). Only applicable for A and AAAA records. Requires matching reverse zone. Default: false')
            ]
        )
    )]
    #[OA\Response(
        response: 201,
        description: 'Record created successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Record created successfully'),
                new OA\Property(
                    property: 'data',
                    properties: [
                        new OA\Property(property: 'record_id', oneOf: [new OA\Schema(type: 'integer'), new OA\Schema(type: 'string')], example: 456),
                        new OA\Property(property: 'name', type: 'string', example: 'www.example.com'),
                        new OA\Property(property: 'type', type: 'string', example: 'A'),
                        new OA\Property(property: 'content', type: 'string', example: '192.168.1.1'),
                        new OA\Property(property: 'ttl', type: 'integer', example: 3600),
                        new OA\Property(property: 'priority', type: 'integer', example: 10),
                        new OA\Property(property: 'disabled', type: 'boolean', example: false, description: 'Disabled flag (false = enabled, true = disabled)')
                    ],
                    type: 'object'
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
        description: 'Zone not found',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'Zone not found'),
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

            // Verify zone exists
            $zone = $this->zoneRepository->getZoneById($zoneId);
            if (!$zone) {
                return $this->returnApiError('Zone not found', 404);
            }

            // Check if user has permission to edit this zone
            if (!$this->permissionService->canEditZoneContent($userId, $zoneId, $zone['type'] ?? null)) {
                return $this->returnApiError('You do not have permission to edit this zone', 403);
            }

            $input = json_decode($this->request->getContent(), true);
            if (!$input) {
                return $this->returnApiError('Invalid JSON in request body', 400);
            }

            // Block SOA/NS edits for users limited to zone_content_edit_own_as_client
            $requestedType = strtoupper(trim((string)($input['type'] ?? '')));
            if ($requestedType !== '' && !$this->permissionService->canEditZoneRecord($userId, $zoneId, $requestedType, $zone['type'] ?? null)) {
                return $this->returnApiError('You do not have permission to edit this record type', 403);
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
            $ttl = $this->inputInt($input, 'ttl', 3600);
            $priority = $this->inputInt($input, 'priority', 0);
            $disabled = $this->inputIntFromBool($input, 'disabled', 0);
            $createPtr = $this->inputBool($input, 'create_ptr', false);

            if ($ttl === null || $priority === null || $disabled === null) {
                return $this->returnApiError('Fields ttl, priority, and disabled must be numeric', 400);
            }

            // Validate TTL
            if ($ttl < 1) {
                return $this->returnApiError('TTL must be greater than 0', 400);
            }

            // Validate disabled field
            if ($disabled !== 0 && $disabled !== 1) {
                return $this->returnApiError('Disabled field must be 0 or 1', 400);
            }

            // Validate the record using the validation service
            $validationService = DnsServiceFactory::createDnsRecordValidationService($this->db, $this->getConfig(), $this->backendProvider);
            $repositoryFactory = $this->getRepositoryFactory($this->backendProvider);
            $domainRepository = $repositoryFactory->createDomainRepository();

            // Get zone name for validation
            $zoneName = $domainRepository->getDomainNameById($zoneId);
            if ($zoneName === null) {
                return $this->returnApiError(_('Zone not found.'), 404);
            }

            // Normalize record name to full FQDN (always, regardless of display setting)
            // This converts @ to zone apex and ensures proper zone suffix
            $name = DnsHelper::restoreZoneSuffix($name, $zoneName);

            // Normalize the hostname
            $hostnameValidator = new HostnameValidator($this->getConfig());
            $normalizedName = $hostnameValidator->normalizeRecordName($name, $zoneName);

            // Format content using DnsFormatter, with V2 API always auto-quoting TXT records
            $dnsFormatter = new DnsFormatter($this->getConfig());
            $content = $dnsFormatter->formatContent($type, $content);

            // V2 API always auto-quotes TXT records, even when txt_auto_quote config is false
            if ($type === 'TXT') {
                $content = trim($content);
                if (!str_starts_with($content, '"') || !str_ends_with($content, '"')) {
                    $content = '"' . $content . '"';
                }
            }

            // Validate the record
            $dns_hostmaster = $this->getConfig()->get('dns', 'hostmaster');
            $dns_ttl = $this->getConfig()->get('dns', 'ttl');

            $validationResult = $validationService->validateRecord(
                -1,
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
                $errorMessage = $validationResult->getFirstError();
                return $this->returnApiError($errorMessage, 400);
            }

            // Get validated and normalized values from validation result
            $validatedData = $validationResult->getData();
            $validatedContent = $validatedData['content'] ?? $content;
            $validatedTtl = $validatedData['ttl'] ?? $ttl;
            $validatedPriority = $validatedData['prio'] ?? $priority;

            // If validation passes, insert the record via backend provider
            // Wrap insert + SOA update in a transaction for atomicity (SQL backend only).
            // API backend polls the DB for the new record ID after the HTTP call;
            // opening a transaction before that would hide the row due to MVCC snapshot isolation.
            $useTransaction = !$this->backendProvider->isApiBackend();
            if ($useTransaction) {
                $this->db->beginTransaction();
            }

            // Only in API mode, where no transaction is open
            if ($this->apiCopiesStoredRecord($zoneId, $normalizedName, $type, $validatedContent, (int)$validatedPriority)) {
                return $this->returnApiError('A record with this hostname, type, and content already exists', 409);
            }

            $newRecordId = $this->insertRecordViaBackend($zoneId, $normalizedName, $type, $validatedContent, $validatedTtl, $validatedPriority, $disabled);

            if ($newRecordId === null) {
                if ($useTransaction) {
                    $this->db->rollBack();
                }
                return $this->returnApiError('Failed to create record', 500);
            }

            // Update SOA serial for the zone
            if ($type !== 'SOA') {
                $this->updateSOASerial($zoneId);
            }

            if ($useTransaction) {
                $this->db->commit();
            }
            $this->rectifyZoneAfterWrite($zoneId);

            // Fetch the newly created record
            $newRecord = $this->recordRepository->getRecordById($newRecordId);

            // Create PTR record if requested and record type is A or AAAA
            $ptrCreated = false;
            $ptrMessage = '';
            if ($createPtr && ($type === 'A' || $type === 'AAAA')) {
                try {
                    $dnsRecord = new DnsRecord($this->db, $this->getConfig());
                    $reverseRecordCreator = new ReverseRecordCreator($this->db, $this->getConfig(), $this->auditLogger, $dnsRecord, $this->recordCommentService, $this->createDnsBackendProvider());

                    $ptrResult = $reverseRecordCreator->createReverseRecord(
                        $name,
                        $type,
                        $validatedContent,
                        $zoneId,
                        $validatedTtl,
                        $validatedPriority
                    );

                    if ($ptrResult['success']) {
                        $ptrCreated = true;
                        $ptrMessage = ' PTR record created successfully.';
                    } else {
                        // PTR creation failed but don't fail the entire request
                        $ptrMessage = ' PTR record creation failed: ' . $ptrResult['message'];
                    }
                } catch (Exception $e) {
                    // Log error but don't fail the entire request
                    $ptrMessage = ' PTR record creation failed: ' . $e->getMessage();
                    $this->logger->error('PTR record creation failed: {error}', ['error' => $e->getMessage()]);
                }
            }

            // Return stored content (not raw input) so POST and GET responses are consistent
            $storedContent = $newRecord ? $this->stripTxtQuotes($newRecord['content'], $type) : $originalContent;

            $responseData = [
                'id' => $newRecord ? $this->formatRecordId($newRecord['id']) : null,
                'zone_id' => $zoneId,
                'name' => DnsHelper::stripZoneSuffix($name, $zoneName),
                'type' => $type,
                'content' => $storedContent,
                'ttl' => $validatedTtl,
                'priority' => $validatedPriority,
                'disabled' => (bool)$disabled,
                'auth' => true,
                'ptr_created' => $ptrCreated
            ];

            $this->auditLogger->logInfo(sprintf(
                'client_ip:%s user:%s operation:api_add_record name:%s type:%s content:%s',
                $this->ipAddressRetriever->getClientIp(),
                LegacyLogger::encodeUser($this->getAuthenticatedUsername()),
                LegacyLogger::value($name),
                LegacyLogger::value($type),
                LegacyLogger::value($content)
            ), $zoneId);

            $message = 'Record created successfully' . $ptrMessage;
            return $this->returnApiResponse(['record' => $responseData], true, $message, 201);
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            return $this->handleException($e, 'ZonesRecordsController::createRecord', 'Failed to create record');
        }
    }

    /**
     * Update an existing record
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Put(
        path: '/v2/zones/{id}/records/{recordId}',
        operationId: 'v2UpdateZoneRecord',
        summary: 'Update an existing record',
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
        name: 'recordId',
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
                new OA\Property(property: 'disabled', type: 'boolean', example: false, description: 'Disabled flag (false = enabled, true = disabled)')
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Record updated successfully',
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
                                new OA\Property(property: 'name', type: 'string', example: 'www.example.com'),
                                new OA\Property(property: 'type', type: 'string', example: 'A'),
                                new OA\Property(property: 'content', type: 'string', example: '192.168.1.1'),
                                new OA\Property(property: 'ttl', type: 'integer', example: 3600),
                                new OA\Property(property: 'priority', type: 'integer', example: 10),
                                new OA\Property(property: 'disabled', type: 'boolean', example: false, description: 'Disabled flag (false = enabled, true = disabled)'),
                                new OA\Property(property: 'auth', type: 'boolean', example: true, description: 'Authoritative flag (true = authoritative, false = non-authoritative/glue record)')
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
        description: 'Record not found',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'message', type: 'string', example: 'Record not found'),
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

            // Verify zone exists
            $zone = $this->zoneRepository->getZoneById($zoneId);
            if (!$zone) {
                return $this->returnApiError('Zone not found', 404);
            }

            // Check if user has permission to edit this zone
            if (!$this->permissionService->canEditZoneContent($userId, $zoneId, $zone['type'] ?? null)) {
                return $this->returnApiError('You do not have permission to edit this zone', 403);
            }

            // Get existing record
            $existingRecord = $this->recordRepository->getRecordById($recordId);
            if (!$existingRecord || !$this->recordBelongsToZone($existingRecord, $zoneId, $zone['name'] ?? null)) {
                return $this->returnApiError('Record not found in this zone', 404);
            }

            // Block SOA/NS edits for users limited to zone_content_edit_own_as_client
            if (!$this->permissionService->canEditZoneRecord($userId, $zoneId, (string)$existingRecord['type'], $zone['type'] ?? null)) {
                return $this->returnApiError('You do not have permission to edit this record type', 403);
            }

            $input = json_decode($this->request->getContent(), true);
            if (!$input) {
                return $this->returnApiError('Invalid JSON in request body', 400);
            }

            // Block changing the record into a restricted type
            $newType = strtoupper(trim((string)($input['type'] ?? $existingRecord['type'])));
            if (
                $newType !== strtoupper((string)$existingRecord['type'])
                && !$this->permissionService->canEditZoneRecord($userId, $zoneId, $newType, $zone['type'] ?? null)
            ) {
                return $this->returnApiError('You do not have permission to edit this record type', 403);
            }

            // Prepare record data for update - use existing values if not provided
            $name = $this->inputString($input, 'name', $existingRecord['name']);
            $type = $this->inputString($input, 'type', $existingRecord['type']);
            $content = $this->inputString($input, 'content', $existingRecord['content']);
            $ttl = $this->inputInt($input, 'ttl', (int)$existingRecord['ttl']);
            $prio = $this->inputInt($input, 'priority', (int)($existingRecord['prio'] ?? 0));
            $disabled = $this->inputIntFromBool($input, 'disabled', DbCompat::boolFromDb($existingRecord['disabled'] ?? 0));
            if ($name === null || $type === null || $content === null || $ttl === null || $prio === null || $disabled === null) {
                return $this->returnApiError('Invalid field types in request body', 400);
            }
            // Stored content may predate the control character check; heal it when it is the fallback
            $content = $this->updatedContent($input, $content);
            // A KX or AFSDB keeps its number in the content, so a lone priority or bare value updates that
            [$content, $prio] = RecordType::mergePreferenceUpdate($type, $existingRecord, $content, $prio, array_key_exists('content', $input), array_key_exists('priority', $input));
            $recordData = [
                'rid' => $recordId,
                'zid' => $zoneId,
                'name' => DnsHelper::restoreZoneSuffix($name, (string)($zone['name'] ?? '')),
                'type' => strtoupper(trim($type)),
                'content' => $content,
                'ttl' => $ttl,
                'prio' => $prio,
                'disabled' => $disabled
            ];

            // Validate TTL
            if ($recordData['ttl'] < 1) {
                return $this->returnApiError('TTL must be greater than 0', 400);
            }

            // Validate disabled field
            if ($recordData['disabled'] !== 0 && $recordData['disabled'] !== 1) {
                return $this->returnApiError('Disabled field must be 0 or 1', 400);
            }

            $storedName = (new HostnameValidator($this->getConfig()))->normalizeRecordName($recordData['name'], (string)($zone['name'] ?? ''));
            $previousName = (string)$existingRecord['name'];
            $previousType = (string)$existingRecord['type'];
            $carriedComment = $this->recordCommentService->commentToCarry($zoneId, $recordId, $previousName, $previousType, $storedName, $recordData['type']);

            // Use RecordManager to edit the record
            $success = $this->recordManager->editRecord($recordData);

            if (!$success) {
                return $this->returnApiError('Failed to update record', 500);
            }
            if ($carriedComment !== null) {
                $this->recordCommentService->carryCommentOnRename(
                    $this->backendProvider,
                    $zoneId,
                    $recordId,
                    $previousName,
                    $previousType,
                    $storedName,
                    $recordData['type'],
                    $carriedComment,
                    $this->getAuthenticatedUsername()
                );
            }

            // Update SOA serial after editing the record (except for SOA records themselves)
            if ($recordData['type'] !== 'SOA') {
                $this->updateSOASerial($zoneId);
            }
            $this->rectifyZoneAfterWrite($zoneId);

            // Get the updated record to return.
            // In API mode the record ID may change when name/type/content/prio change,
            // so fall back to the submitted data if the old ID no longer resolves.
            $updatedRecord = $this->recordRepository->getRecordById($recordId);
            // A zone holds one SOA, and PowerDNS can move its serial on write, so it is read back by type
            if ($updatedRecord === null && $recordData['type'] === 'SOA') {
                $updatedRecord = $this->recordRepository->getRecordsByDomainId($zoneId, 'SOA')[0] ?? null;
            }

            // Get zone name for stripping suffix
            $repositoryFactory = $this->getRepositoryFactory($this->backendProvider);
            $domainRepository = $repositoryFactory->createDomainRepository();
            $zoneName = $domainRepository->getDomainNameById($zoneId);

            if ($updatedRecord !== null) {
                $formattedRecord = [
                    'id' => $this->formatRecordId($updatedRecord['id']),
                    'zone_id' => $zoneId,
                    'name' => DnsHelper::stripZoneSuffix($updatedRecord['name'], $zoneName),
                    'type' => $updatedRecord['type'],
                    'content' => $this->stripTxtQuotes($updatedRecord['content'], $updatedRecord['type']),
                    'ttl' => (int)$updatedRecord['ttl'],
                    'priority' => isset($updatedRecord['prio']) ? (int)$updatedRecord['prio'] : 0,
                    'disabled' => isset($updatedRecord['disabled']) ? (bool)DbCompat::boolFromDb($updatedRecord['disabled']) : false,
                    'auth' => isset($updatedRecord['auth']) ? (bool)DbCompat::boolFromDb($updatedRecord['auth']) : true
                ];
            } else {
                $newRecordId = $this->liveRecordId($zoneId, $recordData, $recordId);
                $formattedRecord = [
                    'id' => $this->formatRecordId($newRecordId),
                    'zone_id' => $zoneId,
                    'name' => DnsHelper::stripZoneSuffix($recordData['name'], $zoneName),
                    'type' => $recordData['type'],
                    'content' => $this->stripTxtQuotes($recordData['content'], $recordData['type']),
                    'ttl' => $recordData['ttl'],
                    'priority' => $recordData['prio'],
                    'disabled' => (bool)$recordData['disabled'],
                    'auth' => true
                ];
            }

            $this->auditLogger->logInfo(sprintf(
                'client_ip:%s user:%s operation:api_edit_record name:%s type:%s content:%s old_name:%s old_type:%s old_content:%s'
                . ' ttl:%s priority:%s old_ttl:%s old_priority:%s',
                $this->ipAddressRetriever->getClientIp(),
                LegacyLogger::encodeUser($this->getAuthenticatedUsername()),
                LegacyLogger::value($formattedRecord['name']),
                LegacyLogger::value($formattedRecord['type']),
                LegacyLogger::value($formattedRecord['content']),
                LegacyLogger::value(DnsHelper::stripZoneSuffix((string)$existingRecord['name'], $zoneName)),
                LegacyLogger::value($existingRecord['type']),
                LegacyLogger::value($this->stripTxtQuotes((string)$existingRecord['content'], (string)$existingRecord['type'])),
                $formattedRecord['ttl'],
                $formattedRecord['priority'],
                $existingRecord['ttl'],
                $existingRecord['prio'] ?? 0
            ), $zoneId);

            return $this->returnApiResponse(['record' => $formattedRecord], true, 'Record updated successfully', 200);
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
        path: '/v2/zones/{id}/records/{recordId}',
        operationId: 'v2DeleteZoneRecord',
        summary: 'Delete a record',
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
        name: 'recordId',
        in: 'path',
        description: 'Record ID',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(
        response: 204,
        description: 'Record deleted successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Record deleted successfully'),
                new OA\Property(property: 'data', type: 'null')
            ]
        )
    )]
    #[OA\Response(
        response: 404,
        description: 'Record not found',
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

            // Verify zone exists
            $zone = $this->zoneRepository->getZoneById($zoneId);
            if (!$zone) {
                return $this->returnApiError('Zone not found', 404);
            }

            // Check if user has permission to edit this zone
            if (!$this->permissionService->canEditZoneContent($userId, $zoneId, $zone['type'] ?? null)) {
                return $this->returnApiError('You do not have permission to edit this zone', 403);
            }

            // Verify record exists in this zone
            $existingRecord = $this->recordRepository->getRecordById($recordId);
            if (!$existingRecord || !$this->recordBelongsToZone($existingRecord, $zoneId, $zone['name'] ?? null)) {
                return $this->returnApiError('Record not found in this zone', 404);
            }

            // Get record type before deletion (for SOA serial update logic)
            $recordType = $existingRecord['type'];

            // Block SOA/NS deletes for users limited to zone_content_edit_own_as_client
            if (!$this->permissionService->canEditZoneRecord($userId, $zoneId, (string)$recordType, $zone['type'] ?? null)) {
                return $this->returnApiError('You do not have permission to delete this record type', 403);
            }

            // Use RecordManager to delete the record
            $success = $this->recordManager->deleteRecord($recordId);

            if (!$success) {
                return $this->returnApiError('Failed to delete record', 500);
            }

            // Delete comment for this specific record (per-record comment by record_id)
            $this->recordCommentService->deleteCommentByRecordId($recordId);

            // For backward compatibility, also clean up RRset-based comments if no similar records remain
            if (!$this->recordRepository->hasSimilarRecords($zoneId, $existingRecord['name'], $existingRecord['type'], $recordId)) {
                $this->recordCommentService->deleteLegacyComment($zoneId, $existingRecord['name'], $existingRecord['type']);
            }

            // Update SOA serial after deleting the record (except for SOA records themselves)
            if ($recordType !== 'SOA') {
                $this->updateSOASerial($zoneId);
            }
            $this->rectifyZoneAfterWrite($zoneId);

            $this->auditLogger->logInfo(sprintf(
                'client_ip:%s user:%s operation:api_delete_record name:%s type:%s content:%s',
                $this->ipAddressRetriever->getClientIp(),
                LegacyLogger::encodeUser($this->getAuthenticatedUsername()),
                LegacyLogger::value($existingRecord['name'] ?? ''),
                LegacyLogger::value($existingRecord['type'] ?? ''),
                LegacyLogger::value($existingRecord['content'] ?? '')
            ), $zoneId);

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

    /**
     * API backend ids change with the content, so find the id the edited record has now,
     * matching the form PowerDNS stores and, for MX and SRV, the priority.
     */
    private function liveRecordId(int $zoneId, array $recordData, int|string $recordId): int|string
    {
        if (!$this->backendProvider->isApiBackend()) {
            return $recordId;
        }
        $type = (string)$recordData['type'];
        foreach ($this->backendProvider->getRecordsByName($zoneId, (string)$recordData['name'], $type) as $record) {
            if (ApiDnsBackendProvider::sameStoredRecord($type, (string)$record['content'], (int)($record['prio'] ?? 0), (string)$recordData['content'], (int)$recordData['prio'])) {
                return $record['id'] ?? $recordId;
            }
        }

        return $recordId;
    }

    /**
     * API mode only: whether PowerDNS already holds this record in a form it treats as
     * the same. It refuses such a copy, which used to surface as a 500.
     */
    private function apiCopiesStoredRecord(int $zoneId, string $name, string $type, string $content, int $prio): bool
    {
        if (!$this->backendProvider->isApiBackend()) {
            return false;
        }
        // One RRset, not the whole zone (#1812)
        foreach ($this->backendProvider->getRecordsByName($zoneId, strtolower($name), $type) as $record) {
            if (ApiDnsBackendProvider::sameStoredRecord($type, $content, $prio, (string)($record['content'] ?? ''), (int)($record['prio'] ?? 0))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Insert a validated record directly into the database (API-specific method)
     *
     * @param int $zoneId Zone ID
     * @param string $name Record name (already normalized)
     * @param string $type Record type
     * @param string $content Record content (already validated)
     * @param int $ttl TTL value
     * @param int $priority Priority value
     * @param int $disabled Disabled flag (0 = enabled, 1 = disabled)
     * @return int|string|null The new record ID, or null on failure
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

    /**
     * Update SOA serial for a zone
     *
     * Delegates to SOARecordManager which handles all edge cases:
     * - 100+ changes per day (increments date instead of breaking)
     * - Non-date based serials (simple increment)
     * - Future-dated serials (preserved)
     * - Overflow protection at 1979999999
     *
     * @param int $zoneId Zone ID
     * @return void
     */
    private function updateSOASerial(int $zoneId): void
    {
        $this->soaRecordManager->updateSOASerial($zoneId);
    }

    /**
     * Strip quotes from single-string TXT records for V2 API responses
     *
     * V2 API automatically quotes TXT records on creation, but strips quotes when reading
     * to provide a clean API experience. Multi-string TXT records (e.g., "part1" "part2")
     * are preserved as-is since they represent long values split across multiple strings.
     *
     * @param string $content The TXT record content from database
     * @param string $type The record type
     * @return string The formatted content (quotes stripped for single-string TXT records)
     */
    private function stripTxtQuotes(string $content, string $type): string
    {
        if ($type !== 'TXT') {
            return $content;
        }

        $content = trim($content);
        $isMultiString = strpos($content, '" "') !== false;

        // Only strip quotes for single-string TXT records
        if (!$isMultiString && str_starts_with($content, '"') && str_ends_with($content, '"') && strlen($content) > 1) {
            return substr($content, 1, -1);
        }

        return $content;
    }

    /**
     * Whether a record fetched by id belongs to the zone addressed in the path. A zone
     * moved from SQL to API backend mode can be addressed by its zones row id while its
     * records carry the canonical id, so the zone's own canonical id (resolved by name,
     * the way the record lookup resolves it) also matches.
     *
     * @param array<string, mixed> $record
     */
    private function recordBelongsToZone(array $record, int $zoneId, ?string $zoneName): bool
    {
        $recordZoneId = (int)($record['domain_id'] ?? 0);
        if ($recordZoneId === $zoneId) {
            return true;
        }
        $zoneName ??= $this->zoneRepository->getZoneById($zoneId)['name'] ?? null;
        if ($recordZoneId <= 0 || $zoneName === null || $zoneName === '') {
            return false;
        }

        return $recordZoneId === $this->backendProvider->getZoneIdByName($zoneName);
    }
}
