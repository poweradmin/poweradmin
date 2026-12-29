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

namespace Poweradmin\Tests\Unit\Infrastructure\Service;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\ValueObject\RecordIdentifier;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Repository\ApiRecordRepository;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Session\ApiStatusService;
use Poweradmin\Infrastructure\Session\ArraySession;
use Psr\Log\NullLogger;

/**
 * PowerDNS refuses an SVCB, HTTPS, LP or MINFO name without its trailing dot (422 "Not in expected
 * format"), so API mode writes the target dotted and builds the record id from that form.
 */
class ApiDnsBackendProviderServiceTargetDotTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $patched = [];

    public static function contents(): array
    {
        return [
            'undotted target' => ['SVCB', '1 svc.example.com alpn=h2', '1 svc.example.com. alpn=h2'],
            'dotted target' => ['SVCB', '1 svc.example.com. alpn=h2', '1 svc.example.com. alpn=h2'],
            'root target' => ['HTTPS', '1 . alpn=h2', '1 . alpn=h2'],
            'alias mode without params' => ['SVCB', '0 svc.example.com', '0 svc.example.com.'],
            'HTTPS with a quoted value holding a space' => ['HTTPS', '1 web.example.com ech="a b"', '1 web.example.com. ech="a b"'],
            'LP target' => ['LP', '10 l64.example.com', '10 l64.example.com.'],
            'dotted LP target' => ['LP', '10 l64.example.com.', '10 l64.example.com.'],
            'both MINFO mailboxes' => ['MINFO', 'admin.example.com errors.example.com', 'admin.example.com. errors.example.com.'],
            'MINFO with one dotted mailbox' => ['MINFO', 'admin.example.com. errors.example.com', 'admin.example.com. errors.example.com.'],
            'MINFO with a root mailbox' => ['MINFO', '. errors.example.com', '. errors.example.com.'],
            'generic MINFO content untouched' => ['MINFO', '\\# 2 0000', '\\# 2 0000'],
            'other types untouched' => ['TXT', '"1 a b"', '"1 a b"'],
            'generic RFC 3597 content untouched' => ['SVCB', '\\# 4 00010000', '\\# 4 00010000'],
        ];
    }

    #[DataProvider('contents')]
    public function testOnlyTheServiceTargetGetsADot(string $type, string $content, string $expected): void
    {
        $this->assertSame($expected, ApiDnsBackendProvider::withServiceTargetDot($type, $content));
    }

    public function testACreateWritesTheDottedTargetAndReturnsAnIdForIt(): void
    {
        $id = $this->provider()->addRecordGetId(1, 't.example.com', 'SVCB', '1 svc.example.com alpn=h2', 3600, 0);

        $this->assertSame('1 svc.example.com. alpn=h2', $this->patched[0]['records'][0]['content']);
        $this->assertSame('1 svc.example.com. alpn=h2', RecordIdentifier::decode((string)$id)['content']);
    }

    #[DataProvider('undottedAndStored')]
    public function testLpAndMinfoAreWrittenDottedAndFoundUndotted(string $type, string $typed, string $stored): void
    {
        $id = (string)$this->provider()->addRecordGetId(1, 't.example.com', $type, $typed, 3600, 0);

        $this->assertSame($stored, $this->patched[0]['records'][0]['content']);
        $this->assertSame($stored, RecordIdentifier::decode($id)['content']);
        $this->assertTrue($this->provider([['content' => $stored, 'disabled' => false]])->recordExists(1, 't.example.com', $type, $typed));
    }

    public static function undottedAndStored(): array
    {
        return [
            'LP' => ['LP', '10 l64.example.com', '10 l64.example.com.'],
            'MINFO' => ['MINFO', 'admin.example.com errors.example.com', 'admin.example.com. errors.example.com.'],
        ];
    }

    public function testTheUndottedFormOfAStoredRecordExists(): void
    {
        $provider = $this->provider([['content' => '1 svc.example.com. alpn=h2', 'disabled' => false]]);

        $this->assertTrue($provider->recordExists(1, 't.example.com', 'SVCB', '1 svc.example.com alpn=h2'));
    }

    public function testAnMxTargetExistsOnlyAtItsOwnPriorityWhenOneIsGiven(): void
    {
        $provider = $this->provider([['content' => '10 mail.example.com.', 'disabled' => false]]);

        $this->assertTrue($provider->recordExists(1, 'example.com', 'MX', 'mail.example.com', 10));
        $this->assertFalse($provider->recordExists(1, 'example.com', 'MX', 'mail.example.com', 20));
        $this->assertTrue($provider->recordExists(1, 'example.com', 'MX', 'mail.example.com'));
    }

    public function testAnEditWritesTheDottedTarget(): void
    {
        $id = RecordIdentifier::encode('example.com', 't.example.com', 'HTTPS', '1 old.example.com. alpn=h2', 0);

        $this->assertTrue($this->provider([['content' => '1 old.example.com. alpn=h2', 'disabled' => false]])
            ->editRecord($id, 't.example.com', 'HTTPS', '1 new.example.com alpn=h2', 3600, 0, 0));
        $this->assertSame([['content' => '1 new.example.com. alpn=h2', 'disabled' => false]], $this->patched[0]['records']);
    }

    public function testAnEditedRecordIsFoundByTheFormItWasSubmittedIn(): void
    {
        $backend = $this->createMock(DnsBackendProviderInterface::class);
        $backend->method('getRecordsByName')->willReturn([
            ['id' => 'new-id', 'name' => 't.example.com', 'type' => 'SVCB', 'content' => '1 svc.example.com. alpn=h2'],
        ]);

        $this->assertSame('new-id', (new ApiRecordRepository($backend))->getNewRecordId(1, 't.example.com', 'SVCB', '1 svc.example.com alpn=h2'));
    }

    /** @param array<int, array<string, mixed>> $records the RRset PowerDNS holds now */
    private function provider(array $records = []): ApiDnsBackendProvider
    {
        $client = $this->createMock(PowerdnsApiClient::class);
        $client->method('getZoneRrset')->willReturnCallback(fn (string $zone, string $name, ?string $type): array => [
            'rrsets' => $records === [] ? [] : [['name' => $name, 'type' => $type, 'ttl' => 3600, 'records' => $records]],
        ]);
        $client->method('patchZoneRRsets')->willReturnCallback(function (string $zone, array $rrsets): bool {
            $this->patched = array_merge($this->patched, $rrsets);
            return true;
        });

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER', 'zone_master' => null]);
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($stmt);

        return new ApiDnsBackendProvider($client, $db, $this->createMock(ConfigurationInterface::class), new ApiStatusService(new ArraySession()), new NullLogger());
    }
}
