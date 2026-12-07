<?php

namespace Poweradmin\Tests\Unit\Dns;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\DnsValidation\TKEYRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;

/**
 * Tests for the TKEYRecordValidator
 */
class TKEYRecordValidatorTest extends TestCase
{
    private TKEYRecordValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new TKEYRecordValidator(new HostnameValidator(new HostnamePolicy(true, true)));
    }

    public function testValidateWithValidDataUsingTimestamp()
    {
        $content = 'hmac-sha256.example.com. 1609459200 1640995200 3 0 MTIzNDU2Nzg5MA==';
        $name = 'key.example.com';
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
    }

    public function testValidateWithValidDataUsingYYYYMMDDFormat()
    {
        $content = 'hmac-md5.example.com. 20210101000000 20211231235959 2 0 abcdef0123456789';
        $name = 'key.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
    }

    public function testValidateWithInvalidAlgorithmName()
    {
        $content = '-invalid.algorithm. 1609459200 1640995200 3 0 MTIzNDU2Nzg5MA==';
        $name = 'key.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('algorithm name', $result->getFirstError());
    }

    public function testValidateWithInvalidInceptionTime()
    {
        $content = 'hmac-sha256.example.com. invalid 1640995200 3 0 MTIzNDU2Nzg5MA==';
        $name = 'key.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('inception time', $result->getFirstError());
    }

    public function testValidateWithInvalidExpirationTime()
    {
        $content = 'hmac-sha256.example.com. 1609459200 invalid 3 0 MTIzNDU2Nzg5MA==';
        $name = 'key.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('expiration time', $result->getFirstError());
    }

    public function testValidateWithInvalidMode()
    {
        $content = 'hmac-sha256.example.com. 1609459200 1640995200 6 0 MTIzNDU2Nzg5MA==';
        $name = 'key.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('mode must be', $result->getFirstError());
    }

    public function testValidateWithInvalidError()
    {
        $content = 'hmac-sha256.example.com. 1609459200 1640995200 3 24 MTIzNDU2Nzg5MA==';
        $name = 'key.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('error must be', $result->getFirstError());
    }

    public function testValidateWithInvalidKeyData()
    {
        $content = 'hmac-sha256.example.com. 1609459200 1640995200 3 0 !@#$%^';
        $name = 'key.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('key data', $result->getFirstError());
    }

    public function testValidateWithInvalidFormat()
    {
        $content = 'hmac-sha256.example.com. 1609459200 1640995200 3';  // Missing error and key-data
        $name = 'key.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('must contain', $result->getFirstError());
    }

    public function testValidateWithInvalidHostname()
    {
        $content = 'hmac-sha256.example.com. 1609459200 1640995200 3 0 MTIzNDU2Nzg5MA==';
        $name = '-invalid-hostname.example.com';  // Invalid hostname
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertSame('A hostname can not start or end with a dash.', $result->getFirstError());
    }

    public function testValidateWithInvalidTTL()
    {
        $content = 'hmac-sha256.example.com. 1609459200 1640995200 3 0 MTIzNDU2Nzg5MA==';
        $name = 'key.example.com';
        $prio = 0;
        $ttl = -1;  // Invalid TTL
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertSame('TTL value cannot be negative. It must be 0 or higher.', $result->getFirstError());
    }

    public function testValidateWithNonNumericTTL()
    {
        $result = $this->validator->validate('hmac-sha256.example.com. 1609459200 1640995200 3 0 MTIzNDU2Nzg5MA==', 'key.example.com', 0, 'abc', 86400);

        $this->assertFalse($result->isValid());
        $this->assertSame('Invalid value for TTL field. It must be numeric.', $result->getFirstError());
    }

    public function testValidateWithDefaultTTL()
    {
        $content = 'hmac-sha256.example.com. 1609459200 1640995200 3 0 MTIzNDU2Nzg5MA==';
        $name = 'key.example.com';
        $prio = 0;
        $ttl = '';  // Empty TTL should use default
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertSame(86400, $data['ttl']);
    }

    public function testValidateWithInvalidPriority()
    {
        $content = 'hmac-sha256.example.com. 1609459200 1640995200 3 0 MTIzNDU2Nzg5MA==';
        $name = 'key.example.com';
        $prio = 10;  // Non-zero priority
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('Priority field', $result->getFirstError());
    }

    public function testValidateWithCustomAlgorithmNameWithInvalidLabel()
    {
        $content = 'bad..algorithm.example.com. 1609459200 1640995200 3 0 MTIzNDU2Nzg5MA==';

        $result = $this->validator->validate($content, 'key.example.com', 0, 3600, 86400);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('algorithm name', $result->getFirstError());
    }

    public function testValidateWithValidCustomAlgorithmName()
    {
        $content = 'custom.example.com. 1609459200 1640995200 3 0 MTIzNDU2Nzg5MA==';

        $result = $this->validator->validate($content, 'key.example.com', 0, 3600, 86400);

        $this->assertTrue($result->isValid());
        $this->assertTrue($result->hasWarnings());
    }
}
