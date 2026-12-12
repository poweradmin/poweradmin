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
use Poweradmin\Domain\Port\RecordReadBackendInterface;
use Poweradmin\Domain\Service\DnsValidation\ALIASRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;

/**
 * Tests for the ALIASRecordValidator
 *
 * ALIAS is a PowerDNS-specific record type (65401) that provides CNAME-like functionality
 * at zone apex. These tests validate the implementation according to PowerDNS specifications.
 *
 * @see https://doc.powerdns.com/authoritative/guides/alias.html
 */
class ALIASRecordValidatorTest extends TestCase
{
    private ALIASRecordValidator $validator;
    private HostnameValidator $hostnameValidator;

    protected function setUp(): void
    {
        $this->hostnameValidator = new HostnameValidator(new HostnamePolicy(true, true));

        $this->validator = new ALIASRecordValidator($this->hostnameValidator);
    }

    public function testValidateWithValidData()
    {
        $content = 'target.example.com';
        $name = 'alias.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid(), "ALIAS record validation should succeed for valid data");
        $data = $result->getData();

        $this->assertIsArray($data, "ValidationResult data should be an array");
        $this->assertEquals($content, $data['content']);
        $this->assertEquals($name, $data['name']);
        $this->assertEquals(0, $data['prio']);

        // For TTL, check its value in the nested array
        $this->assertArrayHasKey('ttl', $data);
        $this->assertEquals(3600, $data['ttl'], "TTL should be properly validated");
    }

