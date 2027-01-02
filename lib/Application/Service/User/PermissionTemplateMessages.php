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

namespace Poweradmin\Application\Service\User;

use Poweradmin\Domain\Service\User\PermissionTemplateDeleteResult;

/**
 * Words a permission template delete outcome for the web flash messages.
 */
final class PermissionTemplateMessages
{
    public static function deleted(): string
    {
        return _('The permission template has been deleted successfully.');
    }

    public static function forDeleteResult(PermissionTemplateDeleteResult $result): string
    {
        return match ($result) {
            PermissionTemplateDeleteResult::DELETED => self::deleted(),
            PermissionTemplateDeleteResult::IN_USE_BY_BOTH => _('This template is assigned to at least one user and one group.'),
            PermissionTemplateDeleteResult::IN_USE_BY_USERS => _('This template is assigned to at least one user.'),
            PermissionTemplateDeleteResult::IN_USE_BY_GROUPS => _('This template is assigned to at least one group.'),
            PermissionTemplateDeleteResult::IN_USE_BY_API_KEYS => _('This template is assigned to at least one API key.'),
        };
    }
}
