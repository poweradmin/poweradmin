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

namespace Poweradmin\Domain\Service;

use Poweradmin\Application\Service\DnssecProviderFactory;
use Poweradmin\Application\Service\RecordCommentService;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Exception;
use PDO;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Poweradmin\Infrastructure\Database\TableNameService;
use Poweradmin\Infrastructure\Database\PdnsTable;
use Poweradmin\Domain\Service\DnsBackendProvider;

class ReverseRecordCreator
{
    private PDO $db;
    private ConfigurationManager $config;
    private LegacyLogger $logger;
    private DnsRecord $dnsRecord;
    private ?RecordCommentService $recordCommentService;
    private ?DnsBackendProvider $backendProvider;
    private IpAddressRetriever $ipAddressRetriever;
    private UserContextService $userContextService;

    public function __construct(
        PDO $db,
        ConfigurationManager $config,
        LegacyLogger $logger,
        DnsRecord $dnsRecord,
        ?RecordCommentService $recordCommentService = null,
        ?DnsBackendProvider $backendProvider = null
    ) {
        $this->db = $db;
        $this->config = $config;
        $this->logger = $logger;
        $this->dnsRecord = $dnsRecord;
        $this->recordCommentService = $recordCommentService;
        $this->backendProvider = $backendProvider;
        $this->ipAddressRetriever = new IpAddressRetriever($_SERVER);
        $this->userContextService = new UserContextService();
    }

    private function isApiBackend(): bool
    {
        return $this->backendProvider !== null && $this->backendProvider->isApiBackend();
    }

    private function createRecordRepository(): \Poweradmin\Domain\Repository\RecordRepositoryInterface
    {
        if ($this->backendProvider !== null) {
            return (new \Poweradmin\Application\Service\RepositoryFactory($this->db, $this->config, $this->backendProvider))->createRecordRepository();
        }
        return new \Poweradmin\Infrastructure\Repository\SqlRecordRepository($this->db, $this->config);
    }

    public function createReverseRecord($name, $type, $content, int $zone_id, $ttl, $prio, string $comment = '', string $account = ''): array
    {
        $isReverseRecordAllowed = $this->config->get('interface', 'add_reverse_record');

        if (!$name || !$isReverseRecordAllowed) {
            return $this->createErrorResponse('The name is missing or reverse record creation is not allowed.');
        }

        $contentRev = $this->getContentRev($type, $content);
        $zoneRevId = $this->dnsRecord->getBestMatchingZoneIdFromName($contentRev);

        if ($zoneRevId === -1) {
            return $this->createErrorResponse(sprintf(_('There is no matching reverse-zone for: %s.'), $contentRev));
        }

        $zone_name = $this->dnsRecord->getDomainNameById($zone_id);
        $fqdn_name = DnsHelper::restoreZoneSuffix($name, $zone_name);

        // Check for duplicate PTR record before attempting to add
        $existingPtrRecords = $this->getExistingPtrRecords($zoneRevId, $contentRev);
        if ($this->ptrRecordExists($zoneRevId, $contentRev, $fqdn_name, $existingPtrRecords)) {
            return $this->createErrorResponse(sprintf(_('A PTR record for %s pointing to %s already exists.'), $contentRev, $fqdn_name));
        }

        $hasExistingRecords = !empty($existingPtrRecords);

        $isRecordAdded = $this->addReverseRecord($zone_id, $zoneRevId, $name, $contentRev, $ttl, $prio, $comment, $account);
        if (is_string($isRecordAdded)) {
            return $this->createErrorResponse($isRecordAdded);
        }

        if ($isRecordAdded) {
            if ($hasExistingRecords) {
                // Return success with warning about existing PTR records
                return $this->createWarningResponse(
                    sprintf(
                        _('Reverse record added. Warning: A PTR record for %s already exists pointing to: %s. Having multiple PTR records for the same IP is not recommended.'),
                        $contentRev,
                        implode(', ', $existingPtrRecords)
                    )
                );
            }
            return $this->createSuccessResponse('Reverse record added');
        }

        return $this->createErrorResponse('Failed to create a reverse record due to an unknown error.');
    }

