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

namespace Unit\Domain\Service\Dns;

use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Port\RecordChangeWriterInterface;
use Poweradmin\Domain\Port\TransactionInterface;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\TemplateRecordLinkRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneTemplateRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneTemplateSyncRepositoryInterface;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Service\Dns\ZoneTemplateApplier;
use Poweradmin\Domain\Service\Template\ZoneTemplatePlaceholders;
use Poweradmin\Domain\ValueObject\RecordIdentifier;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Session\ApiStatusService;
use Poweradmin\Infrastructure\Session\ArraySession;
use Psr\Log\NullLogger;

/**
 * A failed PowerDNS zone read must not be taken for an empty zone: applying a template
 * would drop its links and write records without seeing what the zone holds.
 */
class ZoneTemplateApplierFailedReadTest extends TestCase
{
    private PowerdnsApiClient&MockObject $client;
    private TemplateRecordLinkRepositoryInterface&MockObject $links;
    private ZoneTemplateRepositoryInterface&MockObject $templates;
    private int $reads = 0;

    protected function setUp(): void
    {
        $this->client = $this->createMock(PowerdnsApiClient::class);
        // The first zone read fails, later ones succeed
        $this->client->method('getZone')->willReturnCallback(fn(): ?array => ++$this->reads === 1 ? null : ['rrsets' => []]);
        $this->client->method('getZoneRrset')->willReturn(['rrsets' => []]);
        $this->client->expects($this->never())->method('patchZoneRRsets');

        $this->links = $this->createMock(TemplateRecordLinkRepositoryInterface::class);
        $this->templates = $this->createMock(ZoneTemplateRepositoryInterface::class);
        $this->templates->method('listZoneRowIds')->willReturn([7]);
        $this->templates->method('getZoneTemplateRecords')->willReturn([
            ['name' => '[ZONE]', 'type' => 'TXT', 'content' => '"hello"', 'ttl' => 300, 'prio' => 0],
        ]);
        $this->templates->expects($this->never())->method('assignTemplateToZone');
    }

    public function testLinkedRecordsKeepTheirLinks(): void
    {
        $id = RecordIdentifier::encode('example.com', 'example.com', 'TXT', '"old"', 0);
        $this->links->method('listEncodedLinks')->willReturn([['id' => 3, 'record_id' => $id]]);
        $this->links->expects($this->never())->method('removeEncodedLinks');

        $this->assertFailed($this->applier()->applyTemplate(1, 5, 300, true));
    }

    public function testNothingIsWrittenToAZoneWithoutLinks(): void
    {
        $this->links->method('listEncodedLinks')->willReturn([]);

        $this->assertFailed($this->applier()->applyTemplate(1, 5, 300, true));
    }

    private function assertFailed(\Poweradmin\Domain\Service\Dns\ZoneWriteResult $result): void
    {
        $this->assertFalse($result->success);
        $this->assertSame('The records of this zone could not be loaded from the PowerDNS API.', $result->message);
    }

    private function applier(): ZoneTemplateApplier
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, zone_name TEXT, zone_type TEXT, zone_master TEXT)');
        $db->exec("INSERT INTO zones VALUES (7, 1, 'example.com', 'NATIVE', NULL)");
        $backend = new ApiDnsBackendProvider($this->client, $db, $this->createMock(ConfigurationInterface::class), new ApiStatusService(new ArraySession()), new NullLogger());

        $domains = $this->createMock(DomainRepositoryInterface::class);
        $domains->method('getDomainNameById')->willReturn('example.com');
        $placeholders = $this->createMock(ZoneTemplatePlaceholders::class);
        $placeholders->method('parseTemplateValue')->willReturnArgument(0);
        $transaction = $this->createMock(TransactionInterface::class);

        return new ZoneTemplateApplier(
            $transaction,
            $backend,
            $this->createMock(SOARecordManagerInterface::class),
            $domains,
            $this->templates,
            $this->links,
            $this->createMock(ZoneTemplateSyncRepositoryInterface::class),
            $placeholders,
            $this->createMock(RecordChangeWriterInterface::class),
            new NullLogger()
        );
    }
}
