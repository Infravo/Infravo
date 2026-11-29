<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('subnets', function (Blueprint $table) {
            $table->json('allocation_ranges')->nullable();
        });
        Schema::table('ip_addresses', function (Blueprint $table) {
            $table->string('allocation_type', 10)->nullable()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ip_addresses', function (Blueprint $table) {
            $table->dropIndex(['allocation_type']);
            $table->dropColumn('allocation_type');
        });
        Schema::table('subnets', function (Blueprint $table) {
            $table->dropColumn('allocation_ranges');
        });
    }
};
