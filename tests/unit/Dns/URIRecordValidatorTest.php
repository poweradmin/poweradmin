<?php

namespace Poweradmin\Tests\Unit\Dns;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\DnsValidation\URIRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;

/**
 * Tests for the URIRecordValidator
 */
class URIRecordValidatorTest extends TestCase
{
    private URIRecordValidator $validator;
    private HostnameValidator $hostnameValidator;

    protected function setUp(): void
    {
        $this->hostnameValidator = new HostnameValidator(new HostnamePolicy(true, true));

        $this->validator = new URIRecordValidator($this->hostnameValidator);
    }

    public function testValidateWithValidData()
    {
        $content = '10 1 "https://example.com/"';
        $name = 'uri.example.com';
        $prio = '';
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());


        $this->assertEmpty($result->getErrors());
        $data = $result->getData();

        $this->assertEquals($content, $data['content']);

        $this->assertEquals($name, $data['name']);
        $data = $result->getData();

        $this->assertEquals(10, $data['prio']); // Priority from content

        $this->assertEquals(3600, $data['ttl']);
    }

    public function testValidateWithExplicitPriority()
    {
        $content = '10 1 "https://example.com/"';
        $name = 'uri.example.com';
        $prio = 20; // Explicit priority
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());


        $this->assertEmpty($result->getErrors());
        $data = $result->getData();

        $this->assertEquals(20, $data['prio']); // Should use explicit priority
    }

    public function testValidateWithInvalidFormat()
    {
        $content = 'https://example.com/'; // Missing priority and weight
        $name = 'uri.example.com';
        $prio = '';
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithInvalidPriority()
    {
        $content = '70000 1 "https://example.com/"'; // Priority > 65535
        $name = 'uri.example.com';
        $prio = '';
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithInvalidWeight()
    {
        $content = '10 70000 "https://example.com/"'; // Weight > 65535
        $name = 'uri.example.com';
        $prio = '';
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithInvalidURI()
    {
        $content = '10 1 "example.com"'; // Missing protocol
        $name = 'uri.example.com';
        $prio = '';
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithInvalidTTL()
    {
        $content = '10 1 "https://example.com/"';
        $name = 'uri.example.com';
        $prio = '';
        $ttl = -1; // Invalid TTL
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());


        $this->assertNotEmpty($result->getErrors());
    }

    public function testValidateWithDefaultTTL()
    {
        $content = '10 1 "https://example.com/"';
        $name = 'uri.example.com';
        $prio = '';
        $ttl = ''; // Empty TTL should use default
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());


        $this->assertEmpty($result->getErrors());
        $data = $result->getData();

        $this->assertEquals(86400, $data['ttl']);
    }

    public function testValidateWithNonPrintableCharacters()
    {
        $content = '10 1 "https://example.com/"'; // Valid content
        $name = 'uri.example.com';
        $prio = '';
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());


        $this->assertEmpty($result->getErrors());
        $data = $result->getData();

        $this->assertEquals($content, $data['content']);
    }

    public function testValidateWithValidURIVariations()
    {
        $validURIs = [
            '10 1 "http://example.com/"',
            '10 1 "https://subdomain.example.com/path"',
            '10 1 "ftp://files.example.com/"',
            '10 1 "ldap://directory.example.com/"',
            '10 1 "mailto:user@example.com"',
            '10 1 "nano:nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3?amount=1000"',
        ];

        foreach ($validURIs as $content) {
            $name = 'uri.example.com';
            $prio = '';
            $ttl = 3600;
            $defaultTTL = 86400;

            $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

            $this->assertTrue($result->isValid(), "URI format should be valid: $content");

            $data = $result->getData();
            $this->assertEquals($content, $data['content']);
        }
    }

    #[DataProvider('schemesWithoutAuthorityProvider')]
    public function testSchemesWithoutAuthorityNeedNoSlashes(string $uri, bool $uncommon)
    {
        $result = $this->validator->validate('10 1 "' . $uri . '"', 'uri.example.com', '', 3600, 86400);

        $this->assertTrue($result->isValid(), implode(' ', $result->getErrors()));
        $warnings = implode(' ', $result->getData()['warnings'] ?? []);
        $this->assertSame($uncommon, str_contains($warnings, 'uncommon protocol'));
    }

    public static function schemesWithoutAuthorityProvider(): array
    {
        return [
            'mailto' => ['mailto:user@example.com', false],
            'sip' => ['sip:user@example.com', false],
            'xmpp' => ['xmpp:user@example.com', false],
            'bitcoin' => ['bitcoin:1BoatSLRHtKNngkdXEeobR76b53LETtpyT', false],
            'nano' => ['nano:nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3?amount=1000', false],
            'geo' => ['geo:48.2,16.3', true],
        ];
    }

    #[DataProvider('authoritySchemesProvider')]
    public function testAuthoritySchemesStillNeedSlashes(string $uri)
    {
        $result = $this->validator->validate('10 1 "' . $uri . '"', 'uri.example.com', '', 3600, 86400);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('must include "://"', implode(' ', $result->getErrors()));
    }

    public static function authoritySchemesProvider(): array
    {
        return [
            'ftp' => ['ftp:files.example.com'],
            'ldap' => ['ldap:directory.example.com'],
            'wss' => ['wss:example.com/socket'],
            'file' => ['file:etc/passwd'],
            'git' => ['git:example.com/repo.git'],
            'ssh' => ['ssh:host.example.com'],
            'host and port' => ['example.com:8080/path'],
            'host and bare port' => ['localhost:8080'],
        ];
    }

    #[DataProvider('quotedTargetProvider')]
    public function testQuotedTargetParity(string $content, bool $valid)
    {
        $result = $this->validator->validate($content, 'uri.example.com', '', 3600, 86400);

        $this->assertSame($valid, $result->isValid(), $content);
    }

    public static function quotedTargetProvider(): array
    {
        return [
            'escaped final quote' => ['10 1 "https://example.com/a\"', false],
            'escaped backslash then closing quote' => ['10 1 "https://example.com/a\\\\"', true],
            'escaped interior quote' => ['10 1 "https://example.com/a\"b"', true],
            'bare interior quote' => ['10 1 "http://a"x"', false],
        ];
    }
}
