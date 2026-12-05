<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Models\Contracts\ClientContractTimeConsumption;
use App\Modules\Commercial\Models\Contracts\ContractItem;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Models\Economy\Units;
use App\Modules\Commercial\Models\Services\Services;
use App\Modules\Economy\Models\EconomyOrder;
use App\Modules\Economy\Models\EconomyOrderLine;
use App\Modules\Economy\Support\EconomyMutex;
use App\Modules\Task\Actions\StoreTask;
use App\Modules\Task\Models\Task;
use App\Modules\Task\Models\TaskTimeEntry;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketTimeEntry;
use App\Modules\WorkContext\Actions\ResolveWorkContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTimebankReversalTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Client $client;

    private ContractItem $item;

    private string $principal;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->travelTo(now()->setDate(2026, 11, 9)->startOfDay());
        $organization = (string) Str::uuid();
        $this->principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test', 'commercial.timebank_corrections_enabled' => true]);
        $this->actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach (['client.view', 'commercial.timebank.view', 'commercial.timebank.reverse', 'ticket.view', 'task.view', 'economy.order_manage'] as $permission) {
            $this->actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $this->actor->createToken('synthetic timebank reversal', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $this->principal, 'user_id' => $this->actor->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $this->headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $this->principal, 'X-Nexum-Expected-Kind' => 'employee',
            'X-Nexum-Expected-User' => (string) $this->actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $this->client = Client::factory()->create();
        $unit = Units::create(['name' => 'Fixture hour', 'short' => 'fh']);
        $service = Services::create(['sku' => 'MCP-REVERSAL-TEST', 'name' => 'Hourly timebank', 'unitId' => $unit->id, 'status' => 'Active',
            'billing_cycle' => 'monthly', 'price_ex_vat' => 100, 'price_currency' => 'NOK', 'timebank_enabled' => true,
            'timebank_minutes' => 600, 'timebank_interval' => 'yearly', 'created_by_user_id' => $this->actor->id, 'updated_by_user_id' => $this->actor->id]);
        $contract = Contracts::create(['client_id' => $this->client->id, 'description' => 'Fixture bank', 'start_date' => '2026-01-01',
            'end_date' => '2026-12-31', 'approval_status' => 'won', 'created_by' => $this->actor->id]);
        $this->item = $contract->items()->create(['service_id' => $service->id, 'name' => 'Fixture timebank', 'quantity' => 1, 'unit_price' => 100,
            'price_currency' => 'NOK', 'billing_interval' => 'monthly', 'unit' => 'hour']);
    }

    public function test_quick_reversal_preserves_employee_time_and_rejects_linked_economy_lines_without_the_native_scope(): void
    {
        $source = $this->quick(45);
        $other = $this->quick(30);
        $original = $source->fresh()->getRawOriginal();
        $reference = ['consumption_id' => $source->id];
        $this->grant('preview_quick_reversal', 0);
        $this->callTool('preview_quick_reversal', $reference + ['reason' => 'Scope fixture'])->assertForbidden();
        foreach (['preview_quick_reversal', 'reverse_quick_charge', 'reverse_quick_charge_receipt'] as $tool) {
            $this->grant($tool, $source->id);
            $this->grant($tool, $other->id);
        }
        $input = $reference + ['reason' => 'Wrong customer charge'];
        $this->callTool('preview_quick_reversal', ['client_id' => Client::factory()->create()->id] + $input)->assertForbidden();
        $revision = EconomyMutex::revision();
        $preview = $this->callTool('preview_quick_reversal', $input)->assertOk()->assertJsonPath('allowed', true)
            ->assertJsonPath('reversed_usage_minutes', 45)->assertJsonMissingPath('preview_token')->assertJsonMissingPath('draft_line_ids')->json();
        $this->assertSame($revision, EconomyMutex::revision());
        $this->assertDatabaseCount('commercial_timebank_corrections', 0);
        $key = (string) Str::uuid();
        $apply = $input + ['expected_revision' => $preview['revision'], 'preview_proof' => $preview['preview_proof'], 'idempotency_key' => $key];
        $this->callTool('reverse_quick_charge', array_replace($apply, ['consumption_id' => $other->id]))->assertConflict();
        $this->callTool('reverse_quick_charge', array_replace($apply, ['expected_revision' => str_repeat('0', 64)]))->assertConflict();
        $result = $this->callTool('reverse_quick_charge', $apply)->assertOk()->assertJsonPath('correction.preserved_employee_time', true)
            ->assertJsonPath('correction.effects.0.reversed_usage_minutes', 45)->assertJsonMissingPath('correction.result')->json();
        $this->callTool('reverse_quick_charge', $apply)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('operation_id', $result['operation_id']);
        $this->callTool('reverse_quick_charge_receipt', $reference + ['idempotency_key' => $key])->assertOk()->assertJsonPath('operation_status', 'committed')
            ->assertJsonPath('operation_id', $result['operation_id']);
        $this->callTool('reverse_quick_charge_receipt', ['consumption_id' => $other->id, 'idempotency_key' => $key])->assertOk()
            ->assertJsonPath('operation_status', 'not_found');
        $this->assertSame($original, $source->fresh()->getRawOriginal());

        $otherInput = array_replace($input, ['consumption_id' => $other->id]);
        $oldProof = $this->callTool('preview_quick_reversal', $otherInput)->assertOk()->assertJsonPath('allowed', true)->json();
        $order = EconomyOrder::create(['client_id' => $this->client->id, 'order_number' => 'MCP-FIXTURE-1', 'status' => 'draft',
            'period_start' => '2026-11-01', 'period_end' => '2026-11-30']);
        $line = EconomyOrderLine::create(['economy_order_id' => $order->id, 'client_id' => $this->client->id, 'source_type' => $other->getMorphClass(),
            'source_id' => $other->id, 'line_type' => 'quick_timebank_overuse', 'description' => 'Synthetic local line', 'quantity' => 30,
            'unit' => 'min', 'unit_price_ex_vat' => 10, 'line_total_ex_vat' => 300, 'total_inc_vat' => 375, 'currency' => 'NOK', 'status' => 'active']);
        $this->callTool('preview_quick_reversal', $otherInput)->assertOk()->assertJsonPath('allowed', false)->assertJsonPath('preview_proof', null)
            ->assertJsonFragment(['economy_correction_scope_required'])->assertJsonMissingPath('draft_line_ids');
        $this->callTool('reverse_quick_charge', $otherInput + ['expected_revision' => $oldProof['revision'], 'preview_proof' => $oldProof['preview_proof'],
            'idempotency_key' => (string) Str::uuid()])->assertForbidden();
        $this->assertSame('active', $line->fresh()->status);
        $this->assertDatabaseCount('commercial_timebank_corrections', 1);
        Http::assertNothingSent();
    }

    public function test_ticket_billing_reversal_rechecks_task_visibility_and_keeps_original_work(): void
    {
        $context = app(ResolveWorkContext::class)->fromClientId($this->client->id);
        $ticket = Ticket::factory()->create(['client_id' => $this->client->id, 'work_context_id' => $context->id]);
        $other = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $task = app(StoreTask::class)->handle(['title' => 'Synthetic Task work', 'assigned_to' => $this->actor->id], $other, $ticket);
        $actual = TaskTimeEntry::create(['task_id' => $task->id, 'user_id' => $this->actor->id, 'source_type' => 'manual',
            'work_date' => '2026-11-01', 'minutes' => 5, 'billable' => true, 'note' => 'Private employee work']);
        $billing = TicketTimeEntry::create(['ticket_id' => $ticket->id, 'task_id' => $task->id, 'user_id' => $this->actor->id, 'type' => 'task_billing',
            'work_date' => '2026-11-01', 'minutes' => 30, 'billable' => true, 'billing_status' => 'pending', 'timebank_status' => 'pending',
            'contract_id' => $this->item->contract_id, 'contract_item_id' => $this->item->id, 'invoice_text' => 'Private invoice basis']);
        $workBefore = $actual->fresh()->getRawOriginal();
        $sourceBefore = $billing->fresh()->getRawOriginal();
        foreach (['preview_ticket_reversal', 'reverse_ticket_charge', 'reverse_ticket_charge_receipt'] as $tool) {
            $this->grant($tool, $billing->id);
        }
        $reference = ['time_entry_id' => $billing->id];
        $input = $reference + ['reason' => 'Wrong minimum charge'];
        $this->callTool('preview_ticket_reversal', $input)->assertOk()->assertJsonPath('allowed', true);
        $task->forceFill(['visibility' => Task::VISIBILITY_PRIVATE, 'assigned_to' => $other->id])->save();
        $this->callTool('preview_ticket_reversal', $input)->assertNotFound();
        $task->forceFill(['assigned_to' => $this->actor->id])->save();
        $this->actor->revokePermissionTo('task.view');
        $this->callTool('preview_ticket_reversal', $input)->assertForbidden();
        $this->actor->givePermissionTo('task.view');
        $preview = $this->callTool('preview_ticket_reversal', $input)->assertOk()->assertJsonPath('allowed', true)
            ->assertJsonPath('reversed_billable_minutes', 30)->assertDontSee('Private invoice basis')->json();
        $key = (string) Str::uuid();
        $this->callTool('reverse_ticket_charge', $input + ['expected_revision' => $preview['revision'], 'preview_proof' => $preview['preview_proof'],
            'idempotency_key' => $key])->assertOk()->assertJsonPath('correction.source_type', 'ticket')->assertJsonPath('correction.source_id', $billing->id);
        $this->callTool('reverse_ticket_charge_receipt', $reference + ['idempotency_key' => $key])->assertOk()->assertJsonPath('operation_status', 'committed');
        $task->forceFill(['assigned_to' => $other->id])->save();
        $this->callTool('reverse_ticket_charge_receipt', $reference + ['idempotency_key' => $key])->assertNotFound();
        $this->assertSame($workBefore, $actual->fresh()->getRawOriginal());
        $this->assertSame($sourceBefore, $billing->fresh()->getRawOriginal());
        $this->assertDatabaseCount('commercial_timebank_corrections', 1);
        Http::assertNothingSent();
    }

    public function test_reversal_grants_bind_each_tool_to_a_real_source_of_the_granted_customer(): void
    {
        $this->actor->givePermissionTo(Permission::findOrCreate('integration.mcp.request', 'web'));
        $approver = $this->managementBinding('approver', 'approve');
        $provisioner = $this->managementBinding('provisioner', 'provision');
        $manage = function (string $tool, array $args, array $headers): TestResponse {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/nexum.access.'.$tool, ['arguments' => $args], $headers);
        };
        $charges = [];
        foreach ([$this->client, Client::factory()->create()] as $owner) {
            $context = app(ResolveWorkContext::class)->fromClientId($owner->id);
            $ticket = Ticket::factory()->create(['client_id' => $owner->id, 'work_context_id' => $context->id]);
            $charges[] = TicketTimeEntry::create(['ticket_id' => $ticket->id, 'user_id' => $this->actor->id,
                'type' => 'manual', 'work_date' => '2026-11-01', 'minutes' => 15, 'billable' => true, 'billing_status' => 'pending']);
        }
        $request = ['target_id' => $this->principal, 'client_id' => $this->client->id, 'package' => 'timebank_reversals', 'operation' => 'grant',
            'tool_name' => 'nexum.timebank.reverse_ticket_charge'];
        $manage('request', $request + ['request_id' => (string) Str::uuid()], $this->headers)->assertUnprocessable();
        foreach ($charges as $index => $charge) {
            $id = (string) Str::uuid();
            $manage('request', $request + ['request_id' => $id, 'object_id' => $charge->id], $this->headers)->assertOk();
            $manage('approve', ['request_id' => $id], $approver)->assertOk();
            $manage('apply', ['request_id' => $id], $provisioner)->assertStatus($index === 0 ? 200 : 404);
        }
        $this->assertDatabaseCount('mcp_tool_grants', 2);
        foreach (['nexum.timebank.reverse_ticket_charge', 'nexum.timebank.reverse_ticket_charge_receipt'] as $tool) {
            $this->assertDatabaseHas('mcp_tool_grants', ['principal_id' => $this->principal, 'client_id' => $this->client->id,
                'object_id' => $charges[0]->id, 'tool' => $tool]);
        }
    }

    private function managementBinding(string $kind, string $ability): array
    {
        $id = (string) Str::uuid();
        $machine = $kind === 'provisioner';
        $actor = User::factory()->create(['is_system_actor' => $machine, 'system_actor_key' => $machine ? 'agentkontoret:'.$id : null,
            'status' => $machine ? User::STATUS_DISABLED : User::STATUS_ACTIVE]);
        $actor->givePermissionTo(Permission::findOrCreate('integration.mcp.'.$ability, 'web'));
        $token = $actor->createToken('fixture reversal '.$kind, ['nexum.mcp.'.$ability], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id, 'X-Nexum-Expected-Kind' => $kind,
            'X-Nexum-Expected-User' => (string) $actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
    }

    private function quick(int $minutes): ClientContractTimeConsumption
    {
        return ClientContractTimeConsumption::create(['client_id' => $this->client->id, 'contract_id' => $this->item->contract_id,
            'contract_item_id' => $this->item->id, 'user_id' => $this->actor->id, 'work_date' => '2026-11-01', 'minutes' => $minutes,
            'source' => 'quick_client', 'note' => 'Private timesheet note', 'period_start' => '2026-01-01', 'period_end' => '2026-12-31',
            'included_minutes_snapshot' => 600, 'used_before_minutes_snapshot' => 0, 'overused_minutes' => 0]);
    }

    private function grant(string $tool, int $object): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $this->principal, 'client_id' => $this->client->id,
            'object_id' => $object, 'tool' => 'nexum.timebank.'.$tool]);
    }

    private function callTool(string $tool, array $args): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/nexum.timebank.'.$tool,
            ['arguments' => $args + ['client_id' => $this->client->id]], $this->headers);
    }
}
