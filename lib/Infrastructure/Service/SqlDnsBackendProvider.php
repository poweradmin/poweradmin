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

namespace Poweradmin\Infrastructure\Service;

use Poweradmin\Infrastructure\Database\PdoTransaction;
use Poweradmin\Domain\Port\TransactionInterface;
use PDO;
use PDOException;
use Poweradmin\Domain\Model\MetadataDefinitions;
use Poweradmin\Domain\Model\RecordType;
use Poweradmin\Domain\Model\ZoneType;
use Poweradmin\Domain\Port\DnsBackendProviderInterface;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Database\DbCompat;
use Poweradmin\Domain\Database\PdnsTable;
use Poweradmin\Domain\Database\TableNameService;
use Poweradmin\Infrastructure\Database\SharedZoneIds;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * DnsBackendProviderInterface over direct SQL on the PowerDNS tables.
 *
 * Performs DNS data operations directly against the PowerDNS database tables.
 * This is the default backend and preserves the existing behavior.
 */
final class SqlDnsBackendProvider implements DnsBackendProviderInterface
{
    private PDO $db;
    private TransactionInterface $transaction;
    private TableNameService $tableNameService;
    private LoggerInterface $logger;

    public function __construct(
        PDO $db,
        ConfigurationInterface $config,
        ?LoggerInterface $logger = null,
        ?TransactionInterface $transaction = null,
        private readonly ?PowerdnsApiClient $apiClient = null
    ) {
        // Ownership is decided through the port: on SQLite a transaction can be
        // open without PDO knowing, and opening a second one then fails.
        $this->transaction = $transaction ?? new PdoTransaction($db);
        $this->db = $db;
        $this->tableNameService = new TableNameService($config);
        $this->logger = $logger ?? new NullLogger();
    }

    // ---------------------------------------------------------------
    // Zone operations
    // ---------------------------------------------------------------

    public function createZone(string $domain, string $type, string $slaveMaster = ''): int
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        // One statement, so a failure cannot leave a row without its primary
        $master = ZoneType::replicatesFromPrimary($type) && $slaveMaster !== '' ? $slaveMaster : null;
        $stmt = $this->db->prepare("INSERT INTO $domainsTable (name, type, master) VALUES (:domain, :type, :master)");
        $stmt->bindValue(':domain', $domain, PDO::PARAM_STR);
        $stmt->bindValue(':type', $type, PDO::PARAM_STR);
        $stmt->bindValue(':master', $master, $master === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->execute();

        // Pass the Postgres sequence name explicitly; MySQL/SQLite ignore it.
        return (int)$this->db->lastInsertId('domains_id_seq');
    }

    public function deleteZone(int $domainId, string $zoneName): bool
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $domainmetadataTable = $this->tableNameService->getTable(PdnsTable::DOMAINMETADATA);
        $cryptokeysTable = $this->tableNameService->getTable(PdnsTable::CRYPTOKEYS);
        $commentsTable = $this->tableNameService->getTable(PdnsTable::COMMENTS);

        // Callers run this before opening their own transaction, so wrapping the
        // dependent deletes here makes the backend cleanup atomic: a mid-sequence
        // failure rolls back instead of leaving a half-deleted zone.
        $this->transaction->begin();

