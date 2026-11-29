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
        Schema::create('budget_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('budget_id')->constrained()->restrictOnDelete();
            $table->string('code', 80);
            $table->string('name');
            $table->string('category', 40)->index();
            $table->unsignedBigInteger('planned_cents');
            $table->foreignId('contract_id')->nullable()->constrained()->restrictOnDelete();
            $table->text('note')->nullable();
            $table->unique(['budget_id', 'code']);
            $table->unique(['budget_id', 'contract_id']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('budget_lines');
    }
};
