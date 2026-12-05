<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Documentation\Models\Vendor;
use App\Modules\Integration\Support\AgentTicketCommands;
use App\Modules\Integration\Support\AgentTicketPlannedLineTools as Tools;
use App\Modules\Sales\Actions\BuildSalesQuoteAcceptanceSnapshot;
use App\Modules\Sales\Models\SalesQuoteConversionPlan;
use App\Modules\Storage\Models\Item;
use App\Modules\Storage\Models\PurchaseOrder;
use App\Modules\Storage\Models\PurchaseOrderLine;
use App\Modules\Storage\Models\Warehouse;
use App\Modules\Ticket\Actions\EnsureTicketDefaults;
use App\Modules\Ticket\Actions\EnsureTicketSalesQuote;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketPlannedLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class AgentTicketPlannedLineToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        Role::findOrCreate('Tech', 'web');
        app(EnsureTicketDefaults::class)->handle();
        Queue::fake();
    }

    public function test_storage_planning_enforces_current_revisions_exact_grant_and_current_native_token(): void
    {
        [$actor, $headers] = $this->employee();
        [, $colleague] = $this->employee();
        $ticket = $this->ticket($actor);
        $scope = ['client_id' => $ticket->client_id, 'ticket_id' => $ticket->id];
        $item = $this->item();
        $this->grant($headers, $scope, Tools::ADD, 0);
        $add = $scope + ['expected_revision' => AgentTicketCommands::revision($ticket->fresh()),
            'storage_item_id' => $item->id, 'quantity' => 2, 'idempotency_key' => (string) Str::uuid()];
        $this->invoke(Tools::ADD, $add, $headers)->assertForbidden();
        foreach ([Tools::ADD, Tools::ADD.'_receipt', Tools::READ, Tools::REMOVE, Tools::REMOVE.'_receipt'] as $tool) {
            $this->grant($headers, $scope, $tool);
        }
        $this->invoke(Tools::ADD, $add, array_diff_key($headers, ['X-Nexum-Native-Bearer' => true]))->assertForbidden();
        $this->invoke(Tools::ADD, $add, array_replace($headers, ['X-Nexum-Native-Bearer' => $colleague['X-Nexum-Native-Bearer']]))->assertForbidden();
        $result = $this->invoke(Tools::ADD, $add, $headers)->assertOk()->assertJsonPath('status', 'committed')
            ->assertJsonPath('data.storage_item_id', $item->id)->json();
        $this->invoke(Tools::ADD, $add, $headers)->assertOk()->assertExactJson($result);
        $this->invoke(Tools::ADD.'_receipt', $scope + ['idempotency_key' => $add['idempotency_key']], $headers)
            ->assertOk()->assertExactJson($result);
        $this->invoke(Tools::ADD, array_replace($add, ['quantity' => 3]), $headers)->assertConflict();

        $line = TicketPlannedLine::findOrFail($result['data']['id']);
        $selection = $scope + ['planned_line_id' => $line->id];
        $foreignClient = $this->ticket($actor)->client_id;
        $this->grant($headers, ['client_id' => $foreignClient, 'ticket_id' => $ticket->id], Tools::READ);
        $this->invoke(Tools::READ, array_replace($selection, ['client_id' => $foreignClient]), $headers)->assertNotFound();
        $revision = $this->invoke(Tools::READ, $selection, $headers)->assertOk()->assertJsonPath('data.id', $line->id)->json('data.revision');
        $this->assertSame($result['data']['revision'], $revision);
        $delete = $selection + ['expected_revision' => $revision, 'idempotency_key' => (string) Str::uuid()];
        $line->update(['name' => 'Updated fixture name']);
        $this->invoke(Tools::REMOVE, $delete, $headers)->assertConflict();
        $delete['expected_revision'] = $this->invoke(Tools::READ, $selection, $headers)->assertOk()->json('data.revision');
        $deleted = $this->invoke(Tools::REMOVE, $delete, $headers)->assertOk()->assertJsonPath('data.deleted', true)->json();
        $this->assertModelMissing($line);
        $this->grant($colleague, $scope, Tools::REMOVE.'_receipt');
        $receipt = $scope + ['idempotency_key' => $delete['idempotency_key']];
        $this->invoke(Tools::REMOVE.'_receipt', $receipt, $colleague)->assertOk()->assertExactJson(['status' => 'not_found']);
        $this->invoke(Tools::REMOVE.'_receipt', $receipt, $headers)->assertOk()->assertExactJson($deleted);
        $actor->revokePermissionTo('ticket.plan_cost');
        $this->invoke(Tools::REMOVE.'_receipt', $receipt, $headers)->assertForbidden();
    }

    public function test_selective_fulfilment_preserves_acceptance_and_returns_the_granted_purchase_line_only(): void
    {
        [$actor, $headers] = $this->employee();
        $ticket = $this->ticket($actor);
        $scope = ['client_id' => $ticket->client_id, 'ticket_id' => $ticket->id];
        $stock = $this->item();
        $vendor = Vendor::create(['name' => 'Fixture supplier', 'is_supplier' => true, 'is_active' => true]);
        $warehouse = Warehouse::create(['name' => 'Fixture warehouse', 'code' => 'fixture', 'is_active' => true]);
        $supplier = $this->item(['warehouse_id' => $warehouse->id, 'primary_vendor_id' => $vendor->id, 'can_be_ordered' => true, 'qty_on_hand' => 0]);
        foreach ([Tools::ADD, Tools::READ, Tools::REMOVE, Tools::CONVERT, Tools::CONVERT.'_receipt', Tools::PURCHASE, Tools::PURCHASE.'_receipt'] as $tool) {
            $this->grant($headers, $scope, $tool);
        }
        $lines = collect([$stock, $supplier, $stock])->map(function (Item $item) use ($ticket, $scope, $headers): TicketPlannedLine {
            $line = $this->invoke(Tools::ADD, $scope + ['storage_item_id' => $item->id, 'quantity' => 2,
                'expected_revision' => AgentTicketCommands::revision($ticket->fresh()), 'idempotency_key' => (string) Str::uuid()], $headers)
                ->assertOk()->json('data.id');

            return TicketPlannedLine::findOrFail($line);
        });
        $version = app(EnsureTicketSalesQuote::class)->handle($ticket->fresh(), $actor);
        $internalLines = $version->lines()->get()->keyBy(fn ($line) => (int) data_get($line->snapshot, 'ticket_planned_line_id'));
        $internalLines[$lines[2]->id]->update(['is_required' => false]);
        $selectedIds = [$internalLines[$lines[0]->id]->id, $internalLines[$lines[1]->id]->id];
        $snapshot = app(BuildSalesQuoteAcceptanceSnapshot::class)->handle($version->fresh(), ['name' => 'Synthetic reviewer', 'selected_line_ids' => $selectedIds]);
        $acceptance = $version->acceptanceSnapshot()->create($snapshot + ['accepted_at' => now(), 'accepted_by_name' => 'Synthetic reviewer', 'source_method' => 'public_link']);
        $version->forceFill(['status' => 'accepted', 'accepted_at' => $acceptance->accepted_at])->save();
        $plans = $lines->map(function (TicketPlannedLine $line) use ($internalLines, $acceptance, $version): SalesQuoteConversionPlan {
            $line->forceFill(['status' => 'approved', 'approved_quote_version_id' => $version->id])->save();

            $quoteLine = $internalLines[$line->id];

            return SalesQuoteConversionPlan::create(['quote_version_id' => $version->id, 'acceptance_snapshot_id' => $acceptance->id,
                'quote_line_id' => $quoteLine->id, 'target_domain' => 'ticket', 'target_type' => 'ticket_planned_line',
                'accepted_line_snapshot' => collect($acceptance->selected_lines)->firstWhere('id', $quoteLine->id) ?? [],
                'status' => 'pending', 'idempotency_key' => (string) Str::uuid()]);
        });
        $arguments = $lines->map(function (TicketPlannedLine $line) use ($scope, $headers): array {
            $selection = $scope + ['planned_line_id' => $line->id];

            return $selection + ['idempotency_key' => (string) Str::uuid(),
                'expected_revision' => $this->invoke(Tools::READ, $selection, $headers)->assertOk()->json('data.revision')];
        });
        $this->assertSame($selectedIds, $acceptance->selected_line_ids);
        $this->invoke(Tools::REMOVE, $arguments[0], $headers)->assertConflict();
        $this->invoke(Tools::CONVERT, $arguments[2], $headers)->assertConflict();
        $this->invoke(Tools::CONVERT, $arguments[1], $headers)->assertConflict();
        $actor->revokePermissionTo('storage.reserve');
        $this->invoke(Tools::CONVERT, $arguments[0], $headers)->assertForbidden();
        $actor->givePermissionTo('storage.reserve');

        $converted = $this->invoke(Tools::CONVERT, $arguments[0], $headers)->assertOk()->assertJsonPath('data.kind', 'storage_reservation')->json();
        $this->assertSame($actor->id, (int) $plans[0]->fresh()->processed_by);
        $this->assertSame('pending', $plans[1]->fresh()->status);
        $this->assertSame('pending', $plans[2]->fresh()->status);
        $this->assertSame(2, $stock->fresh()->qty_reserved);
        $this->invoke(Tools::CONVERT.'_receipt', $scope + ['idempotency_key' => $arguments[0]['idempotency_key']], $headers)
            ->assertOk()->assertExactJson($converted);

        $order = PurchaseOrder::create(['po_number' => 'DRAFT-FIXTURE', 'vendor_id' => $vendor->id, 'deliver_to_warehouse_id' => $warehouse->id,
            'status' => 'draft', 'currency' => 'NOK', 'notes' => 'Draft purchase needs created from Tickets. No vendor order has been sent.']);
        $foreign = $this->ticket($actor);
        $unrelated = $order->lines()->create(['item_id' => $supplier->id, 'ticket_id' => $foreign->id,
            'item_name_snapshot' => 'Unrelated fixture line', 'qty_ordered' => 1, 'qty_received' => 0, 'currency' => 'NOK']);
        $purchase = $this->invoke(Tools::PURCHASE, $arguments[1], $headers)->assertOk()->assertJsonPath('data.kind', 'purchase_need')
            ->assertJsonPath('data.ticket_id', $ticket->id)->assertJsonMissingPath('data.purchase_order_id')->assertJsonMissingPath('data.metadata')->json();
        $record = PurchaseOrderLine::findOrFail($purchase['data']['id']);
        $this->assertSame($order->id, (int) $record->purchase_order_id);
        $this->assertSame($actor->id, (int) $record->created_by);
        $this->assertSame($actor->id, (int) $plans[1]->fresh()->processed_by);
        $this->assertSame($foreign->id, (int) $unrelated->fresh()->ticket_id);
        $this->assertSame('draft', $order->fresh()->status);
        $this->invoke(Tools::PURCHASE, $arguments[1], $headers)->assertOk()->assertExactJson($purchase);
        $this->invoke(Tools::PURCHASE.'_receipt', $scope + ['idempotency_key' => $arguments[1]['idempotency_key']], $headers)
            ->assertOk()->assertExactJson($purchase);
    }

    private function employee(): array
    {
        $actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $actor->assignRole('Tech');
        foreach (['ticket.view', 'ticket.plan_cost', 'ticket.update', 'storage.view', 'storage.reserve', 'storage.purchase_manage', 'sales.quote_manage'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $id = (string) Str::uuid();
        $caller = $actor->createToken('Fixture caller', ['nexum.mcp.use'], now()->addHour());
        $native = $actor->createToken('Fixture native Ticket', ['tickets.actions', 'tickets.costs.read'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $caller->accessToken->id, 'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$caller->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $actor->id,
            'X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken]];
    }

    private function ticket(User $actor): Ticket
    {
        return app(StoreTicket::class)->handle(['subject' => 'Synthetic fulfilment fixture', 'client_id' => Client::factory()->create()->id, 'owner_id' => $actor->id], $actor);
    }

    private function item(array $attributes = []): Item
    {
        return Item::create($attributes + ['warehouse_id' => Warehouse::firstOrCreate(['code' => 'default-fixture'], ['name' => 'Fixture default warehouse'])->id,
            'name' => 'Fixture stock item', 'sku' => (string) Str::uuid(), 'sale_price' => 100,
            'purchase_price' => 40, 'qty_on_hand' => 10, 'qty_reserved' => 0, 'status' => 'active']);
    }

    private function grant(array $headers, array $scope, string $tool, ?int $object = null): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $headers['X-Nexum-Principal'], 'client_id' => $scope['client_id'],
            'tool' => $tool, 'object_id' => $object ?? $scope['ticket_id']]);
    }

    private function invoke(string $tool, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args], $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
