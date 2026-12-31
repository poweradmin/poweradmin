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

use DateTime;
use DateTimeZone;
use JsonException;
use OpenApi\Attributes as OA;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Http\RefusalStatus;
use Poweradmin\Domain\Model\ApiKey;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Service\Auth\ApiKeyLifecycleService;
use Poweradmin\Domain\Service\Auth\ApiKeyWriteResult;
use Poweradmin\Domain\Service\Validation\Refusal;
use Symfony\Component\HttpFoundation\JsonResponse;
use stdClass;
use Throwable;

/** API key provisioning and revocation without exposing existing credentials. */
#[OA\Schema(
    schema: 'ApiKeyMetadata',
    type: 'object',
    required: ['id', 'name', 'owner_id', 'created_at', 'last_used_at', 'expires_at', 'disabled', 'read_only', 'allowed_operations', 'zone_ids', 'permission_template_id', 'status'],
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'owner_id', type: 'integer', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'last_used_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'disabled', type: 'boolean'),
        new OA\Property(property: 'read_only', type: 'boolean'),
        new OA\Property(property: 'allowed_operations', type: 'array', items: new OA\Items(type: 'string', enum: ['view', 'create', 'update', 'delete']), nullable: true),
        new OA\Property(property: 'zone_ids', type: 'array', items: new OA\Items(type: 'integer')),
        new OA\Property(property: 'permission_template_id', type: 'integer', nullable: true),
        new OA\Property(property: 'status', type: 'string', enum: ['active', 'disabled', 'expired']),
    ]
)]
final class ApiKeysController extends PublicApiController
{
    protected function acceptsPermissionTemplateKey(): bool
    {
        return true;
    }

    protected function acceptsZoneRestrictedKey(): bool
    {
        return true;
    }

    /** Record-restricted credentials must not issue or modify credentials. */
    protected function acceptsRecordRestrictedKey(): bool
    {
        return false;
    }

    /** Key provisioning is not a DNS record mutation. */
    protected function mutatesZoneSettings(): bool
    {
        return true;
    }

    public function run(): void
    {
        try {
            $response = $this->dispatch();
        } catch (Throwable $e) {
            $response = $this->handleException($e, self::class, 'API key operation failed');
        }
        $response->headers->set('Cache-Control', 'no-store');
        $this->sendAndHalt($response);
    }

    private function dispatch(): JsonResponse
    {
        $callerId = $this->services()->apiKeyAuthenticationMiddleware()->getAuthenticatedApiKeyId($this->request);
        if ($this->authenticatedByApiKey() && $callerId === null) {
            return $this->returnApiError('Unable to verify API key identity', 403);
        }
        $service = new ApiKeyLifecycleService(
            $this->services()->apiKeyService(),
            $this->services()->permissionService(),
            $this->services()->zoneRepository(),
            $this->services()->actor()
        );
        $id = isset($this->pathParameters['id']) ? (int)$this->pathParameters['id'] : null;
        if ($id !== null && ($id < 1 || $id > 2147483647)) {
            return $this->returnApiError('Invalid API key ID', 400);
        }

        return match ($this->request->getMethod()) {
            'GET' => $id === null ? $this->listKeys($service, $callerId) : $this->result($service->get($id, $callerId)),
            'POST' => $this->create($service, $callerId),
            'PATCH' => $id !== null ? $this->update($service, $id, $callerId) : $this->methodNotAllowed(['GET', 'POST']),
            'DELETE' => $id !== null ? $this->revoke($service, $id, $callerId) : $this->methodNotAllowed(['GET', 'POST']),
            default => $this->methodNotAllowed($id === null ? ['GET', 'POST'] : ['GET', 'PATCH', 'DELETE']),
        };
    }

