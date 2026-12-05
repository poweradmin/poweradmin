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
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Service\DnsValidation\AFSDBRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Service\Validation\RecordField;

/**
 * Tests for the AFSDBRecordValidator
 *
 * Validates that AFSDB records are handled according to:
 * - RFC 1183 Section 1: AFS Data Base location (AFSDB RR)
 * - RFC 5864: DNS SRV Resource Records for AFS (updates RFC 1183)
 */
class AFSDBRecordValidatorTest extends TestCase
{
    private AFSDBRecordValidator $validator;
    private HostnameValidator $hostnameValidator;

    protected function setUp(): void
    {
        $this->hostnameValidator = new HostnameValidator(new HostnamePolicy(true, true));

        $this->validator = new AFSDBRecordValidator($this->hostnameValidator);
    }

    public function testValidateWithValidData()
    {
        $content = 'afs.example.com';
        $name = 'example.com';
        $prio = 1; // AFS cell database server
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $this->assertEmpty($result->getErrors());

        $data = $result->getData();
        $this->assertEquals('1 ' . $content, $data['content']);
        $this->assertEquals($name, $data['name']);
        $this->assertEquals(0, $data['prio']);
        $this->assertEquals(3600, $data['ttl']);
    }

    public function testValidateWithValidSubtypeTwoData()
    {
        $content = 'dce.example.com';
        $name = 'example.com';
        $prio = 2; // DCE authenticated name server
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $this->assertEmpty($result->getErrors());
        $data = $result->getData();
        $this->assertEquals('2 ' . $content, $data['content']);
        $this->assertEquals($name, $data['name']);
        $this->assertEquals(0, $data['prio']);
        $this->assertEquals(3600, $data['ttl']);
    }

    public function testValidateWithInvalidHostname()
    {
        $content = '-invalid-hostname.example.com'; // Invalid hostname
        $name = 'example.com';
        $prio = 1;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithInvalidDomainName()
    {
        $content = 'valid.example.com';
        $name = '-invalid-domain.com'; // Invalid domain name
        $prio = 1;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithInvalidSubtype()
    {
        $content = 'afs.example.com';
        $name = 'example.com';
        $prio = 3; // Invalid subtype (only 1 and 2 are valid)
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertNotEmpty($result->getErrors());
        $this->assertStringContainsString('subtype', $result->getFirstError());
    }

    public function testValidateWithInvalidTTL()
    {
        $content = 'afs.example.com';
        $name = 'example.com';
        $prio = 1;
        $ttl = -1; // Invalid TTL
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertNotEmpty($result->getErrors());
        $this->assertStringContainsString('TTL', $result->getFirstError());
        $this->assertSame(RecordField::TTL, $result->getField());
    }

    public function testValidateWithEmptySubtype()
    {
        $content = 'afs.example.com';
        $name = 'example.com';
        $prio = ''; // Empty subtype should default to 1
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals('1 afs.example.com', $data['content']); // Should default to 1
    }

    public function testSubtypeInTheContentIsWhatPowerDnsReads(): void
    {
        $result = $this->validator->validate('2 afs.example.com', 'example.com', 0, 3600, 86400);

        $this->assertTrue($result->isValid());
        $this->assertSame('2 afs.example.com', $result->getData()['content']);
        $this->assertSame(0, $result->getData()['prio']);
    }

    public function testSubtypeInTheContentWinsOverPrio(): void
    {
        $this->assertSame('1 afs.example.com', $this->validator->validate('1 afs.example.com', 'example.com', 2, 3600, 86400)->getData()['content']);
    }

    public function testBareHostnameWithPrioZeroGetsSubtypeOne(): void
    {
        $this->assertSame('1 afs.example.com', $this->validator->validate('afs.example.com', 'example.com', 0, 3600, 86400)->getData()['content']);
    }

    public function testAnOlderRowGetsItsSubtypeFoldedIntoTheContent(): void
    {
        $this->assertSame('2 afs.example.com', RecordType::contentWithPreference('AFSDB', 'afs.example.com', 2));
        $this->assertSame('1 afs.example.com', RecordType::contentWithPreference('afsdb', '1 afs.example.com', 2));
        $this->assertSame('afs.example.com', RecordType::contentWithPreference('CNAME', 'afs.example.com', 2));
        $this->assertSame('1 afs.example.com', RecordType::contentWithPreference('AFSDB', 'afs.example.com', 0));
        $this->assertSame('0 1000:0000:0000:0001', RecordType::contentWithPreference('NID', '1000:0000:0000:0001', 0));
    }

    public function testInvalidSubtypeInTheContentIsRefused(): void
    {
        $this->assertFalse($this->validator->validate('3 afs.example.com', 'example.com', 0, 3600, 86400)->isValid());
    }

    public function testValidateWithDefaultTTL()
    {
        $content = 'afs.example.com';
        $name = 'example.com';
        $prio = 1;
        $ttl = ''; // Empty TTL should use default
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals(86400, $data['ttl']);
    }

    /**
     * Test validation with non-FQDN hostname (should fail)
     */
    public function testValidateWithNonFqdnHostname()
    {
        $content = 'afsserver'; // Not an FQDN
        $name = 'example.com';
        $prio = 1;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('hostname', $result->getFirstError());
    }

    /**
     * Test for deprecation warning message
     */
    public function testValidateWithDeprecationWarning()
    {
        $content = 'afs.example.com';
        $name = 'example.com';
        $prio = 1;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        // Check for deprecation warning
        $this->assertTrue($result->hasWarnings());
        $this->assertCount(1, $result->getWarnings());
        $this->assertStringContainsString('deprecated', $result->getFirstWarning());
        $this->assertStringContainsString('SRV', $result->getFirstWarning());
    }

    /**
     * Test validation with complete RFC example
     */
    public function testValidateWithRfcExample()
    {
        // Based on RFC 1183 example format
        $content = 'afsdb1.andrew.cmu.edu';
        $name = 'andrew.cmu.edu';
        $prio = 1;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals('1 ' . $content, $data['content']);
        $this->assertEquals($name, $data['name']);
        $this->assertEquals(0, $data['prio']);
        $this->assertEquals(3600, $data['ttl']);
    }
}
