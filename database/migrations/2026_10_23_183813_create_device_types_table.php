<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_types', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name')->unique();
            $table->timestamps();
        });
        foreach (['client' => 'Client / Notebook', 'server' => 'Server', 'network' => 'Network device', 'phone' => 'Mobile phone', 'peripheral' => 'Peripheral', 'other' => 'Other'] as $code => $name) {
            DB::table('device_types')->insert(['code' => $code, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        }
        Schema::table('assets', function (Blueprint $table): void {
            $table->foreign('category')->references('code')->on('device_types')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table): void {
            $table->dropForeign(['category']);
        });
        Schema::dropIfExists('device_types');
    }
};
