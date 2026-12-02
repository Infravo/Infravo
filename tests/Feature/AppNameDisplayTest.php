<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Models\DeviceHandover;
use App\Models\Role;
use App\Models\User;
use App\Services\Pdf\HandoverProtocol;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AppNameDisplayTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        Storage::fake('branding');
        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::findOrCreate('super_admin', 'web'));
    }

    /** @param array<string, mixed> $values */
    private function brand(array $values, bool $withLogo = true): void
    {
        $settings = app(ApplicationSettings::class);
        $settings->save($this->admin, [
            'app_name' => 'Northwind IT', 'organization_name' => 'Northwind GmbH',
            ...($withLogo ? ['logo_light' => UploadedFile::fake()->image('logo.png', 400, 100), 'favicon' => UploadedFile::fake()->image('icon.png', 64, 64)] : []),
            ...$values,
        ], $settings->record()?->revision ?? 0);
        app()->forgetInstance(ApplicationSettings::class);
    }

    private function sidebarBrand(): DOMElement
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$this->actingAs($this->admin)->get('/app')->assertOk()->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return (new DOMXPath($document))->query('//*[@id="fi-main-sidebar"]//*[contains(concat(" ", normalize-space(@class), " "), " ifv-brand ")]')->item(0);
    }

    private function nodeCount(DOMElement $context, string $xpath): int
    {
        return (new DOMXPath($context->ownerDocument))->query($xpath, $context)->length;
    }

    public function test_an_own_logo_shows_the_app_name_below_it_and_the_whole_brand_collapses_the_menu(): void
    {
        $this->brand(['show_app_name' => true]);

        $brand = $this->sidebarBrand();

        $this->assertStringContainsString('ifv-logo-brand', $brand->getAttribute('class'));
        $this->assertSame(1, $this->nodeCount($brand, './/button[@aria-controls="fi-main-sidebar"]'));
        $this->assertSame(0, $this->nodeCount($brand, './/a'));
        $this->assertSame(2, $this->nodeCount($brand, './/button//*[contains(@class,"ifv-brand-tile")]/img'));
        $this->assertSame(2, $this->nodeCount($brand, './/button//*[contains(@class,"ifv-custom-wordmark")]/img'));
        $this->assertSame('Northwind IT', trim((new DOMXPath($brand->ownerDocument))->query('.//button//*[contains(@class,"ifv-brand-caption")]', $brand)->item(0)->textContent));
        $this->assertSame(0, $this->nodeCount($brand, './/*[contains(@class,"ifv-custom-brand-name")]'));
    }

    public function test_the_menu_can_show_the_app_icon_and_name_instead_of_an_own_logo(): void
    {
        $this->brand(['show_app_name' => false, 'menu_icon_and_name' => true]);
        $settings = app(ApplicationSettings::class);

        $brand = $this->sidebarBrand();

        $this->assertStringNotContainsString('ifv-logo-brand', $brand->getAttribute('class'));
        $this->assertSame([$settings->iconUrl()], array_map(fn (DOMElement $image): string => $image->getAttribute('src'), iterator_to_array((new DOMXPath($brand->ownerDocument))->query('.//*[contains(@class,"ifv-brand-tile")]/img', $brand))));
        $this->assertSame('Northwind IT', trim((new DOMXPath($brand->ownerDocument))->query('.//button//*[contains(@class,"ifv-custom-brand-name")]', $brand)->item(0)->textContent));
        $this->assertSame(0, $this->nodeCount($brand, './/*[contains(@class,"ifv-custom-wordmark")]'));
        $this->assertTrue($settings->menuShowsIconAndName());
        $this->assertFalse($settings->menuShowsLogo());
        auth()->logout();
        $this->get('/app/login')->assertOk()->assertSee($settings->logoUrl(), false);
    }

    public function test_the_notification_bell_sits_in_the_menu_header_next_to_the_brand(): void
    {
        $brand = $this->sidebarBrand();
        $xpath = new DOMXPath($brand->ownerDocument);

        $this->assertSame(1, $xpath->query('//*[@id="fi-main-sidebar"]//header[contains(@class,"fi-sidebar-header")]/*[contains(@class,"ifv-sidebar-notifications")]')->length);
        $this->assertSame(0, $xpath->query('//*[contains(@class,"fi-sidebar-header-controls")]//*[contains(@class,"ifv-sidebar-notifications")]')->length);
    }

    public function test_without_the_app_name_the_menu_shows_only_the_logo(): void
    {
        $this->brand(['show_app_name' => false]);

        $brand = $this->sidebarBrand();

        $this->assertSame(2, $this->nodeCount($brand, './/button//*[contains(@class,"ifv-custom-wordmark")]/img'));
        $this->assertSame(0, $this->nodeCount($brand, './/*[contains(@class,"ifv-brand-caption")]'));
        $this->assertSame(0, $this->nodeCount($brand, './/*[contains(@class,"ifv-brand-label")]//*[contains(@class,"ifv-brand-tile")]'));
    }

    public function test_a_custom_name_without_an_own_logo_stays_next_to_the_app_icon(): void
    {
        $this->brand(['show_app_name' => true], withLogo: false);

        $brand = $this->sidebarBrand();

        $this->assertStringNotContainsString('ifv-logo-brand', $brand->getAttribute('class'));
        $this->assertSame('Northwind IT', trim((new DOMXPath($brand->ownerDocument))->query('.//button//*[contains(@class,"ifv-custom-brand-name")]', $brand)->item(0)->textContent));
        $this->assertFalse(app(ApplicationSettings::class)->showsNameBelowLogo());
    }

    public function test_the_sign_in_page_shows_the_app_name_below_the_logo_only_when_enabled(): void
    {
        $this->brand(['show_app_name' => true]);
        $this->get('/app/login')->assertOk()->assertSeeInOrder(['<img src="'.app(ApplicationSettings::class)->logoUrl().'"', 'Northwind IT</span>'], escape: false);

        $this->brand(['show_app_name' => false]);
        $this->get('/app/login')->assertOk()->assertDontSee('Northwind IT</span>', escape: false);
    }

    public function test_the_app_name_in_document_headers_is_a_separate_setting(): void
    {
        $this->brand(['show_app_name' => false, 'show_app_name_documents' => true]);
        $this->assertStringContainsString('Northwind IT', app(HandoverProtocol::class)->html(DeviceHandover::factory()->create()));

        $this->brand(['show_app_name' => true, 'show_app_name_documents' => false]);
        $html = app(HandoverProtocol::class)->html(DeviceHandover::factory()->create());
        $this->assertStringNotContainsString('Northwind IT', $html);
        $this->assertStringContainsString('Northwind GmbH', $html);
    }

    public function test_e_mails_show_the_app_name_below_the_logo_when_it_is_enabled_for_documents(): void
    {
        $nameBelowLogo = '#<img [^>]+><div [^>]*>Northwind IT</div>\s*</td>#';

        $this->brand(['show_app_name' => false, 'show_app_name_documents' => true]);
        $this->assertMatchesRegularExpression($nameBelowLogo, (new MailMessage)->line('Message')->render()->toHtml());

        $this->brand(['show_app_name' => true, 'show_app_name_documents' => false]);
        $html = (new MailMessage)->line('Message')->render()->toHtml();
        $this->assertDoesNotMatchRegularExpression($nameBelowLogo, $html);
        $this->assertStringNotContainsString('color: #18181b;">Northwind IT</td>', $html);
    }

    public function test_e_mails_keep_a_custom_app_name_without_own_logo_next_to_the_default_logo(): void
    {
        $this->brand(['show_app_name' => true, 'show_app_name_documents' => false], withLogo: false);

        $this->assertStringContainsString('color: #18181b;">Northwind IT</td>', (new MailMessage)->line('Message')->render()->toHtml());
    }
}
