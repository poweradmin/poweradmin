<?php

namespace Poweradmin\Tests\Unit\Infrastructure\Api;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Error\ApiErrorException;
use Poweradmin\Infrastructure\Api\HttpClient;
use ReflectionClass;
use ReflectionMethod;

/**
 * Tests for HttpClient error handling improvements
 *
 * These tests verify that:
 * 1. HTTP error responses (4xx, 5xx) are handled before JSON parsing
 * 2. Plain text error responses (e.g., "Not Found") don't cause JSON parse errors
 * 3. 404 errors are not logged (they're expected in normal operation)
 * 4. User-friendly error messages are generated for common HTTP errors
 */
class HttpClientTest extends TestCase
{
    private HttpClient $httpClient;

    protected function setUp(): void
    {
        // Create HttpClient with dummy values (we won't make real HTTP calls)
        $this->httpClient = new HttpClient('http://localhost:8081', 'test-api-key');
    }

    /**
     * Test that getHttpErrorMessage returns user-friendly messages for common HTTP errors
     */
    public function testGetHttpErrorMessageReturnsUserFriendlyMessages(): void
    {
        $method = $this->getPrivateMethod('getHttpErrorMessage');

        // Test 404 with JSON error response
        $result = $method->invoke($this->httpClient, 404, ['error' => 'Zone not found'], true);
        $this->assertStringContainsString('404', $result);
        $this->assertStringContainsString('Zone not found', $result);

        // Test 404 with raw text response (like PowerDNS "Not Found")
        $result = $method->invoke($this->httpClient, 404, ['raw_response' => 'Not Found'], true);
        $this->assertStringContainsString('404', $result);
        $this->assertStringContainsString('Not Found', $result);

        // Test 401 unauthorized
        $result = $method->invoke($this->httpClient, 401, [], true);
        $this->assertStringContainsString('401', $result);
        $this->assertStringContainsString('Unauthorized', $result);

        // Test 403 forbidden
        $result = $method->invoke($this->httpClient, 403, [], true);
        $this->assertStringContainsString('403', $result);
        $this->assertStringContainsString('Forbidden', $result);

        // Test 500 internal server error
        $result = $method->invoke($this->httpClient, 500, ['error' => 'Database error'], true);
        $this->assertStringContainsString('500', $result);
        $this->assertStringContainsString('Database error', $result);
    }

    /**
     * Test that getHttpErrorMessage hides details when displayErrors is false
     */
    public function testGetHttpErrorMessageHidesDetailsWhenDisplayErrorsFalse(): void
    {
        $method = $this->getPrivateMethod('getHttpErrorMessage');

        // With displayErrors = false, should return generic message
        $result = $method->invoke($this->httpClient, 404, ['error' => 'Zone not found'], false);
        $this->assertEquals('An API request failed', $result);
        $this->assertStringNotContainsString('Zone not found', $result);

        // Same for 500 errors
        $result = $method->invoke($this->httpClient, 500, ['error' => 'Sensitive error details'], false);
        $this->assertEquals('An API request failed', $result);
        $this->assertStringNotContainsString('Sensitive', $result);
    }

    /**
     * Test that getHttpErrorMessage handles raw responses correctly
     */
    public function testGetHttpErrorMessageHandlesRawResponses(): void
    {
        $method = $this->getPrivateMethod('getHttpErrorMessage');

        // PowerDNS returns plain "Not Found" for 404
        $result = $method->invoke($this->httpClient, 404, ['raw_response' => 'Not Found'], true);
        $this->assertStringContainsString('HTTP Error 404', $result);
        $this->assertStringContainsString('Not Found', $result);

        // PowerDNS returns plain "Internal Server Error" for 500
        $result = $method->invoke($this->httpClient, 500, ['raw_response' => 'Internal Server Error'], true);
        $this->assertStringContainsString('HTTP Error 500', $result);
        $this->assertStringContainsString('Internal Server Error', $result);
    }

