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

use Exception;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Service\Dns\SOARecordManager;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Domain\Model\Zone;
use Poweradmin\Domain\ValueObject\RecordIdentifier;
use Poweradmin\Infrastructure\Api\HttpClient;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Infrastructure\Configuration\FakeConfiguration;
use Poweradmin\Infrastructure\Service\ApiDnsBackendProvider;
use Psr\Log\NullLogger;

/**
 * Integration tests for the API DNS backend provider against a real PowerDNS instance.
 *
 * Requires a running devcontainer with PowerDNS and MariaDB.
 * Tests are skipped automatically if the services are unavailable.
 *
 * Run with: composer tests:integration
 */
class ApiDnsBackendProviderIntegrationTest extends TestCase
{
    /** Connection to the PowerDNS database, used by this test's own verification queries. */
    private ?PDO $db = null;
    /** Connection to the Poweradmin database, where the provider keeps its native zones rows. */
    private ?PDO $poweradminDb = null;
    private ?PowerdnsApiClient $client = null;
    private ?ApiDnsBackendProvider $provider = null;
    private array $createdZones = [];
    private array $createdAutoprimaries = [];

    private const PDNS_API_URL = 'http://localhost:8181';
    private const PDNS_API_KEY = 'fxiBmBFx7MITw5ECRMOr10ghlxGMvWZA';
    private const DB_HOST = '127.0.0.1';
    private const DB_PORT = '3306';
    private const DB_NAME = 'pdns';
    private const POWERADMIN_DB_NAME = 'poweradmin';
    private const ROOT_USER = 'root';
    private const ROOT_PASS = 'uberuser';
    private const DB_USER = 'pdns';
    private const DB_PASS = 'poweradmin';

