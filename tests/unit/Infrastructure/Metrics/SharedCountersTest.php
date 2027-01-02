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

declare(strict_types=1);

namespace Poweradmin\Tests\Unit\Infrastructure\Metrics;

use PDO;
use Poweradmin\Infrastructure\Database\DatabaseSchemaService;
use PoweradminInstall\DatabaseStructureHelper;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\Auth\LoginAttemptService;
use Poweradmin\Application\Http\ClientContext;
use Poweradmin\Application\Service\Web\AuditService;
use Poweradmin\Domain\Enum\AuthMethod;
use Poweradmin\Domain\Enum\LoginFailureReason;
use Poweradmin\Infrastructure\Logger\AuditLogWriter;
use Poweradmin\Infrastructure\Repository\DbLoginAttemptRepository;
use TestHelpers\StubActor;
use Poweradmin\Infrastructure\Metrics\PrometheusTextFormat;
use Poweradmin\Infrastructure\Metrics\SharedCounters;
use TestHelpers\FakeConfiguration;

final class SharedCountersTest extends TestCase
{
    private function install(PDO $db): void
    {
        $db->exec((string)file_get_contents(dirname(__DIR__, 4) . '/sql/poweradmin-sqlite-update-to-4.7.0.sql'));
    }

    public function testFreshInstallerSchema(): void
    {
        require_once dirname(__DIR__, 4) . '/install/helpers/DatabaseStructureHelper.php';
        $db = new PDO('sqlite::memory:');
        $schema = new DatabaseSchemaService($db);
        $name = 'metrics_counters';
        $table = array_column(DatabaseStructureHelper::getDefaultTables(), null, 'table_name')[$name];
        $schema->createTable($name, $table['fields'], $table['options']);
        (new \Poweradmin\Infrastructure\Database\SeedRepository($db, 'sqlite'))->seedMetricsCounters();
        $counters = new SharedCounters($db);
        $counters->request('web', 200, 700);
        self::assertSame(1, $counters->collect()[0]['samples'][0]['value']);
        self::assertSame(700, $db->query("SELECT duration_us FROM metrics_counters WHERE metric_key = 'web:2xx'")->fetchColumn());
    }

    public function testOptInAndUpgradeWindow(): void
    {
        $db = new PDO('sqlite::memory:');
        foreach ([[], ['enabled' => true], ['counters' => true]] as $metrics) {
            self::assertNull(SharedCounters::forConfig($db, new FakeConfiguration(['metrics' => $metrics])));
        }
        $store = SharedCounters::forConfig($db, new FakeConfiguration(['metrics' => ['enabled' => true, 'counters' => true]]));
        self::assertNotNull($store);
        $store->request('web', 200, 30);
        self::assertStringContainsString('poweradmin_metrics_store_up 0', PrometheusTextFormat::render($store->collect()));
    }

    public function testSharedTotalsAreBoundedAndSurviveSchemaReapplication(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pa-metrics-');
        try {
            $db = new PDO('sqlite:' . $file);
            $this->install($db);
            $store = new SharedCounters($db, new FakeConfiguration(['database' => ['type' => 'sqlite', 'file' => $file]]));
            $store->request('api', 404, 120000);
            $replica = new SharedCounters(new PDO('sqlite:' . $file));
            $replica->request('api', 403, 30000);
            $store->request('private-domain', 200, 1);
            $store->loginFailure('private-domain');
            $store->request('api', 799, 1);
            $db->beginTransaction();
            $store->request('web', 201, 60);
            self::assertTrue($db->inTransaction());
            $db->rollBack();
            $this->install($db);
            $text = PrometheusTextFormat::render($replica->collect());
            self::assertStringContainsString('poweradmin_metrics_store_up 1', $text);
            self::assertStringContainsString('poweradmin_http_requests_total{surface="api",status_class="4xx"} 2', $text);
            self::assertStringContainsString('poweradmin_http_request_duration_seconds_total{surface="api",status_class="4xx"} 0.15', $text);
            self::assertStringContainsString('poweradmin_http_requests_total{surface="web",status_class="2xx"} 1', $text);
            self::assertStringNotContainsString('private-domain', $text);
            $db->exec("DELETE FROM metrics_counters WHERE metric_key = 'api:4xx'");
            self::assertCount(1, $store->collect());
        } finally {
            unlink($file);
        }
    }

