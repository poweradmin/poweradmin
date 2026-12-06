<?php

namespace Poweradmin\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\RecordType;

class RecordTypeTest extends TestCase
{
    public function testConstantsExist(): void
    {
        // Verify that the constants exist
        $this->assertTrue(defined(RecordType::class . '::DOMAIN_ZONE_COMMON_RECORDS'));
        $this->assertTrue(defined(RecordType::class . '::REVERSE_ZONE_COMMON_RECORDS'));
        $this->assertTrue(defined(RecordType::class . '::DNSSEC_TYPES'));
        $this->assertTrue(defined(RecordType::class . '::LESS_COMMON_RECORDS'));
    }

    public function testDomainZoneCommonRecordsContainExpectedTypes(): void
    {
        // Verify DOMAIN_ZONE_COMMON_RECORDS contains expected types
        $this->assertContains('A', RecordType::DOMAIN_ZONE_COMMON_RECORDS);
        $this->assertContains('AAAA', RecordType::DOMAIN_ZONE_COMMON_RECORDS);
        $this->assertContains('MX', RecordType::DOMAIN_ZONE_COMMON_RECORDS);
        $this->assertContains('NS', RecordType::DOMAIN_ZONE_COMMON_RECORDS);
        $this->assertContains('SOA', RecordType::DOMAIN_ZONE_COMMON_RECORDS);
        $this->assertContains('TXT', RecordType::DOMAIN_ZONE_COMMON_RECORDS);
    }

    public function testReverseZoneCommonRecordsContainExpectedTypes(): void
    {
        // Verify REVERSE_ZONE_COMMON_RECORDS contains expected types
        $this->assertContains('PTR', RecordType::REVERSE_ZONE_COMMON_RECORDS);
        $this->assertContains('CNAME', RecordType::REVERSE_ZONE_COMMON_RECORDS);
        $this->assertContains('NS', RecordType::REVERSE_ZONE_COMMON_RECORDS);
        $this->assertContains('SOA', RecordType::REVERSE_ZONE_COMMON_RECORDS);
    }

    public function testDnssecTypesContainExpectedTypes(): void
    {
        // Verify DNSSEC_TYPES contains expected types
        $this->assertContains('DNSKEY', RecordType::DNSSEC_TYPES);
        $this->assertContains('DS', RecordType::DNSSEC_TYPES);
        $this->assertContains('RRSIG', RecordType::DNSSEC_TYPES);
        $this->assertContains('NSEC', RecordType::DNSSEC_TYPES);
        $this->assertContains('NSEC3', RecordType::DNSSEC_TYPES);
    }

    public function testLessCommonRecordsContainExpectedTypes(): void
    {
        // Verify LESS_COMMON_RECORDS contains expected types
        $this->assertContains('CAA', RecordType::LESS_COMMON_RECORDS);
        $this->assertContains('TLSA', RecordType::LESS_COMMON_RECORDS);
        $this->assertContains('SSHFP', RecordType::LESS_COMMON_RECORDS);
        $this->assertContains('HTTPS', RecordType::LESS_COMMON_RECORDS);
    }

    public function testABareKxWithoutAPreferenceGetsTheDefault(): void
    {
        $this->assertSame('10 kx.example.com', RecordType::contentWithPreference('KX', 'kx.example.com', 0));
        $this->assertSame('20 kx.example.com', RecordType::contentWithPreference('KX', 'kx.example.com', 20));
        // Preference 0 is written in the content and kept
        $this->assertSame('0 kx.example.com', RecordType::contentWithPreference('KX', '0 kx.example.com', 0));
    }

    public function testAPartialUpdateMovesALonePriorityIntoTheContentAndKeepsTheStoredNumber(): void
    {
        $stored = ['type' => 'KX', 'content' => '10 kx.example.com', 'prio' => 0];
        $this->assertSame(['20 kx.example.com', 0], RecordType::mergePreferenceUpdate('KX', $stored, '10 kx.example.com', 20, false, true));
        $this->assertSame(['10 kx.other.com', 0], RecordType::mergePreferenceUpdate('kx', $stored, 'kx.other.com', 0, true, false));
        // An older row that kept the number in prio
        $legacy = ['type' => 'KX', 'content' => 'kx.example.com', 'prio' => 30];
        $this->assertSame(['30 kx.other.com', 0], RecordType::mergePreferenceUpdate('KX', $legacy, 'kx.other.com', 30, true, false));
        // Both or neither given, full content, or another type: left as sent
        $this->assertSame(['kx.other.com', 5], RecordType::mergePreferenceUpdate('KX', $stored, 'kx.other.com', 5, true, true));
        $this->assertSame(['15 kx.other.com', 0], RecordType::mergePreferenceUpdate('KX', $stored, '15 kx.other.com', 0, true, false));
        $this->assertSame(['mail.example.com', 20], RecordType::mergePreferenceUpdate('MX', ['type' => 'MX', 'content' => 'mail.example.com', 'prio' => 10], 'mail.example.com', 20, false, true));
        // A lone priority 0 is "not given" for KX and AFSDB, a real value for NID
        $this->assertSame(['10 kx.example.com', 0], RecordType::mergePreferenceUpdate('KX', $stored, '10 kx.example.com', 0, false, true));
        $this->assertSame(['30 kx.example.com', 0], RecordType::mergePreferenceUpdate('KX', $legacy, 'kx.example.com', 0, false, true));
        $this->assertSame(['0 0014:4fff:ff20:ee64', 0], RecordType::mergePreferenceUpdate('NID', ['type' => 'NID', 'content' => '10 0014:4fff:ff20:ee64', 'prio' => 0], '10 0014:4fff:ff20:ee64', 0, false, true));
        $this->assertSame(['2 afs.example.com', 0], RecordType::mergePreferenceUpdate('AFSDB', ['type' => 'AFSDB', 'content' => '1 afs.example.com', 'prio' => 0], '1 afs.example.com', 2, false, true));
    }

    public function testALegacyPreferenceRowIsTheBareValueWithTheNumbersThatFoldToIt(): void
    {
        $this->assertSame(['kx.example.com', [20]], RecordType::legacyPreferenceRow('KX', '20 kx.example.com'));
        $this->assertSame(['kx.example.com', [10, 0]], RecordType::legacyPreferenceRow('KX', '10 kx.example.com'));
        $this->assertSame(['afs.example.com', [1, 0]], RecordType::legacyPreferenceRow('AFSDB', '1 afs.example.com'));
        $this->assertNull(RecordType::legacyPreferenceRow('KX', 'kx.example.com'));
        $this->assertNull(RecordType::legacyPreferenceRow('KX', '0 kx.example.com'));
        $this->assertSame(['0014:4fff:ff20:ee64', [0]], RecordType::legacyPreferenceRow('NID', '0 0014:4fff:ff20:ee64'));
        $this->assertNull(RecordType::legacyPreferenceRow('MX', '10 mail.example.com'));
    }

    public function testHasPriorityFollowsTheTypesWithPriorityList(): void
    {
        foreach (['MX', 'SRV'] as $type) {
            $this->assertTrue(RecordType::hasPriority($type), $type);
        }
        // NAPTR keeps order and preference inside the content, and lookups are case-sensitive
        foreach (['A', 'CNAME', 'NAPTR', 'SOA', 'mx', ''] as $type) {
            $this->assertFalse(RecordType::hasPriority($type), $type);
        }
    }
}