    protected function setUp(): void
    {
        // Try connecting to the database
        try {
            $this->db = new PDO(
                'mysql:host=' . self::DB_HOST . ';port=' . self::DB_PORT . ';dbname=' . self::DB_NAME,
                self::DB_USER,
                self::DB_PASS,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (PDOException $e) {
            $this->markTestSkipped('MariaDB not available: ' . $e->getMessage());
        }

        // The provider writes Poweradmin-native `zones` rows and the API backend marker, so they go
        // to a scratch database: the shared poweradmin database serves the SQL-mode devcontainer app.
        try {
            $this->poweradminDb = $this->createScratchPoweradminDatabase();
        } catch (PDOException $e) {
            $this->markTestSkipped('Scratch Poweradmin database could not be set up (needs root credentials): ' . $e->getMessage());
        }

        // Try connecting to the PowerDNS API
        $ch = @curl_init(self::PDNS_API_URL . '/api/v1/servers/localhost');
        if ($ch === false) {
            $this->markTestSkipped('curl not available');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['X-API-Key: ' . self::PDNS_API_KEY],
        ]);
        $result = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($result === false || $httpCode !== 200) {
            $this->markTestSkipped('PowerDNS API not available at ' . self::PDNS_API_URL);
        }

        $httpClient = new HttpClient(self::PDNS_API_URL, self::PDNS_API_KEY);
        $this->client = new PowerdnsApiClient($httpClient, 'localhost');

        $config = new FakeConfiguration([
            'pdns_api' => [
                'url' => self::PDNS_API_URL,
                'key' => self::PDNS_API_KEY,
                'server_name' => 'localhost',
                'backend' => 'api',
            ],
            'database' => [
                'pdns_db_name' => '',
            ],
        ]);

        $this->provider = new ApiDnsBackendProvider($this->client, $this->poweradminDb, $config, new NullLogger());
    }

    /**
     * Record identifiers are encoded RecordIdentifier strings on the API backend,
     * not auto-increment integers, so assert the contract rather than the type.
     */
    private function assertRecordId(mixed $recordId, string $message = 'record id'): void
    {
        $this->assertNotNull($recordId, $message);
        $this->assertTrue(
            is_int($recordId) || (is_string($recordId) && $recordId !== ''),
            // var_export() carries the API response into the message, which taint
            // analysis follows to an HTML sink. The type is the point here anyway.
            $message . ': expected a non-empty int|string identifier, got ' . get_debug_type($recordId)
        );
    }

    private function createScratchPoweradminDatabase(): PDO
    {
        $root = new PDO(
            'mysql:host=' . self::DB_HOST . ';port=' . self::DB_PORT,
            self::ROOT_USER,
            self::ROOT_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $root->exec('DROP DATABASE IF EXISTS ' . self::scratchDb());
        $root->exec('CREATE DATABASE ' . self::scratchDb());
        try {
            foreach (['zones', 'zones_groups', 'api_key_zones', 'app_settings'] as $table) {
                $root->exec('CREATE TABLE ' . self::scratchDb() . ".$table LIKE " . self::POWERADMIN_DB_NAME . ".$table");
            }

            return new PDO(
                'mysql:host=' . self::DB_HOST . ';port=' . self::DB_PORT . ';dbname=' . self::scratchDb(),
                self::ROOT_USER,
                self::ROOT_PASS,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (PDOException $e) {
            $root->exec('DROP DATABASE IF EXISTS ' . self::scratchDb());
            throw $e;
        }
    }

    /** Per-process name, so parallel suite runs do not drop each other's scratch data. */
    private static function scratchDb(): string
    {
        return 'poweradmin_it_api_provider_' . getmypid();
    }

    protected function tearDown(): void
    {
        // Clean up any zones created during tests
        foreach ($this->createdZones as $zoneName) {
            try {
                $apiName = str_ends_with($zoneName, '.') ? $zoneName : $zoneName . '.';
                $this->client?->deleteZone(new Zone($apiName));
            } catch (Exception $e) {
                // Ignore cleanup errors
            }
        }

        // The provider also writes a Poweradmin-native zones row, which deleting the
        // PowerDNS zone leaves behind.
        foreach ($this->createdZones as $zoneName) {
            try {
                $stmt = $this->poweradminDb?->prepare("DELETE FROM zones WHERE zone_name = :name");
                $stmt?->bindValue(':name', rtrim($zoneName, '.'));
                $stmt?->execute();
            } catch (Exception $e) {
                // Ignore cleanup errors
            }
        }

        // Clean up any autoprimaries created during tests
        foreach ($this->createdAutoprimaries as [$ip, $ns]) {
            try {
                $this->provider?->deleteSupermaster($ip, $ns);
            } catch (Exception $e) {
                // Ignore cleanup errors
            }
        }

        if ($this->poweradminDb !== null) {
            try {
                $this->poweradminDb->exec('DROP DATABASE IF EXISTS ' . self::scratchDb());
            } catch (Exception $e) {
                // Ignore cleanup errors
            }
        }

        $this->db = null;
        $this->client = null;
        $this->provider = null;
        $this->poweradminDb = null;
    }

    private function uniqueZoneName(): string
    {
        return 'integration-test-' . uniqid() . '.example.com';
    }

    /**
     * Poll the DB until a specific record appears, using exponential backoff.
     * Returns the matching row or null on timeout.
     */
    /**
     * Resolve the PowerDNS domains.id for a zone.
     *
     * createZone() returns the Poweradmin-native zones.id on the API backend,
     * which is unrelated to the PowerDNS row id, so verification queries against
     * the PowerDNS tables have to look the zone up by name.
     */
    private function pdnsDomainId(string $zone): ?int
    {
        $stmt = $this->db->prepare("SELECT id FROM domains WHERE name = :name");
        $stmt->bindValue(':name', $zone);
        $stmt->execute();
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int)$id;
    }

    private function waitForDbRecord(string $zone, string $name, string $type, string $content, int $timeoutMs = 10000): ?array
    {
        $domainId = $this->pdnsDomainId($zone);
        $sleepUs = 50000; // 50ms initial
        $elapsedUs = 0;
        $limitUs = $timeoutMs * 1000;

        while ($elapsedUs < $limitUs) {
            $stmt = $this->db->prepare("SELECT id, name, content, ttl, prio, disabled FROM records WHERE domain_id = :did AND name = :name AND type = :type AND content = :content");
            $stmt->bindValue(':did', $domainId, PDO::PARAM_INT);
            $stmt->bindValue(':name', $name, PDO::PARAM_STR);
            $stmt->bindValue(':type', $type, PDO::PARAM_STR);
            $stmt->bindValue(':content', $content, PDO::PARAM_STR);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row !== false) {
                return $row;
            }

            usleep($sleepUs);
            $elapsedUs += $sleepUs;
            $sleepUs = min($sleepUs * 2, 500000);
        }

        return null;
    }

    /**
     * Poll the DB until the expected number of records of the given type appear.
     * Returns the content values array.
     */
    private function waitForDbRecordCount(string $zone, string $name, string $type, int $expectedCount, int $timeoutMs = 10000): array
    {
        $domainId = $this->pdnsDomainId($zone);
        $sleepUs = 50000;
        $elapsedUs = 0;
        $limitUs = $timeoutMs * 1000;
        $records = [];

        while ($elapsedUs < $limitUs) {
            $stmt = $this->db->prepare("SELECT content FROM records WHERE domain_id = :did AND name = :name AND type = :type ORDER BY content");
            $stmt->bindValue(':did', $domainId, PDO::PARAM_INT);
            $stmt->bindValue(':name', $name, PDO::PARAM_STR);
            $stmt->bindValue(':type', $type, PDO::PARAM_STR);
            $stmt->execute();
            $records = $stmt->fetchAll(PDO::FETCH_COLUMN);

            if (count($records) === $expectedCount) {
                return $records;
            }

            usleep($sleepUs);
            $elapsedUs += $sleepUs;
            $sleepUs = min($sleepUs * 2, 500000);
        }

        return $records;
    }

    /**
     * Poll the DB until a record with given criteria is absent.
     */
    private function waitForDbRecordAbsent(string $zone, string $name, string $type, string $content, int $timeoutMs = 10000): bool
    {
        $domainId = $this->pdnsDomainId($zone);
        $sleepUs = 50000;
        $elapsedUs = 0;
        $limitUs = $timeoutMs * 1000;

        while ($elapsedUs < $limitUs) {
            $stmt = $this->db->prepare("SELECT id FROM records WHERE domain_id = :did AND name = :name AND type = :type AND content = :content");
            $stmt->bindValue(':did', $domainId, PDO::PARAM_INT);
            $stmt->bindValue(':name', $name, PDO::PARAM_STR);
            $stmt->bindValue(':type', $type, PDO::PARAM_STR);
            $stmt->bindValue(':content', $content, PDO::PARAM_STR);
            $stmt->execute();

            if ($stmt->fetch() === false) {
                return true;
            }

            usleep($sleepUs);
            $elapsedUs += $sleepUs;
            $sleepUs = min($sleepUs * 2, 500000);
        }

        return false;
    }

    // ---------------------------------------------------------------
    // Zone lifecycle tests
    // ---------------------------------------------------------------

    public function testCreateNativeZone(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');

        $this->assertIsInt($domainId);
        $this->assertGreaterThan(0, $domainId);

        // Verify zone exists in database
        $stmt = $this->db->prepare("SELECT name, type FROM domains WHERE name = :name");
        $stmt->bindValue(':name', $zone);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse($row);
        $this->assertEquals($zone, $row['name']);
        $this->assertEquals('NATIVE', $row['type']);

        // Verify zone exists in API
        $apiZone = $this->client->getZone($zone . '.');
        $this->assertNotNull($apiZone);
        $this->assertEquals($zone . '.', $apiZone['name']);
    }

    /**
     * createZone() inserts the zones row with a NULL domain_id and backfills it to the row's
     * own id. Committed apart, an interrupted request stranded the row at a domain_id no
     * canonical read resolves, and nothing repaired it.
     */
    public function testCreatedZonesRowCarriesItsOwnIdAsDomainId(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $zonesId = $this->provider->createZone($zone, 'NATIVE');

        $stmt = $this->poweradminDb->prepare("SELECT id, domain_id FROM zones WHERE zone_name = :name");
        $stmt->bindValue(':name', $zone);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse($row, 'no zones row was written');
        $this->assertNotNull($row['domain_id'], 'domain_id was left NULL');
        $this->assertSame((int)$row['id'], (int)$row['domain_id'], 'domain_id was not backfilled to the row id');
        $this->assertNotSame(0, (int)$row['domain_id'], 'domain_id was left at 0');
        $this->assertSame($zonesId, (int)$row['id']);
    }

    public function testCreateZoneLeavesNoOpenTransactionOnTheRealConnection(): void
    {
        // MySQL commits differently from SQLite, so the guard is worth pinning here too.
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $this->assertFalse($this->poweradminDb->inTransaction(), 'a transaction was already open');
        $this->provider->createZone($zone, 'NATIVE');
        $this->assertFalse($this->poweradminDb->inTransaction(), 'createZone left a transaction open');
    }

    public function testCreateZoneDoesNotCommitACallersTransaction(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $this->poweradminDb->beginTransaction();
        $this->provider->createZone($zone, 'NATIVE');

        $this->assertTrue($this->poweradminDb->inTransaction(), 'the caller lost its transaction');
        $this->poweradminDb->commit();
    }

    public function testCreateSlaveZone(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'SLAVE', '192.168.1.1');

        $this->assertIsInt($domainId);
        $this->assertGreaterThan(0, $domainId);

        // Verify in API
        $apiZone = $this->client->getZone($zone . '.');
        $this->assertNotNull($apiZone);
        $this->assertEquals('Slave', $apiZone['kind']);
    }

    public function testDeleteZone(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($domainId);

        $result = $this->provider->deleteZone($domainId, $zone);
        $this->assertTrue($result);

        // Verify gone from API
        $apiZone = $this->client->getZone($zone . '.');
        $this->assertNull($apiZone);

        // Remove from cleanup list since already deleted
        $this->createdZones = array_diff($this->createdZones, [$zone]);
    }

    public function testUpdateZoneType(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($domainId);

        $result = $this->provider->updateZoneType($domainId, 'MASTER');
        $this->assertTrue($result);

        // Verify via API
        $apiZone = $this->client->getZone($zone . '.');
        $this->assertNotNull($apiZone);
        $this->assertEquals('Master', $apiZone['kind']);
    }

    public function testUpdateZoneMaster(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'SLAVE', '10.0.0.1');
        $this->assertIsInt($domainId);

        $result = $this->provider->updateZoneMaster($domainId, '10.0.0.2');
        $this->assertTrue($result);

        // Verify via API
        $apiZone = $this->client->getZone($zone . '.');
        $this->assertNotNull($apiZone);
        $this->assertContains('10.0.0.2', $apiZone['masters']);
    }

