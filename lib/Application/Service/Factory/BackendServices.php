<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2027 Poweradmin Development Team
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

namespace Poweradmin\Application\Service\Factory;

use Poweradmin\Infrastructure\Webhook\WebhookOutbox;
use PDO;
use Poweradmin\Infrastructure\Session\ApiStatusService;
use Poweradmin\Application\Service\Backend\DnsBackendProviderFactory;
use Poweradmin\Application\Service\Backend\DnsDataService;
use Poweradmin\Application\Service\Backend\DnssecProviderFactory;
use Poweradmin\Application\Service\Backend\PdnsVersionService;
use Poweradmin\Application\Service\Backend\PowerdnsStatusService;
use Poweradmin\Application\Service\Backend\RepositoryFactory;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneChangeRequestRepositoryInterface;
use Poweradmin\Domain\Repository\ZoneMetadataStoreInterface;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\Consistency\ConsistencyCheckerInterface;
use Poweradmin\Domain\Port\ActorInterface;
use Poweradmin\Domain\Port\SessionInterface;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Service\Dns\DefaultSoaBuilder;
use Poweradmin\Domain\Service\Dns\SOARecordManager;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Poweradmin\Domain\Port\DnssecProviderInterface;
use Poweradmin\Domain\Port\TransactionInterface;
use Poweradmin\Domain\Port\ZoneCacheFlusherInterface;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Database\PdnsTable;
use Poweradmin\Domain\Database\TableNameService;
use Poweradmin\Domain\Model\PdnsCapabilities;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use Poweradmin\Infrastructure\Repository\AccountOwnerLookup;
use Poweradmin\Infrastructure\Repository\ApiZoneMetadataStore;
use Poweradmin\Infrastructure\Repository\DbZoneMetadataStore;
use Poweradmin\Infrastructure\Service\Consistency\ApiConsistencyChecks;
use Poweradmin\Infrastructure\Service\Consistency\SqlConsistencyChecks;
use Poweradmin\Infrastructure\Service\Consistency\ZoneOwnerRepair;
use Poweradmin\Infrastructure\Service\PdnsApiZoneCacheFlusher;
use Poweradmin\Infrastructure\Service\ZoneSyncService;
use Poweradmin\Domain\Service\Dns\PostWriteZoneRectifier;
use Psr\Log\LoggerInterface;

/**
 * The connection to the DNS backend: the provider, its API client, and the
 * repositories and record managers that read and write through it. Every
 * memoized instance is shared for the request so read caches are not split.
 */
final class BackendServices
{
    private const ZONE_CACHE_FLUSH_TIMEOUT = 3;

    private PDO $db;
    private ConfigurationInterface $config;
    private LoggerInterface $logger;
    private ActorInterface $actor;
    private SessionInterface $session;

    private ?TransactionInterface $transaction = null;
    private ?DnsBackendProviderInterface $dnsBackendProvider = null;
    private ?RepositoryFactory $repositoryFactory = null;
    private ?DnsDataService $dnsDataService = null;
    private ?ZoneRepositoryInterface $zoneRepository = null;
    private ?DomainRepositoryInterface $domainRepository = null;
    private ?RecordRepositoryInterface $recordRepository = null;
    private ?SOARecordManagerInterface $soaRecordManager = null;
    private ?DnssecProviderInterface $dnssecProvider = null;
    private ?PowerdnsApiClient $apiClient = null;
    private bool $apiClientResolved = false;
    private ?PowerdnsStatusService $powerdnsStatusService = null;
    private ?ZoneSyncService $zoneSyncService = null;
    private ?PdnsCapabilities $pdnsCapabilities = null;
    private ?ZoneCacheFlusherInterface $zoneCacheFlusher = null;
    private bool $zoneCacheFlusherResolved = false;
    private ?PostWriteZoneRectifier $postWriteZoneRectifier = null;

    public function __construct(PDO $db, ConfigurationInterface $config, LoggerInterface $logger, ActorInterface $actor, SessionInterface $session)
    {
        $this->session = $session;
        $this->db = $db;
        $this->config = $config;
        $this->logger = $logger;
        $this->actor = $actor;
    }

    /**
     * The request's unit of work over the same connection the repositories write through.
     */
    public function transaction(): TransactionInterface
    {
        return $this->transaction ??= new PdoTransaction($this->db);
    }

    /**
     * Providers are stateless, so one shared instance serves the whole request.
     */
    public function dnsBackendProvider(): DnsBackendProviderInterface
    {
        return $this->dnsBackendProvider ??= DnsBackendProviderFactory::create($this->db, $this->config, $this->session, $this->logger);
    }

    /**
     * The provider's API client, or null outside API backend mode. Sharing it
     * keeps one set of per-request read caches for the whole request.
     */
    public function apiClient(): ?PowerdnsApiClient
    {
        if (!$this->apiClientResolved) {
            $this->apiClientResolved = true;
            $this->apiClient = DnsBackendProviderFactory::apiClientFrom($this->dnsBackendProvider());
        }

        return $this->apiClient;
    }

    /**
     * The connected PowerDNS version, from the session cache or one fetch when the
     * cache is empty or expired; unknown when no PowerDNS API is configured.
     */
    public function pdnsCapabilities(): PdnsCapabilities
    {
        if ($this->pdnsCapabilities === null) {
            // A version cached before the API was unconfigured no longer describes the server
            if ((string)$this->config->get('pdns_api', 'url', '') === '' || (string)$this->config->get('pdns_api', 'key', '') === '') {
                return $this->pdnsCapabilities = PdnsCapabilities::fromVersion(null);
            }
            // An expired entry is refreshed first and only used when the refresh fails
            if (PdnsVersionService::getCachedInfo($this->session) === null) {
                PdnsVersionService::refreshFromConfig($this->config, $this->logger, $this->session);
            }
            $this->pdnsCapabilities = PdnsCapabilities::fromServerInfo(PdnsVersionService::getCachedInfo($this->session, true));
        }

        return $this->pdnsCapabilities;
    }

