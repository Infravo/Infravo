<?php

namespace Tests\Feature;

use App\Filament\Resources\SupportTickets\Pages\EditSupportTicket;
use App\Filament\Support\Resources\SupportTickets\Pages\CreateSupportTicket;
use App\Models\Role;
use App\Models\SoftwareProduct;
use App\Models\SupportTicket;
use App\Models\User;
use App\TicketSoftware;
use Database\Seeders\SupportPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class TicketSoftwareTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(string $role, string $panel): User
    {
        $this->seed(SupportPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel($panel));

        return $user;
    }

    private function ticketData(array $extra = []): array
    {
        return ['category' => 'software', 'subject' => 'Programm startet nicht', 'description' => '<p>Fehlermeldung.</p>', 'priority' => 'normal', ...$extra];
    }

    public function test_employee_can_optionally_select_software_when_creating_a_ticket(): void
    {
        $this->signIn('support_user', 'support');
        $word = SoftwareProduct::factory()->create(['name' => 'Textverarbeitung', 'vendor' => 'Beispiel AG']);
        SoftwareProduct::factory()->create(['name' => 'Ignoriert', 'is_ignored' => true]);
        $this->assertSame(['Textverarbeitung · Beispiel AG'], array_values(TicketSoftware::options(true)));

        Livewire::test(CreateSupportTicket::class)->fillForm($this->ticketData())->call('create')->assertHasNoFormErrors();
        $this->assertSame([], SupportTicket::sole()->softwareProducts()->pluck('software_products.id')->all());

        Livewire::test(CreateSupportTicket::class)->fillForm($this->ticketData(['software_ids' => [$word->id]]))->call('create')->assertHasNoFormErrors();
        $ticket = SupportTicket::latest('id')->first();
        $this->assertSame([$word->id], $ticket->softwareProducts()->pluck('software_products.id')->all());
        $this->get('/support/tickets/'.$ticket->id)->assertOk()->assertSee('Affected software')->assertSee('Textverarbeitung')->assertDontSee('/infravo/software');
    }

    public function test_ignored_or_unknown_software_cannot_be_forged_and_no_ticket_is_created(): void
    {
        $this->signIn('support_user', 'support');
        $ignored = SoftwareProduct::factory()->create(['is_ignored' => true]);

        Livewire::test(CreateSupportTicket::class)->fillForm($this->ticketData())->set('data.software_ids', [$ignored->id, 99999])
            ->call('create')->assertHasFormErrors(['software_ids.0']);

        $this->assertDatabaseCount('support_tickets', 0);
        $this->assertDatabaseCount('software_product_support_ticket', 0);
    }

    public function test_agent_can_reload_change_and_clear_ticket_software(): void
    {
        $this->signIn('support_agent', 'infravo');
        $first = SoftwareProduct::factory()->create();
        $second = SoftwareProduct::factory()->create();
        $ticket = SupportTicket::factory()->create();
        $ticket->requester->assignRole(Role::findOrCreate('support_user', 'web'));
        $ticket->softwareProducts()->attach($first);

        $page = Livewire::test(EditSupportTicket::class, ['record' => $ticket->id])->assertFormSet(['software_ids' => [$first->id]])
            ->fillForm(['software_ids' => [$second->id]])->call('save')->assertHasNoFormErrors();
        $this->assertSame([$second->id], $ticket->softwareProducts()->pluck('software_products.id')->all());

        $page->fillForm(['software_ids' => []])->call('save')->assertHasNoFormErrors();
        $this->assertSame([], $ticket->softwareProducts()->pluck('software_products.id')->all());
        $this->assertSame(2, Activity::forSubject($ticket)->forEvent('software_updated')->count());
    }

    public function test_software_with_ticket_history_cannot_be_deleted(): void
    {
        $product = SoftwareProduct::factory()->create();
        SupportTicket::factory()->create()->softwareProducts()->attach($product);

        $this->expectException(ValidationException::class);
        $product->delete();
    }
}