    // ---------------------------------------------------------------
    // Record lifecycle tests
    // ---------------------------------------------------------------

    public function testAddARecord(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($domainId);

        $result = $this->provider->addRecord($domainId, "www.$zone", 'A', '192.0.2.1', 3600, 0);
        $this->assertTrue($result);

        // Poll DB until record appears
        $row = $this->waitForDbRecord($zone, "www.$zone", 'A', '192.0.2.1');
        $this->assertNotNull($row, 'A record should appear in DB');
        $this->assertEquals(3600, (int)$row['ttl']);
    }

    public function testAddMxRecord(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($domainId);

        $result = $this->provider->addRecord($domainId, $zone, 'MX', "mail.$zone.", 3600, 10);
        $this->assertTrue($result);

        // Verify the API stored content with priority prepended
        $apiZone = $this->client->getZone($zone . '.');
        $this->assertNotNull($apiZone);

        $mxFound = false;
        foreach ($apiZone['rrsets'] ?? [] as $rrset) {
            if ($rrset['type'] === 'MX') {
                foreach ($rrset['records'] as $record) {
                    if (str_contains($record['content'], "mail.$zone.")) {
                        $this->assertStringStartsWith('10 ', $record['content']);
                        $mxFound = true;
                    }
                }
            }
        }
        $this->assertTrue($mxFound, 'MX record not found in zone');
    }

