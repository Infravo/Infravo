<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('directory_users', function (Blueprint $table): void {
            $table->id();
            $table->string('guid', 36)->unique();
            $table->string('sam_account_name')->nullable()->index();
            $table->string('user_principal_name')->nullable()->index();
            $table->string('email')->nullable()->index();
            $table->string('display_name');
            $table->string('department')->nullable();
            $table->string('job_title')->nullable();
            $table->text('distinguished_name');
            $table->boolean('account_enabled')->default(true);
            $table->timestamp('account_expires_at')->nullable();
            $table->timestamp('created_in_directory_at')->nullable();
            $table->timestamp('last_logon_at')->nullable();
            $table->boolean('is_present')->default(true)->index();
            $table->boolean('baseline')->default(false);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('disabled_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('onboarding_task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->foreignId('offboarding_task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('directory_users');
    }
};
