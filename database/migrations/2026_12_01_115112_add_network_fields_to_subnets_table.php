<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** How addresses are assigned in the subnet and where it is attached (firewall port, interface and VLAN). */
    public function up(): void
    {
        Schema::table('subnets', function (Blueprint $table): void {
            $table->string('assignment', 20)->nullable()->after('location');
            $table->string('port', 64)->nullable()->after('assignment');
            $table->string('interface', 64)->nullable()->after('port');
            $table->unsignedSmallInteger('vlan_id')->nullable()->after('interface');
            $table->string('vlan_name')->nullable()->after('vlan_id');
        });
    }

    public function down(): void
    {
        Schema::table('subnets', function (Blueprint $table): void {
            $table->dropColumn(['assignment', 'port', 'interface', 'vlan_id', 'vlan_name']);
        });
    }
};
