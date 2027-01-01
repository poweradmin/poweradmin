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
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Application\Http\RefusalStatus;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Service\Zone\ZoneOwnershipModeService;
use Poweradmin\Domain\Service\Zone\ZoneOwnershipRefusal;
use Poweradmin\Domain\Service\Validation\Refusal;
use Poweradmin\Domain\Service\Zone\ZoneLimitBreach;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneOwnershipRepositoryInterface;
use Poweradmin\Domain\Repository\UserLookupInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;
use Exception;

/**
 * /api/v2/zones/{id}/owners: lists, adds and removes the users who own a zone.
 */
#[OA\Schema(
    schema: 'OwnerBatch',
    required: ['success', 'data'],
    properties: [
        new OA\Property(property: 'success', description: 'Whether the operation succeeded', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Owners added successfully'),
        new OA\Property(
            property: 'data',
            required: ['added', 'skipped', 'not_found', 'over_limit', 'failed'],
            properties: [
                new OA\Property(property: 'added', type: 'array', items: new OA\Items(type: 'integer'), example: [5, 6]),
                new OA\Property(property: 'skipped', type: 'array', items: new OA\Items(type: 'integer'), example: [7]),
                new OA\Property(property: 'not_found', type: 'array', items: new OA\Items(type: 'integer'), example: []),
                new OA\Property(property: 'over_limit', type: 'array', items: new OA\Items(type: 'integer'), example: [], description: 'Users not added because they own as many zones as their zone limit allows'),
                new OA\Property(property: 'failed', type: 'array', items: new OA\Items(type: 'integer'), example: [], description: 'Users the write failed for; the others in the batch are unaffected'),
            ],
            type: 'object',
            nullable: true
        )
    ],
    type: 'object'
)]
class ZoneOwnersController extends PublicApiController
{
    private ZoneOwnershipRepositoryInterface $zoneRepository;
    private DomainRepositoryInterface $domainRepository;
    private UserLookupInterface $userRepository;
    private ApiPermissionService $apiPermissionService;
    private AuditService $auditService;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $this->zoneRepository = $this->services()->zoneRepository();
        $this->domainRepository = $this->services()->domainRepository();
        $this->userRepository = $this->services()->userRepository();
        $this->apiPermissionService = $this->services()->apiPermissionService();
        $this->auditService = $this->services()->auditService();
    }

    /**
     * Zone name for the audit entry; the mutation paths only check the id exists.
     */
    private function auditZoneName(int $zoneId): string
    {
        return $this->domainRepository->getDomainNameById($zoneId) ?? '';
    }

    /**
     * The contract wording for a refused owner removal; the hint names the kind
     * of owner the ownership mode still accepts.
     */
    private static function refusalMessage(ZoneOwnershipRefusal $refusal): string
    {
        return match ($refusal->code) {
            ZoneOwnershipRefusal::LAST_USER_OWNER_USERS_ONLY => 'Cannot remove the last user owner: zone ownership mode is users_only and requires at least one user owner. Add another user owner first.',
            ZoneOwnershipRefusal::GROUPS_ONLY_NO_GROUPS => 'Cannot remove user owner: zone ownership mode is groups_only and the zone has no group owners. Add a group first.',
            default => 'Cannot remove the last owner: this would leave the zone with no ownership. ' . match ($refusal->mode) {
                ZoneOwnershipModeService::MODE_USERS_ONLY => 'Add another user owner first (zone ownership mode is users_only).',
                ZoneOwnershipModeService::MODE_GROUPS_ONLY => 'Add a group first (zone ownership mode is groups_only).',
                default => 'Add another owner or a group first.',
            },
        };
    }

    // Adding or removing an owner or a group assignment changes who may edit an existing zone,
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
            default => $this->methodNotAllowed(['GET', 'POST', 'DELETE']),
        };

        $this->sendAndHalt($response);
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
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Owners retrieved successfully'),
                new OA\Property(
                    property: 'data',
                    type: 'object',
                    required: ['owners'],
                    properties: [
                        new OA\Property(
                            property: 'owners',
                            type: 'array',
                            items: new OA\Items(
                                required: ['user_id', 'username', 'fullname'],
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
    #[OA\Response(response: 404, description: 'Zone not found, or not visible to the caller')]
    private function listOwners(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        if (!$this->domainRepository->zoneIdExists($zoneId)) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canViewZoneOwnership($this->authenticatedUserId, $zoneId)) {
            return $this->zoneAccessDenied($this->apiPermissionService, $this->authenticatedUserId, $zoneId, 'You do not have permission to view zone owners');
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
            return $this->handleException($e, 'ZoneOwnersController::listOwners', 'Failed to retrieve owners');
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
        content: new OA\JsonContent(ref: '#/components/schemas/OwnerBatch')
    )]
    #[OA\Response(response: 200, description: 'Batch processed but no owners were added (all skipped, not found or over their zone limit)', content: new OA\JsonContent(ref: '#/components/schemas/OwnerBatch'))]
    #[OA\Response(response: 400, description: 'Invalid input')]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(response: 404, description: 'Zone not found, or not visible to the caller')]
    #[OA\Response(response: 409, description: 'User is already an owner of this zone or has reached their zone limit (single mode only), or the zone ID is shared with another zone')]
    #[OA\Response(response: 500, description: 'Failed to add owner due to a server error')]
    private function addOwner(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        if (!$this->domainRepository->zoneIdExists($zoneId)) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canEditZoneMeta($this->authenticatedUserId, $zoneId)) {
            return $this->zoneAccessDenied($this->apiPermissionService, $this->authenticatedUserId, $zoneId, 'You do not have permission to edit zone ownership');
        }

        $ownershipMode = $this->services()->zoneOwnershipModeService();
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

            $data = $this->getValidatedJsonBody() ?? [];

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

            if (!$this->apiPermissionService->canViewUser($this->authenticatedUserId, $userId)) {
                return $this->returnApiError('You do not have permission to edit zone ownership', 403);
            }

            if ($this->userRepository->getUserById($userId) === null) {
                return $this->returnApiError('User not found', 404);
            }

            if ($this->zoneRepository->isUserZoneOwner($zoneId, $userId)) {
                return $this->returnApiError('User is already an owner of this zone', 409);
            }

            $added = $this->services()->zoneOwnershipLimit()->addUserOwner($userId, fn(): bool => $this->addOwnerOnce($zoneId, $userId), $zoneId);
            if ($added instanceof ZoneLimitBreach) {
                return $this->returnApiError($added->message(), RefusalStatus::of(Refusal::CONFLICT));
            }
            if ($added === false) {
                return $this->addOwnerFailure($zoneId);
            }

            $this->services()->permissionService()->forgetZone($zoneId);
            $this->auditService->logZoneOwnerAdd($zoneId, $this->auditZoneName($zoneId), $userId);

            return $this->returnApiResponse(null, true, 'Owner added successfully', 201);
        } catch (Exception $e) {
            // A throw here is a repository/DB failure, not bad input - mirror removeOwner()'s 500.
            return $this->handleException($e, 'ZoneOwnersController::addOwner', 'Failed to add owner');
        }
    }

    /**
     * The answer when the repository refused the write: the zone was deleted since the
     * existence check, or the write itself failed.
     */
    private function addOwnerFailure(int $zoneId): JsonResponse
    {
        if (!$this->domainRepository->zoneIdExists($zoneId)) {
            return $this->returnApiError('Zone not found', 404);
        }

        return $this->returnApiError('Failed to add owner', 500);
    }

    /**
     * Adds the owner unless a concurrent request already did; run under the zone limit's lock.
     */
    private function addOwnerOnce(int $zoneId, int $userId): bool
    {
        return $this->zoneRepository->isUserZoneOwner($zoneId, $userId) || $this->zoneRepository->addOwnerToZone($zoneId, $userId);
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
        $added = [];
        $skipped = [];
        $notFound = [];
        $overLimit = [];
        $failed = [];
        $zoneName = $this->auditZoneName($zoneId);
        $ownershipLimit = $this->services()->zoneOwnershipLimit();

        // Refuse the whole batch up front so a mixed one never half-applies.
        foreach ($userIds as $uid) {
            if (is_numeric($uid) && !$this->apiPermissionService->canViewUser($this->authenticatedUserId, (int)$uid)) {
                return $this->returnApiError('You do not have permission to edit zone ownership', 403);
            }
        }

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

            $granted = $ownershipLimit->addUserOwner($userId, fn(): bool => $this->addOwnerOnce($zoneId, $userId), $zoneId);
            if ($granted instanceof ZoneLimitBreach) {
                $overLimit[] = $userId;
                continue;
            }
            if ($granted === false) {
                // Earlier owners of this batch went with a deleted zone; otherwise only this user failed
                if (!$this->domainRepository->zoneIdExists($zoneId)) {
                    return $this->returnApiError('Zone not found', 404);
                }
                $failed[] = $userId;
                continue;
            }

            $this->auditService->logZoneOwnerAdd($zoneId, $zoneName, $userId);
            $added[] = $userId;
        }

        if ($added !== []) {
            $this->services()->permissionService()->forgetZone($zoneId);
        }

        // Nothing was decided but failures: a plain error, not a success that added nobody
        if ($failed !== [] && $added === [] && $skipped === [] && $notFound === [] && $overLimit === []) {
            return $this->returnApiError('Failed to add owner', 500);
        }

        $message = count($added) . ' owner(s) added';
        if (!empty($skipped)) {
            $message .= ', ' . count($skipped) . ' already assigned';
        }
        if (!empty($notFound)) {
            $message .= ', ' . count($notFound) . ' not found';
        }
        if (!empty($overLimit)) {
            $message .= ', ' . count($overLimit) . ' at their zone limit';
        }
        if (!empty($failed)) {
            $message .= ', ' . count($failed) . ' failed';
        }

        // 201 only when something was actually created; a batch that added nothing is a plain 200.
        return $this->returnApiResponse(
            ['added' => $added, 'skipped' => $skipped, 'not_found' => $notFound, 'over_limit' => $overLimit, 'failed' => $failed],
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
    #[OA\Response(response: 400, description: 'Cannot remove the last owner')]
    #[OA\Response(
        response: 200,
        description: 'Owner removed successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Owner removed successfully'),
                new OA\Property(property: 'data', type: 'object', nullable: true)
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(response: 404, description: 'Zone not found, not visible to the caller, or owner not found')]
    private function removeOwner(): JsonResponse
    {
        $zoneId = (int)$this->pathParameters['id'];

        if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
            return $scopeError;
        }

        if (!$this->domainRepository->zoneIdExists($zoneId)) {
            return $this->returnApiError('Zone not found', 404);
        }

        if (!$this->apiPermissionService->canEditZoneMeta($this->authenticatedUserId, $zoneId)) {
            return $this->zoneAccessDenied($this->apiPermissionService, $this->authenticatedUserId, $zoneId, 'You do not have permission to edit zone ownership');
        }

        try {
            $userId = (int)($this->pathParameters['user_id'] ?? 0);

            if ($userId === 0) {
                return $this->returnApiError('Invalid user_id', 400);
            }

            $outcome = $this->services()->zoneOwnershipGuard()->removeUserOwner($zoneId, $userId);
            if ($outcome instanceof ZoneOwnershipRefusal) {
                return $this->returnApiError(self::refusalMessage($outcome), 400);
            }

            if (!$outcome) {
                return $this->returnApiError('Owner not found for this zone', 404);
            }

            $this->services()->permissionService()->forgetZone($zoneId);
            $this->auditService->logZoneOwnerRemove($zoneId, $this->auditZoneName($zoneId), $userId);

            return $this->returnApiResponse(null, true, 'Owner removed successfully');
        } catch (Exception $e) {
            return $this->handleException($e, 'ZoneOwnersController::removeOwner', 'Failed to remove owner');
        }
    }
}
