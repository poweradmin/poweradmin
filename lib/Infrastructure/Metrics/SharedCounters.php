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

namespace Poweradmin\Infrastructure\Metrics;

use PDO;
use PDOException;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Enum\LoginAttemptStage;
use Poweradmin\Infrastructure\Database\DatabaseCredentialMapper;
use Poweradmin\Infrastructure\Database\PDODatabaseConnection;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use RuntimeException;
use Throwable;

final class SharedCounters
{
    private const BUCKETS_MS = [10, 25, 50, 100, 250, 500, 1000, 2500, 5000];

    public function __construct(private readonly PDO $db, private readonly ?ConfigurationInterface $config = null)
    {
    }

    public static function enabled(ConfigurationInterface $config): bool
    {
        return $config->get('metrics', 'enabled', false) && $config->get('metrics', 'counters', false);
    }

    public static function forConfig(PDO $db, ConfigurationInterface $config): ?self
    {
        return self::enabled($config) ? new self($db, $config) : null;
    }

    public function request(string $surface, int $status, int $microseconds): void
    {
        if (in_array($surface, ['web', 'api', 'internal'], true) && $status >= 100 && $status < 600) {
            $this->increment($surface . ':' . intdiv($status, 100) . 'xx', max(0, $microseconds));
        }
    }

    public function loginFailure(string $stage): void
    {
        if (LoginAttemptStage::isValid($stage)) {
            $this->increment('login:' . $stage, 0);
        }
    }

    private function increment(string $key, int $microseconds): void
    {
        try {
            // Increment exactly one disjoint bucket. Scrapes calculate cumulative buckets.
            $bucket = '';
            if (!str_starts_with($key, 'login:')) {
                foreach (self::BUCKETS_MS as $ms) {
                    if ($microseconds <= $ms * 1000) {
                        $bucket = ", bucket_{$ms} = bucket_{$ms} + 1";
                        break;
                    }
                }
            }

            $db = $this->connection();
            $this->update($db, $key, $microseconds, $bucket);
        } catch (Throwable) {
            // A contended row may still allow the independent error row to be written.
            if (isset($db)) {
                try {
                    $this->update($db, 'store:errors', 0);
                    return;
                } catch (Throwable) {
                    // The store itself is unavailable.
                }
            }
            // Never disclose the exception, credentials or request attributes in this fallback.
            error_log('Poweradmin dropped a metrics update. Check the counter schema, grants and database contention.');
        }
    }

    private function connection(): PDO
    {
        if (!(new PdoTransaction($this->db))->inTransaction()) {
            return $this->db;
        }

        // Do not write into a caller's transaction, including a raw SQLite BEGIN IMMEDIATE.
        if ($this->config === null) {
            throw new RuntimeException('An independent metrics connection needs database settings.');
        }
        $credentials = DatabaseCredentialMapper::mapCredentials($this->config);
        $credentials['db_connect_timeout'] = 1;
        $credentials['db_sqlite_wal'] = false;
        $credentials['db_sqlite_busy_timeout'] = 25;
        return (new PDODatabaseConnection())->connect($credentials);
    }

    private function update(PDO $db, string $key, ?int $elapsed = null, string $bucket = ''): void
    {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $timeout = null;
        if ($driver === 'sqlite') {
            $timeout = (int)$db->query('PRAGMA busy_timeout')->fetchColumn();
            $db->exec('PRAGMA busy_timeout = 25');
        } else {
            $db->beginTransaction();
        }

        try {
            if ($driver === 'pgsql') {
                $db->exec("SET LOCAL lock_timeout = '25ms'");
            } elseif ($driver === 'mysql') {
                // InnoDB lock_wait_timeout only takes whole seconds. Acquire the row without waiting.
                $this->lockCounter($db, $key);
            }
            if ($elapsed === null) {
                // Exercise UPDATE permission and locking without changing any counter.
                $db->exec("UPDATE metrics_counters SET total = total WHERE metric_key = 'store:errors'");
            } else {
                $statement = $db->prepare('UPDATE metrics_counters SET total = total + 1, duration_us = duration_us + :elapsed' . $bucket . ' WHERE metric_key = :key');
                $statement->bindValue(':elapsed', $elapsed, PDO::PARAM_INT);
                $statement->bindValue(':key', $key);
                $statement->execute();
                if ($statement->rowCount() !== 1) {
                    throw new RuntimeException('Counter row missing.');
                }
            }
            if ($driver !== 'sqlite') {
                $db->commit();
            }
        } finally {
            if ($timeout !== null) {
                $db->exec('PRAGMA busy_timeout = ' . $timeout);
            } elseif ($db->inTransaction()) {
                $db->rollBack();
            }
        }
    }

