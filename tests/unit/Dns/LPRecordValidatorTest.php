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
use Poweradmin\Domain\Service\DnsValidation\LPRecordValidator;

/**
 * Tests for the LPRecordValidator
 */
class LPRecordValidatorTest extends TestCase
{
    private LPRecordValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new LPRecordValidator(new HostnameValidator(new HostnamePolicy(true, true)));
    }

    public function testValidateTakesPreferenceFromContentWhenPrioIsEmpty()
    {
        $result = $this->validator->validate('10 example.com.', 'host.example.com', '', 3600, 86400);

        $this->assertTrue($result->isValid());
        $this->assertSame(10, $result->getData()['prio']);
    }

    public function testValidateWithValidData()
    {
        $content = '10 example.com.';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
        $this->assertEquals($name, $data['name']);
        $this->assertSame(3600, $data['ttl']);
        $this->assertSame(0, $data['prio']);

        // Check that warnings are present
        $this->assertTrue($result->hasWarnings());
        $this->assertIsArray($result->getWarnings());
        $this->assertGreaterThan(0, count($result->getWarnings()));

        // Check for expected warning about experimental status
        $foundExperimentalWarning = false;
        foreach ($result->getWarnings() as $warning) {
            if (strpos($warning, 'experimental protocol') !== false) {
                $foundExperimentalWarning = true;
                break;
            }
        }
        $this->assertTrue($foundExperimentalWarning, 'Warning about experimental status not found');
    }

    public function testValidateWithProvidedPriority()
    {
        $content = '10 example.com.';
        $name = 'host.example.com';
        $prio = 20; // Different from the content value
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
        $this->assertEquals($name, $data['name']);
        $this->assertSame(3600, $data['ttl']);
        $this->assertSame(20, $data['prio']);
    }

    public function testValidateWithAnotherValidDomain()
    {
        $content = '15 another-example.org.';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
        $this->assertEquals($name, $data['name']);
        $this->assertSame(3600, $data['ttl']);
        $this->assertSame(0, $data['prio']);
    }

    public function testValidateWithInvalidPreference()
    {
        $content = '65536 example.com.'; // Preference > 65535
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('preference must be a number between 0 and 65535', $result->getFirstError());
    }

    public function testValidateWithInvalidFQDN()
    {
        $content = '10 -invalid-.example.com.'; // Invalid domain name
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertSame('LP FQDN must be a valid fully qualified domain name.', $result->getFirstError());
    }

    public function testValidateWithIPAddressAsFQDN()
    {
        $content = '10 192.0.2.1'; // IP address not valid for LP
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertSame('LP FQDN must be a valid fully qualified domain name.', $result->getFirstError());
    }

    public function testValidateWithInvalidFormat()
    {
        $content = '10'; // Missing FQDN
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('must contain preference and FQDN separated by space', $result->getFirstError());
    }

    public function testValidateWithTooManyParts()
    {
        $content = '10 example.com. extrapart'; // Too many parts
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('must contain preference and FQDN separated by space', $result->getFirstError());
    }

    public function testValidateWithInvalidHostname()
    {
        $content = '10 example.com.';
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
        $content = '10 example.com.';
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
        $result = $this->validator->validate('10 example.com.', 'host.example.com', 0, 'abc', 86400);

        $this->assertFalse($result->isValid());
        $this->assertSame('Invalid value for TTL field. It must be numeric.', $result->getFirstError());
    }

    public function testValidateWithDefaultTTL()
    {
        $content = '10 example.com.';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = ''; // Empty TTL should use default
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
        $this->assertEquals($name, $data['name']);
        $this->assertSame(86400, $data['ttl']);
        $this->assertSame(0, $data['prio']);
    }

    public function testWarningsWithLowTTL()
    {
        $content = '10 example.com.';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 300; // Very low TTL (5 minutes)
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();

        // Check for TTL warning
        $foundTtlWarning = false;
        foreach ($result->getWarnings() as $warning) {
            if (strpos($warning, 'longer TTL values') !== false) {
                $foundTtlWarning = true;
                break;
            }
        }
        $this->assertTrue($foundTtlWarning, 'Warning about low TTL values not found');
    }

    public function testValidateWithNegativePreference()
    {
        $content = '-1 example.com.'; // Negative preference not allowed
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('preference must be a number between 0 and 65535', $result->getFirstError());
    }

    public function testWarningWithMatchingOwnerNameAndTarget()
    {
        $content = '10 example.com.';
        $name = 'example.com'; // Same as the target FQDN (without trailing dot)
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        // This should be valid but include a specific warning
        $this->assertTrue($result->isValid());

        $data = $result->getData();

        // Check for warning about matching owner name and target
        $foundMatchingWarning = false;
        foreach ($result->getWarnings() as $warning) {
            if (strpos($warning, 'SHOULD NOT have the same value as the owner name') !== false) {
                $foundMatchingWarning = true;
                break;
            }
        }
        $this->assertTrue($foundMatchingWarning, 'Warning about matching owner name and target not found');
    }

    public function testValidateWithNonDotTerminatedFQDN()
    {
        $content = '10 example.com'; // FQDN should end with dot
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        // This should be valid but include a warning
        $this->assertTrue($result->isValid());

        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
        $this->assertEquals($name, $data['name']);
        $this->assertSame(3600, $data['ttl']);

        // Check for trailing dot warning
        $foundTrailingDotWarning = false;
        foreach ($result->getWarnings() as $warning) {
            if (strpos($warning, 'trailing dot') !== false) {
                $foundTrailingDotWarning = true;
                break;
            }
        }
        $this->assertTrue($foundTrailingDotWarning, 'Warning about missing trailing dot not found');
    }

    public function testValidateWithInvalidHostnameCharacters()
    {
        $result = $this->validator->validate('10 example.com.', 'bad host.example.com', 0, 3600, 86400);

        $this->assertFalse($result->isValid());
        $this->assertSame('Invalid characters in hostname.', $result->getFirstError());
    }
}
