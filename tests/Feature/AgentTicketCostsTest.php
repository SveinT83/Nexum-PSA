<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Integration\Support\AgentTicketCommands;
use App\Modules\Storage\Models\Item;
use App\Modules\Storage\Models\Warehouse;
use App\Modules\Ticket\Actions\ReserveTicketStorageItem;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Support\TicketQuoteCostPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTicketCostsTest extends TestCase
{
    use RefreshDatabase;

    public function test_costs_route_through_native_approval_and_stock_reservations_are_customer_bound(): void
    {
        $org = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach (['ticket.view', 'ticket.update', 'ticket.plan_cost', 'storage.reserve', 'storage.pick'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('Cost integration fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => $org, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'employee',
            'X-Nexum-Expected-User' => (string) $actor->id];
        $invoke = function (string $name, array $args) use ($headers) {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/nexum.tickets.'.$name, ['arguments' => $args],
                $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
        };

        $client = Client::factory()->create();
        $ticket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Cost fixture', 'owner_id' => $actor->id], $actor);
        $target = ['client_id' => $client->id, 'ticket_id' => $ticket->id];
        foreach (['add_manual_cost', 'add_manual_cost_receipt', 'cost_entry', 'cost_pick_preview', 'update_reserved_cost', 'update_reserved_cost_receipt',
            'release_reserved_cost', 'release_reserved_cost_receipt'] as $tool) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id,
                'object_id' => $ticket->id, 'tool' => 'nexum.tickets.'.$tool]);
        }

        app(TicketQuoteCostPolicy::class)->update(['quote_required_cost_threshold' => 100]);
        $cost = $target + ['expected_revision' => AgentTicketCommands::revision($ticket->refresh()), 'idempotency_key' => (string) Str::uuid(),
            'item_name' => 'Fixture item', 'quantity' => 1, 'unit_price_ex_vat' => 50];
        $receipt = $invoke('add_manual_cost', $cost)->assertOk()->assertJsonPath('data.routed_to', 'actual_cost')->json();
        $invoke('add_manual_cost', $cost)->assertOk()->assertExactJson($receipt);
        $invoke('add_manual_cost_receipt', ['client_id' => $client->id, 'scope_id' => $ticket->id, 'idempotency_key' => $cost['idempotency_key']])->assertOk()
            ->assertExactJson($receipt);
        $invoke('add_manual_cost', array_replace($cost, ['expected_revision' => AgentTicketCommands::revision($ticket->refresh()),
            'idempotency_key' => (string) Str::uuid(), 'quantity' => 2]))->assertOk()->assertJsonPath('data.routed_to', 'quote_scope');
        $this->assertSame(1, $ticket->costEntries()->where('status', 'manual')->count());
        $this->assertSame(1, $ticket->plannedLines()->count());

        $warehouse = Warehouse::query()->create(['name' => 'Fixture warehouse', 'code' => 'F01', 'is_active' => true]);
        $item = Item::query()->create(['warehouse_id' => $warehouse->id, 'sku' => 'F01-001', 'name' => 'Warehouse fixture item',
            'qty_on_hand' => 9, 'qty_reserved' => 0, 'sale_price' => 10, 'status' => 'active']);
        $entry = app(ReserveTicketStorageItem::class)->handle($ticket, $item, ['quantity' => 2, 'note' => 'Keep this'], $actor);
        $stock = $target + ['cost_entry_id' => $entry->id];
        $revision = $invoke('cost_entry', $stock)->assertOk()->json('revision');
        $invoke('cost_pick_preview', $stock)->assertOk()->assertJsonPath('allowed', true)->assertJsonPath('revision', $revision)
            ->assertJsonMissingPath('preview_token')->assertJsonMissingPath('on_hand');
        $actor->revokePermissionTo('storage.pick');
        $invoke('cost_pick_preview', $stock)->assertForbidden();

        $update = $stock + ['quantity' => 3, 'expected_revision' => $revision, 'idempotency_key' => (string) Str::uuid()];
        $entry->reservation->forceFill(['source_id' => (string) ($ticket->id + 200)])->save();
        $invoke('update_reserved_cost', $update)->assertNotFound();
        $entry->reservation->forceFill(['source_id' => (string) $ticket->id])->save();
        $invoke('update_reserved_cost', $update)->assertOk()->assertJsonPath('data.quantity', 3);
        $this->assertSame('Keep this', $entry->refresh()->note);
        $this->assertSame(3, $item->refresh()->qty_reserved);
        $release = $stock + ['expected_revision' => $invoke('cost_entry', $stock)->assertOk()->json('revision'), 'idempotency_key' => (string) Str::uuid()];
        $invoke('release_reserved_cost', $release)->assertOk()->assertJsonPath('data.billing_status', 'cancelled');
        $this->assertSame(0, $item->refresh()->qty_reserved);
        $this->assertSame(9, $item->qty_on_hand);
        $actor->revokePermissionTo('storage.reserve');
        $invoke('release_reserved_cost', $release)->assertForbidden();
    }
}