    #[OA\Get(
        path: '/v2/api-keys',
        operationId: 'v2ListApiKeys',
        summary: 'List manageable API keys',
        description: 'Existing secrets and hashes are never returned.',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['api-keys'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'List of API key metadata',
                content: new OA\JsonContent(type: 'object', properties: [
                    new OA\Property(property: 'success', type: 'boolean'),
                    new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ApiKeyMetadata')),
                ])
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Insufficient permissions'),
        ]
    )]
    private function listKeys(ApiKeyLifecycleService $service, ?int $callerId): JsonResponse
    {
        $keys = $service->list($callerId);
        return $keys === null ? $this->returnApiError('Forbidden', 403) : $this->returnApiResponse(array_map(self::metadata(...), $keys));
    }

    #[OA\Post(
        path: '/v2/api-keys',
        operationId: 'v2CreateApiKey',
        summary: 'Provision an API key',
        description: 'Omitted restrictions inherit the calling key. Only an unrestricted administrator may select a different owner. The secret is returned exactly once.',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['api-keys'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', required: ['name'], properties: [
            new OA\Property(property: 'name', type: 'string', maxLength: 255),
            new OA\Property(property: 'owner_id', type: 'integer', minimum: 1),
            new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', nullable: true),
            new OA\Property(property: 'read_only', type: 'boolean'),
            new OA\Property(property: 'allowed_operations', type: 'array', items: new OA\Items(type: 'string', enum: ['view', 'create', 'update', 'delete']), nullable: true),
            new OA\Property(property: 'zone_ids', type: 'array', items: new OA\Items(type: 'integer', minimum: 1)),
            new OA\Property(property: 'permission_template_id', type: 'integer', minimum: 1, nullable: true),
        ])),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Created; includes the one-time secret_key',
                content: new OA\JsonContent(type: 'object', properties: [
                    new OA\Property(property: 'success', type: 'boolean'),
                    new OA\Property(property: 'data', allOf: [
                        new OA\Schema(ref: '#/components/schemas/ApiKeyMetadata'),
                        new OA\Schema(type: 'object', required: ['secret_key'], properties: [new OA\Property(property: 'secret_key', type: 'string')]),
                    ]),
                ])
            ),
            new OA\Response(response: 400, description: 'Invalid input'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Scope or permission violation'),
            new OA\Response(response: 404, description: 'Owner not found'),
            new OA\Response(response: 409, description: 'Key limit reached'),
        ]
    )]
    private function create(ApiKeyLifecycleService $service, ?int $callerId): JsonResponse
    {
        $input = $this->input(true);
        if ($input === null) {
            return $this->returnApiError('Invalid API key payload', 400);
        }
        $result = $service->create($input, $callerId);
        $this->audit($result, 'create');
        return $this->result($result, true);
    }

    #[OA\Patch(
        path: '/v2/api-keys/{id}',
        operationId: 'v2UpdateApiKey',
        summary: 'Narrow or disable an API key',
        description: 'Omitted fields are unchanged. Existing scopes cannot be widened, owners cannot change and disabled keys cannot be re-enabled.',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['api-keys'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer', minimum: 1))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', properties: [
            new OA\Property(property: 'name', type: 'string', maxLength: 255),
            new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', nullable: true),
            new OA\Property(property: 'disabled', type: 'boolean'),
            new OA\Property(property: 'read_only', type: 'boolean'),
            new OA\Property(property: 'allowed_operations', type: 'array', items: new OA\Items(type: 'string', enum: ['view', 'create', 'update', 'delete']), nullable: true),
            new OA\Property(property: 'zone_ids', type: 'array', items: new OA\Items(type: 'integer', minimum: 1)),
            new OA\Property(property: 'permission_template_id', type: 'integer', minimum: 1, nullable: true),
        ])),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Updated API key metadata',
                content: new OA\JsonContent(type: 'object', properties: [
                    new OA\Property(property: 'success', type: 'boolean'),
                    new OA\Property(property: 'data', ref: '#/components/schemas/ApiKeyMetadata'),
                ])
            ),
            new OA\Response(response: 400, description: 'Invalid input'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Scope or permission violation'),
            new OA\Response(response: 404, description: 'Key not found'),
        ]
    )]
    private function update(ApiKeyLifecycleService $service, int $id, ?int $callerId): JsonResponse
    {
        $input = $this->input(false);
        if ($input === null) {
            return $this->returnApiError('Invalid API key payload', 400);
        }
        $result = $service->update($id, $input, $callerId);
        $this->audit($result, 'update');
        return $this->result($result);
    }

    #[OA\Delete(
        path: '/v2/api-keys/{id}',
        operationId: 'v2RevokeApiKey',
        summary: 'Revoke an API key',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['api-keys'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer', minimum: 1))],
        responses: [
            new OA\Response(response: 204, description: 'Revoked'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Insufficient permissions'),
            new OA\Response(response: 404, description: 'Key not found'),
        ]
    )]
    private function revoke(ApiKeyLifecycleService $service, int $id, ?int $callerId): JsonResponse
    {
        $result = $service->revoke($id, $callerId);
        $this->audit($result, 'delete');
        return $result->success ? $this->returnApiResponse(null, status: 204) : $this->result($result);
    }

    #[OA\Get(
        path: '/v2/api-keys/{id}',
        operationId: 'v2GetApiKey',
        summary: 'Get API key metadata',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['api-keys'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer', minimum: 1))],
        responses: [
            new OA\Response(
                response: 200,
                description: 'API key metadata without secret',
                content: new OA\JsonContent(type: 'object', properties: [
                    new OA\Property(property: 'success', type: 'boolean'),
                    new OA\Property(property: 'data', ref: '#/components/schemas/ApiKeyMetadata'),
                ])
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Insufficient permissions'),
            new OA\Response(response: 404, description: 'Key not found'),
        ]
    )]
    private function result(ApiKeyWriteResult $result, bool $created = false): JsonResponse
    {
        if (!$result->success || $result->key === null) {
            return $this->returnApiError($result->message ?? 'API key operation failed', RefusalStatus::of($result->refusal ?? Refusal::BACKEND_FAILURE));
        }
        $data = self::metadata($result->key);
        if ($created) {
            $data['secret_key'] = $result->key->getSecretKey();
        }
        return $this->returnApiResponse($data, status: $created ? 201 : 200);
    }

    private static function metadata(ApiKey $key): array
    {
        return [
            'id' => $key->getId(),
            'name' => $key->getName(),
            'owner_id' => $key->getCreatedBy(),
            'created_at' => $key->getCreatedAt()->format(DATE_ATOM),
            'last_used_at' => $key->getLastUsedAt()?->format(DATE_ATOM),
            'expires_at' => $key->getExpiresAt()?->format(DATE_ATOM),
            'disabled' => $key->isDisabled(),
            'read_only' => $key->isReadonly(),
            'allowed_operations' => $key->getAllowedOperations(),
            'zone_ids' => $key->getZoneIds() ?? [],
            'permission_template_id' => $key->getPermissionTemplateId(),
            'status' => $key->status()->value,
        ];
    }

    private function audit(ApiKeyWriteResult $result, string $operation): void
    {
        $key = $result->key;
        if (!$result->success || $key === null) {
            return;
        }
        try {
            $audit = $this->services()->auditService();
            match ($operation) {
                'create' => $audit->logApiKeyCreate((int)$key->getId(), $key->getName()),
                'update' => $audit->logApiKeyEdit((int)$key->getId(), $key->getName(), ['owner_id' => $key->getCreatedBy()]),
                'delete' => $audit->logApiKeyDelete((int)$key->getId(), $key->getName()),
                default => null,
            };
        } catch (Throwable) {
            // The write already committed. Do not lose the one-time credential or invite a retry.
            error_log('API key audit event failed');
        }
    }

    private function input(bool $create): ?array
    {
        try {
            $body = json_decode($this->request->getContent(), false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!$body instanceof stdClass) {
            return null;
        }
        $input = get_object_vars($body);
        $fields = ['name', 'expires_at', 'read_only', 'allowed_operations', 'zone_ids', 'permission_template_id', $create ? 'owner_id' : 'disabled'];
        if ($input === [] || array_diff(array_keys($input), $fields) !== [] || ($create && !isset($input['name']))) {
            return null;
        }
        foreach ($input as $field => $value) {
            switch ($field) {
                case 'name':
                    if (!is_string($value) || trim($value) === '' || mb_strlen($value) > 255 || preg_match('/[[:cntrl:]]/u', $value)) {
                        return null;
                    }
                    $input[$field] = trim($value);
                    break;
                case 'owner_id':
                case 'permission_template_id':
                    if (!($field === 'permission_template_id' && $value === null) && !self::positiveId($value)) {
                        return null;
                    }
                    break;
                case 'read_only':
                case 'disabled':
                    if (!is_bool($value)) {
                        return null;
                    }
                    break;
                case 'allowed_operations':
                    if ($value !== null && (!is_array($value) || array_filter($value, static fn($op): bool => !is_string($op) || !in_array($op, ApiKeyScope::OPERATIONS, true)) !== [])) {
                        return null;
                    }
                    $input[$field] = $value === null || $value === [] ? null : array_values(array_unique($value));
                    break;
                case 'zone_ids':
                    if (!is_array($value) || array_filter($value, static fn($id): bool => !self::positiveId($id)) !== []) {
                        return null;
                    }
                    $input[$field] = array_values(array_unique($value));
                    break;
                case 'expires_at':
                    if ($value !== null) {
                        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value)) {
                            return null;
                        }
                        $date = DateTime::createFromFormat(DATE_ATOM, $value);
                        $errors = DateTime::getLastErrors() ?: ['warning_count' => 0, 'error_count' => 0];
                        if ($date === false || ($errors['warning_count'] > 0 || $errors['error_count'] > 0) || ($create && $date <= new DateTime())) {
                            return null;
                        }
                        $input[$field] = $date->setTimezone(new DateTimeZone(date_default_timezone_get()));
                    }
                    break;
            }
        }
        return $input;
    }

    private static function positiveId(mixed $value): bool
    {
        return is_int($value) && $value > 0 && $value <= 2147483647;
    }
}
