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

namespace Poweradmin\Infrastructure\Repository;

use DateTime;
use PDO;
use PDOException;
use Poweradmin\Domain\Model\UserMfa;
use Poweradmin\Domain\Repository\UserMfaRepositoryInterface;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Database\DbCompat;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * SQL persistence for per-user MFA settings in the user_mfa table.
 */
final class DbUserMfaRepository implements UserMfaRepositoryInterface
{
    private PDO $db;
    private ConfigurationInterface $config;
    private LoggerInterface $logger;

    public function __construct(PDO $db, ConfigurationInterface $config, ?LoggerInterface $logger = null)
    {
        $this->db = $db;
        $this->config = $config;
        $this->logger = $logger ?? new NullLogger();
    }

    public function findByUserId(int $userId): ?UserMfa
    {
        try {
            $stmt = $this->db->prepare("
                SELECT id, user_id, enabled, secret, recovery_codes, type, last_used_at, created_at, updated_at, verification_data
                FROM user_mfa
                WHERE user_id = :user_id
            ");

            $stmt->execute(['user_id' => $userId]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$result) {
                return null;
            }

            return $this->hydrateUserMfa($result);
        } catch (PDOException $e) {
            // Log the error and rethrow it to be handled by the calling code
            $this->logger->error('DbUserMfaRepository::findByUserId failed: {error}', ['error' => $e->getMessage()]);

            throw $e;
        }
    }

    public function findById(int $id): ?UserMfa
    {
        try {
            $stmt = $this->db->prepare("
                SELECT id, user_id, enabled, secret, recovery_codes, type, last_used_at, created_at, updated_at, verification_data
                FROM user_mfa
                WHERE id = :id
            ");

            $stmt->execute(['id' => $id]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$result) {
                return null;
            }

            return $this->hydrateUserMfa($result);
        } catch (PDOException $e) {
            // Log the error and rethrow it to be handled by the calling code
            $this->logger->error('DbUserMfaRepository::findById failed: {error}', ['error' => $e->getMessage()]);

            throw $e;
        }
    }

    public function save(UserMfa $userMfa): UserMfa
    {
        if ($userMfa->getId() !== 0) {
            return $this->update($userMfa);
        }

        try {
            return $this->insert($userMfa);
        } catch (PDOException $e) {
            $this->logger->error('DbUserMfaRepository::save insert failed: {error}', ['error' => $e->getMessage()]);

            // A concurrent insert may already have created this user's row (unique
            // user_id). Return it if so; otherwise this was a real failure - rethrow.
            $existingUserMfa = $this->findByUserId($userMfa->getUserId());
            if ($existingUserMfa) {
                return $existingUserMfa;
            }

            throw $e;
        }
    }

    public function delete(UserMfa $userMfa): bool
    {
        $stmt = $this->db->prepare("
            DELETE FROM user_mfa
            WHERE id = :id
        ");

        return $stmt->execute(['id' => $userMfa->getId()]);
    }

    public function claimTotpStep(int $id, #[\SensitiveParameter] ?string $secret, ?string $expectedData, string $newData): bool
    {
        if ($secret === null) {
            return false;
        }

        $dataCondition = $expectedData === null ? 'verification_data IS NULL' : 'verification_data = :expected';
        $stmt = $this->db->prepare("
            UPDATE user_mfa
            SET verification_data = :new_data, last_used_at = :now
            WHERE id = :id AND type = 'app' AND secret = :secret AND $dataCondition
        ");

        $stmt->bindValue('new_data', $newData);
        $stmt->bindValue('now', (new DateTime())->format('Y-m-d H:i:s'));
        $stmt->bindValue('id', $id, PDO::PARAM_INT);
        $stmt->bindValue('secret', $secret);
        if ($expectedData !== null) {
            $stmt->bindValue('expected', $expectedData);
        }
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    public function findAllEnabled(): array
    {
        $db_type = $this->config->get('database', 'type');
        $stmt = $this->db->prepare("
            SELECT id, user_id, enabled, secret, recovery_codes, type, last_used_at, created_at, updated_at
            FROM user_mfa
            WHERE enabled = " . DbCompat::boolTrue($db_type) . "
        ");

        $stmt->execute();
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $userMfas = [];
        foreach ($results as $result) {
            $userMfas[] = $this->hydrateUserMfa($result);
        }

        return $userMfas;
    }

    private function insert(UserMfa $userMfa): UserMfa
    {
        $stmt = $this->db->prepare("
            INSERT INTO user_mfa (
                user_id, enabled, secret, recovery_codes, type, last_used_at, created_at, updated_at, verification_data
            ) VALUES (
                :user_id, :enabled, :secret, :recovery_codes, :type, :last_used_at, :created_at, :updated_at, :verification_data
            )
        ");

        $params = [
            'user_id' => $userMfa->getUserId(),
            'enabled' => DbCompat::boolValue($userMfa->isEnabled()),
            'secret' => $userMfa->getSecret(),
            'recovery_codes' => $userMfa->getRecoveryCodes(),
            'type' => $userMfa->getType(),
            'last_used_at' => $userMfa->getLastUsedAt() ? $userMfa->getLastUsedAt()->format('Y-m-d H:i:s') : null,
            'created_at' => $userMfa->getCreatedAt()->format('Y-m-d H:i:s'),
            'updated_at' => $userMfa->getUpdatedAt() ? $userMfa->getUpdatedAt()->format('Y-m-d H:i:s') : null,
            'verification_data' => $userMfa->getVerificationData(),
        ];

        $stmt->execute($params);
        $id = (int) $this->db->lastInsertId('user_mfa_id_seq');

        return $this->findById($id);
    }

    private function update(UserMfa $userMfa): UserMfa
    {
        // For an app row with an unchanged secret the stored TOTP step is kept, so a
        // stale in-memory model cannot roll it back and re-open a spent code.
        // MySQL assigns SET left to right: keep verification_data first so the CASE sees the stored type and secret
        $stmt = $this->db->prepare("
            UPDATE user_mfa
            SET 
                verification_data = CASE
                    WHEN type = 'app' AND type = :new_type AND secret = :current_secret THEN verification_data
                    ELSE :verification_data
                END,
                enabled = :enabled,
                secret = :secret,
                recovery_codes = :recovery_codes,
                type = :type,
                last_used_at = :last_used_at,
                created_at = :created_at,
                updated_at = :updated_at
            WHERE id = :id
        ");

        $params = [
            'id' => $userMfa->getId(),
            'enabled' => DbCompat::boolValue($userMfa->isEnabled()),
            'secret' => $userMfa->getSecret(),
            'recovery_codes' => $userMfa->getRecoveryCodes(),
            'type' => $userMfa->getType(),
            'last_used_at' => $userMfa->getLastUsedAt() ? $userMfa->getLastUsedAt()->format('Y-m-d H:i:s') : null,
            'created_at' => $userMfa->getCreatedAt()->format('Y-m-d H:i:s'),
            'updated_at' => $userMfa->getUpdatedAt() ? $userMfa->getUpdatedAt()->format('Y-m-d H:i:s') : null,
            'verification_data' => $userMfa->getVerificationData(),
            'new_type' => $userMfa->getType(),
            'current_secret' => $userMfa->getSecret(),
        ];

        $stmt->execute($params);

        return $userMfa;
    }

    private function hydrateUserMfa(array $data): UserMfa
    {
        return new UserMfa(
            (int) $data['id'],
            (int) $data['user_id'],
            (bool) $data['enabled'],
            $data['secret'],
            $data['recovery_codes'],
            $data['type'],
            $data['last_used_at'] ? new DateTime($data['last_used_at']) : null,
            new DateTime($data['created_at']),
            $data['updated_at'] ? new DateTime($data['updated_at']) : null,
            $data['verification_data'] ?? null
        );
    }
}
