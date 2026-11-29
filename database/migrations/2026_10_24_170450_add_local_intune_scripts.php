<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intune_scripts', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->longText('script_content');
            $table->string('run_as_account')->default('system');
            $table->boolean('run_as_32_bit')->default(false);
            $table->boolean('enabled')->default(true);
            $table->json('publications')->nullable();
            $table->timestamps();
        });
        Schema::table('intune_script_executions', function (Blueprint $table): void {
            $table->uuid('script_policy_id')->nullable()->change();
            $table->foreignId('local_script_id')->nullable()->constrained('intune_scripts')->nullOnDelete();
            $table->longText('script_snapshot')->nullable();
            $table->string('script_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('intune_script_executions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('local_script_id');
            $table->dropColumn(['script_snapshot', 'script_hash']);
        });
        Schema::dropIfExists('intune_scripts');
    }
};
