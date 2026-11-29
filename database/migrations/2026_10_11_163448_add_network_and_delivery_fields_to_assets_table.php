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
        Schema::table('assets', function (Blueprint $table) {
            $table->string('mac_address_lan', 17)->nullable();
            $table->string('mac_address_wlan', 17)->nullable();
            $table->string('mac_address_dock', 17)->nullable();
            $table->string('network_name')->nullable();
            $table->text('included_accessories')->nullable();
            $table->text('windows_product_key')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->dropColumn(['mac_address_lan', 'mac_address_wlan', 'mac_address_dock', 'network_name', 'included_accessories', 'windows_product_key']);
        });
    }
};
