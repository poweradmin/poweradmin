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

namespace Poweradmin\Tests\Unit\Dns;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\DnsValidation\TTLValidator;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Service\Validation\RecordField;

/**
 * Tests for the TTLValidator
 *
 * These tests verify compliance with RFC recommendations for TTL values.
 * RFC 1035 sets the maximum TTL value at 2^31-1 (2147483647 seconds).
 * RFC 2308 recommends a minimum TTL of 1-3 hours (3600-10800 seconds) for normal records
 * and recommends negative caching TTLs of 1-3 hours.
 */
class TTLValidatorTest extends TestCase
{
    private TTLValidator $ttlValidator;

    protected function setUp(): void
    {
        $this->ttlValidator = new TTLValidator();
    }

    /**
     * Test that default TTL is used when TTL is empty
     */
    public function testDefaultTtlIsUsedWhenTtlIsEmpty(): void
    {
        $defaultTtl = 3600;

        $result1 = $this->ttlValidator->validate("", $defaultTtl);
        $this->assertTrue($result1->isValid());
        $this->assertEquals(['ttl' => $defaultTtl], $result1->getData());

        $result2 = $this->ttlValidator->validate(null, $defaultTtl);
        $this->assertTrue($result2->isValid());
        $this->assertEquals(['ttl' => $defaultTtl], $result2->getData());
    }

    /**
     * Test basic valid TTL values
     */
    public function testValidTtlValues(): void
    {
        $defaultTtl = 3600;

        $result1 = $this->ttlValidator->validate(60, $defaultTtl);
        $this->assertTrue($result1->isValid());
        $this->assertEquals(['ttl' => 60], $result1->getData());

        $result2 = $this->ttlValidator->validate(86400, $defaultTtl);
        $this->assertTrue($result2->isValid());
        $this->assertEquals(['ttl' => 86400], $result2->getData());

        $result3 = $this->ttlValidator->validate(2147483647, $defaultTtl);
        $this->assertTrue($result3->isValid());
        $this->assertEquals(['ttl' => 2147483647], $result3->getData());

        $result4 = $this->ttlValidator->validate(0, $defaultTtl);
        $this->assertTrue($result4->isValid());
        $this->assertEquals(['ttl' => 0], $result4->getData());
    }

    /**
     * Test invalid TTL values
     */
    public function testInvalidTtlValues(): void
    {
        $defaultTtl = 3600;

        $result1 = $this->ttlValidator->validate(-1, $defaultTtl);
        $this->assertFalse($result1->isValid());
        $this->assertNotEmpty($result1->getErrors());
        $this->assertSame(RecordField::TTL, $result1->getField());

        $result2 = $this->ttlValidator->validate(2147483648, $defaultTtl);
        $this->assertFalse($result2->isValid());
        $this->assertSame(RecordField::TTL, $result2->getField());

        $result3 = $this->ttlValidator->validate("invalid", $defaultTtl);
        $this->assertFalse($result3->isValid());
        $this->assertSame(RecordField::TTL, $result3->getField());
    }

    public function testInvalidDefaultTtlNamesTheTtlField(): void
    {
        $result = $this->ttlValidator->validate("", "not-a-number");

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('default TTL', $result->getFirstError());
        $this->assertSame(RecordField::TTL, $result->getField());
    }

    /**
     * Test string TTL values are converted to integers
     */
    public function testTtlIsConvertedToInteger(): void
    {
        $defaultTtl = 3600;
        $result = $this->ttlValidator->validate("3600", $defaultTtl);
        $this->assertTrue($result->isValid());
        $ttl = $result->getData()['ttl'];
        $this->assertIsInt($ttl);
        $this->assertEquals(3600, $ttl);
    }

    public function testShortTtlGetsWarning(): void
    {
        $result = $this->ttlValidator->validate(60, 3600, true);

        $this->assertTrue($result->isValid());
        $this->assertSame(60, $result->getData()['ttl']);
        $this->assertCount(1, $result->getData()['warnings']);
        $this->assertStringContainsString('below the recommended minimum of 300 seconds', $result->getData()['warnings'][0]);
    }

    public function testVeryLongTtlGetsWarning(): void
    {
        $result = $this->ttlValidator->validate(2592000, 3600, true);

        $this->assertTrue($result->isValid());
        $this->assertCount(1, $result->getData()['warnings']);
        $this->assertStringContainsString('above the recommended maximum of 604800 seconds', $result->getData()['warnings'][0]);
    }

    public function testRecommendedTtlHasNoWarnings(): void
    {
        $this->assertSame(['ttl' => 3600], $this->ttlValidator->validate(3600, 3600, true)->getData());
        $this->assertSame(['ttl' => 86400], $this->ttlValidator->validate(86400, 3600, true)->getData());
    }

    public function testSoaTtlBelowOneHourGetsSoaWarning(): void
    {
        $result = $this->ttlValidator->validateForRecordType(300, 3600, RecordType::SOA);

        $this->assertTrue($result->isValid());
        $this->assertCount(1, $result->getData()['warnings']);
        $this->assertStringContainsString('SOA record TTL (300) is below the recommended minimum of 3600 seconds', $result->getData()['warnings'][0]);
    }

    public function testSoaTtlOfOneHourHasNoWarning(): void
    {
        $this->assertSame(['ttl' => 3600], $this->ttlValidator->validateForRecordType(3600, 3600, RecordType::SOA)->getData());
    }

    public function testNonSoaRecordTypesUseGenericRulesOnly(): void
    {
        $this->assertSame(['ttl' => 300], $this->ttlValidator->validateForRecordType(300, 3600, RecordType::CAA)->getData());
        $this->assertSame(['ttl' => 3600], $this->ttlValidator->validateForRecordType(3600, 3600, RecordType::DNSKEY)->getData());
    }

    public function testEmptyTtlFallsBackToDefaultAndWarnsWhenChecked(): void
    {
        $result = $this->ttlValidator->validate('', 60, true);

        $this->assertSame(60, $result->getData()['ttl']);
        $this->assertCount(1, $result->getData()['warnings']);
    }

    public function testTtlBoundaryConditions(): void
    {
        $max = $this->ttlValidator->validate(2147483647, 3600, true);
        $this->assertTrue($max->isValid());
        $this->assertCount(1, $max->getData()['warnings']);
        $this->assertStringContainsString('above the recommended maximum', $max->getData()['warnings'][0]);

        $this->assertFalse($this->ttlValidator->validate(2147483648, 3600)->isValid());

        $min = $this->ttlValidator->validate(0, 3600, true);
        $this->assertTrue($min->isValid());
        $this->assertCount(1, $min->getData()['warnings']);
        $this->assertStringContainsString('below the recommended minimum', $min->getData()['warnings'][0]);

        $this->assertFalse($this->ttlValidator->validate(-1, 3600)->isValid());
    }

    public function testUnitSuffixedTtlIsRejected(): void
    {
        foreach (['1d', '1h', '60m', '3600s', '1w', '1x'] as $value) {
            $result = $this->ttlValidator->validate($value, 3600);
            $this->assertFalse($result->isValid(), $value);
            $this->assertSame(RecordField::TTL, $result->getField(), $value);
        }
    }
}
