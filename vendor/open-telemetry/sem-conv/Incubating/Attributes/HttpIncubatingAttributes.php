<?php

// DO NOT EDIT, this is an Auto-generated file from script/semantic-conventions

declare(strict_types=1);

namespace OpenTelemetry\SemConv\Incubating\Attributes;

/**
 * Semantic attributes and corresponding values for http.
 * @see https://opentelemetry.io/docs/specs/semconv/registry/attributes/http/
 * May contain @experimental Semantic Conventions which may change or be removed in the future.
 */
interface HttpIncubatingAttributes
{
    /**
     * Deprecated, use `client.address` instead.
     *
     * @experimental
     * @deprecated Replaced by `client.address`.
     */
    public const HTTP_CLIENT_IP = 'http.client_ip';

    /**
     * State of the HTTP connection in the HTTP connection pool.
     *
     * @experimental
     */
    public const HTTP_CONNECTION_STATE = 'http.connection.state';

    /**
     * active state.
     * @experimental
     */
    public const HTTP_CONNECTION_STATE_VALUE_ACTIVE = 'active';

    /**
     * idle state.
     * @experimental
     */
    public const HTTP_CONNECTION_STATE_VALUE_IDLE = 'idle';

    /**
     * Deprecated, use `network.protocol.name` and `network.protocol.version` instead.
     *
     * @experimental
     * @deprecated Split into `network.protocol.name` and `network.protocol.version`
     */
    public const HTTP_FLAVOR = 'http.flavor';

    /**
     * HTTP/1.0
     * @experimental
     * @deprecated Split into `network.protocol.name` and `network.protocol.version`
     */
    public const HTTP_FLAVOR_VALUE_HTTP_1_0 = '1.0';

    /**
     * HTTP/1.1
     * @experimental
     * @deprecated Split into `network.protocol.name` and `network.protocol.version`
     */
    public const HTTP_FLAVOR_VALUE_HTTP_1_1 = '1.1';

    /**
     * HTTP/2
     * @experimental
     * @deprecated Split into `network.protocol.name` and `network.protocol.version`
     */
    public const HTTP_FLAVOR_VALUE_HTTP_2_0 = '2.0';

    /**
     * HTTP/3
     * @experimental
     * @deprecated Split into `network.protocol.name` and `network.protocol.version`
     */
    public const HTTP_FLAVOR_VALUE_HTTP_3_0 = '3.0';

    /**
     * SPDY protocol.
     * @experimental
     * @deprecated Split into `network.protocol.name` and `network.protocol.version`
     */
    public const HTTP_FLAVOR_VALUE_SPDY = 'SPDY';

    /**
     * QUIC protocol.
     * @experimental
     * @deprecated Split into `network.protocol.name` and `network.protocol.version`
     */
    public const HTTP_FLAVOR_VALUE_QUIC = 'QUIC';

    /**
     * Deprecated, use one of `server.address`, `client.address` or `http.request.header.host` instead, depending on the usage.
     *
     * @experimental
     * @deprecated Replaced by one of `server.address`, `client.address` or `http.request.header.host`, depending on the usage.
     */
    public const HTTP_HOST = 'http.host';

    /**
     * Deprecated, use `http.request.method` instead.
     *
     * @experimental
     * @deprecated Replaced by `http.request.method`.
     */
    public const HTTP_METHOD = 'http.method';

    /**
     * The content of the HTTP request body, with any content coding indicated by [Content-Encoding](https://www.rfc-editor.org/rfc/rfc9110.html#field.content-encoding) removed, captured as a string when the request content is textual or as byte array otherwise.
     *
     * Captured value MAY be limited in size and thus value is expected to be truncated in many cases.
     * When an instrumentation applies a byte-based limit while capturing the body as a string, it SHOULD truncate on a character
     * boundary so that the recorded value remains valid text.
     *
     * Instrumentations MUST NOT capture this attribute by default and MAY provide an option to enable it.
     *
     * > [!WARNING]
     * > This attribute may contain sensitive information.
     *
     * When instrumentations record body, they SHOULD capture the body as string whenever possible as it makes it easier to use in human-readable form,
     * also it allows to implement sanitization if needed.
     *
     * Textual content is typically detected based on the [Content-Type](https://www.rfc-editor.org/rfc/rfc9110.html#field.content-type) header using heuristics
     * such as checking if the type/subtype (compared case-insensitively, ignoring any parameters) starts with `text/`, ends with `/json`, `+json`, `/xml`, `+xml`, `/yaml` or `+yaml`,
     * is `application/x-www-form-urlencoded`, or if the header declares a `charset` parameter.
     *
     * Instrumentations that implement request body recording MUST NOT intentionally introduce side effects such as changing stream position or closing body stream independently from the
     * application.
     *
     * When body is recorded, the instrumentation SHOULD record part of the body that was sent or received at the time HTTP call has ended.
     * The value MUST be either a string or a byte array. Instrumentations MUST NOT record a parsed or otherwise structured representation of the body,
     * and MUST NOT base64-encode binary content into a string value.
     *
     * @experimental
     */
    public const HTTP_REQUEST_BODY_CONTENT = 'http.request.body.content';

