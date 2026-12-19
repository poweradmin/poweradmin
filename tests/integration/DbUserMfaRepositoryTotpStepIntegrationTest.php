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
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Repository\DbUserMfaRepository;

/**
 * The stored TOTP step must survive stale whole-row saves on every engine. MySQL and
 * PostgreSQL run in a rolled-back transaction against the devcontainer and skip when unreachable.
 */
class DbUserMfaRepositoryTotpStepIntegrationTest extends TestCase
{
    private PDO $db;
    private DbUserMfaRepository $repository;
    private int $userId;

    /** @return array<string, array{string}> */
    public static function engines(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    private function open(string $engine): void
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        try {
            $this->db = match ($engine) {
                'mysql' => new PDO('mysql:host=127.0.0.1;port=3306;dbname=poweradmin', 'pdns', 'poweradmin', $options),
                'pgsql' => new PDO('pgsql:host=127.0.0.1;port=5432;dbname=pdns', 'pdns', 'poweradmin', $options),
                default => new PDO('sqlite::memory:', null, null, $options),
            };
        } catch (PDOException $e) {
            $this->markTestSkipped("$engine is not reachable: " . $e->getMessage());
        }

        $this->db->beginTransaction();

        if ($engine === 'sqlite') {
            $this->db->exec(
                'CREATE TABLE user_mfa (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL UNIQUE, enabled INTEGER NOT NULL DEFAULT 0, '
                . 'secret TEXT NULL, recovery_codes TEXT NULL, type TEXT NOT NULL DEFAULT \'app\', last_used_at TEXT NULL, '
                . 'created_at TEXT NOT NULL, updated_at TEXT NULL, verification_data TEXT NULL)'
            );
            $this->userId = 5;
        } else {
            $this->db->exec("INSERT INTO users (username, password, fullname, email, description, perm_templ, active, use_ldap, auth_method) VALUES ('zz_totp_step', 'x', 'zz', '', '', 1, 1, 0, 'sql')");
            $this->userId = (int)$this->db->query("SELECT id FROM users WHERE username = 'zz_totp_step'")->fetchColumn();
        }

        $insert = $this->db->prepare("INSERT INTO user_mfa (user_id, enabled, secret, type, created_at, verification_data) VALUES (:user_id, :enabled, 'SECRETONE', 'app', '2026-01-01 00:00:00', :data)");
        $insert->bindValue('user_id', $this->userId, PDO::PARAM_INT);
        $insert->bindValue('enabled', true, PDO::PARAM_BOOL);
        $insert->bindValue('data', '{"totp_step":4,"failed_attempts":2}');
        $insert->execute();

        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturn($engine);
        $this->repository = new DbUserMfaRepository($this->db, $config);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    #[DataProvider('engines')]
    public function testStaleAppRowSaveAfterAClaimKeepsTheStep(string $engine): void
    {
        $this->open($engine);
        $stale = $this->repository->findByUserId($this->userId);
        $this->assertTrue($this->repository->claimAppVerificationData($stale->getId(), $stale->getVerificationData(), '{"totp_step":6}'));

        $stale->updateLastUsed();
        $this->repository->save($stale);

        $this->assertSame(6, $this->repository->findByUserId($this->userId)->getVerificationDataAsArray()['totp_step']);
    }

    #[DataProvider('engines')]
    public function testSaveWithANewSecretResetsTheStep(string $engine): void
    {
        $this->open($engine);
        $userMfa = $this->repository->findByUserId($this->userId);

        $userMfa->setSecret('SECRETTWO');
        $this->repository->save($userMfa);

        $this->assertSame(['failed_attempts' => 2], $this->repository->findByUserId($this->userId)->getVerificationDataAsArray());
    }

    #[DataProvider('engines')]
    public function testClaimWinsOnceAndAStaleExpectedLoses(string $engine): void
    {
        $this->open($engine);
        $userMfa = $this->repository->findByUserId($this->userId);
        $expected = $userMfa->getVerificationData();

        $this->assertTrue($this->repository->claimAppVerificationData($userMfa->getId(), $expected, '{"totp_step":7}'));
        $this->assertFalse($this->repository->claimAppVerificationData($userMfa->getId(), $expected, '{"totp_step":7}'));
        $this->assertSame(7, $this->repository->findByUserId($this->userId)->getVerificationDataAsArray()['totp_step']);
    }

    #[DataProvider('engines')]
    public function testClearingFailuresKeepsTheStep(string $engine): void
    {
        $this->open($engine);

        $this->repository->clearVerificationFailures($this->userId);

        $this->assertSame(['totp_step' => 4], $this->repository->findByUserId($this->userId)->getVerificationDataAsArray());
    }
}
