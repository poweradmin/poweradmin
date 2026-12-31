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

namespace Poweradmin\Domain\Model;

use DateTime;
use JsonSerializable;
use Poweradmin\Domain\Enum\ApiKeyStatus;

/**
 * An API key row: name, secret, creator, expiry, disabled flag and its read-only, operation and zone scopes.
 */
class ApiKey implements JsonSerializable
{
    private ?int $id = null;
    private string $name;
    private string $secretKey;
    private ?int $createdBy;
    private DateTime $createdAt;
    private ?DateTime $lastUsedAt = null;
    private bool $disabled = false;
    private ?DateTime $expiresAt = null;
    private string $creatorUsername = '';
    private string $creatorFullname = '';
    private bool $creatorActive = true;
    private bool $isReadonly = false;
    private ?int $permissionTemplateId = null;
    /** @var string[]|null Operations the key may perform; null means all */
    private ?array $allowedOperations = null;
    /** @var int[]|null Zones the key is restricted to; null/empty means no restriction */
    private ?array $zoneIds = null;

    /**
     * ApiKey constructor.
     *
     * @param string $name The name of the API key
     * @param string $secretKey The secret key used for authentication
     * @param int|null $createdBy User ID who created this key
     * @param DateTime|null $createdAt When the key was created
     * @param DateTime|null $lastUsedAt When the key was last used
     * @param bool $disabled Whether the key is disabled
     * @param DateTime|null $expiresAt When the key expires (null means no expiration)
     * @param int|null $id Optional ID if retrieved from database
     */
    public function __construct(
        string $name,
        string $secretKey,
        ?int $createdBy = null,
        ?DateTime $createdAt = null,
        ?DateTime $lastUsedAt = null,
        bool $disabled = false,
        ?DateTime $expiresAt = null,
        ?int $id = null
    ) {
        $this->name = $name;
        $this->secretKey = $secretKey;
        $this->createdBy = $createdBy;
        $this->createdAt = $createdAt ?? new DateTime();
        $this->lastUsedAt = $lastUsedAt;
        $this->disabled = $disabled;
        $this->expiresAt = $expiresAt;
        $this->id = $id;
    }

    /**
     * Generate a new random API key with 'pwa_' prefix
     *
     * @return string A random API key string with 'pwa_' prefix
     */
    public static function generateSecretKey(): string
    {
        return 'pwa_' . bin2hex(random_bytes(32));
    }

    /**
     * Gets the ID of this API key (null if not saved)
     *
     * @return int|null The ID of this API key
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Sets the ID of this API key
     *
     * @param int|null $id The ID to set
     */
    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    /**
     * Gets the name of this API key
     *
     * @return string The name of this API key
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Sets the name of this API key
     *
     * @param string $name The name to set
     */
    public function setName(string $name): void
    {
        $this->name = $name;
    }

    /**
     * Gets the secret key of this API key
     *
     * @return string The secret key
     */
    public function getSecretKey(): string
    {
        return $this->secretKey;
    }

    /**
     * Gets the user ID who created this API key
     *
     * @return int|null The user ID
     */
    public function getCreatedBy(): ?int
    {
        return $this->createdBy;
    }

    /**
     * Gets the creation date of this API key
     *
     * @return DateTime The creation date
     */
    public function getCreatedAt(): DateTime
    {
        return $this->createdAt;
    }

    /**
     * Gets the date this API key was last used
     *
     * @return DateTime|null The last used date, or null if never used
     */
    public function getLastUsedAt(): ?DateTime
    {
        return $this->lastUsedAt;
    }

    /**
     * Updates the last used timestamp to now
     */
    public function updateLastUsed(): void
    {
        $this->lastUsedAt = new DateTime();
    }

    /**
     * Checks if this API key is disabled
     *
     * @return bool True if this API key is disabled, false otherwise
     */
    public function isDisabled(): bool
    {
        return $this->disabled;
    }

    /**
     * Sets whether this API key is disabled
     *
     * @param bool $disabled True to disable this API key, false to enable it
     */
    public function setDisabled(bool $disabled): void
    {
        $this->disabled = $disabled;
    }

    /**
     * Gets the expiration date of this API key
     *
     * @return DateTime|null The expiration date, or null if it never expires
     */
    public function getExpiresAt(): ?DateTime
    {
        return $this->expiresAt;
    }

    /**
     * Sets the expiration date of this API key
     *
     * @param DateTime|null $expiresAt The expiration date to set
     */
    public function setExpiresAt(?DateTime $expiresAt): void
    {
        $this->expiresAt = $expiresAt;
    }

