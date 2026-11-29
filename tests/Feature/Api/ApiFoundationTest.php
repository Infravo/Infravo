<?php

namespace Tests\Feature\Api;

use App\ApplicationSettings;
use App\Models\ApplicationSetting;
use App\Models\Asset;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\Subnet;
use App\Models\Supplier;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;

class ApiFoundationTest extends ApiTestCase
{
    public function test_requests_without_a_token_are_rejected_and_the_browser_session_does_not_count(): void
    {
        $admin = $this->enableApi();

        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->actingAs($admin)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_the_api_can_be_switched_off_in_the_settings(): void
    {
        $this->administrator();
        $this->getJson('/api/v1/me')->assertOk();

        $this->app->forgetInstance(ApplicationSettings::class);
        app(ApplicationSettings::class)->save(User::first(), ['api_enabled' => false], ApplicationSetting::query()->find(1)->revision);
        $this->app->forgetInstance(ApplicationSettings::class);
        $this->getJson('/api/v1/me')->assertForbidden();
    }

    public function test_users_without_panel_access_cannot_use_their_tokens(): void
    {
        $this->enableApi();
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['read']);

        $this->getJson('/api/v1/me')->assertForbidden();
    }

    public function test_me_and_resources_describe_the_token_and_only_readable_resources(): void
    {
        $this->enableApi();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $user->givePermissionTo(Permission::findOrCreate('ViewAny:Supplier', 'web'), Permission::findOrCreate('View:Supplier', 'web'));
        $this->withToken($user->createToken('Test', ['read'], now()->addDay())->plainTextToken);

        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.email', $user->email)->assertJsonPath('data.token.abilities', ['read']);
        $resources = $this->getJson('/api/v1/resources')->assertOk()->json('data');
        $this->assertArrayHasKey('suppliers', $resources);
        $this->assertArrayNotHasKey('assets', $resources);
        $this->assertFalse($resources['suppliers']['create']);
    }

    public function test_token_abilities_gate_writing_and_deleting(): void
    {
        $this->administrator(['read']);
        $this->postJson('/api/v1/suppliers', ['name' => 'New'])->assertForbidden();
        $supplier = Supplier::factory()->create();
        $this->deleteJson('/api/v1/suppliers/'.$supplier->id)->assertForbidden();

        $this->administrator(['read', 'write']);
        $this->postJson('/api/v1/suppliers', ['name' => 'New'])->assertCreated()->assertJsonPath('data.name', 'New');
        $this->deleteJson('/api/v1/suppliers/'.$supplier->id)->assertForbidden();

        $this->administrator(['read', 'delete']);
        $this->deleteJson('/api/v1/suppliers/'.$supplier->id)->assertNoContent();
        $this->assertModelMissing($supplier);
    }

    public function test_policies_apply_to_the_token_owner(): void
    {
        $this->limitedUser(['ViewAny:Supplier', 'View:Supplier']);
        $supplier = Supplier::factory()->create();

        $this->getJson('/api/v1/suppliers/'.$supplier->id)->assertOk();
        $this->postJson('/api/v1/suppliers', ['name' => 'Nicht erlaubt'])->assertForbidden();
        $this->patchJson('/api/v1/suppliers/'.$supplier->id, ['name' => 'Nicht erlaubt'])->assertForbidden();
        $this->deleteJson('/api/v1/suppliers/'.$supplier->id)->assertForbidden();
        $this->getJson('/api/v1/assets')->assertForbidden();
    }

