<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Pages\Settings;
use App\Filament\Resources\SoftwareAdvisoryMatches\Pages\ManageSoftwareAdvisoryMatches;
use App\Filament\Resources\SoftwareProducts\Pages\ViewSoftwareProduct;
use App\Filament\Resources\SoftwareProducts\RelationManagers\AdvisoryMatchesRelationManager;
use App\Filament\Resources\SoftwareProducts\SoftwareProductResource;
use App\Filament\Widgets\SoftwareVulnerabilities;
use App\Jobs\SyncIntuneSoftware;
use App\Models\Role;
use App\Models\SecurityAdvisory;
use App\Models\SoftwareAdvisoryMatch;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareProduct;
use App\Models\User;
use App\Notifications\SoftwareAdvisoryNotification;
use App\Services\Advisories\AdvisoryEnrichment;
use App\Services\Advisories\AdvisoryFeed;
use App\Services\Advisories\AdvisoryMatcher;
use Database\Seeders\SoftwarePermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class SecurityAdvisoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        Http::fake([AdvisoryEnrichment::KEV_URL => Http::response(['vulnerabilities' => []]), AdvisoryEnrichment::EPSS_URL.'*' => Http::response(['data' => []])]);
    }

    private function itUser(): User
    {
        $this->seed(SoftwarePermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('it');

        return $user;
    }

    /** @param array<string, string> $items WID => pubDate */
    private function rss(array $items): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>BSI</title>';
        foreach ($items as $wid => $date) {
            $xml .= '<item><title>[NEU] [hoch] Test</title><link>https://wid.cert-bund.de/portal/wid/securityadvisory?name='.$wid.'</link><pubDate>'.$date.'</pubDate></item>';
        }

        return $xml.'</channel></rss>';
    }

    /** @return array<string, mixed> */
    private function row(string $wid, string $published, array $changes = []): array
    {
        return [...['name' => $wid, 'uuid' => '406df324-d4ff-4708-9933-06dae0b6fbfd', 'title' => 'ProFTPD: Mehrere Schwachstellen', 'classification' => 'hoch', 'basescore' => 53,
            'status' => 'NEU', 'noPatch' => false, 'cves' => ['CVE-2026-119147', 'kein-cve'], 'productNames' => ['Open Source ProFTPD'], 'published' => $published], ...$changes];
    }

    public function test_feed_backfills_then_only_fetches_details_for_new_or_updated_advisories(): void
    {
        $this->travelTo('2026-10-31 12:00:00');
        Http::preventStrayRequests();
        Http::fake([
            AdvisoryFeed::FEED_URL => Http::sequence()
                ->push($this->rss(['WID-SEC-2026-4259' => 'Fri, 30 Oct 2026 14:58:10 GMT']))
                ->push($this->rss(['WID-SEC-2026-4259' => 'Fri, 30 Oct 2026 14:58:10 GMT']))
                ->push($this->rss(['WID-SEC-2026-4259' => 'Sat, 31 Oct 2026 08:00:00 GMT'])),
            AdvisoryFeed::API_URL.'?*' => Http::sequence()
                ->push(['content' => [$this->row('WID-SEC-2026-4259', '2026-10-30T14:58:10.017Z'), $this->row('WID-SEC-2020-0001', '2020-01-01T00:00:00.000Z')]])
                ->push(['content' => [$this->row('WID-SEC-2026-4259', '2026-10-31T08:00:00.000Z', ['status' => 'UPDATE', 'productNames' => ['Open Source ProFTPD', 'ProFTPD Server']])]]),
        ]);

        $this->assertSame(2, app(AdvisoryFeed::class)->sync());
        $advisory = SecurityAdvisory::where('wid', 'WID-SEC-2026-4259')->sole();
        $this->assertSame(['CVE-2026-119147'], $advisory->cves);
        $this->assertSame('https://wid.cert-bund.de/portal/wid/securityadvisory?name=WID-SEC-2026-4259', $advisory->url);

        $this->assertSame(0, app(AdvisoryFeed::class)->sync());
        Http::assertSentCount(3);

        $this->assertSame(1, app(AdvisoryFeed::class)->sync());
        $this->assertSame(['UPDATE', ['Open Source ProFTPD', 'ProFTPD Server']], [$advisory->fresh()->status, $advisory->fresh()->product_names]);
    }

    public function test_feed_rejects_invalid_responses_and_malformed_rows(): void
    {
        Http::preventStrayRequests();
        Http::fake([AdvisoryFeed::FEED_URL => Http::response('<html>kein feed</html>')]);

        $this->expectExceptionMessage('did not return valid RSS');
        try {
            app(AdvisoryFeed::class)->sync();
        } finally {
            $this->assertDatabaseCount('security_advisories', 0);
        }
    }

    public function test_command_reports_feed_failures(): void
    {
        Http::preventStrayRequests();
        Http::fake([AdvisoryFeed::FEED_URL => Http::response('', 503)]);

        $this->artisan('advisories:sync')->expectsOutputToContain('HTTP 503')->assertFailed();
    }

    /** @return array<string, array{string, ?string, list<string>, bool}> */
    public static function productMatches(): array
    {
        return [
            'exact after removing vendor wording' => ['ProFTPD', null, ['Open Source ProFTPD'], true],
            'version and architecture are ignored' => ['7-Zip 23.01 (x64)', null, ['7-Zip'], true],
            'vendor prefix completes the product' => ['Windows 11', 'Microsoft', ['Microsoft Windows'], true],
            'matching major version' => ['Windows 11', 'Microsoft', ['Microsoft Windows 11'], true],
            'different major version' => ['Windows 10', 'Microsoft', ['Microsoft Windows 11'], false],
            'shared vendor only' => ['Microsoft Edge', null, ['Microsoft Windows', 'Microsoft Office'], false],
            'unrelated product' => ['Google Chrome', 'Google LLC', ['Mozilla Firefox'], false],
        ];
    }

    #[DataProvider('productMatches')]
    public function test_matcher_compares_product_names_fuzzily_but_not_across_versions(string $software, ?string $vendor, array $advisoryProducts, bool $expected): void
    {
        $product = SoftwareProduct::factory()->create(['name' => $software, 'vendor' => $vendor]);
        SoftwareInstallation::factory()->create(['software_product_id' => $product->id]);
        SecurityAdvisory::factory()->create(['product_names' => $advisoryProducts]);

        app(AdvisoryMatcher::class)->match();

        $this->assertSame($expected, SoftwareAdvisoryMatch::where('software_product_id', $product->id)->exists());
    }

    public function test_matcher_uses_aliases_and_skips_ignored_or_uninstalled_software_and_is_idempotent(): void
    {
        $aliased = SoftwareProduct::factory()->create(['name' => 'Kanzlei-Software', 'aliases' => ['DATEV Kanzlei Rechnungswesen']]);
        $ignored = SoftwareProduct::factory()->create(['name' => 'DATEV Kanzlei Rechnungswesen', 'is_ignored' => true]);
        $uninstalled = SoftwareProduct::factory()->create(['name' => 'DATEV Kanzlei Rechnungswesen Alt']);
        SoftwareInstallation::factory()->create(['software_product_id' => $aliased->id]);
        SoftwareInstallation::factory()->create(['software_product_id' => $ignored->id]);
        SecurityAdvisory::factory()->create(['product_names' => ['DATEV Kanzlei Rechnungswesen']]);

        $this->assertSame(1, app(AdvisoryMatcher::class)->match());
        $this->assertSame(0, app(AdvisoryMatcher::class)->match());

        $match = SoftwareAdvisoryMatch::sole();
        $this->assertSame([$aliased->id, 100, 'open'], [$match->software_product_id, $match->score, $match->status]);
        $this->assertDatabaseMissing('software_advisory_matches', ['software_product_id' => $uninstalled->id]);
    }

    public function test_it_role_is_notified_once_about_recent_high_severity_matches_only(): void
    {
        Notification::fake();
        $it = $this->itUser();
        User::factory()->create();
        $product = SoftwareProduct::factory()->create(['name' => 'ProFTPD']);
        SoftwareInstallation::factory()->create(['software_product_id' => $product->id]);
        SecurityAdvisory::factory()->create(['product_names' => ['ProFTPD'], 'classification' => 'hoch', 'published_at' => now()->subHour()]);
        SecurityAdvisory::factory()->create(['product_names' => ['ProFTPD'], 'classification' => 'mittel', 'published_at' => now()]);
        SecurityAdvisory::factory()->create(['product_names' => ['ProFTPD'], 'classification' => 'kritisch', 'published_at' => now()->subDays(10)]);

        $this->assertSame(3, app(AdvisoryMatcher::class)->run());
        app(AdvisoryMatcher::class)->run();

        Notification::assertSentToTimes($it, SoftwareAdvisoryNotification::class, 1);
        Notification::assertSentTo($it, SoftwareAdvisoryNotification::class, fn (SoftwareAdvisoryNotification $notification): bool => count($notification->matches) === 1 && $notification->matches[0]['software'] === 'ProFTPD');
        Notification::assertCount(1);
        $this->assertSame(1, SoftwareAdvisoryMatch::whereNotNull('notified_at')->count());
    }

    public function test_it_user_reviews_matches_and_the_review_is_audited(): void
    {
        $this->actingAs($this->itUser());
        $match = SoftwareAdvisoryMatch::factory()->create();
        $reviewed = SoftwareAdvisoryMatch::factory()->create(['status' => 'resolved']);

        $this->get('/app/software-advisory-matches')->assertOk()->assertSee('Vulnerabilities');
        Livewire::test(ManageSoftwareAdvisoryMatches::class)->assertCanSeeTableRecords([$match])->assertCanNotSeeTableRecords([$reviewed])
            ->callAction(TestAction::make('review')->table($match), ['status' => 'not_affected', 'note' => ' Version nicht betroffen '])->assertHasNoFormErrors();

        $match->refresh();
        $this->assertSame(['not_affected', 'Version nicht betroffen', auth()->id()], [$match->status, $match->note, $match->reviewed_by_id]);
        $this->assertSame('Vulnerability match reviewed', Activity::forSubject($match->product)->forEvent('updated')->sole()->description);
    }

    public function test_the_software_page_lists_its_matches_of_every_status_in_the_first_tab_and_reviews_them(): void
    {
        $this->actingAs($this->itUser());
        $product = SoftwareProduct::factory()->create();
        $open = SoftwareAdvisoryMatch::factory()->create(['software_product_id' => $product->id]);
        $resolved = SoftwareAdvisoryMatch::factory()->create(['software_product_id' => $product->id, 'status' => 'resolved']);
        $other = SoftwareAdvisoryMatch::factory()->create();

        $this->assertSame(AdvisoryMatchesRelationManager::class, SoftwareProductResource::getRelations()[0]);
        $this->assertSame('1', AdvisoryMatchesRelationManager::getBadge($product, ViewSoftwareProduct::class));
        $this->get(SoftwareProductResource::getUrl('view', ['record' => $product]))->assertOk()->assertSee('Vulnerability matches');
        Livewire::test(AdvisoryMatchesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewSoftwareProduct::class])
            ->assertCanSeeTableRecords([$open, $resolved])->assertCanNotSeeTableRecords([$other])
            ->callAction(TestAction::make('review')->table($open), ['status' => 'affected', 'note' => ''])->assertHasNoFormErrors();

        $this->assertSame('affected', $open->fresh()->status);
    }

    public function test_disabling_the_advisory_check_stops_feed_matching_and_notifications_and_the_widget_needs_both_sources_off(): void
    {
        Notification::fake();
        Http::preventStrayRequests();
        $it = $this->itUser();
        $product = SoftwareProduct::factory()->create(['name' => 'ProFTPD']);
        SoftwareInstallation::factory()->create(['software_product_id' => $product->id]);
        SecurityAdvisory::factory()->create(['product_names' => ['ProFTPD']]);
        app(ApplicationSettings::class)->save(User::factory()->create()->assignRole(Role::findOrCreate('super_admin', 'web')), ['advisory_check_enabled' => false], 0);
        $this->actingAs($it);

        $this->artisan('advisories:sync')->expectsOutputToContain('disabled')->assertSuccessful();

        $this->assertSame(0, app(AdvisoryMatcher::class)->run());
        $this->assertDatabaseCount('software_advisory_matches', 0);
        Notification::assertNothingSent();
        $this->assertTrue(SoftwareVulnerabilities::canView(), 'Der CVE-Import liefert weiter Treffer.');

        app(ApplicationSettings::class)->save(User::factory()->create()->assignRole(Role::findOrCreate('super_admin', 'web')), ['cve_import_enabled' => false], 1);
        $this->assertFalse(SoftwareVulnerabilities::canView());
    }

    public function test_dashboard_widget_lists_open_matches_by_severity_and_requires_read_access(): void
    {
        $this->actingAs($this->itUser());
        $critical = SoftwareAdvisoryMatch::factory()->create(['security_advisory_id' => SecurityAdvisory::factory()->create(['classification' => 'kritisch', 'title' => 'Kritische Lücke'])]);
        $medium = SoftwareAdvisoryMatch::factory()->create(['security_advisory_id' => SecurityAdvisory::factory()->create(['classification' => 'mittel', 'title' => 'Mittlere Lücke', 'published_at' => now()->addDay()])]);
        SoftwareAdvisoryMatch::factory()->create(['status' => 'resolved', 'security_advisory_id' => SecurityAdvisory::factory()->create(['title' => 'Erledigte Lücke'])]);

        $this->assertTrue(SoftwareVulnerabilities::canView());
        Livewire::test(SoftwareVulnerabilities::class)->assertOk()->assertSeeInOrder([$critical->product->name, 'Kritische Lücke', $medium->product->name, 'Mittlere Lücke'])->assertDontSee('Erledigte Lücke');

        $this->actingAs(User::factory()->create()->assignRole(Role::findOrCreate('panel_user', 'web')));
        $this->assertFalse(SoftwareVulnerabilities::canView());
    }

    public function test_software_settings_section_saves_both_switches(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);

        $this->get('/app/settings?section=software')->assertOk()->assertSee('Import software from Intune')->assertSee('Check for BSI security advisories');
        Livewire::withQueryParams(['section' => 'software'])->test(Settings::class)->assertFormSet(['software_sync_enabled' => true, 'advisory_check_enabled' => true])
            ->fillForm(['software_sync_enabled' => false, 'advisory_check_enabled' => false])->call('save');

        $values = app(ApplicationSettings::class)->values();
        $this->assertFalse($values['software_sync_enabled']);
        $this->assertFalse($values['advisory_check_enabled']);
        $this->assertFalse(SyncIntuneSoftware::isEnabled());
    }
}
