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

namespace Poweradmin\Domain\Database;

use PDO;
use PDOException;

/**
 * DbCompat class provides compatibility methods for different database types.
 */
final class DbCompat
{
    /**
     * Mapping of database types to their corresponding substring functions.
     */
    private const SUBSTRING_FUNCTIONS = [
        'sqlite' => 'SUBSTR',
        'default' => 'SUBSTRING'
    ];

    /**
     * Mapping of database types to their corresponding regular expression functions.
     */
    private const REGEXP_FUNCTIONS = [
        'mysql' => 'REGEXP',
        'mysqli' => 'REGEXP',
        'sqlite' => 'GLOB',
        'pgsql' => '~',
        'default' => 'REGEXP'
    ];

    /**
     * Mapping of database types to their corresponding current timestamp functions.
     */
    private const NOW_FUNCTIONS = [
        'sqlite' => "datetime('now')",
        'default' => 'NOW()'
    ];

    /**
     * Mapping of database types to their boolean true values.
     */
    private const BOOL_TRUE = [
        'sqlite' => '1',
        'default' => 'TRUE'
    ];

    /**
     * Mapping of database types to their boolean false values.
     */
    private const BOOL_FALSE = [
        'sqlite' => '0',
        'default' => 'FALSE'
    ];

    /**
     * Mapping of database types to their date subtraction functions.
     */
    private const DATE_SUBTRACT_FUNCTIONS = [
        'mysql' => 'DATE_SUB(NOW(), INTERVAL :seconds SECOND)',
        'mysqli' => 'DATE_SUB(NOW(), INTERVAL :seconds SECOND)',
        'sqlite' => "datetime('now', '-:seconds seconds')",
        'pgsql' => "NOW() - INTERVAL ':seconds seconds'",
        'default' => 'DATE_SUB(NOW(), INTERVAL :seconds SECOND)'
    ];

    /**
     * Mapping of database types to their string concatenation functions.
     */
    private const CONCAT_FUNCTIONS = [
        'mysql' => 'CONCAT',
        'mysqli' => 'CONCAT',
        'sqlite' => '||',
        'pgsql' => 'CONCAT',
        'default' => 'CONCAT'
    ];

    /**
     * Mapping of database types to their GROUP_CONCAT equivalent functions.
     */
    private const GROUP_CONCAT_FUNCTIONS = [
        'mysql' => 'GROUP_CONCAT',
        'mysqli' => 'GROUP_CONCAT',
        'sqlite' => 'GROUP_CONCAT',
        'pgsql' => 'STRING_AGG',
        'default' => 'GROUP_CONCAT'
    ];

    /**
     * Mapping of database types to the clause that locks the selected rows for
     * the rest of the transaction. SQLite serialises writers, so it needs none.
     */
    private const ROW_LOCK_CLAUSES = [
        'mysql' => ' FOR UPDATE',
        'mysqli' => ' FOR UPDATE',
        'pgsql' => ' FOR UPDATE',
        'sqlite' => '',
        'default' => ''
    ];

    /**
     * Returns the appropriate substring function for the given database type.
     *
     * @param string $db_type The type of database (e.g., "sqlite", "mysql", etc.)
     * @return string The substring function corresponding to the given database type.
     */
    public static function substr(string $db_type): string
    {
        return self::SUBSTRING_FUNCTIONS[$db_type] ?? self::SUBSTRING_FUNCTIONS['default'];
    }

    /**
     * Returns the clause that locks the selected rows until the transaction ends.
     *
     * @param string $db_type The type of database (e.g., "mysql", "sqlite", etc.)
     * @return string The row-locking clause, empty for database types that have none.
     */
    public static function rowLock(string $db_type): string
    {
        return self::ROW_LOCK_CLAUSES[$db_type] ?? self::ROW_LOCK_CLAUSES['default'];
    }

    /**
     * Returns the appropriate regular expression function for the given database type.
     *
     * @param string $db_type The type of database (e.g., "mysql", "sqlite", etc.)
     * @return string The regular expression function corresponding to the given database type.
     */
    public static function regexp(string $db_type): string
    {
        return self::REGEXP_FUNCTIONS[$db_type] ?? self::REGEXP_FUNCTIONS['default'];
    }

