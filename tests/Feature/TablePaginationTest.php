<?php

namespace Tests\Feature;

use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Resources\Subnets\Pages\ListSubnets;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TablePaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_tables_show_25_rows_per_page_by_default(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);

        foreach ([ListSubnets::class, ListAuditLogs::class] as $page) {
            $table = Livewire::test($page)->assertSet('tableRecordsPerPage', 25)->instance()->getTable();
            $this->assertContains(25, $table->getPaginationPageOptions(), $page);
        }
    }
}
