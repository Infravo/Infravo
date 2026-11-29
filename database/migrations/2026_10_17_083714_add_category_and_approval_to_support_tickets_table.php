<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->string('category', 30)->nullable()->index();
            $table->string('approval_status', 20)->nullable();
            $table->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('approval_revision')->default(0);
            $table->foreignId('approval_decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approval_decided_by_name')->nullable();
            $table->timestamp('approval_decided_at')->nullable();
            $table->text('approval_reason')->nullable();
            $table->index(['approver_id', 'approval_status']);
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropIndex(['approver_id', 'approval_status']);
            $table->dropIndex(['category']);
            $table->dropConstrainedForeignId('approver_id');
            $table->dropConstrainedForeignId('approval_decided_by');
            $table->dropColumn(['category', 'approval_status', 'approval_revision', 'approval_decided_by_name', 'approval_decided_at', 'approval_reason']);
        });
    }
};
