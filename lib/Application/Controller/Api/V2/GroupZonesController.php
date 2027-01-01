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

use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Error\GroupNotFoundException;
use InvalidArgumentException;
use Poweradmin\Application\Controller\Api\PublicApiController;
use Poweradmin\Application\Http\ListSort;
use Poweradmin\Application\Service\Zone\ZoneGroupService;
use Poweradmin\Application\Http\RefusalStatus;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Service\Auth\ApiPermissionService;
use Poweradmin\Domain\Service\Zone\ZoneOwnershipModeService;
use Poweradmin\Domain\Service\Zone\ZoneOwnershipRefusal;
use Poweradmin\Domain\Service\Zone\ZoneLimitBreach;
use Poweradmin\Domain\Service\Validation\Refusal;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use OpenApi\Attributes as OA;
use Exception;

/**
 * /api/v2/groups/{id}/zones: lists, assigns and unassigns the zones a group owns.
 */
class GroupZonesController extends PublicApiController
{
    /** Fields accepted by the `sort` parameter of GET /groups/{id}/zones */
    private const ZONE_SORT_FIELDS = ['zone_id', 'zone_name', 'zone_type', 'created_at'];

    private ZoneGroupService $zoneGroupService;
    private ApiPermissionService $apiPermissionService;
    private DomainRepositoryInterface $domainRepository;

    public function __construct(array $request, array $pathParameters = [])
    {
        parent::__construct($request, $pathParameters);

        $this->zoneGroupService = $this->services()->zoneGroupService();
        $this->apiPermissionService = $this->services()->apiPermissionService();
        $this->domainRepository = $this->services()->domainRepository();
    }

    // Assigning a zone to a group or taking it away changes who may edit an existing zone,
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
     * Handle group zone-related requests
     */
    public function run(): void
    {
        $method = $this->request->getMethod();

        $response = match ($method) {
            'GET' => $this->listZones(),
            'POST' => $this->assignZone(),
            'DELETE' => $this->unassignZone(),
            default => $this->methodNotAllowed(['GET', 'POST', 'DELETE']),
        };

        $this->sendAndHalt($response);
    }

