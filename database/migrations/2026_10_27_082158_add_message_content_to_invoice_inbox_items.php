<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_inbox_items', function (Blueprint $table): void {
            $table->string('email_sha256', 64)->nullable();
            $table->longText('email_body_text')->nullable();
            $table->text('email_error')->nullable();
        });

        Schema::table('document_versions', function (Blueprint $table): void {
            $table->longText('email_body_text')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('document_versions', fn (Blueprint $table) => $table->dropColumn('email_body_text'));
        Schema::table('invoice_inbox_items', function (Blueprint $table): void {
            $table->dropColumn(['email_sha256', 'email_body_text', 'email_error']);
        });
    }
};
