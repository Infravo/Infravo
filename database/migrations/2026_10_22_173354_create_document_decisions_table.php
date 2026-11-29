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
        Schema::create('document_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_approval_id')->constrained()->restrictOnDelete();
            $table->foreignId('document_version_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->string('outcome', 30);
            $table->text('reason')->nullable();
            $table->string('fingerprint', 64);
            $table->json('snapshot');
            $table->json('authority');
            $table->unique(['document_approval_id', 'revision']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_decisions');
    }
};
