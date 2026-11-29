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
        Schema::create('task_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_id')->constrained('tasks')->cascadeOnDelete();
            $table->foreignId('target_id')->constrained('tasks')->cascadeOnDelete();
            $table->enum('type', ['blocker', 'linked']);
            $table->timestamps();
            $table->unique(['source_id', 'target_id', 'type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_links');
    }
};
