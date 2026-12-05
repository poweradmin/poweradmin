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

namespace Poweradmin\Infrastructure\Session;

use Poweradmin\Domain\Port\SessionInterface;

/**
 * Remembers, per user session, the zones whose full body the PowerDNS API could not deliver
 * (timeout or oversized answer), together with the state they were in.
 *
 * Asking again only makes PowerDNS build the same multi-gigabyte answer a second time, so a
 * later full read is refused while the zone's state is unchanged. A remembered zone is retried
 * after a while, so one slow moment on a busy server does not lock a normal zone out.
 */
class LargeZoneRegistry
{
    private const SESSION_KEY = 'pdns_api_large_zones';

    /** Seconds a zone stays refused without a state change */
    public const RETRY_AFTER = 900;

    /** The read hit the size or time limit */
    public const REASON_TOO_LARGE = 'too_large';

    /** The read failed for another reason and was not repeated */
    public const REASON_FAILED = 'failed';

    /** A session that touches this many huge zones is not growing a list worth keeping */
    private const MAX_ENTRIES = 50;

    public function __construct(private readonly SessionInterface $session)
    {
    }

    public function knows(string $zoneName): bool
    {
        return isset($this->entries()[$zoneName]);
    }

    /** True when the zone is remembered as too large in exactly this state, and recently. */
    public function matches(string $zoneName, string $state): bool
    {
        $entry = $this->entries()[$zoneName] ?? null;

        return $entry !== null && $entry['state'] === $state && time() - $entry['at'] < self::RETRY_AFTER;
    }

    /** The remembered state while the retry window is open, else null. */
    public function freshState(string $zoneName): ?string
    {
        $entry = $this->entries()[$zoneName] ?? null;

        return $entry !== null && time() - $entry['at'] < self::RETRY_AFTER ? $entry['state'] : null;
    }

    /** Why the zone was remembered, or REASON_TOO_LARGE for an entry stored without one. */
    public function reason(string $zoneName): string
    {
        return $this->entries()[$zoneName]['reason'] ?? self::REASON_TOO_LARGE;
    }

    public function remember(string $zoneName, string $state, string $reason = self::REASON_TOO_LARGE): void
    {
        $entries = $this->entries();
        unset($entries[$zoneName]);
        $entries[$zoneName] = ['state' => $state, 'at' => time(), 'reason' => $reason];
        $this->session->set(self::SESSION_KEY, array_slice($entries, -self::MAX_ENTRIES, null, true));
    }

    /** Moves a remembered zone to a new state without renewing its retry window. */
    public function carry(string $zoneName, string $state): void
    {
        $entries = $this->entries();
        if (!isset($entries[$zoneName])) {
            return;
        }
        $entries[$zoneName]['state'] = $state;
        $this->session->set(self::SESSION_KEY, $entries);
    }

    public function forget(string $zoneName): void
    {
        $entries = $this->entries();
        if (!isset($entries[$zoneName])) {
            return;
        }
        unset($entries[$zoneName]);
        $this->session->set(self::SESSION_KEY, $entries);
    }

    /** @return array<string, array{state: string, at: int, reason?: string}> */
    private function entries(): array
    {
        $entries = $this->session->get(self::SESSION_KEY, []);

        return is_array($entries) ? $entries : [];
    }
}
