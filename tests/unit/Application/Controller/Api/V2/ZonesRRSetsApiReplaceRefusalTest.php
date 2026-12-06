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

namespace Poweradmin\Tests\Unit\Application\Controller\Api\V2;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Controller\Api\V2\ZonesRRSetsController;
use Poweradmin\Domain\Service\DnsFormatter;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use ReflectionMethod;

/**
 * In API backend mode an RRset replace deletes the stored set before PowerDNS sees the new
 * records, so a body PowerDNS would refuse must be refused before the deletes.
 */
#[CoversClass(ZonesRRSetsController::class)]
#[CoversClass(ApiDnsBackendProvider::class)]
#[CoversClass(DnsFormatter::class)]
class ZonesRRSetsApiReplaceRefusalTest extends TestCase
{
    /** @param array<int, string|array{content: string, priority: int}> $records Bare contents have priority 0 */
    private function refusal(string $type, array $records): ?array
    {
        $method = new ReflectionMethod(ZonesRRSetsController::class, 'apiReplaceRefusal');
        $records = array_map(static fn($r): array => is_array($r) ? $r : ['content' => $r, 'priority' => 0], $records);

        return $method->invoke(null, $type, $records);
    }

    public function testRefusesOneAddressWrittenTwoWays(): void
    {
        $this->assertSame(409, $this->refusal('AAAA', ['2001:db8::1', '2001:0db8::1'])['status'] ?? null);
    }

    public function testRefusesTheSameRecordListedTwice(): void
    {
        $this->assertSame(
            ['message' => 'A record with this hostname, type, and content already exists', 'status' => 409],
            $this->refusal('A', ['192.0.2.1', '192.0.2.2', '192.0.2.1'])
        );
    }

    public function testRefusesAServiceTargetWithAndWithoutItsDot(): void
    {
        $this->assertSame(409, $this->refusal('SVCB', ['1 svc.example.com alpn=h2', '1 svc.example.com. alpn=h2'])['status'] ?? null);
    }

    public function testRefusesAnEchValueQuotedAndUnquoted(): void
    {
        $this->assertSame(409, $this->refusal('HTTPS', ['1 . ech=AAAA', '1 . ech="AAAA"'])['status'] ?? null);
    }

    public function testRefusesAHostnameTargetWithAndWithoutItsDot(): void
    {
        $this->assertSame(409, $this->refusal('NS', ['ns1.example.org.', 'ns1.example.org'])['status'] ?? null);
    }

    public function testRefusesASecondDnameOrSoa(): void
    {
        $this->assertSame(
            ['message' => 'A DNAME RRSet holds exactly one record', 'status' => 400],
            $this->refusal('DNAME', ['a.example.org', 'b.example.org'])
        );
        $this->assertSame(400, $this->refusal('SOA', ['ns1.example.org. h.example.org. 1 2 3 4 5', 'ns2.example.org. h.example.org. 1 2 3 4 5'])['status'] ?? null);
        $this->assertNull($this->refusal('DNAME', ['a.example.org']));
    }

    public function testRefusesASecondCname(): void
    {
        $this->assertSame(
            ['message' => 'A CNAME RRSet holds exactly one record', 'status' => 400],
            $this->refusal('CNAME', ['a.example.org', 'b.example.org'])
        );
        $this->assertNull($this->refusal('CNAME', ['a.example.org']));
    }

    public function testAcceptsDistinctRecords(): void
    {
        $this->assertNull($this->refusal('AAAA', ['2001:db8::1', '2001:db8::2']));
        $this->assertNull($this->refusal('SVCB', ['1 svc.example.com. alpn=h2', '2 svc.example.com. alpn=h2']));
        $this->assertNull($this->refusal('TXT', ['"a."', '"a"']));
        $this->assertNull($this->refusal('A', ['192.0.2.1']));
    }

    public function testKeepsAnMxOrSrvTargetAtTwoPriorities(): void
    {
        $this->assertNull($this->refusal('MX', [['content' => 'mail.example.org', 'priority' => 10], ['content' => 'mail.example.org', 'priority' => 20]]));
        $this->assertNull($this->refusal('SRV', [['content' => '0 5060 sip.example.org', 'priority' => 10], ['content' => '0 5060 sip.example.org', 'priority' => 20]]));
        $this->assertSame(409, $this->refusal('MX', [['content' => 'mail.example.org.', 'priority' => 10], ['content' => 'mail.example.org', 'priority' => 10]])['status'] ?? null);
    }

    public function testPriorityMattersOnlyWherePowerdnsStoresIt(): void
    {
        $this->assertTrue(ApiDnsBackendProvider::sameStoredRecord('A', '192.0.2.1', 10, '192.0.2.1', 20));
        $this->assertFalse(ApiDnsBackendProvider::sameStoredRecord('SRV', '0 5060 sip.example.org', 10, '0 5060 sip.example.org', 20));
        $this->assertTrue(ApiDnsBackendProvider::sameStoredRecord('MX', 'mail.example.org', 10, 'mail.example.org.', 10));
    }

    public function testSameContentComparesOnlyAaaaAsAddresses(): void
    {
        $this->assertTrue(DnsFormatter::sameContent('aaaa', '2001:db8::1', '2001:0db8:0:0::1'));
        $this->assertFalse(DnsFormatter::sameContent('A', '192.0.2.1', '192.0.2.01'));
        $this->assertFalse(DnsFormatter::sameContent('AAAA', 'not-an-address', 'also-not'));
        $this->assertTrue(DnsFormatter::sameContent('TXT', '"x"', '"x"'));
    }

    public function testSameStoredContentKeepsDotsWherePowerdnsDoes(): void
    {
        $this->assertTrue(ApiDnsBackendProvider::sameStoredContent('CNAME', 'a.example.org.', 'a.example.org'));
        $this->assertFalse(ApiDnsBackendProvider::sameStoredContent('TXT', 'a.', 'a'));
    }
}