        try {
            // A later zone can be given this id again (SQLite reuses the highest rowid), and a scope left on it would cover that zone
            SharedZoneIds::pointApiKeyScopesAtNoZone($this->db, $domainId);
            $this->releaseCatalogMembers($domainId);
            foreach (
                [
                    "DELETE FROM record_comment_links WHERE comment_id IN (SELECT id FROM $commentsTable WHERE domain_id = :id)",
                    "DELETE FROM $commentsTable WHERE domain_id = :id",
                    "DELETE FROM $recordsTable WHERE domain_id = :id",
                    "DELETE FROM $domainmetadataTable WHERE domain_id = :id",
                    "DELETE FROM $cryptokeysTable WHERE domain_id = :id",
                    "DELETE FROM $domainsTable WHERE id = :id",
                ] as $query
            ) {
                $stmt = $this->db->prepare($query);
                $stmt->execute([':id' => $domainId]);
            }

            $this->transaction->commit();
            return true;
        } catch (\Throwable $e) {
            $this->transaction->rollBack();
            return false;
        }
    }

    public function updateZoneType(int $domainId, string $type): bool
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        // Read before the UPDATE, which changes the kind this depends on
        $producerName = strtoupper($type) !== ZoneType::PRODUCER ? $this->producerName($domainId) : null;

        $params = [':type' => $type, ':id' => $domainId];
        $masterClause = '';

        if (!ZoneType::replicatesFromPrimary($type)) {
            $masterClause = ', master = :master';
            $params[':master'] = '';
        }

        $stmt = $this->db->prepare("UPDATE $domainsTable SET type = :type{$masterClause} WHERE id = :id");
        $updated = $stmt->execute($params);
        if ($updated && $producerName !== null) {
            $this->clearCatalogOf($producerName);
        }

        return $updated;
    }

    /**
     * Empties the catalog of every member when the zone is a producer, so a later zone
     * reusing the name does not publish them. Only runs for producers, which exist only
     * where the catalog column does.
     */
    private function releaseCatalogMembers(int $domainId): void
    {
        $producerName = $this->producerName($domainId);
        if ($producerName !== null) {
            $this->clearCatalogOf($producerName);
        }
    }

    private function producerName(int $domainId): ?string
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->prepare("SELECT name, type FROM $domainsTable WHERE id = :id");
        $stmt->execute([':id' => $domainId]);
        $zone = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($zone) || strtoupper((string)$zone['type']) !== ZoneType::PRODUCER) {
            return null;
        }

        return (string)$zone['name'];
    }

    private function clearCatalogOf(string $producerName): void
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->prepare("UPDATE $domainsTable SET catalog = '' WHERE LOWER(catalog) = :catalog");
        $stmt->execute([':catalog' => PowerdnsApiClient::canonicalZoneName($producerName)]);
    }

    public function updateZoneMaster(int $domainId, string $masterIp): bool
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->prepare("UPDATE $domainsTable SET master = :master WHERE id = :id");
        $stmt->execute([':master' => $masterIp, ':id' => $domainId]);

        return true;
    }

    public function retrieveZone(int $domainId): bool
    {
        // Without a PowerDNS API there is no way to trigger a transfer; PowerDNS pulls on its refresh schedule
        if ($this->apiClient === null) {
            return false;
        }

        $zone = $this->findZoneNameAndType($domainId);
        if ($zone === null || strtoupper($zone['type']) !== ZoneType::SLAVE) {
            return false;
        }

        return $this->apiClient->retrieveZone($zone['name']);
    }

    public function notifyZone(int $domainId): bool
    {
        if ($this->apiClient === null) {
            return false;
        }

        $zone = $this->findZoneNameAndType($domainId);
        if ($zone === null || !ZoneType::notifies($zone['type'])) {
            return false;
        }

        return $this->apiClient->notifyZone($zone['name']);
    }

    /**
     * @return array{name: string, type: string}|null Name with the trailing dot the PowerDNS API expects
     */
    private function findZoneNameAndType(int $domainId): ?array
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->prepare("SELECT name, type FROM $domainsTable WHERE id = :id");
        $stmt->bindValue(':id', $domainId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row) || (string)$row['name'] === '') {
            return null;
        }

        $name = (string)$row['name'];

        return ['name' => str_ends_with($name, '.') ? $name : $name . '.', 'type' => (string)$row['type']];
    }

    public function updateZoneAccount(int $domainId, string $account): bool
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->prepare("UPDATE $domainsTable SET account = :account WHERE id = :id");
        $stmt->execute([':account' => $account, ':id' => $domainId]);

        return true;
    }

    public function getZoneIdsByAccount(string $account): array
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->prepare("SELECT id FROM $domainsTable WHERE account = :account");
        $stmt->execute([':account' => $account]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function getCatalogMembers(string $catalogName): array
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        try {
            $stmt = $this->db->prepare("SELECT id, name, type FROM $domainsTable WHERE catalog = :catalog ORDER BY name");
            $stmt->execute([':catalog' => $catalogName]);
        } catch (PDOException $e) {
            return $this->reportMissingCatalogColumn($e, []);
        }

        $members = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $members[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'kind' => strtoupper((string)$row['type']),
            ];
        }

        return $members;
    }

    public function getZonesByKind(string $kind): array
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        try {
            $stmt = $this->db->prepare("SELECT id, name, catalog FROM $domainsTable WHERE type = :kind ORDER BY name");
            $stmt->execute([':kind' => strtoupper($kind)]);
        } catch (PDOException $e) {
            return $this->reportMissingCatalogColumn($e, []);
        }

        $zones = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $zones[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'catalog' => PowerdnsApiClient::canonicalZoneName((string)($row['catalog'] ?? '')),
            ];
        }

        return $zones;
    }

    public function getZoneCatalog(int $domainId): string
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        try {
            $stmt = $this->db->prepare("SELECT catalog FROM $domainsTable WHERE id = :id");
            $stmt->execute([':id' => $domainId]);
        } catch (PDOException $e) {
            return $this->reportMissingCatalogColumn($e, '');
        }

        return PowerdnsApiClient::canonicalZoneName((string)($stmt->fetchColumn() ?: ''));
    }

    public function updateZoneCatalog(int $domainId, string $catalogName): bool
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        try {
            // Empty string, never NULL: that is what PowerDNS itself leaves behind
            // when a zone is removed from a catalog.
            $stmt = $this->db->prepare("UPDATE $domainsTable SET catalog = :catalog WHERE id = :id");
            $stmt->execute([':catalog' => $catalogName, ':id' => $domainId]);
        } catch (PDOException $e) {
            return $this->reportMissingCatalogColumn($e, false);
        }

        return true;
    }

    /**
     * domains.catalog only exists from PowerDNS 4.7. A 4.7+ API in front of an older
     * schema is a misconfiguration that should degrade, not throw off the edit page.
     *
     * @template T
     * @param T $empty
     * @return T
     */
    private function reportMissingCatalogColumn(PDOException $e, mixed $empty): mixed
    {
        $this->logger->warning('Catalog column unavailable, is the PowerDNS schema older than 4.7? {error}', [
            'error' => $e->getMessage(),
        ]);

        return $empty;
    }

    // ---------------------------------------------------------------
    // Record operations
    // ---------------------------------------------------------------

    public function replaceSoaContent(int $zoneId, string $content): bool
    {
        $this->writeSoaContent($zoneId, $this->soaRecordIds($zoneId), $content);

        return true;
    }

    public function rewriteSoaContent(int $zoneId, callable $change): bool
    {
        $ids = $this->soaRecordIds($zoneId);
        if ($ids === []) {
            return false;
        }

        $ownsTransaction = !$this->transaction->inTransaction();
        if ($ownsTransaction) {
            $this->transaction->begin();
        }
        try {
            $rows = $this->lockSoaRows($zoneId, $ids);
            if ($rows === []) {
                // Replaced between the lookup and the lock, as a template apply does
                $ids = $this->soaRecordIds($zoneId);
                $rows = $ids === [] ? [] : $this->lockSoaRows($zoneId, $ids);
            }
            $current = $rows[0]['content'] ?? null;
            $content = is_string($current) ? $change($current) : null;
            if ($content !== null && $content !== $current) {
                $this->writeSoaContent($zoneId, array_map('intval', array_column($rows, 'id')), $content);
            }
            if ($ownsTransaction) {
                $this->transaction->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $this->transaction->inTransaction()) {
                $this->transaction->rollBack();
            }
            throw $e;
        }

        return is_string($current);
    }

    /**
     * Locking and writing the SOA by primary key holds those rows only; a statement through
     * domain_id also locks the rows a concurrent write just added, and the two deadlock.
     *
     * @return list<int>
     */
    private function soaRecordIds(int $zoneId): array
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $stmt = $this->db->prepare("SELECT id FROM $recordsTable WHERE domain_id = :did AND type = 'SOA' ORDER BY id");
        $stmt->bindValue(':did', $zoneId, PDO::PARAM_INT);
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * A locking read sees the latest committed serial, not this transaction's snapshot.
     *
     * The zone and type are checked too: SQLite reuses a deleted row's id.
     *
     * @param list<int> $ids
     * @return list<array{id: int|string, content: string}>
     */
    private function lockSoaRows(int $zoneId, array $ids): array
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare("SELECT id, content FROM $recordsTable WHERE id IN ($placeholders) AND domain_id = ? AND type = 'SOA' ORDER BY id"
            . DbCompat::rowLock((string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)));
        foreach ($ids as $position => $id) {
            $stmt->bindValue($position + 1, $id, PDO::PARAM_INT);
        }
        $stmt->bindValue(count($ids) + 1, $zoneId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Every SOA row gets the content, as before, so a reader sees the same serial whichever it picks.
     *
     * @param list<int> $ids
     */
    private function writeSoaContent(int $zoneId, array $ids, string $content): void
    {
        if ($ids === []) {
            return;
        }
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare("UPDATE $recordsTable SET content = ? WHERE id IN ($placeholders) AND domain_id = ? AND type = 'SOA'");
        $stmt->bindValue(1, $content, PDO::PARAM_STR);
        foreach ($ids as $position => $id) {
            $stmt->bindValue($position + 2, $id, PDO::PARAM_INT);
        }
        $stmt->bindValue(count($ids) + 2, $zoneId, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function addRecord(int $domainId, string $name, string $type, string $content, int $ttl, int $prio): bool
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $stmt = $this->db->prepare("INSERT INTO $recordsTable (domain_id, name, type, content, ttl, prio) VALUES (:domain_id, :name, :type, :content, :ttl, :prio)");
        $stmt->bindValue(':domain_id', $domainId, PDO::PARAM_INT);
        // Stored lowercase whoever writes: PowerDNS serves only lowercase names, and the name lookups rely on it
        $stmt->bindValue(':name', strtolower($name), PDO::PARAM_STR);
        $stmt->bindValue(':type', $type, PDO::PARAM_STR);
        $stmt->bindValue(':content', $content, PDO::PARAM_STR);
        $stmt->bindValue(':ttl', $ttl, PDO::PARAM_INT);
        $stmt->bindValue(':prio', $prio, PDO::PARAM_INT);
        $stmt->execute();

        return true;
    }

    public function addRecordGetId(int $domainId, string $name, string $type, string $content, int $ttl, int $prio, ?array $comment = null): int
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $stmt = $this->db->prepare("INSERT INTO $recordsTable (domain_id, name, type, content, ttl, prio) VALUES (:domain_id, :name, :type, :content, :ttl, :prio)");
        $stmt->bindValue(':domain_id', $domainId, PDO::PARAM_INT);
        $stmt->bindValue(':name', strtolower($name), PDO::PARAM_STR);
        $stmt->bindValue(':type', $type, PDO::PARAM_STR);
        $stmt->bindValue(':content', $content, PDO::PARAM_STR);
        $stmt->bindValue(':ttl', $ttl, PDO::PARAM_INT);
        $stmt->bindValue(':prio', $prio, PDO::PARAM_INT);
        $stmt->execute();

        // Pass the Postgres sequence name explicitly; MySQL/SQLite ignore it.
        return (int)$this->db->lastInsertId('records_id_seq');
    }

    public function createRecordAtomic(int $domainId, string $name, string $type, string $content, int $ttl, int $prio, int $disabled = 0, ?array $comment = null): ?int
    {
        // If already inside a caller's transaction (e.g. RRSet replace, bulk ops),
        // just do the INSERT without managing the transaction ourselves.
        $ownsTransaction = !$this->transaction->inTransaction();

        $maxRetries = $ownsTransaction ? 3 : 1;
        $retryDelay = 50000; // 50ms in microseconds

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            try {
                if ($ownsTransaction) {
                    $this->transaction->begin();
                }

                $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
                $stmt = $this->db->prepare(
                    "INSERT INTO $recordsTable (domain_id, name, type, content, ttl, prio, disabled)
                     VALUES (:domain_id, :name, :type, :content, :ttl, :prio, :disabled)"
                );
                $stmt->bindValue(':domain_id', $domainId, PDO::PARAM_INT);
                $stmt->bindValue(':name', strtolower($name), PDO::PARAM_STR);
                $stmt->bindValue(':type', $type, PDO::PARAM_STR);
                $stmt->bindValue(':content', $content, PDO::PARAM_STR);
                $stmt->bindValue(':ttl', $ttl, PDO::PARAM_INT);
                $stmt->bindValue(':prio', $prio, PDO::PARAM_INT);
                $stmt->bindValue(':disabled', $disabled, PDO::PARAM_INT);
                $stmt->execute();

                // Pass the Postgres sequence name explicitly; MySQL/SQLite ignore it.
                $id = (int)$this->db->lastInsertId('records_id_seq');

                if ($ownsTransaction) {
                    $this->transaction->commit();
                }
                return $id;
            } catch (\Exception $e) {
                if ($ownsTransaction && $this->transaction->inTransaction()) {
                    $this->transaction->rollBack();
                }

                if ($ownsTransaction && $this->isDeadlockError($e) && $attempt < $maxRetries) {
                    $this->logger->warning('Deadlock detected on attempt {attempt}, retrying', [
                        'attempt' => $attempt,
                        'message' => $e->getMessage(),
                    ]);
                    usleep($retryDelay * $attempt);
                    continue;
                }

                throw $e;
            }
        }

        return null;
    }

    public function editRecord(int|string $recordId, string $name, string $type, string $content, int $ttl, int $prio, int $disabled, ?array $comment = null): bool
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $stmt = $this->db->prepare("UPDATE $recordsTable SET name = ?, type = ?, content = ?, ttl = ?, prio = ?, disabled = ? WHERE id = ?");
        $stmt->execute([strtolower($name), $type, $content, $ttl, $prio, $disabled, $recordId]);

        return true;
    }

    public function replaceRRSet(int $domainId, string $name, string $type, int $ttl, array $records, ?int $checkedCount = null): ?array
    {
        $ownsTransaction = !$this->transaction->inTransaction();
        if ($ownsTransaction) {
            $this->transaction->begin();
        }
        try {
            $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
            $stmt = $this->db->prepare("SELECT id FROM $recordsTable WHERE domain_id = :domain_id AND name = :name AND type = :type");
            $stmt->bindValue(':domain_id', $domainId, PDO::PARAM_INT);
            $stmt->bindValue(':name', strtolower($name), PDO::PARAM_STR);
            $stmt->bindValue(':type', $type, PDO::PARAM_STR);
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $this->deleteRecord((int)$id);
            }

            $ids = [];
            foreach ($records as $record) {
                $id = $this->createRecordAtomic($domainId, $name, $type, $record['content'], $ttl, $record['prio'], $record['disabled']);
                if ($id === null) {
                    if ($ownsTransaction) {
                        $this->transaction->rollBack();
                    }
                    return null;
                }
                $ids[] = $id;
            }

            if ($ownsTransaction) {
                $this->transaction->commit();
            }
            return $ids;
        } catch (\Throwable $e) {
            if ($ownsTransaction && $this->transaction->inTransaction()) {
                $this->transaction->rollBack();
            }
            throw $e;
        }
    }

    public function deleteRecord(int|string $recordId): bool
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $stmt = $this->db->prepare("DELETE FROM $recordsTable WHERE id = ?");
        $stmt->execute([$recordId]);

        // SQLite reuses ids, so a left-over template link would point at the next holder of this id
        if (is_int($recordId) || ctype_digit($recordId)) {
            $this->db->prepare("DELETE FROM records_zone_templ WHERE record_id = ?")->execute([(int)$recordId]);
        }

        // SQLite reuses ids, so a left-over link would show this comment on the next record
        $commentsTable = $this->tableNameService->getTable(PdnsTable::COMMENTS);
        foreach (
            [
                "DELETE FROM $commentsTable WHERE id IN (SELECT comment_id FROM record_comment_links WHERE record_id = ?)",
                "DELETE FROM record_comment_links WHERE record_id = ?",
            ] as $sql
        ) {
            $stmt = $this->db->prepare($sql);
            $stmt->execute([(string)$recordId]);
        }

        return true;
    }

    // ---------------------------------------------------------------
    // Zone read methods
    // ---------------------------------------------------------------

    public function zoneExists(string $zoneName): bool
    {
        return $this->findZoneIdByLowerName(strtolower($zoneName)) !== null;
    }

    /**
     * The indexed exact match goes first so a lowercase row wins; only a miss falls back to
     * LOWER(name), which finds a legacy mixed-case row but cannot use the name index.
     */
    private function findZoneIdByLowerName(string $lower): ?int
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        foreach (['name', 'LOWER(name)'] as $column) {
            $stmt = $this->db->prepare("SELECT id FROM $domainsTable WHERE $column = :name ORDER BY id");
            $stmt->execute([':name' => $lower]);
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                return (int)$id;
            }
        }

        return null;
    }

    public function getZoneById(int $domainId): ?array
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $cryptokeysTable = $this->tableNameService->getTable(PdnsTable::CRYPTOKEYS);
        $domainmetadataTable = $this->tableNameService->getTable(PdnsTable::DOMAINMETADATA);

        $stmt = $this->db->prepare(
            "SELECT d.id, d.name, d.type, d.master,
                    EXISTS(SELECT 1 FROM $cryptokeysTable ck WHERE ck.domain_id = d.id) OR
                    EXISTS(SELECT 1 FROM $domainmetadataTable dm WHERE dm.domain_id = d.id AND dm.kind = 'PRESIGNED')
                    AS dnssec
             FROM $domainsTable d WHERE d.id = :id"
        );
        $stmt->bindValue(':id', $domainId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        return [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'type' => $row['type'] ?: 'NATIVE',
            'master' => $row['master'] ?? '',
            'dnssec' => (bool)$row['dnssec'],
        ];
    }

    public function getZoneNameById(int $domainId): ?string
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $stmt = $this->db->prepare("SELECT name FROM $domainsTable WHERE id = :id");
        $stmt->bindValue(':id', $domainId, PDO::PARAM_INT);
        $stmt->execute();
        $name = $stmt->fetchColumn();
        return $name !== false ? $name : null;
    }

    public function getZoneIdByName(string $zoneName): ?int
    {
        if (empty($zoneName)) {
            return null;
        }
        return $this->findZoneIdByLowerName(strtolower($zoneName));
    }

    public function getZoneTypeById(int $domainId): string
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $stmt = $this->db->prepare("SELECT type FROM $domainsTable WHERE id = :id");
        $stmt->bindValue(':id', $domainId, PDO::PARAM_INT);
        $stmt->execute();
        $type = $stmt->fetchColumn();
        return $type ?: 'NATIVE';
    }

    public function getZoneMasterById(int $domainId): ?string
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $stmt = $this->db->prepare("SELECT master FROM $domainsTable WHERE id = :id");
        $stmt->bindValue(':id', $domainId, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetchColumn();
        return $result ?: null;
    }

    // ---------------------------------------------------------------
    // Record read methods
    // ---------------------------------------------------------------

    public function getRecordById(int|string $recordId): ?array
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $stmt = $this->db->prepare(
            "SELECT id, domain_id, name, type, content, ttl, prio, disabled
             FROM $recordsTable WHERE id = :id AND type IS NOT NULL AND type != ''"
        );
        $stmt->bindValue(':id', $recordId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || empty($row['content'])) {
            return null;
        }
        return [
            'id' => (int)$row['id'],
            'domain_id' => (int)$row['domain_id'],
            'name' => $row['name'],
            'type' => $row['type'],
            'content' => $row['content'],
            'ttl' => (int)$row['ttl'],
            'prio' => (int)$row['prio'],
            'disabled' => (int)$row['disabled'],
        ];
    }

    public function getZoneIdFromRecordId(int|string $recordId): int
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $stmt = $this->db->prepare("SELECT domain_id FROM $recordsTable WHERE id = :id");
        $stmt->bindValue(':id', $recordId, PDO::PARAM_INT);
        $stmt->execute();
        return (int)($stmt->fetchColumn() ?: 0);
    }

    public function getZoneStats(bool $withDnssec = true): array
    {
        return [];
    }

    public function isZoneTooLarge(int $domainId): bool
    {
        return false;
    }

    public function nameLookupReason(int $domainId, bool $readFailed = false): ?string
    {
        return null;
    }

    public function rememberUnlistable(int $domainId): void
    {
    }

    public function zoneHasRecords(int $domainId): bool
    {
        return $this->countZoneRecords($domainId) > 0;
    }

    public function countZoneRecords(int $domainId): int
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $stmt = $this->db->prepare(
            "SELECT COUNT(id) FROM $recordsTable WHERE domain_id = :did AND type IS NOT NULL AND type != ''"
        );
        $stmt->bindValue(':did', $domainId, PDO::PARAM_INT);
        $stmt->execute();
        return (int)($stmt->fetchColumn() ?: 0);
    }

    public function getZoneSoaHealth(string $zoneName, string $kind): array
    {
        if (strtoupper($kind) === 'SLAVE') {
            return ['is_disabled' => false, 'is_missing_soa' => false];
        }

        // Match ZoneHealthSql / API impl: only an SOA at the zone apex makes
        // the zone authoritative. r.name = d.name filters out stray sub-SOAs.
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $stmt = $this->db->prepare(
            "SELECT
                EXISTS (
                    SELECT 1 FROM $recordsTable r
                    INNER JOIN $domainsTable d ON d.id = r.domain_id
                    WHERE d.name = :name AND r.type = 'SOA' AND r.name = d.name
                ) AS has_soa,
                EXISTS (
                    SELECT 1 FROM $recordsTable r
                    INNER JOIN $domainsTable d ON d.id = r.domain_id
                    WHERE d.name = :name2 AND r.type = 'SOA' AND r.name = d.name AND r.disabled
                ) AS soa_disabled"
        );
        $stmt->execute([':name' => $zoneName, ':name2' => $zoneName]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return ['is_disabled' => false, 'is_missing_soa' => true];
        }
        return [
            'is_disabled' => !empty($row['soa_disabled']),
            'is_missing_soa' => empty($row['has_soa']),
        ];
    }

    public function recordExists(int $domainId, string $name, string $type, string $content, ?int $prio = null): bool
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $byPrio = $prio !== null && RecordType::hasPriority(strtoupper($type));
        // An older KX, AFSDB or NID row holds the same record as a bare value with its number in prio
        $legacy = RecordType::legacyPreferenceRow($type, $content);
        $contentMatch = $legacy === null ? "content = :content" : "(content = :content OR (content = :legacy_content AND COALESCE(prio, 0) IN (:legacy_prio, :legacy_prio_alt)))";
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM $recordsTable
             WHERE domain_id = :did AND name = :name AND type = :type AND $contentMatch" . ($byPrio ? " AND COALESCE(prio, 0) = :prio" : "")
        );
        $stmt->bindValue(':did', $domainId, PDO::PARAM_INT);
        $stmt->bindValue(':name', strtolower($name), PDO::PARAM_STR);
        $stmt->bindValue(':type', $type, PDO::PARAM_STR);
        $stmt->bindValue(':content', $content, PDO::PARAM_STR);
        if ($byPrio) {
            $stmt->bindValue(':prio', $prio, PDO::PARAM_INT);
        }
        if ($legacy !== null) {
            $stmt->bindValue(':legacy_content', $legacy[0], PDO::PARAM_STR);
            $stmt->bindValue(':legacy_prio', $legacy[1][0], PDO::PARAM_INT);
            $stmt->bindValue(':legacy_prio_alt', $legacy[1][1] ?? $legacy[1][0], PDO::PARAM_INT);
        }
        $stmt->execute();
        return (int)$stmt->fetchColumn() > 0;
    }

    public function getRecordsByZoneId(int $domainId, ?string $type = null): array
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $query = "SELECT id, domain_id, name, type, content, ttl, prio, disabled
                  FROM $recordsTable
                  WHERE domain_id = :did AND type IS NOT NULL AND type != ''";
        $params = [':did' => $domainId];

        if ($type !== null) {
            $query .= " AND type = :type";
            $params[':type'] = $type;
        }
        $query .= " ORDER BY type, name";

        $stmt = $this->db->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function readRecordsByZoneId(int $domainId): array
    {
        return $this->getRecordsByZoneId($domainId);
    }

    public function getHeldZoneRecords(int $domainId, string $zoneName): array
    {
        return [];
    }

    public function readRecordsByName(int $domainId, string $name, ?string $type = null): array
    {
        return $this->getRecordsByName($domainId, $name, $type);
    }

    public function getRecordsByName(int $domainId, string $name, ?string $type = null): array
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
        // Names are stored lowercase (PowerDNS only serves lowercase names), so lowering
        // the input keeps the match case-insensitive and lets the name index serve it
        $query = "SELECT id, domain_id, name, type, content, ttl, prio, disabled
                  FROM $recordsTable
                  WHERE domain_id = :did AND name = :name
                    AND type IS NOT NULL AND type != ''";
        $params = [':did' => $domainId, ':name' => strtolower(rtrim($name, '.'))];

        if ($type !== null) {
            $query .= " AND type = :type";
            $params[':type'] = $type;
        }
        $query .= " ORDER BY type, content";

        $stmt = $this->db->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findRecordsByName(string $name, ?string $type = null): array
    {
        // Lowercased here rather than LOWER(name), which would scan every record
        return $this->findRecords('name = :value', strtolower(rtrim($name, '.')), $type);
    }

    public function findRecordsByContent(string $content, ?string $type = null): array
    {
        return $this->findRecords('content = :value', $content, $type);
    }

    public function findAllRecordsByContent(string $content, ?string $type = null): array
    {
        return $this->findRecordsByContent($content, $type);
    }

    public function lastContentSearchFailed(): bool
    {
        return false;
    }

    public function findZoneRecordsByContent(int $domainId, string $content, ?string $type = null): array
    {
        return $this->findRecords('content = :value', $content, $type, $domainId);
    }

    /**
     * Record lookup on one bound predicate, ENTs excluded; across every zone unless one is given.
     */
    private function findRecords(string $predicate, string $value, ?string $type, ?int $domainId = null): array
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $query = "SELECT id, domain_id, name, type, content, ttl, prio, disabled
                  FROM $recordsTable
                  WHERE $predicate AND type IS NOT NULL AND type != ''";
        $params = [':value' => $value];

        if ($domainId !== null) {
            $query .= " AND domain_id = :did";
            $params[':did'] = $domainId;
        }
        if ($type !== null) {
            $query .= " AND type = :type";
            $params[':type'] = $type;
        }
        $query .= " ORDER BY domain_id, type, content";

        $stmt = $this->db->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getSOARecord(int $domainId): string
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
        $stmt = $this->db->prepare("SELECT content FROM $recordsTable WHERE type = 'SOA' AND domain_id = :did ORDER BY id");
        $stmt->bindValue(':did', $domainId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchColumn() ?: '';
    }

    public function getBestMatchingReverseZoneId(string $reverseName): int
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);

        $stmt = $this->db->prepare(
            "SELECT name, id FROM $domainsTable WHERE name LIKE :pattern ORDER BY length(name) DESC"
        );
        $stmt->execute([':pattern' => '%.arpa']);

        $lowerName = strtolower($reverseName);
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            // Match the reverse zone on a label boundary (apex or suffix); ORDER BY
            // length DESC yields the most specific zone first, so a record is not
            // dropped into a shorter zone that only shares a substring.
            if (DnsHelper::isWithinZone($lowerName, $r['name'])) {
                return (int)$r['id'];
            }
        }
        return -1;
    }

    // ---------------------------------------------------------------
    // Zone list operations
    // ---------------------------------------------------------------

    public function getZones(bool $withDnssec = true): array
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $cryptokeysTable = $this->tableNameService->getTable(PdnsTable::CRYPTOKEYS);
        $domainmetadataTable = $this->tableNameService->getTable(PdnsTable::DOMAINMETADATA);

        $query = "SELECT d.id, d.name, d.type, d.master,
                    EXISTS(SELECT 1 FROM $cryptokeysTable ck WHERE ck.domain_id = d.id) OR
                    EXISTS(SELECT 1 FROM $domainmetadataTable dm WHERE dm.domain_id = d.id AND dm.kind = 'PRESIGNED')
                    AS dnssec
                  FROM $domainsTable d
                  ORDER BY d.name";

        $stmt = $this->db->query($query);
        $zones = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $zones[] = [
                'id' => (int)$row['id'],
                'name' => $row['name'],
                'type' => $row['type'],
                'master' => $row['master'] ?? '',
                'dnssec' => (bool)$row['dnssec'],
            ];
        }
        return $zones;
    }

    public function forgetZoneList(): void
    {
    }

    public function getZonesByIds(array $domainIds): array
    {
        $domainIds = array_values(array_unique(array_map('intval', $domainIds)));
        if ($domainIds === []) {
            return [];
        }

        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $placeholders = implode(',', array_fill(0, count($domainIds), '?'));
        $stmt = $this->db->prepare("SELECT id, name, type FROM $domainsTable WHERE id IN ($placeholders) ORDER BY name");
        foreach ($domainIds as $i => $id) {
            $stmt->bindValue($i + 1, $id, PDO::PARAM_INT);
        }
        $stmt->execute();

        $zones = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $zones[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'type' => (string)$row['type'],
            ];
        }
        return $zones;
    }

    public function countZones(): int
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        return (int)$this->db->query("SELECT COUNT(*) FROM $domainsTable")->fetchColumn();
    }

    public function countRecords(): int
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);
        return (int)$this->db->query("SELECT COUNT(*) FROM $recordsTable")->fetchColumn();
    }

    // ---------------------------------------------------------------
    // Record read operations
    // ---------------------------------------------------------------

    public function getZoneRecords(int $domainId, string $zoneName): array
    {
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $stmt = $this->db->prepare(
            "SELECT id, domain_id, name, type, content, ttl, prio, disabled
             FROM $recordsTable
             WHERE domain_id = :domain_id AND type IS NOT NULL AND type != ''
             ORDER BY name, type"
        );
        $stmt->bindValue(':domain_id', $domainId, PDO::PARAM_INT);
        $stmt->execute();

        $records = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $records[] = [
                'id' => (int)$row['id'],
                'domain_id' => (int)$row['domain_id'],
                'name' => $row['name'],
                'type' => $row['type'],
                'content' => $row['content'],
                'ttl' => (int)$row['ttl'],
                'prio' => (int)$row['prio'],
                'disabled' => (int)$row['disabled'],
            ];
        }
        return $records;
    }

    // ---------------------------------------------------------------
    // Search operations
    // ---------------------------------------------------------------

    public function searchDnsData(string $query, string $objectType = 'all', int $max = 100): array
    {
        $domainsTable = $this->tableNameService->getTable(PdnsTable::DOMAINS);
        $recordsTable = $this->tableNameService->getTable(PdnsTable::RECORDS);

        $zones = [];
        $records = [];
        $pattern = '%' . $query . '%';

        if ($objectType === 'all' || $objectType === 'zone') {
            $sql = "SELECT id, name, type FROM $domainsTable WHERE name LIKE :pattern ORDER BY name";
            if ($max > 0) {
                $sql .= " LIMIT :max";
            }
            $stmt = $this->db->prepare($sql);
            $stmt->bindValue(':pattern', $pattern, PDO::PARAM_STR);
            if ($max > 0) {
                $stmt->bindValue(':max', $max, PDO::PARAM_INT);
            }
            $stmt->execute();
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $zones[] = [
                    'id' => (int)$row['id'],
                    'name' => $row['name'],
                    'type' => $row['type'],
                ];
            }
        }

        if ($objectType === 'all' || $objectType === 'record') {
            $sql = "SELECT r.id, r.domain_id, r.name, r.type, r.content, r.ttl, r.prio, r.disabled, d.name AS zone_name
                 FROM $recordsTable r
                 LEFT JOIN $domainsTable d ON r.domain_id = d.id
                 WHERE (r.name LIKE :pattern1 OR r.content LIKE :pattern2)
                   AND r.type IS NOT NULL AND r.type != ''
                 ORDER BY r.name";
            if ($max > 0) {
                $sql .= " LIMIT :max";
            }
            $stmt = $this->db->prepare($sql);
            $stmt->bindValue(':pattern1', $pattern, PDO::PARAM_STR);
            $stmt->bindValue(':pattern2', $pattern, PDO::PARAM_STR);
            if ($max > 0) {
                $stmt->bindValue(':max', $max, PDO::PARAM_INT);
            }
            $stmt->execute();
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $records[] = [
                    'id' => (int)$row['id'],
                    'domain_id' => (int)$row['domain_id'],
                    'name' => $row['name'],
                    'type' => $row['type'],
                    'content' => $row['content'],
                    'ttl' => (int)$row['ttl'],
                    'prio' => (int)$row['prio'],
                    'disabled' => (int)$row['disabled'],
                    'zone_name' => $row['zone_name'] ?? '',
                ];
            }
        }

        return ['zones' => $zones, 'records' => $records];
    }

    // ---------------------------------------------------------------
    // Supermaster operations
    // ---------------------------------------------------------------

    public function addSupermaster(string $masterIp, string $nsName, string $account): bool
    {
        $supermastersTable = $this->tableNameService->getTable(PdnsTable::SUPERMASTERS);

        $stmt = $this->db->prepare("INSERT INTO $supermastersTable (ip, nameserver, account) VALUES (:ip, :ns, :account)");
        $stmt->execute([':ip' => $masterIp, ':ns' => $nsName, ':account' => $account]);

        return true;
    }

    public function deleteSupermaster(string $masterIp, string $nsName): bool
    {
        $supermastersTable = $this->tableNameService->getTable(PdnsTable::SUPERMASTERS);

        $stmt = $this->db->prepare("DELETE FROM $supermastersTable WHERE ip = :ip AND nameserver = :ns");
        $stmt->execute([':ip' => $masterIp, ':ns' => $nsName]);

        return true;
    }

    public function getSupermasters(): array
    {
        $supermastersTable = $this->tableNameService->getTable(PdnsTable::SUPERMASTERS);

        $result = $this->db->query("SELECT ip, nameserver, account FROM $supermastersTable");

        $supermasters = [];
        while ($r = $result->fetch()) {
            $supermasters[] = [
                'master_ip' => $r['ip'],
                'ns_name' => $r['nameserver'],
                'account' => $r['account'],
            ];
        }

        return $supermasters;
    }

    public function updateSupermaster(string $oldMasterIp, string $oldNsName, string $newMasterIp, string $newNsName, string $account): bool
    {
        $supermastersTable = $this->tableNameService->getTable(PdnsTable::SUPERMASTERS);

        $stmt = $this->db->prepare("UPDATE $supermastersTable SET ip = :new_ip, nameserver = :new_ns, account = :account WHERE ip = :old_ip AND nameserver = :old_ns");
        $stmt->execute([
            ':new_ip' => $newMasterIp,
            ':new_ns' => $newNsName,
            ':account' => $account,
            ':old_ip' => $oldMasterIp,
            ':old_ns' => $oldNsName,
        ]);

        return true;
    }

    // ---------------------------------------------------------------
    // Capability
    // ---------------------------------------------------------------

    public function isApiBackend(): bool
    {
        return false;
    }

    public function supportsLocalWriteTransaction(): bool
    {
        return true;
    }

    public function recordIdsAreNumeric(): bool
    {
        return true;
    }

    public function managesSoaRecord(): bool
    {
        return false;
    }

    public function allocatesZoneIdsLocally(): bool
    {
        return false;
    }

    public function providesSignedSerial(): bool
    {
        return false;
    }

    public function supportsRecordCountSort(): bool
    {
        return true;
    }

    public function supportsGroupSort(): bool
    {
        return true;
    }

    public function supportsZoneRetrieve(): bool
    {
        return $this->apiClient !== null;
    }

    public function supportsZoneNotify(): bool
    {
        return $this->apiClient !== null;
    }

    public function syncsZoneListFromServer(): bool
    {
        return false;
    }

    public function hasSoaEditApi(int $domainId): bool
    {
        return false;
    }

    public function setZoneSerialPolicy(int $domainId, string $zoneName, array $properties): bool
    {
        $kindMap = array_flip(MetadataDefinitions::SERIAL_POLICY_PROPERTY_KINDS);
        $properties = array_intersect_key($properties, $kindMap);
        if ($properties === []) {
            return true;
        }

        $table = $this->tableNameService->getTable(PdnsTable::DOMAINMETADATA);
        $delete = $this->db->prepare("DELETE FROM $table WHERE domain_id = :domain_id AND kind = :kind");
        $insert = $this->db->prepare("INSERT INTO $table (domain_id, kind, content) VALUES (:domain_id, :kind, :content)");

        foreach ($properties as $property => $value) {
            $kind = $kindMap[$property];

            $delete->bindValue(':domain_id', $domainId, PDO::PARAM_INT);
            $delete->bindValue(':kind', $kind);
            $delete->execute();

            if ($value !== '') {
                $insert->bindValue(':domain_id', $domainId, PDO::PARAM_INT);
                $insert->bindValue(':kind', $kind);
                $insert->bindValue(':content', $value);
                $insert->execute();
            }
        }

        return true;
    }

    // ---------------------------------------------------------------
    // Private helpers
    // ---------------------------------------------------------------

    private function isDeadlockError(\Exception $e): bool
    {
        $code = $e->getCode();
        return $code == 1213 || $code == '40001'
            || strpos($e->getMessage(), '1213') !== false
            || strpos($e->getMessage(), 'Deadlock') !== false;
    }
}
