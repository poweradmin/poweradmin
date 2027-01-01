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

namespace TestHelpers;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/** Keep collector destinations and credentials out of tests, including the SDK's server-array fallback. */
trait IsolatesTelemetryEnvironment
{
    private array $environment = [];
    private array $serverValues = [];

    #[Before]
    protected function isolateTelemetry(): void
    {
        foreach (getenv() as $key => $value) {
            if (str_starts_with($key, 'OTEL_')) {
                $this->environment[$key] = $value;
                putenv($key);
            }
        }
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'OTEL_')) {
                $this->serverValues[$key] = $value;
                unset($_SERVER[$key]);
            }
        }
    }

    #[After]
    protected function restoreTelemetry(): void
    {
        foreach (array_keys(getenv()) as $key) {
            if (str_starts_with($key, 'OTEL_')) {
                putenv($key);
            }
        }
        foreach ($this->environment as $key => $value) {
            putenv("$key=$value");
        }
        $_SERVER += $this->serverValues;
    }
}
