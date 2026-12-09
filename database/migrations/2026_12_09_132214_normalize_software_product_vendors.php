<?php

use App\Services\Software\SoftwarePublisher;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Intune software import stored some manufacturers as the subject of the app's signing certificate
 * ("CN=Adobe Inc., OU=Acrobat DC, O=Adobe Inc., …"). They are replaced by the manufacturer's name.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('software_products')->where('vendor', 'like', '%=%')->orderBy('id')->get(['id', 'vendor'])
            ->each(function (object $product): void {
                $vendor = SoftwarePublisher::name($product->vendor);
                if ($vendor !== $product->vendor) {
                    DB::table('software_products')->where('id', $product->id)->update(['vendor' => $vendor === null ? null : mb_substr($vendor, 0, 255)]);
                }
            });
    }

    public function down(): void
    {
        //
    }
};