    public function test_validation_errors_are_422_and_unknown_fields_are_refused(): void
    {
        $this->administrator();

        $this->postJson('/api/v1/suppliers', [])->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->postJson('/api/v1/suppliers', ['name' => 'Ok', 'id' => 99, 'created_at' => '2020-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors(['id', 'created_at']);
        $this->assertDatabaseCount('suppliers', 0);
    }

    public function test_assets_never_expose_the_windows_product_key_or_other_hidden_fields(): void
    {
        $this->administrator();
        $asset = Asset::factory()->withWindowsProductKey()->create(['note' => 'sichtbar']);

        $response = $this->getJson('/api/v1/assets/'.$asset->id)->assertOk()->assertJsonPath('data.note', 'sichtbar');
        $this->assertStringNotContainsString('AAAAA-BBBBB', $response->getContent());
        $this->assertArrayNotHasKey('windows_product_key', $response->json('data'));
        $this->postJson('/api/v1/assets', ['asset_tag' => 'X-1', 'name' => 'Test', 'category' => 'client', 'windows_product_key' => 'AAAAA-BBBBB-CCCCC-DDDDD-EEEEE'])
            ->assertUnprocessable()->assertJsonValidationErrors(['windows_product_key']);
    }

    public function test_listing_supports_filter_search_sort_and_a_page_size_limit(): void
    {
        $this->administrator();
        Asset::factory()->create(['name' => 'Alpha Server', 'category' => 'server', 'asset_tag' => 'A-1']);
        Asset::factory()->create(['name' => 'Beta Laptop', 'category' => 'client', 'asset_tag' => 'A-2']);
        Asset::factory()->create(['name' => 'Gamma Laptop', 'category' => 'client', 'asset_tag' => 'A-3']);

        $this->getJson('/api/v1/assets?filter[category]=client&sort=-name')->assertOk()
            ->assertJsonPath('data.0.name', 'Gamma Laptop')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/assets?q=Alpha')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/assets?filter[note]=x')->assertUnprocessable();
        $this->getJson('/api/v1/assets?sort=windows_product_key')->assertUnprocessable();
        $this->getJson('/api/v1/assets?per_page=5000')->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->getJson('/api/v1/assets/999999')->assertNotFound();
        $this->getJson('/api/v1/unknown')->assertNotFound();
    }

    public function test_money_is_returned_in_cents_and_euro(): void
    {
        $this->administrator();
        $this->postJson('/api/v1/assets', ['asset_tag' => 'M-1', 'name' => 'Teuer', 'category' => 'client', 'purchase_cost_cents' => 123456])
            ->assertCreated()->assertJsonPath('data.purchase_cost_cents', 123456)->assertJsonPath('data.purchase_cost_eur', '1234.56');
    }

    public function test_an_ip_address_needs_a_device_and_cannot_be_deleted_while_it_has_one(): void
    {
        $this->administrator();
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $asset = Asset::factory()->create();
        $data = ['subnet_id' => $subnet->id, 'address' => '192.0.2.10', 'status' => 'assigned', 'allocation_type' => 'static'];

        $this->postJson('/api/v1/ip-addresses', $data)->assertUnprocessable()->assertJsonValidationErrors(['asset_id']);
        $this->assertDatabaseCount('ip_addresses', 0);

        $id = $this->postJson('/api/v1/ip-addresses', [...$data, 'asset_id' => $asset->id])->assertCreated()
            ->assertJsonPath('data.asset.id', $asset->id)->json('data.id');
        $this->assertSame($id, $asset->fresh()->ip_address_id);
        $this->deleteJson('/api/v1/ip-addresses/'.$id)->assertUnprocessable();
        $this->assertDatabaseCount('ip_addresses', 1);
        $this->patchJson('/api/v1/ip-addresses/'.$id, ['note' => 'Notice'])->assertOk()->assertJsonPath('data.note', 'Notice');
    }

    public function test_writes_through_the_api_are_audited_with_the_channel_and_token(): void
    {
        $this->administrator();
        $id = $this->postJson('/api/v1/suppliers', ['name' => 'Protokolliert'])->assertCreated()->json('data.id');

        $activity = Activity::query()->where('subject_type', Supplier::class)->where('subject_id', $id)->latest('id')->firstOrFail();
        $this->assertSame('api', $activity->properties['via'] ?? null);
    }

    public function test_ip_address_model_is_untouched_by_listing_without_devices(): void
    {
        $this->administrator();
        IpAddress::factory()->create();

        $this->getJson('/api/v1/ip-addresses')->assertOk()->assertJsonPath('data.0.asset', null);
    }

    public function test_the_openapi_document_describes_every_resource_and_only_the_allowed_operations(): void
    {
        $this->administrator();

        $spec = $this->getJson('/api/v1/openapi.json')->assertOk()->assertJsonPath('openapi', '3.1.0')->json();
        $this->assertArrayHasKey('/assets', $spec['paths']);
        $this->assertArrayHasKey('post', $spec['paths']['/assets']);
        $this->assertArrayNotHasKey('post', $spec['paths']['/audit-log']);
        $this->assertArrayNotHasKey('patch', $spec['paths']['/users/{id}']);
        $this->assertArrayHasKey('purchase_cost_eur', $spec['components']['schemas']['Assets']['properties']);
        $this->assertArrayNotHasKey('windows_product_key', $spec['components']['schemas']['Assets']['properties']);
    }
}
