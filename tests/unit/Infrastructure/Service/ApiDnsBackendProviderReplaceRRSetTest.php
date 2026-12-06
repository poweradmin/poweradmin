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
use Poweradmin\Domain\ValueObject\RecordIdentifier;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Configuration\ConfigurationInterface;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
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
    /** @var list<array{content: string, disabled: bool}> */
    private array $stored = [];
    /** @var list<array{content: string, account: string}> */
    private array $storedComments = [];
    private ?string $storedName = null;

    public function testTheSetIsSentAsOneReplaceInTheFormPowerDnsStores(): void
    {
        $this->stored = [['content' => '10 old.example.com.', 'disabled' => false]];
        $this->storedComments = [['content' => 'note', 'account' => '']];

        $ids = $this->provider()->replaceRRSet(1, 'www.example.com', 'MX', 300, [
            ['content' => 'mail.example.com', 'prio' => 10, 'disabled' => 0],
            ['content' => 'backup.example.com', 'prio' => 20, 'disabled' => 1],
        ], 1);

        $this->assertSame([['example.com.', [[
            'name' => 'www.example.com.',
            'type' => 'MX',
            'ttl' => 300,
            'changetype' => 'REPLACE',
            'records' => [
                ['content' => '10 mail.example.com.', 'disabled' => false],
                ['content' => '20 backup.example.com.', 'disabled' => true],
            ],
            'comments' => [],
        ]]]], $this->patches);
        $this->assertNotNull($ids);
        $this->assertSame(['zone_name' => 'example.com', 'name' => 'www.example.com', 'type' => 'MX', 'content' => 'mail.example.com', 'prio' => 10], RecordIdentifier::decode($ids[0]));
        $this->assertSame('backup.example.com', RecordIdentifier::decode($ids[1])['content']);
    }

    public function testANewSetKeepsTheCommentsAsAppendingDid(): void
    {
        $this->provider()->replaceRRSet(1, 'www.example.com', 'A', 300, [['content' => '192.0.2.1', 'prio' => 0, 'disabled' => 0]], 0);

        $this->assertArrayNotHasKey('comments', $this->patches[0][1][0]);
    }

    public function testAStoredSetWithoutACommentSendsNoCommentsKey(): void
    {
        // Backends without comment support refuse any comments key, even an empty one
        $this->stored = [['content' => '192.0.2.7', 'disabled' => false]];

        $this->assertNotNull($this->provider()->replaceRRSet(1, 'www.example.com', 'A', 300, [['content' => '192.0.2.1', 'prio' => 0, 'disabled' => 0]], 1));
        $this->assertArrayNotHasKey('comments', $this->patches[0][1][0]);
    }

    public function testAStoredSetWhoseOwnerNameHasUppercaseIsCounted(): void
    {
        $this->stored = [['content' => '192.0.2.7', 'disabled' => false]];
        $this->storedName = 'WWW.example.com.';

        $this->assertNotNull($this->provider()->replaceRRSet(1, 'www.example.com', 'A', 300, [['content' => '192.0.2.1', 'prio' => 0, 'disabled' => 0]], 1));
    }

    public function testAnSvcbTargetIsWrittenAndIdentifiedDotted(): void
    {
        $ids = $this->provider()->replaceRRSet(1, 't.example.com', 'SVCB', 300, [['content' => '1 svc.example.com alpn=h2', 'prio' => 0, 'disabled' => 0]], 0);

        $this->assertSame('1 svc.example.com. alpn=h2', $this->patches[0][1][0]['records'][0]['content']);
        $this->assertSame('1 svc.example.com. alpn=h2', RecordIdentifier::decode((string)($ids[0] ?? ''))['content']);
    }

    public function testARefusalReturnsNull(): void
    {
        $this->accept = false;

        $this->assertNull($this->provider()->replaceRRSet(1, 'u.example.com', 'URI', 300, [['content' => '010 1 "https://a.example/"', 'prio' => 0, 'disabled' => 0]], 0));
        $this->assertCount(1, $this->patches);
    }

    public function testAStoredSetThatCannotBeReadIsNotOverwritten(): void
    {
        $this->readable = false;

        $this->assertNull($this->provider()->replaceRRSet(1, 'www.example.com', 'A', 300, [['content' => '192.0.2.1', 'prio' => 0, 'disabled' => 0]], 0));
        $this->assertSame([], $this->patches);
    }

    public function testASetThatChangedSinceTheCallerCheckedItIsNotOverwritten(): void
    {
        // The caller's read failed and showed no records, but PowerDNS holds one
        $this->stored = [['content' => '192.0.2.7', 'disabled' => false]];

        $this->assertNull($this->provider()->replaceRRSet(1, 'www.example.com', 'A', 300, [['content' => '192.0.2.1', 'prio' => 0, 'disabled' => 0]], 0));
        $this->assertSame([], $this->patches);
        $this->assertNotNull($this->provider()->replaceRRSet(1, 'www.example.com', 'A', 300, [['content' => '192.0.2.1', 'prio' => 0, 'disabled' => 0]], 1));
    }

    public function testAMixedCaseNameFindsTheStoredSetPowerDnsHoldsLowercase(): void
    {
        $this->stored = [['content' => '192.0.2.7', 'disabled' => false]];

        $this->assertNotNull($this->provider()->replaceRRSet(1, 'WWW.example.com', 'A', 300, [['content' => '192.0.2.1', 'prio' => 0, 'disabled' => 0]], 1));
        $this->assertSame('www.example.com.', $this->patches[0][1][0]['name']);
    }

    private function provider(): ApiDnsBackendProvider
    {
        $client = $this->createMock(PowerdnsApiClient::class);
        $client->method('getZoneRrset')->willReturnCallback(fn(string $zone, string $name, ?string $type): ?array => !$this->readable ? null : [
            'rrsets' => $this->stored === [] ? [] : [['name' => $this->storedName ?? strtolower($name), 'type' => $type, 'ttl' => 300, 'records' => $this->stored, 'comments' => $this->storedComments]],
        ]);
        $client->method('patchZoneRRsets')->willReturnCallback(function (string $zone, array $rrsets): bool {
            $this->patches[] = [$zone, $rrsets];
            return $this->accept;
        });

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(['id' => 1, 'zone_name' => 'example.com', 'zone_type' => 'MASTER', 'zone_master' => null]);
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($stmt);

        return new ApiDnsBackendProvider($client, $db, $this->createMock(ConfigurationInterface::class), new NullLogger());
    }
}
