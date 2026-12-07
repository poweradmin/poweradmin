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

use PHPUnit\Framework\Attributes\DataProvider;
use Poweradmin\Domain\Service\Zone\ZoneOverlapService;
use Poweradmin\Infrastructure\Repository\SqlDomainRepository;
use TestHelpers\SqliteIntegrationTestCase;

/**
 * ZoneOverlapService with the real ownership lookup (zones.owner, zones_groups and
 * user_group_members) over in-memory SQLite. The MariaDB test covers the SQL dialect.
 */
class ZoneOverlapServiceOwnershipTest extends SqliteIntegrationTestCase
{
    private const DIRECT_OWNER_ID = 10;
    private const GROUP_MEMBER_ID = 11;
    private const OTHER_GROUP_MEMBER_ID = 12;
    private const STRANGER_ID = 13;
    private const FOREIGN_OWNER_ID = 14;

    private const OWNING_GROUP_ID = 7;
    private const OTHER_GROUP_ID = 8;

    private const PARENT_ZONE_ID = 500;
    private const CHILD_ZONE_ID = 501;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createZoneTables();
        $this->createDomainsTable();

        $this->db->exec("INSERT INTO perm_templ (id, name) VALUES (20, 'Basic')");
        foreach ([self::DIRECT_OWNER_ID, self::GROUP_MEMBER_ID, self::OTHER_GROUP_MEMBER_ID, self::STRANGER_ID, self::FOREIGN_OWNER_ID] as $id) {
            $this->db->exec("INSERT INTO users (id, username, perm_templ) VALUES ($id, 'user$id', 20)");
        }
        $this->db->exec("INSERT INTO user_groups (id, name) VALUES (" . self::OWNING_GROUP_ID . ", 'owners'), (" . self::OTHER_GROUP_ID . ", 'others')");
        $this->db->exec("INSERT INTO user_group_members (user_id, group_id) VALUES
            (" . self::GROUP_MEMBER_ID . ", " . self::OWNING_GROUP_ID . "),
            (" . self::OTHER_GROUP_MEMBER_ID . ", " . self::OTHER_GROUP_ID . ")");
    }

    /**
     * @return array<string, array{int, ?string}>
     */
    public static function ancestorOwnershipProvider(): array
    {
        return [
            'direct owner may delegate below its zone' => [self::DIRECT_OWNER_ID, null],
            'member of the owning group may delegate' => [self::GROUP_MEMBER_ID, null],
            'user owning nothing is refused' => [self::STRANGER_ID, 'parent.example.test'],
            'member of a different group is refused' => [self::OTHER_GROUP_MEMBER_ID, 'parent.example.test'],
        ];
    }

    #[DataProvider('ancestorOwnershipProvider')]
    public function testAncestorZoneConflictFollowsDirectAndGroupOwnership(int $userId, ?string $expected): void
    {
        $this->seedZone(self::PARENT_ZONE_ID, 'parent.example.test', self::DIRECT_OWNER_ID);
        $this->db->exec("INSERT INTO zones_groups (domain_id, group_id) VALUES (" . self::PARENT_ZONE_ID . ", " . self::OWNING_GROUP_ID . ")");

        $this->assertSame($expected, $this->service()->findConflictingZone('child.parent.example.test', $userId));
    }

    /**
     * @return array<string, array{int, ?string}>
     */
    public static function descendantOwnershipProvider(): array
    {
        return [
            'direct owner of the child may create the parent' => [self::DIRECT_OWNER_ID, null],
            'member of the group owning the child may create the parent' => [self::GROUP_MEMBER_ID, null],
            'user owning nothing is refused' => [self::STRANGER_ID, 'leaf.umbrella.example.test'],
            'member of a different group is refused' => [self::OTHER_GROUP_MEMBER_ID, 'leaf.umbrella.example.test'],
        ];
    }

    #[DataProvider('descendantOwnershipProvider')]
    public function testDescendantZoneConflictFollowsDirectAndGroupOwnership(int $userId, ?string $expected): void
    {
        $this->seedZone(self::CHILD_ZONE_ID, 'leaf.umbrella.example.test', self::DIRECT_OWNER_ID);
        $this->db->exec("INSERT INTO zones_groups (domain_id, group_id) VALUES (" . self::CHILD_ZONE_ID . ", " . self::OWNING_GROUP_ID . ")");

        $this->assertSame($expected, $this->service()->findConflictingZone('umbrella.example.test', $userId));
    }

    public function testZoneOwnedByAnotherUserWithoutGroupIsAConflictForEveryoneElse(): void
    {
        $this->seedZone(self::PARENT_ZONE_ID, 'parent.example.test', self::FOREIGN_OWNER_ID);

        $this->assertSame('parent.example.test', $this->service()->findConflictingZone('child.parent.example.test', self::DIRECT_OWNER_ID));
        $this->assertNull($this->service()->findConflictingZone('child.parent.example.test', self::FOREIGN_OWNER_ID));
    }

    public function testAdministratorIsNeverRefused(): void
    {
        $this->seedZone(self::PARENT_ZONE_ID, 'parent.example.test', self::FOREIGN_OWNER_ID);

        $this->assertNull($this->service()->findConflictingZone('child.parent.example.test', self::ADMIN_USER_ID));
    }

    private function seedZone(int $domainId, string $name, int $ownerId): void
    {
        $this->db->exec("INSERT INTO domains (id, name, type) VALUES ($domainId, '$name', 'NATIVE')");
        $this->db->exec("INSERT INTO zones (domain_id, owner, zone_templ_id) VALUES ($domainId, $ownerId, 0)");
    }

    private function service(): ZoneOverlapService
    {
        $config = $this->sqliteConfiguration(['dns' => ['parent_zone_ownership_check' => true]]);

        return new ZoneOverlapService(
            new SqlDomainRepository($this->db, $config),
            $config,
            $this->permissionService($config)
        );
    }
}
