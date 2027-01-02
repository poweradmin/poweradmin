<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2027 Poweradmin Development Team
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

namespace Poweradmin\Tests\Unit\Infrastructure\Webhook;

use InvalidArgumentException;
use PDO;
use Poweradmin\Domain\Service\Dns\LocalChangeTransaction;
use Poweradmin\Domain\Service\Dns\RecordWriteResult;
use Poweradmin\Infrastructure\Configuration\ConfigValidator;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use Poweradmin\Infrastructure\Repository\DbZoneGroupRepository;
use Poweradmin\Infrastructure\Repository\DbZoneRepository;
use Poweradmin\Infrastructure\Database\DatabaseSchemaService;
use PoweradminInstall\DatabaseStructureHelper;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Console\Arguments;
use Poweradmin\Application\Console\Command\WebhookWorkCommand;
use Poweradmin\Domain\Port\ActorInterface;
use Poweradmin\Infrastructure\Repository\DbUserGroupMemberRepository;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use Poweradmin\Infrastructure\Webhook\WebhookEndpoint;
use Poweradmin\Infrastructure\Webhook\WebhookOutbox;
use Poweradmin\Infrastructure\Webhook\WebhookWorker;
use TestHelpers\FakeConfiguration;

final class WebhookTest extends TestCase
{
    private PDO $db;
    private ActorInterface $actor;
    private RecordChangeLogger $log;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $migration = file_get_contents(dirname(__DIR__, 4) . '/sql/poweradmin-sqlite-update-to-4.7.0.sql');
        $this->db->exec($migration);
        $this->db->exec($migration);
        $this->actor = $this->createStub(ActorInterface::class);
        $this->actor->method('userId')->willReturn(42);
        $this->actor->method('username')->willReturn('alice');
        $this->log = new RecordChangeLogger($this->db, $this->config(), $this->actor);
    }

    private function config(array $override = []): FakeConfiguration
    {
        return new FakeConfiguration(['webhooks' => ['enabled' => true, 'endpoints' => ['dns' => $override + [
            'url' => 'https://example.org/events',
            'events' => ['zone_create', 'record_create', 'user_edit', 'group_delete'],
            'secret' => str_repeat('x', 32),
        ]]]]);
    }

    public function testFreshInstallerSchema(): void
    {
        require_once dirname(__DIR__, 4) . '/install/helpers/DatabaseStructureHelper.php';
        $db = new PDO('sqlite::memory:');
        $schema = new DatabaseSchemaService($db);
        $name = 'webhook_deliveries';
        $table = array_column(DatabaseStructureHelper::getDefaultTables(), null, 'table_name')[$name];
        $schema->createTable($name, $table['fields'], $table['options']);
        $schema->createIndexes($name, $table['indexes']);
        $outbox = WebhookOutbox::forConfig($db, $this->config(), $this->actor);
        $outbox->enqueue('zone_create', null, ['id' => 1]);
        self::assertSame(0, $db->query('SELECT attempts FROM webhook_deliveries')->fetchColumn());
        self::assertSame(1, (new WebhookWorker($db, $this->config(), static fn() => 200))->run()['delivered']);
    }

    public function testDisabledAndFiltered(): void
    {
        self::assertNull(WebhookOutbox::forConfig($this->db, new FakeConfiguration(), $this->actor));
        $this->log->logZoneDelete(['id' => 5], 0);
        $this->db->beginTransaction();
        $this->log->logZoneCreate(['id' => 5]);
        self::assertSame(1, $this->db->query('SELECT COUNT(*) FROM webhook_deliveries')->fetchColumn());
        $this->db->rollBack();
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM webhook_deliveries')->fetchColumn());
    }

    public function testSignedDeliveryWithExclusiveLease(): void
    {
        $this->log->logRecordCreate(['id' => 7, 'type' => 'A', 'password' => 'hidden'], 12);
        $worker = new WebhookWorker($this->db, $this->config(), function ($url, $body, $headers) use (&$sent, &$other) {
            $sent = [$url, $body, $headers];
            $other = (new WebhookWorker($this->db, $this->config(), static fn() => 200))->run();
            return 204;
        });
        self::assertSame(1, $worker->run()['delivered']);
        self::assertSame(0, array_sum($other));
        [$url, $body, $headers] = $sent;
        self::assertSame('https://example.org/events', $url);
        $stamp = explode(': ', $headers[1])[1];
        self::assertSame('X-Poweradmin-Signature: sha256=' . hash_hmac('sha256', "$stamp.$body", str_repeat('x', 32)), $headers[2]);
        self::assertStringNotContainsString('hidden', $body);
        $event = json_decode($body, true);
        self::assertSame('record_create', $event['type']);
        self::assertSame(12, $event['zone_id']);
        self::assertSame('alice', $event['actor']['username']);
        self::assertSame(0, array_sum($worker->run()));
    }

    public function testBoundedRetriesAndCleanup(): void
    {
        $this->log->logZoneCreate(['id' => 8]);
        $codes = [0, 429, 408, 503, 502, 500];
        $worker = new WebhookWorker($this->db, $this->config(), static function () use (&$codes) {
            return array_shift($codes);
        });
        for ($i = 0; $i < 6; $i++) {
            self::assertSame(1, $worker->run()[$i === 5 ? 'failed' : 'retry']);
            self::assertSame(0, array_sum($worker->run()));
            $this->db->exec('UPDATE webhook_deliveries SET available_at = 0');
        }
        self::assertSame([], $codes);
        $this->db->exec('UPDATE webhook_deliveries SET failed_at = 1');
        $worker->run();
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM webhook_deliveries')->fetchColumn());
    }

    public function testChangedDestinationAndRedirectArePermanentFailures(): void
    {
        $this->log->logZoneCreate(['id' => 8]);
        $worker = new WebhookWorker($this->db, $this->config(['url' => 'https://example.org/new']), static fn() => 200);
        self::assertSame(1, $worker->run()['failed']);
        $this->log->logZoneCreate(['id' => 9]);
        $command = new WebhookWorkCommand(new WebhookWorker($this->db, $this->config(), static fn() => 302));
        $stream = fopen('php://memory', 'w+');
        self::assertSame(1, $command->run(Arguments::parse(['webhooks:work', '--limit=1']), $this->actor, $stream, $stream));
        $this->expectException(InvalidArgumentException::class);
        $command->run(Arguments::parse(['webhooks:work', '--limit=501']), $this->actor, $stream, $stream);
    }

    public function testAccountSnapshotsExcludeCredentialsAndIgnoreNoOps(): void
    {
        $this->db->exec("CREATE TABLE users AS SELECT CAST(1 AS INTEGER) id, 'Alice' username, 1 active, 2 perm_templ, 'local' auth_method, 0 max_zones, 'hidden' password, 'hidden@example.org' email, 'hidden' fullname, 'hidden' description");
        $this->db->exec("CREATE TABLE user_groups AS SELECT CAST(2 AS INTEGER) id, 'Admins' name, NULL description, 1 perm_templ, 0 max_zones");
        $box = WebhookOutbox::forConfig($this->db, $this->config(), $this->actor);
        $before = $box->snapshot('user', 1);
        $box->account('user', 1, $before);
        $this->db->exec('UPDATE users SET active = 0');
        $box->account('user', 1, $before);
        $group = $box->snapshot('group', 2);
        $this->db->exec('DELETE FROM user_groups');
        $box->account('group', 2, $group);
        $rows = $this->db->query('SELECT payload FROM webhook_deliveries ORDER BY event_type')->fetchAll(PDO::FETCH_COLUMN);
        self::assertCount(2, $rows);
        self::assertStringNotContainsString('hidden', $rows[1]);
        self::assertNull(json_decode($rows[0], true)['after']);
        self::assertSame(0, json_decode($rows[1], true)['after']['active']);
    }

    public function testMembershipEventsOnlyForActualChanges(): void
    {
        $this->db->exec('CREATE TABLE user_group_members (id INTEGER PRIMARY KEY, group_id INTEGER, user_id INTEGER, created_at TEXT)');
        $config = $this->config(['events' => ['group_member_add', 'group_member_remove']]);
        $members = new DbUserGroupMemberRepository($this->db, WebhookOutbox::forConfig($this->db, $config, $this->actor));
        $members->add(1, 2);
        $members->add(1, 2);
        self::assertTrue($members->remove(1, 2));
        self::assertFalse($members->remove(1, 2));
        self::assertSame(['group_member_add', 'group_member_remove'], $this->db->query('SELECT event_type FROM webhook_deliveries ORDER BY event_type')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testLocalWriteFailureRollsBackItsEventAndOuterRollbackIsRespected(): void
    {
        $transaction = new PdoTransaction($this->db);
        $result = LocalChangeTransaction::run($transaction, function (): RecordWriteResult {
            $this->log->logZoneCreate(['id' => 1]);
            return RecordWriteResult::backendFailure('Could not write dependent row');
        });
        self::assertFalse($result->success);
        self::assertFalse($transaction->inTransaction());
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM webhook_deliveries')->fetchColumn());

        $transaction->begin();
        LocalChangeTransaction::run($transaction, function (): bool {
            $this->log->logZoneCreate(['id' => 2]);
            return true;
        });
        self::assertTrue($transaction->inTransaction());
        self::assertSame(1, $this->db->query('SELECT COUNT(*) FROM webhook_deliveries')->fetchColumn());
        $transaction->rollBack();
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM webhook_deliveries')->fetchColumn());
    }

    public function testQueueSurvivesUnavailableAuditTable(): void
    {
        $settings = $this->config()->getAll();
        $settings['logging']['database_enabled'] = true;
        $log = new RecordChangeLogger($this->db, new FakeConfiguration($settings), $this->actor);
        $this->db->beginTransaction();
        try {
            $log->logZoneCreate(['id' => 3]);
            self::fail('Audit failure was not reported to the calling service');
        } catch (\PDOException) {
            $this->db->commit();
        }
        self::assertSame(1, $this->db->query('SELECT COUNT(*) FROM webhook_deliveries')->fetchColumn());
    }

    public function testAuditSurvivesUnavailableQueueAndCapacityLimit(): void
    {
        $this->db->exec('CREATE TABLE log_record_changes (zone_id, changeset_id, record_id, action, user_id, username, before_state, after_state, client_ip)');
        $settings = $this->config()->getAll();
        $settings['logging']['database_enabled'] = true;
        $settings['webhooks']['max_pending'] = 1;
        $log = new RecordChangeLogger($this->db, new FakeConfiguration($settings), $this->actor);
        $log->logZoneCreate(['id' => 1]);
        $log->logZoneCreate(['id' => 2]);
        self::assertSame(1, $this->db->query('SELECT COUNT(*) FROM webhook_deliveries')->fetchColumn());

        $this->db->exec('DROP TABLE webhook_deliveries');
        $this->db->beginTransaction();
        $log->logZoneCreate(['id' => 3]);
        self::assertTrue($this->db->inTransaction());
        $this->db->commit();
        self::assertSame(3, $this->db->query('SELECT COUNT(*) FROM log_record_changes')->fetchColumn());
    }

    public function testRedactionPerDestinationAndSecretFile(): void
    {
        $settings = $this->config()->getAll();
        $file = tempnam(sys_get_temp_dir(), 'pa-hook-');
        try {
            file_put_contents($file, str_repeat('a', 32) . "\n");
            $settings['webhooks']['endpoints']['full'] = [
                'url' => 'https://receiver.example.org',
                'secret_file' => $file,
                'events' => ['record_create'],
                'include_content' => true,
            ];
            $config = new FakeConfiguration($settings);
            $logger = new RecordChangeLogger($this->db, $config, $this->actor);
            $logger->logRecordCreate(['id' => 8, 'type' => 'TXT', 'content' => 'private-data', 'comment' => 'private-note'], 7);
            $data = $this->db->query('SELECT endpoint, payload FROM webhook_deliveries')->fetchAll(PDO::FETCH_KEY_PAIR);
            self::assertStringNotContainsString('private-', $data['dns']);
            self::assertStringContainsString('private-data', $data['full']);
            self::assertStringContainsString('private-note', $data['full']);
            self::assertSame(json_decode($data['dns'], true)['id'], json_decode($data['full'], true)['id']);
            $endpoint = WebhookEndpoint::configured($config)['full'];
            $expected = hash_hmac('sha256', '123.' . $data['full'], str_repeat('a', 32));
            self::assertSame("X-Poweradmin-Signature: sha256=$expected", $endpoint->headers($data['full'], 123)[2]);
            $settings['webhooks']['endpoints']['full']['include_content'] = false;
            $result = (new WebhookWorker($this->db, new FakeConfiguration($settings), static fn() => 200))->run();
            self::assertSame(1, $result['failed']);
            self::assertSame('subscription_changed', $this->db->query('SELECT last_error FROM webhook_deliveries')->fetchColumn());
        } finally {
            unlink($file);
        }
    }

    public function testLocalDestinationsRequireExplicitOptIn(): void
    {
        foreach (['localhost', '127.0.0.1', '127.1', '10.1.1.1', '169.254.169.254', '[::1]', '[::ffff:127.0.0.1]', '2130706433'] as $host) {
            $config = $this->config(['url' => "https://$host/events"]);
            $validator = new ConfigValidator($config->getAll());
            $validator->validate();
            self::assertArrayHasKey('webhooks', $validator->getWarnings(), $host);
            self::assertNull(WebhookOutbox::forConfig($this->db, $config, $this->actor));
        }
        $endpoint = WebhookEndpoint::configured($this->config(['url' => 'https://127.0.0.1/events', 'allow_private' => true]))['dns'];
        self::assertSame([], $endpoint->resolve());
    }

    public function testOwnerGroupAndCommentChangesRollBackTogether(): void
    {
        $this->db->exec('CREATE TABLE api_key_zones (zone_id INTEGER)');
        $this->db->exec('CREATE TABLE domains (id INTEGER PRIMARY KEY, name TEXT, type TEXT)');
        $this->db->exec("INSERT INTO domains VALUES (3, 'zone.example', 'MASTER')");
        $this->db->exec('CREATE TABLE zones (id INTEGER PRIMARY KEY, domain_id INTEGER, owner INTEGER, zone_templ_id INTEGER, zone_name TEXT, zone_type TEXT, comment TEXT)');
        $this->db->exec("INSERT INTO zones VALUES (1, 3, 5, 0, 'zone.example', 'MASTER', 'old')");
        $this->db->exec('CREATE TABLE zones_groups (id INTEGER PRIMARY KEY, domain_id INTEGER, group_id INTEGER, created_at TEXT)');
        $events = ['zone_owner_add', 'zone_owner_remove', 'zone_group_add', 'zone_group_remove', 'zone_comment_edit'];
        $config = new FakeConfiguration($this->config(['events' => $events, 'include_content' => true])->getAll() + ['database' => ['type' => 'sqlite']]);
        $outbox = WebhookOutbox::forConfig($this->db, $config, $this->actor);
        $groups = new DbZoneGroupRepository($this->db, $config, false, $outbox);
        $zones = new DbZoneRepository($this->db, $config, null, $outbox);
        $transaction = new PdoTransaction($this->db);
        $transaction->begin();
        $zones->updateZoneComment(3, 'new');
        $zones->saveZoneComment(3, 'new');
        $groups->add(3, 4);
        $groups->remove(3, 4);
        $zones->addOwnerToZone(3, 7);
        $zones->addOwnerToZone(3, 7);
        $zones->removeOwnerFromZone(3, 7);
        self::assertEqualsCanonicalizing($events, $this->db->query('SELECT event_type FROM webhook_deliveries')->fetchAll(PDO::FETCH_COLUMN));
        $comment = $this->db->query("SELECT payload FROM webhook_deliveries WHERE event_type = 'zone_comment_edit'")->fetchColumn();
        self::assertSame('old', json_decode($comment, true)['before']['comment']);
        self::assertSame('new', json_decode($comment, true)['after']['comment']);
        $transaction->rollBack();
        self::assertSame('old', $zones->getZoneComment(3));
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM webhook_deliveries')->fetchColumn());
    }

    public function testRawSqliteTransactionCannotDispatch(): void
    {
        $transaction = new PdoTransaction($this->db);
        $transaction->begin();
        $this->log->logZoneCreate(['id' => 3]);
        try {
            $this->expectException(\RuntimeException::class);
            (new WebhookWorker($this->db, $this->config(), static fn() => 204))->run();
        } finally {
            $transaction->rollBack();
        }
    }

    public function testInvalidEndpoints(): void
    {
        foreach ([['url' => 'http://example.org'], ['url' => 'https://a:b@example.org'], ['events' => ['unknown']], ['secret' => 'short']] as $override) {
            try {
                WebhookEndpoint::configured($this->config($override));
                self::fail('Invalid endpoint accepted');
            } catch (InvalidArgumentException $exception) {
                self::assertStringNotContainsString(current((array)current($override)), $exception->getMessage());
            }
        }
    }
}
