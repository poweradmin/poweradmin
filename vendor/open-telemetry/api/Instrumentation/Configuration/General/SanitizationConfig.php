<?php

declare(strict_types=1);

namespace OpenTelemetry\API\Instrumentation\Configuration\General;

use OpenTelemetry\API\Instrumentation\AutoInstrumentation\GeneralInstrumentationConfiguration;

/**
 * The general sanitization options of declarative configuration, at
 * `instrumentation/development.general.sanitization`: the schema's `ExperimentalSanitization`, whose
 * `url` is an `ExperimentalUrlSanitization`.
 *
 * `url.sensitive_query_parameters` lists the query parameters whose values are redacted from URLs.
 * Names are case-sensitive. The list replaces the default list of the URL semantic conventions, it
 * does not add to it, and an empty list disables the redaction. The key is null or absent when it
 * is not set, and the default list applies.
 *
 * @experimental
 * @see https://github.com/open-telemetry/opentelemetry-configuration/blob/v1.0.0/schema/instrumentation.yaml
 */
class SanitizationConfig implements GeneralInstrumentationConfiguration
{
    /**
     * @param array{url?: array{sensitive_query_parameters?: list<string>|null}} $config
     */
    public function __construct(public readonly array $config)
    {
    }
}