    public function testValidateWithInvalidSourceHostname()
    {
        $content = 'target.example.com';
        $name = '-invalid-hostname.example.com'; // Invalid hostname
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid(), "ALIAS record validation should fail for invalid source hostname");
        $this->assertNotEmpty($result->getErrors(), "Should have error messages for invalid hostname");
    }

    public function testValidateWithInvalidTargetHostname()
    {
        $content = '-invalid-target.example.com'; // Invalid target hostname
        $name = 'alias.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid(), "ALIAS record validation should fail for invalid target hostname");
        $this->assertNotEmpty($result->getErrors(), "Should have error messages for invalid target hostname");
    }

    public function testValidateWithInvalidTTL()
    {
        $content = 'target.example.com';
        $name = 'alias.example.com';
        $prio = 0;
        $ttl = -1; // Invalid TTL
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid(), "ALIAS record validation should fail for invalid TTL");
        $this->assertNotEmpty($result->getErrors(), "Should have error messages for invalid TTL");
    }

    public function testValidateWithInvalidPriority()
    {
        $content = 'target.example.com';
        $name = 'alias.example.com';
        $prio = 10; // Invalid priority for ALIAS record
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid(), "ALIAS record validation should fail for invalid priority");
        $this->assertNotEmpty($result->getErrors(), "Should have error messages for invalid priority");
    }

    public function testValidateWithEmptyPriority()
    {
        $content = 'target.example.com';
        $name = 'alias.example.com';
        $prio = ''; // Empty priority should default to 0
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid(), "ALIAS record validation should succeed with empty priority");
        $data = $result->getData();
        $this->assertEquals(0, $data['prio'], "Empty priority should default to 0");
    }

    public function testValidateWithDefaultTTL()
    {
        $content = 'target.example.com';
        $name = 'alias.example.com';
        $prio = 0;
        $ttl = ''; // Empty TTL should use default
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid(), "ALIAS record validation should succeed with empty TTL");
        $data = $result->getData();
        $this->assertIsArray($data);
        $this->assertEquals(86400, $data['ttl'], "Empty TTL should use default value");
    }

    /**
     * Test validation with non-FQDN target (should fail)
     */
    public function testValidateWithNonFqdnTarget()
    {
        $content = 'simple-hostname'; // Not an FQDN
        $name = 'alias.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid(), "ALIAS record validation should fail for non-FQDN target");
        $this->assertStringContainsString('hostnames', $result->getFirstError());
    }

    /**
     * Test validation with self-referential ALIAS (should fail)
     */
    public function testValidateWithSelfReferentialAlias()
    {
        $content = 'example.com'; // Same as name
        $name = 'example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid(), "ALIAS record validation should fail for self-referential aliases");
        $this->assertStringContainsString('itself', $result->getFirstError());
    }

    /**
     * Test that there are no warnings for ALIAS records
     */
    public function testValidateHasNoConfigurationWarning()
    {
        $content = 'target.example.com';
        $name = 'alias.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        // Check that there are no configuration warnings
        $this->assertFalse($result->hasWarnings());
    }

    /**
     * Test validation with apex domain ALIAS (primary use case)
     */
    public function testValidateWithApexDomainAlias()
    {
        $content = 'cdn.example.net';
        $name = 'example.com'; // Apex domain
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid(), "ALIAS record validation should succeed for apex domain");
        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
        $this->assertEquals($name, $data['name']);
    }

    /**
     * @param list<array<string, mixed>> $existing
     */
    private function validatorWithRecords(array $existing): ALIASRecordValidator
    {
        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->method('getRecordsByName')->willReturn($existing);

        return new ALIASRecordValidator($this->hostnameValidator, $backend);
    }

    private function validateAt(ALIASRecordValidator $validator, int|string $rid, array $vacated = [], ?int $zid = 5): \Poweradmin\Domain\Service\Validation\ValidationResult
    {
        return $validator->validate('target.example.com', 'www.example.com', 0, 3600, 86400, $rid, 'example.com', $vacated, $zid);
    }

    public function testNoWarningWhenNothingElseAtName(): void
    {
        $result = $this->validateAt($this->validatorWithRecords([]), 0);

        $this->assertTrue($result->isValid());
        $this->assertSame([], $result->getWarnings());
    }

    public function testWarnsAboutSecondAlias(): void
    {
        $validator = $this->validatorWithRecords([['id' => 7, 'type' => 'ALIAS', 'disabled' => 0]]);

        $warnings = $this->validateAt($validator, 0)->getWarnings();

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('Another ALIAS record', $warnings[0]);
    }

    public function testWarnsAboutDirectAddressRecords(): void
    {
        $validator = $this->validatorWithRecords([['id' => 8, 'type' => 'AAAA', 'disabled' => 0]]);

        $result = $this->validateAt($validator, 0);

        $this->assertTrue($result->isValid());
        $this->assertCount(1, $result->getWarnings());
        $this->assertStringContainsString('A or AAAA record', $result->getWarnings()[0]);
    }

    public function testBothWarningsTogether(): void
    {
        $validator = $this->validatorWithRecords([
            ['id' => 7, 'type' => 'ALIAS', 'disabled' => 0],
            ['id' => 8, 'type' => 'A', 'disabled' => 0],
        ]);

        $this->assertCount(2, $this->validateAt($validator, 0)->getWarnings());
    }

    public function testEditingTheOnlyAliasDoesNotWarnAboutItself(): void
    {
        $validator = $this->validatorWithRecords([['id' => 7, 'type' => 'ALIAS', 'disabled' => 0]]);

        $this->assertSame([], $this->validateAt($validator, 7)->getWarnings());
        $this->assertSame([], $this->validateAt($validator, '7')->getWarnings());
    }

    public function testVacatedAndDisabledRecordsAreIgnored(): void
    {
        $validator = $this->validatorWithRecords([
            ['id' => 7, 'type' => 'ALIAS', 'disabled' => 0],
            ['id' => 8, 'type' => 'A', 'disabled' => 1],
        ]);

        $this->assertSame([], $this->validateAt($validator, 0, ['7'])->getWarnings());
    }

    public function testNoLookupWithoutZone(): void
    {
        $backend = $this->createMock(RecordReadBackendInterface::class);
        $backend->expects($this->never())->method('getRecordsByName');
        $validator = new ALIASRecordValidator($this->hostnameValidator, $backend);

        $this->assertSame([], $validator->validate('target.example.com', 'www.example.com', 0, 3600, 86400)->getWarnings());
    }

    public function testWarningsAreNotErrors(): void
    {
        $validator = $this->validatorWithRecords([['id' => 7, 'type' => 'ALIAS', 'disabled' => 0]]);

        $result = $this->validateAt($validator, 0);

        $this->assertTrue($result->isValid());
        $this->assertSame([], $result->getErrors());
    }
}
