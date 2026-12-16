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

use Poweradmin\Domain\Service\DnsValidation\SOARecordValidator;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use TestHelpers\FakeConfiguration;
use PDO;
use PHPUnit\Framework\TestCase;

class SOARecordValidatorTest extends TestCase
{
    private SOARecordValidator $validator;
    private $dbMock;
    private $configMock;

    protected function setUp(): void
    {
        $this->dbMock = $this->createMock(PDO::class);
        $this->configMock = new FakeConfiguration();

        // Configure the database mock for Validator class queries
        $stmtMock = $this->createMock(\PDOStatement::class);
        $stmtMock->method('fetch')->willReturn(false); // For simplicity, assume validation passes
        $this->dbMock->method('query')->willReturn($stmtMock);

        // Configure the quote method to handle SQL queries
        $this->dbMock->method('quote')
            ->willReturnCallback(function ($value, $type = null) {
                if ($type === 'text' || $type === 'integer') {
                    return "'$value'";
                }
                return "'$value'";
            });

        $this->validator = new SOARecordValidator(new HostnameValidator(new HostnamePolicy()), $this->configMock);
    }

    public function testValidateWithValidData()
    {
        $content = "ns1.example.com hostmaster.example.com 2023122801 7200 1800 1209600 86400";
        $name = "example.com";
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;
        $dns_hostmaster = "hostmaster@example.com";
        $zone = "example.com";

        $result = $this->validator->validateSoa($content, $name, $prio, $ttl, $defaultTTL, $dns_hostmaster, $zone);

        $this->assertTrue($result->isValid());


        $this->assertEmpty($result->getErrors());
        $data = $result->getData();
        $this->assertArrayHasKey('content', $data);
        $this->assertArrayHasKey('name', $data);
        $this->assertArrayHasKey('prio', $data);
        $this->assertArrayHasKey('ttl', $data);

        $this->assertEquals(0, $data['prio']);

        $this->assertEquals(3600, $data['ttl']);
    }

    public function testValidateDropsTheTrailingDotFromBothNames(): void
    {
        $result = $this->validator->validateSoa(
            'ns1.example.com. hostmaster.example.com. 2023122801 7200 1800 1209600 86400',
            'example.com',
            0,
            3600,
            86400,
            'hostmaster@example.com',
            'example.com'
        );

        $this->assertTrue($result->isValid());
        $this->assertSame('ns1.example.com hostmaster.example.com 2023122801 7200 1800 1209600 86400', $result->getData()['content']);
    }

    public function testValidateWithInvalidZoneName()
    {
        $content = "ns1.example.com hostmaster.example.com 2023122801 7200 1800 1209600 86400";
        $name = "www.example.com";
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;
        $dns_hostmaster = "hostmaster@example.com";
        $zone = "example.com";

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL, $dns_hostmaster, $zone);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateApexErrorMessageNamesTheZoneAndAtShorthand()
    {
        $content = "ns1.example.com hostmaster.example.com 2023122801 7200 1800 1209600 86400";
        $zone = "example.com";

        $result = $this->validator->validate($content, "www.example.com", 0, 3600, 86400, "hostmaster@example.com", $zone);

        $this->assertFalse($result->isValid());
        $errors = $result->getErrors();
        $this->assertNotEmpty($errors);
        $message = $errors[0];
        $this->assertStringContainsString($zone, $message);
        $this->assertStringContainsString('@', $message);
    }

