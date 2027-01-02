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

namespace Poweradmin\Infrastructure\Database;

use Exception;
use PDO;
use PDOException;

/**
 * Opens the PDO connection from the database credentials, building the DSN and SSL options per driver.
 */
class PDODatabaseConnection
{
    public function connect(array $credentials): PDO
    {
        $this->validateDatabaseType($credentials['db_type']);

        if ($credentials['db_type'] == 'sqlite') {
            $this->validateSQLiteCredentials($credentials);
        } else {
            $this->validateCredentialsForNonSQLite($credentials);
        }

        $dsn = $this->constructDSN($credentials);
        $options = $this->buildDriverOptions($credentials);

        try {
            $debug = !empty($credentials['db_debug']);
            $pdoClass = $debug ? DebugPDO::class : PDO::class;

            $pdo = new $pdoClass($dsn, $credentials['db_user'], $credentials['db_pass'], $options);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            // Only allow one statement per query for MySQL
            if (in_array($credentials['db_type'], ['mysql', 'mysqli'])) {
                $pdo->setAttribute(self::mysqlAttribute('DIRECT_QUERY'), false);
            }

            // Enable foreign key constraints for SQLite
            if ($credentials['db_type'] === 'sqlite') {
                $pdo->exec('PRAGMA foreign_keys = ON');
                // Wait for competing writers instead of failing immediately
                // with "database is locked" when requests run concurrently.
                // Set before the journal switch below, which needs the wait.
                $pdo->exec('PRAGMA busy_timeout = ' . (int)($credentials['db_sqlite_busy_timeout'] ?? 5000));
                if ($credentials['db_sqlite_wal'] ?? true) {
                    $this->enableWalMode($pdo);
                }
                // NORMAL is corruption-safe only in WAL (it trades last-commit durability);
                // a rollback journal needs FULL, also when the switch to WAL failed
                $journalMode = strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn());
                $pdo->exec($journalMode === 'wal' ? 'PRAGMA synchronous = NORMAL' : 'PRAGMA synchronous = FULL');
            }

            return $pdo;
        } catch (PDOException $e) {
            throw new Exception("Database connection error: " . $e->getMessage());
        }
    }

    /**
     * PowerDNS reads the same file Poweradmin writes, and in the default
     * rollback journal a reader blocks a writer outright, so a zone save fails
     * with "database is locked". WAL lets the two overlap.
     *
     * Switching needs an exclusive lock and a writable file and directory, so
     * it can fail on a read-only database or while another connection is
     * reading. That must not take the whole application down: the old journal
     * mode still works, it is only more prone to lock errors under contention.
     *
     * database.sqlite_wal = false skips the switch for file systems where WAL
     * cannot work, such as NFS; the file then keeps the journal mode it has.
     */
    private function enableWalMode(PDO $pdo): void
    {
        try {
            $pdo->exec('PRAGMA journal_mode = WAL');
        } catch (PDOException) {
            // Keep whatever mode the file already has
        }
    }

    private function validateDatabaseType($db_type): void
    {
        if (empty($db_type)) {
            $this->showErrorAndExit('No database type has been set. Please check your configuration file.');
        }

        if (!DbDriver::isValid($db_type)) {
            $this->showErrorAndExit('Unknown database type: "' . $db_type . '". Supported types are: ' . implode(', ', DbDriver::values()) . '.');
        }
    }

    private function validateCredentialsForNonSQLite($credentials): void
    {
        foreach (['db_user', 'db_pass', 'db_host', 'db_name'] as $key) {
            if (empty($credentials[$key])) {
                $this->showErrorAndExit("No $key has been set.");
            }
        }
    }

    private function validateSQLiteCredentials($credentials): void
    {
        if (empty($credentials['db_file'])) {
            $this->showErrorAndExit('No database file has been set.');
        }
    }

    private function constructDSN($credentials): string
    {
        $db_type = $credentials['db_type'];
        $db_port = empty($credentials['db_port']) ? $this->getDefaultPort($db_type) : $credentials['db_port'];

        if ($db_type === 'sqlite') {
            return "$db_type:{$credentials['db_file']}";
        }

        $dsn = "$db_type:host={$credentials['db_host']};port=$db_port;dbname={$credentials['db_name']}";

        if (DbDriver::tryFrom($db_type)?->isMysqlFamily() && $credentials['db_charset'] === 'utf8') {
            $dsn .= ';charset=utf8';
        }

        // PostgreSQL SSL configuration via DSN parameters
        if ($db_type === 'pgsql') {
            $dsn .= $this->buildPostgreSQLSslDsn($credentials);
        }

        return $dsn;
    }

    /**
     * Build PostgreSQL SSL DSN parameters.
     *
     * PostgreSQL uses sslmode parameter in DSN:
     * - disable: No SSL
     * - allow: Try non-SSL first, then SSL
     * - prefer: Try SSL first, then non-SSL (default)
     * - require: Require SSL (no cert verification)
     * - verify-ca: Require SSL + verify CA
     * - verify-full: Require SSL + verify CA + verify hostname
     *
     * @param array $credentials Database credentials including SSL settings
     * @return string DSN SSL parameters
     */
    private function buildPostgreSQLSslDsn(array $credentials): string
    {
        $sslEnabled = !empty($credentials['db_ssl']);
        $sslVerify = !empty($credentials['db_ssl_verify']);

        if (!$sslEnabled) {
            // SSL not explicitly enabled - use 'prefer' for backwards compatibility
            // This allows connections to work with or without SSL
            return ';sslmode=prefer';
        }

        // SSL is enabled
        if ($sslVerify) {
            // Full verification: verify CA and hostname
            $sslMode = 'verify-full';
        } else {
            // SSL required but no certificate verification
            $sslMode = 'require';
        }

        $dsnParts = ";sslmode=$sslMode";

        // Add certificate paths if provided
        if (!empty($credentials['db_ssl_ca'])) {
            $dsnParts .= ";sslrootcert={$credentials['db_ssl_ca']}";
        }

        if (!empty($credentials['db_ssl_cert'])) {
            $dsnParts .= ";sslcert={$credentials['db_ssl_cert']}";
        }

        if (!empty($credentials['db_ssl_key'])) {
            $dsnParts .= ";sslkey={$credentials['db_ssl_key']}";
        }

        return $dsnParts;
    }

    private function showErrorAndExit($message): void
    {
        // Implement error handling and exit logic
        throw new Exception(_($message));
    }

    private function getDefaultPort($db_type): ?int
    {
        return match ($db_type) {
            'mysql', 'mysqli' => 3306,
            'pgsql' => 5432,
            default => null,
        };
    }

    /**
     * Build PDO driver options for the connection.
     *
     * For MySQL/MariaDB: Configures SSL/TLS settings based on credentials.
     * By default, SSL certificate verification is disabled for backwards
     * compatibility with servers that don't use SSL or use self-signed certificates.
     *
     * SSL behavior:
     * - ssl=false (default): Disables SSL cert verification for compatibility
     * - ssl=true, ssl_verify=false: Enables SSL but skips certificate verification
     * - ssl=true, ssl_verify=true: Enables SSL with full certificate verification
     * - ssl_ca/ssl_key/ssl_cert: Optional paths for certificate-based authentication
     *
     * @param array $credentials Database credentials including SSL settings
     * @return array PDO driver options
     */
    private function buildDriverOptions(array $credentials): array
    {
        $options = [];
        $db_type = $credentials['db_type'];

        // Set before the driver check: without it a host that drops packets holds the
        // connect for the OS TCP timeout (~30s). Only callers that opt in pass it, so
        // every existing connection keeps its current unbounded behaviour.
        if (!empty($credentials['db_connect_timeout'])) {
            $options[PDO::ATTR_TIMEOUT] = (int) $credentials['db_connect_timeout'];
        }

        if (!DbDriver::tryFrom($db_type)?->isMysqlFamily()) {
            return $options;
        }

        $sslEnabled = !empty($credentials['db_ssl']);
        $sslVerify = !empty($credentials['db_ssl_verify']);

        if ($sslEnabled) {
            // SSL is explicitly enabled
            $options[self::mysqlAttribute('SSL_VERIFY_SERVER_CERT')] = $sslVerify;

            // Set CA certificate if provided
            if (!empty($credentials['db_ssl_ca'])) {
                $options[self::mysqlAttribute('SSL_CA')] = $credentials['db_ssl_ca'];
            }

            // Set client certificate if provided (for mutual TLS)
            if (!empty($credentials['db_ssl_cert'])) {
                $options[self::mysqlAttribute('SSL_CERT')] = $credentials['db_ssl_cert'];
            }

            // Set client key if provided (for mutual TLS)
            if (!empty($credentials['db_ssl_key'])) {
                $options[self::mysqlAttribute('SSL_KEY')] = $credentials['db_ssl_key'];
            }
        } else {
            // SSL not explicitly enabled - disable verification for backwards compatibility.
            // Newer versions of MariaDB Connector/C enforce SSL verification by default,
            // which breaks connections to servers without SSL or with self-signed certificates.
            $options[self::mysqlAttribute('SSL_VERIFY_SERVER_CERT')] = false;
        }

        return $options;
    }

    /**
     * A MySQL driver attribute by name. PHP 8.4 moved these to Pdo\Mysql::ATTR_* and 8.5
     * deprecates the PDO::MYSQL_ATTR_* spelling; both carry the same value.
     */
    public static function mysqlAttribute(string $name): int
    {
        $current = 'Pdo\\Mysql::ATTR_' . $name;

        return (int)constant(defined($current) ? $current : 'PDO::MYSQL_ATTR_' . $name);
    }
}
