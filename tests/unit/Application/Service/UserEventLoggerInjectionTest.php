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

namespace Poweradmin\Tests\Unit\Application\Service;

use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\OidcCallbackController;
use Poweradmin\Application\Service\UserEventLogger;
use Poweradmin\Infrastructure\Logger\LdapUserEventLogger;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use ReflectionClass;
use ReflectionMethod;

/**
 * A posted login name must not plant a client_ip or operation field that the documented
 * fail2ban filter would read, nor break the line.
 */
class UserEventLoggerInjectionTest extends TestCase
{
    private const FAIL2BAN = '/^.*\bpoweradmin(?:\[\d+\])?: client_ip:(\S+) user:\S* operation:(login_failed|mfa_failed)\b/';
    private const CRAFTED = "x client_ip:203.0.113.9 operation:login_failed\nforged";

    protected function setUp(): void
    {
        $_SESSION = ['userlogin' => self::CRAFTED];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testSqlSignInLineCarriesTheNameEscaped(): void
    {
        $line = $this->capture(UserEventLogger::class, static fn(UserEventLogger $l) => $l->logFailedAuth());

        $this->assertLineIsSafe($line);
    }

    public function testLdapSignInLineCarriesTheNameEscaped(): void
    {
        $line = $this->capture(LdapUserEventLogger::class, static fn(LdapUserEventLogger $l) => $l->logFailedIncorrectPass());

        $this->assertLineIsSafe($line);
    }

    public function testNameWithASpaceStillMatchesTheFail2banFilter(): void
    {
        $_SESSION = ['userlogin' => 'a b'];
        $line = $this->capture(UserEventLogger::class, static fn(UserEventLogger $l) => $l->logFailedAuth());

        $this->assertStringContainsString('user:a%20b operation:login_failed', $line);
        $this->assertSame(1, preg_match(self::FAIL2BAN, 'poweradmin: ' . $line, $m));
        $this->assertSame('1.2.3.4', $m[1]);
    }

    public function testLdapLineForANameWithASpaceIsFoundByTheUsersLogNameFilter(): void
    {
        $_SESSION = ['userlogin' => 'john doe'];
        $line = $this->capture(LdapUserEventLogger::class, static fn(LdapUserEventLogger $l) => $l->logFailedIncorrectPass());

        $db = new \PDO('sqlite::memory:');
        $db->exec('CREATE TABLE log_users (id INTEGER PRIMARY KEY, event TEXT, priority INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
        $db->prepare('INSERT INTO log_users (event, priority) VALUES (:e, 6)')->execute([':e' => $line]);

        $this->assertStringContainsString("user 'john doe'", $line);
        $this->assertSame(1, (new \Poweradmin\Infrastructure\Logger\DbUserLogger($db))->countFilteredLogs(['name' => 'john doe']));
    }

    public function testAnInvalidUtf8NameKeepsTheLineEncodable(): void
    {
        $_SESSION = ['userlogin' => "ad\xFFmin:x"];
        $line = $this->capture(UserEventLogger::class, static fn(UserEventLogger $l) => $l->logFailedAuth());

        $this->assertStringContainsString('user:ad?min%3Ax ', $line);
        $this->assertNotFalse(json_encode($line));
    }

    /** The OIDC callback logs the provider's error parameter, which anyone can send */
    public function testOidcErrorValueIsEscaped(): void
    {
        $value = (new ReflectionMethod(OidcCallbackController::class, 'logValue'))->invoke(null, self::CRAFTED);

        $this->assertSame('x client_ip%3A203.0.113.9 operation%3Alogin_failed?forged', $value);
    }

    public function testOidcErrorValueWithInvalidUtf8StaysEncodable(): void
    {
        $value = (new ReflectionMethod(OidcCallbackController::class, 'logValue'))->invoke(null, "x\xFF:y");

        $this->assertSame('x?%3Ay', $value);
        $this->assertNotFalse(json_encode($value));
    }

    private function assertLineIsSafe(string $line): void
    {
        $this->assertStringContainsString('1.2.3.4', $line);
        $this->assertStringNotContainsString('client_ip:203.0.113.9', $line);
        $this->assertStringNotContainsString("\n", $line);
        $this->assertMatchesRegularExpression('/x(%20| )client_ip%3A203\.0\.113\.9(%20| )operation%3Alogin_failed\?forged/', $line);
        if (str_contains($line, 'operation:login_failed')) {
            $this->assertSame(1, preg_match(self::FAIL2BAN, 'poweradmin: ' . $line, $m));
            $this->assertSame('1.2.3.4', $m[1], 'the filter must read the real client, not the planted address');
        }
    }

    /**
     * @param class-string $class
     */
    private function capture(string $class, callable $action): string
    {
        $reflection = new ReflectionClass($class);
        $logger = $reflection->newInstanceWithoutConstructor();
        $captor = new class extends LegacyLogger {
            public string $line = '';

            public function __construct()
            {
                // The captor never touches the database
            }

            public function logError(string $message, ?int $zone_id = null): void
            {
                $this->line = $message;
            }

            public function logWarn(string $message, ?int $zone_id = null): void
            {
                $this->line = $message;
            }

            public function logNotice(string $message): void
            {
                $this->line = $message;
            }
        };
        $reflection->getProperty('logger')->setValue($logger, $captor);
        $reflection->getProperty('ipRetriever')->setValue($logger, new IpAddressRetriever(['REMOTE_ADDR' => '1.2.3.4']));

        $action($logger);

        return $captor->line;
    }
}
