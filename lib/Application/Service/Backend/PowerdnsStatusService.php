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

namespace Poweradmin\Application\Service\Backend;

use Exception;
use Poweradmin\Domain\Utility\IpHelper;
use Poweradmin\Infrastructure\Api\HttpClient;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Error\ApiErrorException;
use Poweradmin\Domain\Port\SessionInterface;
use Poweradmin\Infrastructure\Network\ProxyContext;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Reads server info and metrics from the PowerDNS API and probes secondary servers for the status page.
 */
class PowerdnsStatusService
{
    /** Bounds on the blocking autoprimary probes, which run serially on page load. */
    private const PROBE_PORT = 53;
    private const PROBE_TIMEOUT_SECONDS = 1;
    private const PROBE_BUDGET_SECONDS = 3.0;

    private PowerdnsApiClient $apiClient;
    private bool $apiEnabled;
    private string $apiUrl;
    private int $requestTimeout;
    private string $displayName;
    private string $serverName;
    private string $webserverUsername;
    private string $webserverPassword;
    private LoggerInterface $logger;

    public function __construct(ConfigurationInterface $config, SessionInterface $session, ?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?? new NullLogger();
        $this->apiUrl = $config->get('pdns_api', 'url', '');
        $this->displayName = $this->sanitizeDisplayName($config->get('pdns_api', 'display_name', 'PowerDNS'));
        $this->serverName = $config->get('pdns_api', 'server_name', 'localhost');
        $this->webserverUsername = $config->get('pdns_api', 'webserver_username', '');
        $this->webserverPassword = $config->get('pdns_api', 'webserver_password', '');
        $this->requestTimeout = (int)$config->get('pdns_api', 'timeout', 10);

        // The factory returns null on missing url/key, which is exactly the
        // condition that leaves this service disabled.
        $apiClient = DnsBackendProviderFactory::createApiClient($config, $session, $this->logger);
        $this->apiEnabled = $apiClient !== null;

        if ($apiClient !== null) {
            $this->apiClient = $apiClient;
        }
    }

    public function isApiEnabled(): bool
    {
        return $this->apiEnabled;
    }

    /**
     * Server info and the PowerDNS API statistics, without the Prometheus endpoint.
     */
    public function getServerStatus(): array
    {
        return $this->collectServerStatus(false);
    }

    /**
     * Server status plus a description per metric, taken from the Prometheus endpoint's
     * HELP lines, for the status page tooltips.
     */
    public function getDetailedServerStatus(): array
    {
        return $this->collectServerStatus(true);
    }

