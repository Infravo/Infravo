<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['document_approvals', 'contracts', 'procurement_request_items', 'assets'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['document_approvals', 'contracts', 'procurement_request_items', 'assets'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('supplier_id');
            });
        }
    }
};
