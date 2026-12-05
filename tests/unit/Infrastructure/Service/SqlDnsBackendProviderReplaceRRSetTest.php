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

namespace Poweradmin\Tests\Unit\Infrastructure\Service;

use PDO;
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use Psr\Log\NullLogger;
use TestHelpers\FakeConfiguration;
use TestHelpers\SqliteDnsBackendTestCase;

/**
 * The SQL backend replaces a set by deleting the name's rows of that type and inserting the new ones.
 */
class SqlDnsBackendProviderReplaceRRSetTest extends SqliteDnsBackendTestCase
{
    public function testOnlyTheRowsOfThatNameAndTypeAreReplaced(): void
    {
        $db = $this->sqliteRecordsDb([
            [1, 10, 'www.example.com', 'A', '192.0.2.1'],
            [2, 10, 'www.example.com', 'A', '192.0.2.2'],
            [3, 10, 'www.example.com', 'AAAA', '2001:db8::1'],
            [4, 11, 'www.example.com', 'A', '198.51.100.1'],
        ]);
        foreach (['CREATE TABLE records_zone_templ (record_id INTEGER)', 'CREATE TABLE comments (id INTEGER PRIMARY KEY)', 'CREATE TABLE record_comment_links (record_id TEXT, comment_id INTEGER)'] as $sql) {
            $db->exec($sql);
        }
        $provider = new SqlDnsBackendProvider($db, new FakeConfiguration(), new NullLogger());

        $ids = $provider->replaceRRSet(10, 'WWW.example.com', 'A', 300, [['content' => '192.0.2.9', 'prio' => 0, 'disabled' => 1]]);

        $this->assertNotNull($ids);
        $this->assertCount(1, $ids);
        $rows = $db->query('SELECT domain_id, name, type, content, ttl, disabled FROM records ORDER BY id')->fetchAll(PDO::FETCH_NUM);
        $this->assertEquals([
            [10, 'www.example.com', 'AAAA', '2001:db8::1', 3600, 0],
            [11, 'www.example.com', 'A', '198.51.100.1', 3600, 0],
            [10, 'www.example.com', 'A', '192.0.2.9', 300, 1],
        ], $rows);
    }
}
