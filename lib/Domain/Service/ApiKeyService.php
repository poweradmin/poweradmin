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

namespace Poweradmin\Domain\Service;

use DateTime;
use Exception;
use PDO;
use Poweradmin\Domain\Model\ApiKey;
use Poweradmin\Domain\Model\ApiKeyScope;
use Poweradmin\Domain\Repository\ApiKeyRepositoryInterface;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Database\DbCompat;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use Poweradmin\Infrastructure\Service\MessageService;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Service for managing API keys
 *
 * @package Poweradmin\Domain\Service
 */
class ApiKeyService
{
    private ApiKeyRepositoryInterface $apiKeyRepository;
    private PDO $db;
    private ConfigurationManager $config;
    private MessageService $messageService;
    private LoggerInterface $logger;
    private UserContextService $userContextService;
    private ?PermissionService $permissionService = null;

    /**
     * Get the database connection for debugging
     *
     * @return PDO
     */
    public function getDb(): PDO
    {
        return $this->db;
    }

    /**
     * ApiKeyService constructor
     *
     * @param ApiKeyRepositoryInterface $apiKeyRepository The API key repository
     * @param PDO $db The database connection
     * @param ConfigurationManager $config The configuration manager
     * @param MessageService $messageService The message service
     */
    public function __construct(
        ApiKeyRepositoryInterface $apiKeyRepository,
        PDO $db,
        ConfigurationManager $config,
        MessageService $messageService,
        ?LoggerInterface $logger = null,
        ?UserContextService $userContextService = null
    ) {
        $this->apiKeyRepository = $apiKeyRepository;
        $this->db = $db;
        $this->config = $config;
        $this->messageService = $messageService;
        $this->logger = $logger ?? new NullLogger();
        $this->userContextService = $userContextService ?? new UserContextService();
    }

    /**
     * Check if the logged-in user has the given permission (admins always pass)
     */
    private function currentUserHasPermission(string $permission): bool
    {
        $userId = $this->userContextService->getLoggedInUserId();
        if ($userId === null) {
            return false;
        }
        $this->permissionService ??= new PermissionService(new DbUserRepository($this->db, $this->config));
        return $this->permissionService->hasPermission($userId, $permission);
    }

