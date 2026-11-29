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
        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number', 120)->unique();
            $table->string('name');
            $table->string('provider');
            $table->string('type', 40)->index();
            $table->string('status', 40)->index();
            $table->date('starts_on');
            $table->date('ends_on')->nullable()->index();
            $table->date('notice_due_on')->nullable()->index();
            $table->unsignedTinyInteger('notice_months')->default(0);
            $table->unsignedTinyInteger('renewal_months')->default(0);
            $table->string('billing_interval', 40);
            $table->unsignedBigInteger('amount_cents');
            $table->foreignId('asset_id')->nullable()->constrained()->restrictOnDelete();
            $table->text('note')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contracts');
    }
};
