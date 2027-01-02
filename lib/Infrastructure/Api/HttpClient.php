<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2026 Poweradmin Development Team
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace Poweradmin\Infrastructure\Api;

use Poweradmin\Infrastructure\Telemetry\RequestTelemetry;
use Poweradmin\Domain\Error\ApiErrorException;
use Poweradmin\Infrastructure\Network\ProxyContext;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Sends JSON requests to the PowerDNS HTTP API with X-API-Key, retrying GETs once on transient failures.
 */
class HttpClient
{
    /** Largest PowerDNS answer read into memory; a real zone list or RRset stays far below it. */
    public const MAX_RESPONSE_BYTES = 64 * 1024 * 1024;

    /** Detail set on an ApiErrorException when the request ran into the timeout */
    public const DETAIL_TIMED_OUT = 'timed_out';

    /** Detail set on an ApiErrorException when the answer exceeded the size cap */
    public const DETAIL_TOO_LARGE = 'too_large';

    private string $apiUrl;
    private string $apiKey;
    private int $timeout;
    private LoggerInterface $logger;
    private bool $displayErrors;
    private int $maxResponseBytes;

    /**
     * @param bool $displayErrors Whether error messages carry the upstream detail (misc.display_errors)
     */
    public function __construct(string $baseEndpoint, string $apiKey, ?LoggerInterface $logger = null, int $timeout = 10, bool $displayErrors = false, int $maxResponseBytes = self::MAX_RESPONSE_BYTES)
    {
        $this->maxResponseBytes = max(1, $maxResponseBytes);
        $this->apiUrl = rtrim($baseEndpoint, '/');
        $this->apiKey = $apiKey;
        $this->timeout = $timeout > 0 ? $timeout : 10;
        $this->logger = $logger ?? new NullLogger();
        $this->displayErrors = $displayErrors;
    }

    public function getTimeout(): int
    {
        return $this->timeout;
    }

    /**
     * Whether a failed request was cut short by the timeout or the size cap, which is
     * what a zone too large for the API looks like.
     */
    public static function isTimeoutOrOversize(ApiErrorException $e): bool
    {
        return $e->getDetail(self::DETAIL_TIMED_OUT) === true || $e->getDetail(self::DETAIL_TOO_LARGE) === true;
    }

    public function makeRequest(string $method, string $endpoint, array $data = []): array
    {
        $telemetry = RequestTelemetry::current();
        $span = $telemetry?->beginPowerDns($method);
        if ($telemetry === null || $span === null) {
            return $this->sendRequest($method, $endpoint, $data, '');
        }

        $failed = true;
        try {
            $result = $this->sendRequest($method, $endpoint, $data, $telemetry->traceparent($span));
            $failed = false;
            return $result;
        } finally {
            $telemetry->endPowerDns($span, $failed);
        }
    }

    private function sendRequest(string $method, string $endpoint, array $data, string $traceparent): array
    {
        $url = $this->apiUrl . $endpoint;
        $options = [
            'http' => [
                'header' => "Content-type: application/json\r\n" .
                    "X-API-Key: $this->apiKey\r\n",
                'method' => strtoupper($method),
                'ignore_errors' => true,
                'follow_location' => 0,
                'timeout' => $this->timeout,
            ]
        ];

        if ($traceparent !== '') {
            $options['http']['header'] .= "traceparent: $traceparent\r\n";
        }
        if (!empty($data)) {
            $options['http']['content'] = json_encode($data);
        }

        // GETs retry once on 5xx or a refused connection, never on a timeout: PowerDNS keeps
        // building the abandoned answer. Other methods never retry, to avoid duplicate writes.
        $maxAttempts = strtoupper($method) === 'GET' ? 2 : 1;
        for ($attempt = 1;; $attempt++) {
            try {
                return $this->performSingleRequest($url, $method, $options);
            } catch (ApiErrorException $e) {
                if ($attempt < $maxAttempts && $this->isTransient($e)) {
                    $this->logger->debug('Transient API error on attempt {attempt}/{max}, retrying: {error}', [
                        'attempt' => $attempt,
                        'max' => $maxAttempts,
                        'error' => $e->getMessage(),
                    ]);
                    usleep(200000); // 200ms
                    continue;
                }
                throw $e;
            }
        }
    }

