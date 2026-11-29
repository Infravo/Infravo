<?php

namespace Tests\Feature;

use App\DomainAttachments;
use App\Filament\MoneyField;
use App\Filament\OperationsForms;
use App\Filament\Resources\Assets\Pages\EditAsset;
use App\Filament\Resources\Contracts\Pages\ViewContract;
use App\Filament\Resources\DocumentApprovals\Pages\CreateDocumentApproval;
use App\Models\Asset;
use App\Models\Contract;
use App\Models\DocumentApproval;
use App\Models\InvoiceInboxItem;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CurrencyFieldsTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('amounts')]
    public function test_currency_contract_preserves_exact_major_and_minor_units(mixed $input, ?int $minor, ?string $decimal): void
    {
        $field = OperationsForms::money('price_eur', 'Preis');
        $this->assertInstanceOf(MoneyField::class, $field);
        $this->assertSame($minor, $field->normalizeState($input));
        $this->assertSame($decimal, $field->decimalState($minor));
    }

    public static function amounts(): array
    {
        return ['empty' => [null, null, null], 'zero' => ['0.00', 0, '0.00'],
            'whole major string' => ['1234', 123400, '1234.00'], 'german decimal' => ['1234,56', 123456, '1234.56'],
            'decimal major' => ['1234.56', 123456, '1234.56'], 'wire cents' => [123456, 123456, '1234.56'],
            'single cent' => [1, 1, '0.01'], 'maximum' => [9999999999, 9999999999, '99999999.99']];
    }

    public function test_jpy_minor_units_map_back_to_the_existing_major_unit_accessor_without_a_hundredfold_error(): void
    {
        $field = MoneyField::make('source_net_eur')->currency('JPY');
        $this->assertSame(1234, $field->normalizeState('1234.00'));
        $this->assertSame('1234.00', $field->decimalState(1234));
    }

    public function test_native_currency_input_saves_cents_and_keeps_zero_distinct_from_null(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $asset = Asset::factory()->create(['purchase_cost_cents' => 123456]);
        $page = Livewire::test(EditAsset::class, ['record' => $asset->id])->assertFormSet(['purchase_cost_eur' => '1234.56']);

        $page->fillForm(['purchase_cost_eur' => 1999])->call('save')->assertHasNoFormErrors();
        $this->assertSame(1999, $asset->fresh()->purchase_cost_cents);
        $page->fillForm(['purchase_cost_eur' => 0])->call('save')->assertHasNoFormErrors();
        $this->assertSame(0, $asset->fresh()->purchase_cost_cents);
        $page->fillForm(['purchase_cost_eur' => null])->call('save')->assertHasNoFormErrors();
        $this->assertNull($asset->fresh()->purchase_cost_cents);
    }

    public function test_optional_currency_field_rejects_invalid_wire_amounts_instead_of_rounding_or_clearing_them(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $asset = Asset::factory()->create(['purchase_cost_cents' => 123456]);

        Livewire::test(EditAsset::class, ['record' => $asset->id])->fillForm(['purchase_cost_eur' => '1234.567'])
            ->call('save')->assertHasFormErrors(['purchase_cost_eur']);
        $this->assertSame(123456, $asset->fresh()->purchase_cost_cents);
    }

    public function test_contract_rate_modal_saves_native_cent_values_for_base_and_seat_prices(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $contract = Contract::factory()->create(['automatic_expenses' => false]);

        Livewire::test(ViewContract::class, ['record' => $contract->id])->mountAction('addPriceVersion')
            ->setActionData(['effective_on' => '2026-11-01', 'cost_model' => 'per_seat', 'base_eur' => 123, 'unit_eur' => 250, 'quantity' => 3])
            ->callMountedAction()->assertHasNoActionErrors();

        $this->assertDatabaseHas('contract_rates', ['contract_id' => $contract->id, 'base_cents' => 123, 'unit_cents' => 250, 'quantity' => 3]);
    }

    public function test_foreign_currency_form_saves_original_minor_units_and_exact_eur_conversion(): void
    {
        Storage::fake(DomainAttachments::DISK);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $contract = Contract::factory()->create();

        Livewire::test(CreateDocumentApproval::class)->fillForm(['source_currency' => 'USD'])->fillForm([
            'title' => 'US-Dollar-Rechnung', 'type' => 'invoice', 'supplier_name' => 'Currency Supplier', 'reference' => 'USD-100',
            'cost_center' => 'IT', 'contract_id' => $contract->id, 'source_net_eur' => 10001, 'source_gross_eur' => 11901, 'exchange_rate' => '0.9',
            'issued_on' => '2026-10-26', 'payment_due_on' => '2026-11-26', 'original_file' => UploadedFile::fake()->image('Rechnung.png'),
        ])->call('create')->assertHasNoFormErrors();

        $document = DocumentApproval::sole();
        $this->assertSame('USD', $document->source_currency);
        $this->assertSame($contract->id, $document->contract_id);
        $this->assertSame(10001, $document->source_net_cents);
        $this->assertSame(11901, $document->source_gross_cents);
        $this->assertSame(9001, $document->net_cents);
        $this->assertSame(10711, $document->gross_cents);
    }

    public function test_invoice_inbox_prefill_preserves_a_large_original_currency_amount(): void
    {
        Storage::fake('invoice-inbox');
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $invoice = InvoiceInboxItem::factory()->create(['status' => 'review', 'suggested_data' => [
            'source_currency' => 'USD', 'net_eur' => '2036662.20', 'gross_eur' => '2036662.20', 'supplier_name' => 'Invoice Supplier',
        ]]);

        Livewire::withQueryParams(['inbox_item_id' => $invoice->id])->test(CreateDocumentApproval::class)
            ->assertFormSet(['source_currency' => 'USD', 'source_net_eur' => '2036662.20', 'source_gross_eur' => '2036662.20']);

        $this->assertDatabaseCount('document_approvals', 0);
    }
}
