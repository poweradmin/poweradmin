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

use PDO;
use Poweradmin\Infrastructure\Service\ZoneSyncService;
use Poweradmin\Domain\Model\RecordRow;
use Poweradmin\Domain\Model\ZoneSummary;
use Poweradmin\Domain\Port\ActorInterface;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Service\Zone\ZoneCountService;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Domain\Utility\DnsIdnService;
use Poweradmin\Infrastructure\Utility\ResultPaginator;
use Poweradmin\Domain\Port\RecordSearchInterface;
use Poweradmin\Domain\Port\SessionInterface;
use Poweradmin\Domain\Port\ZoneSearchInterface;
use Poweradmin\Infrastructure\Repository\AccountOwnerLookup;
use Psr\Log\LoggerInterface;

/**
 * Orchestration service for DNS data reads.
 *
 * In SQL mode, delegates to existing repositories (zero behavioral change).
 * In API mode, fetches DNS data from the PowerDNS API via DnsBackendProviderInterface
 * and enriches it with Poweradmin metadata (ownership, comments, templates)
 * from SQL.
 */
class DnsDataService
{
    private DnsBackendProviderInterface $backendProvider;
    private ActorInterface $actor;
    private ?ZoneSyncService $zoneSyncService = null;
    private RepositoryFactory $repositoryFactory;
    private ?ZoneSearchInterface $zoneSearch = null;
    private ?RecordSearchInterface $recordSearch = null;

    public function __construct(
        RepositoryFactory $repositoryFactory,
        DnsBackendProviderInterface $backendProvider,
        PDO $db,
        ActorInterface $actor,
        SessionInterface $session,
        ?AccountOwnerLookup $accountOwners = null,
        ?LoggerInterface $logger = null
    ) {
        $this->repositoryFactory = $repositoryFactory;
        $this->backendProvider = $backendProvider;
        $this->actor = $actor;

        if ($backendProvider->isApiBackend()) {
            $this->zoneSyncService = new ZoneSyncService($db, $backendProvider, $session, 300, $logger, accountOwners: $accountOwners);
        }
    }

    /**
     * Check if the API backend is active.
     */
    public function isApiBackend(): bool
    {
        return $this->backendProvider->isApiBackend();
    }

    // ---------------------------------------------------------------
    // Forward zone listing
    // ---------------------------------------------------------------

    /**
     * Get forward zones with ownership, pagination, and optional enrichment.
     *
     * In SQL mode, delegates to DomainRepository::getZones().
     * In API mode, fetches from backend and enriches with Poweradmin metadata.
     *
     * @param string $perm 'own' or 'all'
     * @param int $userId Current user ID
     * @param string $letterStart Starting letter filter ('all', single letter, '1' for digits)
     * @param int $rowStart Pagination offset
     * @param int $rowAmount Rows per page
     * @param string $sortBy Sort column
     * @param string $sortDirection 'ASC' or 'DESC'
     * @param bool $showSerial Include SOA serial
     * @param bool $showTemplate Include zone template name
     * @return array<string, ZoneSummary> Keyed by domain name
     */
    public function getForwardZones(
        string $perm,
        int $userId,
        string $letterStart,
        int $rowStart,
        int $rowAmount,
        string $sortBy,
        string $sortDirection,
        bool $showSerial = false,
        bool $showTemplate = false,
        bool $includeRecordCount = true
    ): array {
        $domainRepository = $this->repositoryFactory->createDomainRepository();
        return $domainRepository->getZones(
            $perm,
            $userId,
            $letterStart,
            $rowStart,
            $rowAmount,
            $sortBy,
            $sortDirection,
            true,
            $showSerial,
            $showTemplate,
            true,
            $includeRecordCount
        );
    }

    // ---------------------------------------------------------------
    // Reverse zone listing
    // ---------------------------------------------------------------

