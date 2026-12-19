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

namespace Poweradmin\Domain\Service\Dns;

use PDO;
use Poweradmin\Application\Service\DnsBackendProviderFactory;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\DnsValidation\HostnameValidator;
use Poweradmin\Domain\Service\DnsValidation\IPAddressValidator;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Service\MessageService;
use Poweradmin\Infrastructure\Database\DbCompat;
use Poweradmin\Infrastructure\Database\TableNameService;
use Poweradmin\Infrastructure\Database\PdnsTable;

/**
 * Service class for managing PowerDNS supermasters
 */
class SupermasterManager implements SupermasterManagerInterface
{
    private PDO $db;
    private ConfigurationManager $config;
    private MessageService $messageService;
    private HostnameValidator $hostnameValidator;
    private IPAddressValidator $ipAddressValidator;
    private TableNameService $tableNameService;
    private DnsBackendProvider $backendProvider;

    /**
     * Constructor
     *
     * @param PDO $db Database connection
     * @param ConfigurationManager $config Configuration manager
     * @param DnsBackendProvider|null $backendProvider DNS backend provider (auto-created if null)
     */
    public function __construct(PDO $db, ConfigurationManager $config, ?DnsBackendProvider $backendProvider = null)
    {
        $this->db = $db;
        $this->config = $config;
        $this->messageService = new MessageService();
        $this->hostnameValidator = new HostnameValidator($config);
        $this->ipAddressValidator = new IPAddressValidator();
        $this->tableNameService = new TableNameService($config);
        $this->backendProvider = $backendProvider ?? DnsBackendProviderFactory::create($db, $config);
    }

    private function isApiBackend(): bool
    {
        return $this->backendProvider->isApiBackend();
    }

    /**
     * Add Supermaster
     *
     * Add a trusted supermaster to the global supermasters table
     *
     * @param string $master_ip Supermaster IP address
     * @param string $ns_name Hostname of supermasterfound in NS records for domain
     * @param string $account Account name used for tracking
     *
     * @return boolean true on success
     */
    public function addSupermaster(string $master_ip, string $ns_name, string $account): bool
    {
        $ns_name = self::normalizeNsName($ns_name);
        if (!$this->ipAddressValidator->isValidIPv4($master_ip) && !$this->ipAddressValidator->isValidIPv6($master_ip)) {
            $this->messageService->addSystemError(_('This is not a valid IPv4 or IPv6 address.'));
            return false;
        }

        if (!$this->hostnameValidator->isValid($ns_name)) {
            $this->messageService->addSystemError(_('Invalid hostname.'));
            return false;
        }

        if (!self::validateAccount($account)) {
            $this->messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s %s'), "addSupermaster", "given account name is invalid (alpha chars only)"));
            return false;
        }

        if ($this->supermasterIpNameExists($master_ip, $ns_name)) {
            $this->messageService->addSystemError(_('There is already a supermaster with this IP address and hostname.'));
            return false;
        } else {
            return $this->backendProvider->addSupermaster($master_ip, $ns_name, $account);
        }
    }

    /**
     * Delete Supermaster
     *
     * Delete a supermaster from the global supermasters table
     *
     * @param string $master_ip Supermaster IP address
     * @param string $ns_name Hostname of supermaster
     *
     * @return boolean true on success
     */
    public function deleteSupermaster(string $master_ip, string $ns_name): bool
    {
        if ($this->ipAddressValidator->isValidIPv4($master_ip) || $this->ipAddressValidator->isValidIPv6($master_ip) || $this->hostnameValidator->isValid($ns_name)) {
            return $this->backendProvider->deleteSupermaster($master_ip, $ns_name);
        } else {
            $this->messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s %s'), "deleteSupermaster", "No or no valid ipv4 or ipv6 address given."));
        }
        return false;
    }

