[![Releases](https://img.shields.io/badge/releases-purple)](https://github.com/opentelemetry-php/context/releases)
[![Source](https://img.shields.io/badge/source-context-green)](https://github.com/open-telemetry/opentelemetry-php/tree/main/src/Context)
[![Mirror](https://img.shields.io/badge/mirror-opentelemetry--php:context-blue)](https://github.com/opentelemetry-php/context)
[![Latest Version](http://poser.pugx.org/open-telemetry/context/v/unstable)](https://packagist.org/packages/open-telemetry/context/)
[![Stable](http://poser.pugx.org/open-telemetry/context/v/stable)](https://packagist.org/packages/open-telemetry/context/)

# OpenTelemetry Context

Immutable execution scoped propagation mechanism, for further details see [opentelemetry-specification][1].

## Installation

```shell
composer require open-telemetry/context
```

## Usage

### Implicit propagation

```php
$context = Context::getCurrent();
// modify context
$scope = $context->activate();
try {
    // run within new context
} finally {
    $scope->detach();
}
```

It is recommended to use a `try-finally` statement after `::activate()` to ensure that the created scope is properly `::detach()`ed.

### Debug scopes

By default, scopes created by `::activate()` warn on invalid and missing calls to `::detach()` in non-production
environments. This feature can be disabled by setting the environment variable `OTEL_PHP_DEBUG_SCOPES_DISABLED` to a
truthy value. Disabling is only recommended for applications using `exit` / `die` to prevent unavoidable notices.

## Async applications

### Fiber support - automatic context propagation to newly created fibers

Requires an NTS build, `ext-ffi`, and setting the environment variable `OTEL_PHP_FIBERS_ENABLED` to a truthy value. Additionally `vendor/autoload.php` has to be preloaded for non-CLI SAPIs if [`ffi.enable`](https://www.php.net/manual/en/ffi.configuration.php#ini.ffi.enable) is set to `preload`.

### Event loops

Event loops have to restore the original context on callback execution. A basic implementation could look like the following, though implementations should avoid keeping unnecessary references to arguments if possible:

```php
function bindContext(Closure $closure): Closure {
    $context = Context::getCurrent();
    return static function (mixed ...$args) use ($closure, $context): mixed {
        $scope = $context->activate();
        try {
            return $closure(...$args);
        } finally {
            $scope->detach();
        }
    };
}
```

## Propagate context to a child process

`EnvironmentGetterSetter` carries context in environment variables, using an array of them as the carrier. The
example uses `TraceContextPropagator` from `open-telemetry/api`.

In the parent, take a copy of `getenv()` at startup, without the propagator's variables. For each child, inject into a
copy of that array and pass it to the child:

```php
$propagator = TraceContextPropagator::getInstance();

// once, at startup, before anything is injected
$baseEnv = getenv();
foreach ($propagator->fields() as $field) {
    unset($baseEnv[preg_replace('/[^A-Z0-9_]/', '_', strtoupper($field))]);
}

// for each child process
$env = $baseEnv;
$propagator->inject($env, EnvironmentGetterSetter::getInstance());

$process = proc_open([PHP_BINARY, 'child.php'], [STDIN, STDOUT, STDERR], $pipes, null, $env);
if ($process !== false) {
    proc_close($process);
}
```

In 1.x, `set()` also writes to the process environment, so take the copy once, before the first injection, and reuse it
for every child. Removing the propagator's variables stops a child from receiving a stale value that the parent
inherited, such as `TRACESTATE`, when the current context has none.

Symfony Process also takes an array: `new Process([PHP_BINARY, 'child.php'], null, $env)`. It adds the parent's
environment to it, so set any propagator variable that `$env` lacks to `false`, or the child inherits it. `exec()`,
`popen()` and `shell_exec()` don't take an environment, so apply the variables yourself: call `putenv()` for each one
before starting the child, and restore the previous values afterwards.

In the child, extract from `getenv()` at startup:

```php
$context = TraceContextPropagator::getInstance()->extract(getenv(), EnvironmentGetterSetter::getInstance());
$scope = $context->activate();
```

When an array carrier lacks a key, `get()` reads the process environment, which may still hold a value injected earlier.

Reading from and writing to the environment of the current process is deprecated: version 2.0 will only use the
carrier.

Environment variables can be visible to other processes and end up in logs or crash reports, so don't let sensitive
data in baggage reach them. See [Security](https://github.com/open-telemetry/opentelemetry-specification/blob/v1.63.0/specification/context/env-carriers.md#security)
in the specification.

## Contributing

This repository is a read-only git subtree split.
To contribute, please see the main [OpenTelemetry PHP monorepo](https://github.com/open-telemetry/opentelemetry-php).

[1]: https://github.com/open-telemetry/opentelemetry-specification/blob/main/specification/context/README.md#context