    /**
     * The size of the request payload body in bytes. This is the number of bytes transferred excluding headers and is often, but not always, present as the [Content-Length](https://www.rfc-editor.org/rfc/rfc9110.html#field.content-length) header. For requests using transport encoding, this should be the compressed size.
     *
     * @experimental
     */
    public const HTTP_REQUEST_BODY_SIZE = 'http.request.body.size';

    /**
     * HTTP request headers, `<key>` being the normalized HTTP Header name (lowercase), the value being the header values.
     *
     * Instrumentations SHOULD require an explicit configuration of which headers are to be captured.
     * Including all request headers can be a security risk - explicit configuration helps avoid leaking sensitive information.
     *
     * The `User-Agent` header is already captured in the `user_agent.original` attribute.
     * Users MAY explicitly configure instrumentations to capture them even though it is not recommended.
     *
     * The attribute value MUST consist of either multiple header values as an array of strings
     * or a single-item array containing a possibly comma-concatenated string, depending on the way
     * the HTTP library provides access to headers.
     *
     * Examples:
     *
     * - A header `Content-Type: application/json` SHOULD be recorded as the `http.request.header.content-type`
     *   attribute with value `["application/json"]`.
     * - A header `X-Forwarded-For: 1.2.3.4, 1.2.3.5` SHOULD be recorded as the `http.request.header.x-forwarded-for`
     *   attribute with value `["1.2.3.4", "1.2.3.5"]` or `["1.2.3.4, 1.2.3.5"]` depending on the HTTP library.
     *
     * @stable
     */
    public const HTTP_REQUEST_HEADER = 'http.request.header';

    /**
     * HTTP request method.
     * HTTP request method value SHOULD be "known" to the instrumentation.
     * By default, this convention defines "known" methods as the ones listed in [RFC9110](https://www.rfc-editor.org/rfc/rfc9110.html#name-methods),
     * the PATCH method defined in [RFC5789](https://www.rfc-editor.org/rfc/rfc5789.html)
     * and the QUERY method defined in [RFC10008](https://www.rfc-editor.org/rfc/rfc10008.html).
     *
     * If the HTTP request method is not known to instrumentation, it MUST set the `http.request.method` attribute to `_OTHER`.
     *
     * If the HTTP instrumentation could end up converting valid HTTP request methods to `_OTHER`, then it MUST provide a way to override
     * the list of known HTTP methods. If this override is done via environment variable, then the environment variable MUST be named
     * OTEL_INSTRUMENTATION_HTTP_KNOWN_METHODS and support a comma-separated list of case-sensitive known HTTP methods.
     *
     *
     * If this override is done via declarative configuration, then the list MUST be configurable via the `known_methods` property
     * (an array of case-sensitive strings with minimum items 0) under `.instrumentation/development.general.http.client` and/or
     * `.instrumentation/development.general.http.server`.
     *
     * In either case, this list MUST be a full override of the default known methods,
     * it is not a list of known methods in addition to the defaults.
     *
     * HTTP method names are case-sensitive and `http.request.method` attribute value MUST match a known HTTP method name exactly.
     * Instrumentations for specific web frameworks that consider HTTP methods to be case insensitive, SHOULD populate a canonical equivalent.
     * Tracing instrumentations that do so, MUST also set `http.request.method_original` to the original value.
     *
     * @stable
     */
    public const HTTP_REQUEST_METHOD = 'http.request.method';

    /**
     * CONNECT method.
     * @stable
     */
    public const HTTP_REQUEST_METHOD_VALUE_CONNECT = 'CONNECT';

    /**
     * DELETE method.
     * @stable
     */
    public const HTTP_REQUEST_METHOD_VALUE_DELETE = 'DELETE';

    /**
     * GET method.
     * @stable
     */
    public const HTTP_REQUEST_METHOD_VALUE_GET = 'GET';

    /**
     * HEAD method.
     * @stable
     */
    public const HTTP_REQUEST_METHOD_VALUE_HEAD = 'HEAD';

    /**
     * OPTIONS method.
     * @stable
     */
    public const HTTP_REQUEST_METHOD_VALUE_OPTIONS = 'OPTIONS';

