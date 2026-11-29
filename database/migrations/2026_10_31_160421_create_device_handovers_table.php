<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_handovers', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 10)->default('issue');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('recipient_name');
            $table->date('handed_over_on');
            $table->text('note')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('signed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('asset_device_handover', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('device_handover_id')->constrained()->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['device_handover_id', 'asset_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_device_handover');
        Schema::dropIfExists('device_handovers');
    }
};