    /**
     * Get reverse zones with ownership, pagination, and optional enrichment.
     *
     * In SQL mode, delegates to DbZoneRepository::getReverseZones().
     * In API mode, fetches from backend and enriches with Poweradmin metadata.
     *
     * @param string $perm 'own' or 'all'
     * @param int $userId Current user ID
     * @param string $reverseType 'all', 'ipv4', 'ipv6'
     * @param int $offset Pagination offset
     * @param int $limit Rows per page
     * @param string $sortBy Sort column
     * @param string $sortDirection 'ASC' or 'DESC'
     * @param bool $showSerial Include SOA serial
     * @param bool $showTemplate Include zone template name
     * @return array<string, ZoneSummary> Keyed by domain name
     */
    public function getReverseZones(
        string $perm,
        int $userId,
        string $reverseType,
        int $offset,
        int $limit,
        string $sortBy,
        string $sortDirection,
        bool $showSerial = false,
        bool $showTemplate = false,
        bool $includeRecordCount = true
    ): array {
        $zoneRepository = $this->repositoryFactory->createZoneRepository();
        return $zoneRepository->getReverseZones(
            $perm,
            $userId,
            $reverseType,
            $offset,
            $limit,
            $sortBy,
            $sortDirection,
            false,
            $showSerial,
            $showTemplate,
            true,
            $includeRecordCount
        );
    }

    // ---------------------------------------------------------------
    // Zone counts
    // ---------------------------------------------------------------

    /**
     * Count zones matching criteria.
     *
     * Delegates to the zone repository through ZoneCountService.
     *
     * @param string $perm 'own' or 'all'
     * @param string $letterStart Starting letter filter
     * @param string $zoneType 'forward', 'reverse', or 'all'
     * @return int
     */
    public function countZones(string $perm, string $letterStart = 'all', string $zoneType = 'forward'): int
    {
        $zoneCountService = new ZoneCountService($this->repositoryFactory->createZoneRepository(), $this->actor);
        return $zoneCountService->countZones($perm, $letterStart, $zoneType);
    }

    /**
     * Get reverse zone counts (all, ipv4, ipv6) in a single call.
     *
     * In SQL mode, delegates to DbZoneRepository::getReverseZoneCounts().
     * In API mode, computes from the full zone list.
     *
     * @param string $perm 'own' or 'all'
     * @param int $userId Current user ID
     * @return array{count_all: int, count_ipv4: int, count_ipv6: int}
     */
    public function getReverseZoneCounts(string $perm, int $userId): array
    {
        $this->zoneSyncService?->syncIfStale();
        $zoneRepository = $this->repositoryFactory->createZoneRepository();
        return $zoneRepository->getReverseZoneCounts($perm, $userId);
    }

    // ---------------------------------------------------------------
    // Starting letters
    // ---------------------------------------------------------------

    /**
     * Get distinct starting letters for forward zones.
     *
     * In SQL mode, delegates to DbZoneRepository::getDistinctStartingLetters().
     * In API mode, computes from the full zone list.
     *
     * @param int $userId Current user ID
     * @param bool $viewOthers Whether user can view others' zones
     * @return array Unique starting letters
     */
    public function getDistinctStartingLetters(int $userId, bool $viewOthers): array
    {
        $this->zoneSyncService?->syncIfStale();
        $zoneRepository = $this->repositoryFactory->createZoneRepository();
        return $zoneRepository->getDistinctStartingLetters($userId, $viewOthers);
    }

    // ---------------------------------------------------------------
    // Zone records
    // ---------------------------------------------------------------