    public function testAddMxRecordWithZeroPriority(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($domainId);

        $result = $this->provider->addRecord($domainId, $zone, 'MX', "mail.$zone.", 3600, 0);
        $this->assertTrue($result);

        $apiZone = $this->client->getZone($zone . '.');
        $mxFound = false;
        foreach ($apiZone['rrsets'] ?? [] as $rrset) {
            if ($rrset['type'] === 'MX') {
                foreach ($rrset['records'] as $record) {
                    if (str_contains($record['content'], "mail.$zone.")) {
                        $this->assertStringStartsWith('0 ', $record['content']);
                        $mxFound = true;
                    }
                }
            }
        }
        $this->assertTrue($mxFound, 'MX record with priority 0 not found');
    }

    public function testAddRecordGetId(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($domainId);

        $recordId = $this->provider->addRecordGetId($domainId, "test.$zone", 'A', '192.0.2.2', 300, 0);
        $this->assertRecordId($recordId);
        $this->assertGreaterThan(0, $recordId);

        // Verify the returned ID points to the correct record
        $row = $this->waitForDbRecord($zone, "test.$zone", 'A', '192.0.2.2');

        $this->assertNotNull($row, 'record created via addRecordGetId should appear in DB');
        $this->assertEquals("test.$zone", $row['name']);
        $this->assertEquals('192.0.2.2', $row['content']);
    }

    public function testCreateRecordAtomic(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($domainId);

        // Create a normal (enabled) record
        $recordId = $this->provider->createRecordAtomic($domainId, "atomic.$zone", 'A', '192.0.2.10', 3600, 0);
        $this->assertRecordId($recordId);
        $this->assertGreaterThan(0, $recordId);

        // Verify via database
        $row = $this->waitForDbRecord($zone, "atomic.$zone", 'A', '192.0.2.10');

        $this->assertNotNull($row, 'record created via createRecordAtomic should appear in DB');
        $this->assertEquals("atomic.$zone", $row['name']);
        $this->assertEquals('192.0.2.10', $row['content']);
        $this->assertEquals(0, (int)$row['disabled']);

        // Create a disabled record
        $disabledId = $this->provider->createRecordAtomic($domainId, "disabled.$zone", 'A', '192.0.2.11', 3600, 0, 1);
        $this->assertRecordId($disabledId);
        $this->assertGreaterThan(0, $disabledId);

        // Verify disabled state via API (editRecord patches API, not local DB directly)
        $apiZone = $this->client->getZone($zone . '.');
        $disabledFound = false;
        foreach ($apiZone['rrsets'] ?? [] as $rrset) {
            if ($rrset['type'] === 'A' && $rrset['name'] === "disabled.$zone.") {
                foreach ($rrset['records'] as $record) {
                    if ($record['content'] === '192.0.2.11') {
                        $this->assertTrue($record['disabled'], 'Record should be disabled');
                        $disabledFound = true;
                    }
                }
            }
        }
        $this->assertTrue($disabledFound, 'Disabled record not found in API response');
    }

