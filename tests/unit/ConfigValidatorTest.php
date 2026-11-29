<?php

namespace Poweradmin\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Infrastructure\Configuration\ConfigValidator;

class ConfigValidatorTest extends TestCase
{
    public function testValidConfig(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
        $this->assertEmpty($validator->getErrors());
    }

    public function testSyslogUseIsBoolean(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => 'not_a_boolean',
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('logging.syslog_enabled', $validator->getErrors());
    }

    public function testSyslogIdentIsNotEmpty(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => true,
                'syslog_identity' => '',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('logging.syslog_identity', $validator->getErrors());
    }

    public function testSyslogFacilityIsValid(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => true,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => 'invalid_facility',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('logging.syslog_facility', $validator->getErrors());
    }

    public function testInterfaceLanguageIsNotEmpty(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => '',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('interface.language', $validator->getErrors());
    }

    public function testInterfaceEnabledLanguagesAreValid(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
        $this->assertEmpty($validator->getErrors());
    }

    public function testInterfaceEnabledLanguagesAreNotEmpty(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => '',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('interface.enabled_languages', $validator->getErrors());
    }

    public function testInterfaceEnabledLanguagesDoNotContainEmptyItems(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE,',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('interface.enabled_languages', $validator->getErrors());
    }

    public function testInterfaceLanguageIsIncludedInEnabledLanguages(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'fr_FR',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('interface.language', $validator->getErrors());
    }

    public function testInterfaceSessionTimeoutZeroIsInvalid(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'session_timeout' => 0,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('interface.session_timeout', $validator->getErrors());
    }

    public function testInterfaceSessionTimeoutMustBeInteger(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'session_timeout' => '1800',
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('interface.session_timeout', $validator->getErrors());
    }

    public function testInterfaceSessionTimeoutPositiveIsValid(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'session_timeout' => 86400,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
    }

    #[DataProvider('sessionMaxLifetimeProvider')]
    public function testInterfaceSessionMaxLifetime(mixed $value, bool $valid): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'session_timeout' => 1800,
                'session_max_lifetime' => $value,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertSame($valid, $validator->validate());
        $this->assertSame(!$valid, array_key_exists('interface.session_max_lifetime', $validator->getErrors()));
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function sessionMaxLifetimeProvider(): array
    {
        return [
            'off' => [0, true],
            'twelve hours' => [43200, true],
            'negative' => [-1, false],
            'string' => ['43200', false],
        ];
    }

    #[DataProvider('bulkMaxOperationsProvider')]
    public function testApiBulkMaxOperations(mixed $value, bool $valid): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'session_timeout' => 1800,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'api' => ['bulk_max_operations' => $value],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertSame($valid, $validator->validate());
        $this->assertSame(!$valid, array_key_exists('api.bulk_max_operations', $validator->getErrors()));
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function bulkMaxOperationsProvider(): array
    {
        return [
            'no limit' => [0, true],
            'default' => [1000, true],
            'negative' => [-5, false],
            'string' => ['1000', false],
        ];
    }

    public function testInterfaceRowsPerPageIsInteger(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 'not_an_integer',
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('interface.rows_per_page', $validator->getErrors());
    }

    public function testInterfaceRowsPerPageIsPositive(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => -5,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('interface.rows_per_page', $validator->getErrors());
    }

    public function testInterfaceRowsPerPageZeroIsInvalid(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 0,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('interface.rows_per_page', $validator->getErrors());
    }

    public function testInterfaceRowsPerPagePositiveIntegerIsValid(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 25,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
        $this->assertEmpty($validator->getErrors());
    }

    public function testSyslogEnabledNonBooleanTypes(): void
    {
        $invalidValues = [
            'string_true' => 'true',
            'string_false' => 'false',
            'integer_1' => 1,
            'integer_0' => 0,
            'null' => null,
            'array' => [],
        ];

        foreach ($invalidValues as $testName => $value) {
            $config = [
                'interface' => [
                    'rows_per_page' => 10,
                    'language' => 'en_EN',
                    'enabled_languages' => 'en_EN,de_DE',
                ],
                'logging' => [
                    'syslog_enabled' => $value,
                    'syslog_identity' => 'poweradmin',
                    'syslog_facility' => LOG_USER,
                ],
            ];

            $validator = new ConfigValidator($config);

            $this->assertFalse($validator->validate(), "Failed for test case: $testName");
            $this->assertArrayHasKey('logging.syslog_enabled', $validator->getErrors(), "Failed for test case: $testName");
        }
    }

