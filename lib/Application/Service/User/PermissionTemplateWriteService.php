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

namespace Poweradmin\Application\Service\User;

use Poweradmin\Domain\Model\UberuserChange;
use Poweradmin\Domain\Enum\PermissionTemplateType;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Repository\UserPermissionReadInterface;
use Poweradmin\Domain\Service\Auth\PermissionTemplateContentGuard;
use Poweradmin\Domain\Repository\PermissionTemplateRepositoryInterface;
use Poweradmin\Domain\Service\User\LastSuperAdminGuard;
use Poweradmin\Domain\Service\Validation\Refusal;

/**
 * The single guarded entry point for permission template writes.
 *
 * Every web and API create/update path goes through here, so the content rule cannot be
 * skipped by adding another controller.
 */
readonly class PermissionTemplateWriteService
{
    public function __construct(
        private PermissionTemplateRepositoryInterface $templateRepository,
        private UserPermissionReadInterface $userRepository,
        private LastSuperAdminGuard $superAdminGuard
    ) {
    }

    /**
     * @param array<string, mixed> $details Repository payload: templ_name, templ_descr, template_type, perm_id
     * @return array{success: bool, message: string, status: int, id?: int}
     */
    public function create(int $callerId, array $details): array
    {
        $permIds = $this->submittedPermIds($details);
        if ($permIds !== null) {
            $permIds = PermissionTemplateContentGuard::normalizePermIds($permIds);
            if ($permIds === null) {
                return self::invalidPermIds();
            }
            $details['perm_id'] = $permIds;
        }

        $type = $details['template_type'] ?? PermissionTemplateType::USER->value;
        if ($type === PermissionTemplateType::API_KEY->value && ($refusal = $this->checkApiKeyTemplateWrite($callerId, $permIds)) !== null) {
            return $refusal;
        }

        $error = PermissionTemplateContentGuard::apply(
            $this->userRepository,
            $callerId,
            null,
            $permIds
        );

        if ($error !== null) {
            return ['success' => false, 'message' => $error, 'status' => 403];
        }

        $templateId = $this->templateRepository->addPermissionTemplate($details);

        return ['success' => true, 'message' => 'Permission template created successfully', 'status' => 201, 'id' => $templateId];
    }

    /**
     * @param array<string, mixed> $details Repository payload; templ_id is forced to $templateId
     * @return array{success: bool, message: string, status?: int, refusal?: Refusal, code?: string}
     */
    public function update(int $callerId, int $templateId, array $details): array
    {
        $permIds = $this->submittedPermIds($details);
        if ($permIds !== null) {
            $permIds = PermissionTemplateContentGuard::normalizePermIds($permIds);
            if ($permIds === null) {
                return self::invalidPermIds();
            }
            $details['perm_id'] = $permIds;
        }

        $existing = $this->templateRepository->getPermissionTemplateDetails($templateId);
        $oldType = $existing['template_type'] ?? PermissionTemplateType::USER->value;
        $newType = $details['template_type'] ?? $oldType;
        $apiKeyType = PermissionTemplateType::API_KEY->value;
        if (($oldType === $apiKeyType || $newType === $apiKeyType) && $oldType !== $newType) {
            return ['success' => false, 'message' => 'API key templates cannot be converted to or from user or group templates', 'status' => 400];
        }
        if ($oldType === $apiKeyType && ($refusal = $this->checkApiKeyTemplateWrite($callerId, $permIds)) !== null) {
            return $refusal;
        }
        $details['template_type'] = $newType;

        $error = PermissionTemplateContentGuard::apply(
            $this->userRepository,
            $callerId,
            $templateId,
            $permIds
        );

        if ($error !== null) {
            return ['success' => false, 'message' => $error, 'status' => 403];
        }

        // The guarded id wins, so a caller-supplied templ_id can never target another row.
        $details['templ_id'] = $templateId;

        $write = fn(): bool => $this->templateRepository->updatePermissionTemplateDetails($details);
        $written = $permIds !== null && !$this->grantsUberuser($permIds)
            ? $this->superAdminGuard->guard(UberuserChange::templateDropsUberuser($templateId), $write)
            : $write();
        if (is_array($written)) {
            return $written;
        }
        if (!$written) {
            return ['success' => false, 'message' => 'Failed to update permission template', 'status' => 500];
        }

        return ['success' => true, 'message' => 'Permission template updated successfully', 'status' => 200];
    }

    /**
     * Permission ids the write would persist, or null when it leaves contents untouched.
     *
     * @param array<string, mixed> $details
     * @return ?array<mixed>
     */
    private function submittedPermIds(array $details): ?array
    {
        if (!array_key_exists('perm_id', $details)) {
            return null;
        }

        return is_array($details['perm_id']) ? $details['perm_id'] : [];
    }

    /**
     * @return array{success: false, message: string, status: int}
     */
    private static function invalidPermIds(): array
    {
        return ['success' => false, 'message' => PermissionTemplateContentGuard::INVALID_PERMISSION_ID, 'status' => 400];
    }

    /**
     * Whether the submitted permission ids include user_is_ueberuser.
     *
     * @param list<int> $permIds Ids already passed through normalizePermIds()
     */
    private function grantsUberuser(array $permIds): bool
    {
        $uberuserPermIds = $this->userRepository->getPermissionIdsByName(PermissionTemplateContentGuard::UBERUSER_PERMISSION);

        return array_intersect($permIds, $uberuserPermIds) !== [];
    }

    /** @param list<int>|null $permIds */
    private function checkApiKeyTemplateWrite(int $callerId, ?array $permIds): ?array
    {
        if (!$this->userRepository->hasAdminPermission($callerId)) {
            return ['success' => false, 'message' => 'Only administrators may manage API key permission templates', 'status' => 403];
        }
        if ($permIds === null) {
            return null;
        }
        $allowedIds = [];
        foreach ($this->templateRepository->getPermissionsByTemplateId() as $permission) {
            if (PermissionService::isApiKeyPermission($permission['name'])) {
                $allowedIds[] = (int)$permission['id'];
            }
        }
        if (array_diff($permIds, $allowedIds) !== []) {
            return ['success' => false, 'message' => 'API key templates only support zone and API key management permissions', 'status' => 400];
        }
        return null;
    }

    /**
     * Whether the caller may be offered the superuser permission in a template picker.
     */
    public function callerMaySetSuperuser(int $callerId): bool
    {
        return $this->userRepository->hasAdminPermission($callerId);
    }
}