    public function testAddMultipleRecordsSameRRset(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($domainId);

        // Add two A records for the same name
        $result1 = $this->provider->addRecord($domainId, "multi.$zone", 'A', '192.0.2.1', 3600, 0);
        $this->assertTrue($result1);

        $result2 = $this->provider->addRecord($domainId, "multi.$zone", 'A', '192.0.2.2', 3600, 0);
        $this->assertTrue($result2);

        // Poll DB until both records appear
        $records = $this->waitForDbRecordCount($zone, "multi.$zone", 'A', 2);

        $this->assertCount(2, $records);
        $this->assertContains('192.0.2.1', $records);
        $this->assertContains('192.0.2.2', $records);
    }

    public function testEditRecord(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($domainId);

        // Add record
        $recordId = $this->provider->addRecordGetId($domainId, "edit.$zone", 'A', '192.0.2.1', 3600, 0);
        $this->assertRecordId($recordId);

        // Edit it
        $result = $this->provider->editRecord($recordId, "edit.$zone", 'A', '192.0.2.99', 7200, 0, 0);
        $this->assertTrue($result);

        // Poll DB until edited record appears (REPLACE creates new record IDs)
        $row = $this->waitForDbRecord($zone, "edit.$zone", 'A', '192.0.2.99');
        $this->assertNotNull($row, 'Edited A record should appear in DB');
        $this->assertEquals(7200, (int)$row['ttl']);
    }

    public function testDeleteRecord(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($domainId);

        // Add record
        $recordId = $this->provider->addRecordGetId($domainId, "del.$zone", 'A', '192.0.2.1', 3600, 0);
        $this->assertRecordId($recordId);

        // Delete it
        $result = $this->provider->deleteRecord($recordId);
        $this->assertTrue($result);

        // Poll DB until record disappears
        $this->assertTrue(
            $this->waitForDbRecordAbsent($zone, "del.$zone", 'A', '192.0.2.1'),
            'Deleted record should disappear from DB'
        );
    }

    public function testDeleteOneRecordFromRRset(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($domainId);

        // Add two records to the same RRset
        $firstRecordId = $this->provider->addRecordGetId($domainId, "rrset.$zone", 'A', '192.0.2.1', 3600, 0);
        $this->provider->addRecordGetId($domainId, "rrset.$zone", 'A', '192.0.2.2', 3600, 0);

        $row = $this->waitForDbRecord($zone, "rrset.$zone", 'A', '192.0.2.1');
        $this->assertNotNull($row, 'First A record should exist in DB');

        // Delete first, second should remain. The API backend keys records by an
        // encoded identifier, not the PowerDNS row id, so delete by what the
        // provider handed back rather than by records.id.
        $result = $this->provider->deleteRecord($firstRecordId);
        $this->assertTrue($result);

        // Poll DB until only one record remains
        $records = $this->waitForDbRecordCount($zone, "rrset.$zone", 'A', 1);

        $this->assertCount(1, $records);
        $this->assertEquals('192.0.2.2', $records[0]);
    }

    // ---------------------------------------------------------------
    // Full lifecycle test
    // ---------------------------------------------------------------

