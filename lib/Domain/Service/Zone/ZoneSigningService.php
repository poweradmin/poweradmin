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

namespace Poweradmin\Domain\Service\Zone;

use Poweradmin\Domain\Port\AuditLoggerInterface;
use Poweradmin\Domain\Port\ZoneCacheFlusherInterface;
use Poweradmin\Domain\Port\ZoneRectifierInterface;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Port\ZoneSigningInterface;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Dns\SOARecordManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Signs and unsigns zones the one way every entry point agrees on: refuse
 * presigned, secondary and consumer zones and invalid zones, bump the SOA serial so secondaries
 * notice, verify what PowerDNS reports afterwards, rectify, and audit.
 */
class ZoneSigningService
{
    public function __construct(
        private readonly ZoneSigningInterface&ZoneRectifierInterface $dnssec,
        private readonly ZoneValidationService $validator,
        private readonly SOARecordManagerInterface $soaRecordManager,
        private readonly AuditLoggerInterface $audit,
        private readonly LoggerInterface $logger,
        private readonly ?ZoneCacheFlusherInterface $zoneCacheFlusher = null,
        private readonly bool $dnssecEnabled = true,
        private readonly ?DomainRepositoryInterface $domainRepository = null
    ) {
    }

    /**
     * A SLAVE or CONSUMER zone's serial belongs to its primary, so signing leaves it alone.
     */
    private function bumpSerial(int $zoneId): void
    {
        if ($this->domainRepository !== null && ZoneType::isReadOnly($this->domainRepository->getDomainType($zoneId))) {
            return;
        }
        $this->soaRecordManager->updateSOASerial($zoneId);
    }

    public function sign(int $zoneId, string $zoneName): ZoneSigningResult
    {
        if (!$this->dnssecEnabled) {
            return new ZoneSigningResult(ZoneSigningOutcome::SERVER_DISABLED);
        }
        // Unsigning stays open so a secondary that was signed here can be cleaned up
        if ($this->domainRepository !== null && ZoneType::isReadOnly($this->domainRepository->getDomainType($zoneId))) {
            return new ZoneSigningResult(ZoneSigningOutcome::READ_ONLY_ZONE);
        }

        // Ask first: the server-settings and presigned lookups below read a failed request as "off"
        $secured = $this->dnssec->fetchZoneSecured($zoneName);
        if ($secured === null) {
            return new ZoneSigningResult(ZoneSigningOutcome::UNREACHABLE);
        }
        if (!$this->dnssec->isDnssecEnabled()) {
            return new ZoneSigningResult(ZoneSigningOutcome::SERVER_DISABLED);
        }
        if ($this->dnssec->isZonePresigned($zoneName)) {
            return new ZoneSigningResult(ZoneSigningOutcome::PRESIGNED);
        }
        if ($secured) {
            return new ZoneSigningResult(ZoneSigningOutcome::ALREADY_SIGNED);
        }

        // An invalid zone is refused before the serial moves.
        $validation = $this->validator->validateZoneForDnssec($zoneId, $zoneName);
        if (!$validation['valid']) {
            $this->logger->warning('DNSSEC pre-flight validation failed for zone: {zone}', ['zone' => $zoneName]);
            return new ZoneSigningResult(ZoneSigningOutcome::INVALID_ZONE, $this->validator->getFormattedErrorMessage($validation));
        }

        // The DNSSEC toggle counts as a write: PowerDNS bumps the serial for it under SOA-EDIT-API
        $this->bumpSerial($zoneId);

        if (!$this->dnssec->secureZone($zoneName)) {
            $this->logger->error('DNSSEC signing failed for zone: {zone}', ['zone' => $zoneName]);
            // The serial bump above is already stored
            $this->zoneCacheFlusher?->flushZone($zoneName);
            return new ZoneSigningResult(ZoneSigningOutcome::SECURE_FAILED);
        }
        $secured = $this->dnssec->fetchZoneSecured($zoneName);
        if ($secured === null) {
            // PowerDNS accepted the write, so its follow-up steps still run; only the confirmation is missing
            $this->dnssec->rectifyZone($zoneName);
            $this->zoneCacheFlusher?->flushZone($zoneName);
            $this->audit->logDnssecSignZone($zoneId, $zoneName);
            return new ZoneSigningResult(ZoneSigningOutcome::UNCONFIRMED);
        }
        if (!$secured) {
            $this->logger->warning('DNSSEC signing verification failed for zone: {zone} - API returned success but zone not secured', ['zone' => $zoneName]);
            return new ZoneSigningResult(ZoneSigningOutcome::VERIFY_FAILED);
        }

        $this->dnssec->rectifyZone($zoneName);
        $this->zoneCacheFlusher?->flushZone($zoneName);
        $this->audit->logDnssecSignZone($zoneId, $zoneName);

        return new ZoneSigningResult(ZoneSigningOutcome::SIGNED);
    }

    public function unsign(int $zoneId, string $zoneName): ZoneSigningResult
    {
        if (!$this->dnssecEnabled) {
            return new ZoneSigningResult(ZoneSigningOutcome::SERVER_DISABLED);
        }

        // A failed lookup must not read as "not signed", which callers take for "nothing to do"
        $secured = $this->dnssec->fetchZoneSecured($zoneName);
        if ($secured === null) {
            return new ZoneSigningResult(ZoneSigningOutcome::UNREACHABLE);
        }
        if ($this->dnssec->isZonePresigned($zoneName)) {
            return new ZoneSigningResult(ZoneSigningOutcome::PRESIGNED);
        }
        if (!$secured) {
            return new ZoneSigningResult(ZoneSigningOutcome::NOT_SIGNED);
        }

        if (!$this->dnssec->unsecureZone($zoneName)) {
            $this->logger->error('DNSSEC unsigning failed for zone: {zone}', ['zone' => $zoneName]);
            return new ZoneSigningResult(ZoneSigningOutcome::UNSECURE_FAILED);
        }
        $secured = $this->dnssec->fetchZoneSecured($zoneName);
        if ($secured === null) {
            $this->bumpSerial($zoneId);
            $this->zoneCacheFlusher?->flushZone($zoneName);
            $this->audit->logDnssecUnsignZone($zoneId, $zoneName);
            return new ZoneSigningResult(ZoneSigningOutcome::UNCONFIRMED);
        }
        if ($secured) {
            $this->logger->warning('DNSSEC unsigning verification failed for zone: {zone} - API returned success but zone still secured', ['zone' => $zoneName]);
            return new ZoneSigningResult(ZoneSigningOutcome::VERIFY_FAILED);
        }

        $this->bumpSerial($zoneId);
        $this->zoneCacheFlusher?->flushZone($zoneName);
        $this->audit->logDnssecUnsignZone($zoneId, $zoneName);

        return new ZoneSigningResult(ZoneSigningOutcome::UNSIGNED);
    }
}