    private function isTransient(ApiErrorException $e): bool
    {
        $code = $e->getCode();
        if (in_array($code, [500, 502, 503, 504], true)) {
            return true;
        }
        if ($code === 0) {
            if ($e->getDetail(self::DETAIL_TIMED_OUT) === true) {
                return false;
            }
            $marker = strtolower((string) $e->getDetail('error', $e->getMessage()));
            foreach (['connection refused', 'could not resolve', 'network is unreachable', 'unreachable'] as $needle) {
                if (strpos($marker, $needle) !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    private function performSingleRequest(string $url, string $method, array $options): array
    {
        $started = microtime(true);
        try {
            $context = stream_context_create(ProxyContext::applyTo($options, $url));
            // fopen + wrapper_data instead of file_get_contents + $http_response_header, which PHP 8.5 deprecates
            $stream = @fopen($url, 'r', false, $context);
            $response = false;
            $responseHeaders = [];
            $readTimedOut = false;
            if ($stream !== false) {
                try {
                    // One byte past the cap is enough to tell an oversized body from one that just fits
                    $response = @stream_get_contents($stream, $this->maxResponseBytes + 1);
                    $meta = stream_get_meta_data($stream);
                    $responseHeaders = is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [];
                    $readTimedOut = !empty($meta['timed_out']);
                } finally {
                    fclose($stream);
                }
            }

            if (is_string($response) && strlen($response) > $this->maxResponseBytes) {
                $errorMessage = 'The PowerDNS API response is larger than the supported size';
                $errorDetails = ['url' => $url, 'method' => $method, 'error' => 'Response too large', self::DETAIL_TOO_LARGE => true];
                $this->logApiError($errorMessage, $errorDetails);
                throw new ApiErrorException($errorMessage, 0, null, $errorDetails);
            }

            // A read timeout leaves a partial body; treat it as a failed request, not a bad payload
            if ($readTimedOut) {
                $response = false;
            }

            if ($response === false) {
                $error = error_get_last();
                // PowerDNS sends no header until the body is built, so a timeout there
                // surfaces as a failed open that took the whole timeout
                $timedOut = $readTimedOut || ($stream === false && microtime(true) - $started >= $this->timeout * 0.9);
                $errorDetails = [
                    'url' => $url,
                    'method' => $method,
                    'error' => $timedOut ? 'Read timed out' : ($error['message'] ?? 'Unknown error'),
                    'code' => $timedOut ? 0 : ($error['type'] ?? 0)
                ];
                if ($timedOut) {
                    $errorDetails[self::DETAIL_TIMED_OUT] = true;
                }

                // Detect common misconfigurations and provide helpful error messages
                $errorMessage = $this->getHelpfulErrorMessage($errorDetails['error'], $url, $this->displayErrors);

                $this->logApiError($errorMessage, $errorDetails);
                throw new ApiErrorException($errorMessage, 0, null, $errorDetails);
            }

            $responseCode = $this->getResponseCode($responseHeaders);

            // The key must not travel to a Location target, and the wrapper would turn a PUT into a GET
            if ($responseCode !== null && $responseCode >= 300 && $responseCode < 400) {
                $errorMessage = sprintf('The PowerDNS API answered with HTTP %d. Redirects are refused; set the API URL to the address it redirects to.', $responseCode);
                $errorDetails = ['url' => $url, 'method' => $method, 'http_code' => $responseCode, 'error' => 'Redirect refused'];
                $this->logApiError($errorMessage, $errorDetails);
                throw new ApiErrorException($errorMessage, 0, null, $errorDetails);
            }

            // For 204 No Content responses, don't try to parse JSON
            if ($responseCode === 204) {
                $responseData = []; // Empty array for 204 No Content
            } else {
                $responseData = json_decode($response, true);
                $jsonError = json_last_error();

                // Handle HTTP error responses (4xx, 5xx) before strict JSON validation
                // PowerDNS may return plain text errors (e.g., "Not Found" for 404)
                if ($responseCode >= 400) {
                    // For error responses, use parsed JSON if available, otherwise use raw response
                    $errorResponse = ($jsonError === JSON_ERROR_NONE && $responseData !== null)
                        ? $responseData
                        : ['raw_response' => substr($response, 0, 255)];

                    $errorDetails = [
                        'url' => $url,
                        'method' => $method,
                        'http_code' => $responseCode,
                        'response' => $errorResponse
                    ];

                    $this->logger->debug('HTTP error {code} for {method} {url}', [
                        'code' => $responseCode, 'method' => $method, 'url' => $url,
                        'response_body' => substr($response, 0, 500),
                    ]);

                    // Provide user-friendly messages for common HTTP errors
                    $errorMessage = $this->getHttpErrorMessage($responseCode, $errorResponse, $this->displayErrors);

                    // Don't log 404 errors as they are often expected (e.g., checking if zone exists)
                    if ($responseCode !== 404) {
                        $this->logApiError($errorMessage, $errorDetails);
                    }
                    throw new ApiErrorException($errorMessage, $responseCode, null, $errorDetails);
                }

                // For success responses, require valid JSON
                if ($jsonError !== JSON_ERROR_NONE && !empty($response)) {
                    $errorMessage = 'Invalid JSON response from API';
                    $errorDetails = [
                        'url' => $url,
                        'method' => $method,
                        'response' => substr($response, 0, 255), // Limit response size for logging
                        'json_error' => json_last_error_msg()
                    ];

                    $this->logApiError($errorMessage, $errorDetails);
                    throw new ApiErrorException($errorMessage, 0, null, $errorDetails);
                }
            }

            return [
                'responseCode' => $responseCode,
                'data' => $responseData
            ];
        } catch (ApiErrorException $e) {
            // Re-throw API exceptions
            throw $e;
        } catch (Throwable $e) {
            // Catch any other exceptions and convert to ApiErrorException
            $errorDetails = [
                'url' => $url,
                'method' => $method,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'code' => $e->getCode(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ];

            $errorMessage = $this->displayErrors
                ? sprintf('API request error: %s', $e->getMessage())
                : 'An unexpected error occurred when connecting to the API';

            $this->logApiError($errorMessage, $errorDetails);
            throw new ApiErrorException($errorMessage, 0, $e, $errorDetails);
        }
    }

    /**
     * Log API errors for debugging
     *
     * @param string $message Error message
     * @param array $details Additional error details for logging
     * @return void
     */
    private function logApiError(string $message, array $details = []): void
    {
        $this->logger->error('API Error: {message}', ['message' => $message, 'details' => $details]);
    }

    private function getResponseCode(array $headers): ?int
    {
        // The wrapper lists every redirect hop; the last status line is the final response
        $code = null;
        foreach ($headers as $header) {
            if (is_string($header) && preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match)) {
                $code = (int)$match[1];
            }
        }

        return $code;
    }

    /**
     * Generate user-friendly error messages for HTTP error responses
     *
     * @param int $responseCode HTTP response code
     * @param array $errorResponse Parsed error response or raw response
     * @param bool $displayErrors Whether to display detailed errors
     * @return string User-friendly error message
     */
    private function getHttpErrorMessage(int $responseCode, array $errorResponse, bool $displayErrors): string
    {
        // Try to get error message from JSON response
        $apiError = $errorResponse['error'] ?? null;

        // For raw text responses (e.g., "Not Found")
        $rawResponse = $errorResponse['raw_response'] ?? null;

        // Common HTTP error codes with user-friendly messages
        $httpErrors = [
            400 => 'Bad Request',
            401 => 'Unauthorized - check API key configuration',
            403 => 'Forbidden - API key may lack required permissions',
            404 => 'Resource not found',
            405 => 'Method not allowed',
            500 => 'Internal Server Error',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
        ];

        $statusText = $httpErrors[$responseCode] ?? 'Unknown error';

        if ($displayErrors) {
            if ($apiError) {
                return sprintf('HTTP Error %d: %s', $responseCode, $apiError);
            } elseif ($rawResponse) {
                return sprintf('HTTP Error %d: %s', $responseCode, $rawResponse);
            }
            return sprintf('HTTP Error %d: %s', $responseCode, $statusText);
        }

        return 'An API request failed';
    }

    /**
     * Generate helpful error messages for common misconfigurations
     *
     * @param string $originalError The original error message
     * @param string $url The URL that failed
     * @param bool $displayErrors Whether to display detailed errors
     * @return string Helpful error message
     */
    private function getHelpfulErrorMessage(string $originalError, string $url, bool $displayErrors): string
    {
        // Check for "No such file or directory" - indicates missing protocol prefix
        if (strpos($originalError, 'No such file or directory') !== false) {
            if ($displayErrors) {
                return sprintf(
                    'PowerDNS API connection failed: URL "%s" is being treated as a file path. ' .
                    'Make sure the API URL starts with http:// or https:// (e.g., http://127.0.0.1:8081). ' .
                    'Also verify the port number is correct (PowerDNS API typically runs on port 8081).',
                    $url
                );
            }
            return 'PowerDNS API configuration error: Invalid API URL format. Check that URL starts with http:// or https://';
        }

        // Check for connection refused
        if (strpos($originalError, 'Connection refused') !== false || strpos($originalError, 'Failed to connect') !== false) {
            if ($displayErrors) {
                return sprintf(
                    'PowerDNS API connection refused at "%s". ' .
                    'Please verify: (1) PowerDNS API is running, (2) API port is correct (typically 8081), ' .
                    '(3) Firewall allows the connection.',
                    $url
                );
            }
            return 'Cannot connect to PowerDNS API. Verify the API is running and accessible.';
        }

        // Check for timeout
        if (strpos($originalError, 'timed out') !== false || strpos($originalError, 'timeout') !== false) {
            if ($displayErrors) {
                return sprintf(
                    'PowerDNS API request timed out at "%s". ' .
                    'The API server may be slow to respond or unreachable.',
                    $url
                );
            }
            return 'PowerDNS API request timed out. Check API server availability.';
        }

        // Check for name resolution failures
        if (strpos($originalError, 'resolve') !== false || strpos($originalError, 'Name or service not known') !== false) {
            if ($displayErrors) {
                return sprintf(
                    'Cannot resolve hostname in PowerDNS API URL "%s". ' .
                    'Check that the hostname is correct and DNS is working.',
                    $url
                );
            }
            return 'Cannot resolve PowerDNS API hostname. Check the URL configuration.';
        }

        // Default error message
        return $displayErrors
            ? sprintf('API request failed: %s', $originalError)
            : 'An unknown API error occurred';
    }
}
