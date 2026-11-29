<?php

use App\Models\Asset;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $table): void {
            $table->string('creation_source', 24)->default('manual')->index();
        });
        Schema::table('intune_devices', function (Blueprint $table): void {
            $table->json('managed_asset_values')->nullable();
        });
        DB::table('assets')->update(['creation_source' => 'legacy']);
        DB::table('assets')->whereIn('id', DB::table('activity_log')->select('subject_id')
            ->where('subject_type', Asset::class)->where('log_name', 'intune')->where('event', 'imported'))
            ->update(['creation_source' => 'intune']);
        DB::table('assets')->whereNotNull('procurement_request_item_id')->update(['creation_source' => 'procurement']);
    }

    public function down(): void
    {
        Schema::table('intune_devices', function (Blueprint $table): void {
            $table->dropColumn('managed_asset_values');
        });
        Schema::table('assets', function (Blueprint $table): void {
            $table->dropIndex(['creation_source']);
            $table->dropColumn('creation_source');
        });
    }
};
