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

use Exception;
use Poweradmin\Application\Service\DnssecProviderFactory;
use Poweradmin\Domain\Model\ZoneTemplate;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use PDO;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Service for managing DNS zones
 */
class ZoneManagementService
{
    private ZoneRepositoryInterface $zoneRepository;
    private ConfigurationManager $config;
    private PDO $db;
    private LoggerInterface $logger;

    public function __construct(
        ZoneRepositoryInterface $zoneRepository,
        ConfigurationManager $config,
        object $db,
        ?LoggerInterface $logger = null
    ) {
        $this->zoneRepository = $zoneRepository;
        $this->config = $config;
        $this->db = $db;
        $this->logger = $logger ?? new NullLogger();
    }

    private function canUseTemplate(int $templateId, int $userId): bool
    {
        if ((new ApiPermissionService($this->db))->userHasPermission($userId, 'user_is_ueberuser')) {
            return true;
        }

        $stmt = $this->db->prepare("SELECT owner FROM zone_templ WHERE id = :id");
        $stmt->execute([':id' => $templateId]);
        $templateOwner = $stmt->fetchColumn();

        return $templateOwner !== false && ((int)$templateOwner === 0 || (int)$templateOwner === $userId);
    }

    /**
     * Create a new DNS zone
     *
     * @param string $domain Domain name
     * @param string $type Zone type (MASTER, SLAVE, NATIVE)
     * @param int|null $owner Owner user ID, or null when only group ownership is set
     * @param string $slaveMaster Master IP for slave zones
     * @param string $zoneTemplate Zone template to use
     * @param bool $enableDnssec Whether to enable DNSSEC
     * @param array<int> $groupIds Optional list of group IDs to assign as owners
     * @param int|null $actingUserId User performing the creation; when given, the template must be usable by them
     * @return array Result array with success status and zone ID or error message
     */
    public function createZone(
        string $domain,
        string $type,
        ?int $owner,
        string $slaveMaster = '',
        string $zoneTemplate = 'none',
        bool $enableDnssec = false,
        array $groupIds = [],
        ?int $actingUserId = null
    ): array {
        if ($owner === null && empty($groupIds)) {
            return ['success' => false, 'message' => 'At least one user or group must be assigned as owner', 'status' => 400];
        }

        // The existence check below is case-sensitive on PostgreSQL
        $domain = strtolower($domain);

        // Validate domain name
        $hostnameValidator = new HostnameValidator($this->config);
        // Zones are stored without the trailing dot, so strip it before any check or lookup
        $zoneNameValid = $hostnameValidator->isValid($domain);
        if ($zoneNameValid && $domain !== '.') {
            $domain = preg_replace('/\.$/D', '', $domain);
        }
        if (!$zoneNameValid) {
            return ['success' => false, 'message' => 'Invalid domain name', 'status' => 400];
        }

        // Check if domain already exists
        $dnsRecord = new DnsRecord($this->db, $this->config);
        if ($dnsRecord->domainExists($domain)) {
            return ['success' => false, 'message' => 'Domain already exists', 'status' => 409];
        }

        if ($actingUserId !== null && $dnsRecord->isInsideForeignZone($domain, $actingUserId)) {
            return ['success' => false, 'message' => 'Cannot create this zone because it overlaps an existing zone owned by another user.', 'status' => 409];
        }

        // Check if non-delegation records exist (prevents zone hijacking)
        // Only delegation-point data (NS, DS and the parent's NSEC/RRSIG) is allowed
        if ($dnsRecord->hasNonDelegationRecords($domain)) {
            return ['success' => false, 'message' => 'Domain already exists', 'status' => 409];
        }

        // Validate zone type
        $validTypes = ['MASTER', 'SLAVE', 'NATIVE'];
        if (!in_array($type, $validTypes)) {
            return [
                'success' => false,
                'message' => 'Invalid zone type. Must be one of: ' . implode(', ', $validTypes),
                'status' => 400
            ];
        }

        // Front-signing a replicated zone breaks the chain of trust with the primary
        if ($enableDnssec && ZoneType::isReadOnly($type)) {
            $this->logger->warning(
                '[ZoneManagementService] Refusing DNSSEC for Secondary zone {domain}: managed at the primary server',
                ['domain' => $domain]
            );
            return ['success' => false, 'message' => 'DNSSEC for Secondary and Consumer zones is managed at the primary server', 'status' => 400];
        }

        // For SLAVE zones, ensure master IP is provided
        if ($type === 'SLAVE' && empty($slaveMaster)) {
            return ['success' => false, 'message' => 'Master IP address is required for SLAVE zones', 'status' => 400];
        }

        // Resolve zone template: accept both name and numeric ID
        if ($zoneTemplate !== 'none' && $zoneTemplate !== '') {
            if (is_numeric($zoneTemplate)) {
                if (!ZoneTemplate::zoneTemplIdExists($this->db, (int)$zoneTemplate)) {
                    return ['success' => false, 'message' => 'Zone template not found', 'status' => 404];
                }
                $zoneTemplate = (string)(int)$zoneTemplate;
            } else {
                $zoneTemplateModel = new ZoneTemplate($this->db, $this->config);
                $matchingIds = $zoneTemplateModel->getZoneTemplIdsByName($zoneTemplate);
                if (count($matchingIds) === 0) {
                    return ['success' => false, 'message' => 'Zone template not found', 'status' => 404];
                } elseif (count($matchingIds) > 1) {
                    return ['success' => false, 'message' => 'Multiple zone templates found with this name, please use template ID instead', 'status' => 409];
                }
                $zoneTemplate = (string)$matchingIds[0];
            }

            // A template is usable when it is global (owner 0), the caller's own, or the caller is ueberuser.
            if ($actingUserId !== null && !$this->canUseTemplate((int)$zoneTemplate, $actingUserId)) {
                return ['success' => false, 'message' => 'You do not have permission to use this zone template', 'status' => 403];
            }
        }

        $this->logger->info(
            '[ZoneManagementService] Creating zone: {domain}, Type: {type}, Owner: {owner}, Groups: {groups}',
            ['domain' => $domain, 'type' => $type, 'owner' => $owner ?? 'none', 'groups' => implode(',', $groupIds) ?: 'none']
        );

        // Create the domain using DnsRecord service for now (to maintain compatibility)
        $success = $dnsRecord->addDomain($this->db, $domain, $owner, $type, $slaveMaster, $zoneTemplate, $groupIds);

        if (!$success) {
            return ['success' => false, 'message' => 'Failed to create zone', 'status' => 500];
        }

        // Get the ID of the newly created zone
        $zoneId = $this->zoneRepository->getZoneIdByName($domain);

        if (!$zoneId) {
            return ['success' => false, 'message' => 'Failed to retrieve zone ID', 'status' => 500];
        }

        // Enable DNSSEC if requested and supported
        if ($enableDnssec) {
            try {
                $dnssecProvider = DnssecProviderFactory::create($this->db, $this->config);

                if ($dnssecProvider->isDnssecEnabled()) {
                    $dnssecProvider->secureZone($domain);
                    $dnssecProvider->rectifyZone($domain);
                }
            } catch (Exception $e) {
                $this->logger->error('[ZoneManagementService] Failed to secure zone with DNSSEC: {error}', ['error' => $e->getMessage()]);
                // We don't return an error since the zone was created successfully
            }
        }

        return [
            'success' => true,
            'zone_id' => $zoneId,
            'domain' => $domain,
            'type' => $type
        ];
    }

