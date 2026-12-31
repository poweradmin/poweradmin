<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2027 Poweradmin Development Team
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

/**
 * Immutable description of what an API key is allowed to do.
 *
 * A key with no restrictions ({@see self::unrestricted()}) behaves exactly like
 * a pre-scope key: every zone and every operation is permitted. Restrictions are
 * additive guards layered on top of the creating user's own permissions - they can
 * only narrow access, never widen it.
 */
final readonly class ApiKeyScope
{
    /** @var array<string, true>|null */
    private ?array $owners;
    /** @var array<string, true>|null */
    private ?array $types;
    /** @var array<string, true>|null */
    private ?array $ownerZones;

    public const OP_VIEW = 'view';
    public const OP_CREATE = 'create';
    public const OP_UPDATE = 'update';
    public const OP_DELETE = 'delete';

    public const OPERATIONS = [self::OP_VIEW, self::OP_CREATE, self::OP_UPDATE, self::OP_DELETE];

    /**
     * @param int[]|null $zoneIds Zones the key may touch; null means no zone restriction
     * @param string[]|null $operations Operations the key may perform; null means all
     * @param bool $isReadonly When true, only view (GET) requests are allowed
     * @param string[]|null $recordNames Exact fully qualified owners, null for all names
     * @param string[]|null $recordTypes Record type allowlist, null for all types
     */
    public function __construct(
        private ?array $zoneIds,
        private ?array $operations,
        private bool $isReadonly,
        ?array $recordNames = null,
        private bool $acmeOnly = false,
        ?array $recordTypes = null
    ) {
        $owners = [];
        foreach ($recordNames ?? [] as $name) {
            $owner = self::canonicalOwner($name);
            if ($owner !== null) {
                $owners[$owner] = true;
            }
        }
        $this->owners = $recordNames === null ? null : $owners;
        $types = [];
        foreach ($recordTypes ?? [] as $type) {
            $type = self::canonicalRecordType($type);
            if ($type !== null) {
                $types[$type] = true;
            }
        }
        $this->types = $recordTypes === null ? null : $types;

        // A zone can contain an allowed owner even before its first record is created.
        $zones = [];
        foreach (array_keys($owners) as $owner) {
            $owner = (string)$owner;
            $name = $owner;
            while (true) {
                if (!$this->acmeOnly || str_starts_with($owner, '_acme-challenge.')) {
                    $zones[$name] = true;
                }
                $dot = strpos($name, '.');
                if ($dot === false) {
                    break;
                }
                $name = substr($name, $dot + 1);
            }
        }
        $this->ownerZones = $recordNames === null ? null : $zones;
    }

    /**
     * A scope that permits everything (the implicit scope of a key with no restrictions).
     */
    public static function unrestricted(): self
    {
        return new self(null, null, false);
    }

    /**
     * Map an HTTP method to the operation it represents.
     */
    public static function methodToOperation(string $method): string
    {
        return match (strtoupper($method)) {
            'POST' => self::OP_CREATE,
            'PUT', 'PATCH' => self::OP_UPDATE,
            'DELETE' => self::OP_DELETE,
            default => self::OP_VIEW,
        };
    }

    /**
     * Whether the operation behind the given HTTP method is allowed by this scope.
     * Convenience wrapper for endpoints whose HTTP method maps directly to one
     * operation; mixed-action endpoints should call {@see self::isOperationTypeAllowed()}.
     */
    public function isOperationAllowed(string $method): bool
    {
        return $this->isOperationTypeAllowed(self::methodToOperation($method));
    }

    /**
     * Whether a specific operation (view/create/update/delete) is allowed by this
     * scope. Use this for endpoints where the HTTP method does not determine the
     * operation - e.g. bulk record changes or dynamic DNS upserts.
     */
    public function isOperationTypeAllowed(string $operation): bool
    {
        if ($this->isReadonly && $operation !== self::OP_VIEW) {
            return false;
        }

        if ($this->operations === null) {
            return true;
        }

        return in_array($operation, $this->operations, true);
    }

    /**
     * Whether the given zone is within this scope.
     */
    public function isZoneAllowed(int $zoneId): bool
    {
        if ($this->zoneIds === null) {
            return true;
        }

        return in_array($zoneId, $this->zoneIds, true);
    }

    public function hasRecordRestriction(): bool
    {
        return $this->owners !== null || $this->types !== null || $this->acmeOnly;
    }

    public function hasRecordNameRestriction(): bool
    {
        return $this->owners !== null;
    }

    public function isZoneNameAllowed(string $zone): bool
    {
        if ($this->ownerZones === null) {
            return true;
        }
        $name = self::canonicalOwner($zone);
        return $name !== null && isset($this->ownerZones[$name]);
    }

    public static function canonicalRecordType(string $type): ?string
    {
        $type = strtoupper(trim($type));
        if (!preg_match('/^[A-Z][A-Z0-9]{0,62}$/D', $type)) {
            return null;
        }
        if (preg_match('/^TYPE([0-9]+)$/D', $type, $matches) && (int)$matches[1] > 65535) {
            return null;
        }
        return $type;
    }

    /** The caller also checks zone and operation permissions. Pass absolute ASCII names. */
    public function isRecordAllowed(string $name, string $type, ?string $zone): bool
    {
        if (!$this->hasRecordRestriction()) {
            return true;
        }

        $owner = self::canonicalOwner($name);
        if ($owner === null) {
            return false;
        }
        // Dynamic DNS resolves the zone separately and only accepts address records.
        $suffix = $zone === null ? null : self::canonicalOwner($zone);
        if ($zone !== null && ($suffix === null || ($owner !== $suffix && !str_ends_with($owner, '.' . $suffix)))) {
            return false;
        }
        $recordType = self::canonicalRecordType($type);
        if ($this->acmeOnly && (!str_starts_with($owner, '_acme-challenge.') || $recordType !== 'TXT')) {
            return false;
        }
        return ($this->owners === null || isset($this->owners[$owner]))
            && ($this->types === null || ($recordType !== null && isset($this->types[$recordType])));
    }

    /** A wildcard is a literal DNS owner, never a glob. */
    public static function canonicalOwner(string $name): ?string
    {
        $name = strtolower(str_ends_with($name, '.') ? substr($name, 0, -1) : $name);
        if (strlen($name) > 253) {
            return null;
        }
        foreach (explode('.', $name) as $index => $label) {
            if ($index === 0 && $label === '*') {
                continue;
            }
            if (!preg_match('/^[a-z0-9_-]{1,63}$/D', $label)) {
                return null;
            }
        }
        return $name;
    }

    public function hasZoneRestriction(): bool
    {
        return $this->zoneIds !== null;
    }

    /**
     * @return int[]|null
     */
    public function getZoneIds(): ?array
    {
        return $this->zoneIds;
    }

    /**
     * @return string[]|null
     */
    public function getOperations(): ?array
    {
        return $this->operations;
    }

    public function isReadonly(): bool
    {
        return $this->isReadonly;
    }
}
