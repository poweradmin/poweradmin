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

namespace Poweradmin\Tests\Unit\Application\Console\Command;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Console\Arguments;
use Poweradmin\Application\Console\Command\MailTestCommand;
use Poweradmin\Application\Console\CommandLineActor;
use Poweradmin\Application\Service\Mail\MailService;
use TestHelpers\FakeConfiguration;

#[CoversClass(MailTestCommand::class)]
class MailTestCommandTest extends TestCase
{
    /** @var resource */
    private $stdout;

    /** @var resource */
    private $stderr;

    protected function setUp(): void
    {
        $this->stdout = fopen('php://memory', 'w+');
        $this->stderr = fopen('php://memory', 'w+');
    }

    public function testMetadataNamesTheCommand(): void
    {
        $this->assertSame('mail:test', MailTestCommand::name());
        $this->assertSame([], MailTestCommand::options());
        $this->assertStringContainsString('<address>', MailTestCommand::description());
    }

    public function testDisabledMailIsReportedWithTheReason(): void
    {
        $exit = $this->runCommand(['enabled' => false], ['admin@example.com']);

        $this->assertSame(1, $exit);
        $this->assertSame('', $this->read($this->stdout));
        $this->assertStringContainsString('could not be sent', $this->read($this->stderr));
        $this->assertStringContainsString('mail functionality is disabled', $this->read($this->stderr));
    }

    public function testUnreachableSmtpServerPrintsTheConnectionError(): void
    {
        $exit = $this->runCommand(['enabled' => true, 'transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1], ['admin@example.com']);

        $this->assertSame(1, $exit);
        $this->assertSame('', $this->read($this->stdout));
        $stderr = $this->read($this->stderr);
        $this->assertStringContainsString("with the 'smtp' transport", $stderr);
        $this->assertStringContainsString('Mail server connection test failed', $stderr);
    }

    public function testFailingSendmailPrintsItsExitStatus(): void
    {
        $exit = $this->runCommand(['enabled' => true, 'transport' => 'sendmail', 'sendmail_path' => '/usr/bin/false'], ['admin@example.com']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Sendmail exited with status 1', $this->read($this->stderr));
    }

    public function testLoggerTransportReportsSuccessAndSaysNothingWasDelivered(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'pa-mail-test');
        $previous = ini_set('error_log', $log);
        try {
            $exit = $this->runCommand(['enabled' => true, 'transport' => 'logger'], ['admin@example.com']);
            $logged = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }

        $this->assertSame(0, $exit);
        $this->assertSame("Test email to admin@example.com accepted by the 'logger' transport\n", $this->read($this->stdout));
        $this->assertStringContainsString('nothing was delivered', $this->read($this->stderr));
        $this->assertStringContainsString('To: admin@example.com', $logged);
        $this->assertStringContainsString('Subject: ' . MailTestCommand::SUBJECT, $logged);
    }

    public function testMissingOrExtraAddressIsAUsageError(): void
    {
        foreach ([[], ['a@example.com', 'b@example.com']] as $argv) {
            try {
                $this->runCommand(['enabled' => true, 'transport' => 'logger'], $argv);
                $this->fail('Expected a usage error for ' . count($argv) . ' arguments');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('expects one argument', $e->getMessage());
            }
        }
    }

    public function testInvalidAddressIsAUsageError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"not-an-address" is not a valid email address');

        $this->runCommand(['enabled' => true, 'transport' => 'logger'], ['not-an-address']);
    }

    /**
     * @param array<string, mixed> $mail
     * @param list<string> $argv
     */
    private function runCommand(array $mail, array $argv): int
    {
        return (new MailTestCommand(new MailService(new FakeConfiguration(['mail' => $mail]))))->run(Arguments::parse(['mail:test', ...$argv]), CommandLineActor::system(), $this->stdout, $this->stderr);
    }

    private function read($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