    /**
     * PATCH method.
     * @stable
     */
    public const HTTP_REQUEST_METHOD_VALUE_PATCH = 'PATCH';

    /**
     * POST method.
     * @stable
     */
    public const HTTP_REQUEST_METHOD_VALUE_POST = 'POST';

    /**
     * PUT method.
     * @stable
     */
    public const HTTP_REQUEST_METHOD_VALUE_PUT = 'PUT';

    /**
     * TRACE method.
     * @stable
     */
    public const HTTP_REQUEST_METHOD_VALUE_TRACE = 'TRACE';

    /**
     * QUERY method.
     * @stable
     */
    public const HTTP_REQUEST_METHOD_VALUE_QUERY = 'QUERY';

    /**
     * Any HTTP method that the instrumentation has no prior knowledge of.
     * @stable
     */
    public const HTTP_REQUEST_METHOD_VALUE_OTHER = '_OTHER';

    /**
     * Original HTTP method sent by the client in the request line.
     *
     * @stable
     */
    public const HTTP_REQUEST_METHOD_ORIGINAL = 'http.request.method_original';

    /**
     * The ordinal number of request resending attempt (for any reason, including redirects).
     *
     * The resend count SHOULD be updated each time an HTTP request gets resent by the client, regardless of what was the cause of the resending (e.g. redirection, authorization failure, 503 Server Unavailable, network issues, or any other).
     *
     * @stable
     */
    public const HTTP_REQUEST_RESEND_COUNT = 'http.request.resend_count';

    /**
     * The total size of the request in bytes. This should be the total number of bytes sent over the wire, including the request line (HTTP/1.1), framing (HTTP/2 and HTTP/3), headers, and request body if any.
     *
     * @experimental
     */
    public const HTTP_REQUEST_SIZE = 'http.request.size';

    /**
     * Deprecated, use `http.request.header.content-length` instead.
     *
     * @experimental
     * @deprecated Replaced by `http.request.header.content-length`.
     */
    public const HTTP_REQUEST_CONTENT_LENGTH = 'http.request_content_length';

    /**
     * Deprecated, use `http.request.body.size` instead.
     *
     * @experimental
     * @deprecated Replaced by `http.request.body.size`.
     */
    public const HTTP_REQUEST_CONTENT_LENGTH_UNCOMPRESSED = 'http.request_content_length_uncompressed';

    /**
     * The content of the HTTP response body, with any content coding indicated by [Content-Encoding](https://www.rfc-editor.org/rfc/rfc9110.html#field.content-encoding) removed, captured as a string when the response content is textual or as byte array otherwise.
     *
     * Captured value MAY be limited in size and thus value is expected to be truncated in many cases.
     * When an instrumentation applies a byte-based limit while capturing the body as a string, it SHOULD truncate on a character
     * boundary so that the recorded value remains valid text.
     *
     * Instrumentations MUST NOT capture this attribute by default and MAY provide an option to enable it.
     *
     * > [!WARNING]
     * > This attribute may contain sensitive information.
     *
     * When instrumentations record body, they SHOULD capture the body as string whenever possible as it makes it easier to use in human-readable form,
     * also it allows to implement sanitization if needed.
     *
     * Textual content is typically detected based on the [Content-Type](https://www.rfc-editor.org/rfc/rfc9110.html#field.content-type) header using heuristics
     * such as checking if the type/subtype (compared case-insensitively, ignoring any parameters) starts with `text/`, ends with `/json`, `+json`, `/xml`, `+xml`, `/yaml` or `+yaml`,
     * is `application/x-www-form-urlencoded`, or if the header declares a `charset` parameter.
     *
     * Instrumentations that implement response body recording MUST NOT intentionally introduce side effects such as changing stream position or closing body stream independently from the
     * application.
     *
     * When body is recorded, the instrumentation SHOULD record part of the body that was sent or received at the time HTTP call has ended.
     * Note that HTTP client spans [SHOULD end sometime after the response headers are fully read](/docs/http/http-spans.md#http-client-span-duration),
     * which may or may not include reading the response body, so on client spans this attribute is often absent or holds only part of the body.
     *
     * The value MUST be either a string or a byte array. Instrumentations MUST NOT record a parsed or otherwise structured representation of the body,
     * and MUST NOT base64-encode binary content into a string value.
     *
     * @experimental
     */
    public const HTTP_RESPONSE_BODY_CONTENT = 'http.response.body.content';

