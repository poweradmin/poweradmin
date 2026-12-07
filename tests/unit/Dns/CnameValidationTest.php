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

use Poweradmin\Domain\Service\DnsValidation\CNAMERecordValidator;
use Poweradmin\Domain\Service\DnsValidation\DnsCommonValidator;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use TestHelpers\BaseDnsTest;

/**
 * Tests for CNAME record validation
 *
 * Lookups run against a SqlDnsBackendProvider over in-memory sqlite seeded per test.
 */
class CnameValidationTest extends BaseDnsTest
{
    public function testValidateRefusesANameThatAnNsRecordPointsAt()
    {
        $hostnameValidator = new HostnameValidator(new HostnamePolicy());
        $validator = new CNAMERecordValidator($hostnameValidator, $this->sqliteBackendProvider([
            [10, 1, 'example.com', 'NS', 'invalid.cname.target'],
        ]));

        $result = $validator->validate('target.example.com', 'valid.cname.example.com', 0, 3600, 86400);
        $this->assertTrue($result->isValid());

        $result = $validator->validate('target.example.com', 'invalid.cname.target', 0, 3600, 86400);
        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('Did you assign an MX or NS record', $result->getFirstError());
    }

    public function testValidateCnameExistence()
    {
        $hostnameValidator = new HostnameValidator(new HostnamePolicy());

        // Only the existing.cname name already carries a CNAME
        $validator = new CNAMERecordValidator($hostnameValidator, $this->sqliteBackendProvider([
            [10, 1, 'existing.cname.example.com', 'CNAME', 'target.example.com'],
        ]));

        $this->assertTrue($validator->validateCnameExistence('new.example.com', 0)->isValid());
        $this->assertTrue($validator->validateCnameExistence('new.example.com', 123)->isValid());

        $result = $validator->validateCnameExistence('existing.cname.example.com', 0);
        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('already exists a CNAME', $result->getFirstError());
    }

    public function testValidateAcceptsANewNameNoOtherRecordUses()
    {
        $hostnameValidator = new HostnameValidator(new HostnamePolicy());
        $validator = new CNAMERecordValidator($hostnameValidator, $this->sqliteBackendProvider([
            [10, 1, 'other.example.com', 'A', '192.0.2.1'],
        ]));

        $this->assertTrue($validator->validate('target.example.com', 'new.example.com', 0, 3600, 86400, 0)->isValid());
        $this->assertTrue($validator->validate('target.example.com', 'new.example.com', 0, 3600, 86400, 123)->isValid());
    }

    public function testValidateNonAliasTarget()
    {
        // Test valid case - target is not a CNAME
        $validator1 = new DnsCommonValidator($this->sqliteBackendProvider([
            [10, 1, 'valid.example.com', 'A', '192.0.2.1'],
        ]));
        $result1 = $validator1->validateNonAliasTarget('valid.example.com');
        $this->assertTrue($result1->isValid());
        $this->assertTrue($result1->getData());

        // Test invalid case - target is a CNAME
        $validator2 = new DnsCommonValidator($this->sqliteBackendProvider([
            [11, 1, 'alias.example.com', 'CNAME', 'valid.example.com'],
        ]));
        $result2 = $validator2->validateNonAliasTarget('alias.example.com');
        $this->assertFalse($result2->isValid());
        $this->assertNotEmpty($result2->getErrors());
    }

    public function testValidateRefusesACnameAtTheZoneApex()
    {
        $hostnameValidator = new HostnameValidator(new HostnamePolicy());
        $validator = new CNAMERecordValidator($hostnameValidator, $this->sqliteBackendProvider());

        $this->assertTrue($validator->validate('target.example.com', 'subdomain.example.com', 0, 3600, 86400, 0, 'example.com')->isValid());
        $this->assertTrue($validator->validate('target.example.com', 'www.example.com', 0, 3600, 86400, 0, 'example.com')->isValid());

        $result = $validator->validate('target.example.com', 'example.com', 0, 3600, 86400, 0, 'example.com');
        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('Empty CNAME records', $result->getFirstError());
    }
}
