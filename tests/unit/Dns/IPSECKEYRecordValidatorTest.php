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
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Service\DnsValidation\IPSECKEYRecordValidator;

/**
 * Tests for the IPSECKEYRecordValidator using ValidationResult
 */
class IPSECKEYRecordValidatorTest extends TestCase
{
    private IPSECKEYRecordValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new IPSECKEYRecordValidator(new HostnameValidator(new HostnamePolicy(true, true)));
    }

    public function testValidateWithValidDataNoGateway()
    {
        $content = '10 0 2 . AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ==';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
        $this->assertEquals($name, $data['name']);
        $this->assertEquals(0, $data['prio']);
        $this->assertEquals(3600, $data['ttl']);

        // Check for security warnings per RFC 4025
        $this->assertTrue($result->hasWarnings());
        $this->assertIsArray($result->getWarnings());
        $this->assertNotEmpty($result->getWarnings());

        // Check for the DNSSEC security warning
        $this->assertTrue($result->hasWarnings());
        $warnings = $result->getWarnings();
        $warningText = implode(' ', $warnings);
        $this->assertStringContainsString('DNSSEC', $warningText);
        $this->assertStringContainsString('RFC 4025', $warningText);
    }

    public function testValidateWithValidDataIPv4Gateway()
    {
        $content = '10 1 2 192.0.2.1 AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ==';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
    }

    public function testValidateWithValidDataIPv6Gateway()
    {
        $content = '10 2 2 2001:db8::1 AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ==';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
    }

    public function testValidateWithValidDataDomainNameGateway()
    {
        $content = '10 3 2 gateway.example.com AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ==';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
        $this->assertEquals($name, $data['name']);
        $this->assertEquals(0, $data['prio']);
        $this->assertEquals(3600, $data['ttl']);

        // Check for domain name gateway specific warnings
        $this->assertTrue($result->hasWarnings());
        $this->assertTrue($result->hasWarnings());
        $warnings = $result->getWarnings();
        $warningText = implode(' ', $warnings);
        $this->assertStringContainsString('domain name gateways', $warningText);
        $this->assertStringContainsString('DNSSEC', $warningText);
    }

    public function testValidateWithInvalidDomainNameGateway()
    {
        $content = '10 3 2 invalid-gateway!.com AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ==';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('gateway must be a valid domain name', $result->getFirstError());
    }

    public function testValidateWithInvalidGatewayHostnameLabel()
    {
        $content = '10 3 2 bad..gateway.example.com AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ==';

        $result = $this->validator->validate($content, 'host.example.com', 0, 3600, 86400);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('gateway must be a valid domain name', $result->getFirstError());
    }

    public function testValidateWithInvalidPrecedence()
    {
        $content = '256 1 2 192.0.2.1 AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ=='; // Precedence > 255
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('precedence must be', $result->getFirstError());
    }

    public function testValidateWithInvalidGatewayType()
    {
        $content = '10 4 2 192.0.2.1 AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ=='; // Gateway type 4 is invalid
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('gateway type must be', $result->getFirstError());
    }

    public function testValidateWithInvalidAlgorithm()
    {
        $content = '10 1 256 192.0.2.1 AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ=='; // Algorithm is 8 bits
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('between 0 and 255', $result->getFirstError());
    }

    public function testValidateWithMismatchedGatewayForType()
    {
        $content = '10 1 2 2001:db8::1 AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ=='; // IPv6 address for type 1 (IPv4)
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('gateway must be a valid IPv4', $result->getFirstError());
    }

    public function testValidateWithInvalidFormat()
    {
        $content = '10 1 2'; // Missing gateway and public key
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('must contain', $result->getFirstError());
    }

    public function testValidateWithInvalidHostname()
    {
        $content = '10 1 2 192.0.2.1 AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ==';
        $name = '-invalid-hostname.example.com'; // Invalid hostname
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertSame('A hostname can not start or end with a dash.', $result->getFirstError());
    }

    public function testValidateWithInvalidTTL()
    {
        $content = '10 1 2 192.0.2.1 AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ==';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = -1; // Invalid TTL
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertSame('TTL value cannot be negative. It must be 0 or higher.', $result->getFirstError());
    }

    public function testValidateWithNonNumericTTL()
    {
        $result = $this->validator->validate('10 1 2 192.0.2.1 AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ==', 'host.example.com', 0, 'abc', 86400);

        $this->assertFalse($result->isValid());
        $this->assertSame('Invalid value for TTL field. It must be numeric.', $result->getFirstError());
    }

    public function testValidateWithDefaultTTL()
    {
        $content = '10 1 2 192.0.2.1 AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ==';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = ''; // Empty TTL should use default
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertSame(86400, $data['ttl']);
    }

    public function testValidateWithNoKeyForAlgorithm0()
    {
        // In IPSECKEY records, the validator requires 5 fields minimum according to validateIPSECKEYContent
        // So we must include a key field even with algorithm 0
        $content = '10 1 0 192.0.2.1 EMPTY_KEY';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
        $this->assertEquals($name, $data['name']);
        $this->assertEquals(0, $data['prio']);
        $this->assertEquals(3600, $data['ttl']);

        // Check for algorithm-specific warning about no key
        $this->assertTrue($result->hasWarnings());
        $this->assertTrue($result->hasWarnings());
        $warnings = $result->getWarnings();
        $warningText = implode(' ', $warnings);
        $this->assertStringContainsString('algorithm is 0', $warningText);
    }

    public function testValidateWithRSAAlgorithmSpecificWarning()
    {
        // RFC 4025 Section 2.4: algorithm 2 is RSA, 1 is DSA
        $content = '10 1 2 192.0.2.1 AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ==';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();

        // Check for RSA-specific warning per RFC 3110
        $this->assertTrue($result->hasWarnings());
        $this->assertTrue($result->hasWarnings());
        $warnings = $result->getWarnings();
        $warningText = implode(' ', $warnings);
        $this->assertStringContainsString('RSA keys', $warningText);
        $this->assertStringContainsString('RFC 3110', $warningText);
    }

    public function testValidateWithInvalidBase64PublicKey()
    {
        // Test with invalid Base64 encoding in public key
        $content = '10 1 1 192.0.2.1 INVALID_BASE64!@#'; // Invalid Base64 encoding
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('Base64', $result->getFirstError());
    }

    public function testValidateWithInvalidNoGatewayValue()
    {
        $content = '10 0 2 invalid AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ=='; // For type 0, gateway must be "."
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('gateway must be "."', $result->getFirstError());
    }

    public function testValidateWithInvalidPriority()
    {
        $content = '10 1 2 192.0.2.1 AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ==';
        $name = 'host.example.com';
        $prio = 10;  // Non-zero priority
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('Priority field', $result->getFirstError());
    }

    /**
     * @return array<string, array{int, bool, bool}>
     */
    public static function algorithmRangeProvider(): array
    {
        return [
            'Ed25519 4' => [4, true, false],
            'not yet assigned 5' => [5, true, true],
            'top of range 255' => [255, true, true],
            'above 255' => [256, false, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('algorithmRangeProvider')]
    public function testAcceptsAlgorithmNumbersNotYetAssigned(int $algorithm, bool $valid, bool $unknown): void
    {
        $result = $this->validator->validate('10 1 ' . $algorithm . ' 192.0.2.1 AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ==', 'host.example.com', 0, 3600, 86400);

        $this->assertSame($valid, $result->isValid(), implode(' ', $result->getErrors()));
        if ($valid) {
            $this->assertSame($unknown, in_array('Unknown algorithm value. Only algorithms defined in RFCs should be used.', $result->getWarnings(), true));
        }
    }

    public function testAlgorithmOneIsDsa(): void
    {
        $result = $this->validator->validate('10 1 1 192.0.2.1 AQNRU3mG7TVTO2BkR47usntb102uFJtugbo6BSGvgqt4AQ==', 'host.example.com', 0, 3600, 86400);

        $this->assertTrue($result->isValid());
        $this->assertContains('DSA keys should follow the format defined in RFC 2536.', $result->getWarnings());
        $this->assertNotContains('RSA keys should follow the format defined in RFC 3110.', $result->getWarnings());
    }
}
