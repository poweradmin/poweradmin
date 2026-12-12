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

namespace Poweradmin\Tests\Unit\Application\Controller;

use PDO;
use RuntimeException;

/**
 * For anonymous controller subclasses: skips BaseController's constructor, records messages
 * and turns redirects into an exception carrying the target.
 */
trait GoneRedirectStubs
{
    /** @var array<int, array{0: string, 1: string, 2: string}> */
    public array $messages = [];
    public function __construct(array $request, ?PDO $db = null)
    {
        $this->requestData = $request;
        $this->db = $db ?? new PDO('sqlite::memory:');
    }

    public function redirect(string $url, array $args = []): void
    {
        throw new RuntimeException($url);
    }

    public function setMessage(string $script, string $type, string $content): void
    {
        $this->messages[] = [$script, $type, $content];
    }

    public function setPageTitle(string $title): void
    {
    }
}