    /**
     * Test that getHttpErrorMessage prioritizes JSON error over raw response
     */
    public function testGetHttpErrorMessagePrioritizesJsonError(): void
    {
        $method = $this->getPrivateMethod('getHttpErrorMessage');

        // When both error and raw_response are present, error takes priority
        $result = $method->invoke($this->httpClient, 404, [
            'error' => 'Zone example.com not found',
            'raw_response' => 'Not Found'
        ], true);
        $this->assertStringContainsString('Zone example.com not found', $result);
    }

    /**
     * Test that getHttpErrorMessage provides fallback messages for unknown error codes
     */
    public function testGetHttpErrorMessageHandlesUnknownErrorCodes(): void
    {
        $method = $this->getPrivateMethod('getHttpErrorMessage');

        // Test an uncommon error code (418 I'm a teapot)
        $result = $method->invoke($this->httpClient, 418, [], true);
        $this->assertStringContainsString('418', $result);
        $this->assertStringContainsString('Unknown error', $result);

        // Test 502 Bad Gateway (known code)
        $result = $method->invoke($this->httpClient, 502, [], true);
        $this->assertStringContainsString('502', $result);
        $this->assertStringContainsString('Bad Gateway', $result);
    }

    /**
     * 5xx responses should be classified as transient so a GET retry happens.
     */
    public function testIsTransientClassifies5xxAsRetryable(): void
    {
        $method = $this->getPrivateMethod('isTransient');

        foreach ([500, 502, 503, 504] as $code) {
            $ex = new \Poweradmin\Domain\Error\ApiErrorException('boom', $code);
            $this->assertTrue(
                $method->invoke($this->httpClient, $ex),
                "HTTP $code should be classified transient"
            );
        }
    }

    /**
     * 4xx responses should NOT be classified as transient - they are client
     * errors and retrying would not change the outcome.
     */
    public function testIsTransientClassifies4xxAsNonRetryable(): void
    {
        $method = $this->getPrivateMethod('isTransient');

        foreach ([400, 401, 403, 404, 405, 409] as $code) {
            $ex = new \Poweradmin\Domain\Error\ApiErrorException('boom', $code);
            $this->assertFalse(
                $method->invoke($this->httpClient, $ex),
                "HTTP $code should NOT be classified transient"
            );
        }
    }

    /**
     * Code-0 exceptions with connection markers in details should be transient
     * (covers stream_context failures before a response is received).
     */
    public function testIsTransientClassifiesNetworkFailuresAsRetryable(): void
    {
        $method = $this->getPrivateMethod('isTransient');

        $markers = [
            'Connection refused',
            'could not resolve host',
            'Network is unreachable',
        ];
        foreach ($markers as $err) {
            $ex = new \Poweradmin\Domain\Error\ApiErrorException('wrapped', 0, null, ['error' => $err]);
            $this->assertTrue(
                $method->invoke($this->httpClient, $ex),
                "Error message \"$err\" should be classified transient"
            );
        }

        // Unknown code-0 errors should NOT retry - could be anything.
        $ex = new \Poweradmin\Domain\Error\ApiErrorException('wrapped', 0, null, ['error' => 'some unrelated error']);
        $this->assertFalse($method->invoke($this->httpClient, $ex));
    }

    /**
     * PowerDNS keeps building an abandoned answer, so a retry after a timeout
     * doubles its memory (#1812).
     */
    public function testIsTransientDoesNotRetryTimeouts(): void
    {
        $method = $this->getPrivateMethod('isTransient');

        $flagged = new ApiErrorException('slow', 0, null, ['error' => 'Read timed out', HttpClient::DETAIL_TIMED_OUT => true]);
        $this->assertFalse($method->invoke($this->httpClient, $flagged));

        foreach (['operation timed out', 'Read timed out', 'Connection timed out'] as $err) {
            $ex = new ApiErrorException('wrapped', 0, null, ['error' => $err]);
            $this->assertFalse($method->invoke($this->httpClient, $ex), "\"$err\" must not be retried");
        }
    }