    public function testSyslogEnabledValidBooleanTypes(): void
    {
        $validValues = [true, false];

        foreach ($validValues as $value) {
            $config = [
                'interface' => [
                    'rows_per_page' => 10,
                    'language' => 'en_EN',
                    'enabled_languages' => 'en_EN,de_DE',
                ],
                'logging' => [
                    'syslog_enabled' => $value,
                    'syslog_identity' => 'poweradmin',
                    'syslog_facility' => LOG_USER,
                ],
            ];

            $validator = new ConfigValidator($config);

            if ($value) {
                // When syslog is enabled, it should validate identity and facility
                $this->assertTrue($validator->validate(), "Failed for boolean value: " . var_export($value, true));
            } else {
                // When syslog is disabled, identity and facility are not validated
                $this->assertTrue($validator->validate(), "Failed for boolean value: " . var_export($value, true));
            }
        }
    }

    public function testSyslogFacilityValidValues(): void
    {
        $validFacilities = [
            LOG_USER,
            LOG_LOCAL0,
            LOG_LOCAL1,
            LOG_LOCAL2,
            LOG_LOCAL3,
            LOG_LOCAL4,
            LOG_LOCAL5,
            LOG_LOCAL6,
            LOG_LOCAL7,
        ];

        foreach ($validFacilities as $facility) {
            $config = [
                'interface' => [
                    'rows_per_page' => 10,
                    'language' => 'en_EN',
                    'enabled_languages' => 'en_EN,de_DE',
                ],
                'logging' => [
                    'syslog_enabled' => true,
                    'syslog_identity' => 'poweradmin',
                    'syslog_facility' => $facility,
                ],
            ];

            $validator = new ConfigValidator($config);

            $this->assertTrue($validator->validate(), "Failed for facility: $facility");
            $this->assertEmpty($validator->getErrors(), "Failed for facility: $facility");
        }
    }

    public function testSyslogFacilityInvalidValues(): void
    {
        $invalidFacilities = [
            999,           // Invalid facility number
            'LOG_INVALID', // Invalid string
            'not_a_facility',
            null,
            [],
        ];

        foreach ($invalidFacilities as $facility) {
            $config = [
                'interface' => [
                    'rows_per_page' => 10,
                    'language' => 'en_EN',
                    'enabled_languages' => 'en_EN,de_DE',
                ],
                'logging' => [
                    'syslog_enabled' => true,
                    'syslog_identity' => 'poweradmin',
                    'syslog_facility' => $facility,
                ],
            ];

            $validator = new ConfigValidator($config);

            $this->assertFalse($validator->validate(), "Failed for invalid facility: " . var_export($facility, true));
            $this->assertArrayHasKey('logging.syslog_facility', $validator->getErrors(), "Failed for invalid facility: " . var_export($facility, true));
        }
    }

    public function testInterfaceLanguageValidFormats(): void
    {
        $validLanguages = ['en_EN', 'de_DE', 'fr_FR', 'es_ES', 'zh_CN'];

        foreach ($validLanguages as $language) {
            $config = [
                'interface' => [
                    'rows_per_page' => 10,
                    'language' => $language,
                    'enabled_languages' => "$language,en_EN,de_DE",
                ],
                'logging' => [
                    'syslog_enabled' => false,
                    'syslog_identity' => 'poweradmin',
                    'syslog_facility' => LOG_USER,
                ],
            ];

            $validator = new ConfigValidator($config);

            $this->assertTrue($validator->validate(), "Failed for language: $language");
            $this->assertEmpty($validator->getErrors(), "Failed for language: $language");
        }
    }

    public function testInterfaceLanguageInvalidTypes(): void
    {
        $invalidLanguages = [
            null,
            123,
            [],
            false,
            '',
        ];

        foreach ($invalidLanguages as $language) {
            $config = [
                'interface' => [
                    'rows_per_page' => 10,
                    'language' => $language,
                    'enabled_languages' => 'en_EN,de_DE',
                ],
                'logging' => [
                    'syslog_enabled' => false,
                    'syslog_identity' => 'poweradmin',
                    'syslog_facility' => LOG_USER,
                ],
            ];

            $validator = new ConfigValidator($config);

            $this->assertFalse($validator->validate(), "Failed for invalid language: " . var_export($language, true));
            $this->assertArrayHasKey('interface.language', $validator->getErrors(), "Failed for invalid language: " . var_export($language, true));
        }
    }