    /**
     * Returns the appropriate current timestamp function for the given database type.
     *
     * @param string $db_type The type of database (e.g., "mysql", "sqlite", etc.)
     * @return string The current timestamp function corresponding to the given database type.
     */
    public static function now(string $db_type): string
    {
        return self::NOW_FUNCTIONS[$db_type] ?? self::NOW_FUNCTIONS['default'];
    }

    /**
     * Returns the appropriate boolean true value for the given database type.
     *
     * @param string $db_type The type of database (e.g., "mysql", "sqlite", etc.)
     * @return string The boolean true value corresponding to the given database type.
     */
    public static function boolTrue(string $db_type): string
    {
        return self::BOOL_TRUE[$db_type] ?? self::BOOL_TRUE['default'];
    }

    /**
     * Returns the appropriate boolean false value for the given database type.
     *
     * @param string $db_type The type of database (e.g., "mysql", "sqlite", etc.)
     * @return string The boolean false value corresponding to the given database type.
     */
    public static function boolFalse(string $db_type): string
    {
        return self::BOOL_FALSE[$db_type] ?? self::BOOL_FALSE['default'];
    }

    /**
     * Returns the appropriate date subtraction expression for the given database type.
     *
     * @param string $db_type The type of database (e.g., "mysql", "sqlite", etc.)
     * @param int $seconds The number of seconds to subtract from current time
     * @return string The date subtraction expression corresponding to the given database type.
     */
    public static function dateSubtract(string $db_type, int $seconds): string
    {
        $template = self::DATE_SUBTRACT_FUNCTIONS[$db_type] ?? self::DATE_SUBTRACT_FUNCTIONS['default'];
        return str_replace(':seconds', (string) $seconds, $template);
    }

    /**
     * Returns the appropriate string concatenation function for the given database type.
     *
     * @param string $db_type The type of database (e.g., "mysql", "sqlite", etc.)
     * @param array $values The values to concatenate
     * @return string The concatenation expression corresponding to the given database type.
     */
    public static function concat(string $db_type, array $values): string
    {
        $func = self::CONCAT_FUNCTIONS[$db_type] ?? self::CONCAT_FUNCTIONS['default'];

        if ($db_type === 'sqlite') {
            // SQLite uses || operator for concatenation
            return implode(' || ', $values);
        } else {
            // MySQL, PostgreSQL use CONCAT function
            return $func . '(' . implode(', ', $values) . ')';
        }
    }

    /**
     * Handles SQL mode for MySQL database connection by disabling 'ONLY_FULL_GROUP_BY' if needed.
     *
     * @param object $db The database connection object
     * @param string $db_type The database type
     * @return string The original SQL mode if modified, or an empty string if no change was needed or not using MySQL.
     */
    public static function handleSqlMode(object $db, string $db_type): string
    {
        $originalSqlMode = '';

        if ($db_type === 'mysql') {
            // Read the session mode, not the global one. The two diverge under init_connect
            // or a connection proxy, and the affected queries run in this session.
            $stmt = $db->query("SELECT @@SESSION.sql_mode");
            $result = $stmt->fetch();
            $originalSqlMode = $result[0] ?? '';

            if (str_contains($originalSqlMode, 'ONLY_FULL_GROUP_BY')) {
                // Drop the mode by list membership; a substring replace misses it when it is
                // last in the list or the only mode, leaving it silently enabled.
                $modes = array_diff(array_map('trim', explode(',', $originalSqlMode)), ['', 'ONLY_FULL_GROUP_BY']);
                $db->exec("SET SESSION sql_mode = '" . implode(',', $modes) . "'");
            } else {
                $originalSqlMode = '';
            }
        }
        return $originalSqlMode;
    }

    /**
     * Converts a PHP boolean value to the appropriate integer for database storage.
     *
     * @param bool $value The boolean value to convert
     * @return int 1 for true, 0 for false
     */
    public static function boolValue(bool $value): int
    {
        return $value ? 1 : 0;
    }

