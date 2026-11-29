<?php

use App\Services\Audit\AuditSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * With a separate audit connection (production), `php artisan audit:provision` creates the schema, table, triggers and user;
     * the application user deliberately has no permissions there.
     */
    public function up(): void
    {
        if (config('audit.connection') !== null) {
            return;
        }

        AuditSchema::install(DB::connection(), config('audit.table'));
    }

    public function down(): void
    {
        if (config('audit.connection') === null) {
            DB::connection()->unprepared('DROP TABLE IF EXISTS '.config('audit.table'));
        }
    }
};
