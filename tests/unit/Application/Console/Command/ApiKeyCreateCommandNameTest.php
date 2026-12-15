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
use Poweradmin\Application\Console\Command\ApiKeyCreateCommand;
use Poweradmin\Application\Console\CommandLineActor;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Domain\Service\Auth\ApiKeyService;

#[CoversClass(ApiKeyCreateCommand::class)]
class ApiKeyCreateCommandNameTest extends TestCase
{
    public function testInvalidUtf8NameIsRefusedBeforeAnyKeyIsCreated(): void
    {
        $this->assertRefused("a\xC3(b");
    }

    public function testEmptyNameIsRefused(): void
    {
        $this->assertRefused('   ');
    }

    private function assertRefused(string $name): void
    {
        $service = $this->createMock(ApiKeyService::class);
        $service->expects($this->never())->method('createApiKey');
        $command = new ApiKeyCreateCommand($service, $this->createMock(AuditService::class));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('--name');
        $command->run(Arguments::parse(['--name=' . $name]), new CommandLineActor(2, 'ops'), fopen('php://memory', 'w+'), fopen('php://memory', 'w+'));
    }
}
