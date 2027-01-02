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

namespace Poweradmin\Infrastructure\Session;

use Throwable;

/**
 * Configure PhpRedis once per request. MFA closes and reopens the same PHP handler.
 */
final class RedisSessionStorage
{
    private function __construct()
    {
    }

    /** @param array<string, mixed> $settings */
    public static function configure(#[\SensitiveParameter] array $settings, bool $probe = false): ?self
    {
        $path = RedisSessionConfig::fromSettings($settings);
        if ($path === null) {
            return null;
        }
        if (session_status() !== PHP_SESSION_NONE) {
            throw new SessionStorageException('Redis sessions require session.auto_start to be disabled.');
        }
        if (version_compare((string) phpversion('redis'), '6.4.0', '<')) {
            throw new SessionStorageException('Redis sessions require PhpRedis 6.4.0 or later with session support.');
        }

        $timeout = $settings['interface']['session_timeout'] ?? 1800;
        if (!is_int($timeout) || $timeout < 1 || $timeout > 2147483647 - 300) {
            throw new SessionStorageException('Invalid interface.session_timeout for Redis sessions.');
        }

        $directives = [
            'session.save_handler' => 'redis',
            'session.save_path' => $path,
            'session.use_strict_mode' => '1',
            'session.gc_maxlifetime' => (string) ($probe ? 10 : $timeout + 300),
            'redis.session.locking_enabled' => '1',
            'redis.session.lock_failure_readonly' => '0',
            'redis.session.lock_wait_time' => '20000',
            'redis.session.lock_retries' => '50',
            'redis.session.lock_expire' => (string) ($probe ? 10 : max(60, (int) ini_get('redis.session.lock_expire'), (int) ini_get('max_execution_time') + 30)),
        ];
        foreach ($directives as $key => $value) {
            if (@ini_set($key, $value) === false) {
                throw new SessionStorageException("Cannot configure $key for Redis sessions.");
            }
        }

        $storage = new self();
        if (!$probe) {
            // A response can flush before shutdown, including redirects and streamed downloads.
            header_register_callback($storage->finish(...));
            register_shutdown_function($storage->finish(...));
        }
        return $storage;
    }

    /** @param callable(): bool $operation */
    public function run(callable $operation): void
    {
        // PHP may include the entire save path (including auth) in warnings, even on a true return.
        $warning = false;
        set_error_handler(static function () use (&$warning): bool {
            $warning = true;
            return true;
        });
        try {
            if ($operation() && !$warning) {
                return;
            }
        } catch (Throwable) {
            // Extension errors can contain credentials too. Never chain the original exception.
        } finally {
            restore_error_handler();
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_abort();
        }
        self::discardReplacementCookie();
        throw new SessionStorageException('Redis session operation failed.');
    }

    // A failed strict-mode lookup can queue a new cookie before PHP reports the read error.
    private static function discardReplacementCookie(): void
    {
        if (headers_sent()) {
            return;
        }

        $headers = headers_list();
        header_remove('Set-Cookie');
        foreach ($headers as $header) {
            if (stripos($header, 'Set-Cookie:') === 0 && stripos($header, 'Set-Cookie: ' . session_name() . '=') !== 0) {
                header($header, false);
            }
        }
    }

    private function finish(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        try {
            $this->run(static fn(): bool => session_write_close());
        } catch (SessionStorageException) {
            error_log('Redis session persistence failed.');
            if (!headers_sent()) {
                header_remove('Location');
                header('Cache-Control: no-store');
                http_response_code(503);
            }
        }
    }

    // Exercise the configured handler and its write permissions without opening a caller's session.
    public function probe(): bool
    {
        try {
            if (session_status() !== PHP_SESSION_NONE) {
                return false;
            }

            // Never adopt a request ID, even if PHP accepts IDs from query parameters.
            session_id(bin2hex(random_bytes(16)));
            $this->run(static fn(): bool => session_start(['use_cookies' => 0, 'cache_limiter' => '']));
            $session = new PhpSession($this);
            $session->set('probe', true);
            $session->writeClose();
            $session->start();
            $ok = $session->get('probe') === true;
            $session->destroy();
            return $ok;
        } catch (Throwable) {
            return false;
        }
    }
}
