<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('software_licenses', function (Blueprint $table): void {
            $table->unsignedInteger('quantity')->nullable()->after('seats');
            $table->unsignedInteger('pack_size')->default(1)->after('quantity');
            $table->unsignedBigInteger('unit_price_cents')->nullable()->after('pack_size');
        });
        Schema::table('software_products', function (Blueprint $table): void {
            $table->unsignedInteger('required_seats')->nullable()->after('vendor');
        });
    }

    public function down(): void
    {
        Schema::table('software_products', function (Blueprint $table): void {
            $table->dropColumn('required_seats');
        });
        Schema::table('software_licenses', function (Blueprint $table): void {
            $table->dropColumn(['quantity', 'pack_size', 'unit_price_cents']);
        });
    }
};
