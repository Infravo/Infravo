<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deadline_reminders', function (Blueprint $table): void {
            $table->id();
            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id');
            $table->string('kind', 30);
            $table->date('due_on');
            $table->unsignedSmallInteger('stage');
            $table->timestamp('sent_at');
            $table->timestamps();
            $table->unique(['subject_type', 'subject_id', 'kind', 'due_on', 'stage'], 'deadline_reminders_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deadline_reminders');
    }
};
