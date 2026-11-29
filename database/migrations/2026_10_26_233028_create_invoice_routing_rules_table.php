<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_routing_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('supplier_name');
            $table->char('supplier_key', 64);
            $table->string('context', 30);
            $table->string('source_currency', 3);
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cost_center', 120);
            $table->boolean('active')->default(true);
            $table->unsignedInteger('confirmation_count')->default(0);
            $table->foreignId('last_document_id')->nullable()->constrained('document_approvals')->nullOnDelete();
            $table->foreignId('confirmed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_confirmed_at')->nullable();
            $table->timestamps();
            $table->unique(['supplier_key', 'context', 'source_currency'], 'invoice_routing_match_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_routing_rules');
    }
};
