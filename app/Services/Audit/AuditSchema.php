<?php

namespace App\Services\Audit;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/** Table and trigger definition of the audit log. The `properties` column is deliberately text: JSON columns reorder keys and would break the hash chain. */
final class AuditSchema
{
    public const string IMMUTABLE_MESSAGE = 'audit_logs is immutable';

    /** MySQL error when a user without the SUPER privilege tries to create triggers while binary logging is enabled. */
    private const int MISSING_TRIGGER_PRIVILEGE = 1419;

    /**
     * Creates the table and triggers on the connection. If the MySQL user may not create triggers, they are
     * left out and a warning is logged: the hash chain still reveals changes.
     *
     * @return bool whether the triggers were created
     */
    public static function install(Connection $connection, string $table = 'audit_logs'): bool
    {
        $triggers = true;
        foreach (self::statements($connection->getDriverName(), $table) as $statement) {
            try {
                $connection->unprepared($statement);
            } catch (QueryException $exception) {
                if (! str_starts_with($statement, 'CREATE TRIGGER') || ($exception->errorInfo[1] ?? null) !== self::MISSING_TRIGGER_PRIVILEGE) {
                    throw $exception;
                }
                $triggers = false;
            }
        }
        if (! $triggers) {
            Log::warning('Audit log created without protection triggers: the database user lacks the privilege to create triggers. For full protection, set up a dedicated audit connection with `php artisan audit:provision`.');
        }

        return $triggers;
    }

    /** @return list<string> */
    public static function statements(string $driver, string $table = 'audit_logs'): array
    {
        return $driver === 'sqlite' ? self::sqlite($table) : self::mysql($table);
    }

    /** @return list<string> */
    private static function mysql(string $table): array
    {
        $message = self::IMMUTABLE_MESSAGE;

        return [
            "CREATE TABLE IF NOT EXISTS `{$table}` (
                seq BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                occurred_at DATETIME(6) NOT NULL,
                event VARCHAR(100) NOT NULL,
                category VARCHAR(30) NOT NULL,
                severity VARCHAR(10) NOT NULL,
                actor_id BIGINT UNSIGNED NULL,
                actor_name VARCHAR(255) NULL,
                actor_email VARCHAR(255) NULL,
                ip_address VARCHAR(45) NULL,
                user_agent VARCHAR(255) NULL,
                subject_type VARCHAR(100) NULL,
                subject_id VARCHAR(64) NULL,
                subject_label VARCHAR(255) NULL,
                description VARCHAR(500) NOT NULL,
                properties MEDIUMTEXT NULL,
                prev_hash CHAR(64) NOT NULL,
                hash CHAR(64) NOT NULL,
                INDEX {$table}_occurred_at_index (occurred_at),
                INDEX {$table}_event_index (event),
                INDEX {$table}_category_index (category),
                INDEX {$table}_actor_id_index (actor_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TRIGGER IF NOT EXISTS {$table}_no_update BEFORE UPDATE ON `{$table}` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'",
            "CREATE TRIGGER IF NOT EXISTS {$table}_no_delete BEFORE DELETE ON `{$table}` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'",
        ];
    }

    /** @return list<string> */
    private static function sqlite(string $table): array
    {
        $message = self::IMMUTABLE_MESSAGE;

        return [
            "CREATE TABLE IF NOT EXISTS \"{$table}\" (
                seq INTEGER NOT NULL PRIMARY KEY,
                occurred_at TEXT NOT NULL,
                event TEXT NOT NULL,
                category TEXT NOT NULL,
                severity TEXT NOT NULL,
                actor_id INTEGER NULL,
                actor_name TEXT NULL,
                actor_email TEXT NULL,
                ip_address TEXT NULL,
                user_agent TEXT NULL,
                subject_type TEXT NULL,
                subject_id TEXT NULL,
                subject_label TEXT NULL,
                description TEXT NOT NULL,
                properties TEXT NULL,
                prev_hash TEXT NOT NULL,
                hash TEXT NOT NULL
            )",
            "CREATE INDEX IF NOT EXISTS {$table}_occurred_at_index ON \"{$table}\" (occurred_at)",
            "CREATE INDEX IF NOT EXISTS {$table}_event_index ON \"{$table}\" (event)",
            "CREATE INDEX IF NOT EXISTS {$table}_actor_id_index ON \"{$table}\" (actor_id)",
            "CREATE TRIGGER IF NOT EXISTS {$table}_no_update BEFORE UPDATE ON \"{$table}\" BEGIN SELECT RAISE(ABORT, '{$message}'); END",
            "CREATE TRIGGER IF NOT EXISTS {$table}_no_delete BEFORE DELETE ON \"{$table}\" BEGIN SELECT RAISE(ABORT, '{$message}'); END",
        ];
    }
}
