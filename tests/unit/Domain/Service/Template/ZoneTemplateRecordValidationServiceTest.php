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

namespace Poweradmin\Tests\Unit\Domain\Service\Template;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\PdnsCapabilities;
use Poweradmin\Domain\Service\DnsValidation\DnsValidatorRegistry;
use Poweradmin\Domain\Service\Template\ZoneTemplateRecordValidationService;
use TestHelpers\SqliteDnsBackendTestCase;
use TestHelpers\FakeConfiguration;

/**
 * Test for zone template record validation
 *
 * Issue #560: template records are not validated, so a template can produce a zone
 * PowerDNS refuses to serve
 * @see https://github.com/poweradmin/poweradmin/issues/560
 */
class ZoneTemplateRecordValidationServiceTest extends SqliteDnsBackendTestCase
{

    private ZoneTemplateRecordValidationService $service;

    protected function setUp(): void
    {
        $config = new FakeConfiguration();

        // Template records are checked by syntax only, so the backend stays empty
        $this->service = new ZoneTemplateRecordValidationService(
            new DnsValidatorRegistry($config, $this->sqliteBackendProvider())
        );
    }

    private function validate(string $name, string $type, string $content, int $ttl = 3600, int $prio = 0): bool
    {
        return $this->service->validate($name, $type, $content, $ttl, $prio, 3600)->isValid();
    }

    public function testAcceptsSoaBuiltFromPlaceholders(): void
    {
        $this->assertTrue($this->validate(
            '[ZONE]',
            'SOA',
            '[NS1] [HOSTMASTER] [SERIAL] [SOA_REFRESH] [SOA_RETRY] [SOA_EXPIRE] [SOA_MINIMUM]'
        ));
    }

    public function testRefusesControlCharactersInContent(): void
    {
        $this->assertFalse($this->validate('[ZONE]', 'CSYNC', "66 3 AAAA\n NS A"));
        $this->assertFalse($this->validate('www.example.com', 'A', "192.0.2.1\t"));
        $this->assertFalse($this->validate('www.example.com', 'LUA', "A \"ifportup(443)\n\""));
        $this->assertTrue($this->validate('www.example.com', 'A', '192.0.2.1'));
    }

    public function testRefusesC1ControlsAndInvalidUtf8ButKeepsOtherUnicode(): void
    {
        // HINFO has no printability check of its own, so only the shared guard catches these
        $this->assertFalse($this->validate('www.example.com', 'HINFO', "\"a\u{0085}b\" \"linux\""));
        $this->assertFalse($this->validate('www.example.com', 'HINFO', "\"a\xC3b\" \"linux\""));
        $this->assertTrue($this->validate('www.example.com', 'HINFO', "\"caf\u{00E9}\" \"linux\""));
    }

    public function testCnameSiblingCheckComparesResolvedOwnerNames(): void
    {
        $siblings = [
            ['id' => 1, 'name' => 'www.[ZONE]', 'type' => 'A'],
            ['id' => 2, 'name' => 'mail', 'type' => 'CNAME'],
            ['id' => 3, 'name' => '[ZONE]', 'type' => 'NS'],
        ];
        $service = $this->service;

        // A CNAME beside an A at the same owner, however the name is written
        $this->assertFalse($service->validateCnameSiblings('WWW', 'CNAME', $siblings)->isValid());
        $this->assertFalse($service->validateCnameSiblings('www.[ZONE]', 'CNAME', $siblings)->isValid());
        // A record beside an existing CNAME, and a second CNAME
        $this->assertFalse($service->validateCnameSiblings('mail.[ZONE]', 'MX', $siblings)->isValid());
        $this->assertFalse($service->validateCnameSiblings('Mail', 'CNAME', $siblings)->isValid());
        // A CNAME never sits at the apex, even in a template without SOA
        $this->assertFalse($service->validateCnameSiblings('@', 'CNAME', [])->isValid());
        $this->assertFalse($service->validateCnameSiblings('[ZONE]', 'CNAME', [])->isValid());
        // No conflict: other names, and non-CNAME types sharing a name
        $this->assertTrue($service->validateCnameSiblings('ftp', 'CNAME', $siblings)->isValid());
        $this->assertTrue($service->validateCnameSiblings('www', 'AAAA', $siblings)->isValid());
    }

    public function testCnameSiblingCheckLeavesOutTheRecordBeingEdited(): void
    {
        $siblings = [['id' => 2, 'name' => 'mail', 'type' => 'CNAME']];
        $service = $this->service;

        $this->assertTrue($service->validateCnameSiblings('mail', 'CNAME', $siblings, 2)->isValid());
        $this->assertTrue($service->validateCnameSiblings('mail', 'A', $siblings, 2)->isValid());
        $this->assertFalse($service->validateCnameSiblings('mail', 'A', $siblings, 9)->isValid());
    }

