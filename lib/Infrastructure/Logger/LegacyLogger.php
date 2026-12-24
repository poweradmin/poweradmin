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

namespace Poweradmin\Infrastructure\Logger;

use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Service\UserContextService;
use PDO;

class LegacyLogger
{
    private PDO $db;
    private ConfigurationManager $config;
    private ?DnsBackendProvider $backendProvider;

    public function __construct($db, ?DnsBackendProvider $backendProvider = null)
    {
        $this->db = $db;
        $this->config = ConfigurationManager::getInstance();
        $this->config->initialize();
        $this->backendProvider = $backendProvider;
    }

    /**
     * A username as the user: field stores it. Colon and space are encoded so a name cannot
     * pass for another field or for a shorter name in the log filters (SQL builds the same
     * form with REPLACE()); other names are unchanged.
     */
    public static function userField(string $username): string
    {
        return str_replace([':', ' '], ['%3A', '%20'], $username);
    }

    /**
     * Encodes the signed-in user's name in the leading "[client_ip:.. ]user:<name> " field of a
     * line, so the many call sites that pass the raw name need no change.
     */
    private function encodeActor(string $message): string
    {
        $actor = (new UserContextService())->getLoggedInUsername() ?? '';
        if ($actor === '' || self::userField($actor) === $actor) {
            return $message;
        }

        if (preg_match('/^(?:client_ip:\S* )?user:/', $message, $m) !== 1) {
            return $message;
        }

        $prefix = $m[0];
        if (!str_starts_with(substr($message, strlen($prefix)), $actor . ' ')) {
            return $message;
        }

        return $prefix . self::userField($actor) . substr($message, strlen($prefix) + strlen($actor));
    }

    /**
     * After the leading "client_ip:.. user:.. operation:.." fields, a value must not pass for
     * one of them or carry a control character, whichever call site built the line.
     */
    private function protectFields(string $message): string
    {
        if (preg_match('/^client_ip:\S* (?:user:\S* )?operation:\S+/', $message, $m) !== 1) {
            return $message;
        }

        $tail = (string)preg_replace('/[\x00-\x1F\x7F]/', '?', substr($message, strlen($m[0])));
        $tail = (string)preg_replace('/(?<=[ ?])(client_ip|user|operation):/i', '$1%3A', $tail);

        return $m[0] . $tail;
    }

    private function prepare(string $message): string
    {
        // Invalid UTF-8 (a raw byte in a request URI) would make PostgreSQL refuse the insert.
        return $this->protectFields(mb_scrub($this->encodeActor($message), 'UTF-8'));
    }

    private function doLog(string $message, int $priority, ?int $zone_id = null): void
    {
        $message = $this->prepare($message);
        $syslog_use = $this->config->get('logging', 'syslog_enabled');
        $syslog_ident = $this->config->get('logging', 'syslog_identity');
        $syslog_facility = $this->config->get('logging', 'syslog_facility');
        $dblog_use = $this->config->get('logging', 'database_enabled');

        if ($syslog_use) {
            openlog($syslog_ident, LOG_PERROR, $syslog_facility);
            syslog($priority, $message);
            closelog();
        }

        if ($dblog_use) {
            $logType = $zone_id !== null ? LogType::ZONE : LogType::USER;

            if ($logType === LogType::ZONE) {
                $dbZoneLogger = new DbZoneLogger($this->db, $this->backendProvider);
                $dbZoneLogger->doLog($message, $zone_id, $priority);
            } else {
                $dbUserLogger = new DbUserLogger($this->db);
                $dbUserLogger->doLog($message, $priority);
            }
        }
    }

    public function logError(string $message, ?int $zone_id = null): void
    {
        $this->doLog($message, LOG_ERR, $zone_id);
    }

    public function logWarn(string $message, ?int $zone_id = null): void
    {
        $this->doLog($message, LOG_WARNING, $zone_id);
    }

    public function logNotice(string $message): void
    {
        $this->doLog($message, LOG_NOTICE);
    }

    public function logInfo(string $message, ?int $zone_id = null): void
    {
        $this->doLog($message, LOG_INFO, $zone_id);
    }

    public function logGroupInfo(string $message, ?int $group_id): void
    {
        $this->doLogWithGroup($message, LOG_INFO, $group_id);
    }

    public function logGroupWarning(string $message, ?int $group_id): void
    {
        $this->doLogWithGroup($message, LOG_WARNING, $group_id);
    }

    public function logApiInfo(string $message): void
    {
        $this->doLogWithApi($message, LOG_INFO);
    }

    private function doLogWithApi(string $message, int $priority): void
    {
        $message = $this->prepare($message);
        $syslog_use = $this->config->get('logging', 'syslog_enabled');
        $syslog_ident = $this->config->get('logging', 'syslog_identity');
        $syslog_facility = $this->config->get('logging', 'syslog_facility');
        $dblog_use = $this->config->get('logging', 'database_enabled');

        if ($syslog_use) {
            openlog($syslog_ident, LOG_PERROR, $syslog_facility);
            syslog($priority, $message);
            closelog();
        }

        if ($dblog_use) {
            $dbApiLogger = new DbApiLogger($this->db);
            $dbApiLogger->doLog($message, $priority);
        }
    }

    private function doLogWithGroup(string $message, int $priority, ?int $group_id): void
    {
        $message = $this->prepare($message);
        $syslog_use = $this->config->get('logging', 'syslog_enabled');
        $syslog_ident = $this->config->get('logging', 'syslog_identity');
        $syslog_facility = $this->config->get('logging', 'syslog_facility');
        $dblog_use = $this->config->get('logging', 'database_enabled');

        if ($syslog_use) {
            openlog($syslog_ident, LOG_PERROR, $syslog_facility);
            syslog($priority, $message);
            closelog();
        }

        if ($dblog_use) {
            $dbGroupLogger = new DbGroupLogger($this->db);
            $dbGroupLogger->doLog($message, $group_id, $priority);
        }
    }
}