    /**
     * Get records for a zone.
     *
     * In SQL mode, delegates to existing record repository methods.
     * In API mode, fetches from backend with in-memory filtering/pagination.
     *
     * @param int $zoneId Zone ID
     * @param string $zoneName Zone name
     * @param int $rowStart Pagination offset
     * @param int $rowAmount Rows per page
     * @param string $sortBy Sort column
     * @param string $sortDirection 'ASC' or 'DESC'
     * @param bool $includeComments Include per-record comments
     * @param string $searchTerm Search in name/content
     * @param string $typeFilter Exact type match
     * @param string $contentFilter Content substring search
     * @return array{records: array, total: int, failed: bool} `failed` is set when the zone holds
     *         records but none could be read (API backend), in which case the total is 0
     */
    public function getZoneRecords(
        int $zoneId,
        string $zoneName,
        int $rowStart,
        int $rowAmount,
        string $sortBy,
        string $sortDirection,
        bool $includeComments = false,
        string $searchTerm = '',
        string $typeFilter = '',
        string $contentFilter = ''
    ): array {
        return $this->getFilteredRecordsForZone(
            $zoneId,
            $rowStart,
            $rowAmount,
            $sortBy,
            $sortDirection,
            $includeComments,
            $searchTerm,
            $typeFilter,
            $contentFilter
        );
    }

    /**
     * The records at one name of a zone too large to list, read as a single RRset. The name is
     * completed the way the add form completes it: a relative name gets the zone appended, a name
     * already ending in the zone stays, '@' is the apex. A wildcard owner such as `*.example.com`
     * is an ordinary name here and matches only itself.
     *
     * @param string $type Record type to look at, or '' for every type at the name
     * @return array{records: list<RecordRow>, total: int, name: string, failed: bool} `name` is the full name
     *         that was read; `failed` means PowerDNS could not answer, which is not the same as no records
     */
    public function lookupZoneRecords(
        int $zoneId,
        string $zoneName,
        string $name,
        string $type,
        bool $includeComments,
        string $sortBy,
        string $sortDirection,
        int $rowStart,
        int $rowAmount
    ): array {
        // PowerDNS stores names in lower case and echoes the query's case, which would change the record ids
        $fullName = strtolower(DnsHelper::restoreZoneSuffix(DnsIdnService::toPunycode(trim($name)), $zoneName));
        // A name that cannot exist is a miss without asking PowerDNS, which would answer it with an error
        if (strlen($fullName) > 253 || preg_match('/\s|\.\.|^\.|[^.]{64}/', $fullName) === 1) {
            return ['records' => [], 'total' => 0, 'name' => $fullName, 'failed' => false];
        }

        $records = $this->backendProvider->readRecordsByName($zoneId, $fullName, $type === '' ? null : $type);
        if ($records === null) {
            return ['records' => [], 'total' => 0, 'name' => $fullName, 'failed' => true];
        }
        // Empty non-terminals carry no type
        $records = array_values(array_filter($records, static fn(array $r): bool => !empty($r['type'])));
        $total = count($records);

        $records = ResultPaginator::sortRecords($records, $sortBy, $sortDirection, $zoneName);
        $records = ResultPaginator::paginate($records, $rowStart, $rowAmount);
        if (!$includeComments) {
            $records = array_map(static function (array $record): array {
                unset($record['api_comment'], $record['api_comment_account'], $record['api_comment_modified_at']);
                return $record;
            }, $records);
        }

        return ['records' => array_map(RecordRow::fromRow(...), $records), 'total' => $total, 'name' => $fullName, 'failed' => false];
    }

    // ---------------------------------------------------------------
    // Search
    // ---------------------------------------------------------------

    /**
     * Search zones through the backend's search; an 'own' view is limited to
     * the logged-in user's zones.
     */
    public function searchZones(
        array $parameters,
        string $permissionView,
        string $sortBy,
        string $sortDirection,
        int $rowAmount,
        bool $includeComments,
        int $page
    ): array {
        // Search results carry local zone ids, so a fresh install needs the zones table filled first
        $this->zoneSyncService?->syncIfStale();
        return $this->zoneSearch()->searchZones(
            $parameters,
            $permissionView,
            $this->actor->userId(),
            $sortBy,
            $sortDirection,
            $rowAmount,
            $includeComments,
            $page
        );
    }

    /**
     * Get total count of matching zones for search.
     */
    public function searchZonesTotalCount(array $parameters, string $permissionView): int
    {
        return $this->zoneSearch()->getTotalZones($parameters, $permissionView, $this->actor->userId());
    }

