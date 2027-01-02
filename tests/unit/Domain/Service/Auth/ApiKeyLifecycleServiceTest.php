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
use Poweradmin\Domain\Service\Auth\ApiKeyLifecycleService;
use Poweradmin\Domain\Repository\ZoneReadRepositoryInterface;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use Poweradmin\Domain\Service\Validation\Refusal;
use DateTime;
use Poweradmin\Domain\Service\Auth\PermissionService;
use Poweradmin\Infrastructure\Repository\DbApiKeyRepository;
use Poweradmin\Infrastructure\Repository\DbPermissionTemplateRepository;
use Poweradmin\Infrastructure\Repository\DbUserRepository;
use TestHelpers\FakeConfiguration;
use TestHelpers\StubActor;

class ApiKeyLifecycleServiceTest extends TestCase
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
        return new ApiKeyService($this->keys, $this->users, $this->config, new PermissionService($this->users), new StubActor(101, 'owner'), transaction: new PdoTransaction($this->db), userLocks: $this->users, permissionTemplates: $this->templates);
    }


    private function lifecycle(int $owner = 101, ?array $grants = null): ApiKeyLifecycleService
    {
        $actor = new StubActor($owner, 'owner');
        $permissions = new PermissionService($this->users);
        if ($grants !== null) {
            $permissions->bindApiKeyPermissions($owner, $grants);
        }
        $keys = new ApiKeyService($this->keys, $this->users, $this->config, $permissions, $actor, transaction: new PdoTransaction($this->db), userLocks: $this->users, permissionTemplates: $this->templates);
        $zones = $this->createMock(ZoneReadRepositoryInterface::class);
        $zones->method('getZoneById')->willReturnCallback(static fn(int $id): ?array => $id < 3 ? ['id' => $id] : null);
        return new ApiKeyLifecycleService($keys, $permissions, $zones, $actor);
    }

    public function testDelegationCannotWidenOrSwitchOwner(): void
    {
        $service = $this->lifecycle();
        $caller = $this->service()->createApiKey('caller', new DateTime('+1 day'), false, ['view', 'create', 'update', 'delete'], [1])->key;
        self::assertNotNull($caller);
        $id = $caller->getId();
        $created = $service->create(['name' => 'child'], $id);
        self::assertTrue($created->success, $created->message ?? '');
        self::assertSame([1], $created->key->getZoneIds());
        self::assertSame($caller->getExpiresAt()->getTimestamp(), $created->key->getExpiresAt()->getTimestamp());
        self::assertSame($caller->getAllowedOperations(), $created->key->getAllowedOperations());
        foreach (
            [
            ['zone_ids' => []],
            ['zone_ids' => [1, 2]],
            ['allowed_operations' => null],
            ['expires_at' => null],
            ['expires_at' => new DateTime('+2 days')],
            ['owner_id' => 999],
            ] as $wider
        ) {
            self::assertSame(Refusal::FORBIDDEN, $service->create(['name' => 'wider'] + $wider, $id)->refusal);
        }
        $childId = $created->key->getId();
        self::assertTrue($service->update($childId, ['name' => 'renamed', 'read_only' => true], $id)->success);
        self::assertSame(Refusal::FORBIDDEN, $service->update($childId, ['read_only' => false], $id)->refusal);
        self::assertSame(Refusal::FORBIDDEN, $service->update($childId, ['zone_ids' => []], null)->refusal);
        self::assertTrue($service->get($childId, $id)->success);
        self::assertTrue($service->revoke($childId, $id)->success);
        self::assertSame(Refusal::NOT_FOUND, $service->get($childId, $id)->refusal);
    }

    public function testTemplateDelegationRequiresExplicitPermissionAndSamePolicy(): void
    {
        $grants = [Permission::PERM_API_MANAGE_KEYS, Permission::PERM_ZONE_CONTENT_VIEW_OTHERS];
        $template = $this->template($grants);
        $other = $this->template($grants);
        $caller = $this->service()->createApiKey('template', permissionTemplateId: $template)->key;
        $id = $caller->getId();
        $service = $this->lifecycle(grants: $grants);
        $child = $service->create(['name' => 'child'], $id);
        self::assertTrue($child->success, $child->message ?? '');
        self::assertSame($template, $child->key->getPermissionTemplateId());
        self::assertSame(Refusal::FORBIDDEN, $service->create(['name' => 'untethered', 'permission_template_id' => null], $id)->refusal);
        self::assertSame(Refusal::FORBIDDEN, $service->create(['name' => 'another policy', 'permission_template_id' => $other], $id)->refusal);
        self::assertSame(Refusal::FORBIDDEN, $this->lifecycle(grants: [Permission::PERM_ZONE_CONTENT_VIEW_OTHERS])->create(['name' => 'no grant'], $id)->refusal);
    }

    public function testAdministratorCanProvisionOtherActiveOwnerButRestrictedCallerCannot(): void
    {
        $this->db->exec("INSERT INTO users (id, username, password, fullname, email, description, perm_templ, active, use_ldap) VALUES
            (102, 'target', '', 'Target', 'target@example.test', '', 1, 1, 0),
            (103, 'inactive', '', 'Inactive', 'inactive@example.test', '', 1, 0, 0)");
        $admin = $this->service()->createApiKey('admin')->key;
        $service = $this->lifecycle();
        $result = $service->create(['name' => 'other', 'owner_id' => 102], $admin->getId());
        self::assertTrue($result->success, $result->message ?? '');
        self::assertSame(102, $result->key->getCreatedBy());
        self::assertSame(Refusal::NOT_FOUND, $service->create(['name' => 'inactive', 'owner_id' => 103], $admin->getId())->refusal);
        $scoped = $this->service()->createApiKey('expiring', new DateTime('+1 day'))->key;
        self::assertSame(Refusal::FORBIDDEN, $service->create(['name' => 'other', 'owner_id' => 102], $scoped->getId())->refusal);
        self::assertSame(Refusal::NOT_FOUND, $service->get($result->key->getId(), $scoped->getId())->refusal);
        self::assertTrue($service->update($result->key->getId(), ['disabled' => true], $admin->getId())->success);
        self::assertSame(Refusal::FORBIDDEN, $service->update($result->key->getId(), ['disabled' => false], $admin->getId())->refusal);
    }

    public function testRegularUserCanOnlyManageOwnKeysAndObeysKeyLimit(): void
    {
        $this->db->exec("UPDATE users SET perm_templ = 2 WHERE id = 101");
        $this->db->exec("INSERT INTO users (id, username, password, fullname, email, description, perm_templ, active, use_ldap)
            VALUES (102, 'target', '', 'Target', 'target@example.test', '', 2, 1, 0)");
        $service = $this->lifecycle();
        $caller = $this->service()->createApiKey('caller')->key;
        $callerId = $caller->getId();
        $other = $this->lifecycle(102)->create(['name' => 'other'], null);
        self::assertTrue($other->success);
        self::assertSame(Refusal::FORBIDDEN, $service->create(['name' => 'other owner', 'owner_id' => 102], $callerId)->refusal);
        self::assertSame(Refusal::NOT_FOUND, $service->get($other->key->getId(), $callerId)->refusal);
        self::assertSame(Refusal::NOT_FOUND, $service->revoke($other->key->getId(), $callerId)->refusal);
        self::assertCount(1, $service->list($callerId));
        for ($i = 0; $i < 4; $i++) {
            self::assertTrue($service->create(['name' => 'child ' . $i], $callerId)->success);
        }
        self::assertSame(Refusal::CONFLICT, $service->create(['name' => 'over quota'], $callerId)->refusal);
    }

    public function testReadonlyAndOperationRestrictedKeysCannotIssueKeys(): void
    {
        $readonly = $this->service()->createApiKey('read only', isReadonly: true)->key;
        $viewOnly = $this->service()->createApiKey('view only', allowedOperations: ['view'])->key;
        $service = $this->lifecycle();
        foreach ([$readonly, $viewOnly] as $caller) {
            self::assertSame(Refusal::FORBIDDEN, $service->create(['name' => 'child'], $caller->getId())->refusal);
            self::assertSame(Refusal::FORBIDDEN, $service->revoke(2147483647, $caller->getId())->refusal);
            self::assertSame(Refusal::FORBIDDEN, $service->update(2147483647, ['name' => 'rename'], $caller->getId())->refusal);
            self::assertSame(Refusal::FORBIDDEN, $service->revoke($caller->getId(), $caller->getId())->refusal);
            self::assertSame(Refusal::FORBIDDEN, $service->update($caller->getId(), ['name' => 'rename'], $caller->getId())->refusal);
        }
    }
}
