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

namespace Poweradmin\Application\Console\Command;

use InvalidArgumentException;
use Poweradmin\Application\Console\Arguments;
use Poweradmin\Application\Console\CommandInterface;
use Poweradmin\Application\Service\Mail\MailService;
use Poweradmin\Domain\Port\ActorInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Stringable;

/**
 * mail:test - sends a short message to the given address with the current mail.*
 * settings and prints whether the transport accepted it, or the error it reported.
 */
final class MailTestCommand implements CommandInterface
{
    public const NAME = 'mail:test';
    public const SUBJECT = 'Poweradmin test email';

    private MailService $mailService;

    public function __construct(MailService $mailService)
    {
        $this->mailService = $mailService;
    }

    public static function name(): string
    {
        return self::NAME;
    }

    public static function description(): string
    {
        return 'Send a test email to <address> with the current mail settings and print the result';
    }

    public static function options(): array
    {
        return [];
    }

    public function run(Arguments $arguments, ActorInterface $actor, $stdout, $stderr): int
    {
        $positionals = $arguments->positionals();
        if (count($positionals) !== 1) {
            throw new InvalidArgumentException(self::NAME . ' expects one argument, the recipient address');
        }
        $to = $positionals[0];
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException(sprintf('"%s" is not a valid email address', $to));
        }

        $transport = $this->mailService->transport();
        $problems = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (!in_array($level, [LogLevel::DEBUG, LogLevel::INFO, LogLevel::NOTICE], true)) {
                    $this->messages[] = (string) $message;
                }
            }
        };

        $plain = "This is a test email from Poweradmin, sent with the '$transport' mail transport.\n";
        $sent = $this->mailService->withLogger($problems)->sendMail($to, self::SUBJECT, '<p>' . htmlspecialchars(trim($plain)) . '</p>', $plain);

        if (!$sent) {
            $details = $problems->messages === [] ? 'the transport reported no details' : implode('; ', $problems->messages);
            fwrite($stderr, sprintf("Error: the test email to %s could not be sent with the '%s' transport: %s\n", $to, $transport, $details));
            return 1;
        }

        fwrite($stdout, sprintf("Test email to %s accepted by the '%s' transport\n", $to, $transport));
        if ($transport === 'logger') {
            fwrite($stderr, "The logger transport only writes the message to the error log; nothing was delivered.\n");
        }

        return 0;
    }
}
