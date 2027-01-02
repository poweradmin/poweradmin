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

declare(strict_types=1);

namespace unit\Infrastructure\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Poweradmin\Infrastructure\Session\RedisSessionStorage;
use RuntimeException;
use Poweradmin\Infrastructure\Session\RedisSessionConfig;
use Poweradmin\Infrastructure\Configuration\ConfigValidator;

final class RedisSessionStorageTest extends TestCase
{
    public function testNativePreservesTheOperatorsHandlerEvenWithoutPhpRedis(): void
    {
        $before = [session_module_name(), session_save_path(), ini_get('redis.session.locking_enabled')];
        foreach ([[], ['session' => ['storage' => 'native', 'redis_host' => 'bad/path']]] as $settings) {
            self::assertNull(RedisSessionStorage::configure($settings));
            self::assertSame($before, [session_module_name(), session_save_path(), ini_get('redis.session.locking_enabled')]);
        }
    }

    #[RunInSeparateProcess]
    public function testRedisDoesNotFallBackToFilesWhenUnavailable(): void
    {
        $config = ['session' => ['storage' => 'redis', 'redis_host' => '127.0.0.1', 'redis_port' => 1]];
        if (version_compare((string) phpversion('redis'), '6.4.0', '<')) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('PhpRedis');
            RedisSessionStorage::configure($config);
            return;
        }

        $storage = RedisSessionStorage::configure($config, true);
        self::assertNotNull($storage);
        self::assertSame('10', ini_get('session.gc_maxlifetime'));
        self::assertSame('10', ini_get('redis.session.lock_expire'));
        self::assertFalse($storage->probe());
        self::assertSame('redis', session_module_name());
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testExplicitNullIsNeverTreatedAsAnAbsentSetting(): void
    {
        $cases = [null, ['storage' => null]];
        foreach (['redis_host', 'redis_port', 'redis_tls', 'redis_ca', 'redis_prefix', 'redis_username', 'redis_password'] as $name) {
            $cases[] = [$name => null, 'storage' => 'redis'] + ['redis_host' => 'store', 'redis_password' => 'private'];
        }
        foreach ($cases as $session) {
            $validator = new ConfigValidator(['session' => $session]);
            self::assertFalse($validator->validate());
            self::assertArrayHasKey('session', $validator->getErrors());
            self::assertStringNotContainsString('private', $validator->getErrors()['session']);
        }
    }

    public function testUnknownStorageIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('session.storage');
        RedisSessionStorage::configure(['session' => ['storage' => 'memcached']]);
    }

    public function testPlainAndPasswordOnlyConnections(): void
    {
        $settings = ['redis_host' => 'localhost'];
        self::assertSame('tcp://localhost:6379?timeout=2&read_timeout=2&prefix=poweradmin%3A', RedisSessionConfig::savePath($settings));
        self::assertStringEndsWith('&auth=a%20b%2Bc', RedisSessionConfig::savePath($settings + ['redis_password' => 'a b+c']));
        self::assertStringStartsWith('tcp://[::1]:6379?', RedisSessionConfig::savePath(['redis_host' => '::1']));
    }

    public function testTlsVerifiesThePeerAndCredentialsCannotChangeOptions(): void
    {
        $path = RedisSessionConfig::savePath([
            'redis_host' => 'store.example',
            'redis_port' => '6380',
            'redis_tls' => 'true',
            'redis_ca' => __FILE__,
            'redis_prefix' => 'tenant:',
            'redis_username' => 'user&prefix=other',
            'redis_password' => "a#?=+, '\\&stream[verify_peer]=0",
        ]);
        self::assertStringStartsWith('tls://store.example:6380?', $path);
        parse_str(explode('?', $path)[1], $query);
        self::assertSame(['user&prefix=other', "a#?=+, '\\&stream[verify_peer]=0"], $query['auth']);
        self::assertSame('tenant:', $query['prefix']);
        self::assertSame(['verify_peer' => '1', 'verify_peer_name' => '1', 'cafile' => __FILE__], $query['stream']);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidSettings(): iterable
    {
        yield 'empty host' => ['redis_host', ''];
        yield 'multiple stores' => ['redis_host', 'host,other'];
        yield 'query injection' => ['redis_host', 'host?auth=bad'];
        yield 'scheme' => ['redis_host', 'tcp://store'];
        yield 'zero' => ['redis_port', 0];
        yield 'too high' => ['redis_port', 65536];
        yield 'port injection' => ['redis_port', '6379?prefix='];
        yield 'no namespace' => ['redis_prefix', ''];
        yield 'wildcard' => ['redis_prefix', '*'];
        yield 'credentials' => ['redis_username', 'missing-password'];
        yield 'bad type' => ['redis_password', []];
        yield 'misspelled TLS' => ['redis_tls', 'ture'];
        yield 'CA without TLS' => ['redis_ca', __FILE__];
    }

    #[DataProvider('invalidSettings')]
    public function testInvalidSettingsFailClosed(string $key, mixed $value): void
    {
        $this->expectException(RuntimeException::class);
        RedisSessionConfig::savePath([$key => $value] + ['redis_host' => 'store']);
    }
}
