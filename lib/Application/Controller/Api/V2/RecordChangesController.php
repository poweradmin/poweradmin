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
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use Poweradmin\Application\Http\ListPaging;
use Symfony\Component\HttpFoundation\JsonResponse;

#[OA\Schema(
    schema: 'RecordChange',
    type: 'object',
    required: ['id', 'timestamp', 'action', 'username', 'user_id', 'source', 'api_key_id', 'login_method', 'client_ip', 'zone_id', 'record_id', 'changeset_id', 'change_reason', 'before_state', 'after_state'],
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'timestamp', type: 'string'),
        new OA\Property(property: 'action', type: 'string'),
        new OA\Property(property: 'username', type: 'string'),
        new OA\Property(property: 'user_id', type: 'integer', nullable: true),
        new OA\Property(property: 'source', type: 'string', nullable: true, enum: [...RecordChangeLogger::SOURCES, null], description: 'Null for changes logged before source tracking'),
        new OA\Property(property: 'api_key_id', type: 'integer', nullable: true, description: 'Key ID at the time of the change, null for Basic authentication'),
        new OA\Property(property: 'login_method', type: 'string', nullable: true, enum: ['local', 'ldap', 'oidc', 'saml', 'remote_user', null]),
        new OA\Property(property: 'client_ip', type: 'string', nullable: true),
        new OA\Property(property: 'zone_id', type: 'integer', nullable: true),
        new OA\Property(property: 'record_id', type: 'string', nullable: true),
        new OA\Property(property: 'changeset_id', type: 'integer', nullable: true),
        new OA\Property(property: 'change_reason', type: 'string', nullable: true),
        new OA\Property(property: 'before_state', type: 'object', additionalProperties: true, nullable: true),
        new OA\Property(property: 'after_state', type: 'object', additionalProperties: true, nullable: true),
    ]
)]
class RecordChangesController extends PublicApiController
{
    protected function acceptsZoneRestrictedKey(): bool
    {
        return false;
    }

    public function run(): void
    {
        $response = $this->request->isMethod('GET') ? $this->listChanges() : $this->methodNotAllowed(['GET']);
        $response->headers->set('Cache-Control', 'private, no-store');
        $this->sendAndHalt($response);
    }

    #[OA\Get(
        path: '/v2/audit/changes',
        operationId: 'v2ListAuditChanges',
        summary: 'List record and zone changes, newest first',
        description: 'Administrators only. Keys restricted to specific zones cannot read the global log.',
        tags: ['audit'],
        security: [['bearerAuth' => []], ['apiKeyHeader' => []]],
        parameters: [
            new OA\Parameter(name: 'source', in: 'query', description: 'Use unknown for entries without a recorded source', schema: new OA\Schema(type: 'string', enum: [...RecordChangeLogger::SOURCES, 'unknown'])),
            new OA\Parameter(name: 'zone_id', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1)),
            new OA\Parameter(name: 'api_key_id', in: 'query', description: 'Recorded key ID, including deleted keys', schema: new OA\Schema(type: 'integer', minimum: 1)),
            new OA\Parameter(name: 'user', in: 'query', description: 'Username recorded at the time of the change', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'action', in: 'query', schema: new OA\Schema(type: 'string', enum: [
                RecordChangeLogger::ACTION_RECORD_CREATE,
                RecordChangeLogger::ACTION_RECORD_EDIT,
                RecordChangeLogger::ACTION_RECORD_DELETE,
                RecordChangeLogger::ACTION_ZONE_CREATE,
                RecordChangeLogger::ACTION_ZONE_DELETE,
                RecordChangeLogger::ACTION_ZONE_METADATA_EDIT,
            ])),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Filtered record change log',
                content: new OA\JsonContent(
                    required: ['success', 'data', 'pagination'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean'),
                        new OA\Property(
                            property: 'data',
                            required: ['changes'],
                            properties: [new OA\Property(property: 'changes', type: 'array', items: new OA\Items(ref: '#/components/schemas/RecordChange'))],
                            type: 'object'
                        ),
                        new OA\Property(
                            property: 'pagination',
                            required: ['current_page', 'per_page', 'total', 'last_page'],
                            properties: [
                                new OA\Property(property: 'current_page', type: 'integer'),
                                new OA\Property(property: 'per_page', type: 'integer'),
                                new OA\Property(property: 'total', type: 'integer'),
                                new OA\Property(property: 'last_page', type: 'integer'),
                            ],
                            type: 'object'
                        ),
                    ],
                    type: 'object'
                )
            ),
            new OA\Response(response: 400, description: 'Invalid filter or pagination'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Administrator access without a zone restriction required'),
            new OA\Response(response: 500, description: 'Unable to read the log'),
        ]
    )]
    private function listChanges(): JsonResponse
    {
        if (!$this->services()->apiPermissionService()->userHasPermission($this->getAuthenticatedUserId(), Permission::PERM_USER_IS_UEBERUSER)) {
            return $this->returnApiError('Only administrators can view the record change log', 403);
        }

        $query = $this->request->query;
        $log = $this->services()->recordChangeLog();
        $filters = [];
        foreach (['source' => [...RecordChangeLogger::SOURCES, 'unknown'], 'action' => $log->getDistinctActions()] as $key => $allowed) {
            if ($query->has($key)) {
                $value = $query->get($key);
                if (!in_array($value, $allowed, true)) {
                    return $this->returnApiError("Invalid $key", 400);
                }
                $filters[$key] = $value;
            }
        }
        foreach (['zone_id', 'api_key_id'] as $key) {
            if ($query->has($key)) {
                $id = filter_var($query->get($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false) {
                    return $this->returnApiError("Invalid $key", 400);
                }
                $filters[$key] = $id;
            }
        }
        if ($query->has('user')) {
            $filters['user'] = $query->get('user');
        }

        $page = filter_var($query->get('page', '1'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $perPage = filter_var($query->get('per_page', '50'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ($page === false || $perPage === false) {
            return $this->returnApiError('Expected a positive page and per_page between 1 and 100', 400);
        }

        try {
            $total = $log->countFiltered($filters);
            $rows = ListPaging::isPastEnd($page, $perPage, $total)
                ? []
                : $log->getFiltered($filters, $perPage, ($page - 1) * $perPage);
            return $this->returnApiResponse(
                ['changes' => array_map(self::formatChange(...), $rows)],
                true,
                null,
                200,
                ListPaging::extra($page, $perPage, $total)
            );
        } catch (\Throwable $e) {
            return $this->handleException($e, 'RecordChangesController::listChanges', 'Unable to read the record change log');
        }
    }

    private static function formatChange(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'timestamp' => $row['created_at'],
            'action' => $row['action'],
            'username' => $row['username'],
            'user_id' => isset($row['user_id']) ? (int)$row['user_id'] : null,
            'source' => $row['source'],
            'api_key_id' => $row['api_key_id'],
            'login_method' => $row['login_method'],
            'client_ip' => $row['client_ip'],
            'zone_id' => isset($row['zone_id']) ? (int)$row['zone_id'] : null,
            'record_id' => isset($row['record_id']) ? (string)$row['record_id'] : null,
            'changeset_id' => isset($row['changeset_id']) ? (int)$row['changeset_id'] : null,
            'change_reason' => $row['changeset_comment'],
            'before_state' => $row['before_state_decoded'],
            'after_state' => $row['after_state_decoded'],
        ];
    }
}