    public function testValidateWithInvalidContent()
    {
        $content = "ns1.example.com hostmaster.example.com"; // Missing required fields
        $name = "example.com";
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;
        $dns_hostmaster = "hostmaster@example.com";
        $zone = "example.com";

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL, $dns_hostmaster, $zone);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithInvalidHostmaster()
    {
        $content = "ns1.example.com invalid-email 2023122801 7200 1800 1209600 86400";
        $name = "example.com";
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;
        $dns_hostmaster = "hostmaster@example.com";
        $zone = "example.com";

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL, $dns_hostmaster, $zone);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithNonNumericSerial()
    {
        $content = "ns1.example.com hostmaster.example.com abc 7200 1800 1209600 86400";
        $name = "example.com";
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;
        $dns_hostmaster = "hostmaster@example.com";
        $zone = "example.com";

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL, $dns_hostmaster, $zone);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithInvalidTTL()
    {
        $content = "ns1.example.com hostmaster.example.com 2023122801 7200 1800 1209600 86400";
        $name = "example.com";
        $prio = 0;
        $ttl = -1;
        $defaultTTL = 86400;
        $dns_hostmaster = "hostmaster@example.com";
        $zone = "example.com";

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL, $dns_hostmaster, $zone);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithArpaDomain()
    {
        $content = "example.arpa hostmaster.example.com 2023122505 7200 1209600 3600 86400";
        $name = "example.arpa";
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;
        $dns_hostmaster = "hostmaster@example.com";
        $zone = "example.arpa";

        $result = $this->validator->validateSoa($content, $name, $prio, $ttl, $defaultTTL, $dns_hostmaster, $zone);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testACallDoesNotInheritTheZoneOfThePreviousCall()
    {
        // The registry keeps one validator per type, so a zone left behind by an
        // earlier call must never stand in for the missing parameters of the next.
        $content = "ns1.example.com hostmaster.example.com 2023122801 7200 1800 1209600 86400";
        $first = $this->validator->validate($content, "example.com", 0, 3600, 86400, "hostmaster@example.com", "example.com");
        $this->assertTrue($first->isValid());

        $second = $this->validator->validate($content, "example.com", 0, 3600, 86400);

        $this->assertFalse($second->isValid());
    }

    public function testTheSameInstanceValidatesAnotherZoneAgainstItsOwnApex()
    {
        $content = "ns1.example.com hostmaster.example.com 2023122801 7200 1800 1209600 86400";
        $this->assertTrue($this->validator->validate($content, "example.com", 0, 3600, 86400, "hostmaster@example.com", "example.com")->isValid());

        $this->assertTrue($this->validator->validate($content, "example.org", 0, 3600, 86400, "hostmaster@example.org", "example.org")->isValid());
        $this->assertFalse($this->validator->validate($content, "example.com", 0, 3600, 86400, "hostmaster@example.org", "example.org")->isValid());
    }

    public function testValidateWithoutSOAParams()
    {
        $content = "ns1.example.com hostmaster.example.com 2023122801 7200 1800 1209600 86400";
        $name = "example.com";
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testSerialPlaceholderReachingValidatorReturnsHelpfulError()
    {
        // The web UI substitutes [SERIAL] before validation; if it ever reaches
        // the validator (e.g. API submission), we must not pass it as numeric.
        $content = "ns1.example.com hostmaster.example.com [SERIAL] 7200 1800 1209600 86400";

        $result = $this->validator->validateSoa($content, "example.com", 0, 3600, 86400, "hostmaster@example.com", "example.com");

        $this->assertFalse($result->isValid());
        $errors = $result->getErrors();
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('template', strtolower($errors[0]));
        $this->assertStringContainsString('[SERIAL]', $errors[0]);
    }

    public function testSerialPlaceholderIsCaseSensitive()
    {
        // Templates document [SERIAL] in uppercase; lowercase is not recognized.
        $content = "ns1.example.com hostmaster.example.com [serial] 7200 1800 1209600 86400";

        $result = $this->validator->validateSoa($content, "example.com", 0, 3600, 86400, "hostmaster@example.com", "example.com");

        $this->assertFalse($result->isValid());
        $this->assertNotEmpty($result->getErrors());
    }

    public function testTemplatePlaceholderInPrimaryNsReturnsHelpfulError()
    {
        $content = "[NS1] hostmaster.example.com 2023122801 7200 1800 1209600 86400";

        $result = $this->validator->validateSoa($content, "example.com", 0, 3600, 86400, "hostmaster@example.com", "example.com");

        $this->assertFalse($result->isValid());
        $errors = $result->getErrors();
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('template', strtolower($errors[0]));
        $this->assertStringContainsString('[NS1]', $errors[0]);
    }

    public function testTemplatePlaceholderInHostmasterReturnsHelpfulError()
    {
        $content = "ns1.example.com [HOSTMASTER] 2023122801 7200 1800 1209600 86400";

        $result = $this->validator->validateSoa($content, "example.com", 0, 3600, 86400, "hostmaster@example.com", "example.com");

        $this->assertFalse($result->isValid());
        $errors = $result->getErrors();
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('template', strtolower($errors[0]));
        $this->assertStringContainsString('[HOSTMASTER]', $errors[0]);
    }

    /**
     * @dataProvider nonCanonicalSoaNumberProvider
     */
    public function testValidateRejectsNonDigitSoaNumbers(string $content): void
    {
        $result = $this->validator->validateSoa($content, 'example.com', 0, 3600, 86400, 'hostmaster@example.com', 'example.com');

        $this->assertFalse($result->isValid());
    }

    public static function nonCanonicalSoaNumberProvider(): array
    {
        return [
            'serial exponent' => ['ns1.example.com hostmaster.example.com 1e3 7200 1800 1209600 86400'],
            'serial fraction' => ['ns1.example.com hostmaster.example.com 0.5 7200 1800 1209600 86400'],
            'serial sign' => ['ns1.example.com hostmaster.example.com +5 7200 1800 1209600 86400'],
            'refresh exponent' => ['ns1.example.com hostmaster.example.com 2023122801 1e3 1800 1209600 86400'],
            'refresh fraction' => ['ns1.example.com hostmaster.example.com 2023122801 -0.5 1800 1209600 86400'],
            'expire over 32 bits' => ['ns1.example.com hostmaster.example.com 2023122801 7200 1800 99999999999 86400'],
            'minimum infinite' => ['ns1.example.com hostmaster.example.com 2023122801 7200 1800 1209600 1e1000'],
        ];
    }

    public function testValidateKeepsValuesAboveTheSignedIntLimit(): void
    {
        $result = $this->validator->validateSoa(
            'ns1.example.com hostmaster.example.com 4294967295 3000000000 1800 1209600 86400',
            'example.com',
            0,
            3600,
            86400,
            'hostmaster@example.com',
            'example.com'
        );

        $this->assertTrue($result->isValid());
        $this->assertSame('ns1.example.com hostmaster.example.com 4294967295 3000000000 1800 1209600 86400', $result->getData()['content']);

        $over = $this->validator->validateSoa('ns1.example.com hostmaster.example.com 4294967296 7200 1800 1209600 86400', 'example.com', 0, 3600, 86400, 'hostmaster@example.com', 'example.com');
        $this->assertFalse($over->isValid());
    }

    public function testValidateStoresSoaNumbersAsCanonicalIntegers(): void
    {
        $result = $this->validator->validateSoa(
            'ns1.example.com hostmaster.example.com 0002023122801 07200 01800 1209600 86400',
            'example.com',
            0,
            3600,
            86400,
            'hostmaster@example.com',
            'example.com'
        );

        $this->assertTrue($result->isValid());
        $this->assertSame('ns1.example.com hostmaster.example.com 2023122801 7200 1800 1209600 86400', $result->getData()['content']);
    }
}
