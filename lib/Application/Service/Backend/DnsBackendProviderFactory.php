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

use Poweradmin\Domain\Enum\DnsBackendKind;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Port\SessionInterface;
use Poweradmin\Infrastructure\Api\HttpClient;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Domain\Config\ConfigurationInterface;
use PDO;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use Poweradmin\Infrastructure\Session\ApiStatusService;
use Poweradmin\Infrastructure\Session\LargeZoneRegistry;
use Poweradmin\Infrastructure\Session\ZoneRecordCountCache;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Factory for creating DNS backend provider instances.
 *
 * Selects between SQL (direct database) and API (PowerDNS REST API)
 * backends based on configuration. Follows the same pattern as
 * DnssecProviderFactory.
 */
final class DnsBackendProviderFactory
{
    /**
     * Create a DNS backend provider instance.
     *
     * @param PDO $db Database connection
     * @param ConfigurationInterface $config Configuration object
     * @param SessionInterface $session The request's session, which holds the API outage banner state
     * @param LoggerInterface|null $logger PSR-3 logger
     * @return DnsBackendProviderInterface
     */
    public static function create(PDO $db, ConfigurationInterface $config, SessionInterface $session, ?LoggerInterface $logger = null): DnsBackendProviderInterface
    {
        $logger = $logger ?? new NullLogger();

        if (self::isApiBackend($config)) {
            $pdnsApiUrl = $config->get('pdns_api', 'url');
            $pdnsApiKey = $config->get('pdns_api', 'key');

            if (!$pdnsApiUrl || !$pdnsApiKey) {
                throw new \RuntimeException(
                    'dns.backend is set to "api" but pdns_api.url and/or pdns_api.key are not configured. '
                    . 'Set both values or change dns.backend to "sql".'
                );
            }

            $timeout = (int) $config->get('pdns_api', 'timeout', 10);
            $httpClient = new HttpClient(
                $pdnsApiUrl,
                $pdnsApiKey,
                $logger,
                $timeout,
                (bool) $config->get('misc', 'display_errors', false)
            );
            $serverNameFromConfig = $config->get('pdns_api', 'server_name');
            $serverName = $serverNameFromConfig ?: 'localhost';
            $apiStatus = new ApiStatusService($session);
            $apiClient = new PowerdnsApiClient($httpClient, $serverName, $apiStatus, $logger, null, new LargeZoneRegistry($session), new ZoneRecordCountCache($session));

            return new ApiDnsBackendProvider($apiClient, $db, $config, $apiStatus, $logger);
        }

        // The PowerDNS API, when configured, lets the SQL backend trigger NOTIFY and zone retrieval
        return new SqlDnsBackendProvider($db, $config, $logger, null, self::createApiClient($config, $session, $logger));
    }

    /**
     * Check whether the admin configured API mode.
     *
     * Mirrors the create() intent: returns true when dns.backend is 'api'.
     * Misconfiguration (missing url/key) is surfaced by create() as an
     * exception and by ConfigValidator as an error, not masked here.
     */
    public static function isApiBackend(ConfigurationInterface $config): bool
    {
        return DnsBackendKind::fromConfig($config)->isApi();
    }

    public static function createApiClient(
        ConfigurationInterface $config,
        SessionInterface $session,
        ?LoggerInterface $logger = null,
        ?int $timeout = null
    ): ?PowerdnsApiClient {
        $pdnsApiUrl = $config->get('pdns_api', 'url');
        $pdnsApiKey = $config->get('pdns_api', 'key');

        if (!$pdnsApiUrl || !$pdnsApiKey) {
            return null;
        }

        $logger = $logger ?? new NullLogger();
        // Overridable so a caller on a latency budget, such as the health check, is not
        // held for the interactive pdns_api.timeout.
        $timeout = $timeout ?? (int) $config->get('pdns_api', 'timeout', 10);
        $httpClient = new HttpClient(
            $pdnsApiUrl,
            $pdnsApiKey,
            $logger,
            $timeout,
            (bool) $config->get('misc', 'display_errors', false)
        );
        $serverName = $config->get('pdns_api', 'server_name') ?: 'localhost';

        return new PowerdnsApiClient($httpClient, $serverName, new ApiStatusService($session), $logger, null, new LargeZoneRegistry($session), new ZoneRecordCountCache($session));
    }

    /**
     * Reach the client a provider already holds, so callers reuse its per-request
     * read caches instead of constructing a second client against the same server.
     */
    public static function apiClientFrom(?DnsBackendProviderInterface $provider): ?PowerdnsApiClient
    {
        return $provider instanceof ApiDnsBackendProvider ? $provider->getApiClient() : null;
    }
}
