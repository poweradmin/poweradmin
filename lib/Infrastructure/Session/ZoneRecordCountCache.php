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
 * Remembers, per user session, how many records a zone held at a given serial. The zone list
 * shows it while the serial is unchanged, since the API cannot count without a download.
 */
class ZoneRecordCountCache
{
    private const SESSION_KEY = 'pdns_api_zone_record_counts';

    private const MAX_ENTRIES = 200;

    public function __construct(private readonly SessionInterface $session)
    {
    }

    public function remember(string $zoneName, int $serial, int $count): void
    {
        // Serial 0 means no SOA or an unmanaged serial, which proves nothing about the content
        if ($serial === 0) {
            return;
        }
        $entries = $this->entries();
        unset($entries[$zoneName]);
        $entries[$zoneName] = ['serial' => $serial, 'count' => $count];
        $this->session->set(self::SESSION_KEY, array_slice($entries, -self::MAX_ENTRIES, null, true));
    }

    /** Drops the entries whose zone name satisfies the test. */
    public function forgetWhere(callable $matches): void
    {
        $entries = $this->entries();
        $kept = array_filter($entries, static fn(string $name): bool => !$matches($name), ARRAY_FILTER_USE_KEY);
        if (count($kept) !== count($entries)) {
            $this->session->set(self::SESSION_KEY, $kept);
        }
    }

    /** The remembered count, only while the zone still has the serial it was counted at. */
    public function get(string $zoneName, int $serial): ?int
    {
        $entry = $this->entries()[$zoneName] ?? null;
        if ($serial === 0) {
            return null;
        }

        return $entry !== null && $entry['serial'] === $serial ? $entry['count'] : null;
    }

    /** @return array<string, array{serial: int, count: int}> */
    private function entries(): array
    {
        $entries = $this->session->get(self::SESSION_KEY, []);

        return is_array($entries) ? $entries : [];
    }
}
