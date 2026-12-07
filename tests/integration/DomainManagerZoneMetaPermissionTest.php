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
 */

namespace Poweradmin\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Poweradmin\Application\Service\Backend\RepositoryFactory;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Repository\DomainRepositoryInterface;
use Poweradmin\Domain\Service\Dns\DomainManager;
use Poweradmin\Domain\Service\Dns\ZoneTemplateApplier;
use Poweradmin\Domain\Service\Dns\DomainParsingService;
use Poweradmin\Domain\Service\Template\ZoneTemplatePlaceholders;
use Poweradmin\Infrastructure\Network\PdpPublicSuffixList;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use Poweradmin\Infrastructure\Repository\DbZoneTemplateRepository;
use Poweradmin\Infrastructure\Repository\DbZoneTemplateSyncRepository;
use TestHelpers\SqliteIntegrationTestCase;
use Poweradmin\Infrastructure\Repository\DbTemplateRecordLinkRepository;
use Poweradmin\Infrastructure\Repository\DbZoneAccountOwnerRepository;
use Poweradmin\Infrastructure\Repository\DbZoneGroupRepository;
use Poweradmin\Infrastructure\Session\SessionActor;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use Poweradmin\Domain\Service\Zone\ZoneAccountSyncService;
use Poweradmin\Infrastructure\Session\ArraySession;

/**
 * Defense-in-depth coverage for DomainManager::changeZoneType() and
 * changeZoneSlaveMaster(). The EditController already gates these on
 * zone_meta_edit_own / zone_meta_edit_others, but the service layer must
 * not assume the caller checked: a future API or CLI caller that bypasses
 * the controller would silently rewrite zone metadata otherwise.
 *
 * Each test runs in a fresh process because Permission::$permissionService
 * memoizes the first PermissionService in a static and reuses it across calls.
 */
class DomainManagerZoneMetaPermissionTest extends SqliteIntegrationTestCase
{
    private const NON_PRIVILEGED_USER_ID = 100;
    private const NON_PRIVILEGED_PERM_TEMPL_ID = 100;

    private const META_EDIT_OWN_USER_ID = 101;
    private const META_EDIT_OWN_PERM_TEMPL_ID = 101;

    private const META_EDIT_OTHERS_USER_ID = 102;
    private const META_EDIT_OTHERS_PERM_TEMPL_ID = 102;

    private const GROUP_MEMBER_USER_ID = 104;
    private const OTHER_GROUP_MEMBER_USER_ID = 105;
    private const NO_GROUP_USER_ID = 106;
    private const OWNING_GROUP_ID = 7;
    private const OTHER_GROUP_ID = 8;

    private const ZONE_DOMAIN_ID = 555;
    private const ZONES_PRIMARY_ID = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createZoneTables();