    /**
     * Get all API keys the current user has access to with creator usernames
     *
     * @return array Array of API keys with creator usernames
     */
    public function getAllApiKeys(): array
    {
        $userId = $this->userContextService->getLoggedInUserId() ?? 0;

        // Admin users can see all API keys, regular users only see their own
        if ($this->currentUserHasPermission('user_is_ueberuser')) {
            $apiKeys = $this->apiKeyRepository->getAll();
        } else {
            $apiKeys = $this->apiKeyRepository->getAll($userId);
        }

        // Add creator username and fullname for each API key
        foreach ($apiKeys as $key) {
            if ($key->getCreatedBy() !== null) {
                // Get creator username and fullname from database
                $stmt = $this->db->prepare("SELECT username, fullname FROM users WHERE id = :user_id");
                $stmt->execute(['user_id' => $key->getCreatedBy()]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($user) {
                    $key->setCreatorUsername($user['username'] ?: '');
                    $key->setCreatorFullname($user['fullname'] ?: '');
                } else {
                    $key->setCreatorUsername('');
                    $key->setCreatorFullname('');
                }
            } else {
                $key->setCreatorUsername('');
                $key->setCreatorFullname('');
            }
        }

        return $apiKeys;
    }

    /**
     * Get a specific API key if the current user has access to it
     *
     * @param int $id The ID of the API key
     * @return ApiKey|null The API key, or null if not found
     */
    public function getApiKey(int $id): ?ApiKey
    {
        $apiKey = $this->apiKeyRepository->findById($id);

        if ($apiKey === null) {
            return null;
        }

        // Check if the current user has access to this API key
        $userId = $this->userContextService->getLoggedInUserId() ?? 0;
        if ($this->currentUserHasPermission('user_is_ueberuser') || $apiKey->getCreatedBy() === $userId) {
            // Add creator username and fullname
            if ($apiKey->getCreatedBy() !== null) {
                $stmt = $this->db->prepare("SELECT username, fullname FROM users WHERE id = :user_id");
                $stmt->execute(['user_id' => $apiKey->getCreatedBy()]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($user) {
                    $apiKey->setCreatorUsername($user['username'] ?: '');
                    $apiKey->setCreatorFullname($user['fullname'] ?: '');
                } else {
                    $apiKey->setCreatorUsername('');
                    $apiKey->setCreatorFullname('');
                }
            } else {
                $apiKey->setCreatorUsername('');
                $apiKey->setCreatorFullname('');
            }

            $apiKey->setZoneIds($this->apiKeyRepository->getZoneIds($apiKey->getId()));

            return $apiKey;
        }

        return null;
    }

    /**
     * Create a new API key
     *
     * @param string $name The name of the API key
     * @param DateTime|null $expiresAt Optional expiration date
     * @param bool $isReadonly Whether the key is restricted to read-only requests
     * @param string[]|null $allowedOperations Operations the key may perform; null/empty means all
     * @param int[] $zoneIds Zones the key is restricted to; empty means no restriction
     * @return ApiKey|null The created API key, or null if creation failed
     */
    public function createApiKey(string $name, ?DateTime $expiresAt = null, bool $isReadonly = false, ?array $allowedOperations = null, array $zoneIds = []): ?ApiKey
    {
        $userId = $this->userContextService->getLoggedInUserId() ?? 0;

        // Check if API is enabled
        if (!$this->config->get('api', 'enabled', false)) {
            $this->messageService->addSystemError(_('API functionality is disabled.'));
            return null;
        }

        // Check if user has permission to create API keys
        if (
            !$this->currentUserHasPermission('user_is_ueberuser') &&
            !$this->currentUserHasPermission('api_manage_keys')
        ) {
            $this->messageService->addSystemError(_('You do not have permission to create API keys.'));
            return null;
        }

        if ($this->hasUnknownOperations($allowedOperations)) {
            $this->messageService->addSystemError(self::unknownOperationsMessage());
            return null;
        }

        // The cap applies to everyone but super admins; its count and the insert share one
        // transaction holding the owner's row, so parallel requests cannot all pass it.
        $maxKeysPerUser = $this->config->get('api', 'max_keys_per_user', 5);
        $capped = !$this->currentUserHasPermission('user_is_ueberuser');
        $ownsTransaction = $this->beginKeyTransaction($userId, $capped);
        $saved = null;
        $done = false;
        try {
            if ($capped && $this->apiKeyRepository->countByUser($userId) >= $maxKeysPerUser) {
                $this->messageService->addSystemError(_('You have reached the maximum number of API keys allowed.'));
                return null;
            }

            if ($zoneIds !== [] && !$this->apiKeyRepository->zoneScopesReady()) {
                $this->messageService->addSystemError(self::zoneScopesNotReadyMessage());
                return null;
            }

            // Create and save the new API key
            $apiKey = new ApiKey(
                $name,
                ApiKey::generateSecretKey(),
                $userId,
                new DateTime(),
                null,
                false,
                $expiresAt
            );
            $apiKey->setIsReadonly($isReadonly);
            $apiKey->setAllowedOperations($this->sanitizeOperations($allowedOperations));

            $saved = $this->apiKeyRepository->save($apiKey);
            // Same transaction, so a scope failure cannot leave an unrestricted key behind
            $this->apiKeyRepository->saveZoneIds($saved->getId(), $zoneIds);
            $saved->setZoneIds($zoneIds);
            $done = true;
        } finally {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $done ? $this->db->commit() : $this->db->rollBack();
            }
        }

        return $saved;
    }

    /**
     * Opens the transaction a new key is written in, holding the owner's users row when asked.
     *
     * @return bool True when this call opened the transaction
     */
    private function beginKeyTransaction(int $userId, bool $lockOwner): bool
    {
        $owned = !$this->db->inTransaction();
        if ($owned) {
            $this->db->beginTransaction();
        }

        if ($lockOwner) {
            $driver = (string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite' && $owned) {
                // A write statement takes SQLite's write lock now, even when it matches no row
                $this->db->exec('UPDATE users SET active = active WHERE id = -1');
            }

            $stmt = $this->db->prepare('SELECT id FROM users WHERE id = :id' . DbCompat::rowLock($driver));
            $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
            $stmt->execute();
            $stmt->fetchAll(PDO::FETCH_COLUMN);
        }

        return $owned;
    }

    /**
     * Update an existing API key
     *
     * @param int $id The ID of the API key to update
     * @param string $name The new name for the API key
     * @param DateTime|null $expiresAt The new expiration date
     * @param bool $disabled Whether the API key should be disabled
     * @param bool $isReadonly Whether the key is restricted to read-only requests
     * @param string[]|null $allowedOperations Operations the key may perform; null/empty means all
     * @param int[]|null $zoneIds Zones the key is restricted to; null leaves them unchanged, [] clears
     * @return ApiKey|null The updated API key, or null if update failed
     */
    public function updateApiKey(int $id, string $name, ?DateTime $expiresAt = null, bool $disabled = false, bool $isReadonly = false, ?array $allowedOperations = null, ?array $zoneIds = null): ?ApiKey
    {
        $apiKey = $this->getApiKey($id);

        if ($apiKey === null) {
            $this->messageService->addSystemError(_('API key not found or you do not have permission to edit it.'));
            return null;
        }

        // Check if user has permission to update API keys
        if (
            !$this->currentUserHasPermission('user_is_ueberuser') &&
            !$this->currentUserHasPermission('api_manage_keys')
        ) {
            $this->messageService->addSystemError(_('You do not have permission to update API keys.'));
            return null;
        }

        if ($this->hasUnknownOperations($allowedOperations)) {
            $this->messageService->addSystemError(self::unknownOperationsMessage());
            return null;
        }

        if ($zoneIds !== null && !$this->apiKeyRepository->zoneScopesReady()) {
            if ($zoneIds !== []) {
                $this->messageService->addSystemError(self::zoneScopesNotReadyMessage());
                return null;
            }
            // The form cannot show unmigrated restrictions, so an empty list must not clear them
            $zoneIds = null;
        }
        // Nor one the upgrade could not map (stored as 0): saved with no zone, the key would become unrestricted
        if ($zoneIds === [] && self::hasUnmappedZoneScope($apiKey)) {
            $zoneIds = null;
        }

        // Update the API key
        $apiKey->setName($name);
        $apiKey->setExpiresAt($expiresAt);
        $apiKey->setDisabled($disabled);
        $apiKey->setIsReadonly($isReadonly);
        $apiKey->setAllowedOperations($this->sanitizeOperations($allowedOperations));

        $saved = $this->apiKeyRepository->save($apiKey);

        // A null zone list means "leave the existing scope untouched"; an empty
        // array clears it. This lets callers that don't manage zones skip them.
        if ($zoneIds !== null) {
            $this->apiKeyRepository->saveZoneIds($id, $zoneIds);
            $saved->setZoneIds($zoneIds);
        }

        return $saved;
    }

    /**
     * Delete an API key
     *
     * @param int $id The ID of the API key to delete
     * @return bool True if the API key was deleted, false otherwise
     */
    public function deleteApiKey(int $id): bool
    {
        $apiKey = $this->getApiKey($id);

        if ($apiKey === null) {
            $this->messageService->addSystemError(_('API key not found or you do not have permission to delete it.'));
            return false;
        }

        // Check if user has permission to delete API keys
        if (
            !$this->currentUserHasPermission('user_is_ueberuser') &&
            !$this->currentUserHasPermission('api_manage_keys')
        ) {
            $this->messageService->addSystemError(_('You do not have permission to delete API keys.'));
            return false;
        }

        return $this->apiKeyRepository->delete($id);
    }

    /**
     * Regenerate the secret key for an API key
     *
     * @param int $id The ID of the API key
     * @return ApiKey|null The updated API key with new secret, or null if regeneration failed
     */
    public function regenerateSecretKey(int $id): ?ApiKey
    {
        $apiKey = $this->getApiKey($id);

        if ($apiKey === null) {
            $this->messageService->addSystemError(_('API key not found or you do not have permission to edit it.'));
            return null;
        }

        // Check if user has permission to update API keys
        if (
            !$this->currentUserHasPermission('user_is_ueberuser') &&
            !$this->currentUserHasPermission('api_manage_keys')
        ) {
            $this->messageService->addSystemError(_('You do not have permission to regenerate API keys.'));
            return null;
        }

        // Generate a new secret key
        $apiKey->regenerateSecretKey();

        return $this->apiKeyRepository->save($apiKey);
    }

    /**
     * Toggle the disabled status of an API key
     *
     * @param int $id The ID of the API key
     * @param bool $disabled The new disabled status
     * @return ApiKey|null The updated API key, or null if update failed
     */
    public function toggleApiKey(int $id, bool $disabled): ?ApiKey
    {
        $apiKey = $this->getApiKey($id);

        if ($apiKey === null) {
            $this->messageService->addSystemError(_('API key not found or you do not have permission to edit it.'));
            return null;
        }

        // Check if user has permission to update API keys
        if (
            !$this->currentUserHasPermission('user_is_ueberuser') &&
            !$this->currentUserHasPermission('api_manage_keys')
        ) {
            $this->messageService->addSystemError(_('You do not have permission to update API keys.'));
            return null;
        }

        // Update the disabled status
        $apiKey->setDisabled($disabled);

        return $this->apiKeyRepository->save($apiKey);
    }

    /**
     * Authenticate a request using an API key
     *
     * @param string $secretKey The secret key from the request
     * @return bool True if authentication succeeded, false otherwise
     */
    public function authenticate(string $secretKey): bool
    {
        if (!$this->config->get('api', 'enabled', false)) {
            return false;
        }

        // The `pwa_` prefix is informational only; the repository looks the key
        // up by hash regardless of prefix, so legacy unprefixed keys still work.
        return $this->authenticateWithKey($secretKey);
    }

    /**
     * Internal method to authenticate with a specific key. The repository hashes
     * the candidate before lookup; legacy plaintext rows are migrated to a hash
     * on first match (see {@see DbApiKeyRepository::findBySecretKey}).
     */
    private function authenticateWithKey(string $secretKey): bool
    {
        $apiKey = $this->resolveUsableKey($secretKey);
        if ($apiKey === null) {
            return false;
        }

        $this->apiKeyRepository->updateLastUsed($apiKey->getId());

        return true;
    }

    /**
     * Get user ID from API key without setting session (stateless).
     */
    public function getUserIdFromApiKey(string $secretKey): int
    {
        if (!$this->config->get('api', 'enabled', false)) {
            return 0;
        }

        try {
            $apiKey = $this->resolveUsableKey($secretKey);
            if ($apiKey === null) {
                return 0;
            }

            $this->apiKeyRepository->updateLastUsed($apiKey->getId());
            return $apiKey->getCreatedBy() ?? 0;
        } catch (Exception $e) {
            $this->logger->error('Failed to get user ID from API key: {error}', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * Get the api_keys row id from a raw secret key without setting session (stateless).
     * Used for audit logging so a request can be traced back to a specific key.
     */
    public function getIdFromApiKey(string $secretKey): ?int
    {
        if (!$this->config->get('api', 'enabled', false)) {
            return null;
        }

        try {
            $apiKey = $this->resolveUsableKey($secretKey);
            if ($apiKey === null) {
                return null;
            }

            return $apiKey->getId();
        } catch (Exception $e) {
            $this->logger->error('Failed to get id from API key: {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Resolve the permission scope of an API key (stateless, no session writes).
     *
     * Returns null when the key is missing/invalid or the API is disabled, in
     * which case the caller should fall back to an unrestricted scope (the key is
     * already rejected by authentication). A key with no restrictions yields a
     * scope where every zone and operation is allowed.
     *
     * @param string $secretKey The raw secret key from the request
     * @return ApiKeyScope|null The resolved scope, or null if it cannot be resolved
     */
    public function getScopeFromApiKey(string $secretKey): ?ApiKeyScope
    {
        if (!$this->config->get('api', 'enabled', false)) {
            return null;
        }

        try {
            $apiKey = $this->resolveUsableKey($secretKey);
            if ($apiKey === null) {
                return null;
            }

            $zoneIds = $this->apiKeyRepository->getZoneIds($apiKey->getId());

            return new ApiKeyScope(
                $zoneIds === [] ? null : $zoneIds,
                $apiKey->getAllowedOperations(),
                $apiKey->isReadonly()
            );
        } catch (Exception $e) {
            $this->logger->error('Failed to resolve API key scope: {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Resolve a key only when the key itself is usable and the user it was issued
     * to is still active. Deactivating a user has to revoke their keys: password
     * login already refuses an inactive account, so a key that skipped this check
     * kept the deactivated owner's permissions and zone scope.
     *
     * Fails closed - a key that cannot be attributed to a live user (no
     * created_by, or the row is gone) is rejected rather than let through unowned.
     */
    private function resolveUsableKey(string $secretKey): ?ApiKey
    {
        $apiKey = $this->apiKeyRepository->findBySecretKey($secretKey);
        if ($apiKey === null || !$apiKey->isValid()) {
            return null;
        }

        if (!$this->ownerIsActive($apiKey->getCreatedBy())) {
            $this->logger->warning('API key {id} rejected: owner is inactive or no longer exists', [
                'id' => $apiKey->getId()
            ]);
            return null;
        }

        return $apiKey;
    }

    private function ownerIsActive(?int $userId): bool
    {
        if ($userId === null) {
            return false;
        }

        // Fail closed on a lookup error: authenticate() has no try block of its
        // own, so a throw here would surface as a 500 instead of an auth failure.
        try {
            $stmt = $this->db->prepare("SELECT active FROM users WHERE id = :user_id");
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            $this->logger->error('Failed to verify API key owner: {error}', ['error' => $e->getMessage()]);
            return false;
        }

        return is_array($row) && (int)($row['active'] ?? 0) === 1;
    }

    /**
     * Whether the list names an operation that does not exist: dropping it could leave no
     * name at all, which stores the key as allowed to do everything.
     *
     * @param array<mixed>|null $operations
     */
    private function hasUnknownOperations(?array $operations): bool
    {
        if ($operations === null) {
            return false;
        }
        $known = array_filter($operations, static fn($op): bool => is_string($op) && in_array($op, ApiKeyScope::OPERATIONS, true));

        return count($known) !== count($operations);
    }

    private static function unknownOperationsMessage(): string
    {
        return sprintf(_('Invalid value for %s. Allowed values: %s.'), _('Allowed operations'), implode(', ', ApiKeyScope::OPERATIONS));
    }

    /**
     * Keep only recognised operation names; an empty/null result means "all".
     *
     * @param string[]|null $operations
     * @return string[]|null
     */
    private function sanitizeOperations(?array $operations): ?array
    {
        if ($operations === null) {
            return null;
        }

        $valid = array_values(array_intersect(ApiKeyScope::OPERATIONS, $operations));

        return $valid === [] ? null : $valid;
    }

    /**
     * Whether zone restrictions can be shown and changed; false until the one-time scope
     * move has run (see ApiKeyRepositoryInterface::zoneScopesReady()).
     */
    public function zoneScopesReady(): bool
    {
        return $this->apiKeyRepository->zoneScopesReady();
    }

    /**
     * Whether the key keeps a zone restriction the zone id upgrade could not map; it is stored as
     * zone id 0, which matches no zone, and the edit form cannot show it as selected.
     */
    public static function hasUnmappedZoneScope(ApiKey $apiKey): bool
    {
        return in_array(0, array_map('intval', $apiKey->getZoneIds() ?? []), true);
    }

    private static function zoneScopesNotReadyMessage(): string
    {
        return _('Zone restrictions cannot be saved until the zone ID upgrade has run. Check the error log.');
    }
}
