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

use PDO;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Application\Service\RecordCommentSyncService;
use Poweradmin\Application\Service\RecordManagerService;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\DnsRecord;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\LegacyLogger;

/**
 * Every create, a disabled one included, goes through RecordManager::addRecordGetId(), which
 * runs the permission, validation and duplicate checks and rectifies a DNSSEC zone after the
 * write; the service must not write to the backend itself or rectify the zone a second time.
 */
class RecordManagerServiceRectifyOnceTest extends TestCase
{
    /** @var string[] */
    private array $asked = [];

    public function testAnEnabledRecordLeavesTheRectifyToTheRecordManager(): void
    {
        $this->assertTrue($this->service()->createRecord(1, 'www.example.com', 'A', '192.0.2.1', 3600, 0, '', 'admin', '127.0.0.1'));
        $this->assertNotContains('dnssec.enabled', $this->asked);
    }

    public function testADisabledRecordGoesThroughTheRecordManagerChecks(): void
    {
        $this->assertTrue($this->service(1)->createRecord(1, 'www.example.com', 'A', '192.0.2.1', 3600, 0, '', 'admin', '127.0.0.1', 1));
        $this->assertNotContains('dnssec.enabled', $this->asked);
    }

    public function testARefusedDisabledRecordIsNotWritten(): void
    {
        $this->assertFalse($this->service(1, null)->createRecord(1, 'www.example.com', 'A', '192.0.2.1', 3600, 0, '', 'admin', '127.0.0.1', 1));
    }

    private function service(int $disabled = 0, ?int $recordId = 1): RecordManagerService
    {
        $dnsRecord = $this->createMock(DnsRecord::class);
        $dnsRecord->method('getDomainNameById')->willReturn('example.com');
        $dnsRecord->expects($this->once())->method('addRecordGetId')
            ->with(1, 'www.example.com', 'A', '192.0.2.1', 3600, 0, null, $disabled)
            ->willReturn($recordId);
        $backend = $this->createMock(DnsBackendProvider::class);
        $backend->expects($this->never())->method('createRecordAtomic');
        $backend->expects($this->never())->method('addRecordGetId');

        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(function (string $group, string $key) {
            $this->asked[] = "$group.$key";
            return false;
        });

        $logger = $this->createMock(LegacyLogger::class);
        $logger->expects($recordId === null ? $this->never() : $this->once())->method('logInfo');

        return new RecordManagerService(
            $this->createMock(PDO::class),
            $dnsRecord,
            $this->createMock(RecordCommentService::class),
            $this->createMock(RecordCommentSyncService::class),
            $logger,
            $config,
            $backend
        );
    }
}
