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

namespace Poweradmin\Infrastructure\Session;

use Poweradmin\Domain\Enum\AuthMethod;
use Poweradmin\Domain\Port\ActorInterface;
use Poweradmin\Domain\Port\SessionInterface;
use Poweradmin\Domain\Service\Auth\SessionKeys;

/**
 * The actor of a web request: whoever the session says is logged in.
 */
class SessionActor implements ActorInterface
{
    public function __construct(private readonly SessionInterface $session)
    {
    }

    public function userId(): ?int
    {
        return $this->session->get(SessionKeys::USERID);
    }

    public function username(): ?string
    {
        return $this->session->get(SessionKeys::USERLOGIN);
    }

    public function changeOrigin(): array
    {
        $method = $this->session->get(SessionKeys::AUTH_USED) ?? $this->session->get(SessionKeys::AUTH_METHOD_USED);
        $login = match ($method) {
            'internal', AuthMethod::SQL->value => 'local',
            AuthMethod::LDAP->value, AuthMethod::OIDC->value, AuthMethod::SAML->value, AuthMethod::REMOTE_USER->value => $method,
            default => null,
        };

        return ['source' => 'web', 'login_method' => $login];
    }
}