    /**
     * Converts a database boolean value to integer (handles PostgreSQL 't'/'f' strings).
     *
     * PostgreSQL stores boolean columns as true/false and PDO returns them as 't'/'f' strings.
     * MySQL stores them as TINYINT(1) and PDO may return integers (0/1) or strings ('0'/'1').
     * SQLite stores them as INTEGER and PDO returns integers (0/1).
     * This method normalizes all formats to 0 or 1.
     *
     * @param mixed $value The database value (can be int, bool, or string 't'/'f'/'0'/'1')
     * @return int 1 for true values ('t', true, 1, '1'), 0 for false values ('f', false, 0, '0', null)
     */
    public static function boolFromDb(mixed $value): int
    {
        // Handle null
        if ($value === null) {
            return 0;
        }

        // Handle PostgreSQL 't'/'f' strings
        if ($value === 't' || $value === 'true') {
            return 1;
        }
        if ($value === 'f' || $value === 'false') {
            return 0;
        }

        // Handle boolean
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        // Handle string numerics (MySQL TINYINT(1) can return '0'/'1' strings)
        if (is_string($value) && is_numeric($value)) {
            return (int)$value !== 0 ? 1 : 0;
        }

        // Handle numeric (MySQL/SQLite integers)
        if (is_numeric($value)) {
            return (int)$value !== 0 ? 1 : 0;
        }

        // Fallback for any other truthy/falsy value
        return $value ? 1 : 0;
    }

    /**
     * Returns the appropriate GROUP_CONCAT expression for the given database type.
     *
     * @param string $db_type The type of database (e.g., "mysql", "sqlite", "pgsql")
     * @param string $column The column to aggregate
     * @param string $separator The separator between values (default: ', ')
     * @return string The GROUP_CONCAT expression corresponding to the given database type.
     */
    public static function groupConcat(string $db_type, string $column, string $separator = ', '): string
    {
        $func = self::GROUP_CONCAT_FUNCTIONS[$db_type] ?? self::GROUP_CONCAT_FUNCTIONS['default'];

        if ($db_type === 'pgsql' || $db_type === 'sqlite') {
            // PostgreSQL STRING_AGG and SQLite GROUP_CONCAT take the separator as a second argument
            return $func . '(' . $column . ", '" . $separator . "')";
        } else {
            // MySQL uses GROUP_CONCAT(column SEPARATOR 'sep')
            return $func . '(' . $column . " SEPARATOR '" . $separator . "')";
        }
    }

    /**
     * Restores the original SQL mode for the MySQL database connection if needed.
     *
     * @param object $db The database connection object
     * @param string $db_type The database type
     * @param string $originalSqlMode The original SQL mode to be restored.
     * @return void
     */
    public static function restoreSqlMode(object $db, string $db_type, string $originalSqlMode): void
    {
        if ($db_type === 'mysql' && $originalSqlMode !== '') {
            $db->exec("SET SESSION sql_mode = '$originalSqlMode'");
        }
    }

    /**
     * Returns the expression to cast a record ID column to string for comparison
     * against record_comment_links.record_id. Only for ASCII-safe values (record IDs);
     * non-ASCII characters would be mangled on MySQL/MariaDB.
     *
     * @param string $db_type The type of database (e.g., "mysql", "sqlite", "pgsql")
     * @param string $column The column to cast
     * @return string The CAST expression corresponding to the given database type.
     */
    public static function castToString(string $db_type, string $column): string
    {
        return match ($db_type) {
            'sqlite' => "CAST($column AS TEXT)",
            'pgsql' => "CAST($column AS VARCHAR)",
            // ascii matches record_comment_links.record_id; a bare CAST takes the connection
            // collation, which MariaDB 11.6+ uca1400 defaults refuse to compare with ascii
            default => "CAST($column AS CHAR CHARACTER SET ascii)",
        };
    }

    /**
     * Returns the expression to check if a column contains only digits (is numeric string).
     *
     * Used to distinguish between record IDs (numeric) and legacy usernames (non-numeric)
     * in the comments.account field.
     *
     * @param string $db_type The type of database (e.g., "mysql", "sqlite", "pgsql")
     * @param string $column The column to check
     * @return string The expression that returns true if column contains only digits
     */
    public static function isNumericString(string $db_type, string $column): string
    {
        return match ($db_type) {
            'sqlite' => "$column GLOB '[0-9]*' AND $column NOT GLOB '*[^0-9]*'",
            'pgsql' => "$column ~ '^[0-9]+$'",
            default => "$column REGEXP '^[0-9]+$'",
        };
    }

