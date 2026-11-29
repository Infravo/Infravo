<?php

namespace Tests\Feature;

use App\Filament\Resources\Assets\Pages\ViewAsset;
use App\Filament\Resources\BudgetExpenses\Pages\ViewBudgetExpense;
use App\Filament\Resources\BudgetLines\Pages\ViewBudgetLine;
use App\Filament\Resources\Budgets\Pages\ViewBudget;
use App\Filament\Resources\Contracts\Pages\ViewContract;
use App\Filament\Resources\ExternalServiceProviders\Pages\ViewExternalServiceProvider;
use App\Filament\Resources\ExternalServiceProviders\RelationManagers\ContactsRelationManager;
use App\Filament\Resources\IpAddresses\Pages\ViewIpAddress;
use App\Filament\Resources\Subnets\Pages\ViewSubnet;
use App\Filament\Resources\Tasks\Pages\ViewTask;
use App\Models\Asset;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\ExternalServiceContact;
use App\Models\ExternalServiceProvider;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\Subnet;
use App\Models\Task;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LaBoiteACode\FilamentActivityTimeline\Infolists\ActivityTimelineEntry;
use LaBoiteACode\FilamentActivityTimeline\Widgets\ActivityTimelineWidget;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class RecordHistoryDrawerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    #[DataProvider('detailPages')]
    public function test_detail_drawer_shows_own_old_and_new_values_without_writing_logs(string $model, string $pageClass, string $field): void
    {
        $this->reader(['Asset', 'Contract', 'Subnet', 'IpAddress', 'Task', 'Budget', 'BudgetLine', 'BudgetExpense', 'ExternalServiceProvider', 'ExternalServiceContact']);
        $record = $model::factory()->create([$field => 'Eigener Ausgangswert']);
        $other = $model::factory()->create([
            $field => 'Fremder Ausgangswert',
            ...($record instanceof BudgetExpense ? ['budget_line_id' => $record->budget_line_id] : []),
        ]);
        $record->update([$field => 'Eigener neuer Wert']);
        $other->update([$field => 'Fremder neuer Wert']);
        $count = Activity::count();
        $page = Livewire::withoutLazyLoading()->test($pageClass, ['record' => $record->getKey()])
            ->assertOk()->assertDontSeeLivewire(ActivityTimelineWidget::class);

        $page->call('mountAction', 'recordHistory', ['subject_id' => $other->getKey()], ['recordKey' => $other->getKey()])
            ->assertSeeLivewire(ActivityTimelineWidget::class)
            ->assertMountedActionModalSee(['Eigener Ausgangswert', 'Eigener neuer Wert'])
            ->assertMountedActionModalDontSee(['Fremder Ausgangswert', 'Fremder neuer Wert']);

        $this->assertDatabaseCount('activity_log', $count);
        $this->assertSame('Eigener neuer Wert', $record->fresh()->getAttribute($field));
    }

    public static function detailPages(): array
    {
        return [
            'contracts' => [Contract::class, ViewContract::class, 'name'],
            'assets' => [Asset::class, ViewAsset::class, 'name'],
            'ip addresses' => [IpAddress::class, ViewIpAddress::class, 'note'],
            'subnets' => [Subnet::class, ViewSubnet::class, 'name'],
            'tasks' => [Task::class, ViewTask::class, 'title'],
            'budgets' => [Budget::class, ViewBudget::class, 'name'],
            'budget lines' => [BudgetLine::class, ViewBudgetLine::class, 'name'],
            'expenses' => [BudgetExpense::class, ViewBudgetExpense::class, 'name'],
            'providers' => [ExternalServiceProvider::class, ViewExternalServiceProvider::class, 'name'],
        ];
    }

    public function test_revoked_record_read_permission_blocks_opening_an_existing_page_drawer(): void
    {
        $user = $this->reader(['Contract']);
        $contract = Contract::factory()->create();
        $page = Livewire::test(ViewContract::class, ['record' => $contract->getKey()]);
        $user->revokePermissionTo('View:Contract');

        $page->mountAction('recordHistory')->assertForbidden();
    }

    #[DataProvider('timelineRequests')]
    public function test_open_drawer_rechecks_revoked_read_permission_on_timeline_requests(string $request, array $arguments): void
    {
        $user = $this->reader(['Contract']);
        $contract = Contract::factory()->create();
        $page = Livewire::test(ViewContract::class, ['record' => $contract->getKey()])->mountAction('recordHistory');
        $widget = $this->timeline($page);
        $user->revokePermissionTo('View:Contract');

        $widget->call($request, ...$arguments)->assertForbidden();
    }

    public static function timelineRequests(): array
    {
        return ['load more' => ['loadMore', []], 'filter' => ['filterByEvent', ['updated']]];
    }

    public function test_contact_drawer_keeps_the_contact_subject_and_parent_read_permission(): void
    {
        $user = $this->reader(['ExternalServiceProvider', 'ExternalServiceContact']);
        $provider = ExternalServiceProvider::factory()->create(['name' => 'Firmenname vorher']);
        $contact = ExternalServiceContact::factory()->for($provider, 'provider')->create(['name' => 'Kontakt vorher']);
        $foreign = ExternalServiceContact::factory()->create(['name' => 'Fremder Kontakt vorher']);
        $provider->update(['name' => 'Firmenname nachher']);
        $contact->update(['name' => 'Kontakt nachher']);
        $foreign->update(['name' => 'Fremder Kontakt nachher']);
        $manager = Livewire::withoutLazyLoading()->test(ContactsRelationManager::class, ['ownerRecord' => $provider, 'pageClass' => ViewExternalServiceProvider::class]);
        $manager->mountAction(TestAction::make('view')->table($contact))->assertDontSeeLivewire(ActivityTimelineWidget::class);

        $manager->mountAction('recordHistory')->assertActionMounted([TestAction::make('view')->table($contact), TestAction::make('recordHistory')]);

        $widget = $this->timeline($manager)->assertSee('Kontakt vorher')->assertSee('Kontakt nachher')
            ->assertDontSee('Firmenname vorher')->assertDontSee('Fremder Kontakt vorher');
        $user->revokePermissionTo('View:ExternalServiceProvider');
        $widget->call('loadMore')->assertForbidden();
    }

    private function reader(array $models): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach ($models as $model) {
            foreach (['ViewAny', 'View'] as $ability) {
                $user->givePermissionTo(Permission::findOrCreate($ability.':'.$model, 'web'));
            }
        }
        $this->actingAs($user);

        return $user;
    }

    private function timeline(Testable $page): Testable
    {
        $entry = collect($page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->getFlatComponents())
            ->first(fn ($component): bool => $component instanceof ActivityTimelineEntry);
        $this->assertInstanceOf(ActivityTimelineEntry::class, $entry);

        return Livewire::withoutLazyLoading()->test(ActivityTimelineWidget::class, $entry->getWidgetProps());
    }
}