    private function collectServerStatus(bool $includeMetricInfo): array
    {
        if (!$this->apiEnabled) {
            return [
                'error' => 'PowerDNS API is not configured',
                'configured' => false,
                'running' => false
            ];
        }

        try {
            // Get server info first (for version and daemon_type)
            $serverInfo = $this->apiClient->getServerInfo();

            // Get statistics metrics
            $metrics = [];
            $metricInfo = [];
            try {
                // Try to get metrics from the PowerDNS API
                $metricsData = $this->apiClient->getMetrics();

                // Process metrics data from the API
                if (!empty($metricsData)) {
                    foreach ($metricsData as $metric) {
                        // An odd entry from the API is dropped; the page and API read these as strings and numbers
                        if (is_array($metric) && isset($metric['name'], $metric['value']) && is_string($metric['name']) && (is_scalar($metric['value']) || is_array($metric['value']))) {
                            $metrics[$metric['name']] = $metric['value'];
                        }
                    }
                }

                // The Prometheus values duplicate the statistics above; only its HELP text is used
                if ($includeMetricInfo && !empty($this->apiUrl)) {
                    $metricsUrl = $this->buildMetricsUrl();

                    // URL validation happens inside fetchMetricsWithAuth()
                    $rawMetrics = $this->fetchMetricsWithAuth($metricsUrl);
                    if ($rawMetrics !== false) {
                        $metricInfo = $this->getMetricInfo($rawMetrics);
                    } else {
                        // Log failure to fetch Prometheus metrics (may require Basic Auth)
                        $message = 'Failed to fetch Prometheus metrics from {url}. If PowerDNS webserver-password is enabled, '
                            . 'configure pdns_api.webserver_username and pdns_api.webserver_password in settings.';
                        $this->logger->warning($message, ['url' => $metricsUrl]);
                    }
                }
            } catch (Exception $e) {
                // Metrics endpoint might not be available, continue without metrics
            }

            // Prepare metric categories for UI display
            $metricCategories = $this->categorizeMetrics($metrics);

            // Verify that PDNS server is running
            $pdnsServerRunning = !empty($serverInfo);

            // Extract essential information
            $status = [
                'running' => $pdnsServerRunning,
                'daemon_type' => $serverInfo['daemon_type'] ?? 'unknown',
                'version' => $serverInfo['version'] ?? 'unknown',
                'configured' => true,
                'display_name' => $this->displayName,
                'server_name' => $this->serverName,
                'id' => $serverInfo['id'] ?? $this->serverName,
                'metrics' => $metrics,
                'metric_categories' => $metricCategories,
                'security_status' => $pdnsServerRunning ? self::securityStatus($metrics) : null
            ];

            // Add Prometheus metric info if available
            if (!empty($metricInfo)) {
                $status['metric_info'] = $metricInfo;
            }

            // Use uptime from metrics if available
            if (isset($metrics['uptime'])) {
                $uptimeSeconds = (int)$metrics['uptime'];
                $status['uptime'] = $this->formatUptime($uptimeSeconds);
                $status['uptime_seconds'] = $uptimeSeconds;
                $status['formatted_uptime'] = $this->formatUptimeHuman($uptimeSeconds);
            }

            return $status;
        } catch (ApiErrorException $e) {
            return [
                'error' => $e->getMessage(),
                'running' => false,
                'configured' => true,
                'server_name' => $this->serverName
            ];
        } catch (Exception $e) {
            return [
                'error' => 'An unexpected error occurred: ' . $e->getMessage(),
                'running' => false,
                'configured' => true,
                'server_name' => $this->serverName
            ];
        }
    }

    /**
     * The upgrade level from PowerDNS's own security polling: 2 (recommended), 3 (mandatory),
     * or null when there is nothing to warn about (1 = OK, 0 = no data).
     */
    private static function securityStatus(array $metrics): ?int
    {
        return match ($metrics['security-status'] ?? null) {
            '2', 2 => 2,
            '3', 3 => 3,
            default => null,
        };
    }

    public function checkSlaveServerStatus(array $slaveServers): array
    {
        $results = [];

        if (!$this->apiEnabled || empty($slaveServers)) {
            return $results;
        }

        $deadline = microtime(true) + self::PROBE_BUDGET_SECONDS;

        foreach ($slaveServers as $server) {
            $results[$server] = ['ip' => $server, 'status' => 'skipped', 'lastChecked' => ''];

            // Probing is serial and blocking, so stop once the budget is spent;
            // unreachable autoprimaries would otherwise stall the page.
            if (microtime(true) >= $deadline) {
                continue;
            }

            $error = $this->probeHost($server);
            $results[$server]['lastChecked'] = date('Y-m-d H:i:s');

            if ($error === null) {
                $results[$server]['status'] = 'ok';
                continue;
            }

            $results[$server]['status'] = 'unreachable';
            $results[$server]['error'] = sprintf(_('Cannot connect to DNS port: %s'), $error);
        }

        return $results;
    }

    /**
     * An autoprimary has to serve AXFR, which is TCP-only, so a TCP connect is a
     * fair liveness proxy here even though it would not be for a resolver.
     *
     * @return string|null The connection error, or null when the host answered.
     */
    protected function probeHost(string $host): ?string
    {
        $errno = 0;
        $errstr = '';
        $connection = @fsockopen(IpHelper::socketHost($host), self::PROBE_PORT, $errno, $errstr, self::PROBE_TIMEOUT_SECONDS);

        if ($connection === false) {
            return $errstr;
        }

        fclose($connection);
        return null;
    }


