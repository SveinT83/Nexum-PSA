<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Documentation\Models\Vendor;
use App\Modules\Storage\Models\Item;
use App\Modules\Storage\Models\PurchaseOrder;
use App\Modules\Storage\Models\Warehouse;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketPlannedLine;
use App\Modules\WorkContext\Actions\ResolveWorkContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentStoragePurchasesTest extends TestCase
{
    use RefreshDatabase;

    public function test_direct_purchase_reads_keep_tickets_separate_and_require_every_order_line_to_match_the_customer(): void
    {
        $org = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $employee->givePermissionTo(Permission::findOrCreate('storage.purchase_view', 'web'));
        $token = $employee->createToken('storage direct purchase fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $employee->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => $org, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'employee',
            'X-Nexum-Expected-User' => (string) $employee->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $name, array $args) => $this->postJson('/api/v1/agent-access/tools/nexum.purchases.'.$name, ['arguments' => $args], $headers);
        $grant = fn (string $name, int $client, ?int $order = null) => DB::table('mcp_tool_grants')->insert(['principal_id' => $principal,
            'client_id' => $client, 'object_id' => $order ?? 0, 'tool' => 'nexum.purchases.'.$name]);

        $client = Client::factory()->create(['active' => true]);
        $other = Client::factory()->create(['active' => true]);
        $work = app(ResolveWorkContext::class);
        $workspace = $work->client($client);
        $foreignWorkspace = $work->client($other);
        $ticket = Ticket::factory()->create(['client_id' => $client->id, 'work_context_id' => $workspace->id,
            'ticket_key' => 'SECRET-ORIGINAL-TICKET', 'subject' => 'Sensitive purchase support title']);
        $foreign = Ticket::factory()->create(['client_id' => $other->id, 'work_context_id' => $foreignWorkspace->id]);
        $invalid = Ticket::factory()->create(['client_id' => $client->id, 'work_context_id' => $foreignWorkspace->id]);
        $transferred = Ticket::factory()->create(['client_id' => $client->id, 'work_context_id' => $workspace->id,
            'metadata' => ['transfer_message_cutoff' => 0]]);
        $planned = TicketPlannedLine::create(['ticket_id' => $foreign->id, 'line_type' => 'item', 'name' => 'Fixture planned', 'status' => 'draft']);
        $warehouse = Warehouse::create(['name' => 'Fixture Warehouse', 'code' => 'MCP-PURCHASE', 'is_active' => true]);
        $vendor = Vendor::create(['name' => 'Fixture Supplier', 'vendor_code' => 'MCP-VENDOR', 'is_vendor' => true, 'is_supplier' => true, 'is_active' => true]);
        $article = fn (string $code) => Item::create(['warehouse_id' => $warehouse->id, 'sku' => $code, 'name' => $code,
            'can_be_ordered' => true, 'status' => 'active', 'track_batch' => true]);
        $item = $article('Fixture product');
        $outsideItem = $article('Outside product');
        $newOrder = fn (string $code, string $status = 'ordered') => PurchaseOrder::create(['po_number' => $code, 'status' => $status,
            'vendor_id' => $vendor->id, 'supplier_name_snapshot' => $vendor->name, 'deliver_to_warehouse_id' => $warehouse->id,
            'currency' => 'NOK', 'ordered_at' => today(), 'expected_at' => today()->addDay(), 'created_by' => $employee->id, 'updated_by' => $employee->id,
            'metadata' => ['secret' => 'Do not expose order provider/snapshot data'], 'notes' => 'Do not expose order notes', 'vendor_ref' => 'Fixture supplier reference '.$code]);
        $line = fn (PurchaseOrder $order, ?Ticket $linked, array $extra = []) => $order->lines()->create($extra + ['ticket_id' => $linked?->id,
            'item_id' => $item->id, 'item_name_snapshot' => $item->name, 'sku_snapshot' => $item->sku, 'qty_ordered' => 3,
            'qty_received' => 1, 'qty_cancelled' => 0, 'unit_cost' => 199, 'tax_rate' => 25, 'currency' => 'NOK',
            'metadata' => ['kind' => 'ticket_purchase_need', 'ticket_key' => $linked?->ticket_key, 'approved_quote_version_id' => 987654],
            'created_by' => $employee->id, 'updated_by' => $employee->id]);

        $allowed = $newOrder('PO-Allowed');
        $first = $line($allowed, $ticket);
        $second = $line($allowed, $ticket, ['qty_received' => 0]);
        $draft = $newOrder('PO-Draft', 'draft');
        $line($draft, $ticket);
        $mixed = $newOrder('PO-Mixed');
        $foreignLine = $line($mixed, $foreign);
        $line($mixed, $ticket);
        $unlinked = $newOrder('PO-Unlinked');
        $line($unlinked, $ticket);
        $line($unlinked, null);
        $mismatch = $newOrder('PO-Bad-Context');
        $line($mismatch, $invalid);
        $history = $newOrder('PO-Transferred');
        $line($history, $transferred);
        $wrongPlan = $newOrder('PO-Foreign-Plan');
        $line($wrongPlan, $ticket, ['ticket_planned_line_id' => $planned->id]);
        $empty = $newOrder('PO-Empty');
        $target = ['client_id' => $client->id, 'purchase_order_id' => $allowed->id];

        $call('list', ['client_id' => $client->id])->assertForbidden();
        $grant('list', $client->id);
        $call('list', ['client_id' => $client->id, 'limit' => 1])->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $allowed->id)->assertJsonPath('next_after', $allowed->id);
        $call('list', ['client_id' => $client->id, 'after' => $allowed->id])->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $draft->id);
        $call('list', ['client_id' => $client->id, 'status' => 'ordered'])->assertOk()->assertJsonPath('items.0.id', $allowed->id);
        $call('list', ['client_id' => $other->id])->assertForbidden();
        foreach ([$mixed, $unlinked, $mismatch, $history, $wrongPlan, $empty] as $denied) {
            $grant('order', $client->id, $denied->id);
            $call('order', ['client_id' => $client->id, 'purchase_order_id' => $denied->id])->assertNotFound();
        }
        foreach (['order', 'lines', 'line', 'item', 'edit_context', 'receiving_context'] as $name) {
            $grant($name, $client->id, $allowed->id);
        }
        $call('order', $target)->assertOk()->assertJsonPath('data.progress.qty_ordered', 6)
            ->assertJsonPath('data.progress.qty_outstanding', 5)->assertJsonMissingPath('data.metadata')
            ->assertJsonMissingPath('data.notes')->assertJsonMissingPath('data.vendor_ref');
        $call('lines', $target + ['limit' => 1])->assertOk()->assertJsonPath('items.0.id', $first->id)->assertJsonPath('next_after', $first->id);
        $call('lines', $target + ['after' => $first->id])->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $second->id)->assertJsonMissingPath('items.0.ticket_id');
        $call('line', $target + ['purchase_line_id' => $foreignLine->id])->assertNotFound();
        $detail = $target + ['purchase_line_id' => $first->id];
        $call('line', $detail)->assertOk()->assertJsonPath('data.unit_cost', 199)->assertJsonMissingPath('data.ticket')
            ->assertJsonMissingPath('data.ticket_id')->assertJsonMissingPath('data.metadata');
        $employee->givePermissionTo(Permission::findOrCreate('ticket.view', 'web'));
        $call('line', $detail)->assertOk()->assertJsonMissingPath('data.ticket_planned_line_id')->assertJsonMissingPath('data.metadata');
        $call('line', $detail + ['include_ticket' => true])->assertUnprocessable();
        $call('item', $target + ['item_id' => $item->id])->assertForbidden();
        $employee->givePermissionTo(Permission::findOrCreate('storage.view', 'web'));
        $guide = fn (array $args) => $this->postJson('/api/v1/agent-access/tools/nexum.storage.guide', ['arguments' => $args], $headers);
        $guide(['client_id' => $client->id])->assertForbidden();
        DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id, 'object_id' => 0, 'tool' => 'nexum.storage.guide']);
        $api = $employee->createToken('native storage guide fixture', ['storage.read'], now()->addHour());
        foreach (['inventory', 'items', 'suppliers', 'picking', 'purchasing', 'automation'] as $topic) {
            \Illuminate\Support\Facades\Auth::forgetGuards();
            $native = $this->get('/api/v1/storage/docs?topic='.$topic, ['Authorization' => 'Bearer '.$api->plainTextToken])->assertOk();
            \Illuminate\Support\Facades\Auth::forgetGuards();
            $guide(['client_id' => $client->id, 'topic' => $topic])->assertOk()
                ->assertJsonPath('markdown', file_get_contents($native->baseResponse->getFile()->getPathname()));
        }
        $guide(['client_id' => $client->id, 'topic' => 'unknown'])->assertNotFound();
        $call('item', $target + ['item_id' => $item->id])->assertOk()->assertJsonPath('data.track_batch', true)->assertJsonMissingPath('data.qty_on_hand');
        $call('item', $target + ['item_id' => $outsideItem->id])->assertNotFound();
        $call('edit_context', $target)->assertForbidden();
        $employee->givePermissionTo(Permission::findOrCreate('storage.purchase_manage', 'web'));
        $call('edit_context', $target)->assertOk()->assertJsonPath('data.has_operational_history', false)->assertJsonMissingPath('data.items');
        $call('receiving_context', $target)->assertForbidden();
        $employee->givePermissionTo(Permission::findOrCreate('storage.purchase_receive', 'web'));
        $call('receiving_context', $target)->assertOk()->assertJsonPath('data.purchase_order.progress.qty_outstanding', 5)
            ->assertJsonMissingPath('data.idempotency_token');
        $line($allowed, $foreign);
        $call('lines', $target)->assertNotFound();
        $call('line', $detail)->assertNotFound();
        $call('item', $target + ['item_id' => $item->id])->assertNotFound();
    }
}
