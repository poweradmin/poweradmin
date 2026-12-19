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

namespace Poweradmin\Tests\Unit\Infrastructure\Repository;

use DateTime;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\UserMfa;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Repository\DbUserMfaRepository;

#[CoversClass(DbUserMfaRepository::class)]
class DbUserMfaRepositoryClaimTest extends TestCase
{
    private PDO $db;
    private DbUserMfaRepository $repository;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('CREATE TABLE user_mfa (id INTEGER PRIMARY KEY, enabled INTEGER DEFAULT 1, secret TEXT NULL, recovery_codes TEXT NULL, updated_at TEXT NULL, type TEXT, verification_data TEXT NULL, last_used_at TEXT NULL)');
        $this->db->exec("INSERT INTO user_mfa (id, secret, type, verification_data) VALUES (1, 'JBSWY3DPEHPK3PXP', 'app', NULL), (2, 'x', 'email', NULL)");
        $this->repository = new DbUserMfaRepository($this->db, $this->createMock(ConfigurationManager::class));
    }

    #[Test]
    public function testClaimSucceedsOnceFromTheSameExpectedValue(): void
    {
        $this->assertTrue($this->repository->claimVerificationData(1, null, '{"totp_step":10}'));
        $this->assertFalse($this->repository->claimVerificationData(1, null, '{"totp_step":10}'));
        $this->assertTrue($this->repository->claimVerificationData(1, '{"totp_step":10}', '{"totp_step":11}'));
        $this->assertFalse($this->repository->claimVerificationData(1, '{"totp_step":10}', '{"totp_step":12}'));
    }

    #[Test]
    public function testClaimStoresTheValueAndLastUsed(): void
    {
        $this->repository->claimVerificationData(1, null, '{"totp_step":10}');

        $row = $this->db->query('SELECT verification_data, last_used_at FROM user_mfa WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('{"totp_step":10}', $row['verification_data']);
        $this->assertNotNull($row['last_used_at']);
    }

    #[Test]
    public function testClaimIgnoresNonAppRows(): void
    {
        $this->assertFalse($this->repository->claimVerificationData(2, null, '{"totp_step":10}'));
    }

    #[Test]
    public function testStaleSaveDoesNotRollBackTheClaimedStep(): void
    {
        $stale = new UserMfa(1, 1, true, 'JBSWY3DPEHPK3PXP', null, 'app', null, new DateTime(), null, null);
        $this->repository->claimVerificationData(1, null, '{"totp_step":10}');

        $this->repository->save($stale);

        $stored = $this->db->query('SELECT verification_data FROM user_mfa WHERE id = 1')->fetchColumn();
        $this->assertSame('{"totp_step":10}', $stored);
    }

    #[Test]
    public function testSaveWithNewSecretResetsTheStep(): void
    {
        $this->repository->claimVerificationData(1, null, '{"totp_step":10}');
        $fresh = new UserMfa(1, 1, false, 'NEWSECRETNEWSECR', null, 'app', null, new DateTime(), null, '[]');

        $this->repository->save($fresh);

        $stored = $this->db->query('SELECT verification_data FROM user_mfa WHERE id = 1')->fetchColumn();
        $this->assertSame('[]', $stored);
    }
}
