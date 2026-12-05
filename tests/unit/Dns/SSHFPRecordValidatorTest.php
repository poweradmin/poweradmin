<?php

namespace Poweradmin\Tests\Unit\Dns;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\DnsValidation\SSHFPRecordValidator;
use Poweradmin\Domain\Service\DnsValidation\HostnamePolicy;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Service\DnsValidation\TTLValidator;
use Poweradmin\Domain\Service\Validation\ValidationResult;
use ReflectionProperty;

/**
 * Tests for the SSHFPRecordValidator
 */
class SSHFPRecordValidatorTest extends TestCase
{
    private SSHFPRecordValidator $validator;
    private HostnameValidator $hostnameValidator;
    private HostnameValidator $hostnameValidatorMock;
    private TTLValidator $ttlValidatorMock;

    protected function setUp(): void
    {
        $this->hostnameValidator = new HostnameValidator(new HostnamePolicy(true, true));

        // Create mock validators
        $this->hostnameValidatorMock = $this->createMock(HostnameValidator::class);
        $this->hostnameValidatorMock->method('validate')
            ->willReturnCallback(function ($hostname, $wildcard) {
                if (strpos($hostname, '-invalid') !== false) {
                    return ValidationResult::failure('Invalid hostname');
                }
                return ValidationResult::success(['hostname' => $hostname]);
            });

        $this->ttlValidatorMock = $this->createMock(TTLValidator::class);
        $this->ttlValidatorMock->method('validate')
            ->willReturnCallback(function ($ttl, $defaultTTL) {
                if ($ttl === -1) {
                    return ValidationResult::failure('Invalid TTL value');
                }
                if (empty($ttl)) {
                    return ValidationResult::success($defaultTTL);
                }
                return ValidationResult::success($ttl);
            });

        // Create the validator and inject mocks
        $this->validator = new SSHFPRecordValidator($this->hostnameValidator);

        // Inject the mock hostname validator
        $reflectionProperty = new ReflectionProperty(SSHFPRecordValidator::class, 'hostnameValidator');
        $reflectionProperty->setValue($this->validator, $this->hostnameValidatorMock);

        // Inject the mock TTL validator
        $reflectionProperty = new ReflectionProperty(SSHFPRecordValidator::class, 'ttlValidator');
        $reflectionProperty->setValue($this->validator, $this->ttlValidatorMock);
    }

    public function testValidateWithValidRSASHA1Data()
    {
        $content = '1 1 123456789abcdef0123456789abcdef012345678';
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
    }

    public function testValidateWithValidECDSASHA256Data()
    {
        $content = '3 2 123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef0';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals($content, $data['content']);
    }

    public function testValidateWithInvalidAlgorithm()
    {
        $content = '0 1 123456789abcdef0123456789abcdef012345678';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('algorithm', $result->getFirstError());
    }

    public function testValidateWithInvalidFingerprintType()
    {
        $content = '1 3 123456789abcdef0123456789abcdef012345678';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('fingerprint type', $result->getFirstError());
    }

    public function testValidateWithInvalidSHA1FingerprintLength()
    {
        $content = '1 1 123456'; // Too short for SHA-1
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('SHA-1 fingerprint', $result->getFirstError());
    }

    public function testValidateWithInvalidSHA256FingerprintLength()
    {
        $content = '1 2 123456789abcdef0123456789abcdef012345678'; // Too short for SHA-256
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('SHA-256 fingerprint', $result->getFirstError());
    }

    public function testValidateWithInvalidFingerprintHex()
    {
        $content = '1 1 123456789abcdef0123456789abcdef012345678g'; // 'g' is not hex
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('hexadecimal', $result->getFirstError());
    }

    public function testValidateWithInvalidFormat()
    {
        $content = '1 1'; // Missing fingerprint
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
        $content = '1 1 123456789abcdef0123456789abcdef012345678';
        $name = '-invalid-hostname.example.com'; // Invalid hostname
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('Invalid hostname', $result->getFirstError());
    }

    public function testValidateWithInvalidTTL()
    {
        $content = '1 1 123456789abcdef0123456789abcdef012345678';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = -1; // Invalid TTL
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('Invalid TTL', $result->getFirstError());
    }

    public function testValidateWithDefaultTTL()
    {
        $content = '1 1 123456789abcdef0123456789abcdef012345678';
        $name = 'host.example.com';
        $prio = 0;
        $ttl = ''; // Empty TTL should use default
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertTrue($result->isValid());
        $data = $result->getData();
        $this->assertEquals(86400, $data['ttl']);
    }

    public function testValidateWithInvalidPriority()
    {
        $content = '1 1 123456789abcdef0123456789abcdef012345678';
        $name = 'host.example.com';
        $prio = 10;  // Non-zero priority
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('Priority field', $result->getFirstError());
    }

    /**
     * Test that warnings are correctly returned through the ValidationResult
     */
    public function testWarningHandling()
    {
        $content = '1 1 123456789abcdef0123456789abcdef012345678'; // SHA-1 will produce warning
        $name = 'host.example.com';
        $prio = 0;
        $ttl = 3600;
        $defaultTTL = 86400;

        $result = $this->validator->validate($content, $name, $prio, $ttl, $defaultTTL);

        // Test warnings are accessible via hasWarnings() and getWarnings()
        $this->assertTrue($result->isValid());
        $this->assertTrue($result->hasWarnings());
        $warnings = $result->getWarnings();
        $this->assertIsArray($warnings);
        $this->assertNotEmpty($warnings);

        // Look for specific warnings that should be present
        $dnssecWarningFound = false;
        $sha1WarningFound = false;

        foreach ($warnings as $warning) {
            if (stripos($warning, 'DNSSEC') !== false) {
                $dnssecWarningFound = true;
            }
            if (stripos($warning, 'SHA-1') !== false) {
                $sha1WarningFound = true;
            }
        }

        $this->assertTrue($dnssecWarningFound, 'DNSSEC warning should be present');
        $this->assertTrue($sha1WarningFound, 'SHA-1 warning should be present');

        // Verify that warnings are not in the data array (old pattern)
        $data = $result->getData();
        $this->assertArrayNotHasKey('warnings', $data, 'Data should not contain warnings');
    }

    /**
     * @return array<string, array{int, bool, bool}>
     */
    public static function algorithmRangeProvider(): array
    {
        return [
            'reserved 0' => [0, false, false],
            'above 255' => [256, false, false],
            'Ed25519 4' => [4, true, false],
            'unassigned 5' => [5, true, true],
            'not yet assigned 7' => [7, true, true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('algorithmRangeProvider')]
    public function testAcceptsHostKeyAlgorithmsNotYetAssigned(int $algorithm, bool $valid, bool $unknown): void
    {
        $result = $this->validator->validate($algorithm . ' 2 123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef0', 'host.example.com', 0, 3600, 86400);

        $this->assertSame($valid, $result->isValid(), implode(' ', $result->getErrors()));
        if ($valid) {
            $this->assertSame($unknown, in_array('Unknown algorithm value. Only algorithms defined in RFCs should be used.', $result->getWarnings(), true));
        }
    }
}
