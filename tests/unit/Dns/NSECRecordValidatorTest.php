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
use Poweradmin\Domain\Service\DnsValidation\NSECRecordValidator;

class NSECRecordValidatorTest extends TestCase
{
    private NSECRecordValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new NSECRecordValidator(new HostnameValidator(new HostnamePolicy()));
    }

    public function testValidateAcceptsWildcardOwnerName(): void
    {
        $result = $this->validator->validate('example.com. A NS SOA', '*.example.com', '', 3600, 86400);

        $this->assertTrue($result->isValid());
        $this->assertSame('*.example.com', $result->getData()['name']);
    }

    public function testValidateWithValidNSECContent(): void
    {
        $result = $this->validator->validate('example.com. A NS SOA MX TXT AAAA', 'host.example.com', '', 3600, 86400);

        $this->assertTrue($result->isValid());
        $this->assertSame(
            ['content' => 'example.com. A NS SOA MX TXT AAAA', 'name' => 'host.example.com', 'prio' => 0, 'ttl' => 3600],
            $result->getData()
        );
        $this->assertTrue($result->hasWarnings());
        $this->assertNotEmpty($result->getWarnings());
    }

    public function testValidateWithOnlyNextDomainName(): void
    {
        $result = $this->validator->validate('example.com.', 'host.example.com', '', 3600, 86400);

        $this->assertTrue($result->isValid());
        $this->assertSame(
            ['content' => 'example.com.', 'name' => 'host.example.com', 'prio' => 0, 'ttl' => 3600],
            $result->getData()
        );
    }

    public function testValidateWithEmptyContent(): void
    {
        $result = $this->validator->validate('', 'host.example.com', '', 3600, 86400);

        $this->assertFalse($result->isValid());
        $this->assertSame('NSEC record content cannot be empty.', $result->getFirstError());
    }

    public function testValidateWithInvalidNextDomainName(): void
    {
        $result = $this->validator->validate('invalid..domain. A NS SOA', 'host.example.com', '', 3600, 86400);

        $this->assertFalse($result->isValid());
        $this->assertSame('NSEC record must contain a valid next domain name.', $result->getFirstError());
    }

    public function testValidateWithInvalidRecordType(): void
    {
        $result = $this->validator->validate('example.com. A NS INVALID-TYPE SOA', 'host.example.com', '', 3600, 86400);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('invalid record type', $result->getFirstError());
        $this->assertStringContainsString('INVALID-TYPE', $result->getFirstError());
    }

    public function testValidateWithNumericTypeCodes(): void
    {
        $result = $this->validator->validate('example.com. 1 2 6 15 16 28', 'host.example.com', '', 3600, 86400);

        $this->assertTrue($result->isValid());
        $this->assertSame(
            ['content' => 'example.com. 1 2 6 15 16 28', 'name' => 'host.example.com', 'prio' => 0, 'ttl' => 3600],
            $result->getData()
        );
    }

    public function testValidateWithTypeParameters(): void
    {
        $result = $this->validator->validate('example.com. A(1) NS(2) SOA(6)', 'host.example.com', '', 3600, 86400);

        $this->assertTrue($result->isValid());
        $this->assertSame(
            ['content' => 'example.com. A(1) NS(2) SOA(6)', 'name' => 'host.example.com', 'prio' => 0, 'ttl' => 3600],
            $result->getData()
        );
    }

    public function testValidateWithInvalidTtl(): void
    {
        $result = $this->validator->validate('example.com. A NS SOA', 'host.example.com', '', -1, 86400);

        $this->assertFalse($result->isValid());
        $this->assertSame('TTL value cannot be negative. It must be 0 or higher.', $result->getFirstError());
    }

    public function testValidateWithNonNumericTtl(): void
    {
        $result = $this->validator->validate('example.com. A NS SOA', 'host.example.com', '', 'abc', 86400);

        $this->assertFalse($result->isValid());
        $this->assertSame('Invalid value for TTL field. It must be numeric.', $result->getFirstError());
    }

    public function testValidateWithTooLargeTtl(): void
    {
        $result = $this->validator->validate('example.com. A NS SOA', 'host.example.com', '', 2147483648, 86400);

        $this->assertFalse($result->isValid());
        $this->assertSame('TTL value exceeds maximum allowed (2147483647). RFC 2181 limits it to a signed 32-bit integer.', $result->getFirstError());
    }

    public function testValidateWithDefaultTtl(): void
    {
        $result = $this->validator->validate('example.com. A NS SOA', 'host.example.com', '', '', 86400);

        $this->assertTrue($result->isValid());
        $this->assertSame(
            ['content' => 'example.com. A NS SOA', 'name' => 'host.example.com', 'prio' => 0, 'ttl' => 86400],
            $result->getData()
        );
    }

    #[DataProvider('invalidHostnameProvider')]
    public function testValidateWithInvalidHostname(string $name, string $expectedError): void
    {
        $result = $this->validator->validate('example.com. A NS SOA', $name, '', 3600, 86400);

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

    public function testValidateWithRfcSpecificWarnings(): void
    {
        $result = $this->validator->validate('other.example.com. A', 'host.example.com', '', 3600, 86400);

        $this->assertTrue($result->isValid());
        $warnings = implode("\n", $result->getWarnings());
        $this->assertStringContainsString('RRSIG type should typically be present', $warnings);
        $this->assertStringContainsString('NSEC type should typically be present', $warnings);
        $this->assertStringContainsString('zone walking', $warnings);
        $this->assertStringContainsString('TTL as the SOA minimum TTL', $warnings);
    }
}
