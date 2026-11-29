<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subnets', function (Blueprint $table): void {
            $table->json('device_type_codes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subnets', function (Blueprint $table): void {
            $table->dropColumn('device_type_codes');
        });
    }
};