        $this->seedZoneOwnedBy(self::META_EDIT_OWN_USER_ID);
        $this->seedAlternatePermSets();
        $this->seedGroupUsers();
    }

    #[RunInSeparateProcess]
    public function testChangeZoneTypeRefusedWithoutMetaEditPermissions(): void
    {
        $this->session->set('userid', self::NON_PRIVILEGED_USER_ID);

        $domainManager = $this->makeDomainManager();

        $this->assertFalse(
            $domainManager->changeZoneType('MASTER', self::ZONE_DOMAIN_ID)->success,
            'changeZoneType must reject callers lacking zone_meta_edit permissions even when the controller gate is bypassed.'
        );
    }

    #[RunInSeparateProcess]
    public function testChangeZoneTypeAllowedForOwnerWithMetaEditOwn(): void
    {
        $this->session->set('userid', self::META_EDIT_OWN_USER_ID);

        $backend = $this->dnsBackendStub(false);
        $backend->expects($this->once())
            ->method('updateZoneType')
            ->with(self::ZONE_DOMAIN_ID, 'MASTER')
            ->willReturn(true);

        $domainManager = $this->makeDomainManager($backend);

        $this->assertTrue(
            $domainManager->changeZoneType('MASTER', self::ZONE_DOMAIN_ID)->success
        );
    }

    #[RunInSeparateProcess]
    public function testChangeZoneTypeAllowedForNonOwnerWithMetaEditOthers(): void
    {
        $this->session->set('userid', self::META_EDIT_OTHERS_USER_ID);

        $backend = $this->dnsBackendStub(false);
        $backend->expects($this->once())
            ->method('updateZoneType')
            ->with(self::ZONE_DOMAIN_ID, 'MASTER')
            ->willReturn(true);

        $domainManager = $this->makeDomainManager($backend);

        $this->assertTrue(
            $domainManager->changeZoneType('MASTER', self::ZONE_DOMAIN_ID)->success
        );
    }

    #[RunInSeparateProcess]
    public function testChangeZoneSlaveMasterRefusedWithoutMetaEditPermissions(): void
    {
        $this->session->set('userid', self::NON_PRIVILEGED_USER_ID);

        $backend = $this->dnsBackendStub(false);
        $backend->expects($this->never())->method('updateZoneMaster');

        $domainManager = $this->makeDomainManager($backend);

        $this->assertFalse(
            $domainManager->changeZoneSlaveMaster(self::ZONE_DOMAIN_ID, '192.0.2.10')->success
        );
    }

    #[RunInSeparateProcess]
    public function testChangeZoneSlaveMasterAllowedForOwnerWithMetaEditOwn(): void
    {
        $this->session->set('userid', self::META_EDIT_OWN_USER_ID);

        $backend = $this->dnsBackendStub(false);
        $backend->expects($this->once())
            ->method('updateZoneMaster')
            ->with(self::ZONE_DOMAIN_ID, '192.0.2.10')
            ->willReturn(true);

        $domainManager = $this->makeDomainManager($backend);

        $this->assertTrue(
            $domainManager->changeZoneSlaveMaster(self::ZONE_DOMAIN_ID, '192.0.2.10')->success
        );
    }

    #[RunInSeparateProcess]
    public function testChangeZoneSlaveMasterNormalizesTheListBeforeStoringIt(): void
    {
        $this->session->set('userid', self::META_EDIT_OWN_USER_ID);

        $backend = $this->dnsBackendStub(false);
        $backend->expects($this->once())
            ->method('updateZoneMaster')
            ->with(self::ZONE_DOMAIN_ID, '192.0.2.10,2001:db8::1')
            ->willReturn(true);

        $domainManager = $this->makeDomainManager($backend);

        $this->assertTrue(
            $domainManager->changeZoneSlaveMaster(self::ZONE_DOMAIN_ID, ' 192.0.2.10 , 2001:db8::1 ')->success
        );
    }

    #[RunInSeparateProcess]
    public function testAddDomainKeepsAnEmptyMasterForNonSlaveZones(): void
    {
        // MASTER/NATIVE zones pass '' here. Normalizing that to null would hand null to
        // createZone(string $slaveMaster) and fatal on every non-slave zone creation.
        $this->db->exec("INSERT INTO perm_items (id, name) VALUES (203, '" . Permission::PERM_ZONE_MASTER_ADD . "')");
        $this->db->exec("INSERT INTO perm_templ (id, name) VALUES (103, 'ZoneAdder')");
        $this->db->exec("INSERT INTO perm_templ_items (templ_id, perm_id) VALUES (103, 203)");
        $this->db->exec("INSERT INTO users (id, username, perm_templ) VALUES (103, 'adder', 103)");
        $this->session->set('userid', 103);

        $backend = $this->dnsBackendStub(false);
        $backend->expects($this->once())
            ->method('createZone')
            ->with('new.example.com', 'MASTER', '')
            ->willReturn(false);

        $domainManager = $this->makeDomainManager($backend);

        $this->assertFalse(
            $domainManager->addDomain('new.example.com', null, 'MASTER', '', 'none')->success
        );
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function zoneOwnershipProvider(): array
    {
        return [
            'direct owner' => [self::META_EDIT_OWN_USER_ID, true],
            'member of the group that owns the zone' => [self::GROUP_MEMBER_USER_ID, true],
            'member of a group that does not own the zone' => [self::OTHER_GROUP_MEMBER_USER_ID, false],
            'not owner and in no group' => [self::NO_GROUP_USER_ID, false],
        ];
    }

    #[DataProvider('zoneOwnershipProvider')]
    #[RunInSeparateProcess]
    public function testChangeZoneTypeWithMetaEditOwnFollowsDirectAndGroupOwnership(int $userId, bool $expected): void
    {
        $this->session->set('userid', $userId);

        $backend = $this->dnsBackendStub(false);
        $backend->expects($expected ? $this->once() : $this->never())
            ->method('updateZoneType')
            ->willReturn(true);

        $domainManager = $this->makeDomainManager($backend);

        $this->assertSame(
            $expected,
            $domainManager->changeZoneType('MASTER', self::ZONE_DOMAIN_ID)->success
        );
    }

    private function seedZoneOwnedBy(int $userId): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO zones (id, domain_id, owner, zone_templ_id) VALUES (:id, :did, :owner, 0)"
        );
        $stmt->execute([
            ':id' => self::ZONES_PRIMARY_ID,
            ':did' => self::ZONE_DOMAIN_ID,
            ':owner' => $userId,
        ]);

        $this->db->exec("INSERT INTO user_groups (id, name) VALUES (" . self::OWNING_GROUP_ID . ", 'owners'), (" . self::OTHER_GROUP_ID . ", 'others')");
        $this->db->exec("INSERT INTO zones_groups (domain_id, group_id) VALUES (" . self::ZONE_DOMAIN_ID . ", " . self::OWNING_GROUP_ID . ")");
    }

    private function seedAlternatePermSets(): void
    {
        // Reserve perm_items ids that don't collide with the base class's
        // 47/53. Real prod ids differ; only the names matter to hasPermission.
        $this->db->exec("INSERT INTO perm_items (id, name) VALUES
            (200, '" . Permission::PERM_ZONE_META_EDIT_OWN . "'),
            (201, '" . Permission::PERM_ZONE_META_EDIT_OTHERS . "'),
            (202, '" . Permission::PERM_ZONE_CONTENT_VIEW_OWN . "')");

        // Empty permission template - 'search' / 'zone_content_view_own' style
        // perms a basic user has, none of which permit metadata edits.
        $this->db->exec("INSERT INTO perm_templ (id, name) VALUES (" . self::NON_PRIVILEGED_PERM_TEMPL_ID . ", 'Read-only')");
        $this->db->exec("INSERT INTO perm_templ_items (templ_id, perm_id) VALUES (" . self::NON_PRIVILEGED_PERM_TEMPL_ID . ", 202)");
        $this->db->exec("INSERT INTO users (id, username, perm_templ) VALUES (" . self::NON_PRIVILEGED_USER_ID . ", 'viewer', " . self::NON_PRIVILEGED_PERM_TEMPL_ID . ")");

        // Owner-only: zone_meta_edit_own.
        $this->db->exec("INSERT INTO perm_templ (id, name) VALUES (" . self::META_EDIT_OWN_PERM_TEMPL_ID . ", 'OwnerMetaEdit')");
        $this->db->exec("INSERT INTO perm_templ_items (templ_id, perm_id) VALUES (" . self::META_EDIT_OWN_PERM_TEMPL_ID . ", 200)");
        $this->db->exec("INSERT INTO users (id, username, perm_templ) VALUES (" . self::META_EDIT_OWN_USER_ID . ", 'owner', " . self::META_EDIT_OWN_PERM_TEMPL_ID . ")");

        // Global meta edit: zone_meta_edit_others (user does NOT own the zone).
        $this->db->exec("INSERT INTO perm_templ (id, name) VALUES (" . self::META_EDIT_OTHERS_PERM_TEMPL_ID . ", 'GlobalMetaEdit')");
        $this->db->exec("INSERT INTO perm_templ_items (templ_id, perm_id) VALUES (" . self::META_EDIT_OTHERS_PERM_TEMPL_ID . ", 201)");
        $this->db->exec("INSERT INTO users (id, username, perm_templ) VALUES (" . self::META_EDIT_OTHERS_USER_ID . ", 'manager', " . self::META_EDIT_OTHERS_PERM_TEMPL_ID . ")");
    }

    private function seedGroupUsers(): void
    {
        $perm = self::META_EDIT_OWN_PERM_TEMPL_ID;
        $this->db->exec("INSERT INTO users (id, username, perm_templ) VALUES
            (" . self::GROUP_MEMBER_USER_ID . ", 'member', $perm),
            (" . self::OTHER_GROUP_MEMBER_USER_ID . ", 'othermember', $perm),
            (" . self::NO_GROUP_USER_ID . ", 'nogroup', $perm)");
        $this->db->exec("INSERT INTO user_group_members (user_id, group_id) VALUES
            (" . self::GROUP_MEMBER_USER_ID . ", " . self::OWNING_GROUP_ID . "),
            (" . self::OTHER_GROUP_MEMBER_USER_ID . ", " . self::OTHER_GROUP_ID . ")");
    }

    private function makeDomainManager(?object $backend = null): DomainManager
    {
        $config = $this->sqliteConfiguration();
        $repo = $this->createMock(DomainRepositoryInterface::class);
        $changeLogger = $this->createMock(RecordChangeLogger::class);
        $backend ??= $this->dnsBackendStub(false);

        return new DomainManager(
            new PdoTransaction($this->db),
            $config,
            $repo,
            new RepositoryFactory($this->db, $config, $backend, new ArraySession()),
            $backend,
            $this->permissionService($config, $backend->allocatesZoneIdsLocally()),
            new DbUserRepository($this->db, $config, $backend->allocatesZoneIdsLocally()),
            $changeLogger,
            $this->createMock(ZoneTemplateApplier::class),
            new DbZoneTemplateRepository($this->db, $config, $backend),
            new ZoneTemplatePlaceholders($config, new DomainParsingService(new PdpPublicSuffixList())),
            new DbZoneTemplateSyncRepository($this->db, $config),
            new DbTemplateRecordLinkRepository($this->db, $config, $backend),
            new DbZoneGroupRepository($this->db, $config, $backend->isApiBackend()),
            new ZoneAccountSyncService(new DbZoneAccountOwnerRepository($this->db, $backend->allocatesZoneIdsLocally()), $config, $backend),
            new SessionActor($this->session)
        );
    }
}
