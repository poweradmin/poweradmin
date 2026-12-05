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
use Poweradmin\Domain\Service\DnsValidation\RKEYRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;

/**
 * Tests for the RKEYRecordValidator
 */
class RKEYRecordValidatorTest extends TestCase
{
    private RKEYRecordValidator $validator;
    private HostnameValidator $hostnameValidator;

    protected function setUp(): void
    {
        $this->hostnameValidator = new HostnameValidator(new HostnamePolicy(true, true));

        $this->validator = new RKEYRecordValidator($this->hostnameValidator);
    }

    public function testValidateWithValidData()
    {
        $content = '256 3 7 AwEAAcFPJsUwFgdRmBwNP8XU5Zn/2Vaco9SICUyPxbQzD2WFLpSJ93eSVNRIm/KF6lX7nfR/nIiVY5VZ9xbo55f3F99OnKKTyMbV6FfX/qZu3RQ83An0K1JFJwbQrX7TAXd6FVWjOw==';
        $name = 'example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());


        $this->assertEmpty($result->getErrors());
        $data = $result->getData();

        $this->assertEquals($content, $data['content']);

        $this->assertEquals($name, $data['name']);
        $data = $result->getData();

        $this->assertEquals(0, $data['prio']);

        $this->assertEquals(3600, $data['ttl']);
    }

    public function testValidateWithDifferentFlagsValue()
    {
        $content = '257 3 7 AwEAAcFPJsUwFgdRmBwNP8XU5Zn/2Vaco9SICUyPxbQzD2WFLpSJ93eSVNRIm/KF6lX7nfR/nIiVY5VZ9xbo55f3F99OnKKTyMbV6FfX/qZu3RQ83An0K1JFJwbQrX7TAXd6FVWjOw==';
        $name = 'example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());


        $this->assertEmpty($result->getErrors());
        $data = $result->getData();

        $this->assertEquals($content, $data['content']);
    }

    public function testValidateWithDifferentProtocolValue()
    {
        $content = '256 2 7 AwEAAcFPJsUwFgdRmBwNP8XU5Zn/2Vaco9SICUyPxbQzD2WFLpSJ93eSVNRIm/KF6lX7nfR/nIiVY5VZ9xbo55f3F99OnKKTyMbV6FfX/qZu3RQ83An0K1JFJwbQrX7TAXd6FVWjOw==';
        $name = 'example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());


        $this->assertEmpty($result->getErrors());
        $data = $result->getData();

        $this->assertEquals($content, $data['content']);
    }

    public function testValidateWithDifferentAlgorithmValue()
    {
        $content = '256 3 5 AwEAAcFPJsUwFgdRmBwNP8XU5Zn/2Vaco9SICUyPxbQzD2WFLpSJ93eSVNRIm/KF6lX7nfR/nIiVY5VZ9xbo55f3F99OnKKTyMbV6FfX/qZu3RQ83An0K1JFJwbQrX7TAXd6FVWjOw==';
        $name = 'example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());


        $this->assertEmpty($result->getErrors());
        $data = $result->getData();

        $this->assertEquals($content, $data['content']);
    }

