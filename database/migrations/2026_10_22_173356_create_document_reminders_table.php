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
        Schema::create('document_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_approval_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 40);
            $table->date('sent_on');
            $table->unique(['document_approval_id', 'revision', 'recipient_id', 'kind', 'sent_on'], 'document_reminder_once');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_reminders');
    }
};