    private function formatUptime(int $uptimeSeconds): string
    {
        $days = floor($uptimeSeconds / 86400);
        $hours = floor(($uptimeSeconds % 86400) / 3600);
        $minutes = floor(($uptimeSeconds % 3600) / 60);
        $seconds = $uptimeSeconds % 60;

        $uptime = '';
        if ($days > 0) {
            $uptime .= "$days days, ";
        }

        return $uptime . sprintf('%02d:%02d:%02d', $hours, $minutes, $seconds);
    }

    /**
     * Format uptime in a human-readable format
     *
     * @param int $uptimeSeconds Uptime in seconds
     * @return string Formatted uptime (e.g. "5d 3h 45m" or "12h 30m" or "5m")
     */
    private function formatUptimeHuman(int $uptimeSeconds): string
    {
        $days = floor($uptimeSeconds / 86400);
        $hours = floor(($uptimeSeconds % 86400) / 3600);
        $minutes = floor(($uptimeSeconds % 3600) / 60);

        // Format based on the largest unit available
        if ($days > 0) {
            return sprintf('%dd %dh %dm', $days, $hours, $minutes);
        } elseif ($hours > 0) {
            return sprintf('%dh %dm', $hours, $minutes);
        } else {
            return sprintf('%dm', $minutes);
        }
    }

    /**
     * Extract metric metadata (description and type) from Prometheus metrics, keyed by the
     * statistics name (pdns_auth_udp_queries becomes udp-queries)
     *
     * @param string $rawMetricsText Raw Prometheus metrics text
     * @return array Metric info as name => [description, type]
     */
    private function getMetricInfo(string $rawMetricsText): array
    {
        $metricInfo = [];
        $lines = explode("\n", $rawMetricsText);

        foreach ($lines as $line) {
            // Extract HELP lines
            if (preg_match('/^# HELP ([a-zA-Z0-9_]+) (.+)$/', $line, $matches)) {
                $metricName = self::statisticName($matches[1]);
                $description = $matches[2];
                if (!isset($metricInfo[$metricName])) {
                    $metricInfo[$metricName] = ['description' => '', 'type' => ''];
                }
                $metricInfo[$metricName]['description'] = $description;
            }

            // Extract TYPE lines
            if (preg_match('/^# TYPE ([a-zA-Z0-9_]+) (.+)$/', $line, $matches)) {
                $metricName = self::statisticName($matches[1]);
                $type = $matches[2];
                if (!isset($metricInfo[$metricName])) {
                    $metricInfo[$metricName] = ['description' => '', 'type' => ''];
                }
                $metricInfo[$metricName]['type'] = $type;
            }
        }

        return $metricInfo;
    }

    /**
     * PowerDNS 5.2 renamed each latency average to "<name>-ewma" and reuses the bare name for a
     * histogram, reported as "<name>_0_1" ... "<name>_count". Returns those bare names.
     *
     * @return array<string, true>
     */
    private static function histogramStems(array $metrics): array
    {
        $stems = [];
        foreach (array_keys($metrics) as $name) {
            if (is_string($name) && str_ends_with($name, '-ewma')) {
                $stems[substr($name, 0, -5)] = true;
            }
        }

        return $stems;
    }

    /**
     * @param array<string, true> $stems
     */
    private static function isHistogramBucket(string $name, array $stems): bool
    {
        // The suffixes PowerDNS writes, including its "5_10" without a leading underscore
        foreach (['_0_1', '_1_5', '5_10', '_10_50', '_50_100', '_100_1000', '_above_1000', '_sum', '_count'] as $suffix) {
            if (str_ends_with($name, $suffix) && isset($stems[substr($name, 0, -strlen($suffix))])) {
                return true;
            }
        }

        return false;
    }

    private static function statisticName(string $prometheusName): string
    {
        return str_replace('_', '-', (string)preg_replace('/^pdns_auth_/', '', $prometheusName));
    }

