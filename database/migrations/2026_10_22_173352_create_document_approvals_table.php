<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('document_approvals', function (Blueprint $table) {
            $table->id();
            $table->string('number')->unique();
            $table->string('title');
            $table->string('type', 20);
            $table->string('status', 40)->default('draft')->index();
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('created_by_name');
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reviewer_name')->nullable();
            $table->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('accountant_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('external_service_provider_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('procurement_request_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('contract_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('supplier_name');
            $table->string('reference', 120);
            $table->string('invoice_key', 64)->nullable()->unique();
            $table->string('cost_center', 120);
            $table->unsignedBigInteger('net_cents');
            $table->unsignedBigInteger('gross_cents');
            $table->string('currency', 3)->default('EUR');
            $table->date('issued_on');
            $table->date('valid_until')->nullable()->index();
            $table->date('payment_due_on')->nullable();
            $table->date('discount_due_on')->nullable();
            $table->date('review_due_on')->index();
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->unsignedBigInteger('approved_decision_id')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('approval_requested_at')->nullable();
            $table->json('review_snapshot')->nullable();
            $table->text('it_note')->nullable();
            $table->string('fulfillment_reference')->nullable();
            $table->foreignId('fulfilled_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('fulfilled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->index(['supplier_name', 'reference', 'type']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_approvals');
    }
};
