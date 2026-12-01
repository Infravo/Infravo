<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Hostname and purpose for hosts that are not devices in the inventory; a linked device keeps its own network name. */
    public function up(): void
    {
        Schema::table('ip_addresses', function (Blueprint $table): void {
            $table->string('hostname')->nullable()->after('status');
            $table->string('function', 500)->nullable()->after('hostname');
        });
    }

    public function down(): void
    {
        Schema::table('ip_addresses', function (Blueprint $table): void {
            $table->dropColumn(['hostname', 'function']);
        });
    }
};
