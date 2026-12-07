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
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\UserMfa;
use Poweradmin\Infrastructure\Repository\DbUserMfaRepository;
use TestHelpers\FakeConfiguration;

/**
 * Runs the repository against the real SQLite schema from sql/.
 */
#[CoversClass(DbUserMfaRepository::class)]
class DbUserMfaRepositoryTest extends TestCase
{
    private DbUserMfaRepository $repository;
    private PDO $db;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec((string)file_get_contents(dirname(__DIR__, 4) . '/sql/poweradmin-sqlite-db-structure.sql'));
        foreach ([1, 2, 3, 10] as $id) {
            $this->db->exec("INSERT INTO users (id, username, password, fullname, email, description, perm_templ, active, use_ldap)
                VALUES ($id, 'user$id', '', '', '', '', 1, 1, 0)");
        }

        $this->repository = new DbUserMfaRepository($this->db, new FakeConfiguration(['database' => ['type' => 'sqlite']]));
    }

    private function newMfa(int $userId, bool $enabled = false, string $type = 'app', ?string $verificationData = null): UserMfa
    {
        return new UserMfa(
            0,
            $userId,
            $enabled,
            'SECRET' . $userId,
            json_encode(['RC1', 'RC2']),
            $type,
            null,
            new DateTime('2024-01-01 00:00:00'),
            null,
            $verificationData
        );
    }

