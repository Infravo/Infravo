<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budgets', fn (Blueprint $table) => $table->string('amount_basis')->default('unspecified'));
        Schema::table('contracts', function (Blueprint $table): void {
            $table->boolean('automatic_expenses')->default(false);
            $table->date('billing_anchor_on')->nullable();
            $table->string('payment_timing')->default('advance');
            $table->unsignedSmallInteger('payment_offset_days')->default(0);
        });
        Schema::create('contract_rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->date('effective_on');
            $table->string('cost_model')->default('fixed');
            $table->unsignedBigInteger('base_cents')->default(0);
            $table->unsignedBigInteger('unit_cents')->default(0);
            $table->unsignedInteger('quantity')->default(0);
            $table->string('note')->nullable();
            $table->timestamps();
            $table->unique(['contract_id', 'effective_on']);
        });
        Schema::create('contract_charges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->foreignId('budget_line_id')->constrained()->restrictOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->date('due_on')->index();
            $table->unsignedBigInteger('expected_cents');
            $table->json('price_snapshot');
            $table->string('status')->default('scheduled')->index();
            $table->timestamps();
            $table->unique(['contract_id', 'period_start']);
        });
        Schema::table('budget_expenses', function (Blueprint $table): void {
            $table->string('status')->default('confirmed')->index();
            $table->foreignId('contract_charge_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('document_approval_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('due_on')->nullable();
            $table->date('paid_on')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('budgets', fn (Blueprint $table) => $table->dropColumn('amount_basis'));
        Schema::table('budget_expenses', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('contract_charge_id');
            $table->dropConstrainedForeignId('document_approval_id');
            $table->dropConstrainedForeignId('confirmed_by_id');
            $table->dropColumn(['status', 'due_on', 'paid_on', 'confirmed_at']);
        });
        Schema::dropIfExists('contract_charges');
        Schema::dropIfExists('contract_rates');
        Schema::table('contracts', fn (Blueprint $table) => $table->dropColumn(['automatic_expenses', 'billing_anchor_on', 'payment_timing', 'payment_offset_days']));
    }
};
