<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $table): void {
            $table->foreignId('assigned_user_id')->nullable()->index()->constrained('users')->nullOnDelete();
        });
        $users = DB::table('users')->get(['id', 'email'])->groupBy(fn (object $user): string => mb_strtolower(trim($user->email)));
        foreach ($users as $email => $matches) {
            if ($email !== '' && $matches->count() === 1) {
                DB::table('assets')->whereRaw('LOWER(TRIM(assigned_to)) = ?', [$email])->update(['assigned_user_id' => $matches->first()->id]);
            }
        }
        Schema::create('asset_support_ticket', function (Blueprint $table): void {
            $table->foreignId('asset_id')->constrained()->restrictOnDelete();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['asset_id', 'support_ticket_id']);
        });
        foreach (['asset_task' => ['asset_id', 'assets'], 'support_ticket_task' => ['support_ticket_id', 'support_tickets'],
            'contract_task' => ['contract_id', 'contracts'], 'procurement_request_task' => ['procurement_request_id', 'procurement_requests']] as $name => [$column, $parent]) {
            Schema::create($name, function (Blueprint $table) use ($column, $parent): void {
                $table->foreignId('task_id')->constrained()->cascadeOnDelete();
                $table->foreignId($column)->constrained($parent)->cascadeOnDelete();
                $table->timestamps();
                $table->primary(['task_id', $column]);
            });
        }
    }

    public function down(): void
    {
        foreach (['asset_task', 'support_ticket_task', 'contract_task', 'procurement_request_task', 'asset_support_ticket'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('assets', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('assigned_user_id');
        });
    }
};
