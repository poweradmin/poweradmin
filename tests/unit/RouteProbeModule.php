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

use Poweradmin\Domain\Module\ModuleInterface;

/** Test module exposing one API-style and one web-style route that both run RouteProbeController. */
final class RouteProbeModule implements ModuleInterface
{
    public function getName(): string
    {
        return 'probe';
    }

    public function getRoutes(): array
    {
        return [
            ['name' => 'probe_api', 'path' => '/api/probe/{id}', 'controller' => RouteProbeController::class . '::run'],
            ['name' => 'probe_web', 'path' => '/probe/{id}', 'controller' => RouteProbeController::class . '::run'],
        ];
    }

    public function getNavItems(): array
    {
        return [];
    }

    public function getCapabilities(): array
    {
        return [];
    }

    public function getCapabilityData(string $capability): array
    {
        return [];
    }

    public function getTemplatePath(): string
    {
        return __DIR__;
    }
}
