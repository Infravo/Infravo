<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('kind', 20)->default('other');
            $table->json('items');
            $table->timestamps();
        });
        $now = now();
        DB::table('task_templates')->insert([
            ['name' => 'Employee onboarding', 'kind' => 'onboarding', 'created_at' => $now, 'updated_at' => $now, 'items' => json_encode([
                'Create user account and mailbox', 'Hand over credentials securely and set up multi-factor authentication', 'Assign groups and permissions by role',
                'Prepare and issue notebook and accessories', 'Assign software and licenses', 'Set up phone and mobile device',
                'Induction and handover protocol', 'Assign the device to the employee in the inventory',
            ], JSON_UNESCAPED_UNICODE)],
            ['name' => 'Employee offboarding', 'kind' => 'offboarding', 'created_at' => $now, 'updated_at' => $now, 'items' => json_encode([
                'Disable the account on the leaving date', 'Forward or archive the mailbox', 'Revoke access, tokens and passwords',
                'Reset mobile devices and remove access', 'Back up data and arrange the handover', 'Remove group memberships and permissions',
                'Document the return of devices', 'Update the inventory',
            ], JSON_UNESCAPED_UNICODE)],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('task_templates');
    }
};
