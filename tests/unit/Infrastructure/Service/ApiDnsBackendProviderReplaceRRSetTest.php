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
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\ValueObject\RecordIdentifier;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Session\ApiStatusService;
use Poweradmin\Infrastructure\Session\ArraySession;
use Psr\Log\NullLogger;

/**
 * An RRset replace is one PATCH with changetype REPLACE, which PowerDNS applies whole or
 * not at all, so a refused record never costs the stored set.
 */
class ApiDnsBackendProviderReplaceRRSetTest extends TestCase
{
    /** @var list<array{0: string, 1: list<array<string, mixed>>}> */
    private array $patches = [];
    private bool $accept = true;
    private bool $readable = true;
    /** @var list<array<string, mixed>> */
    private array $storedRrsets = [];

    public function testTheSetIsSentAsOneReplaceInTheFormPowerDnsStores(): void
    {
        $ids = $this->provider()->replaceRRSet(1, 'WWW.example.com', 'MX', 300, [
            ['content' => 'mail.example.com', 'prio' => 10, 'disabled' => 0],
            ['content' => 'backup.example.com', 'prio' => 20, 'disabled' => 1],
        ]);

        $this->assertSame([['example.com.', [[
            'name' => 'www.example.com.',
            'type' => 'MX',
            'ttl' => 300,
            'changetype' => 'REPLACE',
            'records' => [
                ['content' => '10 mail.example.com.', 'disabled' => false],
                ['content' => '20 backup.example.com.', 'disabled' => true],
            ],
        ]]]], $this->patches);
        $this->assertNotNull($ids);
        $this->assertSame(['zone_name' => 'example.com', 'name' => 'www.example.com', 'type' => 'MX', 'content' => 'mail.example.com', 'prio' => 10], RecordIdentifier::decode((string)$ids[0]));
        $this->assertSame('backup.example.com', RecordIdentifier::decode((string)$ids[1])['content']);
    }

    public function testAnSvcbTargetIsWrittenAndIdentifiedDotted(): void
    {
        $ids = $this->provider()->replaceRRSet(1, 't.example.com', 'SVCB', 300, [['content' => '1 svc.example.com alpn=h2', 'prio' => 0, 'disabled' => 0]]);

        $this->assertSame('1 svc.example.com. alpn=h2', $this->patches[0][1][0]['records'][0]['content']);
        $this->assertSame('1 svc.example.com. alpn=h2', RecordIdentifier::decode((string)($ids[0] ?? ''))['content']);
    }

    public function testARefusalReturnsNullAndKeepsThePowerDnsReason(): void
    {
        $this->accept = false;
        $provider = $this->provider();

        $this->assertNull($provider->replaceRRSet(1, 'u.example.com', 'URI', 300, [['content' => '010 1 "https://a.example/"', 'prio' => 0, 'disabled' => 0]]));
        $this->assertSame('Not in expected format', $provider->lastWriteRejection());
        $this->assertSame(422, $provider->lastWriteRejectionStatus());
        $this->assertCount(1, $this->patches);
    }

    public function testAStoredSetThatCannotBeReadIsNotOverwritten(): void
    {
        $this->readable = false;

        $this->assertNull($this->provider()->replaceRRSet(1, 'www.example.com', 'A', 300, [['content' => '192.0.2.1', 'prio' => 0, 'disabled' => 0]]));
        $this->assertSame([], $this->patches);
    }

    public function testASetThatChangedSinceTheCallerCheckedItIsNotOverwritten(): void
    {
        // The caller's read failed and showed no records, but PowerDNS holds one
        $this->storedRrsets = [['name' => 'www.example.com.', 'type' => 'A', 'ttl' => 300, 'records' => [['content' => '192.0.2.7', 'disabled' => false]], 'comments' => []]];

        $this->assertNull($this->provider()->replaceRRSet(1, 'www.example.com', 'A', 300, [['content' => '192.0.2.1', 'prio' => 0, 'disabled' => 0]], 0));
        $this->assertSame([], $this->patches);
        $this->assertNotNull($this->provider()->replaceRRSet(1, 'www.example.com', 'A', 300, [['content' => '192.0.2.1', 'prio' => 0, 'disabled' => 0]], 1));
    }

    public function testAStoredCommentIsClearedAndNoCommentsKeyIsSentWithoutOne(): void
    {
        // Any comments key makes PowerDNS edit comments, which backends without comment support refuse
        $this->storedRrsets = [['name' => 'www.example.com.', 'type' => 'A', 'ttl' => 300, 'records' => [['content' => '192.0.2.7', 'disabled' => false]], 'comments' => []]];
        $this->provider()->replaceRRSet(1, 'www.example.com', 'A', 300, [['content' => '192.0.2.1', 'prio' => 0, 'disabled' => 0]], 1);
        $this->assertArrayNotHasKey('comments', $this->patches[0][1][0]);

        $this->storedRrsets[0]['comments'] = [['content' => 'old note', 'account' => '', 'modified_at' => 1]];
        $this->provider()->replaceRRSet(1, 'www.example.com', 'A', 300, [['content' => '192.0.2.1', 'prio' => 0, 'disabled' => 0]], 1);
        $this->assertSame([], $this->patches[1][1][0]['comments']);
    }

    private function provider(): ApiDnsBackendProvider
    {
        $client = $this->createMock(PowerdnsApiClient::class);
        $client->method('getZoneRrset')->willReturnCallback(fn(): ?array => $this->readable ? ['rrsets' => $this->storedRrsets] : null);
        $client->expects($this->never())->method('getZone');
        $client->method('patchZoneRRsets')->willReturnCallback(function (string $zone, array $rrsets): bool {
            $this->patches[] = [$zone, $rrsets];
            return $this->accept;
        });
        $client->method('getLastWriteRejection')->willReturn('Not in expected format');
        $client->method('getLastWriteRejectionStatus')->willReturn(422);

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER', 'zone_master' => null]);
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($stmt);

        return new ApiDnsBackendProvider($client, $db, $this->createMock(ConfigurationInterface::class), new ApiStatusService(new ArraySession()), new NullLogger());
    }
}