    /**
     * A listener that never accepts holds the request until the timeout with no header
     * sent, as PowerDNS does while it builds a huge zone (#1812).
     */
    public function testGetThatTimesOutBeforeAnyHeaderIsFlaggedAndNotRetried(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, $errstr);
        $address = stream_socket_get_name($server, false);
        $client = new HttpClient('http://' . $address, 'test-api-key', null, 1);

        $started = microtime(true);
        try {
            $client->makeRequest('GET', '/api/v1/servers/localhost/zones/example.com.');
            $this->fail('The request should have timed out');
        } catch (ApiErrorException $e) {
            $this->assertTrue($e->getDetail(HttpClient::DETAIL_TIMED_OUT));
            $this->assertTrue(HttpClient::isTimeoutOrOversize($e));
        } finally {
            $elapsed = microtime(true) - $started;
            $accepted = 0;
            stream_set_blocking($server, false);
            while (($conn = @stream_socket_accept($server, 0)) !== false) {
                $accepted++;
                fclose($conn);
            }
            fclose($server);
        }

        $this->assertSame(1, $accepted, 'A timed-out GET must not be sent again');
        $this->assertLessThan(2.0, $elapsed);
    }

    public function testIsTimeoutOrOversizeSeparatesTheTwoCapsFromOtherFailures(): void
    {
        $this->assertTrue(HttpClient::isTimeoutOrOversize(new ApiErrorException('x', 0, null, [HttpClient::DETAIL_TIMED_OUT => true])));
        $this->assertTrue(HttpClient::isTimeoutOrOversize(new ApiErrorException('x', 0, null, [HttpClient::DETAIL_TOO_LARGE => true])));
        $this->assertFalse(HttpClient::isTimeoutOrOversize(new ApiErrorException('x', 0, null, ['error' => 'Connection refused'])));
        $this->assertFalse(HttpClient::isTimeoutOrOversize(new ApiErrorException('x', 500)));
    }

    public function testDisplayErrorsFlagDecidesHowMuchOfTheFailureIsReported(): void
    {
        // A URL without a scheme is opened as a file path and fails without touching the network.
        $verbose = new HttpClient('nowhere/pdns-api-test', 'key', null, 10, true);
        $quiet = new HttpClient('nowhere/pdns-api-test', 'key', null, 10, false);

        try {
            $verbose->makeRequest('POST', '/servers');
            $this->fail('Expected the request to fail.');
        } catch (ApiErrorException $e) {
            $this->assertStringContainsString('nowhere/pdns-api-test', $e->getMessage());
        }

        try {
            $quiet->makeRequest('POST', '/servers');
            $this->fail('Expected the request to fail.');
        } catch (ApiErrorException $e) {
            $this->assertStringNotContainsString('nowhere/pdns-api-test', $e->getMessage());
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('responseHeaderProvider')]
    public function testGetResponseCodeReadsStatusLine(array $headers, ?int $expected): void
    {
        $method = $this->getPrivateMethod('getResponseCode');

        $this->assertSame($expected, $method->invoke($this->httpClient, $headers));
    }

    public static function responseHeaderProvider(): array
    {
        return [
            'ok' => [['HTTP/1.1 200 OK', 'Content-Type: application/json'], 200],
            'no content' => [['HTTP/1.1 204 No Content'], 204],
            'not found' => [['HTTP/1.1 404 Not Found'], 404],
            'no reason phrase' => [['HTTP/1.1 422'], 422],
            'redirect then final' => [['HTTP/1.1 301 Moved Permanently', 'Location: /x', 'HTTP/1.1 200 OK', 'Content-Length: 2'], 200],
            'empty' => [[], null],
            'garbage' => [['nonsense'], null],
        ];
    }

    /**
     * Helper method to access private methods for testing
     */
    private function getPrivateMethod(string $methodName): ReflectionMethod
    {
        $reflection = new ReflectionClass(HttpClient::class);
        $method = $reflection->getMethod($methodName);
        return $method;
    }
}
