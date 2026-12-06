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

use Poweradmin\Infrastructure\Repository\SqlRecordRepository;
use Poweradmin\Infrastructure\Service\SqlDnsBackendProvider;
use Psr\Log\NullLogger;
use TestHelpers\FakeConfiguration;
use TestHelpers\SqliteDnsBackendTestCase;

/**
 * An MX or SRV target held at one priority does not make it exist at another, as the
 * duplicate checks see it; without a priority any one counts, as before.
 */
class SqlRecordExistsPriorityTest extends SqliteDnsBackendTestCase
{
    public function testTheBackendMatchesAnMxTargetOnlyAtItsOwnPriority(): void
    {
        $db = $this->sqliteRecordsDb([[1, 10, 'example.com', 'MX', 'mail.example.com']]);
        $db->exec('UPDATE records SET prio = 10');
        $provider = new SqlDnsBackendProvider($db, new FakeConfiguration(), new NullLogger());

        $this->assertTrue($provider->recordExists(10, 'example.com', 'MX', 'mail.example.com', 10));
        $this->assertFalse($provider->recordExists(10, 'example.com', 'MX', 'mail.example.com', 20));
        $this->assertTrue($provider->recordExists(10, 'example.com', 'MX', 'mail.example.com'));

        // A legacy row without a priority counts as priority 0, as the duplicate checks read it
        $db->exec('UPDATE records SET prio = NULL');
        $this->assertTrue($provider->recordExists(10, 'example.com', 'MX', 'mail.example.com', 0));
    }

    public function testAnOlderKxRowWithItsPreferenceInPrioIsFoundInEitherForm(): void
    {
        $db = $this->sqliteRecordsDb([[1, 10, 'example.com', 'KX', 'kx.example.com'], [2, 10, 'example.com', 'KX', 'kx0.example.com']]);
        $db->exec("UPDATE records SET prio = 20 WHERE id = 1");
        $db->exec("UPDATE records SET prio = 0 WHERE id = 2");
        $provider = new SqlDnsBackendProvider($db, new FakeConfiguration(), new NullLogger());
        $repository = new SqlRecordRepository($db, new FakeConfiguration(['database' => ['type' => 'sqlite', 'pdns_db_name' => '']]));

        foreach ([$provider, $repository] as $lookup) {
            $this->assertTrue($lookup->recordExists(10, 'example.com', 'KX', '20 kx.example.com'));
            $this->assertFalse($lookup->recordExists(10, 'example.com', 'KX', '30 kx.example.com'));
            // A bare row with prio 0 is the default preference
            $this->assertTrue($lookup->recordExists(10, 'example.com', 'KX', '10 kx0.example.com'));
            $this->assertFalse($lookup->recordExists(10, 'example.com', 'KX', '0 kx.example.com'));
            // The bare prio 0 row means preference 10, so it is not "0 kx0"
            $this->assertFalse($lookup->recordExists(10, 'example.com', 'KX', '0 kx0.example.com'));
        }
    }

    public function testTheRepositoryMatchesAnMxTargetOnlyAtItsOwnPriority(): void
    {
        $db = $this->sqliteRecordsDb([[1, 10, 'example.com', 'MX', 'mail.example.com'], [2, 10, 'example.com', 'TXT', '"a"']]);
        $db->exec("UPDATE records SET prio = 10 WHERE type = 'MX'");
        $repository = new SqlRecordRepository($db, new FakeConfiguration(['database' => ['type' => 'sqlite', 'pdns_db_name' => '']]));

        $this->assertTrue($repository->recordExists(10, 'example.com', 'MX', 'mail.example.com', 10));
        $this->assertFalse($repository->recordExists(10, 'example.com', 'MX', 'mail.example.com', 20));
        $this->assertTrue($repository->recordExists(10, 'example.com', 'MX', 'mail.example.com'));
        // A type without a priority column ignores the priority given
        $this->assertTrue($repository->recordExists(10, 'example.com', 'TXT', '"a"', 5));

        $db->exec("UPDATE records SET prio = NULL WHERE type = 'MX'");
        $this->assertTrue($repository->recordExists(10, 'example.com', 'MX', 'mail.example.com', 0));
    }
}
