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
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\ApiKey;
use Poweradmin\Infrastructure\Repository\DbApiKeyRepository;
use TestHelpers\FakeConfiguration;

#[CoversClass(DbApiKeyRepository::class)]
class DbApiKeyRepositoryTest extends TestCase
{
    private DbApiKeyRepository $repository;
    private PDO&MockObject $db;
    private FakeConfiguration $config;
    private string $originalErrorLog;

    protected function setUp(): void
    {
        parent::setUp();

        // Suppress error_log output during tests
        $this->originalErrorLog = ini_get('error_log') ?: '';
        ini_set('error_log', '/dev/null');

        $this->db = $this->createMock(PDO::class);
        $this->config = new FakeConfiguration();
        $this->repository = new DbApiKeyRepository($this->db, $this->config);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->originalErrorLog);
        parent::tearDown();
    }

    private function createApiKeyDbRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 1,
            'name' => 'Test API Key',
            'secret_key' => 'pwa_test_secret_key_123',
            'created_by' => 1,
            'created_at' => '2024-01-01 00:00:00',
            'last_used_at' => null,
            'disabled' => 0,
            'expires_at' => null
        ], $overrides);
    }

    // ========== findById tests ==========

    #[Test]
    public function testFindByIdReturnsApiKeyWhenFound(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn($this->createApiKeyDbRow());

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->findById(1);

        $this->assertInstanceOf(ApiKey::class, $result);
        $this->assertEquals(1, $result->getId());
        $this->assertEquals('Test API Key', $result->getName());
    }

    #[Test]
    public function testFindByIdTreatsAnUnparseableExpiryAsExpired(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn($this->createApiKeyDbRow(['expires_at' => 'not a date']));

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->findById(1);

        $this->assertInstanceOf(ApiKey::class, $result);
        $this->assertTrue($result->hasExpired());
        $this->assertFalse($result->isValid());
    }

    #[Test]
    public function testFindByIdReturnsNullWhenNotFound(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(false);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->findById(999);

        $this->assertNull($result);
    }

    // ========== getAll tests ==========

    #[Test]
    public function testGetAllReturnsAllApiKeys(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetchAll')->willReturn([
            $this->createApiKeyDbRow(['id' => 1, 'name' => 'Key 1']),
            $this->createApiKeyDbRow(['id' => 2, 'name' => 'Key 2'])
        ]);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->getAll();

        $this->assertCount(2, $result);
        $this->assertEquals('Key 1', $result[0]->getName());
        $this->assertEquals('Key 2', $result[1]->getName());
    }

    #[Test]
    public function testGetAllWithUserIdFiltersByUser(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetchAll')->willReturn([
            $this->createApiKeyDbRow(['id' => 1, 'created_by' => 5])
        ]);

        $this->db->method('prepare')
            ->with($this->stringContains('WHERE created_by = :userId'))
            ->willReturn($stmt);

        $result = $this->repository->getAll(5);

        $this->assertCount(1, $result);
        $this->assertEquals(5, $result[0]->getCreatedBy());
    }

    #[Test]
    public function testGetAllReturnsEmptyArrayWhenNoKeys(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetchAll')->willReturn([]);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->getAll();

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    // ========== save tests ==========

    #[Test]
    public function testSaveInsertsNewApiKey(): void
    {
        $apiKey = new ApiKey(
            'New API Key',
            'pwa_new_secret_key',
            1,
            new DateTime('2024-01-01'),
            null,
            false,
            null,
            null // No ID - new key
        );

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);

        $this->db->method('prepare')
            ->with($this->stringContains('INSERT INTO api_keys'))
            ->willReturn($stmt);

        $this->db->method('lastInsertId')->willReturn('42');

        $result = $this->repository->save($apiKey);

        $this->assertEquals(42, $result->getId());
    }

    #[Test]
    public function testSaveUpdatesExistingApiKey(): void
    {
        $apiKey = new ApiKey(
            'Updated API Key',
            'pwa_updated_secret_key',
            1,
            new DateTime('2024-01-01'),
            null,
            false,
            null,
            5 // Has ID - existing key
        );

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);

        $this->db->method('prepare')
            ->with($this->stringContains('UPDATE api_keys'))
            ->willReturn($stmt);

        $result = $this->repository->save($apiKey);

        $this->assertEquals(5, $result->getId());
        $this->assertEquals('Updated API Key', $result->getName());
    }

    // ========== delete tests ==========

    #[Test]
    public function testDeleteReturnsTrueOnSuccess(): void
    {
        // delete() prepares two statements: the api_key_zones child cleanup and
        // the api_keys row delete. Both share this mock.
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('rowCount')->willReturn(1);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->delete(1);

        $this->assertTrue($result);
    }

    #[Test]
    public function testDeleteReturnsFalseWhenNoRowsAffected(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('rowCount')->willReturn(0);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->delete(999);

        $this->assertFalse($result);
    }

    // ========== updateLastUsed tests ==========

    #[Test]
    public function testUpdateLastUsedReturnsTrueOnSuccess(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('rowCount')->willReturn(1);

        $this->repository = new DbApiKeyRepository($this->db, new FakeConfiguration(['database' => ['type' => 'mysql']]));

        $this->db->method('prepare')
            ->with($this->stringContains('UPDATE api_keys SET last_used_at'))
            ->willReturn($stmt);

        $result = $this->repository->updateLastUsed(1);

        $this->assertTrue($result);
    }

    // ========== disable/enable tests ==========

    #[Test]
    public function testDisableReturnsTrueOnSuccess(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('rowCount')->willReturn(1);

        $this->repository = new DbApiKeyRepository($this->db, new FakeConfiguration(['database' => ['type' => 'mysql']]));

        $this->db->method('prepare')
            ->with($this->stringContains('UPDATE api_keys SET disabled'))
            ->willReturn($stmt);

        $result = $this->repository->disable(1);

        $this->assertTrue($result);
    }

    #[Test]
    public function testEnableReturnsTrueOnSuccess(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('rowCount')->willReturn(1);

        $this->repository = new DbApiKeyRepository($this->db, new FakeConfiguration(['database' => ['type' => 'mysql']]));

        $this->db->method('prepare')
            ->with($this->stringContains('UPDATE api_keys SET disabled'))
            ->willReturn($stmt);

        $result = $this->repository->enable(1);

        $this->assertTrue($result);
    }

    // ========== countByUser tests ==========

    #[Test]
    public function testCountByUserReturnsCorrectCount(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetchColumn')->willReturn(5);

        $this->db->method('prepare')
            ->with($this->stringContains('SELECT COUNT(*)'))
            ->willReturn($stmt);

        $result = $this->repository->countByUser(1);

        $this->assertEquals(5, $result);
    }

    #[Test]
    public function testCountByUserReturnsZeroWhenNoKeys(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetchColumn')->willReturn(0);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->countByUser(999);

        $this->assertEquals(0, $result);
    }

    // ========== Data mapping tests ==========

    #[Test]
    public function testFindByIdMapsAllFieldsCorrectly(): void
    {
        $dbRow = [
            'id' => 42,
            'name' => 'Full Test Key',
            'secret_key' => 'pwa_full_secret',
            'created_by' => 10,
            'created_at' => '2024-06-15 10:30:00',
            'last_used_at' => '2024-06-20 14:45:00',
            'disabled' => 1,
            'expires_at' => '2025-06-15 00:00:00'
        ];

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn($dbRow);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->findById(42);

        $this->assertEquals(42, $result->getId());
        $this->assertEquals('Full Test Key', $result->getName());
        // Hashed secret_key is intentionally not exposed on the in-memory model;
        // raw key is only available at create/regenerate time.
        $this->assertSame('', $result->getSecretKey());
        $this->assertEquals(10, $result->getCreatedBy());
        $this->assertTrue($result->isDisabled());
        $this->assertNotNull($result->getLastUsedAt());
        $this->assertNotNull($result->getExpiresAt());
    }

    // ========== findBySecretKey on a real SQLite database (schema from sql/) ==========

    private function sqliteKeys(): array
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec((string)file_get_contents(dirname(__DIR__, 4) . '/sql/poweradmin-sqlite-db-structure.sql'));
        $config = new FakeConfiguration(['database' => ['type' => 'sqlite']]);

        return [$pdo, new DbApiKeyRepository($pdo, $config)];
    }

    private function insertKey(PDO $pdo, int $id, string $name, string $storedSecret): void
    {
        $pdo->prepare('INSERT INTO api_keys (id, name, secret_key) VALUES (?, ?, ?)')->execute([$id, $name, $storedSecret]);
    }

    private function storedSecret(PDO $pdo, int $id): string
    {
        return (string)$pdo->query("SELECT secret_key FROM api_keys WHERE id = $id")->fetchColumn();
    }

    #[Test]
    public function testFindBySecretKeyReturnsTheHashedKeyAndLeavesItStored(): void
    {
        [$pdo, $repository] = $this->sqliteKeys();
        $secret = 'pwa_match_secret_key_abcdef';
        $this->insertKey($pdo, 7, 'Match', DbApiKeyRepository::hashSecretKey($secret));
        $this->insertKey($pdo, 8, 'Other', DbApiKeyRepository::hashSecretKey('pwa_other'));

        $result = $repository->findBySecretKey($secret);

        $this->assertInstanceOf(ApiKey::class, $result);
        $this->assertSame(7, $result->getId());
        $this->assertSame('Match', $result->getName());
        $this->assertSame(DbApiKeyRepository::hashSecretKey($secret), $this->storedSecret($pdo, 7));
    }

    #[Test]
    public function testFindBySecretKeyRejectsSameLengthWrongSecret(): void
    {
        [$pdo, $repository] = $this->sqliteKeys();
        $this->insertKey($pdo, 7, 'Match', DbApiKeyRepository::hashSecretKey('pwa_match_secret_key_abcdef'));
        $this->insertKey($pdo, 8, 'Legacy', 'pwa_legacy_plaintext_key');

        $this->assertNull($repository->findBySecretKey('pwa_match_secret_key_abcdeg'));
        $this->assertSame('pwa_legacy_plaintext_key', $this->storedSecret($pdo, 8));
    }

    /** Legacy plaintext shapes: generator format, exactly 64 lowercase hex, and a custom format. */
    public static function legacyPlaintextKeys(): array
    {
        return [
            'generator format' => ['pwa_legacy_plaintext_key'],
            '64 hex characters' => [str_repeat('a', 64)],
            'custom format' => ['legacy_custom_api_key_format'],
        ];
    }

    #[DataProvider('legacyPlaintextKeys')]
    #[Test]
    public function testFindBySecretKeyMigratesALegacyPlaintextRowToAHash(string $plaintext): void
    {
        [$pdo, $repository] = $this->sqliteKeys();
        $this->insertKey($pdo, 11, 'Legacy', $plaintext);
        $this->insertKey($pdo, 12, 'Unused legacy', 'pwa_never_used_legacy');

        $result = $repository->findBySecretKey($plaintext);

        $this->assertInstanceOf(ApiKey::class, $result);
        $this->assertSame(11, $result->getId());
        $this->assertSame(DbApiKeyRepository::hashSecretKey($plaintext), $this->storedSecret($pdo, 11));
        // Rows nobody presented stay plaintext until used
        $this->assertSame('pwa_never_used_legacy', $this->storedSecret($pdo, 12));
        // The migrated key keeps authenticating through the hashed lookup
        $this->assertSame(11, $repository->findBySecretKey($plaintext)?->getId());
    }

    #[Test]
    public function testFindBySecretKeyDoesNotMatchALegacyKeyWithAShiftedCase(): void
    {
        [$pdo, $repository] = $this->sqliteKeys();
        $this->insertKey($pdo, 11, 'Legacy', 'pwa_Legacy_Key');

        // A hit would migrate the row to the wrong-cased hash and lock the owner out
        $this->assertNull($repository->findBySecretKey('pwa_legacy_key'));
        $this->assertSame('pwa_Legacy_Key', $this->storedSecret($pdo, 11));
        $this->assertSame(11, $repository->findBySecretKey('pwa_Legacy_Key')?->getId());
    }

    #[Test]
    public function testFindBySecretKeyRejectsSubmittedHashAsCandidate(): void
    {
        // Someone who read the secret_key column (backup, read-only SQL injection) must not be
        // able to submit the stored hash as an API key; the sha256$ prefix gates the plaintext fallback.
        [$pdo, $repository] = $this->sqliteKeys();
        $storedHash = DbApiKeyRepository::hashSecretKey('pwa_real_key_value');
        $this->insertKey($pdo, 5, 'Hashed', $storedHash);

        $this->assertNull($repository->findBySecretKey($storedHash));
        $this->assertSame($storedHash, $this->storedSecret($pdo, 5));
        $this->assertSame(5, $repository->findBySecretKey('pwa_real_key_value')?->getId());
    }

    /**
     * Driver-specific SQL text: the MySQL byte compare cannot run on SQLite, so only its text is checked.
     */
    #[DataProvider('legacyLookupCompares')]
    #[Test]
    public function testLegacyPlaintextLookupComparesBytesOnMysqlOnly(string $dbType, string $expected): void
    {
        $db = $this->createMock(PDO::class);
        $miss = $this->createMock(PDOStatement::class);
        $miss->method('execute')->willReturn(true);
        $miss->method('fetch')->willReturn(false);
        $captured = [];
        $db->method('prepare')->willReturnCallback(function (string $sql) use ($miss, &$captured) {
            $captured[] = $sql;
            return $miss;
        });

        (new DbApiKeyRepository($db, new FakeConfiguration(['database' => ['type' => $dbType]])))->findBySecretKey('pwa_legacy_plaintext_key');

        $this->assertCount(2, $captured, $dbType);
        $this->assertStringContainsString($expected, $captured[1], $dbType);
    }

    public static function legacyLookupCompares(): array
    {
        return [
            'mysql' => ['mysql', 'BINARY secret_key = :secretKey'],
            'pgsql' => ['pgsql', 'WHERE secret_key = :secretKey'],
            'sqlite' => ['sqlite', 'WHERE secret_key = :secretKey'],
        ];
    }

    #[Test]
    public function testHashSecretKeyProducesPrefixedFormat(): void
    {
        $hash = DbApiKeyRepository::hashSecretKey('pwa_example');
        $this->assertStringStartsWith('sha256$', $hash);
        $this->assertSame(7 + 64, strlen($hash));
    }

    #[Test]
    public function testFindByIdHandlesNullCreatedBy(): void
    {
        $dbRow = $this->createApiKeyDbRow(['created_by' => null]);

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn($dbRow);

        $this->db->method('prepare')->willReturn($stmt);

        $result = $this->repository->findById(1);

        $this->assertNull($result->getCreatedBy());
    }

    #[Test]
    public function testSaveZoneIdsJoinsAnOpenTransactionAndLeavesTheCommitToIt(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE api_key_zones (api_key_id INTEGER, zone_id INTEGER)');
        $repository = new DbApiKeyRepository($pdo, $this->config, null, true, true);

        $pdo->beginTransaction();
        $repository->saveZoneIds(1, [4, 5]);
        $this->assertTrue($pdo->inTransaction());
        $pdo->rollBack();

        $this->assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM api_key_zones')->fetchColumn());
    }

    #[Test]
    public function testRecordTypeScopeRoundTripsWithoutChangingTheStoredSecret(): void
    {
        [$pdo, $repository] = $this->sqliteKeys();
        $secret = DbApiKeyRepository::hashSecretKey('pwa_record_scope');
        $this->insertKey($pdo, 7, 'Scoped', $secret);
        $key = $repository->findById(7);
        $this->assertNull($key->getRecordTypes());

        $key->setRecordScope(['www.example.org'], false, ['A', 'AAAA']);
        $repository->save($key);
        $reloaded = $repository->findById(7);
        $this->assertSame(['A', 'AAAA'], $reloaded->getRecordTypes());
        $this->assertSame(['www.example.org'], $reloaded->getRecordNames());
        $this->assertSame($secret, $this->storedSecret($pdo, 7));

        $reloaded->setRecordScope(null, false);
        $repository->save($reloaded);
        $this->assertNull($repository->findById(7)->getRecordTypes());
    }
}
