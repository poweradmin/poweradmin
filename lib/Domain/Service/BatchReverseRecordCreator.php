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

namespace Poweradmin\Domain\Service;

use Closure;
use Exception;
use Poweradmin\Application\Service\DnssecProviderFactory;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Domain\Service\DnsValidation\IPAddressValidator;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use PDO;
use Poweradmin\Infrastructure\Logger\LegacyLogger;
use Poweradmin\Infrastructure\Utility\IpAddressRetriever;
use Poweradmin\Domain\Repository\RecordRepositoryInterface;
use Poweradmin\Infrastructure\Repository\SqlRecordRepository;
use Poweradmin\Domain\Utility\IpHelper;

class BatchReverseRecordCreator
{
    private PDO $db;
    private ConfigurationManager $config;
    private LegacyLogger $logger;
    private DnsRecord $dnsRecord;
    private IPAddressValidator $ipValidator;
    private RecordRepositoryInterface $recordRepository;
    private RecordMatchingService $recordMatchingService;
    private IpAddressRetriever $ipAddressRetriever;
    private UserContextService $userContextService;
    private Closure $zoneEditCheck;
    /** @var array<int, bool> */
    private array $zoneEditCache = [];

    public function __construct(
        PDO $db,
        ConfigurationManager $config,
        LegacyLogger $logger,
        DnsRecord $dnsRecord,
        ?IPAddressValidator $ipValidator = null,
        ?RecordRepositoryInterface $recordRepository = null,
        ?Closure $zoneEditCheck = null
    ) {
        $this->db = $db;
        $this->config = $config;
        $this->logger = $logger;
        $this->dnsRecord = $dnsRecord;
        $this->ipValidator = $ipValidator ?? new IPAddressValidator();
        $this->recordRepository = $recordRepository ?? new SqlRecordRepository($db, $config);
        $this->recordMatchingService = new RecordMatchingService($dnsRecord, $this->recordRepository);
        $this->ipAddressRetriever = new IpAddressRetriever($_SERVER);
        $this->userContextService = new UserContextService();
        $this->zoneEditCheck = $zoneEditCheck ?? fn(int $zoneId): bool => $this->callerCanEditZone($zoneId);
    }

    private function callerCanEditZone(int $zoneId): bool
    {
        $userId = $this->userContextService->getLoggedInUserId();
        if ($userId === null) {
            return false;
        }

        return UserManager::verifyPermission($this->db, 'zone_content_edit_others')
            || UserManager::canUserPerformZoneAction($this->db, $userId, $zoneId, 'zone_content_edit_own')
            || UserManager::canUserPerformZoneAction($this->db, $userId, $zoneId, 'zone_content_edit_own_as_client');
    }

    /** Checked before any PTR lookup so skip counts cannot reveal PTRs in zones the caller cannot edit. */
    private function canEditReverseZone(int $zoneId): bool
    {
        return $this->zoneEditCache[$zoneId] ??= (bool)($this->zoneEditCheck)($zoneId);
    }

