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

use Poweradmin\Domain\Port\ApiStatusRecorderInterface;
use Poweradmin\Domain\Error\ApiErrorException;
use Poweradmin\Domain\Model\CryptoKey;
use Poweradmin\Domain\Model\Zone;
use Poweradmin\Domain\Service\Zone\DnssecKeyOutcome;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Infrastructure\Session\LargeZoneRegistry;
use Poweradmin\Infrastructure\Session\ZoneRecordCountCache;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Typed wrapper over the PowerDNS /api/v1 server endpoints: zones, RRsets, DNSSEC keys, metadata, TSIG, views.
 */
class PowerdnsApiClient
{

    private const API_VERSION_PATH = '/api/v1';

    /** One save reads about five distinct narrowed endpoints for a single name, so this covers it with room for a second name */
    private const MAX_CACHED_READS = 8;

    /** Filtered zone reads only return disabled records from this version on */
    private const RRSET_FILTER_MIN_VERSION = '5.0.0';

    /** Zone reads answer record_count (without sending any RRsets) from this version on */
    private const RECORD_COUNT_MIN_VERSION = '5.2.0';

    /** The zone list reports each zone's catalog from this version on; 4.7 and 4.8 leave it empty */
    private const ZONE_LIST_CATALOG_MIN_VERSION = '4.9.0';

    private HttpClient $httpClient;
    private string $serverName;
    private LoggerInterface $logger;

    /** @var array<string, array> Per-request cache of the zone list, which several passes re-read */
    private array $zoneListCache = [];

    /** @var array{name: string, data: array}|null Most recently fetched complete zone body; one slot, so looping over many zones stays flat in memory */
    private ?array $lastZone = null;

    /** @var array<string, array> Narrowed zone reads keyed by endpoint, insertion-ordered. Capped because PowerDNS below 4.7 ignores the filter and returns the whole zone, so an entry is not always small */
    private array $narrowedZoneCache = [];

    /** @var array<string, array> Search responses keyed by endpoint, capped the same way; validation repeats the same query once per record */
    private array $searchCache = [];

    /** @var bool|null Whether this server's filtered reads keep disabled records; probed once per request */
    private ?bool $rrsetFilterIsSafe = null;

    /** @var array<string, string> Catalog per zone from single zone reads, for servers whose zone list leaves it empty */
    private array $zoneCatalogCache = [];

    /** @var bool|null Whether this server answers record_count on a zone read; probed once per request */
    private ?bool $recordCountSupported = null;

    /** @var bool|null Whether this server's zone list leaves catalog empty; probed once per request */
    private ?bool $zoneListOmitsCatalog = null;

    /** @var string|null PowerDNS version, when the caller supplied one instead of leaving it to be probed */
    private ?string $serverVersion = null;

    /** PowerDNS's own explanation for the last rejected RRset PATCH. */
    private ?string $lastWriteRejection = null;
    private ?int $lastWriteRejectionStatus = null;

    private ApiStatusRecorderInterface $apiStatus;

    private ?LargeZoneRegistry $largeZones;

    private bool $bypassLargeZoneMarker = false;

    private ?ZoneRecordCountCache $countCache;

    /**
     * @param ApiStatusRecorderInterface $apiStatus Holds the outage banner state, in the request's own session
     * @param string|null $serverVersion Skips the capability probe when the caller
     *        already knows the PowerDNS version
     * @param LargeZoneRegistry|null $largeZones Session-scoped memory of zones too large to read in
     *        full; without one (CLI) every full read is attempted
     * @param ZoneRecordCountCache|null $countCache Session-scoped record counts of zones read in full
     */
    public function __construct(
        HttpClient $httpClient,
        string $serverName,
        ApiStatusRecorderInterface $apiStatus,
        ?LoggerInterface $logger = null,
        ?string $serverVersion = null,
        ?LargeZoneRegistry $largeZones = null,
        ?ZoneRecordCountCache $countCache = null
    ) {
        $this->httpClient = $httpClient;
        $this->serverName = $serverName;
        $this->apiStatus = $apiStatus;
        $this->logger = $logger ?? new NullLogger();
        $this->serverVersion = $serverVersion;
        $this->largeZones = $largeZones;
        $this->countCache = $countCache;
    }

    /**
     * Issue a request, dropping cached reads whenever something is written so a
     * read-modify-read sequence never sees pre-write state.
     */
    private function request(string $method, string $endpoint, array $data = []): array
    {
        if ($method !== 'GET') {
            $this->zoneListCache = [];
            $this->lastZone = null;
            $this->narrowedZoneCache = [];
            $this->searchCache = [];
            $this->zoneCatalogCache = [];
            $this->forgetCountsAfterWrite($endpoint);
        }

        return $this->httpClient->makeRequest($method, $endpoint, $data);
    }

    /**
     * A write to a zone makes its remembered record count suspect, and the serial may not move
     * (SOA-EDIT-API none), so the count is dropped instead of waiting for it to.
     */
    private function forgetCountsAfterWrite(string $endpoint): void
    {
        if ($this->countCache === null || preg_match('#/zones/([^/?]+)#', $endpoint, $match) !== 1) {
            return;
        }
        $id = rtrim($match[1], '.');
        $this->countCache->forgetWhere(static fn(string $name): bool => rtrim(DnsHelper::powerdnsZoneId($name), '.') === $id);
    }

    /**
     * A write succeeded on any 2xx answer. PowerDNS answers 204 today, but a write
     * that normalized the submitted content may answer 200 with warnings (pdns#17739).
     */
    private static function isWriteSuccess(array $response): bool
    {
        $code = $response['responseCode'] ?? 0;

        return is_int($code) && $code >= 200 && $code < 300;
    }

    /**
     * Read the zone list, reusing the response within this request. Callers
     * differ in whether they need DNSSEC state, and that choice changes the
     * URL, so responses are kept per endpoint - at most two entries.
     */
    private function requestZoneList(bool $withDnssec): array
    {
        $endpoint = $this->buildZoneListEndpoint($withDnssec);

        return $this->zoneListCache[$endpoint] ??= $this->request('GET', $endpoint);
    }

    /**
     * Make the next zone list read ask PowerDNS again.
     */
    public function forgetZoneList(): void
    {
        $this->zoneListCache = [];
    }

    private function buildEndpoint(string $path): string
    {
        return self::API_VERSION_PATH . "/servers/$this->serverName" . $path;
    }

    private function buildZoneEndpoint(string $zoneName, string $suffix = ''): string
    {
        return $this->buildEndpoint("/zones/" . DnsHelper::powerdnsZoneId($zoneName) . $suffix);
    }