    /**
     * Escape LIKE wildcards (`%`, `_`) in a user-supplied value so it matches
     * literally. Uses `!` as the escape character (a backslash escape clause is
     * unsafe to embed as a string literal across MySQL/PostgreSQL/SQLite), so the
     * query must pair this with `LIKE ? ESCAPE '!'`. Append/prepend `%` to the
     * returned value for the intended wildcard positions.
     *
     * @param string $value The raw value to embed in a LIKE pattern
     * @return string The value with `!`, `%` and `_` escaped by `!`
     */
    public static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * A condition matching the audit-line field `<field>:<value>` as a whole field: at the
     * start, in the middle or at the end of the event, so `password_reset` does not match
     * `password_reset_request`, `user:alice` does not match `target_user:alice`, and a field
     * that ends its line (`operation:logout`) is found. Binds four patterns named
     * `:<prefix>0` to `:<prefix>3` into $params as [value, PDO type]. The value is escaped
     * here; a caller encoding it for the line (AuditLineValue::user) does so first.
     *
     * @param array<string, array{0: string, 1: int}> $params
     */
    public static function fieldCondition(string $column, string $field, string $value, array &$params, string $prefix): string
    {
        $token = $field . ':' . self::escapeLike($value);
        $patterns = [$token, $token . ' %', '% ' . $token, '% ' . $token . ' %'];
        $parts = [];
        foreach ($patterns as $i => $pattern) {
            $params[':' . $prefix . $i] = [$pattern, \PDO::PARAM_STR];
            $parts[] = $column . ' LIKE :' . $prefix . $i . " ESCAPE '!'";
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * The same whole-field match as fieldCondition() for a value that is an SQL expression
     * (a column), already escaped for LIKE with `!`. Binds nothing.
     */
    public static function fieldConditionForExpression(string $dbType, string $column, string $field, string $escapedValueSql): string
    {
        $token = "'" . $field . ":'";
        $patterns = [
            self::concat($dbType, [$token, $escapedValueSql]),
            self::concat($dbType, [$token, $escapedValueSql, "' %'"]),
            self::concat($dbType, ["'% '", $token, $escapedValueSql]),
            self::concat($dbType, ["'% '", $token, $escapedValueSql, "' %'"]),
        ];
        $parts = [];
        foreach ($patterns as $pattern) {
            $parts[] = $column . ' LIKE ' . $pattern . " ESCAPE '!'";
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * The operation field as a whole field; see fieldCondition(). Placeholders are
     * `:<prefix>0` to `:<prefix>3`.
     *
     * @param array<string, array{0: string, 1: int}> $params
     */
    public static function operationFieldCondition(string $column, string $operation, array &$params, string $prefix = 'op'): string
    {
        return self::fieldCondition($column, 'operation', $operation, $params, $prefix);
    }

    /**
     * Returns a collation clause that forces a byte-exact string comparison,
     * to be appended to a column reference in a WHERE clause (e.g.
     * "oidc_subject" . self::binaryCollation($db_type) . " = ?").
     *
     * MySQL/MariaDB default to case- and accent-insensitive collations, so
     * external identity values (OIDC/SAML subjects) that must match one-for-one
     * need an explicit binary collation. PostgreSQL and SQLite compare strings
     * byte-exact by default and need no clause.
     *
     * @param string|null $db_type The type of database (e.g., "mysql", "sqlite", etc.)
     * @return string The collation clause, or an empty string when not needed.
     */
    public static function binaryCollation(?string $db_type): string
    {
        return match ($db_type) {
            'mysql', 'mysqli' => ' COLLATE utf8mb4_bin',
            default => '',
        };
    }

    /**
     * Builds an equality predicate for an identity value (username, email, an
     * SSO-mapped group/template name) that must match case-insensitively yet
     * accent-exact. MySQL/MariaDB fold accents in their default collation, so
     * case is folded explicitly and the result compared byte-for-byte. The column
     * is converted to utf8mb4 first so the binary collation is valid even on older
     * installs whose columns are still latin1 or utf8mb3. PostgreSQL and SQLite
     * already compare byte-exact, so their existing comparison is left unchanged -
     * the fix is a no-op there because they were never affected.
     *
     * @param string|null $db_type The type of database (e.g., "mysql", "sqlite", etc.)
     * @param string $column The column reference to compare
     * @param string $placeholder The bound-parameter placeholder (e.g. "?" or ":name")
     * @return string The WHERE-clause predicate
     */
    public static function accentSensitiveEquals(?string $db_type, string $column, string $placeholder = '?'): string
    {
        return match ($db_type) {
            'mysql', 'mysqli' => "LOWER(CONVERT($column USING utf8mb4)) COLLATE utf8mb4_bin = LOWER($placeholder)",
            default => "$column = $placeholder",
        };
    }

    /**
     * Column reference that compares byte-for-byte, for a secret that must match
     * exactly. MySQL/MariaDB compare through a case-insensitive collation by
     * default; BINARY restores the byte comparison whatever the column's charset,
     * which binaryCollation() cannot promise on a latin1 or utf8mb3 column.
     * PostgreSQL and SQLite compare bytes already.
     *
     * @param string|null $db_type The type of database (e.g., "mysql", "sqlite", etc.)
     * @param string $column The column reference to compare
     * @return string The column reference to use in the comparison
     */
    public static function binaryCompare(?string $db_type, string $column): string
    {
        return match ($db_type) {
            'mysql', 'mysqli' => "BINARY $column",
            default => $column,
        };
    }

    /**
     * Whether SELECT DISTINCT may ORDER BY an expression over selected columns
     * that is not itself in the select list. PostgreSQL rejects it ("ORDER BY
     * expressions must appear in select list"); MySQL and SQLite allow it.
     *
     * @param string|null $db_type The type of database (e.g., "mysql", "sqlite", etc.)
     * @return bool
     */
    public static function distinctAllowsOrderByExpression(?string $db_type): bool
    {
        return $db_type !== 'pgsql';
    }

    /**
     * Equality that ignores case but not accents on every backend, for values
     * like email addresses where User@x and user@x are one identity.
     *
     * @param string|null $db_type The type of database (e.g., "mysql", "sqlite", etc.)
     * @param string $column The column reference to compare
     * @param string $placeholder The bound-parameter placeholder (e.g. "?" or ":name")
     * @return string The WHERE-clause predicate
     */
    public static function caseInsensitiveEquals(?string $db_type, string $column, string $placeholder = '?'): string
    {
        return match ($db_type) {
            'mysql', 'mysqli' => self::accentSensitiveEquals($db_type, $column, $placeholder),
            default => "LOWER($column) = LOWER($placeholder)",
        };
    }

    /**
     * LIKE operator that ignores case on every backend. PostgreSQL LIKE is
     * case-sensitive, while MySQL (_ci collations) and SQLite (ASCII) are not.
     *
     * @param string|null $db_type The type of database (e.g., "mysql", "sqlite", etc.)
     * @return string The operator to put between the column and the pattern
     */
    public static function caseInsensitiveLike(?string $db_type): string
    {
        return $db_type === 'pgsql' ? 'ILIKE' : 'LIKE';
    }

    /**
     * Whether the error is a missing column, as on a schema that predates the column's update.
     * Covers MySQL, PostgreSQL and SQLite.
     */
    public static function isMissingColumn(PDOException $e): bool
    {
        $code = (string)$e->getCode();
        return $code === '42S22' || $code === '42703' || str_contains(strtolower($e->getMessage()), 'no such column');
    }

    /**
     * Whether the error is a missing table, so read paths can degrade on an install whose
     * PHP code was deployed before its SQL update ran. Covers MySQL, PostgreSQL and SQLite.
     */
    public static function isMissingTable(PDOException $e): bool
    {
        $code = (string)$e->getCode();
        if ($code === '42S02' || $code === '42P01') {
            return true;
        }
        $message = strtolower($e->getMessage());
        return str_contains($message, 'no such table')
            || str_contains($message, "doesn't exist")
            || str_contains($message, 'does not exist')
            || str_contains($message, 'undefined table');
    }

    /**
     * Whether the table exists, read from the catalog so a missing table never raises an error
     * (which would abort an open PostgreSQL transaction). Covers MySQL, PostgreSQL and SQLite.
     */
    public static function tableExists(PDO $db, string $table): bool
    {
        $sql = match ($db->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'mysql' => 'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t',
            'pgsql' => 'SELECT 1 FROM information_schema.tables WHERE table_schema = ANY (current_schemas(false)) AND table_name = :t',
            default => "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t",
        };
        $stmt = $db->prepare($sql);
        $stmt->execute([':t' => $table]);

        return $stmt->fetchColumn() !== false;
    }
}
