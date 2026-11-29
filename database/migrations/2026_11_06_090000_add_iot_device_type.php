<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('device_types')->where('code', 'iot')->orWhere('name', 'IoT')->exists()) {
            return;
        }
        DB::table('device_types')->insert(['code' => 'iot', 'name' => 'IoT', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('device_types')->where('code', 'iot')->whereNotIn('code', DB::table('assets')->select('category'))->delete();
    }
};
