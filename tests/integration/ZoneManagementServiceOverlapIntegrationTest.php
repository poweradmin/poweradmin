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
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\Backend\DnsBackendProviderFactory;
use Poweradmin\Application\Service\Backend\RepositoryFactory;
use Poweradmin\Domain\Repository\ZoneRepositoryInterface;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\Zone\ZoneManagementService;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use Poweradmin\Infrastructure\Repository\DbZoneTemplateRepository;
use Poweradmin\Infrastructure\Session\SessionActor;
use Poweradmin\Application\Service\ControllerServiceFactory;
use Psr\Log\NullLogger;
use TestHelpers\ZoneTemplateServiceBuilder;
use Poweradmin\Domain\Service\Validation\Refusal;
use Poweradmin\Infrastructure\Session\ArraySession;
use Poweradmin\Domain\Service\Dns\DomainManagerInterface;

/**
 * Integration test for the API zone-creation path. Confirms that the
 * acting-user argument threaded from the V1/V2 controllers into
 * ZoneManagementService::createZone() triggers the overlap guard and returns a
 * 409, against a real database with real ownership.
 *
 * Requires a running devcontainer. Skipped automatically if unavailable.
 * Run with: composer tests:integration
 */
class ZoneManagementServiceOverlapIntegrationTest extends TestCase
{
    private const DB_DSN = 'mysql:host=127.0.0.1;port=3306;dbname=poweradmin';
    private const DB_USER = 'pdns';
    private const DB_PASS = 'poweradmin';
    private const PREFIX = 'zms-it-';

    // Seeded by import-test-data.sh: group 2 contains manager (user 2) only.
    private const MANAGER_ONLY_GROUP = 2;
    private const MANAGER = 2;
    private const CLIENT = 3;

    private ?PDO $db = null;
    private array $seeded = [];

    protected function setUp(): void
    {
        try {
            $this->db = new PDO(self::DB_DSN, self::DB_USER, self::DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (PDOException) {
            $this->markTestSkipped('Devcontainer MariaDB not available.');
        }

        // The overlap guard needs group 2 to exist with manager in it and client outside it.
        $count = fn(string $sql): int => (int)$this->db->query($sql)->fetchColumn();
        $group = self::MANAGER_ONLY_GROUP;
        if ($count("SELECT COUNT(*) FROM user_groups WHERE id = $group") === 0) {
            $this->markTestSkipped("Test data has no user group $group.");
        }
        if ($count("SELECT COUNT(*) FROM user_group_members WHERE group_id = $group AND user_id = " . self::MANAGER) === 0) {
            $this->markTestSkipped("Test data group $group does not contain the manager user.");
        }
        if ($count('SELECT COUNT(*) FROM users WHERE id = ' . self::CLIENT) === 0) {
            $this->markTestSkipped('Test data has no client user ' . self::CLIENT . '.');
        }
        if ($count("SELECT COUNT(*) FROM user_group_members WHERE group_id = $group AND user_id = " . self::CLIENT) !== 0) {
            $this->markTestSkipped("Test data group $group already contains the client user, so nothing overlaps.");
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->seeded as $id) {
            $this->db->prepare('DELETE FROM zones_groups WHERE domain_id = ?')->execute([$id]);
            $this->db->prepare('DELETE FROM pdns.records WHERE domain_id = ?')->execute([$id]);
            $this->db->prepare('DELETE FROM pdns.domains WHERE id = ?')->execute([$id]);
        }
    }

    private function seedGroupOwnedZone(string $name): void
    {
        $this->db->prepare("INSERT INTO pdns.domains (name, type) VALUES (?, 'NATIVE')")->execute([$name]);
        $id = (int)$this->db->lastInsertId();
        $this->db->prepare('INSERT INTO zones_groups (domain_id, group_id, created_at) VALUES (?, ?, CURRENT_TIMESTAMP)')
            ->execute([$id, self::MANAGER_ONLY_GROUP]);
        $this->seeded[] = $id;
    }

    private function makeService(): ZoneManagementService
    {
        $config = $this->createMock(ConfigurationInterface::class);
        $config->method('get')->willReturnCallback(
            function (string $group, string $key, $default = null) {
                if ($group === 'dns' && $key === 'parent_zone_ownership_check') {
                    return true;
                }
                if ($group === 'database' && $key === 'pdns_db_name') {
                    return 'pdns';
                }
                if ($group === 'database' && $key === 'type') {
                    return 'mysql';
                }
                return $default;
            }
        );

        $backend = DnsBackendProviderFactory::create($this->db, $config, new ArraySession());

        return new ZoneManagementService(
            $this->createMock(ZoneRepositoryInterface::class),
            $config,
            new RepositoryFactory($this->db, $config, $backend, new ArraySession()),
            new PermissionService(new DbUserRepository($this->db, $config, $backend->allocatesZoneIdsLocally())),
            new RecordChangeLogger($this->db, $config, new SessionActor(new ArraySession())),
            fn(): DomainManagerInterface => (new ControllerServiceFactory($this->db, $config, new NullLogger(), new SessionActor(new ArraySession()), new ArraySession()))->domainManager(),
            ZoneTemplateServiceBuilder::build(
                new DbZoneTemplateRepository($this->db, $config, $backend),
                $config,
                $backend,
                new PermissionService(new DbUserRepository($this->db, $config, $backend->allocatesZoneIdsLocally())),
                new SessionActor(new ArraySession()),
                new NullLogger()
            )
        );
    }

    public function testApiCreateRejectsOverlapForNonOwnerWith409(): void
    {
        $parent = self::PREFIX . 'parent.example.test';
        $this->seedGroupOwnedZone($parent);

        // client is not in the owning group, so the child overlaps another owner's zone.
        $result = $this->makeService()->createZone(
            'child.' . $parent,
            'MASTER',
            self::CLIENT,
            '',
            'none',
            false,
            [],
            self::CLIENT
        );

        $this->assertFalse($result['success']);
        $this->assertSame(Refusal::CONFLICT, $result['refusal']);
        $this->assertStringContainsString('overlaps', $result['message']);
    }

    public function testOverlapRefusalComesBeforeTheExistingRecordsRefusal(): void
    {
        $parent = self::PREFIX . 'order.example.test';
        $this->seedGroupOwnedZone($parent);
        $parentId = end($this->seeded);
        $child = 'child.' . $parent;
        $this->db->prepare("INSERT INTO pdns.records (domain_id, name, type, content, ttl, prio) VALUES (?, ?, 'A', '192.0.2.1', 3600, 0)")
            ->execute([$parentId, $child]);

        // The name already carries records in another owner's zone, yet the caller must only learn about the overlap.
        $result = $this->makeService()->createZone($child, 'MASTER', self::CLIENT, '', 'none', false, [], self::CLIENT);

        $this->assertFalse($result['success']);
        $this->assertSame(Refusal::CONFLICT, $result['refusal']);
        $this->assertStringContainsString('overlaps', $result['message']);
        $this->assertStringNotContainsString('already exists', $result['message']);
    }
}
