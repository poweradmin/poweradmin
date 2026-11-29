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

/**
 * Script that handles requests to add new supermaster servers
 *
 * @package     Poweradmin
 * @copyright   2007-2010 Rejo Zenger <rejo@zenger.nl>
 * @copyright   2010-2025 Poweradmin Development Team
 * @license     https://opensource.org/licenses/GPL-3.0 GPL
 */

namespace Poweradmin\Application\Controller;

use Exception;
use Poweradmin\BaseController;
use Poweradmin\Domain\Model\DnssecAlgorithmName;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Model\UserManager;
use Poweradmin\Domain\Service\DnsIdnService;
use Poweradmin\Domain\Service\DnsRecord;
use Poweradmin\Domain\Service\Validator;
use Poweradmin\Application\Service\AuditService;
use Poweradmin\Application\Service\DnssecProviderFactory;

class DnssecAddKeyController extends BaseController
{

    public function run(): void
    {
        if (!$this->isDnssecSwitchedOn()) {
            $this->showError(_('DNSSEC is not enabled on the server.'));
            return;
        }

        $zone_id = $this->getSafeRequestValue('id');
        if (!$zone_id || !Validator::isNumber($zone_id)) {
            $this->showError(_('Invalid or unexpected input given.'));
            return;
        }

        // Early permission check - validate DNSSEC access before any operations
        $perm_view = Permission::getViewPermission($this->db);
        $perm_edit = Permission::getEditPermission($this->db);
        $user_is_zone_owner = UserManager::verifyUserIsOwnerZoneId($this->db, $zone_id);

        // Check view permission first
        if ($perm_view == "none" || ($perm_view == "own" && !$user_is_zone_owner)) {
            $this->showError(_("You do not have permission to view this zone."));
            return;
        }

        // Validate zone existence
        $dnsRecord = new DnsRecord($this->db, $this->getConfig());
        if (!$dnsRecord->zoneIdExists($zone_id)) {
            $this->showError(_('There is no zone with this ID.'));
            return;
        }

        if ($perm_edit !== "all" && !($perm_edit === "own" && $user_is_zone_owner)) {
            $this->showError(_("You do not have permission to manage DNSSEC for this zone."));
            return;
        }

        if (ZoneType::isReadOnly($dnsRecord->getDomainType((int) $zone_id))) {
            $this->showError(_('This is a Secondary or Consumer zone; DNSSEC is managed at the primary server.'));
            return;
        }

        $key_type = "";
        if (isset($_POST['key_type'])) {
            $key_type = $_POST['key_type'];

            if ($key_type != 'ksk' && $key_type != 'zsk' && $key_type != 'csk') {
                $this->showError(_('Invalid or unexpected input given.'));
            }
        }

        $bits = "";
        if (isset($_POST["bits"])) {
            $bits = $_POST["bits"];

            $valid_values = array('2048', '1024', '768', '384', '256');
            if (!in_array($bits, $valid_values)) {
                $this->showError(_('Invalid or unexpected input given.'));
            }
        }

        $algorithm = "";
        if (isset($_POST["algorithm"])) {
            $algorithm = $_POST["algorithm"];

            // The dropdown is filtered against the connected server's
            // capabilities; validate against the same list so the form and
            // the backend never disagree.
            $valid_algorithm = DnssecAlgorithmName::getSupportedAlgorithmsForCapabilities($this->getPdnsCapabilities());
            if (!in_array($algorithm, $valid_algorithm, true)) {
                $this->logger->warning('Invalid DNSSEC algorithm selected: {algorithm}', ['algorithm' => $algorithm]);
                $this->showError(_('Invalid or unexpected input given.'));
            }
        }

        $dnsRecord = new DnsRecord($this->db, $this->getConfig());
        $domain_name = $dnsRecord->getDomainNameById($zone_id);
        // Function to validate algorithm and bit combinations
        $validateAlgorithmBitCombination = function ($algorithm, $bits) {
            // ECDSA algorithms should only use 256 or 384 bits
            if ($algorithm === 'ecdsa256' && $bits !== '256') {
                return ['valid' => false, 'message' => _('ECDSA P-256 algorithm must use 256 bits')];
            }
            if ($algorithm === 'ecdsa384' && $bits !== '384') {
                return ['valid' => false, 'message' => _('ECDSA P-384 algorithm must use 384 bits')];
            }

            // EdDSA algorithms have fixed bit sizes
            if ($algorithm === 'ed25519') {
                if ($bits !== '256') {
                    return ['valid' => false, 'message' => _('ED25519 algorithm must use 256 bits')];
                }
            }
            if ($algorithm === 'ed448') {
                if ($bits !== '456') {
                    return ['valid' => false, 'message' => _('ED448 algorithm must use 456 bits (unsupported in this UI)')];
                }
            }

            // RSA algorithms should use appropriate bit lengths
            if (in_array($algorithm, ['rsasha1', 'rsasha1-nsec3-sha1', 'rsasha256', 'rsasha512'])) {
                if (!in_array($bits, ['1024', '2048'])) {
                    return ['valid' => false, 'message' => _('RSA algorithms should use 1024 or 2048 bits for adequate security')];
                }
            }

            return ['valid' => true, 'message' => ''];
        };

        if (isset($_POST["submit"])) {
            $this->validateCsrfToken();

            // Validate combination of algorithm and bits before attempting to add the key
            if (!empty($algorithm) && !empty($bits)) {
                $validation = $validateAlgorithmBitCombination($algorithm, $bits);
                if (!$validation['valid']) {
                    $this->logger->warning('Invalid DNSSEC algorithm/bits combination: algorithm={algorithm}, bits={bits} - {message}', ['algorithm' => $algorithm, 'bits' => $bits, 'message' => $validation['message']]);
                    $this->setMessage('dnssec_add_key', 'error', $validation['message']);
                    // Don't redirect, let the form display again with the error message
                } else {
                    $dnssecProvider = DnssecProviderFactory::create($this->db, $this->getConfig());
                    try {
                        if ($dnssecProvider->addZoneKey($domain_name, $key_type, $bits, $algorithm)) {
                            $auditService = new AuditService($this->db);
                            $auditService->logDnssecAddKey((int)$zone_id, $domain_name, $key_type, $bits, $algorithm);
                            $this->setMessage('dnssec', 'success', _('Zone key has been added successfully.'));
                            $this->redirect('/zones/' . $zone_id . '/dnssec');
                        } else {
                            $this->logger->error('Failed to add DNSSEC key: domain={domain}, key_type={key_type}, bits={bits}, algorithm={algorithm}', ['domain' => $domain_name, 'key_type' => $key_type, 'bits' => $bits, 'algorithm' => $algorithm]);
                            $this->setMessage('dnssec_add_key', 'error', _('Failed to add new DNSSEC key.'));
                        }
                    } catch (Exception $e) {
                        $this->logger->error('Exception adding DNSSEC key: {error}', ['error' => $e->getMessage()]);
                        $this->setMessage('dnssec_add_key', 'error', _('An error occurred while adding the DNSSEC key: ') . $e->getMessage());
                    }
                }
            } else {
                $this->setMessage('dnssec_add_key', 'error', _('Please select both algorithm and bits'));
            }
        }

        if (str_starts_with($domain_name, "xn--")) {
            $idn_zone_name = DnsIdnService::toUtf8($domain_name);
        } else {
            $idn_zone_name = "";
        }

        // Check PowerDNS version to determine if CSK should be the default
        $pdnsVersion = DnssecProviderFactory::getPowerDnsVersion($this->getConfig());
        $supportsCsk = DnssecProviderFactory::supportsDefaultCsk($pdnsVersion);

        // If no key type is selected yet and PowerDNS 4.0+ is detected, default to CSK
        if (empty($key_type) && $supportsCsk) {
            $key_type = 'csk';
        }

        // Set default values for algorithm and bits if not already set
        if (empty($algorithm)) {
            $algorithm = DnssecAlgorithmName::ECDSA256; // Default to ECDSA P-256
        }

        if (empty($bits)) {
            $bits = '256'; // Default to 256 bits
        }

        $this->setPageTitle(_('DNSSEC'));

        $this->render('dnssec_add_key.html', [
            'zone_id' => $zone_id,
            'domain_name' => $domain_name,
            'idn_zone_name' => $idn_zone_name,
            'key_type' => $key_type,
            'bits' => $bits,
            'algorithm' => $algorithm,
            'algorithm_names' => DnssecAlgorithmName::getSupportedAlgorithmNamesForCapabilities($this->getPdnsCapabilities()),
        ]);
    }
}
