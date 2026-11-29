<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DocumentApprovalSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(DocumentPermissionsSeeder::class);
    }
}