    private function lockCounter(PDO $db, string $key): void
    {
        $lock = $db->prepare('SELECT metric_key FROM metrics_counters WHERE metric_key = ? FOR UPDATE NOWAIT');
        // Retry only transient row contention. MySQL reports 3572, MariaDB reports 1205.
        for ($attempt = 0;; $attempt++) {
            try {
                $lock->execute([$key]);
                $lock->closeCursor();
                return;
            } catch (PDOException $error) {
                if ($attempt >= 5 || !in_array($error->errorInfo[1] ?? null, [1205, 3572], true)) {
                    throw $error;
                }
                usleep(random_int(250, 750) << $attempt);
            }
        }
    }

    public function collect(): array
    {
        $errors = null;
        $requests = $duration = $failures = $histogram = [];
        $up = false;
        try {
            $db = $this->connection();
            $this->update($db, 'store:errors');
            $columns = 'bucket_' . implode(', bucket_', self::BUCKETS_MS);
            foreach ($db->query("SELECT metric_key, total, duration_us, $columns FROM metrics_counters ORDER BY metric_key") as $row) {
                $key = $row['metric_key'];
                if (preg_match('/^(web|api|internal):([1-5]xx)$/D', $key, $matches)) {
                    $labels = ['surface' => $matches[1], 'status_class' => $matches[2]];
                    $requests[] = ['labels' => $labels, 'value' => (int)$row['total']];
                    $duration[] = ['labels' => $labels, 'value' => $row['duration_us'] / 1000000];
                    $count = 0;
                    foreach (self::BUCKETS_MS as $ms) {
                        $count += (int)$row["bucket_$ms"];
                        $histogram[] = ['suffix' => '_bucket', 'labels' => $labels + ['le' => (string)($ms / 1000)], 'value' => $count];
                    }
                    $histogram[] = ['suffix' => '_bucket', 'labels' => $labels + ['le' => '+Inf'], 'value' => (int)$row['total']];
                    $histogram[] = ['suffix' => '_sum', 'labels' => $labels, 'value' => $row['duration_us'] / 1000000];
                    $histogram[] = ['suffix' => '_count', 'labels' => $labels, 'value' => (int)$row['total']];
                } elseif ($key === 'store:errors') {
                    $errors = (int)$row['total'];
                } elseif (str_starts_with($key, 'login:') && LoginAttemptStage::isValid(substr($key, 6))) {
                    $failures[] = ['labels' => ['stage' => substr($key, 6)], 'value' => (int)$row['total']];
                }
            }
            $up = $errors !== null && count($requests) === 15 && count($failures) === count(LoginAttemptStage::cases());
        } catch (Throwable) {
            // Keep the existing gauges available during a rolling upgrade.
        }

        $store = ['name' => 'poweradmin_metrics_store_up', 'type' => 'gauge', 'help' => 'Whether the shared counter table is readable, complete and accepts an update probe.', 'samples' => [['value' => (int)$up]]];
        if (!$up) {
            return [$store];
        }

        return [
            $store,
            ['name' => 'poweradmin_metrics_store_errors_total', 'type' => 'counter', 'help' => 'Dropped updates when the separate error row was writable.', 'samples' => [['value' => $errors]]],
            ['name' => 'poweradmin_http_requests_total', 'type' => 'counter', 'help' => 'Completed HTTP requests excluding probes.', 'samples' => $requests],
            ['name' => 'poweradmin_http_request_duration_seconds_total', 'type' => 'counter', 'help' => 'Cumulative HTTP processing time in seconds.', 'samples' => $duration],
            ['name' => 'poweradmin_http_request_duration_seconds', 'type' => 'histogram', 'help' => 'HTTP processing time in seconds.', 'samples' => $histogram],
            ['name' => 'poweradmin_login_failures_total', 'type' => 'counter', 'help' => 'Rejected credentials by verification stage.', 'samples' => $failures],
        ];
    }
}
