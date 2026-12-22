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

use Poweradmin\Infrastructure\Utility\IpAddressRetriever;

class LdapUserEventLogger
{
    private LegacyLogger $logger;
    private IpAddressRetriever $ipRetriever;

    public function __construct($db)
    {
        $this->logger = new LegacyLogger($db);
        $this->ipRetriever = new IpAddressRetriever($_SERVER);
    }

    public function logFailedReason($reason): void
    {
        $this->logger->logError(sprintf('Failed LDAP authentication attempt from [%s] Reason: %s failed', $this->ipRetriever->getClientIp(), $reason));
    }

    public function logSuccessAuth(): void
    {
        $this->logger->logNotice(sprintf('Successful LDAP authentication attempt from [%s] for user \'%s\'', $this->ipRetriever->getClientIp(), self::logName($_SESSION['userlogin'] ?? '')));
    }

    public function logFailedAuth(): void
    {
        $this->logger->logWarn(sprintf('Failed LDAP authentication attempt from [%s] for user \'%s\' Reason: No such user', $this->ipRetriever->getClientIp(), self::logName($_SESSION['userlogin'] ?? '')));
    }

    public function logFailedDuplicateAuth(): void
    {
        $this->logger->logError(sprintf('Failed LDAP authentication attempt from [%s] for user \'%s\' Reason: Duplicate usernames detected', $this->ipRetriever->getClientIp(), self::logName($_SESSION['userlogin'] ?? '')));
    }

    public function logFailedIncorrectPass(): void
    {
        $this->logger->logWarn(sprintf('Failed LDAP authentication attempt from [%s] for user \'%s\' Reason: Incorrect password', $this->ipRetriever->getClientIp(), self::logName($_SESSION['userlogin'] ?? '')));
    }

    public function logFailedUserInactive(): void
    {
        $this->logger->logWarn(sprintf('Failed LDAP authentication attempt from [%s] for user \'%s\' Reason: User is inactive', $this->ipRetriever->getClientIp(), self::logName($_SESSION['userlogin'] ?? '')));
    }

    /** The login name as the sign-in line carries it: no line breaks, and no "name:" that a fail2ban filter could read as a field */
    private static function logName(mixed $name): string
    {
        return str_replace(':', '%3A', (string)preg_replace('/[\x00-\x1F\x7F]/', '?', mb_scrub((string)$name, 'UTF-8')));
    }
}
