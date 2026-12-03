<?php

use App\IpNetwork;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Numeric sort key, so that 192.0.2.2 sorts before 192.0.2.10. Safe to repeat: the column is added once and only rows without a key are filled.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('ip_addresses', 'address_sort')) {
            Schema::table('ip_addresses', function (Blueprint $table): void {
                $table->string('address_sort', 33)->nullable()->after('address')->index();
            });
        }

        DB::table('ip_addresses')->whereNull('address_sort')->select(['id', 'address'])->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                try {
                    $key = IpNetwork::sortKey($row->address);
                } catch (InvalidArgumentException) {
                    continue;
                }
                DB::table('ip_addresses')->where('id', $row->id)->update(['address_sort' => $key]);
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('ip_addresses', 'address_sort')) {
            Schema::table('ip_addresses', function (Blueprint $table): void {
                $table->dropIndex(['address_sort']);
                $table->dropColumn('address_sort');
            });
        }
    }
};
