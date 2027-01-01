# Changelog

Notable changes to `open-telemetry/sdk`. Loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), with a Breaking changes section first so
upgraders can check them in one place.

## Unreleased

## 1.21.0 - 2026-12-20

### Breaking changes

- `Logger` and `BatchLogRecordProcessor` no longer give subclasses the `protected static` log helpers from
  `LogsMessagesTrait`. `logDebug()` to `logError()` are now private instance methods, so a subclass that calls them
  gets an error, and one that redeclares them is no longer called. A subclass that logs can use `LogsMessagesTrait`
  itself ([#2206]).

### Added

- With configuration from environment variables, an instrumentation's `EnvComponentLoader` finds the
  general configurations, such as `General\HttpConfig`, as extensions of its `Context` ([#2220]).
- `LoggerProvider`, `LoggerProviderBuilder::setLogger()` and `BatchLogRecordProcessor` accept a PSR-3 logger for the
  SDK's internal messages. Loggers log through their provider's logger. Without one, messages still go to the global
  internal logger and its level ([#2206]).

## 1.20.0 - 2026-12-17

### Breaking changes

- `ReadableLogRecord::$convertedAttributes` is nullable, and the attributes are built when first read. A subclass
  that redeclares the property, or sets it without calling the parent constructor, must change ([#2131]).
- Requires `open-telemetry/api` 1.14, for `Configurator::withConfigProvider()` and the new
  `ConfigProviderInterface::getInstrumentationConfig()` signature ([#2152]).
- `ConsoleExporterFactory` (logs) and `ConsoleSpanExporterFactory` create their exporter without a transport, as
  `ConsoleMetricExporterFactory` already does, so it writes to `php://stdout` by default. A custom `stream` transport
  factory registered in the `Registry` no longer applies to them; to use a different transport, construct the
  exporter with it directly ([#2214]).

### Added

- `ConfigProvider`, `SdkBuilder::setConfigProvider()` and `Sdk::getConfigProvider()`, experimental.
  `buildAndRegisterGlobal()` registers the provider, so `Globals::configProvider()` returns it ([#2152]).
- The SDK autoloader registers a `ConfigProvider` holding the same instrumentation configuration it passes to
  `Instrumentation::register()`, whether configured from `OTEL_CONFIG_FILE` or from environment variables, and also
  when `OTEL_SDK_DISABLED` is set ([#2152]).
- `ReadWriteLogRecord::setAttribute()` and `removeAttribute()`. A processor can add, change and remove attributes
  of a record in `onEmit()`, and processors registered after it see the change. Added attributes are subject to the
  attribute limits ([#2131]).
- `ExtendedLogRecordProcessorInterface`, with `isEnabled()`. `Logger::isEnabled()` returns false when the processor
  reports that it would drop the record. The batch, simple, multi and noop processors implement it. The interface is
  experimental ([#2131]).
- `OpenTelemetry\SDK\Common\Export\PartialSuccessInterface`: an exporter can implement it to report how many items
  the receiver rejected in a partial success, so the batch processors count only those as failed ([#2175]).

### Changed

- `FixedSizeReservoir` keeps 1 exemplar per series by default instead of 4, as the spec recommends when there are no
  threads to size it by ([#2180]).
- The SDK autoloader no longer disables hooks itself while it builds the SDK from `OTEL_CONFIG_FILE`. `Globals` now
  does this for every initializer, so environment-based configuration is covered too. Instrumentation registered
  through the `Instrumentation` SPI, such as `open-telemetry/opentelemetry-auto-psr18` 1.5.0, no longer traces the
  exports of the span processors or the batch log record processor with either ([#2186]).
- `Logs\Exporter\ConsoleExporter` and `Trace\SpanExporter\ConsoleSpanExporter` write to `php://stdout` when no
  transport is given, as `ConsoleMetricExporter` already does. Passing a transport works as before ([#2199]).

### Fixed

- A numeric `OTEL_*` value that is invalid or out of range logs a warning and is ignored, and the next source that sets
  the variable is used, or the default if none does. Out of range means an integer below 0 or above 2147483647, such
  as `OTEL_BSP_SCHEDULE_DELAY=-1`, or a queue or batch size of 0 for the batch span and log record processors. Those
  were passed through, and the batch processors aborted SDK initialization. An invalid value such as `abc` fell back
  to the default even when a later source set a valid one ([#2163], [#2190]).
- `Logger::isEnabled()` returns false when the provider has no processors. It used to return true ([#2131]).
- The console log exporter writes the event name of a record, as `event_name`. Every record has the key, and it is
  null when the record has no event name ([#2131]).
- The deprecated `EventLogger` sets the event name of the record, as well as the `event.name` attribute ([#2131]).
- `ReadWriteLogRecord::setContext()` changes the trace id, span id and trace flags of the record. A processor that
  set the context used to leave them unchanged ([#2131]).
- Each series of a metric stream keeps its own exemplars. They shared one reservoir, so one series' measurements
  replaced another's exemplars, and a histogram could export an exemplar for only one of its series. A fixed-size
  reservoir also fills its empty slots before it starts sampling ([#2180]).
- An unrecognized enum `OTEL_*` value, such as `OTEL_TRACES_SAMPLER=not-a-sampler`, logs a warning and the default
  is used, as reported in [#2137](https://github.com/open-telemetry/opentelemetry-php/issues/2137). It used to abort
  SDK initialization for the sampler and span processor, and an unknown `OTEL_METRICS_EXEMPLAR_FILTER` now means
  `trace_based` instead of no exemplars. `OTEL_TRACES_SAMPLER=xray`, which the SDK can't build, also falls back to
  `parentbased_always_on`. An unrecognized value in one source is skipped and the next source, such as php.ini, is
  used ([#2173]).
- `BatchSpanProcessor` and `BatchLogRecordProcessor` internal metrics follow the semantic conventions. If you collect
  them, counts and attributes change: a drop because the queue is full has `error.type` `queue_full` instead of
  `_OTHER`; `processed` counts a batch when it is passed to the exporter, without `error.type` even if the export
  fails; and `exported` has `error.type` `_OTHER` when the export returns `false`, which counted as a success.
  When the exporter implements the new `PartialSuccessInterface` and reports a partial success, only the rejected
  items have `error.type` `rejected` ([#2175]).
- `Configuration::getRatio()` ignores an invalid ratio with a warning and tries the next source, then the default. It
  threw on the first invalid value, even when php.ini set a valid one ([#2195]).
- The `traceidratio` and `parentbased_traceidratio` samplers use a ratio of 1.0 when `OTEL_TRACES_SAMPLER_ARG` is
  unset or invalid, as the spec requires. SDK setup used to fail ([#2195]).

## 1.19.0 - 2026-12-04

### Breaking changes

- `BatchSpanProcessor`, `SimpleSpanProcessor`, `ConsoleSpanExporter` and `ConsoleMetricExporter` no longer give
  subclasses the `protected static` log helpers from `LogsMessagesTrait`. `logDebug()` to `logError()` are now private
  instance methods, so a subclass that calls them gets an error, and one that redeclares them is no longer called. A
  subclass that logs can use `LogsMessagesTrait` itself ([#2155], [#2160]).

### Added

- `TracerProvider`, `TracerProviderBuilder::setLogger()`, `BatchSpanProcessor`,
  `BatchSpanProcessorBuilder::setLogger()` and `SimpleSpanProcessor` accept a PSR-3 logger for the SDK's internal
  messages. Spans log through their provider's logger. Without one, messages still go to the global internal logger
  and its level ([#2155]).
- `Configuration::getNullableInt()` and `getNullableFloat()`, which return `null` for a variable that is not set or
  is invalid, instead of the library default ([#2144]).
- `PsrTransport`, `PsrTransportFactory`, `ConsoleSpanExporter` and `ConsoleMetricExporter` accept a PSR-3 logger
  for their internal messages. Without one, messages still go to the global internal logger and its level
  ([#2160]).

### Fixed

- An invalid numeric `OTEL_*` value, such as `OTEL_ATTRIBUTE_COUNT_LIMIT=abc`, logs a warning and is ignored, so the
  default is used. It used to abort SDK initialization with `Value has invalid type "string"` ([#2144]).
- `EnvResolver::int()` and `numeric()` return `null` for an invalid value, as documented, instead of the library
  default. An out-of-range value logs a warning. `numeric()` accepts integer variables, such as
  `OTEL_BSP_SCHEDULE_DELAY`, where it threw ([#2144]).
- A limit of 0 set through a `SpanLimitsBuilder` or `LogRecordLimitsBuilder` setter is kept. It was ignored and the
  default was used ([#2144]).
- OTLP/HTTP and Zipkin exports stop retrying when the next wait would end at or past the export timeout, and fail at
  once instead of sleeping. A collector that accepted connections but never answered used to hold an export for about
  four times the timeout, and a long `Retry-After` for as long as it asked. An attempt already in progress still runs
  until the HTTP client's own timeout ([#2171]).

### Fixed

- Sum, Gauge and Histogram metrics with an empty data-point array, such as an asynchronous instrument whose callback
  observed nothing, are no longer exported. Receivers like Prometheus rejected the whole batch because of them.
  Metrics with other data-point iterables are still exported ([#2154]).

## 1.18.0 - 2026-11-26

### Added

- `MeterProvider`, `Meter` and `MeterProviderBuilder::setLogger()` accept a PSR-3 logger for the SDK's internal
  messages. Without one, messages still go to the global internal logger and its level ([#2145]).

## 1.17.0 - 2026-11-19

### Breaking changes

- `Configuration::getEnum()` now returns lowercase values. Callers outside the SDK that compare its result with
  uppercase or mixed-case strings must update their comparisons to use lowercase ([#2142]).
- `Registry` now gets its built-in and package components from `RegistrarInterface` providers (SPI) when it is first
  asked for one, no longer from `_register.php` files that Composer includes. A component registered with
  `Registry::register*()` before that first lookup wins over a provider's, one registered with `$clobber` always wins,
  and a non-clobbering registration made after it is ignored for names a provider already filled. A package that
  registers a built-in name from its own autoload file now wins over the SDK's built-in one, it used to lose. Allow the
  `tbachert/spi` Composer plugin in `config.allow-plugins` for this to take effect, without it the components are
  registered when their autoload files load, as before ([#2120]).

### Added

- `RegistrarInterface`, for packages to register exporter factories, transport factories and propagators with the
  `Registry` through SPI. Declare it with `extra.spi-config.autoload-files` or `extra.spi`. It is a bridge for SDK 1.x
  and will be removed in SDK 2.0, together with the `Registry` ([#2120]).
- `InMemoryExporter` accepts an `AggregationTemporalitySelectorInterface`, such as `TemporalityPreference`, as its
  temporality, like the console and OTLP metric exporters ([#2129]).
- An asynchronous instrument callback that returns a value logs a warning, once per callback. The value is ignored,
  as it always was. Report measurements through the observer instead ([#2129]).

### Changed

- `InstrumentType::GAUGE` is no longer experimental. The synchronous Gauge is stable in the specification ([#2129]).

### Deprecated

- Passing a `Temporality` or a string as the temporality of `ConsoleMetricExporter` or `InMemoryExporter`. Pass a
  selector such as `TemporalityPreference::cumulative()` or `TemporalityPreference::delta()`. The delta preference
  keeps UpDownCounters cumulative, as the specification requires, where `Temporality::DELTA` made them delta. An
  exporter built without a temporality is not deprecated. It uses each stream's temporality until 2.0, which is
  delta for synchronous instruments and cumulative for asynchronous ones. From 2.0 it will use cumulative. Pass
  `TemporalityPreference::cumulative()` to get that now ([#2129]).
- `MetricMetadataInterface::temporality()` and `MetricStreamInterface::temporality()`. Choose temporality by
  instrument type instead. They will be removed in 2.0 ([#2129]).

### Fixed

- Enum configuration values, including sampler names, and trace, metric and log exporter names are now interpreted
  case-insensitively. Exporter and transport factory names, text map propagator names, resource detector and response
  propagator names are also case-insensitive when registering and looking up components ([#2142]).
- With the root span enabled and the `tbachert/spi` plugin running, the SDK finds the OTLP factories while
  `sdk/_autoload.php` builds its providers. It used to build them before `exporter-otlp/_register.php` could register
  them, and the providers then stayed noop for the whole process, with `Span exporter factory not defined for: otlp`
  in the log. This also hit `OTEL_CONFIG_FILE` (`Transport factory not defined for protocol: http`) ([#2120]).
- `AutoRootSpan::start($notifySpanEnded)` registers the callback also when the root span was already started, for
  example by `SdkAutoloader::autoload()`. The callback used to be dropped. A callback that throws no longer keeps the
  root span from ending ([#2120]).
- Consistent probability samplers compute the `th` rejection threshold exactly, with the precision recommended by the
  specification. Sampling thresholds computed from ratios that aren't a sum of 56-bit fractions used to differ from the
  spec test vectors: `1/3` was `th:aaaaaaaaaaaaac` instead of `th:aaab`, `0.1` was `th:e6666666666666` instead of
  `th:e666` ([#2140]).

## 1.16.1 - 2026-11-06

### Security

- The host detector ran `ioreg`, `kenv` and `powershell.exe` through a shell, so they were
  looked up on `PATH`, and on Windows in the current directory. A program placed there ran
  instead. It runs `/usr/sbin/ioreg`, `/bin/kenv` and `reg.exe` by absolute path, without a
  shell ([GHSA-fc6f-cp96-6g5w]).
- When the host id lookup failed, `host.id` was `""` on macOS and Windows, or `/bin/kenv` on
  BSD. It is left out instead ([GHSA-fc6f-cp96-6g5w]).

## 1.16.0 - 2026-11-06

### Breaking changes

- `OTEL_CONFIG_FILE` names one file. It used to be split on commas for instrumentation config
  ([#2105]).
- Requires PHP 8.2, and no longer requires `symfony/polyfill-php82` ([#2091]).
- Requires `open-telemetry/api` 1.11, for `Logging::setLogLevel()` ([#2068]).
- Requires `open-telemetry/sem-conv` 1.45, for `HttpIncubatingAttributes::HTTP_REQUEST_BODY_CONTENT`
  ([#2101]).
- If you set an `Accept-Encoding` header in the exporter headers, only `gzip` responses are decoded.
  The discovered Guzzle client used to decode responses, and no longer does, so the body of a response
  in another encoding, such as `deflate` or `zstd`, is ignored with a warning. Without that header the
  SDK asks for an uncompressed response ([#2115], [#2112]).
- `PsrTransport` only decodes gzip responses (also as `x-gzip`). The body of a successful response
  that can't be decoded, such as a `deflate` or `br` one that the specification doesn't mention, is
  ignored with a warning ([#2112]).

### Added

- `OTEL_PHP_EXCLUDED_REQUEST_HEADERS` disables the SDK for web requests that have a matching
  header, like `OTEL_PHP_EXCLUDED_URLS` does for a URL, for example
  `User-Agent: kube-probe*,X-Skip-Tracing`. Entries are `name: value` or `name`, the name ignores
  case and treats `_` as `-`, and the value takes `*` wildcards. A value cannot contain a comma,
  and a header sent more than once is matched as one value joined with `, `. Headers are read from
  `$_SERVER` and are set by the client, so use a header that a trusted proxy sets or removes if
  clients must not be able to opt out. It is evaluated when the SDK autoloads, so it needs an
  autoload per request and does not work in workers that autoload once at boot ([#2113]).
- Composable samplers in `OpenTelemetry\SDK\Trace\Sampler\Consistent`, led by
  `CompositeSampler`. All are experimental ([#2077]).
- The auto root span names spans `METHOD path`, grouped by `OTEL_PHP_TRANSACTION_URL_GROUPS`. It
  captures the headers named in `OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS` and
  `OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_RESPONSE_HEADERS`, and sets
  `http.response.status_code`. `OTEL_PHP_TRANSACTION_SPAN_ENABLED` turns it on, and
  `OTEL_PHP_TRANSACTION_SPAN_ENABLED_CLI` adds a root span for CLI scripts. New
  `AutoRootSpan::start()` ([#2080]).
- `OTEL_METRICS_EXEMPLAR_FILTER` accepts `always_on`, `always_off` and `trace_based`, and defaults
  to `trace_based`. `all`, `none` and `with_sampled_trace` still work ([#2057]).
- `RandomTraceIdGeneratorInterface`. Root spans from a generator that implements it, such as
  `RandomIdGenerator`, get the W3C `random` trace flag ([#2092]).
- `TemporalityPreference`, an `AggregationTemporalitySelectorInterface` that picks temporality per
  instrument kind ([#2095]), and `TemporalityPreference::fromName()` ([#2105]).
- `DropAggregation`, `InstrumentUnitCriteria`, `ViewTemplate::withAggregationResolver()`, and
  `recordMinMax` on `ExplicitBucketHistogramAggregation` ([#2093]).
- `ViewTemplate::withAttributeKeyFilter()`, which keeps attribute keys by `*` and `?` patterns.
  Excluded wins ([#2095]).
- `ConsoleMetricExporter` accepts an `AggregationTemporalitySelectorInterface` and a
  `TransportInterface` ([#2095]).
- `SdkBuilder::setLogLevel()`, applied by `buildAndRegisterGlobal()` until its scope is detached
  ([#2068]).
- `OTEL_PHP_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_BODY` makes the auto root span record the
  request body as `http.request.body.content`, cut at
  `OTEL_PHP_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_BODY_MAX_SIZE` bytes (1024 by default).
  It is off by default, records only textual bodies, and does not redact them ([#2101]).

### Changed

- An unparseable `OTEL_CONFIG_FILE`, or one set without `open-telemetry/sdk-configuration`
  installed, logs a warning and leaves the SDK as noop. It used to throw ([#2076]).
- Instrumentation config is read from the same parse of `OTEL_CONFIG_FILE` as the SDK. This needs
  `open-telemetry/sdk-configuration` 0.10. An older one logs a warning and instrumentation gets no
  config ([#2076]).
- A malformed `OTEL_RESOURCE_ATTRIBUTES` logs a warning and is discarded in full. It used to
  throw, which left the SDK as noop ([#2105]).
- A trailing or doubled comma in a map variable such as `OTEL_RESOURCE_ATTRIBUTES` or
  `OTEL_EXPORTER_OTLP_HEADERS` is skipped. An entry with an empty key is an error ([#2105]).
- `BatchSpanProcessor` and `BatchLogRecordProcessor` lower a `maxExportBatchSize` above
  `maxQueueSize` to the queue size, with a warning. They used to throw ([#2105]). They accept a
  schedule delay or export timeout of `0` ([#2095]).
- `TraceIdRatioBasedSampler` warns once when used as a child sampler ([#2105]). Its description is
  `TraceIdRatioBased{...}`, not `TraceIdRatioBasedSampler{...}` ([#2092]).
- `AlwaysRecordSampler` is no longer experimental ([#2092]).
- Exception attributes set explicitly on a log record win over those from `setException()`
  ([#2092]).
- HTTP export retries 429, 502, 503 and 504. It used to retry 408, 429 and every 5xx ([#2061]).
- `Instrument::$unit` and `$description` are strings. A null is stored as `''` ([#2105]).
- `ConsoleMetricExporter` writes through a stream transport, and returns false if the metrics
  can't be encoded. It writes NaN and infinities as `"NaN"`, `"Infinity"` and `"-Infinity"`
  ([#2095]).
- The console exporters' output format is unspecified and may change between releases ([#2092]).
- `SdkDistribution` and `DistributionRegistry` are `@internal`. `DistributionConfiguration` and
  `DistributionProperties` are experimental ([#2097]).

### Deprecated

- `OTEL_PHP_EXPERIMENTAL_AUTO_ROOT_SPAN`. Use `OTEL_PHP_TRANSACTION_SPAN_ENABLED`, which wins when
  both are set ([#2080]).
- `EventLoggerProvider`, `EventLoggerProviderInterface` and `NoopEventLoggerProvider`, with the
  rest of the Events API ([#2092]).

### Fixed

- Every export failed when the HTTP client decoded a gzip response itself and left `Content-Encoding`
  in place, as Symfony HttpClient does, because the body was decoded again. `PsrTransport` now sends
  `Accept-Encoding: identity`, so the server doesn't compress the response, and the discovered Guzzle
  client no longer decodes responses (`decode_content` is `false`). A client you pass in yourself keeps
  its own decoding, but gets the same `Accept-Encoding` header ([#2115]).
- `PsrTransport` limits the OTLP/HTTP response body to 4 MiB, also after decompression, as the
  specification requires. A larger response is discarded with a warning and the export fails without
  a retry, whatever its status, even if the server accepted the data. Decompression is streamed and
  checked in small steps. The PSR-18 client may buffer the whole response before the limit applies
  ([#2112]).
- `OTEL_ATTRIBUTE_COUNT_LIMIT` and `OTEL_ATTRIBUTE_VALUE_LENGTH_LIMIT` were ignored. They apply to
  span, event, link and log record limits that aren't set more specifically ([#2058]).
- `PsrTransportFactory` ignored its `cacert`, `cert` and `key` arguments. It passes them to the
  HTTP client ([#2060]). A client that rejects them is created without them, with a warning, and
  Symfony HttpClient no longer rejects them ([#2095]).
- A zero HTTP client timeout was dropped, or applied literally by Symfony HttpClient. It means no
  limit ([#2095], [#2105]).
- The wildcard matcher behind `OTEL_PHP_TRANSACTION_URL_GROUPS` matched texts it should not: a
  pattern with several `*` accepted its parts in the wrong order (`*health*probe*` matched
  `client/probe/health`) and the last part could overlap an earlier one (`ab*bc` matched `abc`)
  ([#2113]).

## 1.15.0 and earlier

See the [GitHub releases](https://github.com/opentelemetry-php/sdk/releases).

[#2057]: https://github.com/open-telemetry/opentelemetry-php/pull/2057
[#2058]: https://github.com/open-telemetry/opentelemetry-php/pull/2058
[#2060]: https://github.com/open-telemetry/opentelemetry-php/pull/2060
[#2061]: https://github.com/open-telemetry/opentelemetry-php/pull/2061
[#2068]: https://github.com/open-telemetry/opentelemetry-php/pull/2068
[#2076]: https://github.com/open-telemetry/opentelemetry-php/pull/2076
[#2077]: https://github.com/open-telemetry/opentelemetry-php/pull/2077
[#2080]: https://github.com/open-telemetry/opentelemetry-php/pull/2080
[#2091]: https://github.com/open-telemetry/opentelemetry-php/pull/2091
[#2092]: https://github.com/open-telemetry/opentelemetry-php/pull/2092
[#2093]: https://github.com/open-telemetry/opentelemetry-php/pull/2093
[#2095]: https://github.com/open-telemetry/opentelemetry-php/pull/2095
[#2097]: https://github.com/open-telemetry/opentelemetry-php/pull/2097
[#2101]: https://github.com/open-telemetry/opentelemetry-php/pull/2101
[#2105]: https://github.com/open-telemetry/opentelemetry-php/pull/2105
[#2112]: https://github.com/open-telemetry/opentelemetry-php/pull/2112
[#2113]: https://github.com/open-telemetry/opentelemetry-php/pull/2113
[#2115]: https://github.com/open-telemetry/opentelemetry-php/pull/2115
[#2120]: https://github.com/open-telemetry/opentelemetry-php/pull/2120
[#2131]: https://github.com/open-telemetry/opentelemetry-php/pull/2131
[#2140]: https://github.com/open-telemetry/opentelemetry-php/pull/2140
[#2129]: https://github.com/open-telemetry/opentelemetry-php/pull/2129
[#2140]: https://github.com/open-telemetry/opentelemetry-php/pull/2140
[#2142]: https://github.com/open-telemetry/opentelemetry-php/pull/2142
[#2144]: https://github.com/open-telemetry/opentelemetry-php/pull/2144
[#2145]: https://github.com/open-telemetry/opentelemetry-php/pull/2145
[#2152]: https://github.com/open-telemetry/opentelemetry-php/pull/2152
[#2154]: https://github.com/open-telemetry/opentelemetry-php/pull/2154
[#2155]: https://github.com/open-telemetry/opentelemetry-php/pull/2155
[#2160]: https://github.com/open-telemetry/opentelemetry-php/pull/2160
[#2163]: https://github.com/open-telemetry/opentelemetry-php/pull/2163
[#2171]: https://github.com/open-telemetry/opentelemetry-php/pull/2171
[#2186]: https://github.com/open-telemetry/opentelemetry-php/issues/2186
[#2180]: https://github.com/open-telemetry/opentelemetry-php/pull/2180
[#2190]: https://github.com/open-telemetry/opentelemetry-php/pull/2190
[#2173]: https://github.com/open-telemetry/opentelemetry-php/pull/2173
[#2175]: https://github.com/open-telemetry/opentelemetry-php/pull/2175
[#2195]: https://github.com/open-telemetry/opentelemetry-php/pull/2195
[#2199]: https://github.com/open-telemetry/opentelemetry-php/pull/2199
[#2214]: https://github.com/open-telemetry/opentelemetry-php/pull/2214
[#2206]: https://github.com/open-telemetry/opentelemetry-php/pull/2206
[#2220]: https://github.com/open-telemetry/opentelemetry-php/pull/2220
[GHSA-fc6f-cp96-6g5w]: https://github.com/open-telemetry/opentelemetry-php/security/advisories/GHSA-fc6f-cp96-6g5w