    /**
     * Search records through the backend's search. Rows carry `disabled` as a bool
     * in both modes; an 'own' view is limited to the logged-in user's zones.
     */
    public function searchRecords(
        array $parameters,
        string $permissionView,
        string $sortBy,
        string $sortDirection,
        bool $groupRecords,
        int $rowAmount,
        bool $includeComments,
        int $page
    ): array {
        $this->zoneSyncService?->syncIfStale();
        return $this->recordSearch()->searchRecords(
            $parameters,
            $permissionView,
            $this->actor->userId(),
            $sortBy,
            $sortDirection,
            $groupRecords,
            $rowAmount,
            $includeComments,
            $page
        );
    }

    /**
     * Get total count of matching records for search.
     */
    public function searchRecordsTotalCount(array $parameters, string $permissionView, bool $groupRecords): int
    {
        return $this->recordSearch()->getTotalRecords($parameters, $permissionView, $this->actor->userId(), $groupRecords);
    }

    /**
     * Whether the last record search listed only part of the comment matches (API backend zone cap).
     */
    public function searchRecordsCommentsTruncated(): bool
    {
        return $this->recordSearch()->commentMatchesTruncated();
    }

    private function zoneSearch(): ZoneSearchInterface
    {
        return $this->zoneSearch ??= $this->repositoryFactory->createZoneSearch();
    }

    private function recordSearch(): RecordSearchInterface
    {
        return $this->recordSearch ??= $this->repositoryFactory->createRecordSearch();
    }

    // ---------------------------------------------------------------
    // Private: SQL-mode record fetching
    // ---------------------------------------------------------------

    /**
     * Get filtered records for a zone using the repository.
     *
     * @return array{records: array, total: int, failed: bool}
     */
    private function getFilteredRecordsForZone(
        int $zoneId,
        int $rowStart,
        int $rowAmount,
        string $sortBy,
        string $sortDirection,
        bool $includeComments,
        string $searchTerm,
        string $typeFilter,
        string $contentFilter
    ): array {
        $recordRepository = $this->repositoryFactory->createRecordRepository();
        $hasFilters = !empty($searchTerm) || !empty($typeFilter) || !empty($contentFilter);
        $failed = false;

        if ($hasFilters) {
            $records = $recordRepository->getFilteredRecords(
                $zoneId,
                $rowStart,
                $rowAmount,
                $sortBy,
                $sortDirection,
                $includeComments,
                $searchTerm,
                $typeFilter,
                $contentFilter
            );
            $total = $recordRepository->getFilteredRecordCount(
                $zoneId,
                $includeComments,
                $searchTerm,
                $typeFilter,
                $contentFilter
            );
            // An empty filtered page of a zone whose body was never delivered is a failed read, not no match
            $failed = $records === [] && $this->backendProvider->isApiBackend()
                && $this->backendProvider->getHeldZoneRecords($zoneId, $this->backendProvider->getZoneNameById($zoneId) ?? '') === []
                && $this->backendProvider->zoneHasRecords($zoneId);
        } else {
            // Use getRecordsFromDomainId for unfiltered requests to preserve
            // special SOA-first, NS-second, apex-third ordering
            $records = $recordRepository->getRecordsFromDomainId(
                $zoneId,
                $rowStart,
                $rowAmount,
                $sortBy,
                $sortDirection,
                $includeComments
            );
            // The API backend counts only from a body it already holds, which a page of records implies
            $total = $recordRepository->countZoneRecords($zoneId) ?? count($records);
            // PowerDNS 5.2 counts without a body, so a failed read would otherwise show a total over no rows
            // An empty page past the end of a listed zone has a total no larger than its offset
            $failed = $records === [] && !($total > 0 && $total <= $rowStart) && $this->backendProvider->isApiBackend()
                && $this->backendProvider->zoneHasRecords($zoneId);
            if ($failed) {
                $total = 0;
            }
        }

        return ['records' => $records, 'total' => $total, 'failed' => $failed];
    }
}
