<?php

declare(strict_types=1);

namespace Poweradmin\Tests\Unit\Application\Service;

use PDO;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\UserProvisioningService;
use Poweradmin\Domain\ValueObject\OidcUserInfo;
use Poweradmin\Domain\ValueObject\SamlUserInfo;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Logger\Logger;

/**
 * An email match must not re-point an account that is already linked to another
 * identity at the same provider; that would hand the account over and lock the owner out.
 */
class UserProvisioningServiceRelinkTest extends TestCase
{
    private PDO $db;
    private UserProvisioningService $service;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec("CREATE TABLE users (id integer PRIMARY KEY, username VARCHAR(64) NOT NULL, password VARCHAR(128) NOT NULL,
            fullname VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, description VARCHAR(1024) NOT NULL, perm_templ integer NOT NULL,
            perm_templ_source VARCHAR(20) NOT NULL DEFAULT 'admin', active integer(1), use_ldap integer(1) NOT NULL,
            auth_method VARCHAR(20) NOT NULL DEFAULT 'sql')");
        $this->db->exec("CREATE TABLE perm_items (id integer PRIMARY KEY, name VARCHAR(64) NOT NULL)");
        $this->db->exec("CREATE TABLE perm_templ (id integer PRIMARY KEY, name VARCHAR(128) NOT NULL, template_type VARCHAR(10) NOT NULL DEFAULT 'user')");
        $this->db->exec("CREATE TABLE perm_templ_items (id integer PRIMARY KEY, templ_id integer NOT NULL, perm_id integer NOT NULL)");
        $this->db->exec("CREATE TABLE user_groups (id integer PRIMARY KEY, name VARCHAR(255) NOT NULL, perm_templ integer NOT NULL)");
        $this->db->exec("CREATE TABLE user_group_members (id integer PRIMARY KEY, group_id integer NOT NULL, user_id integer NOT NULL)");
        foreach (['oidc', 'saml'] as $kind) {
            $this->db->exec("CREATE TABLE {$kind}_user_links (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL,
                provider_id VARCHAR(50) NOT NULL, {$kind}_subject VARCHAR(255) NOT NULL, username VARCHAR(255) NOT NULL, email VARCHAR(255),
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
        }
        $this->db->exec("INSERT INTO users (id, username, password, fullname, email, description, perm_templ, active, use_ldap, auth_method) VALUES
            (1, 'john', '', 'John', 'john@example.org', '', 5, 1, 0, 'oidc'),
            (2, 'jane', '', 'Jane', 'jane@example.org', '', 5, 1, 0, 'sql'),
            (3, 'pat', 'hashed-password', 'Pat', 'pat@example.org', '', 5, 1, 0, 'sql'),
            (4, 'lena', 'LDAP_USER', 'Lena', 'lena@example.org', '', 5, 1, 1, 'ldap')");
        $this->db->exec("INSERT INTO oidc_user_links (user_id, provider_id, oidc_subject, username, email) VALUES (1, 'okta', 'sub-owner', 'john', 'john@example.org')");
        $this->db->exec("INSERT INTO saml_user_links (user_id, provider_id, saml_subject, username, email) VALUES (1, 'adfs', 'name-owner', 'john', 'john@example.org')");

        $config = $this->createMock(ConfigurationManager::class);
        $config->method('getGroup')->willReturn(['link_by_email' => true, 'auto_provision' => false]);
        $config->method('get')->willReturnCallback(fn(string $group, string $key, mixed $default = null): mixed => $default);

        $this->service = new UserProvisioningService($this->db, $config, $this->createMock(Logger::class));
    }

    public function testOidcEmailMatchDoesNotRelinkAnAccountLinkedToAnotherSubject(): void
    {
        $userInfo = new OidcUserInfo(username: 'mallory', email: 'john@example.org', providerId: 'okta', subject: 'sub-other', rawData: ['email_verified' => true]);

        $this->assertNull($this->service->provisionUser($userInfo, 'okta'));
        $this->assertSame('sub-owner', $this->db->query("SELECT oidc_subject FROM oidc_user_links WHERE user_id = 1")->fetchColumn());
    }

    public function testSamlEmailMatchDoesNotRelinkAnAccountLinkedToAnotherSubject(): void
    {
        $userInfo = new SamlUserInfo(username: 'mallory', email: 'john@example.org', providerId: 'adfs', nameId: 'name-other');

        $this->assertNull($this->service->provisionUser($userInfo, 'adfs'));
        $this->assertSame('name-owner', $this->db->query("SELECT saml_subject FROM saml_user_links WHERE user_id = 1")->fetchColumn());
    }

    public function testEmailMatchStillLinksAnAccountWithoutALinkAtTheProvider(): void
    {
        $userInfo = new OidcUserInfo(username: 'jane', email: 'jane@example.org', providerId: 'okta', subject: 'sub-jane', rawData: ['email_verified' => true]);

        $this->assertSame(2, $this->service->provisionUser($userInfo, 'okta'));
        $this->assertSame('sub-jane', $this->db->query("SELECT oidc_subject FROM oidc_user_links WHERE user_id = 2")->fetchColumn());
    }

    public function testEmailMatchDoesNotLinkAnAccountThatManagesUsers(): void
    {
        $this->db->exec("INSERT INTO perm_items (id, name) VALUES (40, 'user_edit_others')");
        $this->db->exec("INSERT INTO perm_templ (id, name) VALUES (5, 'Helpdesk')");
        $this->db->exec("INSERT INTO perm_templ_items (templ_id, perm_id) VALUES (5, 40)");
        $userInfo = new OidcUserInfo(username: 'mallory', email: 'jane@example.org', providerId: 'okta', subject: 'sub-mallory', rawData: ['email_verified' => true]);

        $this->assertNull($this->service->provisionUser($userInfo, 'okta'));
        $this->assertSame('0', (string) $this->db->query("SELECT COUNT(*) FROM oidc_user_links WHERE user_id = 2")->fetchColumn());
    }

    public function testEmailMatchDoesNotLinkAnAccountThatManagesPermissionTemplatesThroughAGroup(): void
    {
        $this->db->exec("INSERT INTO perm_items (id, name) VALUES (41, 'templ_perm_edit')");
        $this->db->exec("INSERT INTO perm_templ (id, name) VALUES (6, 'Template admins')");
        $this->db->exec("INSERT INTO perm_templ_items (templ_id, perm_id) VALUES (6, 41)");
        $this->db->exec("INSERT INTO user_groups (id, name, perm_templ) VALUES (1, 'Admins', 6)");
        $this->db->exec("INSERT INTO user_group_members (group_id, user_id) VALUES (1, 2)");
        $userInfo = new OidcUserInfo(username: 'mallory', email: 'jane@example.org', providerId: 'okta', subject: 'sub-mallory', rawData: ['email_verified' => true]);

        $this->assertNull($this->service->provisionUser($userInfo, 'okta'));
        $this->assertSame('0', (string) $this->db->query("SELECT COUNT(*) FROM oidc_user_links WHERE user_id = 2")->fetchColumn());
    }

    public function testEmailMatchDoesNotLinkAnAccountWithALocalPassword(): void
    {
        // A user who set their own address to the victim's would otherwise receive the victim's identity
        $userInfo = new OidcUserInfo(username: 'mallory', email: 'pat@example.org', providerId: 'okta', subject: 'sub-pat', rawData: ['email_verified' => true]);

        $this->assertNull($this->service->provisionUser($userInfo, 'okta'));
        $this->assertSame('0', (string) $this->db->query("SELECT COUNT(*) FROM oidc_user_links WHERE user_id = 3")->fetchColumn());
    }

    public function testEmailMatchWithALocalPasswordIsNotAutoProvisionedAsASecondAccount(): void
    {
        $config = $this->createMock(ConfigurationManager::class);
        $config->method('getGroup')->willReturn(['link_by_email' => true, 'auto_provision' => true]);
        $config->method('get')->willReturnCallback(fn(string $group, string $key, mixed $default = null): mixed => $key === 'default_permission_template' ? 'Viewer' : $default);
        $this->db->exec("INSERT INTO perm_templ (id, name) VALUES (5, 'Viewer')");
        $service = new UserProvisioningService($this->db, $config, $this->createMock(Logger::class));
        $userInfo = new OidcUserInfo(username: 'mallory', email: 'pat@example.org', providerId: 'okta', subject: 'sub-pat', rawData: ['email_verified' => true]);

        $this->assertNull($service->provisionUser($userInfo, 'okta'));
        $this->assertSame('4', (string) $this->db->query("SELECT COUNT(*) FROM users")->fetchColumn());
    }

    public function testEmailMatchDoesNotLinkAnLdapAccount(): void
    {
        $userInfo = new OidcUserInfo(username: 'mallory', email: 'lena@example.org', providerId: 'okta', subject: 'sub-lena', rawData: ['email_verified' => true]);

        $this->assertNull($this->service->provisionUser($userInfo, 'okta'));
        $this->assertSame('0', (string) $this->db->query("SELECT COUNT(*) FROM oidc_user_links WHERE user_id = 4")->fetchColumn());
    }

    public function testSamlEmailMatchDoesNotLinkAnLdapAccount(): void
    {
        $userInfo = new SamlUserInfo(username: 'mallory', email: 'lena@example.org', providerId: 'adfs', nameId: 'name-lena');

        $this->assertNull($this->service->provisionUser($userInfo, 'adfs'));
        $this->assertSame('0', (string) $this->db->query("SELECT COUNT(*) FROM saml_user_links WHERE user_id = 4")->fetchColumn());
    }

    public function testALinkAtAnotherProviderDoesNotBlockEmailLinking(): void
    {
        $userInfo = new OidcUserInfo(username: 'john', email: 'john@example.org', providerId: 'google', subject: 'sub-google', rawData: ['email_verified' => true]);

        $this->assertSame(1, $this->service->provisionUser($userInfo, 'google'));
        $this->assertSame('sub-owner', $this->db->query("SELECT oidc_subject FROM oidc_user_links WHERE provider_id = 'okta'")->fetchColumn());
    }

    private function createService(bool $requireVerified): UserProvisioningService
    {
        $config = $this->createMock(ConfigurationManager::class);
        $config->method('getGroup')->willReturn(['link_by_email' => false, 'auto_provision' => true, 'require_verified_email' => $requireVerified]);
        $config->method('get')->willReturnCallback(fn(string $group, string $key, mixed $default = null): mixed => $key === 'default_permission_template' ? 'Viewer' : $default);
        $this->db->exec("INSERT INTO perm_templ (id, name) VALUES (5, 'Viewer')");

        return new UserProvisioningService($this->db, $config, $this->createMock(Logger::class));
    }

    public function testCreatedUserDoesNotStoreAnEmailHeldByAnotherAccount(): void
    {
        $userInfo = new OidcUserInfo(username: 'newbie', email: 'JANE@example.org', providerId: 'okta', subject: 'sub-new', rawData: ['email_verified' => true]);

        $id = $this->createService(false)->provisionUser($userInfo, 'okta');

        $this->assertNotNull($id);
        $this->assertSame('', $this->db->query("SELECT email FROM users WHERE id = " . (int)$id)->fetchColumn());
    }

    public function testCreatedUserDoesNotStoreAnUnverifiedEmailWhenVerifiedEmailIsRequired(): void
    {
        $userInfo = new OidcUserInfo(username: 'newbie', email: 'free@example.org', providerId: 'okta', subject: 'sub-new', rawData: ['email_verified' => false]);

        $id = $this->createService(true)->provisionUser($userInfo, 'okta');

        $this->assertNotNull($id);
        $this->assertSame('', $this->db->query("SELECT email FROM users WHERE id = " . (int)$id)->fetchColumn());
    }

    public function testCreatedUserStoresAFreeVerifiedEmail(): void
    {
        $userInfo = new OidcUserInfo(username: 'newbie', email: 'free@example.org', providerId: 'okta', subject: 'sub-new', rawData: ['email_verified' => true]);

        $id = $this->createService(true)->provisionUser($userInfo, 'okta');

        $this->assertSame('free@example.org', $this->db->query("SELECT email FROM users WHERE id = " . (int)$id)->fetchColumn());
    }

    private function syncService(bool $requireVerified): UserProvisioningService
    {
        $config = $this->createMock(ConfigurationManager::class);
        $config->method('getGroup')->willReturn(['sync_user_info' => true, 'require_verified_email' => $requireVerified]);
        $config->method('get')->willReturnCallback(fn(string $group, string $key, mixed $default = null): mixed => $default);

        return new UserProvisioningService($this->db, $config, $this->createMock(Logger::class));
    }

    public function testSyncDoesNotCopyAnEmailHeldByAnotherAccount(): void
    {
        $userInfo = new OidcUserInfo(username: 'john', email: 'jane@example.org', providerId: 'okta', subject: 'sub-owner', rawData: ['email_verified' => true]);

        $this->syncService(false)->syncExistingUser(1, $userInfo);

        $this->assertSame('john@example.org', $this->db->query("SELECT email FROM users WHERE id = 1")->fetchColumn());
    }

    public function testSyncStillCopiesAFreeEmail(): void
    {
        $userInfo = new OidcUserInfo(username: 'john', email: 'john.new@example.org', providerId: 'okta', subject: 'sub-owner', rawData: ['email_verified' => true]);

        $this->syncService(false)->syncExistingUser(1, $userInfo);

        $this->assertSame('john.new@example.org', $this->db->query("SELECT email FROM users WHERE id = 1")->fetchColumn());
    }

    public function testSyncSkipsAnUnverifiedEmailWhenVerifiedEmailIsRequired(): void
    {
        $userInfo = new OidcUserInfo(username: 'john', email: 'john.new@example.org', providerId: 'okta', subject: 'sub-owner', rawData: []);

        $this->syncService(true)->syncExistingUser(1, $userInfo);

        $this->assertSame('john@example.org', $this->db->query("SELECT email FROM users WHERE id = 1")->fetchColumn());
    }

    private function fullname(int $id): string
    {
        return (string)$this->db->query("SELECT fullname FROM users WHERE id = " . $id)->fetchColumn();
    }

    public function testCreateTruncatesALongFullNameWithoutSplittingACharacter(): void
    {
        $userInfo = new OidcUserInfo(username: 'newbie', email: 'free@example.org', displayName: str_repeat("\u{00E9}", 300), providerId: 'okta', subject: 'sub-new', rawData: []);

        $id = $this->createService(false)->provisionUser($userInfo, 'okta');

        $this->assertNotNull($id);
        $this->assertSame(255, mb_strlen($this->fullname($id), 'UTF-8'));
        $this->assertTrue(mb_check_encoding($this->fullname($id), 'UTF-8'));
    }

    public function testCreateRefusesAnEmailLongerThanTheColumn(): void
    {
        $userInfo = new OidcUserInfo(username: 'newbie', email: str_repeat('a', 250) . '@example.com', providerId: 'okta', subject: 'sub-new', rawData: []);

        $this->assertNull($this->createService(false)->provisionUser($userInfo, 'okta'));
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM users WHERE username = 'newbie'")->fetchColumn());
    }

    public function testCreateAcceptsAnEmailOfExactlyTheColumnLength(): void
    {
        $email = str_repeat('a', 243) . '@example.com';
        $this->assertSame(255, strlen($email));
        $userInfo = new OidcUserInfo(username: 'newbie', email: $email, providerId: 'okta', subject: 'sub-new', rawData: []);

        $id = $this->createService(false)->provisionUser($userInfo, 'okta');

        $this->assertNotNull($id);
        $this->assertSame($email, $this->db->query("SELECT email FROM users WHERE id = " . (int)$id)->fetchColumn());
    }

    public function testSyncTruncatesALongFullNameAndStopsRewritingOnceStored(): void
    {
        $userInfo = new OidcUserInfo(username: 'john', email: 'john@example.org', displayName: str_repeat('x', 300), providerId: 'okta', subject: 'sub-owner', rawData: []);
        $service = $this->syncService(false);

        $service->syncExistingUser(1, $userInfo);
        $this->assertSame(255, strlen($this->fullname(1)));

        $service->syncExistingUser(1, $userInfo);
        $this->assertSame(255, strlen($this->fullname(1)));
    }

    public function testSyncSkipsAnEmailLongerThanTheColumn(): void
    {
        $userInfo = new OidcUserInfo(username: 'john', email: str_repeat('a', 250) . '@example.com', providerId: 'okta', subject: 'sub-owner', rawData: []);

        $this->syncService(false)->syncExistingUser(1, $userInfo);

        $this->assertSame('john@example.org', $this->db->query("SELECT email FROM users WHERE id = 1")->fetchColumn());
    }
}
