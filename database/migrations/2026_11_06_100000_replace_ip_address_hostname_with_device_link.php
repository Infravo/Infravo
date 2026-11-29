<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The hostname belongs to the device (network name); the IP address now only refers to it through the device. */
    public function up(): void
    {
        DB::table('ip_addresses')->whereNotNull('hostname')->orderBy('id')->each(function (object $ip): void {
            DB::table('assets')->where('ip_address_id', $ip->id)->whereNull('network_name')->update(['network_name' => $ip->hostname]);
        });
        Schema::table('ip_addresses', function (Blueprint $table): void {
            $table->dropColumn('hostname');
        });
    }

    public function down(): void
    {
        Schema::table('ip_addresses', function (Blueprint $table): void {
            $table->string('hostname')->nullable()->after('status');
        });
    }
};
