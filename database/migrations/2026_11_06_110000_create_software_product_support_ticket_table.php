<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('software_product_support_ticket', function (Blueprint $table): void {
            $table->foreignId('software_product_id')->constrained(indexName: 'software_ticket_software_foreign')->restrictOnDelete();
            $table->foreignId('support_ticket_id')->constrained(indexName: 'software_ticket_ticket_foreign')->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['software_product_id', 'support_ticket_id'], 'software_ticket_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('software_product_support_ticket');
    }
};