    /**
     * Checks if this API key has expired
     *
     * @return bool True if this API key has expired, false otherwise
     */
    public function hasExpired(): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        return $this->expiresAt < new DateTime();
    }


    /**
     * Checks if this API key is valid (not expired and not disabled)
     *
     * @return bool True if this API key is valid, false otherwise
     */
    public function isValid(): bool
    {
        return $this->status()->isUsable();
    }

    /**
     * Lifecycle state, derived from the disabled flag and the expiry date.
     * Disabled wins when both apply, matching what the key list displays.
     */
    public function status(): ApiKeyStatus
    {
        if ($this->isDisabled()) {
            return ApiKeyStatus::DISABLED;
        }

        return $this->hasExpired() ? ApiKeyStatus::EXPIRED : ApiKeyStatus::ACTIVE;
    }

    /**
     * Regenerate the secret key
     *
     * @return string The new secret key
     */
    public function regenerateSecretKey(): string
    {
        $this->secretKey = self::generateSecretKey();
        return $this->secretKey;
    }

    /**
     * Gets the creator username
     *
     * @return string The creator username
     */
    public function getCreatorUsername(): string
    {
        return $this->creatorUsername;
    }

    /**
     * Sets the creator username
     *
     * @param string $creatorUsername The creator username to set
     */
    public function setCreatorUsername(string $creatorUsername): void
    {
        $this->creatorUsername = $creatorUsername;
    }

    /**
     * Gets the creator fullname
     *
     * @return string The creator fullname
     */
    public function getCreatorFullname(): string
    {
        return $this->creatorFullname;
    }

    /**
     * Sets the creator fullname
     *
     * @param string $creatorFullname The creator fullname to set
     */
    public function setCreatorFullname(string $creatorFullname): void
    {
        $this->creatorFullname = $creatorFullname;
    }

    /**
     * Whether the key's creator exists and is active. Authentication refuses a key whose
     * creator is not, whatever status() says.
     */
    public function isCreatorActive(): bool
    {
        return $this->creatorActive;
    }

    public function setCreatorActive(bool $creatorActive): void
    {
        $this->creatorActive = $creatorActive;
    }

    /**
     * Whether this API key is restricted to read-only (view/GET) requests
     *
     * @return bool
     */
    public function isReadonly(): bool
    {
        return $this->isReadonly;
    }

    /**
     * Set whether this API key is restricted to read-only requests
     *
     * @param bool $isReadonly
     */
    public function setIsReadonly(bool $isReadonly): void
    {
        $this->isReadonly = $isReadonly;
    }

    /**
     * Operations the key may perform (view/create/update/delete); null means all
     *
     * @return string[]|null
     */
    public function getAllowedOperations(): ?array
    {
        return $this->allowedOperations;
    }

    /**
     * Set the operations the key may perform; null/empty means all
     *
     * @param string[]|null $allowedOperations
     */
    public function setAllowedOperations(?array $allowedOperations): void
    {
        $this->allowedOperations = ($allowedOperations === null || $allowedOperations === []) ? null : array_values($allowedOperations);
    }

    /**
     * Zones the key is restricted to; null/empty means no restriction
     *
     * @return int[]|null
     */
    public function getZoneIds(): ?array
    {
        return $this->zoneIds;
    }

    /**
     * Set the zones the key is restricted to; null/empty means no restriction
     *
     * @param int[]|null $zoneIds
     */
    public function setZoneIds(?array $zoneIds): void
    {
        $this->zoneIds = ($zoneIds === null || $zoneIds === []) ? null : array_values(array_map('intval', $zoneIds));
    }

    /** Compare persisted scopes conservatively: a template id represents a live policy, not today's grant set. */
    public function scopeIsWithin(self $ceiling): bool
    {
        if ($ceiling->isReadonly() && !$this->isReadonly()) {
            return false;
        }
        if ($ceiling->getPermissionTemplateId() !== null && $this->getPermissionTemplateId() !== $ceiling->getPermissionTemplateId()) {
            return false;
        }
        if ($ceiling->getExpiresAt() !== null && ($this->getExpiresAt() === null || $this->getExpiresAt() > $ceiling->getExpiresAt())) {
            return false;
        }
        return self::listIsWithin($this->getAllowedOperations(), $ceiling->getAllowedOperations())
            && self::listIsWithin($this->getZoneIds(), $ceiling->getZoneIds());
    }

    public function isUnrestrictedForDelegation(): bool
    {
        return !$this->isReadonly() && $this->getAllowedOperations() === null && $this->getZoneIds() === null
            && $this->getPermissionTemplateId() === null && $this->getExpiresAt() === null;
    }

    private static function listIsWithin(?array $requested, ?array $ceiling): bool
    {
        return $ceiling === null || ($requested !== null && array_diff($requested, $ceiling) === []);
    }

    public function getPermissionTemplateId(): ?int
    {
        return $this->permissionTemplateId;
    }

    public function setPermissionTemplateId(?int $id): void
    {
        $this->permissionTemplateId = $id;
    }

    /**
     * Specifies data which should be serialized to JSON
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            // Do not include secretKey in serialization for security
            'createdBy' => $this->createdBy,
            'createdAt' => $this->createdAt->format('Y-m-d H:i:s'),
            'lastUsedAt' => $this->lastUsedAt ? $this->lastUsedAt->format('Y-m-d H:i:s') : null,
            'disabled' => $this->disabled,
            'expiresAt' => $this->expiresAt ? $this->expiresAt->format('Y-m-d H:i:s') : null,
            // The three booleans below are one three-valued fact; `status` is the
            // one to read, they are kept for existing consumers.
            'status' => $this->status()->value,
            'isExpired' => $this->hasExpired(),
            'isValid' => $this->isValid(),
            'creatorUsername' => $this->creatorUsername,
            'creatorFullname' => $this->creatorFullname,
            'isReadonly' => $this->isReadonly,
            'permissionTemplateId' => $this->permissionTemplateId,
            'allowedOperations' => $this->allowedOperations,
            'zoneIds' => $this->zoneIds,
        ];
    }
}
