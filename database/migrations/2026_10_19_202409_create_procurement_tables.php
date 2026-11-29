<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procurement_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('number')->unique();
            $table->string('title');
            $table->text('justification')->nullable();
            $table->string('status')->default('draft')->index();
            $table->unsignedInteger('revision')->default(1);
            $table->string('priority')->default('normal');
            $table->date('required_date')->nullable();
            $table->foreignId('requester_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('support_ticket_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->unsignedInteger('support_approval_revision')->nullable();
            $table->foreignId('budget_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('cost_center', 80)->nullable();
            $table->unsignedBigInteger('total_cents')->default(0);
            $table->unsignedBigInteger('approval_threshold_cents')->nullable();
            $table->char('currency', 3)->default('EUR');
            $table->unsignedInteger('sap_request_doc_entry')->nullable()->unique();
            $table->unsignedInteger('sap_request_doc_num')->nullable();
            $table->json('sap_orders')->nullable();
            $table->timestamp('sap_synced_at')->nullable();
            $table->text('sap_last_error')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('approval_reminded_at')->nullable();
            $table->timestamps();
        });
        Schema::create('procurement_request_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('procurement_request_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('category', 40);
            $table->string('description');
            $table->unsignedInteger('quantity_hundredths');
            $table->string('unit', 40)->default('Stk');
            $table->unsignedBigInteger('unit_price_cents');
            $table->string('vendor_name')->nullable();
            $table->string('offer_reference')->nullable();
            $table->text('product_url')->nullable();
            $table->unsignedSmallInteger('term_months')->nullable();
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('sap_item_code', 80)->nullable();
            $table->string('sap_gl_account', 80)->nullable();
            $table->string('sap_vendor_code', 80)->nullable();
            $table->unsignedSmallInteger('sap_line_num')->nullable();
            $table->unsignedInteger('received_hundredths')->default(0);
            $table->timestamps();
        });
        Schema::create('procurement_status_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('procurement_request_id')->constrained()->restrictOnDelete();
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor_name')->nullable();
            $table->text('comment')->nullable();
            $table->json('meta');
            $table->timestamp('created_at');
        });
        Schema::table('support_tickets', fn (Blueprint $table) => $table->string('procurement_fingerprint', 64)->nullable());
        foreach (['assets', 'contracts'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreignId('procurement_request_item_id')->nullable()->constrained()->restrictOnDelete());
        }
    }

    public function down(): void
    {
        foreach (['assets', 'contracts'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('procurement_request_item_id'));
        }
        Schema::table('support_tickets', fn (Blueprint $table) => $table->dropColumn('procurement_fingerprint'));
        Schema::dropIfExists('procurement_status_logs');
        Schema::dropIfExists('procurement_request_items');
        Schema::dropIfExists('procurement_requests');
    }
};
