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
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->string('asset_tag', 80)->unique();
            $table->string('name');
            $table->string('category', 40);
            $table->string('status', 40)->index();
            $table->string('manufacturer')->nullable();
            $table->string('model')->nullable();
            $table->string('serial_number')->nullable()->index();
            $table->string('location')->nullable();
            $table->string('assigned_to')->nullable();
            $table->string('department')->nullable();
            $table->date('purchased_on')->nullable();
            $table->unsignedBigInteger('purchase_cost_cents')->nullable();
            $table->date('warranty_until')->nullable()->index();
            $table->date('support_until')->nullable()->index();
            $table->foreignId('ip_address_id')->nullable()->unique()->constrained('ip_addresses')->restrictOnDelete();
            $table->text('note')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('assets');
    }
};
