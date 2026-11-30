<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2009  Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2026  Poweradmin Development Team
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

namespace Poweradmin\Application\Controller\System;

use Poweradmin\Application\Controller\BaseController;
use Poweradmin\Application\Http\RequestContext;

/**
 * Answers unmatched routes with a 404 page, or a JSON error for API callers.
 */
final class NotFoundController extends BaseController
{
    public function __construct(array $request)
    {
        // Disable authentication for 404 pages
        parent::__construct($request, false);
    }

    /**
     * Serving a 404 changes nothing, and the response must stay a 404 for any
     * verb rather than becoming a token error page.
     */
    protected function requiresCsrfValidation(): bool
    {
        return false;
    }

    public function run(): void
    {
        // Set 404 HTTP status code
        http_response_code(404);

        // Check if the request expects JSON
        if (RequestContext::expectsJson()) {
            header('Content-Type: application/json');
            // v2 wraps errors as {success:false,data,message}; other JSON callers keep the legacy shape.
            if (RequestContext::isV2ApiRequest()) {
                echo json_encode([
                    'success' => false,
                    'data' => null,
                    'message' => 'The requested resource was not found'
                ]);
            } else {
                echo json_encode([
                    'error' => 'Not Found',
                    'message' => 'The requested resource was not found',
                    'status' => 404
                ]);
            }
            return;
        }

        // For regular web requests, show 404 page
        $this->setPageTitle(_('Page Not Found'));
        $this->render('404.html', [
            'title' => _('Page Not Found')
        ]);
    }
}