    #[Test]
    public function testSaveInsertsARowThatFindByUserIdReturns(): void
    {
        $saved = $this->repository->save($this->newMfa(1));

        $this->assertGreaterThan(0, $saved->getId());
        $found = $this->repository->findByUserId(1);
        $this->assertInstanceOf(UserMfa::class, $found);
        $this->assertSame($saved->getId(), $found->getId());
        $this->assertSame(1, $found->getUserId());
        $this->assertSame('SECRET1', $found->getSecret());
        $this->assertSame('["RC1","RC2"]', $found->getRecoveryCodes());
        $this->assertSame('app', $found->getType());
        $this->assertSame('2024-01-01 00:00:00', $found->getCreatedAt()->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function testFindByUserIdReturnsNullWhenNotFound(): void
    {
        $this->repository->save($this->newMfa(1));

        $this->assertNull($this->repository->findByUserId(999));
    }

    #[Test]
    public function testFindByIdReturnsTheRowOfThatId(): void
    {
        $first = $this->repository->save($this->newMfa(1));
        $second = $this->repository->save($this->newMfa(2));

        $this->assertSame(2, $this->repository->findById($second->getId())->getUserId());
        $this->assertSame(1, $this->repository->findById($first->getId())->getUserId());
    }

    #[Test]
    public function testFindByIdReturnsNullWhenNotFound(): void
    {
        $this->assertNull($this->repository->findById(999));
    }

    #[Test]
    public function testSaveUpdatesAnExistingRowInPlace(): void
    {
        $saved = $this->repository->save($this->newMfa(1));

        $changed = new UserMfa(
            $saved->getId(),
            1,
            true,
            'UPDATEDSECRET',
            json_encode(['RC9']),
            'email',
            new DateTime('2024-06-15 10:30:00'),
            new DateTime('2024-01-01 00:00:00'),
            new DateTime('2024-06-01 12:00:00'),
            '{"code":"123456"}'
        );
        $result = $this->repository->save($changed);

        $this->assertSame($saved->getId(), $result->getId());
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM user_mfa')->fetchColumn());
        $found = $this->repository->findByUserId(1);
        $this->assertTrue($found->isEnabled());
        $this->assertSame('UPDATEDSECRET', $found->getSecret());
        $this->assertSame('["RC9"]', $found->getRecoveryCodes());
        $this->assertSame('email', $found->getType());
        $this->assertSame('2024-06-15 10:30:00', $found->getLastUsedAt()->format('Y-m-d H:i:s'));
        $this->assertSame('2024-06-01 12:00:00', $found->getUpdatedAt()->format('Y-m-d H:i:s'));
        $this->assertSame('{"code":"123456"}', $found->getVerificationData());
    }

    #[Test]
    public function testUpdateOnlyTouchesTheRowOfThatId(): void
    {
        $first = $this->repository->save($this->newMfa(1));
        $this->repository->save($this->newMfa(2));

        $this->repository->save(new UserMfa($first->getId(), 1, true, 'CHANGED', null, 'app', null, new DateTime('2024-01-01'), null));

        $other = $this->repository->findByUserId(2);
        $this->assertFalse($other->isEnabled());
        $this->assertSame('SECRET2', $other->getSecret());
    }

    #[Test]
    public function testSaveReturnsTheExistingRowWhenTheUserAlreadyHasOne(): void
    {
        $first = $this->repository->save($this->newMfa(1, false, 'app'));

        $second = $this->repository->save($this->newMfa(1, true, 'email'));

        $this->assertSame($first->getId(), $second->getId());
        $this->assertSame('app', $second->getType());
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM user_mfa')->fetchColumn());
    }

    #[Test]
    public function testSaveRethrowsAnInsertFailureThatLeavesNoRow(): void
    {
        // user 999 does not exist, so the foreign key refuses the insert
        $this->expectException(PDOException::class);

        $this->repository->save($this->newMfa(999));
    }

    #[Test]
    public function testDeleteRemovesOnlyThatRow(): void
    {
        $first = $this->repository->save($this->newMfa(1));
        $this->repository->save($this->newMfa(2));

        $this->assertTrue($this->repository->delete($first));

        $this->assertNull($this->repository->findByUserId(1));
        $this->assertNotNull($this->repository->findByUserId(2));
    }

    #[Test]
    public function testFindAllEnabledReturnsOnlyEnabledRecords(): void
    {
        $this->repository->save($this->newMfa(1, true));
        $this->repository->save($this->newMfa(2, false));
        $this->repository->save($this->newMfa(3, true));

        $result = $this->repository->findAllEnabled();

        // findAllEnabled has no ORDER BY, so compare sorted by user id
        usort($result, static fn(UserMfa $a, UserMfa $b): int => $a->getUserId() <=> $b->getUserId());
        $this->assertSame([1, 3], array_map(static fn(UserMfa $m): int => $m->getUserId(), $result));
        $this->assertTrue($result[0]->isEnabled());
        $this->assertTrue($result[1]->isEnabled());
    }

    #[Test]
    public function testFindAllEnabledReturnsEmptyArrayWhenNoneEnabled(): void
    {
        $this->repository->save($this->newMfa(1, false));

        $this->assertSame([], $this->repository->findAllEnabled());
    }

    #[Test]
    public function testRoundTripKeepsAllFieldsOfAFullRow(): void
    {
        $saved = $this->repository->save($this->newMfa(10, true, 'email', '{"code":"123456"}'));

        $found = $this->repository->findByUserId(10);

        $this->assertSame($saved->getId(), $found->getId());
        $this->assertSame(10, $found->getUserId());
        $this->assertTrue($found->isEnabled());
        $this->assertSame('SECRET10', $found->getSecret());
        $this->assertSame('["RC1","RC2"]', $found->getRecoveryCodes());
        $this->assertSame('email', $found->getType());
        $this->assertSame('{"code":"123456"}', $found->getVerificationData());
    }

    #[Test]
    public function testDisabledFlagRoundTripsAsFalse(): void
    {
        $this->repository->save($this->newMfa(1, false));

        $this->assertFalse($this->repository->findByUserId(1)->isEnabled());
    }

    #[Test]
    public function testOptionalFieldsRoundTripAsNull(): void
    {
        $this->repository->save($this->newMfa(1));

        $found = $this->repository->findByUserId(1);

        $this->assertNull($found->getLastUsedAt());
        $this->assertNull($found->getUpdatedAt());
        $this->assertNull($found->getVerificationData());
    }

    #[Test]
    public function testTypeRoundTripsForBothFactors(): void
    {
        $this->repository->save($this->newMfa(1, false, 'app'));
        $this->repository->save($this->newMfa(2, false, 'email'));

        $this->assertSame('app', $this->repository->findByUserId(1)->getType());
        $this->assertSame('email', $this->repository->findByUserId(2)->getType());
    }

    #[Test]
    public function testDeletingTheUserCascadesToTheMfaRow(): void
    {
        $this->repository->save($this->newMfa(1));

        $this->db->exec('DELETE FROM users WHERE id = 1');

        $this->assertNull($this->repository->findByUserId(1));
    }
}
