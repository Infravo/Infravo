<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_service_provider_software_product', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('external_service_provider_id')->constrained(indexName: 'service_provider_software_provider_foreign')->cascadeOnDelete();
            $table->foreignId('software_product_id')->constrained(indexName: 'service_provider_software_product_foreign')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['external_service_provider_id', 'software_product_id'], 'service_provider_software_product_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_service_provider_software_product');
    }
};
