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
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Console\Arguments;
use Poweradmin\Application\Console\Command\WebhookPruneCommand;
use Poweradmin\Application\Console\Command\WebhookRetryCommand;
use Poweradmin\Application\Console\Command\WebhookStatusCommand;
use Poweradmin\Domain\Database\TableNameService;
use Poweradmin\Infrastructure\Metrics\PoweradminMetricsCollector;
use Poweradmin\Infrastructure\Metrics\PrometheusTextFormat;
use Poweradmin\Infrastructure\Webhook\WebhookOutbox;
use Poweradmin\Infrastructure\Webhook\WebhookQueue;
use Poweradmin\Infrastructure\Webhook\WebhookWorker;
use Psr\Log\NullLogger;
use TestHelpers\FakeConfiguration;
use TestHelpers\StubActor;

final class WebhookQueueTest extends TestCase
{
    private PDO $db;
    private FakeConfiguration $config;
    private WebhookQueue $queue;
    private StubActor $actor;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec((string)file_get_contents(dirname(__DIR__, 4) . '/sql/poweradmin-sqlite-db-structure.sql'));
        $this->actor = new StubActor(42, 'private-actor');
        $this->config = new FakeConfiguration([
            'metrics' => ['enabled' => true],
            'webhooks' => ['enabled' => true, 'max_pending' => 1, 'endpoints' => ['dns' => [
                'url' => 'https://receiver.example.org/events',
                'secret' => str_repeat('x', 32),
                'events' => ['zone_create'],
            ]]],
        ]);
        $this->queue = new WebhookQueue($this->db, $this->config);
    }

    private function enqueue(): string
    {
        $box = WebhookOutbox::forConfig($this->db, $this->config, $this->actor);
        $box->enqueue('zone_create', null, ['name' => 'private-zone.example.org']);
        return $this->db->query('SELECT event_id FROM webhook_deliveries WHERE failed_at IS NULL')->fetchColumn();
    }

    private function deliver(int $status): array
    {
        return (new WebhookWorker($this->db, $this->config, static fn(): int => $status))->run();
    }

    public function testRetryOnlyOneFailedDeliveryAndPreserveId(): void
    {
        $id = $this->enqueue();
        self::assertFalse($this->queue->hasCapacity('dns', 1));
        self::assertTrue($this->queue->hasCapacity('other', 1));
        self::assertFalse($this->queue->retry($id, 'dns'));
        self::assertSame(1, $this->deliver(403)['failed']);
        self::assertFalse($this->queue->retry($id, 'other'));
        $this->enqueue();
        self::assertFalse($this->queue->retry($id, 'dns'));
        self::assertSame(1, $this->deliver(200)['delivered']);
        $output = fopen('php://memory', 'w+');
        $retry = new WebhookRetryCommand($this->queue);
        $args = Arguments::parse(['webhooks:retry', '--event=' . $id, '--endpoint=dns']);
        self::assertSame(0, $retry->run($args, $this->actor, $output, $output));
        self::assertSame(1, $retry->run($args, $this->actor, $output, $output));
        self::assertSame($id, $this->db->query('SELECT event_id FROM webhook_deliveries WHERE attempts = 0 AND last_error IS NULL')->fetchColumn());
        self::assertSame(1, $this->deliver(200)['delivered']);
        self::assertSame(0, array_sum($this->queue->summary()));
    }

    public function testStatusIsRedactedAndPruneKeepsPendingAndRecentFailures(): void
    {
        $id = $this->enqueue();
        $this->deliver(400);
        $this->db->exec("UPDATE webhook_deliveries SET destination = 'changed'");
        self::assertFalse($this->queue->retry($id, 'dns'));
        $this->enqueue();
        $this->deliver(400);
        $this->enqueue();
        $output = fopen('php://memory', 'w+');
        $this->db->exec("UPDATE webhook_deliveries SET failed_at = 1 WHERE destination = 'changed'");
        $status = new WebhookStatusCommand($this->queue);
        $args = Arguments::parse(['webhooks:status', '--failed', '--format=json']);
        self::assertSame(0, $status->run($args, $this->actor, $output, $output));
        rewind($output);
        $failures = json_decode(stream_get_contents($output), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(2, $failures);
        self::assertSame(['event_id' => $id, 'endpoint' => 'dns', 'last_error' => 'http_400'], $failures[1]);
        $prune = new WebhookPruneCommand($this->queue);
        self::assertSame(0, $prune->run(Arguments::parse(['webhooks:prune']), $this->actor, $output, $output));
        self::assertSame(1, $this->queue->summary()['failed']);
        self::assertSame(1, $this->queue->summary()['pending']);
    }

    public function testRetryRejectsMissingSelectors(): void
    {
        $output = fopen('php://memory', 'w+');
        $this->expectException(InvalidArgumentException::class);
        (new WebhookRetryCommand($this->queue))->run(Arguments::parse(['webhooks:retry']), $this->actor, $output, $output);
    }

    public function testMetricsUseOnlyFixedOutcomesAndPreserveOtherFamiliesDuringUpgrade(): void
    {
        $this->enqueue();
        $this->deliver(503);
        $this->db->exec('UPDATE webhook_deliveries SET available_at = 1');
        $this->deliver(204);
        $this->enqueue();
        $this->deliver(401);
        $this->enqueue();
        $collector = new PoweradminMetricsCollector($this->db, new TableNameService($this->config), null, false, false, new NullLogger(), true);
        $text = PrometheusTextFormat::render($collector->collect());
        foreach (['delivered', 'retried', 'failed'] as $result) {
            self::assertStringContainsString('poweradmin_webhook_deliveries_total{result="' . $result . '"} 1', $text);
        }
        self::assertStringContainsString('poweradmin_webhook_queue_pending 1', $text);
        self::assertStringContainsString('poweradmin_webhook_queue_failed 1', $text);
        self::assertStringNotContainsString('private-', $text);
        $this->db->exec('DROP TABLE webhook_deliveries');
        self::assertStringContainsString('poweradmin_info', PrometheusTextFormat::render($collector->collect()));
    }
}