    /**
     * Categorize metrics for UI display
     *
     * @param array $metrics Metrics data
     * @return array Categorized metrics
     */
    private function categorizeMetrics(array $metrics): array
    {
        $categories = [
            'performance' => [
                'title' => _('Performance'),
                'metrics' => [],
                'color' => 'success'
            ],
            'queries' => [
                'title' => _('Query Statistics'),
                'metrics' => [],
                'color' => 'primary'
            ],
            'cache' => [
                'title' => _('Cache'),
                'metrics' => [],
                'color' => 'info'
            ],
            'dnssec' => [
                'title' => _('DNSSEC'),
                'metrics' => [],
                'color' => 'secondary'
            ],
            'errors' => [
                'title' => _('Errors'),
                'metrics' => [],
                'color' => 'warning'
            ],
            'other' => [
                'title' => _('Other Metrics'),
                'metrics' => [],
                'color' => 'light'
            ]
        ];

        $histogramStems = self::histogramStems($metrics);

        // Categorization rules based on metric name prefixes
        foreach ($metrics as $name => $value) {
            if (self::isHistogramBucket((string)$name, $histogramStems)) {
                continue;
            }
            // Skip array values or convert them to string representation
            if (is_array($value)) {
                // For now, skip array values as they're causing issues
                continue;
            }

            // Cast numeric strings to actual numbers (handles integers, floats, and scientific notation)
            if (is_string($value) && is_numeric($value)) {
                // Scientific notation (e.g., 1e-05) or decimal point requires float casting
                $value = (str_contains($value, '.') || stripos($value, 'e') !== false)
                    ? (float)$value
                    : (int)$value;
            }

            // Skip empty or invalid values
            if (empty($name)) {
                continue;
            }

            if (
                stripos($name, 'latency') !== false ||
                stripos($name, 'uptime') !== false ||
                stripos($name, 'msec') !== false
            ) {
                $categories['performance']['metrics'][$name] = $value;
            } elseif (
                stripos($name, 'cache') !== false ||
                      stripos($name, 'hit') !== false ||
                      stripos($name, 'miss') !== false
            ) {
                $categories['cache']['metrics'][$name] = $value;
            } elseif (
                stripos($name, 'dnssec') !== false ||
                      stripos($name, 'security') !== false ||
                      stripos($name, 'crypto') !== false
            ) {
                $categories['dnssec']['metrics'][$name] = $value;
            } elseif (
                stripos($name, 'query') !== false ||
                      stripos($name, 'answer') !== false ||
                      stripos($name, 'request') !== false ||
                      stripos($name, 'response') !== false ||
                      stripos($name, 'udp') !== false ||
                      stripos($name, 'tcp') !== false
            ) {
                $categories['queries']['metrics'][$name] = $value;
            } elseif (
                stripos($name, 'error') !== false ||
                      stripos($name, 'fail') !== false ||
                      stripos($name, 'corrupt') !== false ||
                      stripos($name, 'timeout') !== false ||
                      stripos($name, 'servfail') !== false
            ) {
                $categories['errors']['metrics'][$name] = $value;
            } else {
                $categories['other']['metrics'][$name] = $value;
            }
        }

        // Remove empty categories
        foreach ($categories as $key => $category) {
            if (empty($category['metrics'])) {
                unset($categories[$key]);
            }
        }

        return $categories;
    }

    /**
     * Validates URL to prevent SSRF and path traversal attacks
     * Only allows fetching from the same host/port as the configured PowerDNS API
     *
     * @param string $url The URL to validate
     * @return bool True if URL is safe to fetch
     */
    private function isValidMetricsUrl(string $url): bool
    {
        // The only legitimate target is the one buildMetricsUrl() derives from the
        // configured API base. Everything below stays as defence in depth.
        if ($url !== $this->buildMetricsUrl()) {
            $this->logger->warning('PowerdnsStatusService: URL is not the configured metrics endpoint');
            return false;
        }

        // Validate URL format
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            $this->logger->warning('PowerdnsStatusService: Invalid URL format');
            return false;
        }

        $parsedUrl = parse_url($url);

        // Ensure scheme is http or https only (prevent file://, ftp://, gopher://, etc.)
        if (!isset($parsedUrl['scheme']) || !in_array($parsedUrl['scheme'], ['http', 'https'], true)) {
            $this->logger->warning('PowerdnsStatusService: Invalid URL scheme, only http/https allowed');
            return false;
        }

        // Ensure host is present
        if (!isset($parsedUrl['host']) || empty($parsedUrl['host'])) {
            $this->logger->warning('PowerdnsStatusService: Missing URL host');
            return false;
        }