    public function testFullZoneLifecycle(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        // 1. Create zone
        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($domainId, 'Zone creation should return domain ID');

        // 2. Add A record
        $aRecordId = $this->provider->addRecordGetId($domainId, "www.$zone", 'A', '198.51.100.1', 3600, 0);
        $this->assertRecordId($aRecordId, 'A record should be created and ID returned');

        // 3. Add AAAA record
        $this->assertTrue(
            $this->provider->addRecord($domainId, "www.$zone", 'AAAA', '2001:db8::1', 3600, 0),
            'AAAA record should be added successfully'
        );

        // 4. Add CNAME
        $cnameRecordId = $this->provider->addRecordGetId($domainId, "alias.$zone", 'CNAME', "www.$zone.", 3600, 0);
        $this->assertRecordId($cnameRecordId, 'CNAME record should be added successfully');

        // 5. Edit A record, addressing it by the identifier the provider issued
        $row = $this->waitForDbRecord($zone, "www.$zone", 'A', '198.51.100.1');
        $this->assertNotNull($row, 'A record should exist before edit');

        $this->assertTrue(
            $this->provider->editRecord($aRecordId, "www.$zone", 'A', '198.51.100.2', 7200, 0, 0),
            'A record should be edited successfully'
        );

        // Verify edit - poll by content since REPLACE creates new record IDs
        $editedRow = $this->waitForDbRecord($zone, "www.$zone", 'A', '198.51.100.2');
        $this->assertNotNull($editedRow, 'Edited A record should appear in DB');
        $this->assertEquals(7200, (int)$editedRow['ttl']);

        // 6. Delete CNAME - PowerDNS stores CNAME content without trailing dot in DB
        $cnameRow = $this->waitForDbRecord($zone, "alias.$zone", 'CNAME', "www.$zone");
        $this->assertNotNull($cnameRow, 'CNAME record should exist');

        $this->assertTrue(
            $this->provider->deleteRecord($cnameRecordId),
            'CNAME record should be deleted'
        );

        // 7. Verify remaining records - poll until CNAME is gone
        $this->assertTrue(
            $this->waitForDbRecordAbsent($zone, "alias.$zone", 'CNAME', "www.$zone"),
            'CNAME should be gone from DB'
        );

        $stmt = $this->db->prepare("SELECT type, content FROM records WHERE domain_id = :did AND type IN ('A', 'AAAA', 'CNAME') ORDER BY type");
        $stmt->bindValue(':did', $this->pdnsDomainId($zone), PDO::PARAM_INT);
        $stmt->execute();
        $remaining = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $types = array_column($remaining, 'type');
        $this->assertContains('A', $types);
        $this->assertContains('AAAA', $types);
        $this->assertNotContains('CNAME', $types);

        // 8. Delete zone
        $this->assertTrue(
            $this->provider->deleteZone($domainId, $zone),
            'Zone should be deleted'
        );

        $apiZone = $this->client->getZone($zone . '.');
        $this->assertNull($apiZone, 'Zone should be gone from API');

        $this->createdZones = array_diff($this->createdZones, [$zone]);
    }

    // ---------------------------------------------------------------
    // SOA serial (no-op in API mode)
    // ---------------------------------------------------------------

    public function testUpdateSOASerialIsNoOp(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($domainId);

        // Should always return true without doing anything
        $this->assertTrue($this->provider->updateSOASerial($domainId));
    }

    // ---------------------------------------------------------------
    // Zone read operations
    // ---------------------------------------------------------------

    public function testGetZonesReturnsAllZones(): void
    {
        $zone1 = $this->uniqueZoneName();
        $zone2 = $this->uniqueZoneName();
        $this->createdZones[] = $zone1;
        $this->createdZones[] = $zone2;

        $this->provider->createZone($zone1, 'NATIVE');
        $this->provider->createZone($zone2, 'MASTER');

        $zones = $this->provider->getZones();

        $this->assertIsArray($zones);
        $names = array_column($zones, 'name');
        $this->assertContains($zone1, $names);
        $this->assertContains($zone2, $names);

        // Check structure
        $found = null;
        foreach ($zones as $z) {
            if ($z['name'] === $zone1) {
                $found = $z;
                break;
            }
        }
        $this->assertNotNull($found);
        $this->assertArrayHasKey('id', $found);
        $this->assertArrayHasKey('type', $found);
        $this->assertArrayHasKey('dnssec', $found);
        $this->assertEquals('NATIVE', $found['type']);
    }

    public function testGetZoneByName(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');

        $result = $this->provider->getZoneByName($zone);

        $this->assertNotNull($result);
        $this->assertEquals($zone, $result['name']);
        $this->assertEquals('NATIVE', $result['type']);
        $this->assertEquals($domainId, $result['id']);
        $this->assertArrayHasKey('dnssec', $result);
    }

    public function testGetZoneByNameNotFound(): void
    {
        $result = $this->provider->getZoneByName('nonexistent-zone-' . uniqid() . '.example.com');
        $this->assertNull($result);
    }

    // ---------------------------------------------------------------
    // Record read operations
    // ---------------------------------------------------------------

    public function testGetZoneRecords(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');

        $this->provider->addRecord($domainId, "www.$zone", 'A', '192.0.2.1', 3600, 0);
        $this->provider->addRecord($domainId, $zone, 'MX', "mail.$zone.", 3600, 10);

        $records = $this->provider->getZoneRecords($domainId, $zone);

        $this->assertIsArray($records);
        // Should have at least SOA + NS + A + MX
        $this->assertGreaterThanOrEqual(3, count($records));

        $types = array_column($records, 'type');
        $this->assertContains('A', $types);
        $this->assertContains('MX', $types);

        // Check structure
        foreach ($records as $record) {
            $this->assertArrayHasKey('id', $record);
            $this->assertArrayHasKey('domain_id', $record);
            $this->assertArrayHasKey('name', $record);
            $this->assertArrayHasKey('type', $record);
            $this->assertArrayHasKey('content', $record);
            $this->assertArrayHasKey('ttl', $record);
            $this->assertArrayHasKey('prio', $record);
            $this->assertArrayHasKey('disabled', $record);
        }

        // MX record should have priority extracted
        foreach ($records as $record) {
            if ($record['type'] === 'MX') {
                $this->assertEquals(10, $record['prio']);
                // Content should NOT contain the priority prefix
                $this->assertStringStartsNotWith('10 ', $record['content']);
                break;
            }
        }
    }

