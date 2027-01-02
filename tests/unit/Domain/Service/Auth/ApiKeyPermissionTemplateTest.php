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


namespace Poweradmin\Tests\Unit\Domain\Service\Auth;

use PDO;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Model\ApiKey;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Service\Auth\ApiKeyService;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Domain\Service\User\PermissionTemplateDeleteResult;
use Poweradmin\Infrastructure\Repository\DbApiKeyRepository;
use Poweradmin\Infrastructure\Repository\DbPermissionTemplateRepository;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use TestHelpers\FakeConfiguration;
use TestHelpers\StubActor;

class ApiKeyPermissionTemplateTest extends TestCase
{
    private PDO $db;
    private FakeConfiguration $config;
    private DbUserRepository $users;
    private DbApiKeyRepository $keys;
    private DbPermissionTemplateRepository $templates;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec((string)file_get_contents(__DIR__ . '/../../../../../sql/poweradmin-sqlite-db-structure.sql'));
        $this->config = new FakeConfiguration(['database' => ['type' => 'sqlite'], 'api' => ['enabled' => true]]);
        $this->users = new DbUserRepository($this->db, $this->config, false);
        $this->keys = new DbApiKeyRepository($this->db, $this->config);
        $this->templates = new DbPermissionTemplateRepository($this->db, $this->config);
        $this->db->exec("INSERT INTO users (id, username, password, fullname, email, description, perm_templ, active, use_ldap) VALUES (101, 'owner', '', 'Owner', 'owner@example.test', '', 1, 1, 0)");
    }

    private function template(array $names): int
    {
        $ids = [];
        foreach ($names as $name) {
            $ids[] = $this->users->getPermissionIdsByName($name)[0];
        }
        return $this->templates->addPermissionTemplate(['templ_name' => 'Key grants', 'templ_descr' => '', 'template_type' => 'api_key', 'perm_id' => $ids]);
    }

    private function service(): ApiKeyService
    {
        return new ApiKeyService($this->keys, $this->users, $this->config, new PermissionService($this->users), new StubActor(101, 'owner'), permissionTemplates: $this->templates);
    }

    public function testAdminOwnerKeyCanEditRecordsWithoutZoneDeletionOrAdmin(): void
    {
        $template = $this->template([Permission::PERM_ZONE_CONTENT_VIEW_OTHERS, Permission::PERM_ZONE_CONTENT_EDIT_OTHERS]);
        $created = $this->service()->createApiKey('records', permissionTemplateId: $template);
        self::assertTrue($created->success);
        $key = $created->key;
        self::assertInstanceOf(ApiKey::class, $key);
        self::assertSame($template, $this->keys->findById((int)$key->getId())->getPermissionTemplateId());
        $scope = $this->service()->getScopeFromApiKey($key->getSecretKey());
        self::assertNotNull($scope);
        $permissions = new PermissionService($this->users);
        self::assertTrue($permissions->isAdmin(101));
        $permissions->bindApiKeyPermissions(101, $scope->getTemplatePermissions());
        $permissions->primeAdminFlags([101]);
        self::assertFalse($permissions->isAdmin(101));
        self::assertSame('all', $permissions->getEditPermissionLevel(101));
        self::assertFalse($permissions->canDeleteZone(101, true));
        self::assertFalse($permissions->hasPermission(101, Permission::PERM_USER_IS_UEBERUSER));
        $permissions->forgetUser(101);
        self::assertFalse($permissions->isAdmin(101));
        self::assertSame('all', $permissions->getViewPermissionLevel(101));
        self::assertSame(PermissionTemplateDeleteResult::IN_USE_BY_API_KEYS, $this->templates->deletePermissionTemplate($template));
        self::assertTrue($this->service()->deleteApiKey((int)$key->getId())->success);
        self::assertSame(PermissionTemplateDeleteResult::DELETED, $this->templates->deletePermissionTemplate($template));
    }

    public function testEmptyAndInvalidTemplatesDoNotBecomeUnrestricted(): void
    {
        $empty = $this->template([]);
        $service = $this->service();
        $legacy = $service->createApiKey('legacy')->key;
        self::assertNull($service->getScopeFromApiKey($legacy->getSecretKey())->getTemplatePermissions());
        $key = $service->createApiKey('empty', permissionTemplateId: $empty)->key;
        self::assertSame([], $service->getScopeFromApiKey($key->getSecretKey())->getTemplatePermissions());
        self::assertFalse($service->createApiKey('wrong type', permissionTemplateId: 1)->success);
        self::assertFalse($service->createApiKey('missing', permissionTemplateId: 9999)->success);
        $this->db->exec("UPDATE perm_templ SET template_type = 'user' WHERE id = $empty");
        self::assertNull($service->getScopeFromApiKey($key->getSecretKey()));
    }

    public function testTemplateGrantsNeverExceedNonAdminOwnerGrantsAndChangesTakeEffect(): void
    {
        $template = $this->template([Permission::PERM_ZONE_CONTENT_VIEW_OTHERS, Permission::PERM_ZONE_CONTENT_EDIT_OTHERS]);
        $key = $this->service()->createApiKey('limited', permissionTemplateId: $template)->key;
        $this->db->exec('UPDATE users SET perm_templ = 5 WHERE id = 101');
        $scope = $this->service()->getScopeFromApiKey($key->getSecretKey());
        $permissions = new PermissionService($this->users);
        $permissions->bindApiKeyPermissions(101, $scope->getTemplatePermissions());
        self::assertSame('none', $permissions->getEditPermissionLevel(101));
        self::assertSame('none', $permissions->getViewPermissionLevel(101));
        $this->db->exec("DELETE FROM perm_templ_items WHERE templ_id = $template");
        self::assertSame([], $this->service()->getScopeFromApiKey($key->getSecretKey())->getTemplatePermissions());
        $this->db->exec('UPDATE users SET active = 0 WHERE id = 101');
        self::assertNull($this->service()->getScopeFromApiKey($key->getSecretKey()));
    }

    public function testTemplateSelectionCanBePreservedOrExplicitlyCleared(): void
    {
        $template = $this->template([Permission::PERM_ZONE_CONTENT_VIEW_OTHERS]);
        $service = $this->service();
        $created = $service->createApiKey('initial', permissionTemplateId: $template);
        self::assertTrue($created->success);
        $id = (int)$created->key->getId();
        self::assertTrue($service->updateApiKey($id, 'renamed')->success);
        self::assertSame($template, $service->getApiKey($id)->getPermissionTemplateId());
        self::assertFalse($service->updateApiKey($id, 'invalid', permissionTemplateId: 1)->success);
        self::assertSame($template, $service->getApiKey($id)->getPermissionTemplateId());
        self::assertTrue($service->updateApiKey($id, 'legacy', permissionTemplateId: 0)->success);
        self::assertNull($service->getApiKey($id)->getPermissionTemplateId());
    }
}