    public function getContentRev($type, $content): ?string
    {
        if ($type === RecordType::A) {
            $content_array = preg_split("/\./", $content);
            return sprintf("%d.%d.%d.%d.in-addr.arpa", $content_array[3], $content_array[2], $content_array[1], $content_array[0]);
        } elseif ($type === RecordType::AAAA) {
            return DnsRecord::convertIPv6AddrToPtrRec($content);
        }
        return null;
    }

    /**
     * Find and delete the corresponding PTR record for a given A or AAAA record
     *
     * @param string $type Record type (A or AAAA)
     * @param string $content IP address from A/AAAA record
     * @param string $name Hostname from A/AAAA record
     * @return bool True if a matching PTR record was found and deleted
     */
    public function deleteReverseRecord($type, $content, $name): bool
    {
        if ($type !== RecordType::A && $type !== RecordType::AAAA) {
            return false;
        }

        $contentRev = $this->getContentRev($type, $content);
        if ($contentRev === null) {
            return false;
        }
        $name = rtrim((string)$name, '.');

        if ($this->isApiBackend()) {
            $zoneRevId = $this->dnsRecord->getBestMatchingZoneIdFromName($contentRev);
            if ($zoneRevId === -1) {
                return false;
            }
            $records = $this->backendProvider->getRecordsByZoneId($zoneRevId, 'PTR');
            foreach ($records as $r) {
                if (strcasecmp((string)$r['name'], $contentRev) === 0 && strcasecmp(rtrim((string)$r['content'], '.'), $name) === 0) {
                    $recordId = $r['id'] ?? 0;
                    if (!empty($recordId) && $this->dnsRecord->deleteRecord($recordId)) {
                        $this->recordCommentService?->deleteCommentByRecordId($recordId);
                        if ($this->config->get('dnssec', 'enabled')) {
                            $zone_name = $this->dnsRecord->getDomainNameById($zoneRevId);
                            $dnssecProvider = DnssecProviderFactory::create($this->db, $this->config);
                            DnssecProviderFactory::rectifyWrittenZone($dnssecProvider, $this->config, $zone_name);
                        }
                        return true;
                    }
                }
            }
            return false;
        }

        $tableNameService = new TableNameService($this->config);
        $records_table = $tableNameService->getTable(PdnsTable::RECORDS);

        // Look for a PTR record pointing to this name
        $query = "SELECT id, domain_id, name FROM $records_table
                  WHERE type = 'PTR' AND name = ?
                  AND LOWER(content) IN (?, ?)";

        $stmt = $this->db->prepare($query);
        $lowerName = strtolower($name);
        $stmt->execute([$contentRev, $lowerName, "$lowerName."]);

        $result = $stmt->fetch();
        if ($result) {
            $recordId = (int)$result['id'];
            $domainId = $result['domain_id'];

            $dnsRecord = new DnsRecord($this->db, $this->config);
            if ($dnsRecord->deleteRecord($recordId)) {
                $this->recordCommentService?->deleteCommentByRecordId($recordId);
                $this->recordCommentService?->deleteLeftoverComment($this->createRecordRepository(), (int)$domainId, (string)$result['name'], RecordType::PTR);

                $dnsRecord->updateSOASerial($domainId);

                if ($this->config->get('dnssec', 'enabled')) {
                    $zone_name = $dnsRecord->getDomainNameById($domainId);
                    $dnssecProvider = DnssecProviderFactory::create($this->db, $this->config);
                    DnssecProviderFactory::rectifyWrittenZone($dnssecProvider, $this->config, $zone_name);
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Find and delete the corresponding A or AAAA record for a given PTR record
     *
     * @param string $ptrName PTR record name (e.g., 1.0.168.192.in-addr.arpa)
     * @param string $ptrContent PTR record content (hostname)
     * @return bool True if a matching A/AAAA record was found and deleted
     */
    public function deleteForwardRecord(string $ptrName, string $ptrContent): bool
    {
        // Extract IP address from PTR name
        $ipAddress = $this->extractIpFromPtrName($ptrName);
        if ($ipAddress === null) {
            return false;
        }

        // Determine record type based on IP address format
        $recordType = filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? RecordType::A : RecordType::AAAA;

        // Remove trailing dot from PTR content if present
        $hostname = rtrim($ptrContent, '.');

        if ($this->isApiBackend()) {
            // An IPv6 address has many spellings, so AAAA records are searched by name; the rest is filtered here
            $query = $recordType === RecordType::AAAA ? strtolower($hostname) : $ipAddress;
            $result = $this->backendProvider->searchDnsData($query, 'record', 10000, true);
            foreach ($result['records'] ?? [] as $r) {
                if ($r['type'] === $recordType && DnsFormatter::sameContent($recordType, (string)$r['content'], $ipAddress) && strcasecmp(rtrim((string)$r['name'], '.'), $hostname) === 0) {
                    $recordId = $r['id'] ?? 0;
                    $domainId = $r['domain_id'] ?? 0;
                    if (!empty($recordId) && $this->dnsRecord->deleteRecord($recordId)) {
                        $this->recordCommentService?->deleteCommentByRecordId($recordId);
                        if ($this->config->get('dnssec', 'enabled') && !empty($domainId)) {
                            $zone_name = $this->dnsRecord->getDomainNameById($domainId);
                            $dnssecProvider = DnssecProviderFactory::create($this->db, $this->config);
                            DnssecProviderFactory::rectifyWrittenZone($dnssecProvider, $this->config, $zone_name);
                        }
                        return true;
                    }
                }
            }
            return false;
        }

        $tableNameService = new TableNameService($this->config);
        $records_table = $tableNameService->getTable(PdnsTable::RECORDS);

        // PowerDNS only searches for lower case names; LOWER(name) would bypass the index on that column
        $query = "SELECT id, domain_id, name, content FROM $records_table
                  WHERE type = ? AND name IN (?, ?, ?, ?)";

        $stmt = $this->db->prepare($query);
        $lowerHostname = strtolower($hostname);
        $stmt->execute([$recordType, $hostname, "$hostname.", $lowerHostname, "$lowerHostname."]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $result) {
            if (!DnsFormatter::sameContent($recordType, (string)$result['content'], $ipAddress)) {
                continue;
            }
            $recordId = (int)$result['id'];
            $domainId = $result['domain_id'];

            $dnsRecord = new DnsRecord($this->db, $this->config);
            if ($dnsRecord->deleteRecord($recordId)) {
                $this->recordCommentService?->deleteCommentByRecordId($recordId);
                $this->recordCommentService?->deleteLeftoverComment($this->createRecordRepository(), (int)$domainId, (string)$result['name'], $recordType);

                $dnsRecord->updateSOASerial($domainId);

                if ($this->config->get('dnssec', 'enabled')) {
                    $zone_name = $dnsRecord->getDomainNameById($domainId);
                    $dnssecProvider = DnssecProviderFactory::create($this->db, $this->config);
                    DnssecProviderFactory::rectifyWrittenZone($dnssecProvider, $this->config, $zone_name);
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Extract IP address from PTR record name
     *
     * @param string $ptrName PTR record name (e.g., 1.0.168.192.in-addr.arpa or x.x.x.x.ip6.arpa)
     * @return string|null IP address or null if extraction fails
     */
    private function extractIpFromPtrName(string $ptrName): ?string
    {
        $ptrName = strtolower($ptrName);

        // Handle IPv4 PTR records (e.g., 1.0.168.192.in-addr.arpa)
        if (str_ends_with($ptrName, '.in-addr.arpa')) {
            $octets = explode('.', str_replace('.in-addr.arpa', '', $ptrName));
            if (count($octets) === 4) {
                return implode('.', array_reverse($octets));
            }
        }

        // Handle IPv6 PTR records (e.g., b.a.9.8.7.6.5.0.4.0.0.3.2.0.0.1.0.0.0.0.0.0.0.0.0.0.0.0.1.2.3.4.ip6.arpa)
        if (str_ends_with($ptrName, '.ip6.arpa')) {
            $nibbles = explode('.', str_replace('.ip6.arpa', '', $ptrName));
            if (count($nibbles) === 32) {
                $reversedNibbles = array_reverse($nibbles);
                $ipv6 = '';
                for ($i = 0; $i < 32; $i += 4) {
                    if ($i > 0) {
                        $ipv6 .= ':';
                    }
                    $ipv6 .= $reversedNibbles[$i] . $reversedNibbles[$i + 1] . $reversedNibbles[$i + 2] . $reversedNibbles[$i + 3];
                }
                return $ipv6;
            }
        }

        return null;
    }

    /**
     * @return bool|string true when added, or the refusal message when the reverse zone may not be edited
     */
    private function addReverseRecord(int $zone_id, $zone_rev_id, $name, $content_rev, $ttl, $prio, string $comment, string $account): bool|string
    {
        $zone_name = $this->dnsRecord->getDomainNameById($zone_id);
        $fqdn_name = DnsHelper::restoreZoneSuffix($name, $zone_name);

        // Duplicate check moved to the main createReverseRecord method

        try {
            $isAdded = $this->dnsRecord->addRecord($zone_rev_id, $content_rev, 'PTR', $fqdn_name, $ttl, $prio);
        } catch (Exception $e) {
            // Permission refusals are thrown before the write; the forward record already exists, so report instead of failing
            return $e->getMessage();
        }

        if ($isAdded) {
            // Determine username for logging - API auth uses userid without userlogin
            $username = $this->userContextService->getLoggedInUsername() ?? 'api_user_' . ($this->userContextService->getLoggedInUserId() ?? 'unknown');

            $this->logger->logInfo(sprintf(
                'client_ip:%s user:%s operation:add_record record_type:PTR record:%s content:%s ttl:%s priority:%s',
                $this->ipAddressRetriever->getClientIp() ?: 'unknown',
                LegacyLogger::encodeUser($username),
                LegacyLogger::value($content_rev),
                LegacyLogger::value($fqdn_name),
                $ttl,
                $prio
            ), $zone_id);

            if ($this->config->get('dnssec', 'enabled')) {
                $dnssecProvider = DnssecProviderFactory::create($this->db, $this->config);
                DnssecProviderFactory::rectifyWrittenZone($dnssecProvider, $this->config, $zone_name);
            }

            return true;
        }

        return false;
    }

    private function createSuccessResponse(string $message): array
    {
        return [
            'success' => true,
            'type' => 'success',
            'message' => $message,
        ];
    }

    private function createWarningResponse(string $message): array
    {
        return [
            'success' => true,
            'type' => 'warning',
            'message' => $message,
        ];
    }

    private function createErrorResponse(string $message): array
    {
        return [
            'success' => false,
            'type' => 'error',
            'message' => $message,
        ];
    }

    /**
     * Check if an identical PTR record already exists
     *
     * @param int $zone_id Domain ID
     * @param string $name Record name
     * @param string $content Record content
     * @param string[] $existingContents Hostnames the name already points to
     * @return bool True if identical record exists
     */
    private function ptrRecordExists(int $zone_id, string $name, string $content, array $existingContents): bool
    {
        // Hostnames ignore letter case and may be stored with a trailing dot; a plain SQL match misses both
        foreach ($existingContents as $existing) {
            if (strcasecmp(rtrim((string)$existing, '.'), rtrim($content, '.')) === 0) {
                return true;
            }
        }

        $recordRepository = $this->createRecordRepository();
        return $recordRepository->recordExists($zone_id, $name, 'PTR', $content);
    }

    /**
     * Get all existing PTR records for a given reverse domain name
     *
     * @param int $zone_id Domain ID
     * @param string $name Reverse domain name (e.g., "1.168.192.in-addr.arpa")
     * @return array Array of existing PTR record contents (hostnames)
     */
    private function getExistingPtrRecords(int $zone_id, string $name): array
    {
        $records = $this->backendProvider !== null
            ? $this->backendProvider->getRecordsByName($zone_id, $name, 'PTR')
            : $this->createRecordRepository()->getRecordsByDomainId($zone_id, 'PTR');
        $contents = [];
        foreach ($records as $r) {
            if ($r['name'] === $name) {
                $contents[] = $r['content'];
            }
        }
        return $contents;
    }
}
