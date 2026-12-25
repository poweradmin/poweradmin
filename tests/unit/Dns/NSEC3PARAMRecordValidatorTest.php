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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Service\DnsValidation\NSEC3PARAMRecordValidator;

class NSEC3PARAMRecordValidatorTest extends TestCase
{
    private NSEC3PARAMRecordValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new NSEC3PARAMRecordValidator(new HostnameValidator(new HostnamePolicy()));
    }

    public function testValidateAcceptsWildcardOwnerName(): void
    {
        $result = $this->validator->validate('1 0 10 AB12CD', '*.example.com', '', 3600, 86400);

        $this->assertTrue($result->isValid());
        $this->assertSame('*.example.com', $result->getData()['name']);
    }

    /**
     * Test validation with valid NSEC3PARAM content
     */
    public function testValidateWithValidNSEC3PARAMContent(): void
    {
        $result = $this->validator->validate(
            '1 0 10 AB12CD',                                  // content
            'example.com',                                    // name
            '',                                               // prio (empty as not used for NSEC3PARAM)
            3600,                                             // ttl
            86400                                             // defaultTTL
        );

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals('1 0 10 AB12CD', $data['content']);
        $this->assertEquals(3600, $data['ttl']);
        $this->assertEquals(0, $data['prio']);
        $this->assertEquals('example.com', $data['name']);

        // Check for extracted field values
        $this->assertEquals(1, $data['algorithm']);
        $this->assertEquals(0, $data['flags']);
        $this->assertEquals(10, $data['iterations']);
        $this->assertEquals('AB12CD', $data['salt']);

        // Check for warnings array
        $this->assertTrue($result->hasWarnings());
        $this->assertIsArray($result->getWarnings());
        $this->assertNotEmpty($result->getWarnings());

        // Check for RFC 9276 iteration warning (iterations > 0)
        $iterationWarningFound = false;
        foreach ($result->getWarnings() as $warning) {
            if (strpos($warning, 'RFC 9276 recommends using 0 iterations') !== false) {
                $iterationWarningFound = true;
                break;
            }
        }
        $this->assertTrue($iterationWarningFound, 'Warning about iterations > 0 not found');

        // Check for salt warning (salt is not empty)
        $saltWarningFound = false;
        foreach ($result->getWarnings() as $warning) {
            if (strpos($warning, 'RFC 9276 recommends NOT using a salt') !== false) {
                $saltWarningFound = true;
                break;
            }
        }
        $this->assertTrue($saltWarningFound, 'Warning about non-empty salt not found');
    }

    /**
     * Test validation with empty salt
     */
    public function testValidateWithEmptySalt(): void
    {
        $result = $this->validator->validate(
            '1 0 5 -',                                        // content with empty salt
            'example.com',                                    // name
            '',                                               // prio
            3600,                                             // ttl
            86400                                             // defaultTTL
        );

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals('1 0 5 -', $data['content']);
        $this->assertEquals(3600, $data['ttl']);
        $this->assertEquals(0, $data['prio']);
    }

    /**
     * Test validation with empty content
     */
    public function testValidateWithEmptyContent(): void
    {
        $result = $this->validator->validate(
            '',                                               // empty content
            'example.com',                                    // name
            '',                                               // prio
            3600,                                             // ttl
            86400                                             // defaultTTL
        );

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('cannot be empty', $result->getFirstError());
    }

    /**
     * Test validation with too few fields
     */
    public function testValidateWithTooFewFields(): void
    {
        $result = $this->validator->validate(
            '1 0 5',                                          // missing salt
            'example.com',                                    // name
            '',                                               // prio
            3600,                                             // ttl
            86400                                             // defaultTTL
        );

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('must contain exactly', $result->getFirstError());
    }

    /**
     * Test validation with too many fields
     */
    public function testValidateWithTooManyFields(): void
    {
        $result = $this->validator->validate(
            '1 0 5 - extrafield',                             // too many fields
            'example.com',                                    // name
            '',                                               // prio
            3600,                                             // ttl
            86400                                             // defaultTTL
        );

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('must contain exactly', $result->getFirstError());
    }

    /**
     * Test validation with invalid hash algorithm
     */
    public function testValidateWithInvalidAlgorithm(): void
    {
        $result = $this->validator->validate(
            '2 0 5 -',                                        // invalid algorithm (2)
            'example.com',                                    // name
            '',                                               // prio
            3600,                                             // ttl
            86400                                             // defaultTTL
        );

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('hash algorithm must be 1', $result->getFirstError());
    }

    /**
     * Test validation with invalid flags
     */
    public function testValidateWithInvalidFlags(): void
    {
        $result = $this->validator->validate(
            '1 256 5 -',                                      // invalid flags (256)
            'example.com',                                    // name
            '',                                               // prio
            3600,                                             // ttl
            86400                                             // defaultTTL
        );

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('flags must be between', $result->getFirstError());
    }

    /**
     * Test validation with too many iterations
     */
    public function testValidateWithTooManyIterations(): void
    {
        $result = $this->validator->validate(
            '1 0 3000 -',                                     // too many iterations
            'example.com',                                    // name
            '',                                               // prio
            3600,                                             // ttl
            86400                                             // defaultTTL
        );

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('iterations must be between', $result->getFirstError());
    }

    /**
     * Test validation with invalid salt
     */
    public function testValidateWithInvalidSalt(): void
    {
        $result = $this->validator->validate(
            '1 0 5 GZ',                                       // invalid salt (non-hex)
            'example.com',                                    // name
            '',                                               // prio
            3600,                                             // ttl
            86400                                             // defaultTTL
        );

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('salt must be -', $result->getFirstError());
    }

    public function testValidateWithInvalidTtl(): void
    {
        $result = $this->validator->validate('1 0 5 -', 'example.com', '', -1, 86400);

        $this->assertFalse($result->isValid());
        $this->assertSame('TTL value cannot be negative. It must be 0 or higher.', $result->getFirstError());
    }

    public function testValidateWithNonNumericTtl(): void
    {
        $result = $this->validator->validate('1 0 5 -', 'example.com', '', 'abc', 86400);

        $this->assertFalse($result->isValid());
        $this->assertSame('Invalid value for TTL field. It must be numeric.', $result->getFirstError());
    }

    public function testValidateWithDefaultTtl(): void
    {
        $result = $this->validator->validate('1 0 5 -', 'example.com', '', '', 86400);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertSame('1 0 5 -', $data['content']);
        $this->assertSame(86400, $data['ttl']);
        $this->assertSame(0, $data['prio']);
    }

    #[DataProvider('invalidHostnameProvider')]
    public function testValidateWithInvalidHostname(string $name, string $expectedError): void
    {
        $result = $this->validator->validate('1 0 5 -', $name, '', 3600, 86400);

        $this->assertFalse($result->isValid());
        $this->assertSame($expectedError, $result->getFirstError());
    }

    public static function invalidHostnameProvider(): array
    {
        return [
            'empty label' => ['invalid..hostname', 'Invalid characters in hostname.'],
            'space' => ['a b.example.com', 'Invalid characters in hostname.'],
            'leading dash' => ['-bad.example.com', 'A hostname can not start or end with a dash.'],
        ];
    }

    /**
     * Test validation with RFC 9276 best practices (0 iterations, no salt)
     */
    public function testValidateWithRfc9276BestPractices(): void
    {
        $result = $this->validator->validate(
            '1 0 0 -',                                      // RFC 9276 best practices
            'example.com',                                  // zone apex
            '',                                             // prio
            3600,                                           // ttl
            86400                                           // defaultTTL
        );

        $this->assertTrue($result->isValid());
        $data = $result->getData();

        // Check field values
        $this->assertEquals(1, $data['algorithm']);
        $this->assertEquals(0, $data['flags']);
        $this->assertEquals(0, $data['iterations']);
        $this->assertEquals('-', $data['salt']);

        // Check warnings
        $this->assertTrue($result->hasWarnings());

        // Iteration and salt warnings should NOT be present for RFC 9276 compliant records
        $iterationWarningFound = false;
        $saltWarningFound = false;

        foreach ($result->getWarnings() as $warning) {
            if (strpos($warning, 'RFC 9276 recommends using 0 iterations') !== false) {
                $iterationWarningFound = true;
            }
            if (strpos($warning, 'RFC 9276 recommends NOT using a salt') !== false) {
                $saltWarningFound = true;
            }
        }

        $this->assertFalse($iterationWarningFound, 'Warning about iterations should not be present for 0 iterations');
        $this->assertFalse($saltWarningFound, 'Warning about salt should not be present for empty salt (-)');
    }

    /**
     * Test validation with subdomain (should generate apex warning)
     */
    public function testValidateWithSubdomain(): void
    {
        $result = $this->validator->validate(
            '1 0 0 -',                                      // content
            'sub.example.com',                              // subdomain (not zone apex)
            '',                                             // prio
            3600,                                           // ttl
            86400                                           // defaultTTL
        );

        $this->assertTrue($result->isValid());
        $data = $result->getData();

        // Verify that the domain name was passed correctly
        $this->assertEquals('sub.example.com', $data['name']);

        // Check for zone apex warning
        $apexWarningFound = false;
        foreach ($result->getWarnings() as $warning) {
            if (strpos($warning, 'NSEC3PARAM records MUST only be present at the zone apex') !== false) {
                $apexWarningFound = true;
                break;
            }
        }

        $this->assertTrue($apexWarningFound, 'Warning about zone apex not found for subdomain');
    }

    public function testValidateRejectsOddLengthSalt(): void
    {
        $result = $this->validator->validate('1 0 0 ABC', 'example.com', '', 3600, 86400);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('salt must be -', $result->getFirstError());
    }

    public function testValidateRejectsSaltLongerThan255Octets(): void
    {
        $this->assertTrue($this->validator->validate('1 0 0 ' . str_repeat('ab', 255), 'example.com', '', 3600, 86400)->isValid());
        $this->assertFalse($this->validator->validate('1 0 0 ' . str_repeat('ab', 256), 'example.com', '', 3600, 86400)->isValid());
    }
}