    /**
     * Update a zone
     *
     * @param int $zoneId Zone ID
     * @param array $updates Array of field => value pairs to update
     * @return array Result array with success status and message
     */
    public function updateZone(int $zoneId, array $updates): array
    {
        // Check if zone exists
        if (!$this->zoneRepository->zoneIdExists($zoneId)) {
            return ['success' => false, 'message' => 'Zone not found', 'status' => 404];
        }

        // Update the zone
        try {
            $success = $this->zoneRepository->updateZone($zoneId, $updates);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'status' => 400];
        }

        if (!$success) {
            return ['success' => false, 'message' => 'Failed to update zone', 'status' => 500];
        }

        return ['success' => true, 'message' => 'Zone updated successfully'];
    }

    /**
     * Delete a zone
     *
     * @param int $zoneId Zone ID
     * @return array Result array with success status and message
     */
    public function deleteZone(int $zoneId): array
    {
        // Check if zone exists
        if (!$this->zoneRepository->zoneIdExists($zoneId)) {
            return ['success' => false, 'message' => 'Zone not found', 'status' => 404];
        }

        // Clean up zone template sync records before deletion
        $syncService = new ZoneTemplateSyncService($this->db, $this->config);
        $syncService->cleanupZoneSyncRecords($zoneId);

        // Delete the zone
        $success = $this->zoneRepository->deleteZone($zoneId);

        if (!$success) {
            return ['success' => false, 'message' => 'Failed to delete zone', 'status' => 500];
        }

        return ['success' => true, 'message' => 'Zone deleted successfully'];
    }


    /**
     * Set domain permissions
     *
     * @param int $domainId Domain ID
     * @param int $userId User ID
     * @return array Result array with success status and message
     */
    public function setDomainPermissions(int $domainId, int $userId): array
    {
        // Check if domain exists
        $domain = $this->zoneRepository->getZone($domainId);
        if (!$domain) {
            return ['success' => false, 'message' => 'Domain not found', 'status' => 404];
        }

        // Check if user is already an owner
        if ($this->zoneRepository->isUserZoneOwner($domainId, $userId)) {
            return [
                'success' => true,
                'message' => 'User is already an owner of this domain',
                'domain_id' => $domainId,
                'user_id' => $userId
            ];
        }

        // Add the user as an owner of the zone
        $success = $this->zoneRepository->addOwnerToZone($domainId, $userId);

        if (!$success) {
            return ['success' => false, 'message' => 'Failed to set domain permissions', 'status' => 500];
        }

        return [
            'success' => true,
            'message' => 'Domain permissions set successfully',
            'domain_id' => $domainId,
            'user_id' => $userId
        ];
    }
}
