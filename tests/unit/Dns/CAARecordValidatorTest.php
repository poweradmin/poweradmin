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
use Poweradmin\Domain\Service\DnsValidation\CAARecordValidator;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;

/**
 * Tests for the CAARecordValidator
 */
class CAARecordValidatorTest extends TestCase
{
    private CAARecordValidator $validator;
    private HostnameValidator $hostnameValidator;

    protected function setUp(): void
    {
        $this->hostnameValidator = new HostnameValidator(new HostnamePolicy(true, true));

        $this->validator = new CAARecordValidator($this->hostnameValidator);
    }

    public function testValidateWithValidData()
    {
        $content = '0 issue "ca.example.org"';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $this->assertEmpty($result->getErrors());

        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
        $this->assertEquals($name, $data['name']);
        $this->assertEquals(0, $data['prio']);
        $this->assertEquals(3600, $data['ttl']);
    }

    public function testValidateRejectsInvalidIssueDomainWithoutParameters()
    {
        // A bare issue value with no `;` parameters must still validate the domain.
        $content = '0 issue "not a valid domain"';
        $result = $this->validator->validate($content, 'host.example.com', 0, 3600, 86400);

        $this->assertFalse($result->isValid());
    }

    public function testValidateWithValidIssuewildData()
    {
        $content = '0 issuewild "ca.example.org"';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $this->assertEmpty($result->getErrors());

        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
    }

    /**
     * RFC 8659: ";" as the issuer-domain-name means no issuance is permitted.
     * It is valid for issuewild exactly as it is for issue.
     */
    public function testValidateAcceptsSemicolonIssuewild()
    {
        $result = $this->validator->validate('0 issuewild ";"', 'host.example.com', 0, 3600, 86400);

        $this->assertTrue($result->isValid(), implode('; ', $result->getErrors()));
    }

    public function testValidateAcceptsSemicolonIssue()
    {
        $result = $this->validator->validate('0 issue ";"', 'host.example.com', 0, 3600, 86400);

        $this->assertTrue($result->isValid(), implode('; ', $result->getErrors()));
    }

    /**
     * The rejection for an empty issue value pointed the user at ";" as the way to
     * allow every CA. Following that advice blocks issuance for the zone instead.
     */
    public function testEmptyIssueValueErrorDoesNotClaimSemicolonAllowsAllCas()
    {
        $result = $this->validator->validate('0 issue ""', 'host.example.com', 0, 3600, 86400);

        $this->assertFalse($result->isValid());

        // Word boundary matters: "disallow all CAs" contains "allow all" as a substring.
        $error = $result->getFirstError();
        $this->assertDoesNotMatchRegularExpression('/\ballow all\b/i', $error);
        $this->assertStringContainsStringIgnoringCase('disallow', $error);
    }

    /**
     * The CAA wizard offers ";" as a pickable provider. Its label shipped as
     * "Allow all CAs", the exact inverse of what the record does, so a user
     * choosing it would have blocked issuance for the zone.
     */
    public function testShippedCaaProviderLabelForSemicolonDoesNotClaimToAllow()
    {
        $defaults = require dirname(__DIR__, 3) . '/config/settings.defaults.php';
        $providers = $defaults['modules']['dns_wizards']['caa_providers'];

        $this->assertArrayHasKey(';', $providers);

        // Word boundary matters: "Disallow all CAs" contains "allow all" as a substring.
        $label = $providers[';'];
        $this->assertDoesNotMatchRegularExpression('/\ballow all\b/i', $label);
        $this->assertStringContainsStringIgnoringCase('disallow', $label);
    }

    public function testValidateStillRejectsInvalidIssuewildDomain()
    {
        $result = $this->validator->validate('0 issuewild "not a valid domain"', 'host.example.com', 0, 3600, 86400);

        $this->assertFalse($result->isValid());
    }

    public function testValidateWithValidIodefData()
    {
        $content = '0 iodef "mailto:security@example.org"';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $this->assertEmpty($result->getErrors());

        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
    }

    public function testValidateWithInvalidFlags()
    {
        $content = '256 issue "ca.example.org"'; // Flags > 255
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertNotEmpty($result->getErrors());
        $this->assertStringContainsString('flags', $result->getFirstError());
    }

    public function testValidateWithInvalidTag()
    {
        // Need to use a tag with critical flag (bit 0 = 1) to ensure validation fails
        $content = '1 invalid "ca.example.org"'; // Invalid tag with critical flag
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertNotEmpty($result->getErrors());
        $this->assertStringContainsString('Critical', $result->getFirstError());
    }

    public function testValidateWithInvalidQuotingForValue()
    {
        $content = '0 issue ca.example.org'; // Missing quotes
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertNotEmpty($result->getErrors());
        $this->assertStringContainsString('quotes', $result->getFirstError());
    }

