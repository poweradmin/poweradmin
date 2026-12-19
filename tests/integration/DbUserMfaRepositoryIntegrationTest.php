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

use DateTime;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\UserMfa;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Repository\DbUserMfaRepository;

/**
 * TOTP step claim and stale-save protection on real engines. Runs in a rolled-back
 * transaction against the devcontainer; skipped when it is unreachable.
 */
class DbUserMfaRepositoryIntegrationTest extends TestCase
{
    private const SECRET = 'JBSWY3DPEHPK3PXP';

    private PDO $db;
    private DbUserMfaRepository $repository;
    private int $mfaId;
    private int $userId;

    private function connect(string $engine): void
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        try {
            $this->db = $engine === 'mysql'
                ? new PDO('mysql:host=127.0.0.1;port=3306;dbname=poweradmin', 'pdns', 'poweradmin', $options)
                : new PDO('pgsql:host=127.0.0.1;port=5432;dbname=pdns', 'pdns', 'poweradmin', $options);
        } catch (PDOException $e) {
            $this->markTestSkipped("$engine is not reachable: " . $e->getMessage());
        }

        $this->db->beginTransaction();
        $this->db->exec("INSERT INTO users (username, password, fullname, email, description, perm_templ, active, use_ldap, auth_method) VALUES ('zz_mfa_claim', 'x', 'zz', '', '', 1, 1, 0, 'sql')");
        $this->userId = (int)$this->db->query("SELECT id FROM users WHERE username = 'zz_mfa_claim'")->fetchColumn();

        $this->repository = new DbUserMfaRepository($this->db, $this->createMock(ConfigurationManager::class));
        $saved = $this->repository->save(UserMfa::create($this->userId, true, self::SECRET));
        $this->mfaId = $saved->getId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    private function storedData(): ?string
    {
        $value = $this->db->query("SELECT verification_data FROM user_mfa WHERE id = {$this->mfaId}")->fetchColumn();
        return $value === false ? null : $value;
    }

    #[DataProvider('engines')]
    public function testStaleAppRowSaveKeepsTheClaimedStep(string $engine): void
    {
        $this->connect($engine);
        $stale = $this->repository->findById($this->mfaId);
        $this->assertTrue($this->repository->claimVerificationData($this->mfaId, null, '{"totp_step":10}'));

        $stale->setRecoveryCodes(['a', 'b']);
        $this->repository->save($stale);

        $this->assertSame('{"totp_step":10}', $this->storedData());
        $this->assertNotNull($this->repository->findById($this->mfaId)->getRecoveryCodes());
    }

    #[DataProvider('engines')]
    public function testSaveWithNewSecretResetsTheStep(string $engine): void
    {
        $this->connect($engine);
        $this->repository->claimVerificationData($this->mfaId, null, '{"totp_step":10}');

        $fresh = new UserMfa($this->mfaId, $this->userId, false, 'NEWSECRETNEWSECR', null, UserMfa::TYPE_APP, null, new DateTime(), null, '[]');
        $this->repository->save($fresh);

        $this->assertSame('[]', $this->storedData());
    }

    #[DataProvider('engines')]
    public function testClaimWinsOnceAndSecondClaimWithOldValueLoses(string $engine): void
    {
        $this->connect($engine);

        $this->assertTrue($this->repository->claimVerificationData($this->mfaId, null, '{"totp_step":10}'));
        $this->assertFalse($this->repository->claimVerificationData($this->mfaId, null, '{"totp_step":10}'));
        $this->assertTrue($this->repository->claimVerificationData($this->mfaId, '{"totp_step":10}', '{"totp_step":11}'));
        $this->assertFalse($this->repository->claimVerificationData($this->mfaId, '{"totp_step":10}', '{"totp_step":12}'));
        $this->assertSame('{"totp_step":11}', $this->storedData());
    }

    /** @return array<string, array{string}> */
    public static function engines(): array
    {
        return ['mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }
}