    /**
     * Drop PowerDNS's cached answers for a zone and (re)load it into the zone cache,
     * so a zone written straight to the database is served without waiting.
     */
    public function flushZoneCache(string $zoneName): bool
    {
        // PowerDNS refuses a name without the trailing dot as not canonical
        $domain = rawurlencode(DnsHelper::zoneApexName($zoneName) . '.');
        // The caller logs a failure, so this stays quiet
        try {
            return $this->request('PUT', $this->buildEndpoint('/cache/flush?domain=' . $domain))['responseCode'] === 200;
        } catch (ApiErrorException) {
            return false;
        }
    }

    /**
     * Rectify a zone
     *
     * @param Zone $zone
     * @return bool
     */
    public function rectifyZone(Zone $zone): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName(), "/rectify");
            $response = $this->request('PUT', $endpoint);

            return $response &&
                   $response['responseCode'] === 200 &&
                   isset($response['data']['result']) &&
                   $response['data']['result'] === 'Rectified';
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to rectify zone {zone}: {error}', ['zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Enable DNSSEC for a zone
     *
     * @param Zone $zone
     * @return bool
     */
    public function secureZone(Zone $zone): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName());
            $data = ['dnssec' => true];
            $response = $this->request('PUT', $endpoint, $data);

            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to secure zone {zone}: {error}', ['zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Disable DNSSEC for a zone
     *
     * @param Zone $zone
     * @return bool
     */
    public function unsecureZone(Zone $zone): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName());
            $data = ['dnssec' => false];
            $response = $this->request('PUT', $endpoint, $data);

            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to unsecure zone {zone}: {error}', ['zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Build the zone list endpoint. Passing $withDnssec = false makes PowerDNS
     * skip a DNSSEC-keeper lookup and SOA-EDIT serial calculation per zone,
     * which matters on servers with many zones (PowerDNS 4.3+).
     */
    private function buildZoneListEndpoint(bool $withDnssec): string
    {
        return $this->buildEndpoint("/zones") . ($withDnssec ? '' : '?dnssec=false');
    }

    /**
     * Get all zones from the PowerDNS server
     *
     * @param bool $withDnssec Set false when the caller ignores DNSSEC state
     * @return array
     */
    public function getAllZones(bool $withDnssec = true): array
    {
        $response = $this->requestZoneList($withDnssec);

        $zones = [];
        if ($response && $response['responseCode'] === 200) {
            foreach ($response['data'] as $zoneData) {
                $zones[] = new Zone($zoneData['name'], $zoneData['dnssec'] ?? false);
            }
        }

        return $zones;
    }

    /**
     * Get zone stats (DNSSEC, serial) for all zones in a single API call.
     *
     * The zone list response carries no record count, so callers that need one
     * must fetch it per zone.
     *
     * @param bool $withDnssec Set false when the caller needs neither the DNSSEC flag nor edited_serial
     * @return array<string, array{dnssec: bool, serial: int, edited_serial: int|null, notified_serial: int|null}>
     */
    public function getAllZoneStats(bool $withDnssec = true): array
    {
        $response = $this->requestZoneList($withDnssec);

        $stats = [];
        if ($response && $response['responseCode'] === 200) {
            foreach ($response['data'] as $zoneData) {
                $name = $zoneData['name'] ?? '';
                $stats[$name] = [
                    'dnssec' => (bool)($zoneData['dnssec'] ?? false),
                    'serial' => (int)($zoneData['serial'] ?? 0),
                    // Serial as served by PowerDNS (SOA-EDIT applied); null on servers without the field
                    'edited_serial' => isset($zoneData['edited_serial']) ? (int)$zoneData['edited_serial'] : null,
                    // Serial of the last NOTIFY PowerDNS acknowledged for this zone; null on servers without the field
                    'notified_serial' => isset($zoneData['notified_serial']) ? (int)$zoneData['notified_serial'] : null,
                ];
            }
        }

        return $stats;
    }

    /**
     * Count the zones PowerDNS serves by kind and how many of them are signed,
     * from a single zone list request.
     *
     * @return array{kinds: array<string, int>, dnssec_signed: int}|null Null when PowerDNS did not answer
     */
    public function getZoneCounts(): ?array
    {
        try {
            $response = $this->requestZoneList(true);
        } catch (ApiErrorException) {
            return null;
        }
        if (!$response || $response['responseCode'] !== 200 || !is_array($response['data'])) {
            return null;
        }

        $kinds = [];
        $signed = 0;
        foreach ($response['data'] as $zoneData) {
            $kind = strtolower((string)($zoneData['kind'] ?? 'unknown')) ?: 'unknown';
            $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
            if (!empty($zoneData['dnssec'])) {
                $signed++;
            }
        }

        return ['kinds' => $kinds, 'dnssec_signed' => $signed];
    }

    /**
     * Get zone kind/masters/catalog for all zones in a single API call. Used to
     * keep the local zones-table cache aligned with PowerDNS when zone kinds change
     * outside Poweradmin (e.g. via pdnsutil set-kind), and to resolve catalog
     * membership without a per-zone lookup.
     *
     * Only kind/masters/catalog are read here, so the DNSSEC lookup is skipped by
     * default. Callers that also read the zone list with DNSSEC state should
     * pass true so both reads share one response rather than fetching the
     * list under two different URLs.
     *
     * @param bool $withDnssec Match the endpoint a companion list call uses
     * @return array<string, array{kind: string, masters: array<int, string>, catalog: string, account: string}>
     */
    public function getAllZoneKinds(bool $withDnssec = false): array
    {
        $response = $this->requestZoneList($withDnssec);

        $kinds = [];
        if ($response && $response['responseCode'] === 200) {
            foreach ($response['data'] as $zoneData) {
                $name = $zoneData['name'] ?? '';
                $masters = $zoneData['masters'] ?? [];
                $kinds[$name] = [
                    // Kind is an enum PowerDNS spells inconsistently; catalog is a DNS
                    // name and must keep its own case handling.
                    'kind' => strtoupper((string)($zoneData['kind'] ?? '')),
                    'masters' => is_array($masters) ? array_values(array_map('strval', $masters)) : [],
                    'catalog' => self::canonicalZoneName((string)($zoneData['catalog'] ?? '')),
                    'account' => (string)($zoneData['account'] ?? ''),
                ];
            }
        }

        return $kinds;
    }

    /**
     * The form PowerDNS itself stores in domains.catalog: lowercase, no trailing
     * dot. Its member lookup is an exact string match, so anything else produces a
     * zone that is accepted and then silently never published.
     */
    public static function canonicalZoneName(string $name): string
    {
        return DnsHelper::canonicalZoneName($name);
    }

    /**
     * Create a new zone
     *
     * @param Zone $zone
     * @return bool
     */
    public function createZone(Zone $zone): bool
    {
        try {
            $endpoint = $this->buildEndpoint("/zones");
            $data = [
                'name' => $zone->getName(),
            ];
            $response = $this->request('POST', $endpoint, $data);

            return $response && $response['responseCode'] === 201;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to create zone {zone}: {error}', ['zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Update a zone
     *
     * @param Zone $zone
     * @return bool
     */
    public function updateZone(Zone $zone): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName());
            $data = [
                'name' => $zone->getName(),
            ];
            $response = $this->request('PUT', $endpoint, $data);

            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to update zone {zone}: {error}', ['zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Delete a zone
     *
     * @param Zone $zone
     * @return bool
     */
    public function deleteZone(Zone $zone): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName());
            $response = $this->request('DELETE', $endpoint);

            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to delete zone {zone}: {error}', ['zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Get DNSSEC keys for a zone
     *
     * @param Zone $zone
     * @return array
     */
    public function getZoneKeys(Zone $zone): array
    {
        // Return an empty list instead of breaking the UI when PowerDNS cannot be reached
        return $this->fetchZoneKeys($zone) ?? [];
    }

    /**
     * Get the DNSSEC keys of a zone, telling a failed request apart from a zone without keys.
     *
     * @return CryptoKey[]|null The keys, or null when PowerDNS could not be asked
     */
    public function fetchZoneKeys(Zone $zone): ?array
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName(), "/cryptokeys");
            $response = $this->request('GET', $endpoint);

            if ($response && $response['responseCode'] === 200 && is_array($response['data'])) {
                return array_map(fn(array $keyData): CryptoKey => $this->cryptoKeyFromData($keyData), $response['data']);
            }

            return null;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to get DNSSEC keys for zone {zone}: {error}', ['zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * @param array<string, mixed> $keyData A cryptokey object from the PowerDNS API
     */
    private function cryptoKeyFromData(array $keyData): CryptoKey
    {
        // ZSK keys don't have DS records, only KSK/CSK do
        $dsRecords = [];
        if (array_key_exists('ds', $keyData) && is_array($keyData['ds'])) {
            $dsRecords = $keyData['ds'];
        }

        return new CryptoKey(
            $keyData['id'],
            $keyData['keytype'],
            $keyData['bits'],
            $keyData['algorithm'],
            $keyData['active'],
            $keyData['dnskey'],
            $dsRecords,
        );
    }

    public function addZoneKey(Zone $zone, CryptoKey $key): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName(), "/cryptokeys");
            $data = [
                'keytype' => $key->getType(),
                'bits' => $key->getSize(),
                'algorithm' => $key->getAlgorithm(),
            ];
            $response = $this->request('POST', $endpoint, $data);

            return $response && $response['responseCode'] === 201;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to add key to zone {zone}: {error}', ['zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Add a DNSSEC key and return the key PowerDNS created.
     *
     * @return CryptoKey|null The created key, or null when PowerDNS refused or could not be asked
     */
    public function createZoneKey(Zone $zone, CryptoKey $key, bool $active = false): ?CryptoKey
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName(), "/cryptokeys");
            $data = [
                'keytype' => $key->getType(),
                'bits' => $key->getSize(),
                'algorithm' => $key->getAlgorithm(),
                'active' => $active,
            ];
            $response = $this->request('POST', $endpoint, $data);

            if ($response && $response['responseCode'] === 201 && is_array($response['data']) && isset($response['data']['id'])) {
                return $this->cryptoKeyFromData($response['data']);
            }

            return null;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to add key to zone {zone}: {error}', ['zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Create a DNSSEC key from an existing private key and return the key
     * PowerDNS created.
     *
     * The private key is in the ISC/BIND format ("Private-key-format: v1.x"),
     * which PowerDNS accepts on POST /cryptokeys since 4.1. Only keytype,
     * privatekey and active are sent: PowerDNS derives algorithm and size from
     * the key and answers 422 when algorithm or bits are sent as well. The
     * private key is never logged.
     *
     * @return CryptoKey|DnssecKeyOutcome The created key, KEY_REJECTED when PowerDNS
     *                                    could not parse the key (HTTP 422), or FAILED
     */
    public function createZoneKeyFromPrivateKey(
        Zone $zone,
        string $keyType,
        #[\SensitiveParameter] string $privateKey,
        bool $active = false
    ): CryptoKey|DnssecKeyOutcome {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName(), "/cryptokeys");
            $data = [
                'keytype' => $keyType,
                'privatekey' => $privateKey,
                'active' => $active,
            ];
            $response = $this->request('POST', $endpoint, $data);

            if ($response && $response['responseCode'] === 201 && is_array($response['data']) && isset($response['data']['id'])) {
                return $this->cryptoKeyFromData($response['data']);
            }

            return DnssecKeyOutcome::FAILED;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to import DNSSEC key into zone {zone}: HTTP {code}', ['zone' => $zone->getName(), 'code' => $e->getCode()]);
            // Only 422 means PowerDNS could not use the key. Any other status, e.g. 401/403
            // for a wrong PowerDNS API key or 404, is a failure on our side, not a bad key.
            return $e->getCode() === 422 ? DnssecKeyOutcome::KEY_REJECTED : DnssecKeyOutcome::FAILED;
        }
    }

    /**
     * Fetch a single cryptokey including its `privatekey` field, which
     * PowerDNS only returns from the per-key GET endpoint (the list view
     * omits it). Returns null when the key cannot be retrieved.
     */
    public function getZoneKeyWithPrivate(Zone $zone, int $keyId): ?array
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName(), "/cryptokeys/{$keyId}");
            $response = $this->request('GET', $endpoint);

            if ($response && $response['responseCode'] === 200 && isset($response['data'])) {
                return $response['data'];
            }
            return null;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to read DNSSEC key {keyId} from zone {zone}: {error}', ['keyId' => $keyId, 'zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Activate a DNSSEC key
     *
     * @param Zone $zone
     * @param CryptoKey $key
     * @return bool
     */
    public function activateZoneKey(Zone $zone, CryptoKey $key): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName(), "/cryptokeys/{$key->getId()}");
            $data = ['active' => true];
            $response = $this->request('PUT', $endpoint, $data);

            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to activate key {keyId} for zone {zone}: {error}', ['keyId' => $key->getId(), 'zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Deactivate a DNSSEC key
     *
     * @param Zone $zone
     * @param CryptoKey $key
     * @return bool
     */
    public function deactivateZoneKey(Zone $zone, CryptoKey $key): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName(), "/cryptokeys/{$key->getId()}");
            $data = ['active' => false];
            $response = $this->request('PUT', $endpoint, $data);

            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to deactivate key {keyId} for zone {zone}: {error}', ['keyId' => $key->getId(), 'zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Remove a DNSSEC key
     *
     * @param Zone $zone
     * @param CryptoKey $key
     * @return bool
     */
    public function removeZoneKey(Zone $zone, CryptoKey $key): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName(), "/cryptokeys/{$key->getId()}");
            $response = $this->request('DELETE', $endpoint);

            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to remove key {keyId} from zone {zone}: {error}', ['keyId' => $key->getId(), 'zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Check if a zone is secured with DNSSEC
     *
     * @param Zone $zone
     * @return bool
     */
    public function isZoneSecured(Zone $zone): bool
    {
        // The web UI treats "could not ask" as unsigned so a page still renders
        return $this->fetchZoneSecured($zone) ?? false;
    }

    /**
     * Check if a zone is secured with DNSSEC, telling a failed request apart from an unsigned zone
     *
     * @return bool|null Whether the zone is signed, or null when PowerDNS could not be asked
     */
    public function fetchZoneSecured(Zone $zone): ?bool
    {
        // The flag needs no records, and a whole zone body can be gigabytes (#1812)
        $data = $this->getZone($zone->getName(), false);

        return is_array($data) && array_key_exists('dnssec', $data) ? (bool)$data['dnssec'] : null;
    }

    /**
     * Get all metadata for a zone
     *
     * @param Zone $zone
     * @return array Array of metadata entries [['kind' => string, 'metadata' => string[]], ...]
     */
    public function getZoneMetadata(Zone $zone): array
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName(), "/metadata");
            $response = $this->request('GET', $endpoint);

            if ($response && $response['responseCode'] === 200) {
                return $response['data'];
            }

            return [];
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to get metadata for zone {zone}: {error}', ['zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Get a specific metadata kind for a zone
     *
     * @param Zone $zone
     * @param string $kind Metadata kind (e.g., 'ALLOW-AXFR-FROM', 'TSIG-ALLOW-AXFR')
     * @return array Metadata entry ['kind' => string, 'metadata' => string[]]
     */
    public function getZoneMetadataKind(Zone $zone, string $kind): array
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName(), "/metadata/" . rawurlencode($kind));
            $response = $this->request('GET', $endpoint);

            if ($response && $response['responseCode'] === 200) {
                return $response['data'];
            }

            return [];
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to get metadata kind {kind} for zone {zone}: {error}', ['kind' => $kind, 'zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Create metadata for a zone
     *
     * @param Zone $zone
     * @param string $kind Metadata kind
     * @param array $metadata Array of metadata values
     * @return bool
     */
    public function createZoneMetadata(Zone $zone, string $kind, array $metadata): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName(), "/metadata");
            $data = [
                'kind' => $kind,
                'metadata' => $metadata,
            ];
            $response = $this->request('POST', $endpoint, $data);

            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to create metadata kind {kind} for zone {zone}: {error}', ['kind' => $kind, 'zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Update metadata for a zone, replacing existing entries of the given kind
     *
     * @param Zone $zone
     * @param string $kind Metadata kind
     * @param array $metadata Array of metadata values
     * @return bool
     */
    public function updateZoneMetadata(Zone $zone, string $kind, array $metadata): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName(), "/metadata/" . rawurlencode($kind));
            $data = [
                'kind' => $kind,
                'metadata' => $metadata,
            ];
            $response = $this->request('PUT', $endpoint, $data);

            return $response && $response['responseCode'] === 200;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to update metadata kind {kind} for zone {zone}: {error}', ['kind' => $kind, 'zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Delete all metadata of a given kind for a zone
     *
     * @param Zone $zone
     * @param string $kind Metadata kind
     * @return bool
     */
    public function deleteZoneMetadata(Zone $zone, string $kind): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zone->getName(), "/metadata/" . rawurlencode($kind));
            $response = $this->request('DELETE', $endpoint);

            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to delete metadata kind {kind} for zone {zone}: {error}', ['kind' => $kind, 'zone' => $zone->getName(), 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Get PowerDNS configuration
     *
     * @return array
     */
    public function getConfig(): array
    {
        try {
            $endpoint = $this->buildEndpoint("/config");
            $response = $this->request('GET', $endpoint);

            return $response['data'] ?? [];
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to get PowerDNS config: {error}', ['error' => $e->getMessage()]);

            // Return empty array as fallback
            return [];
        }
    }

    /**
     * Get PowerDNS server information
     *
     * @return array
     */
    public function getServerInfo(): array
    {
        try {
            $endpoint = $this->buildEndpoint("");
            $response = $this->request('GET', $endpoint);

            return $response['data'] ?? [];
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to get server info: {error}', ['error' => $e->getMessage()]);

            // Return empty array as fallback
            return [];
        }
    }

    /**
     * getConfig() flattened to a name => value map for settings lookups.
     *
     * @return array<string, string>
     */
    public function getServerConfig(): array
    {
        $settings = [];
        foreach ($this->getConfig() as $setting) {
            if (is_array($setting) && isset($setting['name'])) {
                $settings[(string) $setting['name']] = (string) ($setting['value'] ?? '');
            }
        }

        return $settings;
    }

    /**
     * Get PowerDNS server metrics
     *
     * @return array
     */
    public function getMetrics(): array
    {
        try {
            $endpoint = $this->buildEndpoint("/statistics");
            $response = $this->request('GET', $endpoint);

            return $response['data'] ?? [];
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to get metrics: {error}', ['error' => $e->getMessage()]);

            // Return empty array as fallback
            return [];
        }
    }

    // ---------------------------------------------------------------
    // Zone operations (extended for DNS backend integration)
    // ---------------------------------------------------------------

    /**
     * Fetch the RRsets at one name instead of the whole zone body. Leaving the
     * type out returns every type at that name.
     *
     * PowerDNS below 4.7 does not know these filters, ignores them and returns
     * the entire zone, so callers must still scan the RRsets they get back.
     *
     * @param string $zoneName Zone name (with trailing dot)
     * @return array|null Zone data carrying the matching RRsets, or null if not found
     */
    public function getZoneRrset(string $zoneName, string $rrsetName, ?string $rrsetType = null): ?array
    {
        // Before 5.0 the filter is served by the resolver lookup, which never
        // yields disabled records. Narrowing there would hide them from callers,
        // and an RRset rebuilt from that answer would drop them.
        if (!$this->rrsetFilterKeepsDisabledRecords()) {
            // A write needs this read, and a timeout marker would block every save on a normal
            // zone for its whole lifetime, so the fallback is never refused
            $this->bypassLargeZoneMarker = true;
            try {
                return $this->getZone($zoneName);
            } finally {
                $this->bypassLargeZoneMarker = false;
            }
        }

        $filters = ['rrset_name' => $rrsetName];
        if ($rrsetType !== null) {
            $filters['rrset_type'] = $rrsetType;
        }

        return $this->getZone($zoneName, true, $filters);
    }

    /**
     * Pick an RRset out of a zone answer. PowerDNS returns names in their stored case,
     * so an exact match wins and a case-insensitive one is the fallback.
     */
    public static function findRrset(array $zoneData, string $name, string $type): ?array
    {
        $fallback = null;
        foreach ($zoneData['rrsets'] ?? [] as $rrset) {
            if (($rrset['type'] ?? null) !== $type) {
                continue;
            }
            if (($rrset['name'] ?? '') === $name) {
                return $rrset;
            }
            if ($fallback === null && strcasecmp((string)($rrset['name'] ?? ''), $name) === 0) {
                $fallback = $rrset;
            }
        }

        return $fallback;
    }

    /**
     * PowerDNS 4.7 and 4.8 have catalog zones but leave the catalog field of the
     * zone list empty; only a single zone read reports it.
     */
    public function zoneListOmitsCatalog(): bool
    {
        if ($this->zoneListOmitsCatalog === null) {
            $version = $this->probedVersion();
            // An unreadable version keeps the bulk list rather than reading every zone
            $this->zoneListOmitsCatalog = $version !== ''
                && version_compare($version, '4.7.0', '>=')
                && version_compare($version, self::ZONE_LIST_CATALOG_MIN_VERSION, '<');
        }

        return $this->zoneListOmitsCatalog;
    }

    /**
     * A zone's catalog from a single zone read, canonicalised like getAllZoneKinds().
     * Kept for the request because the zone read cache holds only a few bodies.
     */
    public function getZoneCatalogName(string $zoneName): string
    {
        return $this->zoneCatalogCache[$zoneName] ??= self::canonicalZoneName(
            (string)($this->getZone($zoneName, false)['catalog'] ?? '')
        );
    }

    /**
     * The complete zone body this request already fetched, if it is the named zone.
     * Callers that can use it get the records for free.
     */
    public function getHeldZone(string $zoneName): ?array
    {
        return ($this->lastZone['name'] ?? null) === $zoneName ? $this->lastZone['data'] : null;
    }

    /**
     * Number of records in a zone, read without the zone body. Only PowerDNS 5.2 and
     * later can answer; earlier servers would have to send every record, so null.
     */
    public function getZoneRecordCount(string $zoneName): ?int
    {
        if (!$this->serverCountsRecords()) {
            return null;
        }

        $count = $this->getZone($zoneName, false, ['record_count' => 'true'])['record_count'] ?? null;

        return is_int($count) || is_float($count) ? (int)$count : null;
    }

    /**
     * Records in a zone body, as the flattened record list would count them.
     */
    public static function countRecordsIn(array $zoneData): int
    {
        $count = 0;
        foreach ($zoneData['rrsets'] ?? [] as $rrset) {
            if (($rrset['type'] ?? '') !== '') {
                $count += count($rrset['records'] ?? []);
            }
        }

        return $count;
    }

    /**
     * The count remembered from an earlier full read of this zone, while the serial in the zone
     * list this request already holds still matches. Never asks PowerDNS for anything.
     */
    public function getCachedRecordCount(string $zoneName): ?int
    {
        if ($this->countCache === null) {
            return null;
        }
        foreach ($this->zoneListCache as $response) {
            foreach ($response['data'] ?? [] as $zoneData) {
                if (($zoneData['name'] ?? null) === $zoneName && isset($zoneData['serial'])) {
                    return $this->countCache->get($zoneName, (int)$zoneData['serial']);
                }
            }
        }

        return null;
    }

    /**
     * The record count from a source that never downloads the zone: a body this request holds,
     * PowerDNS 5.2's count, or the count remembered for the zone's current serial (a 2 ms read).
     */
    public function getCheapRecordCount(string $zoneName): ?int
    {
        $held = $this->getHeldZone($zoneName);
        if ($held !== null) {
            return self::countRecordsIn($held);
        }
        $count = $this->getZoneRecordCount($zoneName);
        if ($count !== null || $this->countCache === null) {
            return $count;
        }
        $serial = $this->getZone($zoneName, false)['serial'] ?? null;

        return is_numeric($serial) ? $this->countCache->get($zoneName, (int)$serial) : null;
    }

    private function serverCountsRecords(): bool
    {
        if ($this->recordCountSupported === null) {
            $version = $this->probedVersion();
            $this->recordCountSupported = $version !== ''
                && version_compare($version, self::RECORD_COUNT_MIN_VERSION, '>=');
        }

        return $this->recordCountSupported;
    }

    /** Whether one RRset can be read without the server sending the whole zone (PowerDNS 5.0 and later). */
    public function readsSingleRrsets(): bool
    {
        return $this->rrsetFilterKeepsDisabledRecords();
    }

    /**
     * PowerDNS 5.0 routes filtered zone reads through APILookup, which returns
     * disabled records; older servers use the resolver lookup, which does not.
     */
    private function rrsetFilterKeepsDisabledRecords(): bool
    {
        if ($this->rrsetFilterIsSafe === null) {
            $version = $this->probedVersion();
            // An unreadable version means assume the older, lossy behaviour
            $this->rrsetFilterIsSafe = $version !== ''
                && version_compare($version, self::RRSET_FILTER_MIN_VERSION, '>=');
        }

        return $this->rrsetFilterIsSafe;
    }

    /**
     * Keep a response for reuse within this request, dropping the oldest once
     * the cap is reached so a caller walking many names cannot grow it. Eviction
     * is by insertion order, not recency.
     *
     * @param array<string, array> $cache
     * @return array<string, array>
     */
    private static function rememberCapped(array $cache, string $endpoint, array $data): array
    {
        $cache[$endpoint] = $data;

        return array_slice($cache, -self::MAX_CACHED_READS, null, true);
    }

    /**
     * Narrow a held whole body to what the caller actually asked for, so a
     * reused body answers with the same shape a fresh request would have.
     *
     * @param array<string, string> $filters
     */
    private static function narrowHeldZone(array $zoneData, bool $includeRrsets, array $filters): array
    {
        if (!$includeRrsets) {
            unset($zoneData['rrsets']);
            return $zoneData;
        }

        return self::applyRrsetFilters($zoneData, $filters);
    }

    /**
     * Narrow a zone body to the RRsets an equivalent filtered request would
     * have returned, so a reused whole body answers with the same shape.
     *
     * @param array<string, string> $filters
     */
    private static function applyRrsetFilters(array $zoneData, array $filters): array
    {
        if (!isset($filters['rrset_name']) || !isset($zoneData['rrsets'])) {
            return $zoneData;
        }

        // PowerDNS matches owner names case-insensitively, so a reused body has
        // to narrow the same way the server would have
        $zoneData['rrsets'] = array_values(array_filter(
            $zoneData['rrsets'],
            static fn(array $rrset): bool => strcasecmp($rrset['name'] ?? '', $filters['rrset_name']) === 0
                && (!isset($filters['rrset_type']) || ($rrset['type'] ?? null) === $filters['rrset_type'])
        ));

        return $zoneData;
    }

    /**
     * Get a single zone with its RRsets
     *
     * @param string $zoneName Zone name (with trailing dot)
     * @param bool $includeRrsets Set false to fetch zone metadata only (skips records on large zones)
     * @param array<string, string> $filters Extra query parameters, e.g. an RRset filter - prefer getZoneRrset()
     * @return array|null Zone data or null if not found
     */
    public function getZone(string $zoneName, bool $includeRrsets = true, array $filters = []): ?array
    {
        // A whole body answers any narrower read of the same zone, so reuse it
        // rather than asking again for a subset we already hold
        if (($this->lastZone['name'] ?? null) === $zoneName) {
            return self::narrowHeldZone($this->lastZone['data'], $includeRrsets, $filters);
        }

        $params = $includeRrsets ? [] : ['rrsets' => 'false'];
        $params += $filters;

        try {
            $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
            $endpoint = $this->buildZoneEndpoint($zoneName, $query === '' ? '' : '?' . $query);
            // A narrowed body cannot stand in for any other read, but a save
            // asks for the same RRset repeatedly
            if (array_key_exists($endpoint, $this->narrowedZoneCache)) {
                return $this->narrowedZoneCache[$endpoint];
            }

            // Asking again for a body that already timed out only makes PowerDNS build it twice
            if ($params === [] && !$this->bypassLargeZoneMarker && $this->isZoneTooLarge($zoneName)) {
                // Recorded like a failed read, so callers do not take the empty result for an empty zone
                $reason = $this->isZoneMarkedAfterFailedRead($zoneName)
                    ? 'The records of this zone could not be read from the PowerDNS API'
                    : 'This zone is too large to load through the PowerDNS API';
                $this->apiStatus->recordError($reason, ['endpoint' => 'zone', 'zone' => $zoneName]);
                return null;
            }

            $response = $this->request('GET', $endpoint);

            if ($response && $response['responseCode'] === 200 && is_array($response['data'])) {
                // Mirror getZones(): a successful read clears any stale API error
                // so the outage banner doesn't linger after the API recovers.
                $this->apiStatus->clearError();
                // Only a complete body may stand in for a different, narrower read
                if ($params === []) {
                    $this->lastZone = ['name' => $zoneName, 'data' => $response['data']];
                    if (isset($response['data']['serial'])) {
                        $this->countCache?->remember($zoneName, (int)$response['data']['serial'], self::countRecordsIn($response['data']));
                    }
                } else {
                    $this->narrowedZoneCache = self::rememberCapped($this->narrowedZoneCache, $endpoint, $response['data']);
                }
                return $response['data'];
            }

            return null;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to get zone {zone}: {error}', ['zone' => $zoneName, 'error' => $e->getMessage()]);
            if ($params === [] && HttpClient::isTimeoutOrOversize($e)) {
                $this->rememberLargeZone($zoneName);
            }
            // Record real transport/server failures so callers can tell an outage
            // apart from a genuinely empty zone. A 404 just means the zone is gone.
            $httpCode = $e->getDetail('http_code', $e->getCode());
            if ($httpCode !== 404) {
                $this->apiStatus->recordError($e->getMessage(), [
                    'endpoint' => 'zone',
                    'http_code' => $httpCode,
                    'url' => $e->getDetail('url'),
                ]);
            }
            return null;
        }
    }

    /**
     * Whether a full read of this zone was refused earlier in the session and the zone
     * has not changed since. A changed serial or timeout setting lifts the refusal.
     */
    public function isZoneTooLarge(string $zoneName): bool
    {
        if ($this->largeZones === null || !$this->largeZones->knows($zoneName)) {
            return false;
        }

        $serial = $this->probeSerial($zoneName);
        $suffix = '/' . $this->httpClient->getTimeout();
        // An unreadable serial says nothing about the zone, so the marker stays and keeps refusing
        if ($serial === null) {
            $stored = $this->largeZones->freshState($zoneName);

            return $stored !== null && str_ends_with($stored, $suffix);
        }
        $state = $serial . $suffix;
        if ($this->largeZones->matches($zoneName, $state)) {
            return true;
        }
        // The serial was unreadable when the zone was marked and now answers: still the same zone
        if ($this->largeZones->matches($zoneName, '?' . $suffix)) {
            $this->largeZones->carry($zoneName, $state);
            return true;
        }

        $this->largeZones->forget($zoneName);

        return false;
    }

    /** Marks the zone for the session as one whose full read fails, like a timed-out read does. */
    public function markZoneTooLarge(string $zoneName, string $reason = LargeZoneRegistry::REASON_TOO_LARGE): void
    {
        $this->rememberLargeZone($zoneName, $reason);
    }

    /** Whether the remembered zone was marked after a failed read rather than a size or time limit. */
    public function isZoneMarkedAfterFailedRead(string $zoneName): bool
    {
        return $this->largeZones !== null && $this->largeZones->reason($zoneName) === LargeZoneRegistry::REASON_FAILED;
    }

    private function rememberLargeZone(string $zoneName, string $reason = LargeZoneRegistry::REASON_TOO_LARGE): void
    {
        if ($this->largeZones === null) {
            return;
        }

        $this->largeZones->remember($zoneName, $this->largeZoneState($zoneName), $reason);
    }

    /**
     * The zone's serial (a 2 ms read without records) plus the request timeout, so
     * raising pdns_api.timeout gives the zone another try.
     */
    private function largeZoneState(string $zoneName): string
    {
        // PowerDNS still busy with the abandoned answer may not answer the probe either; that
        // reads as one state ('?'), so the refusal holds instead of repeating the full read
        return ($this->probeSerial($zoneName) ?? '?') . '/' . $this->httpClient->getTimeout();
    }

    private function probeSerial(string $zoneName): ?string
    {
        $serial = $this->getZone($zoneName, false)['serial'] ?? null;

        return is_int($serial) || (is_string($serial) && $serial !== '') ? (string)$serial : null;
    }

    /** The server version, read once per request unless the caller supplied it. */
    private function probedVersion(): string
    {
        if ($this->serverVersion === null) {
            $probed = (string)($this->getServerInfo()['version'] ?? '');
            // An unreadable version is not remembered, so a later call may still learn it
            if ($probed === '') {
                return '';
            }
            $this->serverVersion = $probed;
        }

        return $this->serverVersion;
    }

    /**
     * Create a zone with full data and return the response
     *
     * @param array $zoneData Zone creation payload
     * @return array|null Zone data from response or null on failure
     */
    public function createZoneWithData(array $zoneData): ?array
    {
        try {
            $endpoint = $this->buildEndpoint("/zones");
            $response = $this->request('POST', $endpoint, $zoneData);

            if ($response && $response['responseCode'] === 201) {
                return $response['data'] ?? [];
            }

            return null;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to create zone: {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Update zone properties (kind, masters, account, etc.)
     *
     * @param string $zoneName Zone name (with trailing dot)
     * @param array $data Zone properties to update
     * @return bool
     */
    public function updateZoneProperties(string $zoneName, array $data): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zoneName);
            $response = $this->request('PUT', $endpoint, $data);

            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to update zone {zone}: {error}', ['zone' => $zoneName, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Trigger an immediate AXFR transfer of a secondary zone from its master.
     *
     * Asks PowerDNS to pull the zone now instead of waiting for the next
     * scheduled refresh. Returns false when the master refuses the transfer.
     *
     * @param string $zoneName Zone name (with trailing dot)
     * @return bool
     */
    public function retrieveZone(string $zoneName): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zoneName, '/axfr-retrieve');
            $response = $this->request('PUT', $endpoint);

            return $response && $response['responseCode'] === 200;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to retrieve zone {zone}: {error}', ['zone' => $zoneName, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Queue a NOTIFY to the secondaries of a primary zone.
     *
     * @param string $zoneName Zone name (with trailing dot)
     * @return bool
     */
    public function notifyZone(string $zoneName): bool
    {
        try {
            $endpoint = $this->buildZoneEndpoint($zoneName, '/notify');
            $response = $this->request('PUT', $endpoint);

            return $response && $response['responseCode'] === 200;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to notify zone {zone}: {error}', ['zone' => $zoneName, 'error' => $e->getMessage()]);
            return false;
        }
    }

    // ---------------------------------------------------------------
    // RRset operations
    // ---------------------------------------------------------------

    /**
     * Patch zone RRsets (add, modify, or delete records)
     *
     * @param string $zoneName Zone name (with trailing dot)
     * @param array $rrsets Array of RRset change objects
     * @return bool
     */
    public function patchZoneRRsets(string $zoneName, array $rrsets): bool
    {
        $this->lastWriteRejection = null;
        $this->lastWriteRejectionStatus = null;
        try {
            $endpoint = $this->buildZoneEndpoint($zoneName);
            $data = ['rrsets' => $rrsets];
            // A write moves the serial, which would lift the marker and send the next page view into
            // another multi-gigabyte read; the marker follows the zone to its new state instead
            $marked = $this->largeZones !== null && $this->largeZones->knows($zoneName);
            $this->logger->debug('patchZoneRRsets: endpoint={endpoint}, data={data}', ['endpoint' => $endpoint, 'data' => json_encode($data)]);
            $response = $this->request('PATCH', $endpoint, $data);
            $this->logger->debug('patchZoneRRsets: response={response}', ['response' => json_encode($response)]);
            $written = self::isWriteSuccess($response);
            if ($written && $marked) {
                $this->largeZones->carry($zoneName, $this->largeZoneState($zoneName));
            }

            return $written;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to patch RRsets for zone {zone}: {error}', ['zone' => $zoneName, 'error' => $e->getMessage()]);
            // A timed-out write may still land and move the serial; the next probe settles the state
            if (HttpClient::isTimeoutOrOversize($e) && $this->largeZones?->knows($zoneName)) {
                $this->largeZones->carry($zoneName, '?/' . $this->httpClient->getTimeout());
            }
            $this->lastWriteRejection = self::rejectionReason($e);
            $this->lastWriteRejectionStatus = $this->lastWriteRejection === null ? null : $e->getDetail('http_code');
            return false;
        }
    }

    /**
     * What PowerDNS said when it refused the last patchZoneRRsets() call, or null when
     * the call succeeded or failed without a PowerDNS verdict (transport, auth).
     */
    public function getLastWriteRejection(): ?string
    {
        return $this->lastWriteRejection;
    }

    /**
     * The HTTP status of the answer behind getLastWriteRejection(), or null without one.
     */
    public function getLastWriteRejectionStatus(): ?int
    {
        return $this->lastWriteRejectionStatus;
    }

    /**
     * The "error" text of a 4xx PowerDNS answer. Auth failures (401/403) and
     * transport errors say nothing about the record, so they yield null.
     */
    private static function rejectionReason(ApiErrorException $e): ?string
    {
        $status = $e->getDetail('http_code');
        if (!is_int($status) || $status < 400 || $status > 499 || $status === 401 || $status === 403) {
            return null;
        }

        $response = $e->getDetail('response');
        $reason = is_array($response) ? ($response['error'] ?? null) : null;

        return is_string($reason) && trim($reason) !== '' ? $reason : null;
    }

    // ---------------------------------------------------------------
    // Search
    // ---------------------------------------------------------------

    /**
     * Search zones, records and comments; a failed search reads as no results.
     *
     * @param string $query Search query (supports * and ? wildcards)
     * @param string $objectType Type filter: 'all', 'zone', 'record', 'comment'
     * @param int $max Maximum number of results
     * @return array Search results
     */
    public function searchData(string $query, string $objectType = 'all', int $max = 100): array
    {
        return $this->trySearchData($query, $objectType, $max) ?? [];
    }

    /**
     * Like searchData(), but null when PowerDNS did not answer, so a caller that must not
     * take a failed search for "no matches" can tell the two apart.
     *
     * @return array|null Search results, or null when the search failed
     */
    public function trySearchData(string $query, string $objectType = 'all', int $max = 100): ?array
    {
        try {
            $params = http_build_query([
                'q' => $query,
                'max' => $max,
                'object_type' => $objectType,
            ]);
            $endpoint = $this->buildEndpoint("/search-data?{$params}");
            $response = $this->searchCache[$endpoint] ?? $this->request('GET', $endpoint);
            $this->searchCache = self::rememberCapped($this->searchCache, $endpoint, $response);

            if ($response && $response['responseCode'] === 200) {
                return $response['data'] ?? [];
            }

            return null;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to search: {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    // ---------------------------------------------------------------
    // Autoprimary (supermaster) operations
    // ---------------------------------------------------------------

    /**
     * Get all autoprimaries
     *
     * @return array
     */
    public function getAutoprimaries(): array
    {
        try {
            $endpoint = $this->buildEndpoint("/autoprimaries");
            $response = $this->request('GET', $endpoint);

            if ($response && $response['responseCode'] === 200) {
                return $response['data'] ?? [];
            }

            return [];
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to get autoprimaries: {error}', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Add an autoprimary
     *
     * @param string $ip IP address
     * @param string $nameserver Nameserver hostname
     * @param string $account Account name
     * @return bool
     */
    public function addAutoprimary(string $ip, string $nameserver, string $account = ''): bool
    {
        try {
            $endpoint = $this->buildEndpoint("/autoprimaries");
            $data = [
                'ip' => $ip,
                'nameserver' => $nameserver,
                'account' => $account,
            ];
            $response = $this->request('POST', $endpoint, $data);

            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to add autoprimary: {error}', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Delete an autoprimary
     *
     * @param string $ip IP address
     * @param string $nameserver Nameserver hostname
     * @return bool
     */
    public function deleteAutoprimary(string $ip, string $nameserver): bool
    {
        try {
            $endpoint = $this->buildEndpoint("/autoprimaries/" . rawurlencode($ip) . "/" . rawurlencode($nameserver));
            $response = $this->request('DELETE', $endpoint);

            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to delete autoprimary: {error}', ['error' => $e->getMessage()]);
            return false;
        }
    }

    // ---------------------------------------------------------------
    // TSIG key operations
    // ---------------------------------------------------------------

    /**
     * Get all TSIG keys
     *
     * @return array
     */
    public function getTsigKeys(): array
    {
        try {
            $endpoint = $this->buildEndpoint("/tsigkeys");
            $response = $this->request('GET', $endpoint);

            if ($response && $response['responseCode'] === 200) {
                return $response['data'] ?? [];
            }

            return [];
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to get TSIG keys: {error}', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Create a TSIG key
     *
     * @param string $name Key name
     * @param string $algorithm Key algorithm (e.g., hmac-md5, hmac-sha256)
     * @param string $key Key material (empty to let server generate)
     * @return array|null Created key data or null on failure
     */
    public function createTsigKey(string $name, string $algorithm, string $key = ''): ?array
    {
        try {
            $endpoint = $this->buildEndpoint("/tsigkeys");
            $data = [
                'name' => $name,
                'algorithm' => $algorithm,
            ];
            if ($key !== '') {
                $data['key'] = $key;
            }
            $response = $this->request('POST', $endpoint, $data);

            if ($response && $response['responseCode'] === 201) {
                return $response['data'] ?? [];
            }

            return null;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to create TSIG key: {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Delete a TSIG key
     *
     * @param string $keyId TSIG key ID
     * @return bool
     */
    public function deleteTsigKey(string $keyId): bool
    {
        try {
            $endpoint = $this->buildEndpoint("/tsigkeys/" . rawurlencode($keyId));
            $response = $this->request('DELETE', $endpoint);

            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to delete TSIG key: {error}', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Update a TSIG key
     *
     * @param string $keyId TSIG key ID
     * @param array $data Key properties to update
     * @return bool
     */
    public function updateTsigKey(string $keyId, array $data): bool
    {
        try {
            $endpoint = $this->buildEndpoint("/tsigkeys/" . rawurlencode($keyId));
            $response = $this->request('PUT', $endpoint, $data);

            return $response && $response['responseCode'] === 200;
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to update TSIG key: {error}', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /* ------- Views (PowerDNS 5.0+) ------------------------------------ */

    /**
     * List all views configured on the server.
     *
     * @return array<int, string>
     */
    public function listViews(): array
    {
        try {
            $response = $this->request('GET', $this->buildEndpoint('/views'));
            if ($response && $response['responseCode'] === 200) {
                $views = $response['data']['views'] ?? [];
                return is_array($views) ? array_values(array_filter($views, 'is_string')) : [];
            }
            return [];
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to list views: {error}', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * List zones assigned to a specific view. Zone strings are returned in the
     * upstream "zone..variant" form (e.g. "example.com..trusted").
     *
     * @return array<int, string>
     */
    public function listViewZones(string $view): array
    {
        try {
            $response = $this->request('GET', $this->buildEndpoint('/views/' . rawurlencode($view)));
            if ($response && $response['responseCode'] === 200) {
                $zones = $response['data']['zones'] ?? [];
                return is_array($zones) ? array_values(array_filter($zones, 'is_string')) : [];
            }
            return [];
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to list zones for view {view}: {error}', ['view' => $view, 'error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Add a zone (in "zone..variant" form) to a view. Creates the view if it
     * doesn't exist yet, per upstream behaviour.
     */
    public function addZoneToView(string $view, string $zoneName): bool
    {
        try {
            $endpoint = $this->buildEndpoint('/views/' . rawurlencode($view));
            $response = $this->request('POST', $endpoint, ['name' => $zoneName]);
            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to add zone {zone} to view {view}: {error}', ['zone' => $zoneName, 'view' => $view, 'error' => $e->getMessage()]);
            return false;
        }
    }

    public function removeZoneFromView(string $view, string $zoneName): bool
    {
        try {
            $endpoint = $this->buildEndpoint('/views/' . rawurlencode($view) . '/' . DnsHelper::powerdnsZoneId($zoneName));
            $response = $this->request('DELETE', $endpoint);
            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to remove zone {zone} from view {view}: {error}', ['zone' => $zoneName, 'view' => $view, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /* ------- Networks (PowerDNS 5.0+) --------------------------------- */

    /**
     * List all network -> view mappings. Each entry is of the form
     * ['network' => '192.168.0.0/16', 'view' => 'trusted'].
     *
     * @return array<int, array{network: string, view: string}>
     */
    public function listNetworks(): array
    {
        try {
            $response = $this->request('GET', $this->buildEndpoint('/networks'));
            if ($response && $response['responseCode'] === 200) {
                $networks = $response['data']['networks'] ?? [];
                if (!is_array($networks)) {
                    return [];
                }
                $out = [];
                foreach ($networks as $entry) {
                    if (is_array($entry) && isset($entry['network'], $entry['view'])) {
                        $out[] = [
                            'network' => (string) $entry['network'],
                            'view' => (string) $entry['view'],
                        ];
                    }
                }
                return $out;
            }
            return [];
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to list networks: {error}', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Assign a CIDR block to a view. PowerDNS expects the CIDR in path form,
     * e.g. PUT /networks/192.168.0.0/16.
     */
    public function setNetworkView(string $cidr, string $view): bool
    {
        try {
            $endpoint = $this->buildEndpoint('/networks/' . $cidr);
            $response = $this->request('PUT', $endpoint, ['view' => $view]);
            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to set network {cidr} -> view {view}: {error}', ['cidr' => $cidr, 'view' => $view, 'error' => $e->getMessage()]);
            return false;
        }
    }

    public function deleteNetwork(string $cidr): bool
    {
        try {
            $endpoint = $this->buildEndpoint('/networks/' . $cidr);
            $response = $this->request('DELETE', $endpoint);
            return self::isWriteSuccess($response);
        } catch (ApiErrorException $e) {
            $this->logger->error('Failed to delete network {cidr}: {error}', ['cidr' => $cidr, 'error' => $e->getMessage()]);
            return false;
        }
    }
}
