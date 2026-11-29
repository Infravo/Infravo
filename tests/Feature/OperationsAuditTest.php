<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Contract;
use App\Models\Role;
use App\Models\User;
use App\Spatie5ActivitySource;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LaBoiteACode\FilamentActivityTimeline\Sources\SpatieActivitySource;
use Livewire\Livewire;
use Rmsramos\Activitylog\Resources\Activitylog\Pages\ViewActivitylog;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class OperationsAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_audit_filters_domain_changes_by_corresponding_read_permissions(): void
    {
        $asset = Asset::factory()->create(['name' => 'Allowed asset']);
        $contract = Contract::factory()->create(['name' => 'Forbidden contract']);
        $assetLog = Activity::forSubject($asset)->sole();
        $contractLog = Activity::forSubject($contract)->sole();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:Activity', 'View:Activity', 'ViewAny:Asset', 'View:Asset'] as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($user);
        $this->assertTrue(Activity::query()->whereKey($assetLog->id)->exists());
        $this->assertFalse(Activity::query()->whereKey($contractLog->id)->exists());
        $this->get('/infravo/activitylogs/'.$contractLog->id)->assertNotFound();
        $this->get('/infravo/activitylogs/'.$assetLog->id)->assertOk();
    }

    public function test_domain_timeline_rechecks_record_permission_and_preserves_old_new_values(): void
    {
        $asset = Asset::factory()->create(['name' => 'Vorher']);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:Asset', 'View:Asset', 'Update:Asset'] as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }$this->actingAs($user);
        $asset->update(['name' => 'Nachher']);
        $source = (new Spatie5ActivitySource(SpatieActivitySource::make()))->forRecord($asset);
        $page = $source->paginate(10);
        $this->assertSame('Vorher', $page->entries[0]->properties['old']['name']);
        $this->assertSame('Nachher', $page->entries[0]->properties['attributes']['name']);
        $user->revokePermissionTo('View:Asset');
        $this->expectException(AuthorizationException::class);
        $source->paginate(10);
    }

    public function test_global_audit_cannot_restore_domain_data_even_with_a_forged_restore_action(): void
    {
        $asset = Asset::factory()->create(['name' => 'Vorher']);
        $asset->update(['name' => 'Nachher']);
        $activity = Activity::forSubject($asset)->forEvent('updated')->sole();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:Activity', 'View:Activity', 'ViewAny:Asset', 'View:Asset', 'restore_activitylog'] as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $page = Livewire::test(ViewActivitylog::class, ['record' => $activity->id]);
        $restore = collect($page->instance()->getSchema('form')->getFlatComponents(withHidden: true))
            ->first(fn ($component): bool => $component instanceof Action && $component->getName() === 'restore');
        $this->assertNotNull($restore);
        $this->assertTrue($restore->isDisabled());
        $page->call('mountAction', 'restore', [], ['schemaComponent' => $restore->getSchemaComponent()->getKey()])
            ->assertActionNotMounted()->callMountedAction();
        $this->assertSame('Nachher', $asset->fresh()->name);
        $this->assertDatabaseMissing('activity_log', ['subject_type' => Asset::class, 'subject_id' => $asset->id, 'event' => 'restored']);
    }
}
