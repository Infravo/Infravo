<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Pages\Settings;
use App\Filament\Support\Resources\SupportTickets\Pages\CreateSupportTicket;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Outline\OutlineClient;
use Database\Seeders\SupportPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class OutlineIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const string HOST = 'https://wissen.example.test';

    private const string PUBLIC_COLLECTION = '33333333-3333-4333-8333-333333333333';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed(SupportPermissionsSeeder::class);
    }

    private function configure(?string $collection = self::PUBLIC_COLLECTION): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        app(ApplicationSettings::class)->save($admin, ['outline_enabled' => true, 'outline_url' => self::HOST.'/', 'outline_api_token' => 'ol_api_synthetic', 'outline_public_collection_id' => $collection], 0);

        return $admin;
    }

    /** @return array<string, mixed> */
    private function searchResponse(): array
    {
        return ['data' => [
            ['ranking' => 1, 'context' => 'So richten Sie **VPN** neu ein <b>Schritt</b> eins', 'document' => ['id' => 'aaaa1111', 'title' => 'VPN einrichten', 'url' => '/doc/vpn-einrichten-aaaa1111']],
            ['ranking' => 0.5, 'context' => '', 'document' => ['id' => 'bbbb2222', 'title' => 'Drucker <script>x</script>', 'url' => 'https://boese.example.test/phish']],
            ['ranking' => 0.1, 'context' => 'kaputt', 'document' => ['title' => 'Ohne ID']],
        ]];
    }

    public function test_suggestions_use_the_token_collection_scope_and_only_build_links_to_the_configured_host(): void
    {
        $this->configure();
        Http::fake([self::HOST.'/api/documents.search' => Http::response($this->searchResponse())]);

        $articles = app(OutlineClient::class)->suggestions('VPN funktioniert nicht', self::PUBLIC_COLLECTION);

        $this->assertSame(['VPN einrichten', 'Drucker x'], array_column($articles, 'title'));
        $this->assertSame([self::HOST.'/doc/vpn-einrichten-aaaa1111', self::HOST.'/doc/bbbb2222'], array_column($articles, 'url'));
        $this->assertSame('So richten Sie VPN neu ein Schritt eins', $articles[0]['context']);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer ol_api_synthetic') && $request['collectionId'] === self::PUBLIC_COLLECTION && $request['query'] === 'VPN funktioniert nicht');
    }

    public function test_short_queries_disabled_integration_and_outages_return_nothing_without_failing(): void
    {
        $this->assertSame([], app(OutlineClient::class)->suggestions('VPN does not work'));

        $this->configure();
        $this->assertSame([], app(OutlineClient::class)->suggestions('VPN'));
        Http::fake([self::HOST.'/*' => Http::response('', 500)]);
        $this->assertSame([], app(OutlineClient::class)->suggestions('Drucker streikt komplett'));
        Http::assertSentCount(1);
    }

    public function test_results_are_cached_for_a_few_minutes(): void
    {
        $this->configure();
        Http::fake([self::HOST.'/api/documents.search' => Http::response($this->searchResponse())]);

        app(OutlineClient::class)->suggestions('VPN funktioniert nicht');
        app(OutlineClient::class)->suggestions('  vpn   FUNKTIONIERT nicht ');

        Http::assertSentCount(1);
    }

    public function test_employees_only_see_the_public_collection_and_nothing_without_one_while_the_it_sees_everything(): void
    {
        $this->configure(null);
        Http::fake([self::HOST.'/api/documents.search' => Http::response($this->searchResponse())]);
        $employee = User::factory()->create()->assignRole(Role::findOrCreate('support_user', 'web'));
        $this->actingAs($employee);
        Filament::setCurrentPanel(Filament::getPanel('support'));

        Livewire::test(CreateSupportTicket::class)->fillForm(['subject' => 'VPN does not work'])->assertDontSee('VPN einrichten');
        Http::assertNothingSent();

        app(ApplicationSettings::class)->save(User::factory()->create()->assignRole('super_admin'), ['outline_public_collection_id' => self::PUBLIC_COLLECTION], 1);
        Livewire::test(CreateSupportTicket::class)->fillForm(['subject' => 'VPN does not work'])->assertSee('VPN einrichten')->assertSee('Maybe this already helps');
        Http::assertSent(fn (Request $request): bool => $request['collectionId'] === self::PUBLIC_COLLECTION);
    }

    public function test_the_it_sees_matching_articles_on_a_ticket_across_all_collections(): void
    {
        $this->configure(self::PUBLIC_COLLECTION);
        Http::fake([self::HOST.'/api/documents.search' => Http::response($this->searchResponse())]);
        $agent = User::factory()->create()->assignRole(Role::findOrCreate('support_agent', 'web'));
        $ticket = SupportTicket::factory()->create(['subject' => 'VPN funktioniert nicht']);
        $this->actingAs($agent);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        $this->get('/infravo/support-tickets/'.$ticket->id)->assertOk()->assertSee('From the knowledge base')->assertSee('VPN einrichten');
        Http::assertSent(fn (Request $request): bool => ! isset($request['collectionId']));
    }

    public function test_connection_test_reports_user_team_and_collections(): void
    {
        $this->configure();
        Http::fake([
            self::HOST.'/api/auth.info' => Http::response(['data' => ['user' => ['name' => 'API Leser'], 'team' => ['name' => 'Beispiel GmbH']]]),
            self::HOST.'/api/collections.list' => Http::response(['data' => [['id' => 'a'], ['id' => 'b']]]),
        ]);

        $this->assertSame('Connected as API Leser (Beispiel GmbH). Visible collections: 2.', app(OutlineClient::class)->test());
    }

    public function test_connection_test_rejects_unexpected_answers(): void
    {
        $this->configure();
        Http::fake([self::HOST.'/api/auth.info' => Http::response(['data' => []])]);

        $this->expectException(ValidationException::class);
        app(OutlineClient::class)->test();
    }

    public function test_settings_store_the_token_as_a_secret_and_validate_the_address(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        Livewire::withQueryParams(['section' => 'knowledge'])->test(Settings::class)
            ->fillForm(['outline_enabled' => true, 'outline_url' => 'kein link', 'outline_api_token' => 'geheim'])->call('save');
        $this->assertFalse(app(ApplicationSettings::class)->values()['outline_enabled']);

        Livewire::withQueryParams(['section' => 'knowledge'])->test(Settings::class)
            ->fillForm(['outline_enabled' => true, 'outline_url' => self::HOST, 'outline_api_token' => 'geheim'])->call('save');
        $settings = app(ApplicationSettings::class);
        $this->assertTrue($settings->values()['outline_enabled']);
        $this->assertSame('geheim', $settings->secret('outline_api_token'));
        $this->assertArrayNotHasKey('outline_api_token', $settings->values());
    }
}
