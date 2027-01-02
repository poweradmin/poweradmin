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
use Poweradmin\Domain\Port\ActorInterface;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use Throwable;

final class WebhookOutbox
{
    private function __construct(
        private readonly PDO $db,
        private readonly ActorInterface $actor,
        private readonly array $endpoints,
        private readonly int $maxPending
    ) {
    }

    public static function forConfig(PDO $db, ConfigurationInterface $config, ActorInterface $actor): ?self
    {
        try {
            $endpoints = WebhookEndpoint::configured($config);
        } catch (\InvalidArgumentException) {
            // ConfigValidator reports invalid subscriptions during boot.
            return null;
        }
        return $endpoints ? new self($db, $actor, $endpoints, $config->get('webhooks', 'max_pending', 10000)) : null;
    }

    public function subscribes(string $prefix): bool
    {
        foreach ($this->endpoints as $endpoint) {
            if ($endpoint->subscribes($prefix)) {
                return true;
            }
        }
        return false;
    }

    /** @template T
     * @param callable(): T $write
     * @return T
     */
    public function transaction(callable $write): mixed
    {
        $transaction = new PdoTransaction($this->db);
        if ($transaction->inTransaction()) {
            return $write();
        }
        $transaction->begin();
        try {
            $result = $write();
            $transaction->commit();
            return $result;
        } catch (Throwable $exception) {
            if ($transaction->inTransaction()) {
                $transaction->rollBack();
            }
            throw $exception;
        }
    }

    public function snapshot(string $entity, int $id): ?array
    {
        if (!$this->subscribes($entity . '_')) {
            return null;
        }
        // Fingerprint private profile fields only to identify changes. Never select credentials.
        $sql = match ($entity) {
            'user' => 'SELECT id, username, active, perm_templ, auth_method, max_zones, email, fullname, description FROM users WHERE id = ?',
            'group' => 'SELECT id, name, description, perm_templ, max_zones FROM user_groups WHERE id = ?',
            default => throw new \InvalidArgumentException('Unsupported webhook account type.'),
        };
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(1, $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        if ($entity === 'user') {
            foreach (['email', 'fullname', 'description'] as $name) {
                $row[$name] = hash('sha256', (string)$row[$name]);
            }
        }
        return $row;
    }

    public function account(string $entity, int $id, ?array $before, bool $passwordChanged = false): void
    {
        $after = $this->snapshot($entity, $id);
        if ($before === $after && (!$passwordChanged || !$after)) {
            return;
        }
        $action = $before === null ? 'create' : ($after === null ? 'delete' : 'edit');
        $changed = $before && $after ? array_keys(array_diff_assoc($after, $before)) : [];
        if ($passwordChanged) {
            $changed[] = 'password';
        }
        if ($entity === 'user') {
            $private = ['email' => true, 'fullname' => true, 'description' => true];
            $before = $before === null ? null : array_diff_key($before, $private);
            $after = $after === null ? null : array_diff_key($after, $private);
        }
        $this->enqueue($entity . '_' . $action, $before, $after, null, $changed);
    }

    public function enqueue(string $type, ?array $before, ?array $after, ?int $zoneId = null, array $changed = []): void
    {
        $targets = array_filter($this->endpoints, static fn(WebhookEndpoint $endpoint) => $endpoint->accepts($type));
        if (!$targets) {
            return;
        }
        $id = bin2hex(random_bytes(16));
        $now = time();
        $event = [
            'id' => $id,
            'type' => $type,
            'created_at' => gmdate(DATE_ATOM, $now),
            'actor' => ['id' => $this->actor->userId(), 'username' => $this->actor->username() ?? 'system'],
            'zone_id' => $zoneId,
            'changed_fields' => $changed,
        ];

        foreach ($targets as $name => $endpoint) {
            $snapshots = ['before' => $before, 'after' => $after];
            if (!$endpoint->includeContent) {
                foreach (array_keys($snapshots) as $side) {
                    unset($snapshots[$side]['content'], $snapshots[$side]['comment'], $snapshots[$side]['metadata'], $snapshots[$side]['description']);
                }
            }
            $this->store($name, $endpoint, $event + $snapshots, $now);
        }
    }

    private function store(string $name, WebhookEndpoint $endpoint, array $event, int $now): void
    {
        // A failed INSERT aborts a PostgreSQL transaction without a savepoint. Keep the audit write independent.
        $savepoint = false;
        try {
            if ((new PdoTransaction($this->db))->inTransaction()) {
                $this->db->exec('SAVEPOINT pa_webhook');
                $savepoint = true;
            }
            if ((new WebhookQueue($this->db))->hasCapacity($name, $this->maxPending)) {
                $payload = json_encode($event, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $insert = $this->db->prepare('INSERT INTO webhook_deliveries (event_id, endpoint, destination, event_type, payload, created_at, available_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
                $insert->execute([$event['id'], $name, $endpoint->destination(), $event['type'], $payload, $now, $now]);
            } else {
                error_log("Poweradmin: webhook queue full for $name, event discarded.");
            }
        } catch (Throwable) {
            if ($savepoint) {
                $this->db->exec('ROLLBACK TO SAVEPOINT pa_webhook');
            }
            error_log("Poweradmin: failed to enqueue webhook for $name.");
        } finally {
            if ($savepoint) {
                $this->db->exec('RELEASE SAVEPOINT pa_webhook');
            }
        }
    }
}
