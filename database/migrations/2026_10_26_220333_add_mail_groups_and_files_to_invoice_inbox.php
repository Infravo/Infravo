<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_inbox_items', function (Blueprint $table): void {
            $table->dropUnique(['sha256']);
            $table->index('sha256');
            $table->char('mail_key', 64)->nullable()->unique();
            $table->foreignId('split_from_id')->nullable()->constrained('invoice_inbox_items')->restrictOnDelete();
        });
        Schema::create('invoice_inbox_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invoice_inbox_item_id')->constrained()->restrictOnDelete();
            $table->char('source_attachment_key', 64)->nullable()->unique();
            $table->string('original_filename');
            $table->string('source_path');
            $table->string('mime_type', 100);
            $table->char('sha256', 64);
            $table->boolean('is_processable')->default(false);
            $table->string('attachments_status')->default('ready');
            $table->json('attachment_warnings')->nullable();
            $table->timestamps();
        });
        Schema::table('invoice_inbox_items', function (Blueprint $table): void {
            $table->foreignId('primary_file_id')->nullable()->constrained('invoice_inbox_files')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('invoice_inbox_items')->select('sha256')->groupBy('sha256')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new LogicException('This migration can only be rolled back once file hashes used more than once have been resolved.');
        }
        Schema::table('invoice_inbox_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('primary_file_id');
        });
        Schema::dropIfExists('invoice_inbox_files');
        Schema::table('invoice_inbox_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('split_from_id');
            $table->dropColumn('mail_key');
            $table->dropIndex(['sha256']);
            $table->unique('sha256');
        });
    }
};