    /**
     * Create PTR records for an IPv4 network
     *
     * @param string $networkPrefix The IPv4 network with CIDR (e.g., "192.168.1.0/24" or "10.0.0.0/20")
     * @param string $hostPrefix The hostname prefix to use for records (e.g., "host")
     * @param string $domain The domain suffix for PTR records (e.g., "example.com")
     * @param string $zone_id The ID of the reverse zone
     * @param int $ttl TTL for the PTR records
     * @param int $prio Priority for the records
     * @param string $comment Optional comment for the records
     * @param string $account Optional account name
     * @param bool $createForwardRecords Whether to create corresponding A/AAAA records in forward zone
     * @param bool $onlyMatchingRecords Whether to create PTRs only for existing A records
     * @param int|null $forwardTtl Optional separate TTL for the auto-created forward A records; falls back to $ttl when null
     * @param int|null $matchingPtrTtl Optional override for the PTR TTL in matching-records mode; when null, the matched A record's TTL is used (historical behavior)
     *
     * @return array Result of the operation
     */
    public function createIPv4Network(
        string $networkPrefix,
        string $hostPrefix,
        string $domain,
        string $zone_id,
        int $ttl,
        int $prio = 0,
        string $comment = '',
        string $account = '',
        bool $createForwardRecords = false,
        bool $onlyMatchingRecords = false,
        ?int $forwardTtl = null,
        ?int $matchingPtrTtl = null
    ): array {
        $isReverseRecordAllowed = $this->config->get('interface', 'add_reverse_record');

        if (!$isReverseRecordAllowed) {
            return $this->createErrorResponse('Reverse record creation is not allowed.');
        }

        // Check if CIDR notation is used
        $cidr = 24; // Default to /24
        $network = $networkPrefix;

        if (str_contains($networkPrefix, '/')) {
            list($network, $cidrPart) = explode('/', $networkPrefix);
            $cidr = (int)$cidrPart;

            // Support /20 through /30 (larger than /30 doesn't make sense for PTR records)
            if ($cidr < 20 || $cidr > 30) {
                return $this->createErrorResponse('Network size must be between /20 and /30. Supported range: /20 to /30.');
            }
        }

        // Parse the IP address part
        $ip = $network;

        // Add .0 to the end if it's a 3-octet format
        if (substr_count($ip, '.') === 2) {
            $ip .= '.0';
        }

        // Validate IP format
        if (!$this->ipValidator->isValidIPv4($ip)) {
            return $this->createErrorResponse('Invalid IPv4 address format. Expected format: 192.168.1.0/24 or 10.0.0.0/20.');
        }

        // Calculate network details based on CIDR
        $ipLong = ip2long($ip);
        $netmask = IpHelper::getCidrNetmask($cidr);
        $networkAddress = $ipLong & $netmask;

        // Get octets for the network address
        $octets = [
            ($networkAddress >> 24) & 255,
            ($networkAddress >> 16) & 255,
            ($networkAddress >> 8) & 255,
            $networkAddress & 255
        ];

        $successCount = 0;
        $skipCount = 0;
        $failCount = 0;
        $errors = [];

        // Calculate number of hosts based on CIDR
        $hostCount = IpHelper::getCidrBlockSize($cidr);

        // Limit the number of records to prevent excessive processing
        // /24 = 256, /23 = 512, /22 = 1024, /21 = 2048, /20 = 4096
        $maxRecords = 4096;
        if ($hostCount > $maxRecords) {
            return $this->createErrorResponse("Network size too large. Maximum supported is $maxRecords records (/20 network).");
        }

        // If only matching records, get A records from forward zone
        $matchingForwardRecords = [];
        if ($onlyMatchingRecords) {
            $matchingForwardRecords = $this->recordMatchingService->getMatchingForwardRecords($domain, $networkAddress, $hostCount);
            if (empty($matchingForwardRecords)) {
                return $this->createErrorResponse("No A records found in forward zone '$domain' that match the IP range $networkPrefix.");
            }
        }

        try {
            // First check if we can create at least one record to validate zone existence
            // Use the first IP in the network range
            $testIpOctets = $octets;
            $testReverseDomain = IpHelper::buildReverseIPv4Domain($testIpOctets, $cidr);
            $testFqdn = $hostPrefix . '0.' . $domain;

            // Get the reverse zone ID
            $test_zone_rev_id = $this->dnsRecord->getBestMatchingZoneIdFromName($testReverseDomain);
            if ($test_zone_rev_id === -1) {
                throw new Exception("No matching reverse zone found for $testReverseDomain");
            }

            // If we get here, the reverse zone exists, so proceed with creating records
            if ($onlyMatchingRecords) {
                // Create PTRs only for existing A records
                foreach ($matchingForwardRecords as $record) {
                    $ip = $record['ip'];
                    $fqdn = $record['name'];

                    // Convert IP to reverse notation
                    $reverseDomain = DnsRecord::convertIPv4AddrToPtrRec($ip);

                    // Get the right reverse zone ID
                    $zone_rev_id = $this->dnsRecord->getBestMatchingZoneIdFromName($reverseDomain);
                    if ($zone_rev_id === -1) {
                        $failCount++;
                        $errors[] = "No matching reverse zone found for $reverseDomain";
                        continue;
                    }

                    if (!$this->canEditReverseZone((int)$zone_rev_id)) {
                        $failCount++;
                        $errors[] = "Failed to create PTR record for $ip";
                        continue;
                    }

                    // Check if ANY PTR record already exists for this IP (if configured)
                    $preventDuplicatePTR = $this->config->get('dns', 'prevent_duplicate_ptr', true);
                    if ($preventDuplicatePTR) {
                        $ptr_exists = $this->recordRepository->hasPtrRecord($zone_rev_id, $reverseDomain);
                        if ($ptr_exists) {
                            $skipCount++;
                            continue;
                        }
                    } else {
                        // Check if exact record exists to prevent exact duplicates
                        $record_exists = $this->samePtrExists($zone_rev_id, $reverseDomain, $fqdn);
                        if ($record_exists) {
                            $skipCount++;
                            continue;
                        }
                    }

                    try {
                        $ptrTtl = $matchingPtrTtl ?? $record['ttl'];
                        $result = $this->addReverseRecord($zone_id, $reverseDomain, $fqdn, $ptrTtl, $record['prio'], $comment, $account);

                        if ($result) {
                            $successCount++;
                        } else {
                            $failCount++;
                            $errors[] = "Failed to create PTR record for $ip";
                        }
                    } catch (Exception $e) {
                        $failCount++;
                        $errors[] = "Failed to create PTR record for $ip: " . $e->getMessage();
                    }
                }
            } else {
                // Original behavior: create PTRs for all IPs in the range
                for ($i = 0; $i < $hostCount; $i++) {
                    // Skip network address (0) and broadcast address (last IP in range)
                    if ($i === 0 || $i === $hostCount - 1) {
                        $skipCount++;
                        continue;
                    }

                    // Calculate the IP for this host in the network
                    $hostIp = $networkAddress + $i;
                    $ipOctets = [
                        ($hostIp >> 24) & 255,
                        ($hostIp >> 16) & 255,
                        ($hostIp >> 8) & 255,
                        $hostIp & 255
                    ];

                    $ip = implode('.', $ipOctets);

                    // Generate hostname based on whether host prefix is provided
                    if (!empty($hostPrefix)) {
                        $name = $hostPrefix . $i;
                        $fqdn = $name . '.' . $domain;
                    } else {
                        // If no host prefix, use just the IP address as the hostname
                        $fqdn = $domain;
                    }

                // Convert IP to reverse notation
                    $reverseDomain = DnsRecord::convertIPv4AddrToPtrRec($ip);

                // For larger networks, we need to make sure we're using the right reverse zone ID
                // because subnet boundaries can cross zone boundaries
                    $zone_rev_id = $this->dnsRecord->getBestMatchingZoneIdFromName($reverseDomain);
                    if ($zone_rev_id === -1) {
                        $failCount++;
                        $errors[] = "No matching reverse zone found for $reverseDomain";
                        continue;
                    }

                    if (!$this->canEditReverseZone((int)$zone_rev_id)) {
                        $failCount++;
                        $errors[] = "Failed to create PTR record for $ip";
                        continue;
                    }

                // Check if ANY PTR record already exists for this IP (if configured)
                    $preventDuplicatePTR = $this->config->get('dns', 'prevent_duplicate_ptr', true);
                    if ($preventDuplicatePTR) {
                        $ptr_exists = $this->recordRepository->hasPtrRecord($zone_rev_id, $reverseDomain);
                        if ($ptr_exists) {
                            $skipCount++;
                            continue;
                        }
                    } else {
                        // Check if exact record exists to prevent exact duplicates
                        $record_exists = $this->samePtrExists($zone_rev_id, $reverseDomain, $fqdn);
                        if ($record_exists) {
                            $skipCount++;
                            continue;
                        }
                    }

                    try {
                        $result = $this->addReverseRecord($zone_id, $reverseDomain, $fqdn, $ttl, $prio, $comment, $account);

                        // Create forward A record if requested
                        if ($result && $createForwardRecords) {
                            // Find or get domain ID for the forward zone
                            $forward_domain_id = $this->dnsRecord->getDomainIdByName($domain);
                            if ($forward_domain_id && is_int($forward_domain_id)) {
                                // Create the hostname for the A record
                                $hostname = !empty($hostPrefix) ? $hostPrefix . $i . '.' . $domain : $domain;

                                // Check if the record already exists
                                if (!$this->dnsRecord->recordExists($forward_domain_id, $hostname, RecordType::A, $ip)) {
                                    try {
                                        // Add the A record
                                        $this->dnsRecord->addRecord($forward_domain_id, $hostname, RecordType::A, $ip, $forwardTtl ?? $ttl, $prio);
                                    } catch (Exception $e) {
                                        // Don't stop execution for forward record failures
                                        $errors[] = "Failed to create forward A record for $ip: " . $e->getMessage();
                                    }
                                }
                            }
                        }

                        if ($result) {
                            $successCount++;
                        } else {
                            $failCount++;
                            $errors[] = "Failed to create PTR record for $ip";
                        }
                    } catch (Exception $e) {
                        $failCount++;
                        $errors[] = "Failed to create PTR record for $ip: " . $e->getMessage();
                    }
                }
            }
        } catch (Exception $e) {
            return $this->createErrorResponse('No matching reverse zone found for this network prefix. Please create the reverse zone first.');
        }

        if ($successCount === 0 && $skipCount === 0) {
            return $this->createErrorResponse('Failed to create any PTR records. ' . implode(' ', array_slice($errors, 0, 3)) . (count($errors) > 3 ? '...' : ''));
        }

        $message = "Created $successCount PTR records successfully";
        if ($skipCount > 0) {
            $preventDuplicatePTR = $this->config->get('dns', 'prevent_duplicate_ptr', true);
            if ($preventDuplicatePTR) {
                $message .= " ($skipCount skipped - PTR record already exists for IP address)";
            } else {
                $message .= " ($skipCount skipped - exact PTR record already exists)";
            }
        }
        if ($failCount > 0) {
            $message .= " ($failCount failed)";
        }
        if ($errors !== []) {
            $message .= '. ' . implode(' ', array_slice($errors, 0, 3)) . (count($errors) > 3 ? '...' : '');
        }

        return [
            'success' => true,
            'type' => $errors === [] ? 'success' : 'warning',
            'message' => $message,
            'errors' => $errors
        ];
    }