    /**
     * Get All Supermasters
     *
     * Gets an array of arrays of supermaster details
     *
     * @return array[] supermasters detail [master_ip,ns_name,account]s
     */
    public function getSupermasters(): array
    {
        if ($this->isApiBackend()) {
            $apiSupermasters = $this->backendProvider->getSupermasters();
            $supermasters = [];
            foreach ($apiSupermasters as $sm) {
                $ip = $sm['ip'] ?? $sm['master_ip'] ?? '';
                $nameserver = $sm['nameserver'] ?? $sm['ns_name'] ?? '';
                $account = $sm['account'] ?? '';

                // Enrich with user fullname from Poweradmin users table
                $fullname = '';
                if ($account !== '') {
                    $stmt = $this->db->prepare("SELECT fullname FROM users WHERE username = ?");
                    $stmt->execute([$account]);
                    $fullname = $stmt->fetchColumn() ?: '';
                }

                $supermasters[] = [
                    "master_ip" => $ip,
                    "ns_name" => $nameserver,
                    "account" => $account,
                    "fullname" => $fullname,
                ];
            }
            return $supermasters;
        }

        $supermasters_table = $this->tableNameService->getTable(PdnsTable::SUPERMASTERS);
        $accountMatch = DbCompat::accentSensitiveEquals($this->config->get('database', 'type'), 's.account', 'u.username');

        $result = $this->db->query("SELECT s.ip, s.nameserver, s.account, u.fullname
                                     FROM $supermasters_table s
                                     LEFT JOIN users u ON $accountMatch");

        $supermasters = array();

        while ($r = $result->fetch()) {
            $supermasters[] = array(
                "master_ip" => $r["ip"],
                "ns_name" => $r["nameserver"],
                "account" => $r["account"],
                "fullname" => $r["fullname"] ?? '',
            );
        }
        return $supermasters;
    }

    /**
     * Get Supermaster Info from IP
     *
     * Retrieve supermaster details from supermaster IP address
     *
     * @param string $master_ip Supermaster IP address
     * @param string|null $ns_name Nameserver to match as well, as (ip, nameserver) is the key
     *
     * @return array array of supermaster details
     */
    public function getSupermasterInfoFromIp(string $master_ip, ?string $ns_name = null): array
    {
        if (!$this->ipAddressValidator->isValidIPv4($master_ip) && !$this->ipAddressValidator->isValidIPv6($master_ip)) {
            $this->messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s %s'), "getSupermasterInfoFromIp", "No or no valid ipv4 or ipv6 address given."));
            return array();
        }

        if ($this->isApiBackend()) {
            $allSupermasters = $this->getSupermasters();
            foreach ($allSupermasters as $sm) {
                if ($sm['master_ip'] === $master_ip && ($ns_name === null || $sm['ns_name'] === $ns_name)) {
                    return $sm;
                }
            }
            return array();
        }

        $supermasters_table = $this->tableNameService->getTable(PdnsTable::SUPERMASTERS);
        $accountMatch = DbCompat::accentSensitiveEquals($this->config->get('database', 'type'), 's.account', 'u.username');

        $stmt = $this->db->prepare("SELECT s.ip, s.nameserver, s.account, u.fullname
                                     FROM $supermasters_table s
                                     LEFT JOIN users u ON $accountMatch
                                     WHERE s.ip = :master_ip" . ($ns_name !== null ? " AND s.nameserver = :ns_name" : ""));
        $stmt->execute($ns_name !== null ? [':master_ip' => $master_ip, ':ns_name' => $ns_name] : [':master_ip' => $master_ip]);
        $result = $stmt->fetch();

        if (!$result) {
            return array();
        }

        return array(
            "master_ip" => $result["ip"],
            "ns_name" => $result["nameserver"],
            "account" => $result["account"],
            "fullname" => $result["fullname"] ?? ''
        );
    }

    /**
     * Check if Supermaster IP address exists
     *
     * @param string $master_ip Supermaster IP
     *
     * @return boolean true if exists, otherwise false
     */
    public function supermasterExists(string $master_ip): bool
    {
        if (!$this->ipAddressValidator->isValidIPv4($master_ip) && !$this->ipAddressValidator->isValidIPv6($master_ip)) {
            $this->messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s %s'), "supermasterExists", "No or no valid IPv4 or IPv6 address given."));
            return false;
        }

        if ($this->isApiBackend()) {
            $allSupermasters = $this->getSupermasters();
            foreach ($allSupermasters as $sm) {
                if ($sm['master_ip'] === $master_ip) {
                    return true;
                }
            }
            return false;
        }

        $supermasters_table = $this->tableNameService->getTable(PdnsTable::SUPERMASTERS);

        $stmt = $this->db->prepare("SELECT ip FROM $supermasters_table WHERE ip = :master_ip");
        $stmt->execute([':master_ip' => $master_ip]);
        $result = $stmt->fetchColumn();
        return (bool)$result;
    }

    /**
     * Check if Supermaster IP Address and NS Name combo exists
     *
     * @param string $master_ip Supermaster IP Address
     * @param string $ns_name Supermaster NS Name
     *
     * @return boolean true if exists, false otherwise
     */
    public function supermasterIpNameExists(string $master_ip, string $ns_name): bool
    {
        if ((!$this->ipAddressValidator->isValidIPv4($master_ip) && !$this->ipAddressValidator->isValidIPv6($master_ip)) || !$this->hostnameValidator->isValid($ns_name)) {
            $this->messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s %s'), "supermasterExists", "No or no valid IPv4 or IPv6 address given."));
            return false;
        }

        if ($this->isApiBackend()) {
            $allSupermasters = $this->getSupermasters();
            foreach ($allSupermasters as $sm) {
                if ($sm['master_ip'] === $master_ip && $sm['ns_name'] === $ns_name) {
                    return true;
                }
            }
            return false;
        }

        $supermasters_table = $this->tableNameService->getTable(PdnsTable::SUPERMASTERS);

        $stmt = $this->db->prepare("SELECT ip FROM $supermasters_table WHERE ip = :master_ip AND nameserver = :ns_name");
        $stmt->execute([
            ':master_ip' => $master_ip,
            ':ns_name' => $ns_name
        ]);
        $result = $stmt->fetchColumn();
        return (bool)$result;
    }

    /**
     * Update Supermaster
     *
     * Update a trusted supermaster in the global supermasters table
     *
     * @param string $old_master_ip Original supermaster IP address
     * @param string $old_ns_name Original hostname of supermaster
     * @param string $new_master_ip New supermaster IP address
     * @param string $new_ns_name New hostname of supermaster
     * @param string $account Account name used for tracking
     *
     * @return boolean true on success
     */
    public function updateSupermaster(string $old_master_ip, string $old_ns_name, string $new_master_ip, string $new_ns_name, string $account): bool
    {
        $new_ns_name = self::normalizeNsName($new_ns_name);
        // Validate IP addresses
        if (!$this->ipAddressValidator->isValidIPv4($new_master_ip) && !$this->ipAddressValidator->isValidIPv6($new_master_ip)) {
            $this->messageService->addSystemError(_('This is not a valid IPv4 or IPv6 address.'));
            return false;
        }

        // Validate hostnames
        if (!$this->hostnameValidator->isValid($new_ns_name)) {
            $this->messageService->addSystemError(_('Invalid hostname.'));
            return false;
        }

        // Validate account
        if (!self::validateAccount($account)) {
            $this->messageService->addSystemError(sprintf(_('Invalid argument(s) given to function %s %s'), "updateSupermaster", "given account name is invalid (alpha chars only)"));
            return false;
        }

        // Check if source supermaster exists
        if (!$this->supermasterIpNameExists($old_master_ip, $old_ns_name)) {
            $this->messageService->addSystemError(_('The supermaster you are trying to edit does not exist.'));
            return false;
        }

        // Check for duplicate if IP or hostname changed
        if (
            ($old_master_ip !== $new_master_ip || $old_ns_name !== $new_ns_name)
            && $this->supermasterIpNameExists($new_master_ip, $new_ns_name)
        ) {
            $this->messageService->addSystemError(_('There is already a supermaster with this IP address and hostname.'));
            return false;
        }

        return $this->backendProvider->updateSupermaster($old_master_ip, $old_ns_name, $new_master_ip, $new_ns_name, $account);
    }

    /**
     * Get distinct slave server IP addresses
     *
     * @return array List of unique slave server IP addresses
     */
    public function getSlaveServerIPs(): array
    {
        if ($this->isApiBackend()) {
            $allSupermasters = $this->getSupermasters();
            $ips = [];
            foreach ($allSupermasters as $sm) {
                $ips[$sm['master_ip']] = true;
            }
            return array_keys($ips);
        }

        $supermasters_table = $this->tableNameService->getTable(PdnsTable::SUPERMASTERS);

        $result = $this->db->query("SELECT ip FROM $supermasters_table GROUP BY ip");

        $slaveServerIPs = [];
        if ($result) {
            while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
                $slaveServerIPs[] = $row['ip'];
            }
        }

        return $slaveServerIPs;
    }

    /**
     * Validate Account is valid string
     *
     * @param string $account Account name alphanumeric and ._-
     *
     * @return boolean true is valid, false otherwise
     */
    public static function validateAccount(string $account): bool
    {
        if (preg_match("/^[A-Z0-9._-]+$/i", $account)) {
            return true;
        } else {
            return false;
        }
    }

    /**
     * PowerDNS compares this name with the NS records it receives, which carry no trailing dot, as an exact string.
     */
    private static function normalizeNsName(string $ns_name): string
    {
        return rtrim(trim($ns_name), '.');
    }
}
