<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_inbox_items', function (Blueprint $table): void {
            $table->id();
            $table->string('original_filename');
            $table->string('source_path');
            $table->string('mime_type', 100);
            $table->char('sha256', 64)->unique();
            $table->string('source')->default('upload');
            $table->string('status')->default('received')->index();
            $table->string('sender')->nullable();
            $table->string('subject')->nullable();
            $table->string('message_id', 1000)->nullable();
            $table->string('email_path')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->text('extracted_text')->nullable();
            $table->json('suggested_data')->nullable();
            $table->string('extraction_method')->nullable();
            $table->string('error')->nullable();
            $table->uuid('processing_token')->nullable();
            $table->foreignId('document_approval_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('uploaded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('invoice_mailbox_cursors', function (Blueprint $table): void {
            $table->id();
            $table->char('mailbox_key', 64)->unique();
            $table->text('cursor')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
        });
        Schema::table('document_approvals', function (Blueprint $table): void {
            $table->json('budget_allocations')->nullable();
            $table->date('service_on')->nullable();
            $table->string('source_currency', 3)->default('EUR');
            $table->unsignedBigInteger('source_net_cents')->nullable();
            $table->unsignedBigInteger('source_gross_cents')->nullable();
            $table->decimal('exchange_rate', 18, 8)->nullable();
        });
        Schema::table('budget_expenses', function (Blueprint $table): void {
            $table->string('document_allocation_key')->nullable()->unique();
            $table->string('kind')->default('expense');
        });
    }

    public function down(): void
    {
        Schema::table('budget_expenses', fn (Blueprint $table) => $table->dropColumn(['document_allocation_key', 'kind']));
        Schema::table('document_approvals', fn (Blueprint $table) => $table->dropColumn(['budget_allocations', 'service_on', 'source_currency', 'source_net_cents', 'source_gross_cents', 'exchange_rate']));
        Schema::dropIfExists('invoice_mailbox_cursors');
        Schema::dropIfExists('invoice_inbox_items');
    }
};
