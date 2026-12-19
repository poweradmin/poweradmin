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

namespace Poweradmin\Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\UserMfa;
use Poweradmin\Infrastructure\Repository\DbUserMfaRepository;
use TestHelpers\FakeConfiguration;

/**
 * The single-use TOTP step claim on the real engines. Runs in a rolled-back
 * transaction against the devcontainer; skipped when it is unreachable.
 */
class DbUserMfaRepositoryTotpStepIntegrationTest extends TestCase
{
    private const SECRET = 'JBSWY3DPEHPK3PXP';

    #[DataProvider('engines')]
    public function testClaimWinsOnceAndTheOldExpectedValueLoses(string $engine): void
    {
        [$db, $repository, $id] = $this->enrol($engine);
        try {
            $this->assertTrue($repository->claimTotpStep($id, self::SECRET, null, '{"totp_step":5}'));
            $this->assertFalse($repository->claimTotpStep($id, self::SECRET, null, '{"totp_step":5}'));
            $this->assertTrue($repository->claimTotpStep($id, self::SECRET, '{"totp_step":5}', '{"totp_step":6}'));
            $this->assertFalse($repository->claimTotpStep($id, 'OTHERSECRET', '{"totp_step":6}', '{"totp_step":7}'));
            $this->assertSame(['totp_step' => 6], $repository->findById($id)->getVerificationDataAsArray());
        } finally {
            $db->rollBack();
        }
    }

    #[DataProvider('engines')]
    public function testStaleSaveKeepsTheClaimedStep(string $engine): void
    {
        [$db, $repository, $id] = $this->enrol($engine);
        try {
            $stale = $repository->findById($id);
            $this->assertTrue($repository->claimTotpStep($id, self::SECRET, null, '{"totp_step":5}'));

            $stale->updateLastUsed();
            $repository->save($stale);

            $this->assertSame(['totp_step' => 5], $repository->findById($id)->getVerificationDataAsArray());
        } finally {
            $db->rollBack();
        }
    }

    #[DataProvider('engines')]
    public function testSaveWithANewSecretResetsTheStep(string $engine): void
    {
        [$db, $repository, $id] = $this->enrol($engine);
        try {
            $this->assertTrue($repository->claimTotpStep($id, self::SECRET, null, '{"totp_step":5}'));

            $mfa = $repository->findById($id);
            $mfa->setSecret('KRSXG5CTMVRXEZLU');
            $repository->save($mfa);

            $this->assertNull($repository->findById($id)->getVerificationData());
        } finally {
            $db->rollBack();
        }
    }

    /** @return array<string, array{string}> */
    public static function engines(): array
    {
        return ['mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    /** @return array{PDO, DbUserMfaRepository, int} an enabled app enrolment inside an open transaction */
    private function enrol(string $engine): array
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        try {
            $db = $engine === 'mysql'
                ? new PDO('mysql:host=127.0.0.1;port=3306;dbname=poweradmin', 'pdns', 'poweradmin', $options)
                : new PDO('pgsql:host=127.0.0.1;port=5432;dbname=pdns', 'pdns', 'poweradmin', $options);
        } catch (PDOException $e) {
            $this->markTestSkipped("$engine is not reachable: " . $e->getMessage());
        }

        $db->beginTransaction();
        $db->exec("INSERT INTO users (username, password, fullname, email, description, perm_templ, active, use_ldap, auth_method) VALUES ('zz_totp_step', 'x', 'zz', '', '', 1, 1, 0, 'sql')");
        $userId = (int)$db->query("SELECT id FROM users WHERE username = 'zz_totp_step'")->fetchColumn();

        $repository = new DbUserMfaRepository($db, new FakeConfiguration(['database' => ['type' => $engine, 'pdns_db_name' => '']]));
        $mfa = $repository->save(UserMfa::create($userId, true, self::SECRET));

        return [$db, $repository, $mfa->getId()];
    }
}
