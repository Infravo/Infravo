<?php

namespace Tests\Feature\Api;

use App\Mcp\LocalAuthentication;
use App\Mcp\Servers\InfravoServer;
use App\Mcp\Tools\CreateRecord;
use App\Mcp\Tools\DeleteRecord;
use App\Mcp\Tools\GetRecord;
use App\Mcp\Tools\LicenseBalance;
use App\Mcp\Tools\ListResources;
use App\Mcp\Tools\NextFreeIp;
use App\Mcp\Tools\SearchRecords;
use App\Mcp\Tools\UpdateRecord;
use App\Models\Asset;
use App\Models\IpAddress;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareLicense;
use App\Models\SoftwareProduct;
use App\Models\Subnet;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class McpServerTest extends ApiTestCase
{
    public function test_tools_are_offered_according_to_the_token_abilities(): void
    {
        $this->administrator(['read']);
        InfravoServer::tools()->assertRegistered([ListResources::class, SearchRecords::class, GetRecord::class, LicenseBalance::class, NextFreeIp::class])
            ->assertNotRegistered([CreateRecord::class, UpdateRecord::class, DeleteRecord::class]);

        $this->administrator(['read', 'write']);
        InfravoServer::tools()->assertRegistered([CreateRecord::class, UpdateRecord::class])->assertNotRegistered([DeleteRecord::class]);

        $this->administrator();
        InfravoServer::tools()->assertRegistered([CreateRecord::class, UpdateRecord::class, DeleteRecord::class]);
    }

    public function test_no_tools_are_offered_while_the_api_is_switched_off(): void
    {
        $this->enableApi();
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['read']);

        InfravoServer::tools()->assertNotRegistered([ListResources::class, SearchRecords::class]);
    }

    public function test_list_resources_shows_only_what_the_user_may_read(): void
    {
        $this->limitedUser(['ViewAny:Supplier', 'View:Supplier'], ['read']);

        InfravoServer::tool(ListResources::class)->assertOk()->assertSee('suppliers')->assertDontSee('"assets"');
    }

    public function test_records_can_be_searched_and_fetched(): void
    {
        $this->administrator(['read']);
        $asset = Asset::factory()->create(['name' => 'Router Keller', 'category' => 'network']);
        Asset::factory()->create(['name' => 'Laptop Büro', 'category' => 'client']);

        InfravoServer::tool(SearchRecords::class, ['resource' => 'assets', 'filters' => ['category' => 'network'], 'q' => 'Router'])
            ->assertOk()->assertSee('Router Keller')->assertDontSee('Laptop Büro');
        InfravoServer::tool(GetRecord::class, ['resource' => 'assets', 'id' => $asset->id])->assertOk()->assertSee('Router Keller');
        InfravoServer::tool(GetRecord::class, ['resource' => 'assets', 'id' => 999999])->assertHasErrors(['Record not found']);
        InfravoServer::tool(SearchRecords::class, ['resource' => 'unknown'])->assertHasErrors(['Unknown resource']);
        InfravoServer::tool(SearchRecords::class, ['resource' => 'assets', 'filters' => ['note' => 'x']])->assertHasErrors(['Validation error']);
    }

    public function test_the_policies_of_the_token_owner_apply_to_tool_calls(): void
    {
        $this->limitedUser(['ViewAny:Supplier', 'View:Supplier']);

        InfravoServer::tool(SearchRecords::class, ['resource' => 'assets'])->assertHasErrors(['Not authorized']);
        InfravoServer::tool(CreateRecord::class, ['resource' => 'suppliers', 'data' => ['name' => 'X']])->assertHasErrors(['Not authorized']);
        $this->assertDatabaseCount('suppliers', 0);
    }

    public function test_records_can_be_created_updated_and_deleted_with_validation_feedback(): void
    {
        $this->administrator();

        InfravoServer::tool(CreateRecord::class, ['resource' => 'suppliers', 'data' => []])->assertHasErrors(['Validation error']);
        InfravoServer::tool(CreateRecord::class, ['resource' => 'suppliers', 'data' => ['name' => 'Nordwind', 'id' => 5]])->assertHasErrors(['not writable']);
        InfravoServer::tool(CreateRecord::class, ['resource' => 'suppliers', 'data' => ['name' => 'Nordwind']])->assertOk()->assertSee('Nordwind');
        $supplier = Supplier::sole();

        InfravoServer::tool(UpdateRecord::class, ['resource' => 'suppliers', 'id' => $supplier->id, 'data' => ['phone' => '0123']])->assertOk()->assertSee('0123');
        InfravoServer::tool(DeleteRecord::class, ['resource' => 'suppliers', 'id' => $supplier->id, 'confirm' => false])->assertHasErrors(['confirm']);
        $this->assertModelExists($supplier);
        InfravoServer::tool(DeleteRecord::class, ['resource' => 'suppliers', 'id' => $supplier->id, 'confirm' => true])->assertOk()->assertSee('deleted');
        $this->assertModelMissing($supplier);
    }

    public function test_records_in_use_cannot_be_deleted_and_the_reason_is_returned(): void
    {
        $this->administrator();
        $subnet = Subnet::factory()->create();
        IpAddress::factory()->for($subnet)->create();

        InfravoServer::tool(DeleteRecord::class, ['resource' => 'subnets', 'id' => $subnet->id, 'confirm' => true])->assertHasErrors(['IP addresses']);
        $this->assertModelExists($subnet);
    }

    public function test_license_balance_and_next_free_ip_use_the_existing_domain_logic(): void
    {
        $this->administrator(['read']);
        $product = SoftwareProduct::factory()->create(['name' => 'Datev Pro']);
        SoftwareLicense::factory()->create(['software_product_id' => $product->id, 'quantity' => 1, 'pack_size' => 1, 'valid_until' => null]);
        SoftwareInstallation::factory()->count(3)->create(['software_product_id' => $product->id]);
        $subnet = Subnet::factory()->withAllocationRanges([['type' => 'static', 'start' => '.10', 'end' => '.12']])->create(['cidr' => '192.0.2.0/24']);

        InfravoServer::tool(LicenseBalance::class, ['software_id' => $product->id])->assertOk()->assertSee('"status":"short"')->assertSee('"difference":-2');
        InfravoServer::tool(LicenseBalance::class)->assertOk()->assertSee('Datev Pro');
        InfravoServer::tool(NextFreeIp::class, ['subnet_id' => $subnet->id, 'type' => 'static'])->assertOk()->assertSee('192.0.2.10');
        InfravoServer::tool(NextFreeIp::class, ['subnet_id' => $subnet->id, 'type' => 'bogus'])->assertHasErrors(['allocation type']);
    }

    public function test_the_http_endpoint_requires_a_valid_token_and_an_enabled_api(): void
    {
        $user = $this->enableApi();
        $payload = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []];
        $headers = ['Accept' => 'application/json, text/event-stream', 'Content-Type' => 'application/json'];

        $this->postJson('/mcp', $payload, $headers)->assertUnauthorized();

        $plain = $user->createToken('MCP', ['read'])->plainTextToken;
        $response = $this->withToken($plain)->postJson('/mcp', $payload, $headers)->assertOk();
        $names = collect($response->json('result.tools'))->pluck('name')->all();
        $this->assertContains('search_records', $names);
        $this->assertNotContains('create_record', $names);
        $this->assertNotNull(PersonalAccessToken::query()->sole()->last_used_at);
    }

    public function test_the_local_server_authenticates_with_the_configured_token(): void
    {
        $user = $this->enableApi();
        config(['infravo.mcp_token' => $user->createToken('Lokal', ['read'])->plainTextToken]);
        Auth::forgetGuards();
        $this->app['auth']->forgetGuards();

        LocalAuthentication::attempt();

        $this->assertSame($user->id, auth()->id());
        $this->assertTrue(auth()->user()->tokenCan('read'));
        $this->assertFalse(auth()->user()->tokenCan('write'));
    }

    public function test_the_local_server_stays_anonymous_with_a_wrong_token(): void
    {
        $this->enableApi();
        config(['infravo.mcp_token' => '1|falsch']);
        $this->app['auth']->forgetGuards();

        LocalAuthentication::attempt();

        $this->assertGuest();
    }
}
