<?php

namespace Tests\Feature;

use App\Filament\Resources\BudgetLines\Pages\ListBudgetLines;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class BudgetSpreadsheetGridTest extends TestCase
{
    use RefreshDatabase;

    private function editor(bool $write = true): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:Budget', 'View:Budget', 'ViewAny:BudgetLine', 'View:BudgetLine', ...($write ? ['Update:BudgetLine'] : [])] as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        return $user;
    }

    public function test_explicit_grid_save_uses_exact_eur_and_model_audit_events(): void
    {
        $line = BudgetLine::factory()->create();
        $user = $this->editor();
        $key = (string) $line->id;
        Livewire::test(ListBudgetLines::class)->call('toggleSpreadsheetGrid', true)->call('saveSpreadsheetGrid', [$key => ['planned_eur' => '1234,56', 'name' => 'Neuer Plan']])
            ->assertReturned(['saved' => [$key], 'errors' => [], 'values' => [$key => ['planned_eur' => '1234.56', 'name' => 'Neuer Plan']]]);
        $this->assertSame(123456, $line->fresh()->planned_cents);
        $event = Activity::forSubject($line)->forEvent('updated')->sole();
        $this->assertSame($user->id, $event->causer_id);
        $this->assertSame(123456, $event->attribute_changes['attributes']['planned_cents']);
    }

    public function test_invalid_money_rolls_back_the_whole_grid_batch(): void
    {
        $first = BudgetLine::factory()->create();
        $second = BudgetLine::factory()->create();
        $this->editor();
        Livewire::test(ListBudgetLines::class)->call('toggleSpreadsheetGrid', true)->call('saveSpreadsheetGrid', [(string) $first->id => ['name' => 'Must roll back'], (string) $second->id => ['planned_eur' => '1.001']]);
        $this->assertNotSame('Must roll back', $first->fresh()->name);
        $this->assertSame(100000, $second->fresh()->planned_cents);
        $this->assertSame(0, Activity::query()->where('subject_type', BudgetLine::class)->where('event', 'updated')->count());
    }

    public function test_reader_and_revoked_editor_cannot_save_grid_values(): void
    {
        $line = BudgetLine::factory()->create();
        $user = $this->editor();
        $page = Livewire::test(ListBudgetLines::class)->call('toggleSpreadsheetGrid', true);
        $user->revokePermissionTo('Update:BudgetLine');
        $page->call('saveSpreadsheetGrid', [(string) $line->id => ['planned_eur' => '99.99']]);
        $this->assertSame(100000, $line->fresh()->planned_cents);
    }

    public function test_grid_rejects_an_unexposed_budget_reference_and_its_other_changes(): void
    {
        $line = BudgetLine::factory()->create();
        $other = Budget::factory()->create();
        $this->editor();
        Livewire::test(ListBudgetLines::class)->call('toggleSpreadsheetGrid', true)->call('saveSpreadsheetGrid', [(string) $line->id => ['budget_id' => $other->id, 'name' => 'Forged']]);
        $this->assertNotSame('Forged', $line->fresh()->name);
        $this->assertNotSame($other->id, $line->fresh()->budget_id);
    }
}