    public function testValidateWithEmptyContent()
    {
        $content = '';
        $name = 'example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithInvalidFlags()
    {
        $content = 'invalid 3 7 AwEAAcFPJsUwFgdRmBwNP8XU5Zn/2Vaco9SICUyPxbQzD2WFLpSJ93eSVNRIm/KF6lX7nfR/nIiVY5VZ9xbo55f3F99OnKKTyMbV6FfX/qZu3RQ83An0K1JFJwbQrX7TAXd6FVWjOw==';
        $name = 'example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithInvalidProtocol()
    {
        $content = '256 invalid 7 AwEAAcFPJsUwFgdRmBwNP8XU5Zn/2Vaco9SICUyPxbQzD2WFLpSJ93eSVNRIm/KF6lX7nfR/nIiVY5VZ9xbo55f3F99OnKKTyMbV6FfX/qZu3RQ83An0K1JFJwbQrX7TAXd6FVWjOw==';
        $name = 'example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithInvalidAlgorithm()
    {
        $content = '256 3 invalid AwEAAcFPJsUwFgdRmBwNP8XU5Zn/2Vaco9SICUyPxbQzD2WFLpSJ93eSVNRIm/KF6lX7nfR/nIiVY5VZ9xbo55f3F99OnKKTyMbV6FfX/qZu3RQ83An0K1JFJwbQrX7TAXd6FVWjOw==';
        $name = 'example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithMissingPublicKeyData()
    {
        $content = '256 3 7';  // Missing public key data
        $name = 'example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithInvalidTTL()
    {
        $content = '256 3 7 AwEAAcFPJsUwFgdRmBwNP8XU5Zn/2Vaco9SICUyPxbQzD2WFLpSJ93eSVNRIm/KF6lX7nfR/nIiVY5VZ9xbo55f3F99OnKKTyMbV6FfX/qZu3RQ83An0K1JFJwbQrX7TAXd6FVWjOw==';
        $name = 'example.com';
        $prio = 0;
        $ttl = -1;  // Invalid TTL
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithDefaultTTL()
    {
        $content = '256 3 7 AwEAAcFPJsUwFgdRmBwNP8XU5Zn/2Vaco9SICUyPxbQzD2WFLpSJ93eSVNRIm/KF6lX7nfR/nIiVY5VZ9xbo55f3F99OnKKTyMbV6FfX/qZu3RQ83An0K1JFJwbQrX7TAXd6FVWjOw==';
        $name = 'example.com';
        $prio = 0;
        $ttl = '';  // Empty TTL should use default
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());


        $this->assertEmpty($result->getErrors());
        $data = $result->getData();

        $this->assertEquals(86400, $data['ttl']);
    }

    public function testValidateWithWarnings()
    {
        $content = '256 3 7 AwEAAcFPJsUwFgdRmBwNP8XU5Zn/2Vaco9SICUyPxbQzD2WFLpSJ93eSVNRIm/KF6lX7nfR/nIiVY5VZ9xbo55f3F99OnKKTyMbV6FfX/qZu3RQ83An0K1JFJwbQrX7TAXd6FVWjOw==';
        $name = 'example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();

        // Check that warnings are present
        $this->assertTrue($result->hasWarnings());
        $this->assertIsArray($result->getWarnings());
        $this->assertNotEmpty($result->getWarnings());

        // Verify specific warnings for algorithm 7 (RSASHA1-NSEC3-SHA1)
        $this->assertTrue($result->hasWarnings());
        $warnings = $result->getWarnings();
        $warningText = implode(' ', $warnings);
        $this->assertStringContainsString('Algorithm 7', $warningText);
        $this->assertStringContainsString('SHA-1', $warningText);

        // Verify bit 7 flag warning (Zone Key)
        $this->assertStringContainsString('Bit 7', $warningText);
        $this->assertStringContainsString('Zone Key', $warningText);

        // Verify general RKEY warning
        $this->assertStringContainsString('never formally standardized', $warningText);
    }

    public function testValidateWithInvalidHostname()
    {
        $content = '256 3 7 AwEAAcFPJsUwFgdRmBwNP8XU5Zn/2Vaco9SICUyPxbQzD2WFLpSJ93eSVNRIm/KF6lX7nfR/nIiVY5VZ9xbo55f3F99OnKKTyMbV6FfX/qZu3RQ83An0K1JFJwbQrX7TAXd6FVWjOw==';
        $name = 'invalid hostname with spaces';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    /**
     * @return array<string, array{int, bool, bool}>
     */
    public static function algorithmRangeProvider(): array
    {
        return [
            'reserved 0 stays accepted' => [0, true, false],
            'reserved 255' => [255, false, false],
            'listed 13' => [13, true, false],
            'not listed 17' => [17, true, true],
            'private OID 254' => [254, true, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('algorithmRangeProvider')]
    public function testAcceptsAlgorithmNumbersTheRegistryMayStillAssign(int $algorithm, bool $valid, bool $unknown): void
    {
        $result = $this->validator->validate('256 3 ' . $algorithm . ' AwEAAcFPJsUwFgdRmBwNP8XU5Zn/2Vaco9SICUyPxbQzD2WFLpSJ93eSVNRIm/KF6lX7nfR/nIiVY5VZ9xbo55f3F99OnKKTyMbV6FfX/qZu3RQ83An0K1JFJwbQrX7TAXd6FVWjOw==', 'host.example.com', 0, 3600, 86400);

        $this->assertSame($valid, $result->isValid(), implode(' ', $result->getErrors()));
        if ($valid) {
            $unknownWarning = 'Unknown algorithm value. Only algorithms defined in RFCs should be used.';
            $this->assertSame($unknown, in_array($unknownWarning, $result->getWarnings(), true));
        }
    }
}
