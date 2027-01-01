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


namespace Poweradmin\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The generated settings.php holds the database password and SSO secrets, so it
 * must never be created world-readable, root or not.
 */
class DockerEntrypointSettingsModeTest extends TestCase
{
    public function testGeneratedSettingsKeepProxyListsSeparateAndSecretsQuoted(): void
    {
        $bash = trim((string) shell_exec('command -v bash'));
        if ($bash === '' || (int) shell_exec(escapeshellarg($bash) . ' -c \'echo "${BASH_VERSINFO[0]}"\'') < 4) {
            self::markTestSkipped('The container requires modern Bash.');
        }

        $directory = sys_get_temp_dir() . '/poweradmin-settings-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $path = $directory . '/settings.php';
        $secret = "a'quoted\\value\nsecond line";
        try {
            file_put_contents($directory . '/password', $secret);
            $script = <<<'BASH'
                source ./poweradmin/env.sh
                source ./liblog.sh
                source ./libvalues.sh
                source ./libsecrets.sh
                source ./libconfig.sh
                for key in name path value file_var; do
                    export "$key=" "${key}__FILE=$DB_PASS__FILE"
                done
                process_secret_files
                for key in name path value file_var; do
                    [[ "${!key}" == "$DB_PASS" ]]
                done
                for provider in AZURE GOOGLE GITHUB GENERIC; do
                    export "PA_OIDC_${provider}_ENABLED=true"
                done
                for provider in AZURE OKTA AUTH0 KEYCLOAK GENERIC; do
                    export "PA_SAML_${provider}_ENABLED=true"
                done
                [[ ! -v DB_PASS__FILE ]]
                umask 022
                generate_config
                [[ "$(umask)" == 0022 ]]
                BASH;
            $process = proc_open(
                [$bash, '-ec', $script],
                [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes,
                dirname(__DIR__, 2) . '/docker/scripts',
                [
                    'PATH' => getenv('PATH'),
                    'CONFIG_FILE' => $path,
                    'PA_PDNS_API_LARGE_ZONE_THRESHOLD' => '42',
                    'PA_PDNS_API_LARGE_ZONES' => 'one.test,two.test',
                    'IS_ROOT' => 'false',
                    'DB_TYPE' => 'mysql',
                    'DB_PASS__FILE' => $directory . '/password',
                    'PA_SESSION_KEY' => 'test-only',
                    'TRUSTED_PROXIES' => 'private_ranges,192.0.2.1 192.0.2.2',
                    'PA_REMOTE_USER_TRUSTED_PROXIES' => '198.51.100.1',
                    'PA_BASE_URL' => 'https://dns.example.test',
                    'PA_SAML_SP_ACS_URL' => 'https://dns.example.test/custom',
                ]
            );
            self::assertIsResource($process);
            $output = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertSame(0, proc_close($process), $output);
            self::assertStringNotContainsString($secret, $output);
            self::assertSame(0640, fileperms($path) & 0777);
            $settings = require $path;
            self::assertSame(['azure', 'google', 'github', 'generic'], array_keys($settings['oidc']['providers']));
            self::assertSame(['azure', 'okta', 'auth0', 'keycloak', 'generic'], array_keys($settings['saml']['providers']));
            self::assertSame(42, $settings['pdns_api']['large_zone_threshold']);
            self::assertSame(['one.test', 'two.test'], $settings['pdns_api']['large_zones']);
            self::assertSame($secret, $settings['database']['password']);
            self::assertSame(['192.0.2.1', '192.0.2.2'], $settings['security']['trusted_proxies']);
            self::assertSame(['198.51.100.1'], $settings['remote_user']['trusted_proxies']);
            self::assertSame('https://dns.example.test/saml/metadata', $settings['saml']['sp']['entity_id']);
            self::assertSame('https://dns.example.test/custom', $settings['saml']['sp']['assertion_consumer_service_url']);
        } finally {
            foreach ([$path, $directory . '/password'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }
    }
}