    public function testGetZoneRecordsStripsTrailingDots(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->provider->addRecord($domainId, "alias.$zone", 'CNAME', "www.$zone.", 3600, 0);

        $records = $this->provider->getZoneRecords($domainId, $zone);

        $cnameRecords = array_filter($records, fn($r) => $r['type'] === 'CNAME');
        $this->assertNotEmpty($cnameRecords);

        $cname = array_values($cnameRecords)[0];
        // Trailing dot should be stripped from CNAME content
        $this->assertStringEndsNotWith('.', $cname['content']);
    }

    public function testRootTargetsAreReadBackAndCanBeEditedAndDeleted(): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertRecordId($this->provider->addRecordGetId($domainId, $zone, 'MX', '.', 3600, 0));
        $this->assertRecordId($this->provider->addRecordGetId($domainId, "_sip._tcp.$zone", 'SRV', '0 0 .', 3600, 0));

        $stored = $this->storedByType($domainId, $zone);
        $this->assertSame('.', $stored['MX']['content']);
        $this->assertSame('0 0 .', $stored['SRV']['content']);
        $this->assertTrue($this->provider->recordExists($domainId, $zone, 'MX', '.'));

        // Pages opened before an upgrade still hold an id made from the emptied content
        $oldId = RecordIdentifier::encode($zone, $zone, 'MX', '', 0);
        $this->assertTrue($this->provider->editRecord($oldId, $zone, 'MX', '.', 7200, 0, 0));
        $stored = $this->storedByType($domainId, $zone);
        $this->assertSame('.', $stored['MX']['content']);
        $this->assertSame(7200, $stored['MX']['ttl']);