    public function testInterfaceEnabledLanguagesEdgeCases(): void
    {
        $edgeCases = [
            'trailing_comma' => 'en_EN,de_DE,',
            'leading_comma' => ',en_EN,de_DE',
            'double_comma' => 'en_EN,,de_DE',
        ];

        foreach ($edgeCases as $testCase => $languages) {
            $config = [
                'interface' => [
                    'rows_per_page' => 10,
                    'language' => 'en_EN',
                    'enabled_languages' => $languages,
                ],
                'logging' => [
                    'syslog_enabled' => false,
                    'syslog_identity' => 'poweradmin',
                    'syslog_facility' => LOG_USER,
                ],
            ];

            $validator = new ConfigValidator($config);

            $this->assertFalse($validator->validate(), "Failed for edge case: $testCase");
            $this->assertArrayHasKey('interface.enabled_languages', $validator->getErrors(), "Failed for edge case: $testCase");
        }
    }

    public function testInterfaceEnabledLanguagesWithSpacesIsValid(): void
    {
        // Spaces around languages should be trimmed and considered valid
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => ' en_EN , de_DE ',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate(), "Languages with spaces should be valid after trimming");
        $this->assertEmpty($validator->getErrors());
    }

    public function testMultipleValidationErrors(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 'invalid',      // Should cause error
                'language' => '',                  // Should cause error
                'enabled_languages' => '',         // Should cause error
            ],
            'logging' => [
                'syslog_enabled' => 'not_boolean', // Should cause error
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $errors = $validator->getErrors();

        // Should have multiple errors
        $this->assertCount(4, $errors);
        $this->assertArrayHasKey('interface.rows_per_page', $errors);
        $this->assertArrayHasKey('interface.language', $errors);
        $this->assertArrayHasKey('interface.enabled_languages', $errors);
        $this->assertArrayHasKey('logging.syslog_enabled', $errors);
    }

    public function testMissingConfigSections(): void
    {
        $config = []; // Empty config

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $errors = $validator->getErrors();

        // Should have errors for missing required values
        $this->assertNotEmpty($errors);
    }

    public function testPartialConfigSections(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                // Missing language and enabled_languages
            ],
            'logging' => [
                'syslog_enabled' => false,
                // Missing identity and facility - but they're only required when enabled
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $errors = $validator->getErrors();

        // Should have errors for missing interface values
        $this->assertArrayHasKey('interface.language', $errors);
    }

    public function testPdnsApiUrlWithHttpProtocol(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'pdns_api' => [
                'url' => 'http://127.0.0.1:8081',
                'key' => 'test-api-key',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
        $this->assertEmpty($validator->getErrors());
    }

    public function testPdnsApiUrlWithHttpsProtocol(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'pdns_api' => [
                'url' => 'https://powerdns.example.com:8081',
                'key' => 'test-api-key',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
        $this->assertEmpty($validator->getErrors());
    }

    public function testPdnsApiUrlMissingProtocol(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'pdns_api' => [
                'url' => '127.0.0.1:8443',
                'key' => 'test-api-key',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('pdns_api.url', $validator->getErrors());
        $this->assertStringContainsString('http://', $validator->getErrors()['pdns_api.url']);
    }

    public function testPdnsApiUrlInvalidFormat(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'pdns_api' => [
                'url' => 'not-a-valid-url',
                'key' => 'test-api-key',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('pdns_api.url', $validator->getErrors());
    }

    public function testPdnsApiUrlInvalidPort(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'pdns_api' => [
                'url' => 'http://127.0.0.1:99999',
                'key' => 'test-api-key',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('pdns_api.url', $validator->getErrors());
        $this->assertStringContainsString('port', strtolower($validator->getErrors()['pdns_api.url']));
    }

    public function testPdnsApiKeyRequired(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'pdns_api' => [
                'url' => 'http://127.0.0.1:8081',
                'key' => '',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('pdns_api.key', $validator->getErrors());
    }

    public function testPdnsApiUrlNotRequiredWhenNotConfigured(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'pdns_api' => [
                'url' => '',
                'key' => '',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
        $this->assertEmpty($validator->getErrors());
    }

    public function testPdnsApiUrlInvalidScheme(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'pdns_api' => [
                'url' => 'ftp://127.0.0.1:8081',
                'key' => 'test-api-key',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('pdns_api.url', $validator->getErrors());
        $this->assertStringContainsString('http', strtolower($validator->getErrors()['pdns_api.url']));
    }

    public function testDnsBackendApiRequiresUrl(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'dns' => [
                'backend' => 'api',
            ],
            'pdns_api' => [
                'url' => '',
                'key' => 'test-api-key',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('pdns_api.url', $validator->getErrors());
        $this->assertStringContainsString('required', strtolower($validator->getErrors()['pdns_api.url']));
    }

    public function testDnsBackendApiRequiresKey(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'dns' => [
                'backend' => 'api',
            ],
            'pdns_api' => [
                'url' => 'http://127.0.0.1:8081',
                'key' => '',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('pdns_api.key', $validator->getErrors());
    }

    public function testDnsBackendApiWithBothConfiguredIsValid(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'dns' => [
                'backend' => 'api',
            ],
            'pdns_api' => [
                'url' => 'http://127.0.0.1:8081',
                'key' => 'test-api-key',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
        $this->assertEmpty($validator->getErrors());
    }

    public function testDnsBackendSqlDoesNotRequirePdnsApi(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'dns' => [
                'backend' => 'sql',
            ],
            'pdns_api' => [
                'url' => '',
                'key' => '',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
        $this->assertEmpty($validator->getErrors());
    }

    public function testPdnsDbNameNullIsValidForPostgresql(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'database' => [
                'type' => 'pgsql',
                'pdns_db_name' => null,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
        $this->assertEmpty($validator->getErrors());
    }

    public function testPdnsDbNameNullIsValidForSqlite(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'database' => [
                'type' => 'sqlite',
                'pdns_db_name' => null,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
        $this->assertEmpty($validator->getErrors());
    }

    public function testPdnsDbNameIsValidForMysql(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'database' => [
                'type' => 'mysql',
                'pdns_db_name' => 'pdns',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
        $this->assertEmpty($validator->getErrors());
    }

    public function testPdnsDbNameShouldBeNullForPostgresql(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'database' => [
                'type' => 'pgsql',
                'pdns_db_name' => 'pdns',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('database.pdns_db_name', $validator->getErrors());
        $this->assertStringContainsString('pgsql', $validator->getErrors()['database.pdns_db_name']);
    }

    public function testPdnsDbNameShouldBeNullForSqlite(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
            ],
            'database' => [
                'type' => 'sqlite',
                'pdns_db_name' => 'pdns',
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('database.pdns_db_name', $validator->getErrors());
        $this->assertStringContainsString('sqlite', $validator->getErrors()['database.pdns_db_name']);
    }

    public function testThemeDirectoryExists(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
                'theme' => 'default',
                'theme_base_path' => 'templates',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
        $this->assertEmpty($validator->getErrors());
    }

    public function testThemeDirectoryMissing(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
                'theme' => 'nonexistent',
                'theme_base_path' => 'templates',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $errors = $validator->getErrors();
        $this->assertArrayHasKey('interface.theme', $errors);
        $this->assertStringContainsString('does not exist', $errors['interface.theme']);
    }

    public function testRemovedLegacyThemesSpark(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
                'theme' => 'spark',
                'theme_base_path' => 'templates',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $errors = $validator->getErrors();
        $this->assertArrayHasKey('interface.theme', $errors);
        $this->assertStringContainsString('spark', $errors['interface.theme']);
        $this->assertStringContainsString('removed in Poweradmin 4.0', $errors['interface.theme']);
        $this->assertStringContainsString("use theme: 'default'", $errors['interface.theme']);
    }

    public function testRemovedLegacyThemesIgnite(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
                'theme' => 'ignite',
                'theme_base_path' => 'templates',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $errors = $validator->getErrors();
        $this->assertArrayHasKey('interface.theme', $errors);
        $this->assertStringContainsString('ignite', $errors['interface.theme']);
        $this->assertStringContainsString('removed in Poweradmin 4.0', $errors['interface.theme']);
    }

    public function testRemovedLegacyThemesMobile(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
                'theme' => 'mobile',
                'theme_base_path' => 'templates',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $errors = $validator->getErrors();
        $this->assertArrayHasKey('interface.theme', $errors);
        $this->assertStringContainsString('mobile', $errors['interface.theme']);
        $this->assertStringContainsString('removed in Poweradmin 4.0', $errors['interface.theme']);
    }

    public function testThemeEmptyString(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
                'theme' => '',
                'theme_base_path' => 'templates',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $errors = $validator->getErrors();
        $this->assertArrayHasKey('interface.theme', $errors);
        $this->assertStringContainsString('must be a non-empty string', $errors['interface.theme']);
    }

    public function testThemeInvalidType(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
                'theme' => 123,
                'theme_base_path' => 'templates',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertFalse($validator->validate());
        $errors = $validator->getErrors();
        $this->assertArrayHasKey('interface.theme', $errors);
        $this->assertStringContainsString('must be a non-empty string', $errors['interface.theme']);
    }

    public function testApprovalRequireReviewForAllWithoutEnabledIsAWarning(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
            'approval' => [
                'enabled' => false,
                'require_review_for_all' => true,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
        $this->assertEmpty($validator->getErrors());
        $this->assertArrayHasKey('approval.require_review_for_all', $validator->getWarnings());
    }

    public function testApprovalRequireReviewForAllWithEnabledHasNoWarning(): void
    {
        $config = [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
            'approval' => [
                'enabled' => true,
                'require_review_for_all' => true,
            ],
        ];

        $validator = new ConfigValidator($config);

        $this->assertTrue($validator->validate());
        $this->assertEmpty($validator->getWarnings());
    }

    public function testApprovalSelfApprovalOffWithoutEnabledWarns(): void
    {
        $validator = new ConfigValidator([
            'interface' => ['rows_per_page' => 10, 'language' => 'en_EN', 'enabled_languages' => 'en_EN,de_DE'],
            'logging' => ['syslog_enabled' => false, 'syslog_identity' => 'poweradmin', 'syslog_facility' => LOG_USER],
            'approval' => ['enabled' => false, 'allow_self_approval' => false],
        ]);

        $this->assertTrue($validator->validate());
        $this->assertArrayHasKey('approval.allow_self_approval', $validator->getWarnings());
    }

    public function testApprovalDefaultsProduceNoWarning(): void
    {
        $validator = new ConfigValidator(require dirname(__DIR__, 2) . '/config/settings.defaults.php');
        $validator->validate();

        $this->assertEmpty($validator->getWarnings());
    }

    /** @return array<array{string}> */
    public static function removedPasswordEncryptionMethods(): array
    {
        return [['md5'], ['md5salt'], ['sha1'], ['']];
    }

    #[DataProvider('removedPasswordEncryptionMethods')]
    public function testUnsupportedPasswordEncryptionIsInvalid(string $method): void
    {
        $validator = new ConfigValidator($this->passwordEncryptionConfig($method));

        $this->assertFalse($validator->validate());
        $this->assertArrayHasKey('security.password_encryption', $validator->getErrors());
    }

    public function testSupportedPasswordEncryptionIsValid(): void
    {
        foreach (['bcrypt', 'argon2i', 'argon2id'] as $method) {
            $validator = new ConfigValidator($this->passwordEncryptionConfig($method));

            $this->assertTrue($validator->validate(), $method);
        }
    }

    public static function zoneLimitKeys(): array
    {
        return [
            'user' => ['default_max_zones_per_user'],
            'group' => ['default_max_zones_per_group'],
        ];
    }

    #[DataProvider('zoneLimitKeys')]
    public function testZoneLimitDefaultsAcceptNullZeroAndPositiveIntegers(string $key): void
    {
        foreach ([null, 0, 10] as $value) {
            $config = $this->passwordEncryptionConfig('bcrypt');
            $config['dns'] = [$key => $value];
            $validator = new ConfigValidator($config);

            $this->assertTrue($validator->validate(), var_export($value, true) . ' should be accepted');
            $this->assertArrayNotHasKey('dns.' . $key, $validator->getErrors());
        }
    }

    #[DataProvider('zoneLimitKeys')]
    public function testZoneLimitDefaultsRefuseOtherValues(string $key): void
    {
        foreach ([-1, '5', 1.5, true] as $value) {
            $config = $this->passwordEncryptionConfig('bcrypt');
            $config['dns'] = [$key => $value];
            $validator = new ConfigValidator($config);

            $this->assertFalse($validator->validate(), var_export($value, true) . ' should be refused');
            $this->assertArrayHasKey('dns.' . $key, $validator->getErrors());
        }
    }

    private function passwordEncryptionConfig(string $method): array
    {
        return [
            'interface' => [
                'rows_per_page' => 10,
                'language' => 'en_EN',
                'enabled_languages' => 'en_EN,de_DE',
            ],
            'logging' => [
                'syslog_enabled' => false,
                'syslog_identity' => 'poweradmin',
                'syslog_facility' => LOG_USER,
            ],
            'security' => ['password_encryption' => $method],
        ];
    }

    /** @param array<string, mixed> $security */
    private static function passwordPolicyConfig(array $security): array
    {
        return [
            'interface' => ['rows_per_page' => 10, 'language' => 'en_EN', 'enabled_languages' => 'en_EN,de_DE'],
            'logging' => ['syslog_enabled' => false, 'syslog_identity' => 'poweradmin', 'syslog_facility' => LOG_USER],
            'security' => $security,
        ];
    }

    public function testMinLengthAboveTheBcryptByteLimitWarns(): void
    {
        $validator = new ConfigValidator(self::passwordPolicyConfig([
            'password_encryption' => 'bcrypt',
            'password_policy' => ['enable_password_rules' => true, 'min_length' => 73],
        ]));

        $this->assertTrue($validator->validate());
        $this->assertArrayHasKey('security.password_policy.min_length', $validator->getWarnings());
    }

    public function testMinLengthAtTheBcryptByteLimitHasNoWarning(): void
    {
        $validator = new ConfigValidator(self::passwordPolicyConfig([
            'password_encryption' => 'bcrypt',
            'password_policy' => ['enable_password_rules' => true, 'min_length' => 72],
        ]));

        $validator->validate();
        $this->assertEmpty($validator->getWarnings());
    }

    public function testLongMinLengthHasNoWarningWithArgon2idOrRulesDisabled(): void
    {
        foreach ([['argon2id', true], ['bcrypt', false]] as [$algorithm, $rules]) {
            $validator = new ConfigValidator(self::passwordPolicyConfig([
                'password_encryption' => $algorithm,
                'password_policy' => ['enable_password_rules' => $rules, 'min_length' => 100],
            ]));

            $validator->validate();
            $this->assertEmpty($validator->getWarnings(), $algorithm);
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function pdnsApiUrls(): array
    {
        return [
            'public hostname over http' => ['http://pdns.example.net:8081', true],
            'public address over http' => ['http://203.0.113.5:8081', true],
            'public hostname over https' => ['https://pdns.example.net', false],
            'loopback' => ['http://127.0.0.1:8081', false],
            'IPv6 loopback' => ['http://[::1]:8081', false],
            'private address' => ['http://10.0.0.5:8081', false],
            'container service name' => ['http://pdns:8081', false],
            'localhost' => ['http://localhost:8081', false],
            'localhost with a trailing dot' => ['http://localhost.:8081', false],
            'public hostname with a trailing dot' => ['http://pdns.example.net.:8081', true],
            'CGNAT address (Tailscale)' => ['http://100.64.0.1:8081', false],
            'just outside CGNAT' => ['http://100.128.0.1:8081', true],
            'IPv4-mapped private address' => ['http://[::ffff:10.0.0.1]:8081', false],
            'Docker host name' => ['http://host.docker.internal:8081', false],
        ];
    }

    /** The API key goes in a header, so plain http across a network sends it readable */
    #[DataProvider('pdnsApiUrls')]
    public function testPlainHttpToANonLocalPowerDnsApiWarns(string $url, bool $warns): void
    {
        $validator = new ConfigValidator([
            'interface' => ['rows_per_page' => 10, 'language' => 'en_EN', 'enabled_languages' => 'en_EN,de_DE'],
            'logging' => ['syslog_enabled' => false, 'syslog_identity' => 'poweradmin', 'syslog_facility' => LOG_USER],
            'pdns_api' => ['url' => $url, 'key' => 'k'],
        ]);

        $this->assertTrue($validator->validate());
        $this->assertSame($warns, array_key_exists('pdns_api.url', $validator->getWarnings()), $url);
    }

    public function testQuotedBooleanTogglesWarnButNeverFail(): void
    {
        $validator = new ConfigValidator($this->validBase(['api' => ['enabled' => 'false'], 'oidc' => ['enabled' => 1], 'saml' => ['enabled' => true]]));

        $this->assertTrue($validator->validate());
        $this->assertArrayHasKey('api.enabled', $validator->getWarnings());
        $this->assertStringContainsString("'false' is read as on", $validator->getWarnings()['api.enabled']);
        $this->assertArrayHasKey('oidc.enabled', $validator->getWarnings());
        $this->assertArrayNotHasKey('saml.enabled', $validator->getWarnings());
    }

    public function testUnsetBooleanTogglesDoNotWarn(): void
    {
        $validator = new ConfigValidator($this->validBase());

        $this->assertTrue($validator->validate());
        $this->assertArrayNotHasKey('api.enabled', $validator->getWarnings());
    }

    public function testKeysAbsentFromTheDefaultsWarn(): void
    {
        $defaults = ['api' => ['enabled' => false], 'dns' => ['custom_tlds' => []]];
        $config = $this->validBase([
            'api' => ['enabled' => false, 'enabeld' => true],
            'dns' => ['custom_tlds' => ['lan']],
            'extra_group' => ['a' => 1],
            'modules' => ['third_party' => ['enabled' => true]],
        ]);

        $validator = new ConfigValidator($config, $defaults + ['interface' => $config['interface'], 'logging' => $config['logging'], 'modules' => []]);

        $this->assertTrue($validator->validate());
        $warnings = $validator->getWarnings();
        $this->assertArrayHasKey('api.enabeld', $warnings);
        $this->assertArrayHasKey('extra_group', $warnings);
        $this->assertArrayNotHasKey('dns.custom_tlds', $warnings);
        $this->assertArrayNotHasKey('modules.third_party', $warnings);
    }

    public function testMisspeltKeysInsideKnownModulesWarn(): void
    {
        $defaults = ['modules' => ['whois' => ['enabled' => false]]];
        $config = $this->validBase(['modules' => ['whois' => ['enabled' => true, 'enabeld' => true], 'addon' => ['anything' => 1]]]);

        $validator = new ConfigValidator($config, $defaults + ['interface' => $config['interface'], 'logging' => $config['logging']]);
        $validator->validate();

        $this->assertArrayHasKey('modules.whois.enabeld', $validator->getWarnings());
        $this->assertArrayNotHasKey('modules.addon', $validator->getWarnings());
    }

    public function testKeysTheCodeStillReadsAreDeprecatedNotUnknown(): void
    {
        $defaults = ['interface' => ['application_url' => ''], 'misc' => ['display_errors' => false], 'modules' => ['whois' => ['enabled' => false]], 'dns' => ['ttl' => 1]];
        $config = $this->validBase([
            'interface' => ['rows_per_page' => 10, 'language' => 'en_EN', 'enabled_languages' => 'en_EN', 'base_url' => 'https://pa.example.com'],
            'misc' => ['email_previews_enabled' => true],
            'whois' => ['enabled' => true],
            'dns' => ['domain' => 'x'],
        ]);

        $validator = new ConfigValidator($config, $defaults + ['logging' => $config['logging']]);
        $validator->validate();
        $warnings = $validator->getWarnings();

        $this->assertSame('interface.base_url is deprecated, use interface.application_url', $warnings['interface.base_url']);
        $this->assertSame('misc.email_previews_enabled is deprecated, use modules.email_previews.enabled', $warnings['misc.email_previews_enabled']);
        $this->assertSame('whois is deprecated, use modules.whois', $warnings['whois']);
        $this->assertArrayNotHasKey('dns.domain', $warnings);
    }

    public function testAnEmptyLegacyBaseUrlFromTheDockerImageDoesNotWarn(): void
    {
        $defaults = ['interface' => ['application_url' => '']];
        $validator = new ConfigValidator(['interface' => ['base_url' => '', 'application_url' => '']], $defaults);
        $validator->validate();

        $this->assertArrayNotHasKey('interface.base_url', $validator->getWarnings());
    }

    public function testFreeFormMapsUnderOidcAndSamlProvidersAreNotWalked(): void
    {
        $defaults = require dirname(__DIR__, 2) . '/config/settings.defaults.php';
        $config = $defaults;
        $config['oidc']['providers'] = ['kc' => ['client_id' => 'a', 'custom' => 'x']];
        $config['saml']['group_mapping'] = ['staff' => 'Staff'];

        $validator = new ConfigValidator($config, $defaults);
        $validator->validate();

        $this->assertSame([], $validator->getWarnings());
    }

    public function testShippedDefaultsRaiseNoWarningsAgainstThemselves(): void
    {
        $defaults = require dirname(__DIR__, 2) . '/config/settings.defaults.php';

        $validator = new ConfigValidator($defaults, $defaults);
        $validator->validate();

        $this->assertSame([], $validator->getWarnings());
    }

    public function testEnabledRecaptchaWithAnEmptyKeyIsAWarning(): void
    {
        $validator = new ConfigValidator($this->validBase(['security' => ['recaptcha' => ['enabled' => true, 'site_key' => 'site', 'secret_key' => '']]]));

        $this->assertTrue($validator->validate());
        $this->assertArrayHasKey('security.recaptcha.secret_key', $validator->getWarnings());
        $this->assertArrayNotHasKey('security.recaptcha.site_key', $validator->getWarnings());

        $validator = new ConfigValidator($this->validBase(['security' => ['recaptcha' => ['enabled' => true, 'site_key' => '', 'secret_key' => 'secret']]]));
        $validator->validate();
        $this->assertArrayHasKey('security.recaptcha.site_key', $validator->getWarnings());
    }

    public function testRecaptchaWithKeysOrDisabledHasNoWarning(): void
    {
        $filled = new ConfigValidator($this->validBase(['security' => ['recaptcha' => ['enabled' => true, 'site_key' => 'site', 'secret_key' => 'secret']]]));
        $filled->validate();
        $off = new ConfigValidator($this->validBase(['security' => ['recaptcha' => ['enabled' => false, 'site_key' => '', 'secret_key' => '']]]));
        $off->validate();

        $this->assertArrayNotHasKey('security.recaptcha.secret_key', $filled->getWarnings());
        $this->assertArrayNotHasKey('security.recaptcha.site_key', $filled->getWarnings());
        $this->assertArrayNotHasKey('security.recaptcha.secret_key', $off->getWarnings());
    }

    public function testUnknownRecaptchaVersionIsAWarning(): void
    {
        $keys = ['enabled' => true, 'site_key' => 'site', 'secret_key' => 'secret'];

        foreach (['v4', '', 3] as $version) {
            $validator = new ConfigValidator($this->validBase(['security' => ['recaptcha' => $keys + ['version' => $version]]]));
            $this->assertTrue($validator->validate());
            $this->assertArrayHasKey('security.recaptcha.version', $validator->getWarnings());
        }

        foreach (['v2', 'v3', ' V2 '] as $version) {
            $validator = new ConfigValidator($this->validBase(['security' => ['recaptcha' => $keys + ['version' => $version]]]));
            $validator->validate();
            $this->assertArrayNotHasKey('security.recaptcha.version', $validator->getWarnings());
        }
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function recordTypeLists(): array
    {
        return [
            'unset' => [null, false],
            'list' => [['A', 'MX'], false],
            'empty list' => [[], true],
            'string' => ['A,MX', true],
            'sparse array' => [[0 => 'A', 2 => 'MX'], false],
        ];
    }

    #[DataProvider('recordTypeLists')]
    public function testRecordTypeListsThatAllowEveryTypeAreAWarning(mixed $value, bool $warns): void
    {
        foreach (['domain_record_types', 'reverse_record_types'] as $key) {
            $validator = new ConfigValidator($this->validBase(['dns' => [$key => $value]]));
            $this->assertTrue($validator->validate());
            $this->assertSame($warns, array_key_exists('dns.' . $key, $validator->getWarnings()), $key);
        }
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function validBase(array $extra = []): array
    {
        return array_merge([
            'interface' => ['rows_per_page' => 10, 'language' => 'en_EN', 'enabled_languages' => 'en_EN'],
            'logging' => ['syslog_enabled' => false, 'syslog_identity' => 'poweradmin', 'syslog_facility' => LOG_USER],
        ], $extra);
    }
}
