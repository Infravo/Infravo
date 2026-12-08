<?php

use App\Models\Asset;
use App\Services\Intune\Inventory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Intune imports used to get "INT-" and a 26-character ULID as asset tag. Tags still in that form get the serial-based tag
 * of new imports; tags changed by hand are left alone. Each change is recorded in the device's change log.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('assets')->where('asset_tag', 'like', 'INT-%')->orderBy('id')->get(['id', 'asset_tag', 'serial_number'])
            ->filter(fn (object $row): bool => preg_match('/^INT-[0-9A-HJKMNP-TV-Z]{26}$/', $row->asset_tag) === 1)
            ->each(function (object $row): void {
                $tag = Inventory::assetTag($row->serial_number, $row->id);
                DB::table('assets')->where('id', $row->id)->update(['asset_tag' => $tag]);
                $asset = Asset::find($row->id);
                activity('assets')->performedOn($asset)->event('updated')
                    ->withChanges(['attributes' => ['asset_tag' => $tag], 'old' => ['asset_tag' => $row->asset_tag]])
                    ->log('Asset tag of the Intune import shortened');
            });
    }

    public function down(): void
    {
        //
    }
};