        // Validate that the URL is from the same host as configured API URL (Option 2)
        if (empty($this->apiUrl)) {
            $this->logger->warning('PowerdnsStatusService: API URL not configured');
            return false;
        }

        $apiParsedUrl = parse_url($this->apiUrl);
        if (!isset($apiParsedUrl['host'])) {
            $this->logger->warning('PowerdnsStatusService: Invalid API URL configuration');
            return false;
        }

        // Enforce same host - prevent requests to arbitrary internal services
        if (strtolower($parsedUrl['host']) !== strtolower($apiParsedUrl['host'])) {
            $this->logger->warning('PowerdnsStatusService: URL host mismatch with configured API URL');
            return false;
        }

        return true;
    }

    /**
     * Sanitize display name and provide fallback to default value
     *
     * @param mixed $displayName The display name from configuration
     * @return string Sanitized display name
     */
    private function sanitizeDisplayName($displayName): string
    {
        // Handle null, false, or non-string values
        if (!is_string($displayName)) {
            return 'PowerDNS';
        }

        // Trim whitespace
        $displayName = trim($displayName);

        // Fallback to default if empty
        if (empty($displayName)) {
            return 'PowerDNS';
        }

        // Limit length to prevent UI issues
        if (strlen($displayName) > 50) {
            $displayName = substr($displayName, 0, 47) . '...';
        }

        return $displayName;
    }

    /**
     * Fetch metrics from URL with optional Basic Authentication
     * Validates URL to prevent SSRF and path traversal attacks
     *
     * @param string $url The metrics URL to fetch
     * @return string|false The metrics content or false on failure
     */
    protected function fetchMetricsWithAuth(string $url): string|false
    {
        // Validate URL before fetching to prevent SSRF and path traversal
        if (!$this->isValidMetricsUrl($url)) {
            $this->logger->warning('PowerdnsStatusService: Blocked unsafe URL fetch attempt');
            return false;
        }

        // Without an explicit timeout this falls back to default_socket_timeout,
        // typically 60s, which stalls the page when the metrics port is firewalled.
        $options = ['http' => ['method' => 'GET', 'timeout' => $this->requestTimeout, 'follow_location' => 0]];

        // PowerDNS webserver-password has no matching username, so the password
        // alone is enough to warrant sending credentials.
        if (!empty($this->webserverPassword)) {
            $auth = base64_encode($this->webserverUsername . ':' . $this->webserverPassword);
            $options['http']['header'] = "Authorization: Basic $auth";
        }

        $options = ProxyContext::applyTo($options, $url);

        // fopen + wrapper_data instead of $http_response_header, which PHP 8.5 deprecates
        $stream = @fopen($url, 'r', false, stream_context_create($options));
        if ($stream === false) {
            return false;
        }
        $body = false;
        $meta = [];
        try {
            $body = @stream_get_contents($stream, $this->maxMetricsBytes() + 1);
            $meta = stream_get_meta_data($stream);
        } finally {
            fclose($stream);
        }

        // The Basic credentials must not travel to a Location target
        $headers = is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [];
        $status = isset($headers[0]) && is_string($headers[0]) && preg_match('/^HTTP\/\S+\s+(\d{3})/', $headers[0], $match) ? (int) $match[1] : 0;
        if ($status >= 300 && $status < 400) {
            $this->logger->error('PowerdnsStatusService: metrics endpoint answered with HTTP {code}; redirects are refused', ['code' => $status]);
            return false;
        }

        if (is_string($body) && strlen($body) > $this->maxMetricsBytes()) {
            $this->logger->warning('PowerdnsStatusService: metrics response is larger than {max} bytes and was ignored', ['max' => $this->maxMetricsBytes()]);
            return false;
        }

        return $body;
    }

    /** Largest Prometheus text read into memory; a real PowerDNS page is a few hundred KiB. */
    protected function maxMetricsBytes(): int
    {
        return HttpClient::MAX_RESPONSE_BYTES;
    }

    /**
     * pdns_api.url is the PowerDNS webserver root, so appending to it preserves the
     * scheme, an implicit port and any reverse-proxy path prefix.
     */
    private function buildMetricsUrl(): string
    {
        return rtrim($this->apiUrl, '/') . '/metrics';
    }
}
