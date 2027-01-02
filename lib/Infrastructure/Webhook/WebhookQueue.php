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

namespace Poweradmin\Infrastructure\Webhook;

use PDO;
use Poweradmin\Domain\Config\ConfigurationInterface;

final class WebhookQueue
{
    public function __construct(private readonly PDO $db, private readonly ?ConfigurationInterface $config = null)
    {
    }

    public function hasCapacity(string $endpoint, int $limit): bool
    {
        if ($limit < 1) {
            return false;
        }
        $query = $this->db->prepare('SELECT 1 FROM webhook_deliveries WHERE endpoint = ? AND failed_at IS NULL LIMIT 1 OFFSET ?');
        $query->bindValue(1, $endpoint);
        $query->bindValue(2, $limit - 1, PDO::PARAM_INT);
        $query->execute();
        return $query->fetchColumn() === false;
    }

    /** @return array{pending:int,failed:int,oldest_pending_seconds:int} */
    public function summary(): array
    {
        $row = $this->db->query('SELECT COUNT(*) AS total, COUNT(failed_at) AS failed,
            MIN(CASE WHEN failed_at IS NULL THEN created_at END) AS oldest FROM webhook_deliveries')->fetch(PDO::FETCH_ASSOC);
        return [
            'pending' => (int)$row['total'] - (int)$row['failed'],
            'failed' => (int)$row['failed'],
            'oldest_pending_seconds' => $row['oldest'] === null ? 0 : max(0, time() - (int)$row['oldest']),
        ];
    }

    /** @return list<list<string|null>> */
    public function recentFailures(): array
    {
        return $this->db->query('SELECT event_id, endpoint, last_error FROM webhook_deliveries
            WHERE failed_at IS NOT NULL ORDER BY failed_at DESC, event_id, endpoint LIMIT 50')->fetchAll(PDO::FETCH_NUM);
    }

    public function retry(string $eventId, string $endpoint): bool
    {
        if ($this->config === null) {
            return false;
        }
        $target = WebhookEndpoint::configured($this->config)[$endpoint] ?? null;
        if (!$target || !$this->hasCapacity($endpoint, $this->config->get('webhooks', 'max_pending', 10000))) {
            return false;
        }

        // Do not resurrect a removed subscription or send old data to a new destination.
        $query = $this->db->prepare('SELECT event_type FROM webhook_deliveries WHERE event_id = ? AND endpoint = ? AND failed_at IS NOT NULL');
        $query->execute([$eventId, $endpoint]);
        $type = $query->fetchColumn();
        $query->closeCursor();
        if (!is_string($type) || !$target->accepts($type)) {
            return false;
        }

        $update = $this->db->prepare('UPDATE webhook_deliveries SET attempts = 0, available_at = ?, failed_at = NULL, last_error = NULL
            WHERE event_id = ? AND endpoint = ? AND destination = ? AND failed_at IS NOT NULL');
        $update->execute([time(), $eventId, $endpoint, $target->destination()]);
        return $update->rowCount() === 1;
    }

    public function prune(): int
    {
        $delete = $this->db->prepare('DELETE FROM webhook_deliveries WHERE failed_at < ?');
        $delete->execute([time() - 604800]);
        return $delete->rowCount();
    }
}