    /**
     * Null in API backend mode, where PowerDNS flushes on its own writes, and when
     * no PowerDNS API is configured to send the flush to.
     */
    public function zoneCacheFlusher(): ?ZoneCacheFlusherInterface
    {
        if (!$this->zoneCacheFlusherResolved) {
            $this->zoneCacheFlusherResolved = true;
            // A short timeout: the flush only saves a cache wait, so it must not hold up a save
            $client = $this->dnsBackendProvider()->isApiBackend() ? null : DnsBackendProviderFactory::createApiClient($this->config, $this->session, $this->logger, self::ZONE_CACHE_FLUSH_TIMEOUT);
            $this->zoneCacheFlusher = $client === null ? null : new PdnsApiZoneCacheFlusher($client, $this->logger);
        }

        return $this->zoneCacheFlusher;
    }

    public function repositoryFactory(?DnsBackendProviderInterface $backendProvider = null): RepositoryFactory
    {
        $outbox = WebhookOutbox::forConfig($this->db, $this->config, $this->actor);
        // Only the default-provider factory is shared; an explicit provider
        // means the caller wants its own wiring
        // Handing back the shared provider must not build a second factory. Compare
        // the property, not the accessor, so an explicit provider never forces one
        if ($backendProvider !== null && $backendProvider !== $this->dnsBackendProvider) {
            return new RepositoryFactory($this->db, $this->config, $backendProvider, $this->session, $this->logger, $outbox);
        }
        return $this->repositoryFactory ??= new RepositoryFactory($this->db, $this->config, $this->dnsBackendProvider(), $this->session, $this->logger, $outbox);
    }

    public function zoneRepository(): ZoneRepositoryInterface
    {
        return $this->zoneRepository ??= $this->repositoryFactory()->createZoneRepository();
    }

    public function domainRepository(): DomainRepositoryInterface
    {
        return $this->domainRepository ??= $this->repositoryFactory()->createDomainRepository();
    }

    public function recordRepository(): RecordRepositoryInterface
    {
        return $this->recordRepository ??= $this->repositoryFactory()->createRecordRepository();
    }

    public function soaRecordManager(): SOARecordManagerInterface
    {
        return $this->soaRecordManager ??= new SOARecordManager($this->dnsBackendProvider());
    }

    public function dnssecProvider(): DnssecProviderInterface
    {
        if ($this->dnssecProvider === null) {
            // SQL mode has no backend client; build one that honours pdns_api.timeout and logs to the app log
            $apiClient = $this->apiClient() ?? DnsBackendProviderFactory::createApiClient($this->config, $this->session, $this->logger);
            $this->dnssecProvider = DnssecProviderFactory::create($this->db, $this->config, $this->actor, $this->session, $apiClient);
        }

        return $this->dnssecProvider;
    }

    public function postWriteZoneRectifier(): PostWriteZoneRectifier
    {
        return $this->postWriteZoneRectifier ??= new PostWriteZoneRectifier($this->config, fn() => $this->dnssecProvider(), $this->logger);
    }

    public function dnsDataService(): DnsDataService
    {
        return $this->dnsDataService ??= new DnsDataService($this->repositoryFactory(), $this->dnsBackendProvider(), $this->db, $this->actor, $this->session, $this->accountOwnerLookup(), $this->logger);
    }

    public function zoneMetadataStore(): ZoneMetadataStoreInterface
    {
        $apiClient = $this->apiClient();

        return $apiClient === null
            ? new DbZoneMetadataStore($this->db, $this->config)
            : new ApiZoneMetadataStore($apiClient);
    }

    public function consistencyChecker(?ZoneChangeRequestRepositoryInterface $changeRequests = null): ConsistencyCheckerInterface
    {
        $provider = $this->dnsBackendProvider();
        if ($provider->isApiBackend()) {
            return new ApiConsistencyChecks($this->db, $provider, new ApiStatusService($this->session), new ZoneOwnerRepair($this->db), new DefaultSoaBuilder($this->config), $this->accountOwnerLookup(), $this->logger, $changeRequests);
        }
        $tableNames = new TableNameService($this->config);

        return new SqlConsistencyChecks(
            $this->db,
            $tableNames,
            new ZoneOwnerRepair($this->db, $tableNames->getTable(PdnsTable::DOMAINS)),
            new DefaultSoaBuilder($this->config),
            $this->accountOwnerLookup(),
            $changeRequests,
            $this->logger,
            $this->postWriteZoneRectifier()
        );
    }

    public function powerdnsStatusService(): PowerdnsStatusService
    {
        return $this->powerdnsStatusService ??= new PowerdnsStatusService($this->config, $this->session, $this->logger);
    }

    /**
     * The forced zone-list sync for API-backed installs; the 300s interval is
     * the same floor the automatic sync uses.
     */
    public function zoneSyncService(): ZoneSyncService
    {
        return $this->zoneSyncService ??= new ZoneSyncService($this->db, $this->dnsBackendProvider(), $this->session, 300, $this->logger, accountOwners: $this->accountOwnerLookup());
    }

    private function accountOwnerLookup(): ?AccountOwnerLookup
    {
        return AccountOwnerLookup::forConfig($this->db, $this->config);
    }
}
