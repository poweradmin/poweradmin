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

    /** The login name as a `user:` log field carries it, so a space or colon cannot start another field. */
    public static function encodeUser(?string $name): string
    {
        return str_replace([':', ' '], ['%3A', '%20'], (string)$name);
    }

    /** Same encoding as encodeUser(), as a SQL expression over a column. */
    public static function encodeUserSql(string $column): string
    {
        return "REPLACE(REPLACE($column, ':', '%3A'), ' ', '%20')";
    }

    /** A free-text value (record content, name, zone) with control characters and a colon after a letter percent-encoded, so it cannot pass for another log field. */
    public static function value(string|int|float|null $value): string
    {
        $value = (string)preg_replace('/[\x00-\x1F\x7F]/', '?', (string)$value);

        return preg_replace('/(?<=[\p{L}_]):/u', '%3A', $value)
            ?? (string)preg_replace('/(?<=[A-Za-z_]):/', '%3A', $value);
    }

    /** Safety net for every audit line: no control characters, and no client_ip, user or operation field after the operation token. */
    public static function guardLine(string $message): string
    {
        // Invalid UTF-8 (a raw byte in a request URI) would make PostgreSQL refuse the insert.
        $message = mb_scrub($message, 'UTF-8');
        if (!preg_match('/ operation:/', $message)) {
            return $message;
        }

        $message = (string)preg_replace('/[\x00-\x1F\x7F]/', '?', $message);
        preg_match('/^(.*? operation:\S*)(.*)$/s', $message, $m);

        return $m[1] . (string)preg_replace('/(?<=[ ?])(client_ip|user|operation):/i', '$1%3A', $m[2]);
    }

    /** Escapes LIKE wildcards with `!`; the query must say ESCAPE '!'. */
    public static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    private function doLog(string $message, int $priority, ?int $zone_id = null): void
    {
        $message = self::guardLine($message);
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
        $message = self::guardLine($message);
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
        $message = self::guardLine($message);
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