    /**
     * Create PTR records for an IPv6 /64 network
     *
     * @param string $networkPrefix The IPv6 /64 prefix (e.g., "2001:db8:1:1")
     * @param string $hostPrefix The hostname prefix to use for records (e.g., "host")
     * @param string $domain The domain suffix for PTR records (e.g., "example.com")
     * @param string $zone_id The ID of the reverse zone
     * @param int $ttl TTL for the records
     * @param int $prio Priority for the records
     * @param string $comment Optional comment for the records
     * @param string $account Optional account name
     * @param int $count Number of records to create (default 256)
     * @param bool $createForwardRecords Whether to create corresponding A/AAAA records in forward zone
     * @param int|null $forwardTtl Optional separate TTL for the auto-created forward AAAA records; falls back to $ttl when null
     * @param bool $onlyMatchingRecords Whether to create PTRs only for existing AAAA records
     * @param int|null $matchingPtrTtl Optional override for the PTR TTL in matching-records mode; when null, the matched AAAA record's TTL is used
     *
     * @return array Result of the operation
     */
    public function createIPv6Network(
        string $networkPrefix,
        string $hostPrefix,
        string $domain,
        string $zone_id,
        int $ttl,
        int $prio = 0,
        string $comment = '',
        string $account = '',
        int $count = 256,
        bool $createForwardRecords = false,
        ?int $forwardTtl = null,
        bool $onlyMatchingRecords = false,
        ?int $matchingPtrTtl = null
    ): array {
        $isReverseRecordAllowed = $this->config->get('interface', 'add_reverse_record');

        if (!$isReverseRecordAllowed) {
            return $this->createErrorResponse('Reverse record creation is not allowed.');
        }

        // Validate IPv6 prefix
        if (substr_count($networkPrefix, ':') !== 3) {
            return $this->createErrorResponse('Network prefix must be a valid IPv6 /64 prefix (e.g., "2001:db8:1:1").');
        }

        // Test if it's a valid IPv6 address when combined with zeroes
        $testAddress = $networkPrefix . '::';
        if (!$this->ipValidator->isValidIPv6($testAddress)) {
            return $this->createErrorResponse('Invalid IPv6 prefix.');
        }

        $successCount = 0;
        $skipCount = 0;
        $failCount = 0;
        $errors = [];

        // Limit count to prevent excessive record creation
        $count = min($count, 1000);

        // If only matching records, get AAAA records from forward zone
        $matchingForwardRecords = [];
        if ($onlyMatchingRecords) {
            $matchingForwardRecords = $this->recordMatchingService->getMatchingIPv6ForwardRecords($domain, $networkPrefix);
            if (empty($matchingForwardRecords)) {
                return $this->createErrorResponse("No AAAA records found in forward zone '$domain' that match the IPv6 prefix $networkPrefix.");
            }
        }

        // Create IPv6 PTR records
        try {
            // Validate zone existence using a test IP
            $testIp = $networkPrefix . '::1';
            $testReverseDomain = DnsRecord::convertIPv6AddrToPtrRec($testIp);
            $test_zone_rev_id = $this->dnsRecord->getBestMatchingZoneIdFromName($testReverseDomain);

            if ($test_zone_rev_id === -1) {
                throw new Exception("No matching reverse zone found for this IPv6 network prefix. Please create the appropriate reverse zone first.");
            }

            if ($onlyMatchingRecords) {
                // Create PTRs only for existing AAAA records
                foreach ($matchingForwardRecords as $record) {
                    $ip = $record['ip'];
                    $fqdn = $record['name'];

                    $reverseDomain = DnsRecord::convertIPv6AddrToPtrRec($ip);

                    $zone_rev_id = $this->dnsRecord->getBestMatchingZoneIdFromName($reverseDomain);
                    if ($zone_rev_id === -1) {
                        $failCount++;
                        $errors[] = "No matching reverse zone found for $reverseDomain";
                        continue;
                    }

                    if (!$this->canEditReverseZone((int)$zone_rev_id)) {
                        $failCount++;
                        $errors[] = "Failed to create PTR record for $ip";
                        continue;
                    }

                    // Check if ANY PTR record already exists for this IP (if configured)
                    $preventDuplicatePTR = $this->config->get('dns', 'prevent_duplicate_ptr', true);
                    if ($preventDuplicatePTR) {
                        $ptr_exists = $this->recordRepository->hasPtrRecord($zone_rev_id, $reverseDomain);
                        if ($ptr_exists) {
                            $skipCount++;
                            continue;
                        }
                    } else {
                        $record_exists = $this->samePtrExists($zone_rev_id, $reverseDomain, $fqdn);
                        if ($record_exists) {
                            $skipCount++;
                            continue;
                        }
                    }

                    try {
                        $ptrTtl = $matchingPtrTtl ?? $record['ttl'];
                        $result = $this->addReverseRecord($zone_id, $reverseDomain, $fqdn, $ptrTtl, $record['prio'], $comment, $account);

                        if ($result) {
                            $successCount++;
                        } else {
                            $failCount++;
                            $errors[] = "Failed to create PTR record for $ip";
                        }
                    } catch (Exception $e) {
                        $failCount++;
                        $errors[] = "Failed to create PTR record for $ip: " . $e->getMessage();
                    }
                }

                return $this->buildIPv6Result($successCount, $skipCount, $failCount, $errors);
            }

            for ($i = 0; $i < $count; $i++) {
                // Skip 0 for IPv6 as well (equivalent to network address)
                if ($i === 0) {
                    $skipCount++;
                    continue;
                }

                // Generate a hex value for the last part
                $hex = dechex($i);
                $ip = $networkPrefix . '::' . $hex;

                // Generate hostname based on whether host prefix is provided
                if (!empty($hostPrefix)) {
                    $name = $hostPrefix . $hex;
                    $fqdn = $name . '.' . $domain;
                } else {
                    $fqdn = $domain;
                }

                // Convert IP to reverse notation with proper nibble expansion
                $reverseDomain = DnsRecord::convertIPv6AddrToPtrRec($ip);

                // Hosts can fall into child reverse zones, so resolve the zone per host
                $zone_rev_id = $this->dnsRecord->getBestMatchingZoneIdFromName($reverseDomain);
                if ($zone_rev_id === -1) {
                    $failCount++;
                    $errors[] = "No matching reverse zone found for $reverseDomain";
                    continue;
                }

                if (!$this->canEditReverseZone((int)$zone_rev_id)) {
                    $failCount++;
                    $errors[] = "Failed to create PTR record for $ip";
                    continue;
                }

                // Check if ANY PTR record already exists for this IP (if configured)
                $preventDuplicatePTR = $this->config->get('dns', 'prevent_duplicate_ptr', true);
                if ($preventDuplicatePTR) {
                    $ptr_exists = $this->recordRepository->hasPtrRecord($zone_rev_id, $reverseDomain);
                    if ($ptr_exists) {
                        $skipCount++;
                        continue;
                    }
                } else {
                    // Check if exact record exists to prevent exact duplicates
                    $record_exists = $this->samePtrExists($zone_rev_id, $reverseDomain, $fqdn);
                    if ($record_exists) {
                        $skipCount++;
                        continue;
                    }
                }

                try {
                    $result = $this->addReverseRecord($zone_id, $reverseDomain, $fqdn, $ttl, $prio, $comment, $account);

                    // Create forward AAAA record if requested
                    if ($result && $createForwardRecords) {
                        // Find or get domain ID for the forward zone
                        $forward_domain_id = $this->dnsRecord->getDomainIdByName($domain);
                        if ($forward_domain_id && is_int($forward_domain_id)) {
                            // Create the hostname for the AAAA record
                            $hostname = !empty($hostPrefix) ? $hostPrefix . $hex . '.' . $domain : $domain;

                            // Check if the record already exists
                            if (!$this->dnsRecord->recordExists($forward_domain_id, $hostname, RecordType::AAAA, $ip)) {
                                try {
                                    // Add the AAAA record
                                    $this->dnsRecord->addRecord($forward_domain_id, $hostname, RecordType::AAAA, $ip, $forwardTtl ?? $ttl, $prio);
                                } catch (Exception $e) {
                                    // Don't stop execution for forward record failures
                                    $errors[] = "Failed to create forward AAAA record for $ip: " . $e->getMessage();
                                }
                            }
                        }
                    }

                    if ($result) {
                        $successCount++;
                    } else {
                        $failCount++;
                        $errors[] = "Failed to create PTR record for $ip";
                    }
                } catch (Exception $e) {
                    $failCount++;
                    $errors[] = "Failed to create PTR record for $ip: " . $e->getMessage();
                }
            }
        } catch (Exception $e) {
            return $this->createErrorResponse('No matching reverse zone found for this IPv6 network prefix. Please create the reverse zone first.');
        }

        return $this->buildIPv6Result($successCount, $skipCount, $failCount, $errors);
    }

