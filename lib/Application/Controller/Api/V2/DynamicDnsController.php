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
use Poweradmin\Application\Service\Record\DynamicDnsRequestFactory;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\User;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Service\Dns\DynamicDnsUpdateService;
use Poweradmin\Domain\Service\Dns\DynamicDnsValidationService;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * POST /api/v2/dynamic-dns: updates the A/AAAA records of a hostname in a zone the caller owns.
 */
class DynamicDnsController extends PublicApiController
{
    private DynamicDnsUpdateService $updateService;
    private DynamicDnsValidationService $validationService;
    private ApiPermissionService $apiPermissionService;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $config = $this->config;
        $backendProvider = $this->services()->dnsBackendProvider();
        $repository = $this->services()->repositoryFactory($backendProvider)->createDynamicDnsRepository($this->services()->soaRecordManager());

        $this->validationService = new DynamicDnsValidationService($config);
        $this->apiPermissionService = $this->services()->apiPermissionService();
        $this->updateService = DynamicDnsRequestFactory::createUpdateService(
            $this->db,
            $config,
            $repository,
            $this->apiPermissionService->permissions(),
            $this->services()->auditService(),
            $this->services()->zoneCacheFlusher(),
            $this->services()->postWriteZoneRectifier()
        );
    }

    public function run(): void
    {
        $response = match ($this->request->getMethod()) {
            'POST' => $this->updateRecord(),
            default => $this->methodNotAllowed(['POST']),
        };

        $this->sendAndHalt($response);
    }

    // A dynamic DNS update is an upsert that may create and/or update records, so
    // the key must permit both operations (the POST method alone is not enough).
    protected function requiredApiKeyOperations(): array
    {
        return [ApiKeyScope::OP_CREATE, ApiKeyScope::OP_UPDATE];
    }

    #[OA\Post(
        path: '/v2/dynamic-dns',
        operationId: 'v2DynamicDnsUpdate',
        summary: 'Update A/AAAA records via dynamic DNS',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['dynamic-dns']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['hostname'],
            properties: [
                new OA\Property(property: 'hostname', type: 'string', example: 'host.example.com'),
                new OA\Property(property: 'ipv4', description: 'IPv4 address, or comma-separated list', type: 'string', example: '192.0.2.1'),
                new OA\Property(property: 'ipv6', description: 'IPv6 address, or comma-separated list', type: 'string', example: '2001:db8::1'),
                new OA\Property(property: 'dualstack', description: 'When true, clears the opposite address family if no value is supplied for it', type: 'boolean', example: false),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Dynamic DNS record updated or already current',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Dynamic DNS record updated'),
                new OA\Property(
                    property: 'data',
                    properties: [
                        new OA\Property(property: 'hostname', type: 'string', example: 'host.example.com'),
                        new OA\Property(property: 'zone_id', type: 'integer', example: 3),
                        new OA\Property(property: 'applied_ipv4', type: 'array', items: new OA\Items(type: 'string')),
                        new OA\Property(property: 'applied_ipv6', type: 'array', items: new OA\Items(type: 'string')),
                        new OA\Property(property: 'changed', type: 'boolean', example: true),
                    ],
                    type: 'object'
                ),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid hostname or IP payload')]
    #[OA\Response(response: 403, description: 'User lacks DDNS permission, the API key cannot access the zone or lacks the delete operation for a sync that removes records, or the zone is read-only')]
    #[OA\Response(response: 404, description: 'No owned zone contains this hostname')]
    #[OA\Response(response: 409, description: 'No matching records exist to update')]
    private function updateRecord(): JsonResponse
    {
        if (!$this->userCanUseDdns($this->getAuthenticatedUserId())) {
            return $this->returnApiError('User does not have permission to update dynamic DNS records', 403);
        }

        // The operation scope (create+update) is enforced centrally via
        // requiredApiKeyOperations(); the zone scope and delete for removals are applied below.
        $scope = $this->getApiKeyScope();

        $payload = $this->getJsonInput();
        if (!is_array($payload)) {
            return $this->returnApiError('Request body must be a JSON object or form data', 400);
        }

        $rawHostname = (string)($payload['hostname'] ?? '');
        $rawIpv4 = (string)($payload['ipv4'] ?? '');
        $rawIpv6 = (string)($payload['ipv6'] ?? '');
        // filter_var handles 0/1, true/false, "true"/"false", "yes"/"no" consistently.
        // A bare (bool) cast would treat the string "false" as true.
        $dualstack = filter_var($payload['dualstack'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($rawHostname === '' || ($rawIpv4 === '' && $rawIpv6 === '' && !$dualstack)) {
            return $this->returnApiError('hostname and at least one of ipv4 or ipv6 are required', 400);
        }

        try {
            // Lowercased like the legacy dynamic_update.php path, so a differently cased update finds the existing records
            $hostname = $this->validationService->createValidatedHostname(strtolower(str_ends_with($rawHostname, '.') ? substr($rawHostname, 0, -1) : $rawHostname));
            $ipList = $this->validationService->createValidatedIpList($rawIpv4, $rawIpv6);
        } catch (\InvalidArgumentException $e) {
            return $this->returnApiError($e->getMessage(), 400);
        }

        if (
            (($dualstack || $ipList->hasIpv4Addresses()) && !$scope->isRecordAllowed($hostname->getValue(), 'A', null))
            || (($dualstack || $ipList->hasIpv6Addresses()) && !$scope->isRecordAllowed($hostname->getValue(), 'AAAA', null))
        ) {
            return $this->recordScopeDenied();
        }

        // The User entity is only used downstream to look up owned zones by ID, so the
        // password/LDAP fields are intentionally blank.
        $user = new User($this->getAuthenticatedUserId(), '', false);

        $result = $this->updateService->applyForUser(
            $user,
            $this->getAuthenticatedUsername(),
            $hostname,
            $ipList,
            $dualstack,
            $scope->getZoneIds(),
            $scope->isOperationTypeAllowed(ApiKeyScope::OP_DELETE)
        );

        return match ($result['status']) {
            'good' => $this->returnApiResponse([
                'hostname' => $hostname->getValue(),
                'zone_id' => $result['zone_id'],
                'applied_ipv4' => $result['applied_ipv4'],
                'applied_ipv6' => $result['applied_ipv6'],
                'changed' => $result['changed'],
            ], true, $result['changed'] ? 'Dynamic DNS record updated' : 'Records already match supplied addresses'),
            'forbidden' => $this->returnApiError('Forbidden: this API key does not have access to the requested zone', 403),
            'nohost' => $this->returnApiError('Hostname is not contained in any zone the user owns', 404),
            'readonly' => $this->returnApiError('Records in Secondary and Consumer zones are read-only; they replicate from a primary', 403),
            'approval' => $this->returnApiError(self::CHANGE_REQUEST_REQUIRED, 403),
            'cname' => $this->returnApiError('The hostname holds a CNAME record, which cannot coexist with address records', 409),
            'nodelete' => $this->returnApiError('Forbidden: this API key is not permitted to perform the delete operation', 403),
            '!yours' => $this->returnApiError('Update did not produce any change and no matching records exist', 409),
            default => $this->returnApiError('Failed to apply dynamic DNS update', 500),
        };
    }

    private function userCanUseDdns(int $userId): bool
    {
        // DDNS operates only on zones the caller owns, so require an own-zone edit grant.
        return $this->apiPermissionService->userHasPermission($userId, Permission::PERM_ZONE_CONTENT_EDIT_OWN)
            || $this->apiPermissionService->userHasPermission($userId, Permission::PERM_ZONE_CONTENT_EDIT_OWN_AS_CLIENT);
    }

    protected function acceptsRecordRestrictedKey(): bool
    {
        return true;
    }
}
