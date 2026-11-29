<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_approvals', function (Blueprint $table): void {
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
        });
        Schema::table('invoice_inbox_items', function (Blueprint $table): void {
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('suggested_approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('routing_rule_id')->nullable()->constrained('invoice_routing_rules')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_inbox_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('routing_rule_id');
            $table->dropConstrainedForeignId('suggested_approver_id');
            $table->dropConstrainedForeignId('department_id');
        });
        Schema::table('document_approvals', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('department_id');
        });
    }
};