    /**
     * List zones assigned to group
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Get(
        path: '/v2/groups/{id}/zones',
        operationId: 'v2ListGroupZones',
        description: 'Retrieves a list of zones assigned to a group',
        summary: 'List group zones',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['groups'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Group ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ]
    )]
    #[OA\Parameter(
        name: 'q',
        description: 'Case-insensitive substring filter on the zone name',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'example')
    )]
    #[OA\Parameter(
        name: 'sort',
        description: 'Sort order: comma-separated fields, each optionally suffixed with :asc or :desc. Allowed fields: zone_id, zone_name, zone_type, created_at. Default: newest assignment first',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', example: 'zone_name')
    )]
    #[OA\Parameter(
        name: 'page',
        description: 'Page number, starting at 1 (only used together with per_page)',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 1, minimum: 1)
    )]
    #[OA\Parameter(
        name: 'per_page',
        description: 'Items per page, capped at 10000. Omit or set to 0 to return all items without a pagination object',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 0, minimum: 0)
    )]
    #[OA\Response(
        response: 200,
        description: 'Zones retrieved successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Zones retrieved successfully'),
                new OA\Property(
                    property: 'pagination',
                    description: 'Only present when per_page is given',
                    required: ['current_page', 'per_page', 'total', 'last_page'],
                    properties: [
                        new OA\Property(property: 'current_page', type: 'integer', example: 1),
                        new OA\Property(property: 'per_page', type: 'integer', example: 25),
                        new OA\Property(property: 'total', type: 'integer', example: 40),
                        new OA\Property(property: 'last_page', type: 'integer', example: 2),
                    ],
                    type: 'object'
                ),
                new OA\Property(
                    property: 'data',
                    type: 'object',
                    required: ['zones'],
                    properties: [
                        new OA\Property(
                            property: 'zones',
                            type: 'array',
                            items: new OA\Items(
                                required: ['zone_id', 'zone_name', 'zone_type', 'created_at'],
                                properties: [
                                    new OA\Property(property: 'zone_id', type: 'integer', example: 1),
                                    new OA\Property(property: 'zone_name', type: 'string', example: 'example.com'),
                                    new OA\Property(property: 'zone_type', type: 'string', example: 'MASTER'),
                                    new OA\Property(property: 'created_at', type: 'string', example: '2025-01-01 12:00:00'),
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
    #[OA\Response(response: 400, description: 'Invalid sort parameter')]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(response: 404, description: 'Group not found')]
    private function listZones(): JsonResponse
    {
        if (!$this->apiPermissionService->userHasPermission($this->authenticatedUserId, Permission::PERM_USER_IS_UEBERUSER)) {
            return $this->returnApiError('Only administrators can view group zones', 403);
        }

        try {
            $groupId = (int)$this->pathParameters['id'];
            $zones = $this->zoneGroupService->listGroupZones($groupId);

            $sort = ListSort::fromQuery($this->request->query->get('sort'), self::ZONE_SORT_FIELDS);
            if ($sort->error !== null) {
                return $this->returnApiError($sort->error, 400);
            }
            // Do not disclose zones outside a zone-scoped key's allowlist.
            $scope = $this->getApiKeyScope();
            $zonesData = [];
            foreach ($zones as $z) {
                if (!$scope->isZoneAllowed($z->getDomainId())) {
                    continue;
                }
                $zonesData[] = [
                    'zone_id' => $z->getDomainId(),
                    'zone_name' => $z->getName(),
                    'zone_type' => $z->getType(),
                    'created_at' => $z->getCreatedAt(),
                ];
            }

            // Filtered after the scope check, so the total never counts a hidden zone
            [$zonesData, $extra] = $this->filterSortAndPage($zonesData, $sort, [
                'q' => static fn(array $z): array => [$z['zone_name']],
            ]);

            return $this->returnApiResponse(['zones' => $zonesData], true, 'Zones retrieved successfully', 200, $extra);
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (Exception $e) {
            return $this->handleException($e, 'GroupZonesController::listZones', 'Failed to retrieve zones');
        }
    }

    /**
     * Assign zone to group
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Post(
        path: '/v2/groups/{id}/zones',
        operationId: 'v2AssignGroupZone',
        description: 'Assigns a zone to a group',
        summary: 'Assign zone to group',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['zone_id'],
                properties: [
                    new OA\Property(property: 'zone_id', type: 'integer', example: 10),
                ]
            )
        ),
        tags: ['groups'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Group ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ]
    )]
    #[OA\Response(
        response: 201,
        description: 'Zone assigned successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Zone assigned successfully'),
                new OA\Property(property: 'data', type: 'object', nullable: true)
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid input')]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(response: 404, description: 'Zone not found')]
    #[OA\Response(response: 409, description: 'The group has reached its zone limit')]
    private function assignZone(): JsonResponse
    {
        if (!$this->apiPermissionService->userHasPermission($this->authenticatedUserId, Permission::PERM_USER_IS_UEBERUSER)) {
            return $this->returnApiError('Only administrators can assign zones to groups', 403);
        }

        $ownershipMode = $this->services()->zoneOwnershipModeService();
        if (!$ownershipMode->isGroupOwnerAllowed()) {
            return $this->returnApiError(
                'Group-ownership assignment is disabled by the current zone ownership mode (users_only).',
                400
            );
        }

        try {
            $groupId = (int)$this->pathParameters['id'];
            $data = $this->getValidatedJsonBody() ?? [];

            if (empty($data['zone_id'])) {
                return $this->returnApiError('Missing required field: zone_id', 400);
            }

            // Reject a non-scalar zone_id; (int) would silently coerce an array to 1.
            $zoneId = $this->inputInt($data, 'zone_id');
            if ($zoneId === null || $zoneId <= 0) {
                return $this->returnApiError('Invalid zone_id', 400);
            }

            if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
                return $scopeError;
            }

            if (!$this->domainRepository->zoneIdExists($zoneId)) {
                return $this->returnApiError('Zone not found', 404);
            }

            $assigned = $this->zoneGroupService->addGroupToZone($zoneId, $groupId);
            if ($assigned instanceof ZoneLimitBreach) {
                return $this->returnApiError($assigned->message(), RefusalStatus::of(Refusal::CONFLICT));
            }

            $this->services()->auditService()->logGroupZonesAdd($groupId, $this->groupName($groupId), [$this->zoneName($zoneId)]);

            return $this->returnApiResponse(null, true, 'Zone assigned successfully', 201);
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (InvalidArgumentException $e) {
            // Domain validation refusal (group already owns this zone) - bad input, not a fault.
            return $this->returnApiError($e->getMessage(), 400);
        } catch (Exception $e) {
            return $this->handleException($e, 'GroupZonesController::assignZone', 'Failed to assign zone');
        }
    }

    /**
     * Unassign zone from group
     *
     * @return JsonResponse The JSON response
     */
    #[OA\Delete(
        path: '/v2/groups/{id}/zones/{zone_id}',
        operationId: 'v2UnassignGroupZone',
        description: 'Removes a zone from a group',
        summary: 'Unassign zone from group',
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        tags: ['groups'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'Group ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'zone_id',
                description: 'Zone ID to unassign',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            )
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Zone unassigned successfully',
        content: new OA\JsonContent(
            required: ['success', 'data'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Zone unassigned successfully'),
                new OA\Property(property: 'data', type: 'object', nullable: true)
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 403, description: 'Forbidden')]
    #[OA\Response(response: 404, description: 'Zone or assignment not found')]
    private function unassignZone(): JsonResponse
    {
        if (!$this->apiPermissionService->userHasPermission($this->authenticatedUserId, Permission::PERM_USER_IS_UEBERUSER)) {
            return $this->returnApiError('Only administrators can unassign zones from groups', 403);
        }

        try {
            $groupId = (int)$this->pathParameters['id'];
            $zoneId = (int)($this->pathParameters['zone_id'] ?? 0);

            if ($zoneId === 0) {
                return $this->returnApiError('Invalid zone_id', 400);
            }

            if (($scopeError = $this->enforceApiKeyZoneScope($zoneId)) !== null) {
                return $scopeError;
            }

            if (!$this->domainRepository->zoneIdExists($zoneId)) {
                return $this->returnApiError('Zone not found', 404);
            }

            $zoneName = $this->zoneName($zoneId);
            $result = $this->zoneGroupService->removeGroupFromZone($zoneId, $groupId);
            if ($result instanceof ZoneOwnershipRefusal) {
                return $this->returnApiError(self::refusalMessage($result), 400);
            }

            if (!$result) {
                return $this->returnApiError('Zone assignment not found', 404);
            }

            $this->services()->auditService()->logGroupZonesRemove($groupId, $this->groupName($groupId), [$zoneName]);

            return $this->returnApiResponse(null, true, 'Zone unassigned successfully');
        } catch (GroupNotFoundException $e) {
            return $this->returnApiError($e->getMessage(), 404);
        } catch (Exception $e) {
            return $this->handleException($e, 'GroupZonesController::unassignZone', 'Failed to unassign zone');
        }
    }

