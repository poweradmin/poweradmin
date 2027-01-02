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

use InvalidArgumentException;
use Poweradmin\Domain\Config\ConfigurationInterface;

final class WebhookEndpoint
{
    private const EVENTS = [
        'zone_create', 'zone_delete', 'zone_metadata_edit', 'zone_comment_edit', 'zone_owner_add', 'zone_owner_remove',
        'zone_group_add', 'zone_group_remove', 'record_create', 'record_edit', 'record_delete',
        'user_create', 'user_edit', 'user_delete', 'group_create', 'group_edit', 'group_delete', 'group_member_add', 'group_member_remove',
    ];

    private function __construct(
        public readonly string $url,
        #[\SensitiveParameter] private readonly ?string $secret,
        private readonly ?string $secretFile,
        private readonly array $events,
        public readonly bool $includeContent,
        private readonly bool $allowPrivate
    ) {
    }

    /** @return array<string,self> */
    public static function configured(ConfigurationInterface $config): array
    {
        return self::parse(
            $config->get('webhooks', 'enabled', false),
            $config->get('webhooks', 'endpoints', []),
            $config->get('webhooks', 'max_pending', 10000)
        );
    }

    /** @return array<string,self> */
    public static function parse(mixed $enabled, #[\SensitiveParameter] mixed $endpoints, mixed $maxPending): array
    {
        if ($enabled === false) {
            return [];
        }
        if ($enabled !== true || !is_array($endpoints) || !$endpoints || !is_int($maxPending) || $maxPending < 1 || $maxPending > 1000000) {
            throw new InvalidArgumentException('Webhooks require enabled=true, at least one endpoint and max_pending between 1 and 1000000.');
        }

        $result = [];
        foreach ($endpoints as $name => $settings) {
            $url = $settings['url'] ?? null;
            $secret = $settings['secret'] ?? null;
            $file = $settings['secret_file'] ?? null;
            $events = $settings['events'] ?? null;
            $private = $settings['allow_private'] ?? false;
            $content = $settings['include_content'] ?? false;
            if (
                !is_string($name) || !preg_match('/^[a-z][a-z0-9_-]{0,62}$/D', $name)
                || !is_string($url) || !filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https'
                || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_FRAGMENT) !== null || str_contains($url, '\\')
                || !is_bool($private) || !is_bool($content) || !is_array($events) || !array_is_list($events) || !$events
                || ($file === null) === ($secret === null) || ($file !== null && (!is_string($file) || !str_starts_with($file, '/') || str_contains($file, "\0")))
                || ($secret !== null && (!is_string($secret) || strlen($secret) < 32 || strlen($secret) > 4096))
            ) {
                throw new InvalidArgumentException('Invalid webhook endpoint. Check the name, HTTPS URL, signing secret, flags and event list.');
            }
            foreach ($events as $event) {
                if (!in_array($event, self::EVENTS, true)) {
                    throw new InvalidArgumentException('Unknown webhook event type.');
                }
            }
            $host = trim((string)parse_url($url, PHP_URL_HOST), '[]');
            if (!$private && !self::publicHost($host)) {
                throw new InvalidArgumentException('Private webhook destinations require explicit permission.');
            }
            $result[$name] = new self($url, $secret, $file, $events, $content, $private);
        }
        return $result;
    }

    private static function publicHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return (bool)filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE);
        }
        // Exclude alternate numeric IPv4 spellings interpreted as literals by libcurl.
        return (bool)preg_match('/\.[a-z][a-z0-9-]*$/iD', $host) && !str_ends_with(strtolower($host), '.localhost');
    }

    /** @return list<string>|null null denies a non-public answer, an empty list leaves a literal or trusted destination alone. */
    public function resolve(): ?array
    {
        $host = trim((string)parse_url($this->url, PHP_URL_HOST), '[]');
        if ($this->allowPrivate || filter_var($host, FILTER_VALIDATE_IP)) {
            return [];
        }
        $answers = @dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = [];
        foreach ($answers ?: [] as $answer) {
            $ip = $answer['ip'] ?? $answer['ipv6'] ?? null;
            if ($ip === null) {
                continue;
            }
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                return null;
            }
            $addresses[] = str_contains($ip, ':') ? "[$ip]" : $ip;
        }
        if (!$addresses) {
            throw new \RuntimeException('Webhook DNS resolution failed.');
        }
        // Pin the verified address so a second lookup cannot send data to a different host.
        $port = parse_url($this->url, PHP_URL_PORT) ?? 443;
        return ["$host:$port:" . implode(',', $addresses)];
    }

    public function destination(): string
    {
        return hash('sha256', $this->url . ($this->includeContent ? '|content' : '|redacted'));
    }

    public function subscribes(string $prefix): bool
    {
        foreach ($this->events as $type) {
            if (str_starts_with($type, $prefix)) {
                return true;
            }
        }
        return false;
    }

    public function accepts(string $type): bool
    {
        return in_array($type, $this->events, true);
    }

    public function headers(string $payload, int $timestamp): array
    {
        $secret = $this->secret ?? trim((string)@file_get_contents((string)$this->secretFile, false, null, 0, 4097));
        if (strlen($secret) < 32 || strlen($secret) > 4096) {
            throw new \RuntimeException('Webhook signing secret unavailable or invalid.');
        }
        $signature = hash_hmac('sha256', "$timestamp.$payload", $secret);
        return ['Content-Type: application/json', "X-Poweradmin-Timestamp: $timestamp", "X-Poweradmin-Signature: sha256=$signature"];
    }
}