    public function testValidateWithInvalidIodefUrl()
    {
        $content = '0 iodef "example.org"'; // Missing URL scheme
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertNotEmpty($result->getErrors());
        $this->assertStringContainsString('iodef', $result->getFirstError());
    }

    public function testValidateWithInvalidFormat()
    {
        $content = '0 issue'; // Missing value
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithInvalidHostname()
    {
        $content = '0 issue "ca.example.org"';
        $name = '-invalid-hostname.example.com'; // Invalid hostname
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithInvalidTTL()
    {
        $content = '0 issue "ca.example.org"';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = -1; // Invalid TTL
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithDefaultTTL()
    {
        $content = '0 issue "ca.example.org"';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = ''; // Empty TTL should use default
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());

        $data = $result->getData();
        $this->assertEquals(86400, $data['ttl']);
    }

    public function testValidateRejectsNonDigitFlags(): void
    {
        foreach (['1e0 issue "ca.example.org"', '+1 issue "ca.example.org"', '0.0 issue "ca.example.org"', '256 issue "ca.example.org"'] as $content) {
            $this->assertFalse($this->validator->validate($content, 'host.example.com', 0, 3600, 86400)->isValid(), $content);
        }
    }

    public function testValidateStoresCanonicalFlags(): void
    {
        $result = $this->validator->validate('000 issue "ca.example.org"', 'host.example.com', 0, 3600, 86400);

        $this->assertTrue($result->isValid());
        $this->assertSame('0 issue "ca.example.org"', $result->getData()['content']);
    }

    #[DataProvider('quotedValueProvider')]
    public function testQuotedValueParity(string $content, bool $valid)
    {
        $result = $this->validator->validate($content, 'host.example.com', 0, 3600, 86400);

        $this->assertSame($valid, $result->isValid(), $content);
    }

    public static function quotedValueProvider(): array
    {
        return [
            'escaped final quote' => ['0 foo "abc\"', false],
            'escaped backslash then closing quote' => ['0 foo "a\\\\"', true],
            'escaped interior quote' => ['0 foo "a\"b"', true],
            'bare interior quote' => ['0 foo "a"b"', false],
        ];
    }

    #[DataProvider('issueParameterProvider')]
    public function testIssueParameters(string $content, bool $valid): void
    {
        $result = $this->validator->validate($content, 'host.example.com', 0, 3600, 86400);

        $this->assertSame($valid, $result->isValid(), $content . ': ' . implode('; ', $result->getErrors()));
        if ($valid) {
            $this->assertSame($content, $result->getData()['content']);
        }
    }

    /**
     * RFC 8659 section 4.2 allows whitespace around the issuer domain, the parameters and "=",
     * and its examples, like those of RFC 8657, write a space after ";".
     */
    public static function issueParameterProvider(): array
    {
        return [
            'no space' => ['0 issue "ca1.example.net;account=230123"', true],
            'RFC 8659 example' => ['0 issue "ca1.example.net; account=230123"', true],
            'RFC 8657 accounturi and validationmethods' => ['0 issue "example.net; accounturi=https://example.net/account/1234; validationmethods=dns-01"', true],
            'space before ;' => ['0 issue "example.net ; account=230123"', true],
            'space around =' => ['0 issue "example.net; account = 230123"', true],
            'tab after ;' => ["0 issue \"example.net;\taccount=230123\"", true],
            'spaces inside the quotes' => ['0 issue " example.net "', true],
            'space after a trailing ;' => ['0 issue "example.net; "', true],
            'no issuer and a parameter' => ['0 issue "; account=230123"', true],
            'hyphen in the parameter name' => ['0 issue "example.net; ca-account=230123"', true],
            'issuewild with a space before ;' => ['0 issuewild "example.net ; account=230123"', true],
            'only spaces' => ['0 issue "  "', false],
            'parameter without =' => ['0 issue "example.net; account"', false],
            'parameter without a name' => ['0 issue "example.net; =230123"', false],
            'space in the parameter name' => ['0 issue "example.net; my account=230123"', false],
            'parameter name ending in a hyphen' => ['0 issue "example.net; account-=230123"', false],
            'empty accounturi' => ['0 issue "example.net; accounturi= "', false],
            'empty validation method' => ['0 issue "example.net; validationmethods=dns-01, "', false],
            'space in the domain' => ['0 issue "example net; account=230123"', false],
            'line break after ;' => ["0 issue \"example.net;\naccount=230123\"", false],
            'trailing line break in a parameter' => ["0 issue \"example.net; account=230123\n\"", false],
        ];
    }
}