    public function testAnEditThatKeepsItsOwnerAndCnameStateIsNotRefusedForAnOlderConflict(): void
    {
        // Saved before the check existed: an A and a CNAME at www, and a CNAME at the apex
        $siblings = [
            ['id' => 1, 'name' => 'www', 'type' => 'A'],
            ['id' => 2, 'name' => 'www.[ZONE]', 'type' => 'CNAME'],
            ['id' => 3, 'name' => '@', 'type' => 'CNAME'],
        ];
        $service = $this->service;

        $this->assertTrue($service->validateCnameSiblings('www', 'A', $siblings, 1, $siblings[0])->isValid());
        $this->assertTrue($service->validateCnameSiblings('WWW', 'AAAA', $siblings, 1, $siblings[0])->isValid());
        $this->assertTrue($service->validateCnameSiblings('www', 'CNAME', $siblings, 2, $siblings[1])->isValid());
        $this->assertTrue($service->validateCnameSiblings('[ZONE]', 'CNAME', $siblings, 3, $siblings[2])->isValid());
        // Moving onto a CNAME's name, or turning the A into a CNAME, is a new conflict
        $this->assertFalse($service->validateCnameSiblings('www', 'CNAME', $siblings, 1, $siblings[0])->isValid());
        $this->assertFalse($service->validateCnameSiblings('www', 'MX', $siblings, 3, ['name' => 'mail', 'type' => 'MX'])->isValid());
    }

    public function testCnameSiblingCheckResolvesTrailingDotsAndOtherPlaceholders(): void
    {
        $siblings = [['id' => 1, 'name' => 'www.[ZONE].', 'type' => 'A']];
        $service = $this->service;

        $this->assertFalse($service->validateCnameSiblings('www', 'CNAME', $siblings)->isValid());
        $this->assertFalse($service->validateCnameSiblings('[DOMAIN].[TLD]', 'CNAME', [])->isValid());
    }

    public function testAcceptsApexMarkerAsName(): void
    {
        $this->assertTrue($this->validate('@', 'A', '192.0.2.1'));
        $this->assertFalse($this->validate('@.' . str_repeat('a', 70) . '.example.com', 'A', '192.0.2.1'));
    }

    public function testAcceptsShortSoaCompletedAtZoneCreation(): void
    {
        // Zone creation appends the configured timers when rdata has fewer than 7 fields
        $this->assertTrue($this->validate('[ZONE]', 'SOA', '[NS1] [HOSTMASTER] [SERIAL]'));
    }

    /**
     * Completion has to pad only the fields that are missing. Appending a fixed four
     * timers pushes a partially-specified SOA past the seven the validator allows,
     * which refused to save a template record that had saved fine before.
     */
    #[DataProvider('partialSoaProvider')]
    public function testAcceptsPartiallySpecifiedSoa(string $content): void
    {
        $this->assertTrue($this->validate('[ZONE]', 'SOA', $content));
    }

    public static function partialSoaProvider(): array
    {
        return [
            'refresh only' => ['[NS1] [HOSTMASTER] [SERIAL] [SOA_REFRESH]'],
            'refresh and retry' => ['[NS1] [HOSTMASTER] [SERIAL] [SOA_REFRESH] [SOA_RETRY]'],
            'all but minimum' => ['[NS1] [HOSTMASTER] [SERIAL] [SOA_REFRESH] [SOA_RETRY] [SOA_EXPIRE]'],
            'literal timers' => ['ns1.example.com. hostmaster.example.com. 2024010101 3600'],
        ];
    }

    public function testRejectsSoaWithNonNumericTimers(): void
    {
        $this->assertFalse($this->validate(
            '[ZONE]',
            'SOA',
            '[NS1] [HOSTMASTER] [SERIAL] not a number at all'
        ));
    }

    public function testRejectsSoaWithGarbageContent(): void
    {
        $this->assertFalse($this->validate('[ZONE]', 'SOA', 'this is not an soa record'));
    }

    public function testRejectsNidWithoutPreference(): void
    {
        // A template record is applied as stored, so the bare node id would reach PowerDNS
        $this->assertFalse($this->validate('nid.[ZONE]', 'NID', '1000:0000:0000:0001', 3600, 10));
        $this->assertTrue($this->validate('nid.[ZONE]', 'NID', '10 1000:0000:0000:0001'));
    }