    /**
     * Build the result payload shared by the IPv6 generate-all and matching-only paths.
     */
    private function buildIPv6Result(int $successCount, int $skipCount, int $failCount, array $errors): array
    {
        if ($successCount === 0 && $skipCount === 0) {
            return $this->createErrorResponse('Failed to create any IPv6 PTR records. ' . implode(' ', array_slice($errors, 0, 3)) . (count($errors) > 3 ? '...' : ''));
        }

        $message = "Created $successCount IPv6 PTR records successfully";
        if ($skipCount > 0) {
            $preventDuplicatePTR = $this->config->get('dns', 'prevent_duplicate_ptr', true);
            if ($preventDuplicatePTR) {
                $message .= " ($skipCount skipped - PTR record already exists for IP address)";
            } else {
                $message .= " ($skipCount skipped - exact PTR record already exists)";
            }
        }
        if ($failCount > 0) {
            $message .= " ($failCount failed)";
        }
        if ($errors !== []) {
            $message .= '. ' . implode(' ', array_slice($errors, 0, 3)) . (count($errors) > 3 ? '...' : '');
        }

        return [
            'success' => true,
            'type' => $errors === [] ? 'success' : 'warning',
            'message' => $message,
            'errors' => $errors
        ];
    }

    /**
     * Hostnames are case-insensitive, but only MySQL compares the content that way.
     */
    private function samePtrExists(int $zoneId, string $reverseDomain, string $fqdn): bool
    {
        foreach ($this->recordRepository->getRRSetRecords($zoneId, $reverseDomain, 'PTR') as $record) {
            if (strcasecmp(rtrim((string)$record['content'], '.'), rtrim($fqdn, '.')) === 0) {
                return true;
            }
        }

        return false;
    }

