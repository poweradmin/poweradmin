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
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Database\DbCompat;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class DbUserMfaRepository implements UserMfaRepositoryInterface
{
    private PDO $db;
    private ConfigurationManager $config;
    private LoggerInterface $logger;

    public function __construct(PDO $db, ConfigurationManager $config, ?LoggerInterface $logger = null)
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

            // Only return null for "table not found" error, otherwise rethrow
            if (strpos($e->getMessage(), "Base table or view not found") !== false) {
                return null;
            }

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

            // Only return null for "table not found" error, otherwise rethrow
            if (strpos($e->getMessage(), "Base table or view not found") !== false) {
                return null;
            }

            throw $e;
        }
    }

    public function save(UserMfa $userMfa): UserMfa
    {
        try {
            if ($userMfa->getId() === 0) {
                return $this->insert($userMfa);
            }

            return $this->update($userMfa);
        } catch (PDOException $e) {
            // Log the error
            $this->logger->error('DbUserMfaRepository::save failed: {error}', ['error' => $e->getMessage()]);

            // If the table doesn't exist, we want to fail gracefully
            if (strpos($e->getMessage(), "Base table or view not found") !== false) {
                $this->logger->warning('MFA table not found, operations will be skipped');
                return $userMfa;
            }

            // Check for duplicate key error (integrity constraint violation)
            if (
                strpos($e->getMessage(), "Integrity constraint violation") !== false &&
                strpos($e->getMessage(), "idx_user_mfa_user_id") !== false
            ) {
                $this->logger->warning('Duplicate user_id in user_mfa table, retrieving existing record');

                // Try to get the existing record
                $existingUserMfa = $this->findByUserId($userMfa->getUserId());
                if ($existingUserMfa) {
                    return $existingUserMfa;
                }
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

    public function reserveVerificationAttempt(int $userId, int $maxAttempts, int $lockSeconds): bool
    {
        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }

        try {
            // A no-op UPDATE takes the row (SQLite: database) lock before the read on every engine.
            $lock = $this->db->prepare("UPDATE user_mfa SET user_id = user_id WHERE user_id = :user_id");
            $lock->execute(['user_id' => $userId]);

            $select = $this->db->prepare("SELECT verification_data FROM user_mfa WHERE user_id = :user_id");
            $select->execute(['user_id' => $userId]);
            $row = $select->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                $allowed = true;
            } else {
                $metadata = json_decode((string)($row['verification_data'] ?? ''), true);
                $metadata = is_array($metadata) ? $metadata : [];

                if ((int)($metadata['locked_until'] ?? 0) > time()) {
                    $allowed = false;
                } else {
                    $failed = (int)($metadata['failed_attempts'] ?? 0) + 1;
                    if ($failed >= $maxAttempts) {
                        $metadata['failed_attempts'] = 0;
                        $metadata['locked_until'] = time() + $lockSeconds;
                    } else {
                        $metadata['failed_attempts'] = $failed;
                    }

                    $update = $this->db->prepare("UPDATE user_mfa SET verification_data = :data WHERE user_id = :user_id");
                    $update->execute(['data' => json_encode($metadata), 'user_id' => $userId]);
                    $allowed = true;
                }
            }

            if ($ownsTransaction) {
                $this->db->commit();
            }

            return $allowed;
        } catch (PDOException $e) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->logger->error('DbUserMfaRepository::reserveVerificationAttempt failed: {error}', ['error' => $e->getMessage()]);
            throw $e;
        }
    }

    public function clearVerificationFailures(int $userId): void
    {
        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }

        try {
            $lock = $this->db->prepare("UPDATE user_mfa SET user_id = user_id WHERE user_id = :user_id");
            $lock->execute(['user_id' => $userId]);

            $select = $this->db->prepare("SELECT verification_data FROM user_mfa WHERE user_id = :user_id");
            $select->execute(['user_id' => $userId]);
            $row = $select->fetch(PDO::FETCH_ASSOC);

            if ($row) {
                $metadata = json_decode((string)($row['verification_data'] ?? ''), true);
                $metadata = is_array($metadata) ? $metadata : [];

                if (isset($metadata['failed_attempts']) || isset($metadata['locked_until'])) {
                    unset($metadata['failed_attempts'], $metadata['locked_until']);
                    $update = $this->db->prepare("UPDATE user_mfa SET verification_data = :data WHERE user_id = :user_id");
                    $update->execute(['data' => json_encode($metadata), 'user_id' => $userId]);
                }
            }

            if ($ownsTransaction) {
                $this->db->commit();
            }
        } catch (PDOException $e) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->logger->error('DbUserMfaRepository::clearVerificationFailures failed: {error}', ['error' => $e->getMessage()]);
            throw $e;
        }
    }

    public function claimAppVerificationData(int $id, ?string $expected, string $new): bool
    {
        $match = $expected === null ? 'verification_data IS NULL' : 'verification_data = :old';
        $stmt = $this->db->prepare("
            UPDATE user_mfa
            SET verification_data = :new, last_used_at = :now
            WHERE id = :id AND type = :type AND $match
        ");

        $stmt->bindValue(':new', $new);
        $stmt->bindValue(':now', date('Y-m-d H:i:s'));
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':type', UserMfa::TYPE_APP);
        if ($expected !== null) {
            $stmt->bindValue(':old', $expected);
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
        $id = (int) $this->db->lastInsertId();

        return $this->findById($id);
    }

    private function update(UserMfa $userMfa): UserMfa
    {
        // An app row keeps its stored verification_data (the last TOTP step) while its secret is
        // unchanged, so a stale whole-row save cannot roll the step back. It is listed first
        // because MySQL evaluates SET left to right and would otherwise see the new secret/type.
        $app = "'" . UserMfa::TYPE_APP . "'";
        $verificationData = $userMfa->getType() === UserMfa::TYPE_APP
            ? "CASE WHEN type = $app AND secret = :stored_secret THEN verification_data ELSE :verification_data END"
            : ':verification_data';

        $stmt = $this->db->prepare("
            UPDATE user_mfa
            SET
                verification_data = $verificationData,
                enabled = :enabled,
                secret = :secret,
                recovery_codes = :recovery_codes,
                type = :type,
                last_used_at = :last_used_at,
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
            'updated_at' => $userMfa->getUpdatedAt() ? $userMfa->getUpdatedAt()->format('Y-m-d H:i:s') : null,
            'verification_data' => $userMfa->getVerificationData(),
        ];
        if ($userMfa->getType() === UserMfa::TYPE_APP) {
            $params['stored_secret'] = $userMfa->getSecret();
        }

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
