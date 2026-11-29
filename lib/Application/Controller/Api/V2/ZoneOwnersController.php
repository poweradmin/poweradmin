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
 * RESTful API v2 controller for zone owner operations
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2026 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller\Api\V2;

use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Service\AuditService;
use Poweradmin\Domain\Service\ApiPermissionService;
use Poweradmin\Domain\Service\ZoneOwnershipModeService;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Repository\UserRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;
use Exception;

class ZoneOwnersController extends PublicApiController
{
    private ZoneRepositoryInterface $zoneRepository;
    private UserRepository $userRepository;
    private ApiPermissionService $apiPermissionService;
    private AuditService $auditService;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $this->zoneRepository = $this->createZoneRepository();
        $this->userRepository = $this->createUserRepository();
        $this->apiPermissionService = new ApiPermissionService($this->db);
        $this->auditService = new AuditService($this->db);
    }

    /**
     * Zone name for the audit entry; the mutation paths only check the id exists.
     */
    private function auditZoneName(int $zoneId): string
    {
        return $this->createDomainRepository()->getDomainNameById($zoneId) ?? '';
    }

    // Adding or removing an owner changes who may edit an existing zone,
    // so it needs update rights; removing also needs delete.
    protected function requiredApiKeyOperations(): array
    {
        return match (strtoupper($this->request->getMethod())) {
            'GET', 'HEAD' => [ApiKeyScope::OP_VIEW],
            'DELETE' => [ApiKeyScope::OP_UPDATE, ApiKeyScope::OP_DELETE],
            default => [ApiKeyScope::OP_UPDATE],
        };
    }

    /**
     * Handle zone owner-related requests
     */
    public function run(): void
    {
        $method = $this->request->getMethod();

        $response = match ($method) {
            'GET' => $this->listOwners(),
            'POST' => $this->addOwner(),
            'DELETE' => $this->removeOwner(),
            default => $this->returnApiError('Method not allowed', 405),
        };

        $response->send();
        exit;
    }

    /**
     * List zone owners
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Get(
        path: '/v2/zones/{id}/owners',
        operationId: 'v2ListZoneOwners',
        description: 'Retrieves a list of owners for a zone',
        summary: 'List zone owners',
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
        description: 'Owners retrieved successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Owners retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    type: 'object',
                    properties: [
                        new OA\Property(
                            property: 'owners',
                            type: 'array',
                            items: new OA\Items(
                                properties: [
                                    new OA\Property(property: 'user_id', type: 'integer', example: 1),
                                    new OA\Property(property: 'username', type: 'string', example: 'admin'),
                                    new OA\Property(property: 'fullname', type: 'string', example: 'Administrator'),
                                ],
                                type: 'object'
                            )
                        )
                    ]
                )
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(response: 404, description: 'Zone not found')]
    private function listOwners(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        if (!$this->zoneRepository->zoneExists($zoneId)) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canViewZoneOwnership($this->authenticatedUserId, $zoneId)) {
            return $this->returnApiError('You do not have permission to view zone owners', 403);
        }

        try {
            $owners = $this->zoneRepository->getZoneOwners($zoneId);

            $ownersData = array_map(fn($o) => [
                'user_id' => $o['id'],
                'username' => $o['username'],
                'fullname' => $o['fullname'],
            ], $owners);

            return $this->returnApiResponse(['owners' => $ownersData], true, 'Owners retrieved successfully');
        } catch (Exception $e) {
            return $this->returnApiError($e->getMessage(), 500);
        }
    }

    /**
     * Add owner(s) to zone
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Post(
        path: '/v2/zones/{id}/owners',
        operationId: 'v2AddZoneOwner',
        description: 'Adds one or more users as owners of a zone. Use user_id for a single user or user_ids for batch adding.',
        summary: 'Add owner(s) to zone',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'user_id', type: 'integer', example: 5, description: 'Single user ID to add'),
                    new OA\Property(
                        property: 'user_ids',
                        type: 'array',
                        items: new OA\Items(type: 'integer'),
                        example: [5, 6, 7],
                        description: 'List of user IDs to add (batch)'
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
            )
        ]
    )]
    #[OA\Response(
        response: 201,
        description: 'Owner(s) added successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Owners added successfully'),
                new OA\Property(
                    property: 'data',
                    properties: [
                        new OA\Property(property: 'added', type: 'array', items: new OA\Items(type: 'integer'), example: [5, 6]),
                        new OA\Property(property: 'skipped', type: 'array', items: new OA\Items(type: 'integer'), example: [7]),
                        new OA\Property(property: 'not_found', type: 'array', items: new OA\Items(type: 'integer'), example: []),
                    ],
                    type: 'object',
                    nullable: true
                )
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 200, description: 'Batch processed but no owners were added (all skipped or not found)')]
    #[OA\Response(response: 400, description: 'Invalid input')]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(response: 404, description: 'Zone not found')]
    #[OA\Response(response: 409, description: 'User is already an owner of this zone (single mode only), or the zone ID is shared with another zone')]
    #[OA\Response(response: 500, description: 'Failed to add owner due to a server error')]
    private function addOwner(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        if (!$this->zoneRepository->zoneExists($zoneId)) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canEditZoneMeta($this->authenticatedUserId, $zoneId)) {
            return $this->returnApiError('You do not have permission to edit zone ownership', 403);
        }

        $ownershipMode = new ZoneOwnershipModeService($this->config);
        if (!$ownershipMode->isUserOwnerAllowed()) {
            return $this->returnApiError(
                'User-owner assignment is disabled by the current zone ownership mode (groups_only).',
                400
            );
        }

        try {
            if ($this->zoneRepository->isSharedZoneId($zoneId)) {
                return $this->returnApiError('Owners cannot be added to this zone: its ID is shared with another zone', 409);
            }

            $data = json_decode($this->request->getContent(), true);

            // Batch mode: user_ids array
            if (!empty($data['user_ids']) && is_array($data['user_ids'])) {
                return $this->addOwnersBatch($zoneId, $data['user_ids']);
            }

            // Single mode: user_id
            if (empty($data['user_id'])) {
                return $this->returnApiError('Missing required field: user_id or user_ids', 400);
            }

            // Reject a non-scalar user_id; (int) would silently coerce an array to 1.
            $userId = $this->inputInt($data, 'user_id');
            if ($userId === null || $userId <= 0) {
                return $this->returnApiError('Invalid user_id', 400);
            }

            if (!$this->apiPermissionService->canAssignZoneOwner($this->authenticatedUserId, $userId)) {
                return $this->returnApiError('You do not have permission to edit zone ownership', 403);
            }

            if ($this->userRepository->getUserById($userId) === null) {
                return $this->returnApiError('User not found', 404);
            }

            if ($this->zoneRepository->isUserZoneOwner($zoneId, $userId)) {
                return $this->returnApiError('User is already an owner of this zone', 409);
            }

            $this->zoneRepository->addOwnerToZone($zoneId, $userId);
            $this->auditService->logZoneOwnerAdd($zoneId, $this->auditZoneName($zoneId), $userId);

            return $this->returnApiResponse(null, true, 'Owner added successfully', 201);
        } catch (Exception $e) {
            // A throw here is a repository/DB failure, not bad input - mirror removeOwner()'s 500.
            return $this->returnApiError($e->getMessage(), 500);
        }
    }

    /**
     * Add multiple owners to a zone in batch
     *
     * @param int $zoneId Zone ID
     * @param array<int|string> $userIds Array of user IDs
     * @return JsonResponse The JSON response
     */
    private function addOwnersBatch(int $zoneId, array $userIds): JsonResponse
    {
        foreach ($userIds as $uid) {
            if (is_numeric($uid) && !$this->apiPermissionService->canAssignZoneOwner($this->authenticatedUserId, (int)$uid)) {
                return $this->returnApiError('You do not have permission to edit zone ownership', 403);
            }
        }

        $added = [];
        $skipped = [];
        $notFound = [];
        $zoneName = $this->auditZoneName($zoneId);

        foreach ($userIds as $uid) {
            // Skip non-numeric ids; (int) would coerce an array/garbage value to 1.
            if (!is_numeric($uid)) {
                continue;
            }
            $userId = (int)$uid;

            if ($this->userRepository->getUserById($userId) === null) {
                $notFound[] = $userId;
                continue;
            }

            if ($this->zoneRepository->isUserZoneOwner($zoneId, $userId)) {
                $skipped[] = $userId;
                continue;
            }

            $this->zoneRepository->addOwnerToZone($zoneId, $userId);
            $this->auditService->logZoneOwnerAdd($zoneId, $zoneName, $userId);
            $added[] = $userId;
        }

        $message = count($added) . ' owner(s) added';
        if (!empty($skipped)) {
            $message .= ', ' . count($skipped) . ' already assigned';
        }
        if (!empty($notFound)) {
            $message .= ', ' . count($notFound) . ' not found';
        }

        // 201 only when something was actually created; a batch that added nothing is a plain 200.
        return $this->returnApiResponse(
            ['added' => $added, 'skipped' => $skipped, 'not_found' => $notFound],
            true,
            $message,
            empty($added) ? 200 : 201
        );
    }

    /**
     * Remove owner from zone
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Delete(
        path: '/v2/zones/{id}/owners/{user_id}',
        operationId: 'v2RemoveZoneOwner',
        description: 'Removes a user from zone ownership',
        summary: 'Remove owner from zone',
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
                name: 'user_id',
                description: 'User ID to remove',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Owner removed successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Owner removed successfully'),
                new OA\Property(property: 'data', type: 'object', nullable: true)
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(response: 404, description: 'Zone or owner not found')]
    private function removeOwner(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        if (!$this->zoneRepository->zoneExists($zoneId)) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canEditZoneMeta($this->authenticatedUserId, $zoneId)) {
            return $this->returnApiError('You do not have permission to edit zone ownership', 403);
        }

        try {
            $userId = (int)($this->pathParameters['user_id'] ?? 0);

            if ($userId === 0) {
                return $this->returnApiError('Invalid user_id', 400);
            }

            if ($this->zoneRepository->isUserZoneOwner($zoneId, $userId)) {
                $remainingOwners = count($this->zoneRepository->getZoneOwners($zoneId));
                $zoneGroupRepo = $this->createZoneGroupRepository();
                // Group grants on a shared zone id are not honoured, so they keep no one in charge
                $remainingGroups = $this->zoneRepository->isSharedZoneId($zoneId) ? 0 : count($zoneGroupRepo->findByDomainId($zoneId));
                $wouldRemoveLast = $remainingOwners <= 1;
                $ownershipMode = new ZoneOwnershipModeService($this->config);

                if ($wouldRemoveLast && $remainingGroups === 0) {
                    if ($ownershipMode->isUserOwnerAllowed() && $ownershipMode->isGroupOwnerAllowed()) {
                        $hint = 'Add another owner or a group first.';
                    } elseif ($ownershipMode->isUserOwnerAllowed()) {
                        $hint = 'Add another user owner first (zone ownership mode is users_only).';
                    } else {
                        $hint = 'Add a group first (zone ownership mode is groups_only).';
                    }
                    return $this->returnApiError(
                        'Cannot remove the last owner: this would leave the zone with no ownership. ' . $hint,
                        400
                    );
                }
                // users_only requires at least one user owner regardless of legacy groups.
                if ($wouldRemoveLast && !$ownershipMode->isGroupOwnerAllowed()) {
                    return $this->returnApiError(
                        'Cannot remove the last user owner: zone ownership mode is users_only and requires at least one user owner. Add another user owner first.',
                        400
                    );
                }
                // groups_only requires at least one group: refuse to remove any
                // user owner from a zone that has zero groups (legacy state)
                // until a group is added to bring the zone into compliance.
                if (!$ownershipMode->isUserOwnerAllowed() && $remainingGroups === 0) {
                    return $this->returnApiError(
                        'Cannot remove user owner: zone ownership mode is groups_only and the zone has no group owners. Add a group first.',
                        400
                    );
                }
            }

            $success = $this->zoneRepository->removeOwnerFromZone($zoneId, $userId);

            if (!$success) {
                return $this->returnApiError('Owner not found for this zone', 404);
            }

            $this->auditService->logZoneOwnerRemove($zoneId, $this->auditZoneName($zoneId), $userId);

            return $this->returnApiResponse(null, true, 'Owner removed successfully');
        } catch (Exception $e) {
            return $this->returnApiError($e->getMessage(), 500);
        }
    }
}
