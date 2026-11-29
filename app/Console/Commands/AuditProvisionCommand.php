<?php

namespace App\Console\Commands;

use App\Services\Audit\AuditSchema;
use Illuminate\Console\Command;

class AuditProvisionCommand extends Command
{
    protected $signature = 'audit:provision';

    protected $description = 'Prints the SQL for the schema, table, triggers and writing user of the audit log (MySQL, to be run as administrator)';

    public function handle(): int
    {
        $schema = (string) config('database.connections.mysql_audit.database');
        $user = (string) config('database.connections.mysql_audit.username');
        $password = (string) config('database.connections.mysql_audit.password');
        if ($schema === '' || $user === '' || $password === '') {
            $this->error('AUDIT_DB_DATABASE, AUDIT_DB_USERNAME and AUDIT_DB_PASSWORD must be set.');

            return self::FAILURE;
        }
        $quote = fn (string $value): string => "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
        $identifier = '`'.str_replace('`', '``', $schema).'`';
        $table = config('audit.table');

        $this->line('CREATE DATABASE IF NOT EXISTS '.$identifier.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;');
        $this->line('USE '.$identifier.';');
        foreach (AuditSchema::statements('mysql', $table) as $statement) {
            $this->line(preg_replace('/\s+/', ' ', $statement).';');
        }
        $this->line('CREATE USER IF NOT EXISTS '.$quote($user).'@\'%\' IDENTIFIED BY '.$quote($password).';');
        $this->line('ALTER USER '.$quote($user).'@\'%\' IDENTIFIED BY '.$quote($password).';');
        $this->line('REVOKE ALL PRIVILEGES, GRANT OPTION FROM '.$quote($user).'@\'%\';');
        $this->line('GRANT SELECT, INSERT ON '.$identifier.'.`'.$table.'` TO '.$quote($user).'@\'%\';');
        $this->line('FLUSH PRIVILEGES;');

        return self::SUCCESS;
    }
}
