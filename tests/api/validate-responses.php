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

use TestHelpers\OpenApiResponseValidator;

require_once __DIR__ . '/../helpers/OpenApiResponseValidator.php';

$directory = $argv[1];
$spec = json_decode(file_get_contents($directory . '/spec.json'), true, 512, JSON_THROW_ON_ERROR);
$contract = new OpenApiResponseValidator($spec);
$files = glob($directory . '/response.????????');
if (!$files) {
    fwrite(STDERR, "No API v2 responses captured\n");
    exit(1);
}

$failed = 0;
foreach ($files as $file) {
    $metadata = file($file . '.meta', FILE_IGNORE_NEW_LINES);
    if (!$metadata || count($metadata) !== 5) {
        fwrite(STDERR, "Incomplete API response capture\n");
        $failed++;
        continue;
    }
    [$method, $status, $url, $media, $routerError] = $metadata;
    try {
        $contract->validate($method, $url, (int)$status, $media, file_get_contents($file), $routerError === '' ? null : (int)$routerError);
    } catch (UnexpectedValueException | JsonException $e) {
        $failed++;
        // Keep credentials, query strings and response values out of the report.
        $path = parse_url($url, PHP_URL_PATH);
        fwrite(STDERR, "$method $path HTTP $status: {$e->getMessage()}\n");
    }
}
printf("OpenAPI: %d responses, %d violations\n", count($files), $failed);
exit($failed > 0 ? 1 : 0);