    public function testRefusesAnAfsdbTemplateRecordWithoutASubtypeInTheContent(): void
    {
        // The template forms send prio 0 for AFSDB, so a bare hostname would be applied as subtype 0
        $this->assertFalse($this->validate('afs.[ZONE]', 'AFSDB', 'afs.example.com', 3600, 0));
        $this->assertTrue($this->validate('afs.[ZONE]', 'AFSDB', '1 afs.example.com'));
    }

    public function testAcceptsValidARecord(): void
    {
        $this->assertTrue($this->validate('www.[ZONE]', 'A', '192.0.2.1'));
    }

    public function testRejectsARecordWithNonIpContent(): void
    {
        $this->assertFalse($this->validate('www.[ZONE]', 'A', 'not-an-ip'));
    }

    public function testRejectsARecordWithIpv6Content(): void
    {
        $this->assertFalse($this->validate('www.[ZONE]', 'A', '2001:db8::1'));
    }

    public function testAcceptsValidAaaaRecord(): void
    {
        $this->assertTrue($this->validate('www.[ZONE]', 'AAAA', '2001:db8::1'));
    }

    public function testAcceptsValidMxRecord(): void
    {
        $this->assertTrue($this->validate('[ZONE]', 'MX', 'mail.[ZONE]', 3600, 10));
    }

    public function testRejectsMxRecordWithInvalidTarget(): void
    {
        $this->assertFalse($this->validate('[ZONE]', 'MX', 'not a hostname', 3600, 10));
    }

    public function testAcceptsValidNsRecord(): void
    {
        $this->assertTrue($this->validate('[ZONE]', 'NS', '[NS1]'));
    }

    public function testAcceptsCnameWithoutZoneContext(): void
    {
        // The zone-scoped conflict checks are skipped: a template record has no zone yet
        $this->assertTrue($this->validate('www.[ZONE]', 'CNAME', '[ZONE]'));
    }

    public function testRejectsCnameWithInvalidTarget(): void
    {
        $this->assertFalse($this->validate('www.[ZONE]', 'CNAME', 'not a hostname'));
    }

    public function testRejectsUnknownPlaceholderInAContent(): void
    {
        $this->assertFalse($this->validate('www.[ZONE]', 'A', '[CUSTOM_IP]'));
    }

    public function testRejectsUnknownPlaceholderInHostname(): void
    {
        $this->assertFalse($this->validate('[CUSTOM].[ZONE]', 'A', '192.0.2.1'));
    }

    public function testAcceptsLiteralBracketsInTxt(): void
    {
        $this->assertTrue($this->validate('[ZONE]', 'TXT', '"v=spf1 [CUSTOM] -all"'));
    }

    public function testRejectsInvalidTtl(): void
    {
        $this->assertFalse($this->validate('www.[ZONE]', 'A', '192.0.2.1', -5));
    }

    public function testRejectsUnknownTypeEvenWithPlaceholderContent(): void
    {
        // Applying the template writes the record without validating it again
        $this->assertFalse($this->validate('www.[ZONE]', 'TYPE65280', '\# 2 zz'));
        $this->assertFalse($this->validate('www.[ZONE]', 'FOO', '[CUSTOM_IP]'));
    }

    public function testRejectsTypeTheConnectedServerCannotLoad(): void
    {
        $config = new FakeConfiguration();
        $service = new ZoneTemplateRecordValidationService(
            new DnsValidatorRegistry($config, $this->sqliteBackendProvider(), fn(): PdnsCapabilities => PdnsCapabilities::fromVersion('4.9.0'))
        );

        $result = $service->validate('pay.[ZONE]', 'WALLET', 'BTC 1abc', 3600, 0, 3600);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('cannot load WALLET records', $result->getFirstError());
    }
    public function testRefusesTypeOutsideTheConfiguredListsButKeepsAStoredRow(): void
    {
        $config = new FakeConfiguration(['dns' => ['domain_record_types' => ['A', 'MX', 'SRV']]]);
        $service = new ZoneTemplateRecordValidationService(
            new DnsValidatorRegistry($config, $this->sqliteBackendProvider())
        );
        $lua = 'A "ifportup(443, {\'192.0.2.1\'})"';

        $this->assertSame('Invalid record type.', $service->validate('www.[ZONE]', 'LUA', $lua, 3600, 0, 3600)->getFirstError());
        // A TTL edit of a row stored before the list narrowed still saves
        $stored = ['type' => 'LUA', 'content' => $lua];
        $this->assertNotSame('Invalid record type.', $service->validate('www.[ZONE]', 'LUA', $lua, 600, 0, 3600, $stored)->getFirstError());
        // Changing its content does not
        $this->assertSame('Invalid record type.', $service->validate('www.[ZONE]', 'LUA', 'A "ifportup(80, {\'192.0.2.1\'})"', 600, 0, 3600, $stored)->getFirstError());
    }
}
