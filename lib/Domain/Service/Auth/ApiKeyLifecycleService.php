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

namespace Poweradmin\Domain\Service\Auth;

use Poweradmin\Domain\Model\ApiKey;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Port\ActorInterface;
use Poweradmin\Domain\Repository\ZoneReadRepositoryInterface;
use Poweradmin\Domain\Service\Validation\Refusal;

/**
 * API-only delegation rules. A credential may narrow its own authority, never amplify it.
 * Web and CLI management retain their existing account-level permission rules.
 */
final readonly class ApiKeyLifecycleService
{
    public function __construct(
        private ApiKeyService $keys,
        private PermissionService $permissions,
        private ZoneReadRepositoryInterface $zones,
        private ActorInterface $actor
    ) {
    }

    /** @return list<ApiKey>|null Null means the caller cannot manage keys. */
    public function list(?int $callerKeyId): ?array
    {
        $caller = $this->caller($callerKeyId, ApiKeyScope::OP_VIEW);
        if ($caller === false) {
            return null;
        }
        return array_values(array_filter($this->keys->getAllApiKeys(true), fn(ApiKey $key): bool => $this->canManageTarget($caller, $key)));
    }

    public function get(int $id, ?int $callerKeyId): ApiKeyWriteResult
    {
        $caller = $this->caller($callerKeyId, ApiKeyScope::OP_VIEW);
        if ($caller === false) {
            return $this->forbidden();
        }
        $key = $this->keys->getApiKey($id);
        return $key !== null && $this->canManageTarget($caller, $key) ? ApiKeyWriteResult::ok($key) : $this->notFound();
    }

    /** @param array{name: string, owner_id?: int, expires_at?: ?\DateTime, read_only?: bool, allowed_operations?: ?array, zone_ids?: array, permission_template_id?: ?int} $input */
    public function create(array $input, ?int $callerKeyId): ApiKeyWriteResult
    {
        $actorId = $this->actor->userId() ?? 0;
        $ownerId = $input['owner_id'] ?? $actorId;
        return $this->keys->withOwnersLocked([$actorId, $ownerId], function () use ($input, $callerKeyId, $actorId, $ownerId): ApiKeyWriteResult {
            $caller = $this->caller($callerKeyId, ApiKeyScope::OP_CREATE);
            if ($caller === false || ($ownerId !== $actorId && !$this->canManageOtherOwners($caller))) {
                return $this->forbidden();
            }
            if (!$this->keys->ownerIsActive($ownerId)) {
                return $this->notFound();
            }
            $new = new ApiKey($input['name'], '', $ownerId);
            // Missing fields inherit the caller's ceiling. Explicit null/empty is checked as an unrestricted scope.
            if ($caller !== null) {
                $new->setIsReadonly($caller->isReadonly());
                $new->setAllowedOperations($caller->getAllowedOperations());
                $new->setZoneIds($caller->getZoneIds());
                $new->setExpiresAt($caller->getExpiresAt());
                $new->setPermissionTemplateId($caller->getPermissionTemplateId());
            }
            $this->apply($new, $input);
            if (($caller !== null && !$new->scopeIsWithin($caller)) || !$this->zonesAllowed($new, $actorId)) {
                return $this->forbidden();
            }
            return $this->keys->createApiKey($new->getName(), $new->getExpiresAt(), $new->isReadonly(), $new->getAllowedOperations(), $new->getZoneIds() ?? [], permissionTemplateId: $new->getPermissionTemplateId(), ownerId: $ownerId);
        });
    }

    /** @param array{name?: string, expires_at?: ?\DateTime, read_only?: bool, allowed_operations?: ?array, zone_ids?: array, permission_template_id?: ?int, disabled?: bool} $input */
    public function update(int $id, array $input, ?int $callerKeyId): ApiKeyWriteResult
    {
        $actorId = $this->actor->userId() ?? 0;
        $target = $this->keys->getApiKey($id);
        if ($target === null) {
            return $this->caller($callerKeyId, ApiKeyScope::OP_UPDATE) === false ? $this->forbidden() : $this->notFound();
        }
        return $this->keys->withOwnersLocked([$actorId, $target->getCreatedBy()], function () use ($id, $input, $callerKeyId, $actorId): ApiKeyWriteResult {
            $caller = $this->caller($callerKeyId, ApiKeyScope::OP_UPDATE);
            if ($caller === false) {
                return $this->forbidden();
            }
            $old = $this->keys->getApiKey($id);
            if ($old === null || !$this->canManageTarget($caller, $old)) {
                return $this->notFound();
            }
            $new = clone $old;
            $this->apply($new, $input);
            // Even a full-access provisioning key cannot silently widen a previously issued token.
            if (!$new->scopeIsWithin($old) || ($caller !== null && !$new->scopeIsWithin($caller)) || ($old->isDisabled() && !$new->isDisabled())) {
                return $this->forbidden();
            }
            if (array_key_exists('zone_ids', $input) && !$this->zonesAllowed($new, $actorId)) {
                return $this->forbidden();
            }
            return $this->keys->updateApiKey(
                $id,
                $new->getName(),
                $new->getExpiresAt(),
                $new->isDisabled(),
                $new->isReadonly(),
                $new->getAllowedOperations(),
                array_key_exists('zone_ids', $input) ? $new->getZoneIds() ?? [] : null,
                permissionTemplateId: $new->getPermissionTemplateId()
            );
        });
    }

    public function revoke(int $id, ?int $callerKeyId): ApiKeyWriteResult
    {
        $actorId = $this->actor->userId() ?? 0;
        $target = $this->keys->getApiKey($id);
        if ($target === null) {
            return $this->caller($callerKeyId, ApiKeyScope::OP_DELETE) === false ? $this->forbidden() : $this->notFound();
        }
        return $this->keys->withOwnersLocked([$actorId, $target->getCreatedBy()], function () use ($id, $callerKeyId): ApiKeyWriteResult {
            $caller = $this->caller($callerKeyId, ApiKeyScope::OP_DELETE);
            if ($caller === false) {
                return $this->forbidden();
            }
            $key = $this->keys->getApiKey($id);
            if ($key === null || !$this->canManageTarget($caller, $key)) {
                return $this->notFound();
            }
            return $this->keys->deleteApiKey($id);
        });
    }

    /** False is a refused credential, null is Basic authentication. */
    private function caller(?int $callerKeyId, string $operation): ApiKey|false|null
    {
        if (!$this->keys->canManageKeys() || $this->actor->userId() === null) {
            return false;
        }
        if ($callerKeyId === null) {
            return null;
        }
        $key = $this->keys->getApiKey($callerKeyId);
        if ($key === null || $key->getCreatedBy() !== $this->actor->userId() || !$key->isValid() || !$this->keys->ownerIsActive($key->getCreatedBy())) {
            return false;
        }
        $template = $key->getPermissionTemplateId();
        if ($template !== null && !in_array(Permission::PERM_API_MANAGE_KEYS, $this->keys->templatePermissions($template) ?? [], true)) {
            return false;
        }
        $scope = new ApiKeyScope($key->getZoneIds(), $key->getAllowedOperations(), $key->isReadonly());
        return $scope->isOperationTypeAllowed($operation) ? $key : false;
    }

    private function canManageOtherOwners(?ApiKey $caller): bool
    {
        return $this->permissions->isAdmin($this->actor->userId() ?? 0) && ($caller === null || $caller->isUnrestrictedForDelegation());
    }

    private function canManageTarget(?ApiKey $caller, ApiKey $target): bool
    {
        if ($target->getCreatedBy() !== $this->actor->userId() && !$this->canManageOtherOwners($caller)) {
            return false;
        }
        return $caller === null || $target->scopeIsWithin($caller);
    }

    private function zonesAllowed(ApiKey $key, int $actorId): bool
    {
        $ownerId = $key->getCreatedBy();
        if ($ownerId === null) {
            return false;
        }
        foreach ($key->getZoneIds() ?? [] as $zoneId) {
            if ($zoneId < 1 || $this->zones->getZoneById($zoneId) === null || !$this->permissions->canViewZone($actorId, $zoneId) || !$this->permissions->canViewZone($ownerId, $zoneId)) {
                return false;
            }
        }
        return true;
    }

    private function apply(ApiKey $key, array $input): void
    {
        if (array_key_exists('name', $input)) {
            $key->setName($input['name']);
        }
        if (array_key_exists('expires_at', $input)) {
            $key->setExpiresAt($input['expires_at']);
        }
        if (array_key_exists('read_only', $input)) {
            $key->setIsReadonly($input['read_only']);
        }
        if (array_key_exists('allowed_operations', $input)) {
            $key->setAllowedOperations($input['allowed_operations']);
        }
        if (array_key_exists('zone_ids', $input)) {
            $key->setZoneIds($input['zone_ids']);
        }
        if (array_key_exists('permission_template_id', $input)) {
            $key->setPermissionTemplateId($input['permission_template_id']);
        }
        if (array_key_exists('disabled', $input)) {
            $key->setDisabled($input['disabled']);
        }
    }

    private function forbidden(): ApiKeyWriteResult
    {
        return ApiKeyWriteResult::refused(ApiKeyWriteResult::ERR_FORBIDDEN, 'The requested API key operation exceeds the caller or existing key scope', Refusal::FORBIDDEN);
    }

    private function notFound(): ApiKeyWriteResult
    {
        return ApiKeyWriteResult::refused(ApiKeyWriteResult::ERR_NOT_FOUND, 'API key or owner not found', Refusal::NOT_FOUND);
    }
}