    /**
     * The contract wording for a refused group removal; the hint names the kind
     * of owner the ownership mode still accepts.
     */
    private static function refusalMessage(ZoneOwnershipRefusal $refusal): string
    {
        return match ($refusal->code) {
            ZoneOwnershipRefusal::LAST_GROUP_GROUPS_ONLY => 'Cannot remove the last group: zone ownership mode is groups_only and requires at least one group. Add another group first.',
            ZoneOwnershipRefusal::USERS_ONLY_NO_USER_OWNERS => 'Cannot remove group: zone ownership mode is users_only and the zone has no user owners. Add a user owner first.',
            default => 'Cannot remove the last owner: this would leave the zone with no ownership. ' . match ($refusal->mode) {
                ZoneOwnershipModeService::MODE_GROUPS_ONLY => 'Add another group first (zone ownership mode is groups_only).',
                ZoneOwnershipModeService::MODE_USERS_ONLY => 'Add a user owner first (zone ownership mode is users_only).',
                default => 'Add another group or a user owner first.',
            },
        };
    }

    private function groupName(int $groupId): string
    {
        $group = $this->services()->userGroupRepository()->findById($groupId);

        return $group !== null ? $group->getName() : "ID: $groupId";
    }

    private function zoneName(int $zoneId): string
    {
        return $this->domainRepository->getDomainNameById($zoneId) ?? 'ID:' . $zoneId;
    }
}