    private function addReverseRecord($zone_id, $content_rev, $fqdn_name, $ttl, $prio, string $comment, string $account): bool
    {
        $zone_rev_id = $this->dnsRecord->getBestMatchingZoneIdFromName($content_rev);

        // If we can't find the zone, try adding the missing dot before ip6.arpa if needed
        if ($zone_rev_id === -1 && str_contains($content_rev, 'ip6.arpa') && !str_contains($content_rev, '.ip6.arpa')) {
            // Fix the missing dot before ip6.arpa
            $fixed_content_rev = str_replace('ip6.arpa', '.ip6.arpa', $content_rev);
            $zone_rev_id = $this->dnsRecord->getBestMatchingZoneIdFromName($fixed_content_rev);

            if ($zone_rev_id !== -1) {
                // Update the content_rev to use the fixed version
                $content_rev = $fixed_content_rev;
            }
        }

        if ($zone_rev_id === -1) {
            throw new Exception("No matching reverse zone found for $content_rev");
        }

        try {
            $result = $this->dnsRecord->addRecord($zone_rev_id, $content_rev, 'PTR', $fqdn_name, $ttl, $prio);

            if ($result) {
                $this->logger->logInfo(sprintf(
                    'client_ip:%s user:%s operation:add_batch_ptr_record record_type:PTR record:%s content:%s ttl:%s priority:%s',
                    $this->ipAddressRetriever->getClientIp() ?: 'unknown',
                    LegacyLogger::encodeUser($this->userContextService->getLoggedInUsername() ?? 'unknown'),
                    LegacyLogger::value($content_rev),
                    LegacyLogger::value($fqdn_name),
                    $ttl,
                    $prio
                ), $zone_id);

                $isDnssecEnabled = $this->config->get('dnssec', 'enabled');

                if ($isDnssecEnabled) {
                    $dnssecProvider = DnssecProviderFactory::create($this->db, $this->config);
                    $zone_name = $this->dnsRecord->getDomainNameById($zone_rev_id);
                    DnssecProviderFactory::rectifyWrittenZone($dnssecProvider, $this->config, $zone_name);
                }

                return true;
            } else {
                return false;
            }
        } catch (Exception $e) {
            throw $e;
        }
    }

    private function createSuccessResponse(string $message): array
    {
        return [
            'success' => true,
            'type' => 'success',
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
}