        $this->assertTrue($this->provider->deleteRecord($stored['MX']['id']));
        $this->assertTrue($this->provider->deleteRecord($stored['SRV']['id']));
        $this->assertArrayNotHasKey('MX', $this->storedByType($domainId, $zone));
        $this->assertArrayNotHasKey('SRV', $this->storedByType($domainId, $zone));
    }

    /** @return array<string, array<string, mixed>> */
    private function storedByType(int $domainId, string $zone): array
    {
        return array_column($this->provider->getZoneRecords($domainId, $zone), null, 'type');
    }

    // ---------------------------------------------------------------
    // Search operations
    // ---------------------------------------------------------------

    public function testSearchDnsDataFindsZones(): void
    {
        $zone = 'apisearch-' . uniqid() . '.example.com';
        $this->createdZones[] = $zone;

        $this->provider->createZone($zone, 'NATIVE');

        $results = $this->provider->searchDnsData('apisearch', 'zone');

        $this->assertArrayHasKey('zones', $results);
        $this->assertArrayHasKey('records', $results);

        $names = array_column($results['zones'], 'name');
        $this->assertContains($zone, $names);
    }

    public function testSearchDnsDataFindsRecords(): void
    {
        $zone = 'apisrchrc-' . uniqid() . '.example.com';
        $this->createdZones[] = $zone;

        $domainId = $this->provider->createZone($zone, 'NATIVE');
        $this->provider->addRecord($domainId, "findme.$zone", 'A', '192.0.2.99', 3600, 0);

        $results = $this->provider->searchDnsData('findme', 'record');

        $this->assertArrayHasKey('records', $results);

        $names = array_column($results['records'], 'name');
        $this->assertContains("findme.$zone", $names);
    }

    // ---------------------------------------------------------------
    // Capability check
    // ---------------------------------------------------------------

    public function testIsApiBackend(): void
    {
        $this->assertTrue($this->provider->isApiBackend());
    }

    // ---------------------------------------------------------------
    // Autoprimary (supermaster) tests
    // ---------------------------------------------------------------

    public function testAutoprimaryCrud(): void
    {
        $ip = '10.99.99.' . rand(1, 254);
        $ns = 'ns-inttest-' . uniqid() . '.example.com';
        $this->createdAutoprimaries[] = [$ip, $ns];

        // Add
        $this->assertTrue($this->provider->addSupermaster($ip, $ns, 'testaccount'));

        // List
        $list = $this->provider->getSupermasters();
        $found = false;
        foreach ($list as $entry) {
            if ($entry['master_ip'] === $ip && $entry['ns_name'] === $ns) {
                $this->assertEquals('testaccount', $entry['account']);
                $found = true;
            }
        }
        $this->assertTrue($found, 'Added autoprimary should appear in list');

        // Delete
        $this->assertTrue($this->provider->deleteSupermaster($ip, $ns));

        // Verify gone
        $list = $this->provider->getSupermasters();
        foreach ($list as $entry) {
            $this->assertFalse(
                $entry['master_ip'] === $ip && $entry['ns_name'] === $ns,
                'Deleted autoprimary should not appear in list'
            );
        }
    }

    public function testUpdateSupermasterChangesIp(): void
    {
        $oldIp = '10.88.88.' . rand(1, 254);
        $newIp = '10.88.88.' . rand(1, 254);
        while ($newIp === $oldIp) {
            $newIp = '10.88.88.' . rand(1, 254);
        }
        $ns = 'ns-update-' . uniqid() . '.example.com';
        $this->createdAutoprimaries[] = [$oldIp, $ns];

        $this->assertTrue($this->provider->addSupermaster($oldIp, $ns, 'acct'));

        $this->assertTrue($this->provider->updateSupermaster($oldIp, $ns, $newIp, $ns, 'acct'));
        // Track new entry for cleanup (old was deleted by update)
        $this->createdAutoprimaries[] = [$newIp, $ns];

        // Old should be gone, new should exist
        $list = $this->provider->getSupermasters();
        $foundOld = false;
        $foundNew = false;
        foreach ($list as $entry) {
            if ($entry['master_ip'] === $oldIp && $entry['ns_name'] === $ns) {
                $foundOld = true;
            }
            if ($entry['master_ip'] === $newIp && $entry['ns_name'] === $ns) {
                $foundNew = true;
            }
        }
        $this->assertFalse($foundOld, 'Old autoprimary should be removed');
        $this->assertTrue($foundNew, 'New autoprimary should exist');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function soaEditApiModes(): array
    {
        return ['OFF' => ['OFF'], 'DEFAULT' => ['DEFAULT'], 'INCREASE' => ['INCREASE'], 'EPOCH' => ['EPOCH']];
    }

    private function soaManager(): SOARecordManager
    {
        $config = $this->createMock(ConfigurationManager::class);
        $config->method('get')->willReturnCallback(fn($group, $key, $default = null) => $default);

        return new SOARecordManager($this->poweradminDb, $config, $this->provider);
    }

    /**
     * A save that sent PowerDNS no RRset (no-op save, zone comment) has to move the
     * serial itself, whatever SOA-EDIT-API says, and report only a real move.
     */
    #[DataProvider('soaEditApiModes')]
    public function testUpdateSoaSerialMovesTheSerialWhenNoRrsetWasWritten(string $mode): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;
        $zoneId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($zoneId);
        $this->assertTrue($this->provider->setZoneSerialPolicy($zoneId, $zone, ['soa_edit_api' => $mode]));
        $manager = $this->soaManager();
        $before = (int)SOARecordManager::getSOASerial($this->provider->getSOARecord($zoneId));
        // EPOCH stamps the clock, so the stored serial has to be behind it
        sleep($mode === 'EPOCH' ? 2 : 0);

        $moved = $manager->updateSOASerial($zoneId, false);

        $after = (int)SOARecordManager::getSOASerial($this->provider->getSOARecord($zoneId));
        $this->assertTrue($moved, "SOA-EDIT-API $mode: the serial must move");
        $this->assertNotSame($before, $after);
    }

    #[DataProvider('soaEditApiModes')]
    public function testUpdateSoaSerialAfterAnRrsetWriteMovesTheSerialExactlyOnce(string $mode): void
    {
        $zone = $this->uniqueZoneName();
        $this->createdZones[] = $zone;
        $zoneId = $this->provider->createZone($zone, 'NATIVE');
        $this->assertIsInt($zoneId);
        $this->assertTrue($this->provider->setZoneSerialPolicy($zoneId, $zone, ['soa_edit_api' => $mode]));
        $manager = $this->soaManager();
        $before = (int)SOARecordManager::getSOASerial($this->provider->getSOARecord($zoneId));
        sleep($mode === 'EPOCH' ? 2 : 0);

        $this->assertTrue($this->provider->addRecord($zoneId, 'www.' . $zone, 'A', '192.0.2.1', 300, 0));
        $this->assertTrue($manager->updateSOASerial($zoneId));

        $after = (int)SOARecordManager::getSOASerial($this->provider->getSOARecord($zoneId));
        // EPOCH rewrites a date-style serial to the clock, which is numerically lower
        $this->assertNotSame($before, $after, "SOA-EDIT-API $mode: the serial must have moved");
        if ($mode === 'INCREASE') {
            $this->assertSame($before + 1, $after, 'PowerDNS bumped once for the write, Poweradmin added nothing');
        }
    }
}
