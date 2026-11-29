<?php

namespace Tests\Feature;

use App\Jobs\SendProcurementToSap;
use App\Jobs\SyncProcurementFromSap;
use App\Models\Asset;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\JobTitle;
use App\Models\ProcurementRequest;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\ProcurementNotification;
use App\ProcurementStatus as S;
use App\Services\Sap\PurchaseRequestService;
use App\Services\Sap\ServiceLayerClient;
use Database\Seeders\ProcurementPermissionsSeeder;
use Database\Seeders\SupportPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProcurementSapTest extends TestCase
{
    use RefreshDatabase;

    private function approved(array $items = []): array
    {
        $this->seed([ProcurementPermissionsSeeder::class, SupportPermissionsSeeder::class]);
        $employee = User::factory()->create();
        $employee->assignRole('procurement_requester');
        $it = User::factory()->create();
        $it->assignRole(Role::findOrCreate('super_admin', 'web'));
        $leader = User::factory()->create();
        $leader->assignRole('support_approver');
        $leader->forceFill(['job_title_id' => JobTitle::factory()->withApprovalLimit('10000')->create()->id])->saveForAdministration(User::role('super_admin')->firstOrFail());
        $data = ['title' => 'SAP-Test'];
        if (collect($items)->contains(fn (array $item): bool => in_array($item['category'], ['hardware', 'accessory'], true))) {
            $employee->support_approver_id = $leader->id;
            $employee->save();
            $ticket = SupportTicket::factory()->hardware()->for($employee, 'requester')->create();
            $data['support_ticket_id'] = $ticket->id;
        }
        if (! isset($ticket)) {
            $data['approver_id'] = $leader->id;
        }
        $request = ProcurementRequest::open($employee, $data, $items ?: [['category' => 'service', 'description' => 'Service', 'quantity' => '1', 'unit_price_eur' => '100', 'vendor_name' => 'SAP-Anbieter']]);
        if (isset($ticket)) {
            $ticket->refresh()->decideApproval($leader, true);
        } else {
            $request->decideOrderApproval($leader, true, null, $request->revision);
        }
        $request->transitionTo(S::Submitted, $employee);
        $request->transitionTo(S::InReview, $it);
        $request->account($it, ['budget_line_id' => BudgetLine::factory()->create()->id, 'cost_center' => 'IT'], [], $request->revision);
        $request->transitionTo(S::Approved, $it);

        return [$request, $it];
    }

    private function enable(): void
    {
        config(['procurement.sap.enabled' => true, 'procurement.sap.base_url' => 'https://sap.invalid/b1s/v2', 'procurement.sap.company_db' => 'TEST', 'procurement.sap.username' => 'fixture', 'procurement.sap.password' => 'fixture', 'procurement.sap.default_gl_account' => 'IT']);
    }

    private function send(ProcurementRequest $request): void
    {
        (new SendProcurementToSap($request->id))->handle(app(PurchaseRequestService::class));
    }

    public function test_disabled_integration_never_logs_in_sends_or_syncs(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        Notification::fake();
        [$request] = $this->approved();
        $this->send($request);
        (new SyncProcurementFromSap)->handle(app(PurchaseRequestService::class));
        Http::assertNothingSent();
        $this->assertSame(S::Approved, $request->fresh()->status);
    }

    public function test_idempotent_delivery_uses_existing_remote_document_without_duplicate_post(): void
    {
        Notification::fake();
        [$request] = $this->approved();
        $this->enable();
        Http::preventStrayRequests();
        Http::fake(['https://sap.invalid/b1s/v2/Login' => Http::response(['SessionId' => 'test-session'], 200, ['Set-Cookie' => 'ROUTEID=.node1; Path=/']),
            'https://sap.invalid/b1s/v2/PurchaseRequests*' => Http::response(['value' => [['DocEntry' => 7, 'DocNum' => 1007]]])]);
        $this->send($request);
        $this->send($request);
        $this->assertSame(S::SentToSap, $request->fresh()->status);
        $this->assertSame(7, $request->fresh()->sap_request_doc_entry);
        $this->assertSame(0, $request->items()->first()->sap_line_num);
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($http): bool => $http->method() === 'POST' && str_contains($http->url(), 'PurchaseRequests'));
    }

    public function test_creation_payload_has_approved_identity_exact_prices_and_cost_center(): void
    {
        Notification::fake();
        [$request] = $this->approved();
        $this->enable();
        Http::preventStrayRequests();
        Http::fake(['https://sap.invalid/b1s/v2/Login' => Http::response(['SessionId' => 'session']), 'https://sap.invalid/b1s/v2/PurchaseRequests*' => function ($http) {
            return $http->method() === 'GET' ? Http::response(['value' => []]) : Http::response(['DocEntry' => 7, 'DocNum' => 1007], 201);
        }]);
        $this->send($request);
        Http::assertSent(fn ($http): bool => $http->method() === 'POST' && str_contains($http->url(), 'PurchaseRequests') && $http['U_InfravoID'] === $request->number
            && $http['DocType'] === 'dDocument_Service' && $http['DocumentLines'][0]['UnitPrice'] === '100.00' && $http['DocumentLines'][0]['CostingCode'] === 'IT');
        $this->assertSame(S::SentToSap, $request->fresh()->status);
    }

    public function test_401_renews_session_and_sends_route_cookie(): void
    {
        $this->enable();
        Http::preventStrayRequests();
        Http::fake(['https://sap.invalid/b1s/v2/Login' => Http::response(['SessionId' => 'session'], 200, ['Set-Cookie' => 'ROUTEID=.node1; Path=/']),
            'https://sap.invalid/b1s/v2/PurchaseRequests*' => Http::sequence()->push([], 401)->push(['value' => []])]);
        app(ServiceLayerClient::class)->get('PurchaseRequests');
        Http::assertSentCount(4);
        Http::assertSent(fn ($http): bool => $http->method() === 'GET' && str_contains(implode(';', $http->header('Cookie')), 'ROUTEID=.node1'));
    }

    public function test_client_error_records_safe_failure_and_retry_reconciles_remote_success(): void
    {
        Notification::fake();
        [$request] = $this->approved();
        $this->enable();
        Http::preventStrayRequests();
        Http::fake(['https://sap.invalid/b1s/v2/Login' => Http::response(['SessionId' => 'session']),
            'https://sap.invalid/b1s/v2/PurchaseRequests*' => Http::response(['error' => ['message' => 'secret credential data']], 400)]);
        $this->send($request);
        $this->assertSame(S::SapError, $request->fresh()->status);
        $this->assertStringNotContainsString('secret', $request->fresh()->sap_last_error);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://sap.invalid/b1s/v2/PurchaseRequests*' => Http::response(['value' => [['DocEntry' => 8, 'DocNum' => 1008]]])]);
        $this->send($request);
        $this->assertSame(S::SentToSap, $request->fresh()->status);
        $this->assertNull($request->fresh()->sap_last_error);
    }

    private function fakeState(array $receipts, array $returns = [], bool $closed = false): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://sap.invalid/b1s/v2/Login' => Http::response(['SessionId' => 'session']),
            'https://sap.invalid/b1s/v2/PurchaseRequests(7)*' => Http::response(['DocEntry' => 7, 'Cancelled' => 'tNO', 'DocumentStatus' => $closed ? 'bost_Close' : 'bost_Open']),
            'https://sap.invalid/b1s/v2/PurchaseOrders*' => Http::response(['value' => [
                ['DocEntry' => 10, 'DocNum' => 1010, 'DocumentLines' => [['LineNum' => 0, 'BaseType' => 1470000113, 'BaseEntry' => 7, 'BaseLine' => 0, 'Quantity' => 2, 'RemainingOpenQuantity' => 0], ['LineNum' => 1, 'BaseType' => 1470000113, 'BaseEntry' => 999, 'BaseLine' => 1]]],
                ['DocEntry' => 11, 'DocNum' => 1011, 'DocumentLines' => [['LineNum' => 0, 'BaseType' => 1470000113, 'BaseEntry' => 7, 'BaseLine' => 1]]],
            ]]),
            'https://sap.invalid/b1s/v2/PurchaseDeliveryNotes*' => Http::response(['value' => $receipts]),
            'https://sap.invalid/b1s/v2/PurchaseReturns*' => Http::response(['value' => $returns]),
        ]);
    }

    private function sync(ProcurementRequest $request): void
    {
        (new SyncProcurementFromSap($request->id))->handle(app(PurchaseRequestService::class));
        $request->refresh();
    }

    public function test_real_receipts_per_line_drive_partial_and_complete_delivery_and_inventory_is_idempotent(): void
    {
        Notification::fake();
        [$request, $it] = $this->approved([
            ['category' => 'hardware', 'description' => 'Monitor', 'quantity' => '2', 'unit_price_eur' => '100'],
            ['category' => 'license', 'description' => 'Software', 'quantity' => '1', 'unit_price_eur' => '100', 'vendor_name' => 'Anbieter', 'term_months' => 12],
        ]);
        DB::transaction(fn () => $request->recordSapSubmission(['DocEntry' => 7, 'DocNum' => 1007]));
        $this->enable();
        Http::preventStrayRequests();
        $this->fakeState([], [], true);
        $this->sync($request);
        $this->assertSame(S::Ordered, $request->status);
        $this->assertDatabaseCount('assets', 0);
        $receipts = [['DocEntry' => 20, 'DocumentLines' => [['LineNum' => 0, 'BaseType' => 22, 'BaseEntry' => 10, 'BaseLine' => 0, 'Quantity' => 1], ['LineNum' => 1, 'BaseType' => 22, 'BaseEntry' => 10, 'BaseLine' => 1, 'Quantity' => 100]]]];
        $this->fakeState($receipts);
        $this->sync($request);
        $this->assertSame(S::PartiallyReceived, $request->status);
        $this->assertSame(100, $request->items()->first()->received_hundredths);
        $this->assertDatabaseCount('assets', 0);
        $receipts[0]['DocumentLines'][0]['Quantity'] = 2;
        $this->fakeState($receipts);
        $this->sync($request);
        $this->assertSame(S::PartiallyReceived, $request->status);
        $receipts[] = ['DocEntry' => 21, 'DocumentLines' => [['LineNum' => 0, 'BaseType' => 22, 'BaseEntry' => 11, 'BaseLine' => 0, 'Quantity' => 1]]];
        $this->fakeState($receipts);
        $this->sync($request);
        $this->sync($request);
        $this->assertSame(S::Received, $request->status);
        $this->assertDatabaseCount('assets', 2);
        $this->assertDatabaseCount('contracts', 1);
        Notification::assertSentTo($it, ProcurementNotification::class, fn ($notification): bool => $notification->headline === 'Delivered');
        $this->fakeState($receipts, [['DocEntry' => 30, 'DocumentLines' => [['LineNum' => 0, 'BaseType' => 20, 'BaseEntry' => 20, 'BaseLine' => 0, 'Quantity' => 1]]]]);
        $this->sync($request);
        $this->assertSame(S::PartiallyReceived, $request->status);
        $this->fakeState($receipts);
        $this->sync($request);
        $this->assertSame(S::Received, $request->status);
        $this->assertDatabaseCount('assets', 2);

        try {
            $request->transitionTo(S::Completed, $it);
            $this->fail('Unfinished inventory completed');
        } catch (ValidationException) {
        }
        foreach (Asset::all() as $asset) {
            $this->assertSame('procurement', $asset->creation_source);
            $asset->update(['asset_tag' => 'INV-'.$asset->id, 'serial_number' => 'SN-'.$asset->id, 'location' => 'Büro']);
        }
        Contract::sole()->update(['status' => 'active']);
        $request->transitionTo(S::Completed, $it);
        $this->assertSame(S::Completed, $request->status);
        Http::assertSent(fn ($http): bool => str_contains($http->url(), 'PurchaseDeliveryNotes'));
    }

    public function test_returned_quantities_are_subtracted_and_cannot_complete_a_line(): void
    {
        Notification::fake();
        [$request] = $this->approved();
        DB::transaction(fn () => $request->recordSapSubmission(['DocEntry' => 7, 'DocNum' => 1007]));
        $this->enable();
        Http::preventStrayRequests();
        $this->fakeState([['DocEntry' => 20, 'DocumentLines' => [['LineNum' => 0, 'BaseType' => 22, 'BaseEntry' => 10, 'BaseLine' => 0, 'Quantity' => 1]]]],
            [['DocEntry' => 30, 'DocumentLines' => [['LineNum' => 0, 'BaseType' => 20, 'BaseEntry' => 20, 'BaseLine' => 0, 'Quantity' => 1]]]]);
        $this->sync($request);
        $this->assertSame(S::Ordered, $request->status);
        $this->assertSame(0, $request->items()->first()->received_hundredths);
        Http::assertSent(fn ($http): bool => str_contains($http->url(), 'PurchaseReturns'));
    }

    public function test_pagination_aggregates_all_pages_without_following_external_next_links(): void
    {
        $this->enable();
        Http::preventStrayRequests();
        Http::fake(['https://sap.invalid/b1s/v2/Login' => Http::response(['SessionId' => 'session']), 'https://sap.invalid/b1s/v2/PurchaseOrders*' => Http::sequence()
            ->push(['value' => [['DocEntry' => 1]], '@odata.nextLink' => 'https://evil.invalid/secret'])->push(['value' => [['DocEntry' => 2]]])]);
        $rows = app(ServiceLayerClient::class)->all('PurchaseOrders');
        $this->assertSame([['DocEntry' => 1], ['DocEntry' => 2]], $rows);
        Http::assertSentCount(3);
    }

    public function test_ambiguous_network_failure_is_reconciled_before_retrying_a_post(): void
    {
        Notification::fake();
        [$request] = $this->approved();
        $this->enable();
        Http::preventStrayRequests();
        $posts = 0;
        Http::fake(['https://sap.invalid/b1s/v2/Login' => Http::response(['SessionId' => 'session']), 'https://sap.invalid/b1s/v2/PurchaseRequests*' => function ($http) use (&$posts) {
            if ($http->method() === 'GET') {
                return Http::response(['value' => $posts > 0 ? [['DocEntry' => 9, 'DocNum' => 1009]] : []]);
            }
            $posts++;
            throw new ConnectionException('Lost response');
        }]);
        try {
            $this->send($request);
            $this->fail('Network failure hidden');
        } catch (ConnectionException) {
        }
        $this->assertSame(S::Approved, $request->fresh()->status);
        $this->send($request);
        $this->assertSame(1, $posts);
        $this->assertSame(S::SentToSap, $request->fresh()->status);
        Http::assertSentCount(3);
    }

    public function test_final_retry_failure_marks_safe_error_and_disabled_queue_does_not_send(): void
    {
        Notification::fake();
        Http::preventStrayRequests();
        Http::fake();
        [$request] = $this->approved();
        (new SendProcurementToSap($request->id))->failed(new \RuntimeException('Sensitive remote details'));
        $this->assertSame(S::SapError, $request->fresh()->status);
        $this->assertStringNotContainsString('Sensitive', $request->fresh()->sap_last_error);
        $this->send($request);
        Http::assertNothingSent();
    }

    public function test_approval_dispatches_sap_only_after_commit_and_rollbacks_dispatch_nothing(): void
    {
        Notification::fake();
        Queue::fake([SendProcurementToSap::class]);
        $this->enable();
        DB::beginTransaction();
        [$request] = $this->approved();
        Queue::assertNothingPushed();
        DB::rollBack();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Queue::assertNothingPushed();
        [$committed] = $this->approved();
        Queue::assertPushed(SendProcurementToSap::class, fn ($job): bool => $job->requestId === $committed->id && $job->afterCommit === true);
        Queue::assertPushed(SendProcurementToSap::class, 1);
    }
}
