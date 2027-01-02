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

use Closure;
use PDO;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use RuntimeException;
use Throwable;

final class WebhookWorker
{
    private const RETRY_DELAYS = [30, 120, 600, 3600, 14400];

    /** @param null|Closure(string,string,array):int $post */
    public function __construct(
        private readonly PDO $db,
        private readonly ConfigurationInterface $config,
        private readonly ?Closure $post = null
    ) {
    }

    /** @return array{delivered:int,retry:int,failed:int} */
    public function run(int $limit = 50): array
    {
        if ((new PdoTransaction($this->db))->inTransaction()) {
            throw new RuntimeException('Run the webhook worker outside a transaction.');
        }
        $endpoints = WebhookEndpoint::configured($this->config);
        if (!$endpoints || (!$this->post && !extension_loaded('curl'))) {
            throw new RuntimeException('Enable webhooks and install the PHP curl extension first.');
        }

        $counts = ['delivered' => 0, 'retry' => 0, 'failed' => 0];
        (new WebhookQueue($this->db))->prune();
        for ($i = 0; $i < $limit; $i++) {
            $now = time();
            $next = $this->db->prepare('SELECT * FROM webhook_deliveries WHERE failed_at IS NULL AND available_at <= ? ORDER BY available_at, event_id, endpoint LIMIT 1');
            $next->execute([$now]);
            $row = $next->fetch(PDO::FETCH_ASSOC);
            $next->closeCursor();
            if (!$row) {
                break;
            }

            // Claim with a bounded lease and fence late workers with the attempt number.
            $claim = $this->db->prepare('UPDATE webhook_deliveries SET attempts = attempts + 1, available_at = ?
                WHERE event_id = ? AND endpoint = ? AND attempts = ? AND available_at <= ? AND failed_at IS NULL');
            $claim->execute([$now + 60, $row['event_id'], $row['endpoint'], $row['attempts'], $now]);
            if ($claim->rowCount() !== 1) {
                continue;
            }

            $attempt = (int)$row['attempts'];
            $key = [$row['event_id'], $row['endpoint'], $attempt + 1];
            $endpoint = $endpoints[$row['endpoint']] ?? null;
            $status = 410;
            $error = $attempt > count(self::RETRY_DELAYS) ? 'attempts_exhausted' : 'subscription_changed';
            if ($endpoint && $endpoint->accepts($row['event_type']) && $endpoint->destination() === $row['destination'] && $attempt <= count(self::RETRY_DELAYS)) {
                try {
                    $headers = $endpoint->headers($row['payload'], $now);
                    $status = $this->post
                        ? ($this->post)($endpoint->url, $row['payload'], $headers)
                        : self::send($endpoint, $row['payload'], $headers);
                    $error = match ($status) {
                        -1 => 'blocked_destination',
                        0 => 'network',
                        default => 'http_' . $status,
                    };
                } catch (Throwable) {
                    $status = 0;
                    $error = 'delivery_error';
                }
            }

            $where = ' WHERE event_id = ? AND endpoint = ? AND attempts = ?';
            if ($status >= 200 && $status < 300) {
                $done = $this->db->prepare('DELETE FROM webhook_deliveries' . $where);
                $done->execute($key);
                $counts['delivered'] += $done->rowCount();
            } elseif (isset(self::RETRY_DELAYS[$attempt]) && ($status === 0 || $status >= 500 || in_array($status, [408, 429], true))) {
                $retry = $this->db->prepare('UPDATE webhook_deliveries SET available_at = ?, last_error = ?' . $where);
                $retry->execute([time() + self::RETRY_DELAYS[$attempt], $error, ...$key]);
                $counts['retry'] += $retry->rowCount();
            } else {
                $failed = $this->db->prepare('UPDATE webhook_deliveries SET failed_at = ?, last_error = ?' . $where);
                $failed->execute([time(), $error, ...$key]);
                $counts['failed'] += $failed->rowCount();
            }
        }
        // A single optional write per completed batch. Metrics must never trigger redelivery.
        if (array_sum($counts) > 0 && $this->config->get('metrics', 'enabled', false)) {
            try {
                $update = $this->db->prepare('UPDATE webhook_totals SET delivered = delivered + ?, retried = retried + ?, failed = failed + ? WHERE id = 1');
                $update->execute([$counts['delivered'], $counts['retry'], $counts['failed']]);
            } catch (Throwable) {
                error_log('Poweradmin: unable to update webhook delivery counters.');
            }
        }
        return $counts;
    }

    private static function send(WebhookEndpoint $endpoint, string $payload, array $headers): int
    {
        $addresses = $endpoint->resolve();
        if ($addresses === null) {
            return -1;
        }
        $curl = curl_init($endpoint->url);
        if (!$curl) {
            return 0;
        }
        $ready = curl_setopt_array($curl, [
            CURLOPT_RESOLVE => $addresses,
            CURLOPT_PROXY => '',
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static fn($handle, string $chunk) => strlen($chunk),
        ]);
        if (!$ready) {
            return 0;
        }
        if (curl_exec($curl) === false) {
            return 0;
        }
        return (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    }
}
