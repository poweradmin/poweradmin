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

final class RedisSessionConfig
{
    /** @param array<string, mixed> $settings */
    public static function isNative(#[\SensitiveParameter] array $settings): bool
    {
        if (!array_key_exists('session', $settings)) {
            return true;
        }

        $session = $settings['session'];
        return is_array($session) && (!array_key_exists('storage', $session) || $session['storage'] === 'native');
    }

    /** @param array<string, mixed> $settings */
    public static function fromSettings(#[\SensitiveParameter] array $settings): ?string
    {
        if (self::isNative($settings)) {
            return null;
        }
        $session = $settings['session'];
        if (!is_array($session)) {
            throw new SessionStorageException('Invalid session configuration.');
        }
        $storage = $session['storage'];
        if ($storage !== 'redis') {
            throw new SessionStorageException('session.storage must be native or redis.');
        }

        return self::savePath($session);
    }

    /** @param array<string, mixed> $settings */
    public static function savePath(#[\SensitiveParameter] array $settings): string
    {
        foreach (['redis_host', 'redis_port', 'redis_prefix', 'redis_username', 'redis_password', 'redis_tls', 'redis_ca'] as $name) {
            if (array_key_exists($name, $settings) && $settings[$name] === null) {
                throw new SessionStorageException("session.$name cannot be null.");
            }
        }

        $host = $settings['redis_host'] ?? '';
        $port = $settings['redis_port'] ?? 6379;
        $prefix = $settings['redis_prefix'] ?? 'poweradmin:';
        $user = $settings['redis_username'] ?? '';
        $password = $settings['redis_password'] ?? '';
        $ca = $settings['redis_ca'] ?? '';
        $tls = $settings['redis_tls'] ?? false;
        if (is_string($host) && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $host = "[$host]";
        } elseif (!is_string($host) || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new SessionStorageException('Invalid session.redis_host. Supply a hostname or IP address without a scheme.');
        }
        if ((!is_int($port) && !is_string($port)) || !filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])) {
            throw new SessionStorageException('Invalid session.redis_port.');
        }
        if (!is_string($prefix) || !preg_match('/^[a-zA-Z0-9:_.-]{1,128}$/D', $prefix)) {
            throw new SessionStorageException('Invalid session.redis_prefix.');
        }
        if (!is_string($user) || !is_string($password) || ($user !== '' && $password === '')) {
            throw new SessionStorageException('Invalid Redis session credentials.');
        }
        $tls = is_string($tls) && trim($tls) !== '' ? filter_var($tls, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) : $tls;
        if (!is_bool($tls)) {
            throw new SessionStorageException('Invalid session.redis_tls.');
        }
        if (!is_string($ca) || ($ca !== '' && (!$tls || !is_file($ca) || !is_readable($ca)))) {
            throw new SessionStorageException('session.redis_ca requires TLS and a readable CA file.');
        }

        $query = ['timeout' => 2, 'read_timeout' => 2, 'prefix' => $prefix];
        if ($password !== '') {
            $query['auth'] = $user === '' ? $password : [$user, $password];
        }
        if ($tls) {
            $query['stream'] = ['verify_peer' => true, 'verify_peer_name' => true];
            if ($ca !== '') {
                $query['stream']['cafile'] = $ca;
            }
        }

        return ($tls ? 'tls' : 'tcp') . "://$host:$port?" . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
