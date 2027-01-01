# Changelog

Notable changes to `open-telemetry/exporter-otlp`. Loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), with a Breaking changes section first so
upgraders can check them in one place.

## Unreleased

## 1.8.0 - 2026-12-17

### Breaking changes

- Conflicts with `open-telemetry/sdk-configuration` below 0.13, which registers the same OTLP exporter providers.
  Upgrade it with this package ([#2202]).

### Added

- `OtlpHttpTransportFactory::withLogger()` returns a copy whose transports log their internal messages through the
  given PSR-3 logger ([#2179]).
- `SpanExporter` and `LogsExporter` implement `PartialSuccessInterface`, so the batch processors count only the
  spans or log records the collector rejected as failed ([#2175]).
- The `otlp_http`, `otlp_grpc` and `otlp_file/development` span, metric and log record exporter providers for
  declarative configuration, registered through SPI. They used to ship in `open-telemetry/sdk-configuration` ([#2202]).

### Fixed

- With the next `open-telemetry/sdk` release, an unrecognized protocol or temporality preference logs a warning and
  the default is used, instead of throwing an exception, as reported in
  [#2137](https://github.com/open-telemetry/opentelemetry-php/issues/2137). For an unrecognized signal-specific
  protocol, `OTEL_EXPORTER_OTLP_PROTOCOL` is used if set, and for an unrecognized signal-specific compression,
  `OTEL_EXPORTER_OTLP_COMPRESSION` ([#2173]).

## 1.7.0 - 2026-12-04

### Breaking changes

- Requires `open-telemetry/sdk` 1.19 ([#2144]).
- Requires `open-telemetry/api` 1.11, for the exporters' default logger ([#2160]).
- `LogsExporter` no longer gives subclasses the `protected static` log helpers from `LogsMessagesTrait`. `logDebug()`
  to `logError()` are now private instance methods, so a subclass that calls them gets an error, and one that
  redeclares them is no longer called. A subclass that logs can use `LogsMessagesTrait` itself ([#2160]).

### Added

- `SpanExporter`, `MetricExporter` and `LogsExporter` accept a PSR-3 logger for their internal messages. Without
  one, messages still go to the global internal logger and its level ([#2160]).

### Fixed

- An invalid signal-specific timeout, such as `OTEL_EXPORTER_OTLP_TRACES_TIMEOUT=abc`, falls back to
  `OTEL_EXPORTER_OTLP_TIMEOUT`, as an unset one does. It threw an exception ([#2144]).

## 1.6.0 - 2026-11-19

### Breaking changes

- Requires `open-telemetry/sdk` 1.17 and `tbachert/spi`. The exporter and transport factories are registered through
  SPI. Allow the `tbachert/spi` Composer plugin for the early registration, without it they are registered when the
  package's autoload file loads, as before ([#2120]).

### Deprecated

- Passing a `Temporality` or a string as the temporality of `MetricExporter`. Pass a selector such as
  `TemporalityPreference::cumulative()` or `TemporalityPreference::delta()`. The delta preference keeps
  UpDownCounters cumulative, as the specification requires, where `Temporality::DELTA` made them delta. An exporter
  built without a temporality is not deprecated. It uses each stream's temporality until 2.0, and cumulative from
  2.0. Pass `TemporalityPreference::cumulative()` to get that now ([#2129]).

### Fixed

- With the `tbachert/spi` plugin running, the `otlp` exporters and the `http` transport are available while the SDK
  autoloads, whatever the order in which Composer includes the packages ([#2120]).
- The `otlp/stdout` metrics exporter reads `OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE`, as the `otlp`
  exporter does. It used each stream's temporality, so synchronous instruments were exported as delta ([#2129]).

## 1.5.0 - 2026-11-06

### Breaking changes

- Requires PHP 8.2 ([#2091]) and `open-telemetry/sdk` 1.16 ([#2095]).
- Requires `open-telemetry/gen-otlp-protobuf` 1.11.1, which requires `google/protobuf` 4.31.
  `ext-protobuf`, if installed, must also be 4.31. The exporters throw a `RuntimeException` on
  construction if it is older. JSON export encodes enums with
  `PrintOptions::ALWAYS_PRINT_ENUMS_AS_INTS`, and the fallback for older versions is removed
  ([#2110]).

### Added

- `OTEL_EXPORTER_OTLP_[SIGNAL_]CERTIFICATE`, `OTEL_EXPORTER_OTLP_[SIGNAL_]CLIENT_CERTIFICATE` and
  `OTEL_EXPORTER_OTLP_[SIGNAL_]CLIENT_KEY` are passed to the transport ([#2059]).
- `OTEL_EXPORTER_OTLP_[SIGNAL_]INSECURE`. A gRPC endpoint without a scheme uses `https`, or
  `http` when this is true ([#2059]).
- `MetricExporter` accepts an `AggregationTemporalitySelectorInterface` ([#2095]).

### Changed

- The `User-Agent` header is `OTel-OTLP-Exporter-PHP/<version>`, as the spec says ([#2092]).
- Histogram data points without min and max, such as from `record_min_max: false`, are exported
  without them ([#2093]).

### Deprecated

- A gRPC endpoint with a path. It is used as is, with a deprecation warning, and will become an
  error ([#2059]).

### Fixed

- With `grpc` and no endpoint set, the exporter used the HTTP default `http://localhost:4318`. It
  uses `http://localhost:4317` ([#2059]).
- A signal-specific gRPC endpoint, such as `OTEL_EXPORTER_OTLP_TRACES_ENDPOINT`, was used without
  the gRPC method ([#2059]).
- A trailing `/` on a gRPC endpoint was read as a path ([#2095]).
- `OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE` is applied per instrument kind. `delta` made
  up-down counters delta too ([#2095]).
- A configured `User-Agent` was sent beside the default one when its case differed. Header names
  merge case-insensitively, and a configured header wins ([#2095]).
- Declarative config `headers_list` values are percent-decoded, as `OTEL_EXPORTER_OTLP_HEADERS`
  values are ([#2095]).

## 1.4.0 and earlier

See the [GitHub releases](https://github.com/opentelemetry-php/exporter-otlp/releases).

[#2059]: https://github.com/open-telemetry/opentelemetry-php/pull/2059
[#2091]: https://github.com/open-telemetry/opentelemetry-php/pull/2091
[#2092]: https://github.com/open-telemetry/opentelemetry-php/pull/2092
[#2093]: https://github.com/open-telemetry/opentelemetry-php/pull/2093
[#2095]: https://github.com/open-telemetry/opentelemetry-php/pull/2095
[#2110]: https://github.com/open-telemetry/opentelemetry-php/pull/2110
[#2120]: https://github.com/open-telemetry/opentelemetry-php/pull/2120
[#2129]: https://github.com/open-telemetry/opentelemetry-php/pull/2129
[#2144]: https://github.com/open-telemetry/opentelemetry-php/pull/2144
[#2160]: https://github.com/open-telemetry/opentelemetry-php/pull/2160
[#2173]: https://github.com/open-telemetry/opentelemetry-php/pull/2173
[#2175]: https://github.com/open-telemetry/opentelemetry-php/pull/2175
[#2179]: https://github.com/open-telemetry/opentelemetry-php/pull/2179
[#2202]: https://github.com/open-telemetry/opentelemetry-php/pull/2202