    public function testProofReservationsRemainIndependentOfTheActualOutcome(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec((string)file_get_contents(dirname(__DIR__, 4) . '/sql/poweradmin-sqlite-db-structure.sql'));
        $config = new FakeConfiguration(['database' => ['type' => 'sqlite']]);
        $store = new SharedCounters($db);
        $service = new LoginAttemptService(new DbLoginAttemptRepository($db, $config), $config, $store);
        foreach (['mfa', 'mfa_step_up', 'reauth'] as $stage) {
            self::assertTrue($service->reserveAttempt('private-user', '127.0.0.1', $stage, 1));
            $service->recordAttempt('private-user', '127.0.0.1', true, $stage, 1);
            $metric = 'poweradmin_login_failures_total{stage="' . $stage . '"} ';
            self::assertStringContainsString($metric . '0', PrometheusTextFormat::render($store->collect()));
            self::assertTrue($service->reserveAttempt('private-user', '127.0.0.1', $stage, 1));
            $service->reportFailedProof($stage);
            self::assertStringContainsString($metric . '1', PrometheusTextFormat::render($store->collect()));
        }
    }

    public function testUnknownAndInvalidCredentialsAreCountedOnceWithoutIdentities(): void
    {
        $db = new PDO('sqlite::memory:');
        $this->install($db);
        $store = new SharedCounters($db);
        $audit = new AuditService(
            $this->createStub(AuditLogWriter::class),
            new ClientContext('127.0.0.1', 'phpunit', '', false),
            new StubActor(1, 'private-user'),
            $store
        );
        $audit->logLoginFailed(AuthMethod::SQL, LoginFailureReason::NO_SUCH_USER);
        $audit->logLoginFailedFor('private-user', AuthMethod::LDAP, LoginFailureReason::WRONG_PASSWORD);
        $audit->logLoginLockedFor('private-user', AuthMethod::SQL);
        $audit->logLoginFailed(AuthMethod::SQL, LoginFailureReason::ACCOUNT_DISABLED);
        $text = PrometheusTextFormat::render($store->collect());
        self::assertStringContainsString('poweradmin_login_failures_total{stage="password"} 2', $text);
        self::assertStringNotContainsString('private-user', $text);
        self::assertStringNotContainsString('127.0.0.1', $text);
    }

    public function testHistogramUsesInclusiveCumulativeBucketsAndAnOverflowBucket(): void
    {
        $db = new PDO('sqlite::memory:');
        $this->install($db);
        $store = new SharedCounters($db);
        foreach ([10000, 10001, 6000000] as $duration) {
            $store->request('web', 200, $duration);
        }
        $text = PrometheusTextFormat::render($store->collect());
        self::assertStringContainsString('# TYPE poweradmin_http_request_duration_seconds histogram', $text);
        foreach (['0.01' => 1, '0.025' => 2, '5' => 2, '+Inf' => 3] as $le => $count) {
            self::assertStringContainsString('poweradmin_http_request_duration_seconds_bucket{surface="web",status_class="2xx",le="' . $le . '"} ' . $count, $text);
        }
        self::assertStringContainsString('poweradmin_http_request_duration_seconds_sum{surface="web",status_class="2xx"} 6.020001', $text);
        self::assertStringContainsString('poweradmin_http_request_duration_seconds_count{surface="web",status_class="2xx"} 3', $text);
    }

    public function testARejectedUpdateIsCountedWhenTheErrorRowIsWritable(): void
    {
        $db = new PDO('sqlite::memory:');
        $this->install($db);
        $db->exec("CREATE TRIGGER reject_login BEFORE UPDATE ON metrics_counters WHEN OLD.metric_key = 'login:password' BEGIN SELECT RAISE(FAIL, 'denied'); END");
        $store = new SharedCounters($db);
        $store->loginFailure('password');
        $text = PrometheusTextFormat::render($store->collect());
        self::assertStringContainsString('poweradmin_metrics_store_errors_total 1', $text);
        self::assertStringContainsString('poweradmin_login_failures_total{stage="password"} 0', $text);
    }

    public function testBoundedContentionAndWriteProbePreserveApplicationTimeout(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pa-metrics-');
        try {
            $locker = new PDO('sqlite:' . $file);
            $this->install($locker);
            $db = new PDO('sqlite:' . $file);
            $db->exec('PRAGMA busy_timeout = 5000');
            $store = new SharedCounters($db);
            $locker->exec('BEGIN IMMEDIATE');
            $start = hrtime(true);
            $store->request('api', 401, 200);
            self::assertSame(0, $store->collect()[0]['samples'][0]['value']);
            self::assertLessThan(1000000000, hrtime(true) - $start);
            self::assertSame(5000, $db->query('PRAGMA busy_timeout')->fetchColumn());
            $locker->exec('ROLLBACK');
            self::assertSame(1, $store->collect()[0]['samples'][0]['value']);
            $db->exec('PRAGMA query_only = ON');
            self::assertSame(0, $store->collect()[0]['samples'][0]['value']);
        } finally {
            unlink($file);
        }
    }
}