    /**
     * The size of the response payload body in bytes. This is the number of bytes transferred excluding headers and is often, but not always, present as the [Content-Length](https://www.rfc-editor.org/rfc/rfc9110.html#field.content-length) header. For requests using transport encoding, this should be the compressed size.
     *
     * @experimental
     */
    public const HTTP_RESPONSE_BODY_SIZE = 'http.response.body.size';

    /**
     * HTTP response headers, `<key>` being the normalized HTTP Header name (lowercase), the value being the header values.
     *
     * Instrumentations SHOULD require an explicit configuration of which headers are to be captured.
     * Including all response headers can be a security risk - explicit configuration helps avoid leaking sensitive information.
     *
     * Users MAY explicitly configure instrumentations to capture them even though it is not recommended.
     *
     * The attribute value MUST consist of either multiple header values as an array of strings
     * or a single-item array containing a possibly comma-concatenated string, depending on the way
     * the HTTP library provides access to headers.
     *
     * Examples:
     *
     * - A header `Content-Type: application/json` header SHOULD be recorded as the `http.request.response.content-type`
     *   attribute with value `["application/json"]`.
     * - A header `My-custom-header: abc, def` header SHOULD be recorded as the `http.response.header.my-custom-header`
     *   attribute with value `["abc", "def"]` or `["abc, def"]` depending on the HTTP library.
     *
     * @stable
     */
    public const HTTP_RESPONSE_HEADER = 'http.response.header';

    /**
     * The total size of the response in bytes. This should be the total number of bytes sent over the wire, including the status line (HTTP/1.1), framing (HTTP/2 and HTTP/3), headers, and response body and trailers if any.
     *
     * @experimental
     */
    public const HTTP_RESPONSE_SIZE = 'http.response.size';

    /**
     * [HTTP response status code](https://tools.ietf.org/html/rfc7231#section-6).
     *
     * @stable
     */
    public const HTTP_RESPONSE_STATUS_CODE = 'http.response.status_code';

    /**
     * Deprecated, use `http.response.header.content-length` instead.
     *
     * @experimental
     * @deprecated Replaced by `http.response.header.content-length`.
     */
    public const HTTP_RESPONSE_CONTENT_LENGTH = 'http.response_content_length';

    /**
     * Deprecated, use `http.response.body.size` instead.
     *
     * @experimental
     * @deprecated Replaced by `http.response.body.size`.
     */
    public const HTTP_RESPONSE_CONTENT_LENGTH_UNCOMPRESSED = 'http.response_content_length_uncompressed';

    /**
     * The matched route template for the request. This MUST be low-cardinality and include all static path segments, with dynamic path segments represented with placeholders.
     *
     * MUST NOT be populated when this is not supported by the HTTP server framework as the route attribute should have low-cardinality and the URI path can NOT substitute it.
     * SHOULD include the [application root](/docs/http/http-spans.md#http-server-definitions) if there is one.
     *
     * A static path segment is a part of the route template with a fixed, low-cardinality value. This includes literal strings like `/users/` and placeholders that
     * are constrained to a finite, predefined set of values, e.g. `{controller}` or `{action}`.
     *
     * A dynamic path segment is a placeholder for a value that can have high cardinality and is not constrained to a predefined list like static path segments.
     *
     * Instrumentations SHOULD use routing information provided by the corresponding web framework. They SHOULD pick the most precise source of routing information and MAY
     * support custom route formatting. Instrumentations SHOULD document the format and the API used to obtain the route string.
     *
     * @stable
     */
    public const HTTP_ROUTE = 'http.route';

    /**
     * Deprecated, use `url.scheme` instead.
     *
     * @experimental
     * @deprecated Replaced by `url.scheme`.
     */
    public const HTTP_SCHEME = 'http.scheme';

    /**
     * Deprecated, use `server.address` instead.
     *
     * @experimental
     * @deprecated Replaced by `server.address`.
     */
    public const HTTP_SERVER_NAME = 'http.server_name';

    /**
     * Deprecated, use `http.response.status_code` instead.
     *
     * @experimental
     * @deprecated Replaced by `http.response.status_code`.
     */
    public const HTTP_STATUS_CODE = 'http.status_code';

    /**
     * Deprecated, use `url.path` and `url.query` instead.
     *
     * @experimental
     * @deprecated Split to `url.path` and `url.query`.
     */
    public const HTTP_TARGET = 'http.target';

    /**
     * Deprecated, use `url.full` instead.
     *
     * @experimental
     * @deprecated Replaced by `url.full`.
     */
    public const HTTP_URL = 'http.url';

    /**
     * Deprecated, use `user_agent.original` instead.
     *
     * @experimental
     * @deprecated Replaced by `user_agent.original`.
     */
    public const HTTP_USER_AGENT = 'http.user_agent';

}
