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

namespace Poweradmin\Application\Console\Command;

use InvalidArgumentException;
use Poweradmin\Application\Console\Arguments;
use Poweradmin\Application\Console\CommandInterface;
use Poweradmin\Domain\Port\ActorInterface;
use Poweradmin\Infrastructure\Webhook\WebhookWorker;

final class WebhookWorkCommand implements CommandInterface
{
    public function __construct(private readonly WebhookWorker $worker)
    {
    }

    public static function name(): string
    {
        return 'webhooks:work';
    }

    public static function description(): string
    {
        return 'Deliver queued webhooks in one batch (--limit=1..500, default 50)';
    }

    public static function options(): array
    {
        return ['limit'];
    }

    public function run(Arguments $arguments, ActorInterface $actor, $stdout, $stderr): int
    {
        $limit = $arguments->positiveInt('limit') ?? 50;
        if ($arguments->positionals() || $limit > 500) {
            throw new InvalidArgumentException('Expected webhooks:work [--limit=1..500]');
        }
        $result = $this->worker->run($limit);
        fprintf($stdout, "Delivered: %d, retry: %d, failed: %d\n", $result['delivered'], $result['retry'], $result['failed']);
        return $result['failed'] ? 1 : 0;
    }
}
