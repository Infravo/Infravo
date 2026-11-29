<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_titles', fn (Blueprint $table) => $table->unsignedInteger('approval_revision')->default(1));
        Schema::table('users', fn (Blueprint $table) => $table->unsignedInteger('approval_authority_revision')->default(1));
        Schema::table('procurement_requests', function (Blueprint $table): void {
            $table->unsignedTinyInteger('approval_policy_version')->default(1);
            $table->foreignId('approver_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('approval_status', 20)->nullable();
            $table->unsignedInteger('approval_revision')->default(1);
            $table->foreignId('approval_decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('approval_decided_by_name')->nullable();
            $table->timestamp('approval_decided_at')->nullable();
            $table->timestamp('approval_requested_at')->nullable();
            $table->text('approval_reason')->nullable();
            $table->string('approval_fingerprint', 64)->nullable();
            $table->index(['approver_id', 'approval_status']);
        });
        foreach (['procurement_requests', 'support_tickets'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('approval_job_title_id')->nullable()->constrained('job_titles')->restrictOnDelete();
                $table->string('approval_job_title_name')->nullable();
                $table->unsignedInteger('approval_job_title_revision')->nullable();
                $table->unsignedInteger('approval_authority_revision')->nullable();
                $table->unsignedBigInteger('approval_limit_cents')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['procurement_requests', 'support_tickets'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('approval_job_title_id');
                $table->dropColumn(['approval_job_title_name', 'approval_job_title_revision', 'approval_authority_revision', 'approval_limit_cents']);
            });
        }
        Schema::table('procurement_requests', function (Blueprint $table): void {
            $table->dropIndex(['approver_id', 'approval_status']);
            $table->dropConstrainedForeignId('approver_id');
            $table->dropConstrainedForeignId('approval_decided_by');
            $table->dropColumn(['approval_policy_version', 'approval_status', 'approval_revision', 'approval_decided_by_name', 'approval_decided_at', 'approval_requested_at', 'approval_reason', 'approval_fingerprint']);
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('approval_authority_revision'));
        Schema::table('job_titles', fn (Blueprint $table) => $table->dropColumn('approval_revision'));
    }
};
