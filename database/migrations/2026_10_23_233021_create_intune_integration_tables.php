<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intune_devices', function (Blueprint $table): void {
            $table->id();
            $table->uuid('tenant_id');
            $table->uuid('managed_device_id');
            $table->foreignId('asset_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->json('data');
            $table->timestamp('synced_at');
            $table->boolean('is_present')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'managed_device_id']);
        });
        Schema::create('intune_script_executions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('workflow_wait_id')->unique();
            $table->foreignId('asset_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('requested_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('tenant_id');
            $table->uuid('managed_device_id');
            $table->uuid('script_policy_id');
            $table->string('script_name');
            $table->string('status')->default('queued');
            $table->string('message')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intune_script_executions');
        Schema::dropIfExists('intune_devices');
    }
};
