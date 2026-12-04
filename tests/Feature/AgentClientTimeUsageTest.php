<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Models\Contracts\ClientContractTimeConsumption;
use App\Modules\Commercial\Models\Contracts\ContractItem;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Models\Economy\Units;
use App\Modules\Commercial\Models\Services\Services;
use App\Modules\Commercial\Support\ClientTimebankQuickPolicy;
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

final class AgentClientTimeUsageTest extends TestCase
{
    use RefreshDatabase;

    private string $principal;

    private User $actor;

    private Client $client;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->travelTo(now()->setDate(2026, 11, 9)->startOfDay());
        $organization = (string) Str::uuid();
        $this->principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $this->actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $this->allow('client.view', 'commercial.timebank.view', 'ticket.view');
        $token = $this->actor->createToken('synthetic time usage', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $this->principal, 'user_id' => $this->actor->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $this->headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $this->principal, 'X-Nexum-Expected-Kind' => 'employee',
            'X-Nexum-Expected-User' => (string) $this->actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $this->client = Client::factory()->create();
    }

    public function test_quick_registration_requires_its_own_role_and_granted_line_and_never_replays_a_charge_twice(): void
    {
        $item = $this->timebank();
        $rate = $item->timeRates()->create(['name' => 'Fixture rate', 'code' => 'TEST', 'unit' => 'hour', 'rate_type' => 'labor',
            'amount_ex_vat' => 100, 'currency' => 'NOK', 'is_active' => true]);
        app(ClientTimebankQuickPolicy::class)->update(['quick_timebank_max_minutes' => 45]);
        foreach (['timebank.consumption_context', 'timebank.register_consumption', 'timebank.register_consumption_receipt'] as $tool) {
            $this->grant($tool, $item->id);
        }
        $ref = ['contract_item_id' => $item->id];
        $date = ['work_date' => '2026-11-09'];
        $context = $this->callTool('timebank.consumption_context', $ref + $date)->assertOk()->assertJsonPath('remaining_minutes', 90)
            ->assertJsonPath('time_rate_options.0.value', 'contract:'.$rate->id)->assertJsonPath('policy.quick_timebank_max_minutes', 45)->json();
        $key = (string) Str::uuid();
        $input = $ref + $date + ['minutes' => 30, 'note' => 'Private fixture note', 'time_rate_source' => 'contract:'.$rate->id,
            'expected_revision' => $context['revision'], 'idempotency_key' => $key];
        $this->callTool('timebank.register_consumption', $input)->assertForbidden();
        $this->allow('commercial.timebank.quick-consume');
        Auth::forgetGuards();
        $this->postJson('/api/v1/commercial/clients/'.$this->client->id.'/timebank/consumptions', [], $this->headers)->assertForbidden();
        $this->callTool('timebank.register_consumption', array_replace($input, ['contract_item_id' => $item->id + 1]))->assertForbidden();
        $this->callTool('timebank.register_consumption', array_replace($input, ['minutes' => 46]))->assertUnprocessable();
        $this->callTool('timebank.register_consumption', array_replace($input, ['note' => null]))->assertUnprocessable();
        $this->assertDatabaseCount('client_contract_time_consumptions', 0);
        $registered = $this->callTool('timebank.register_consumption', $input)->assertOk()->assertJsonPath('data.minutes', 30)
            ->assertJsonMissingPath('data.user_id')->assertDontSee('Private fixture note')->json();
        $this->callTool('timebank.register_consumption', $input)->assertOk()->assertJsonPath('operation_id', $registered['operation_id'])->assertJsonPath('replayed', true);
        $this->callTool('timebank.register_consumption', array_replace($input, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        $this->callTool('timebank.register_consumption_receipt', $ref + ['idempotency_key' => $key])->assertOk()
            ->assertJsonPath('operation_id', $registered['operation_id'])->assertJsonPath('operation_status', 'committed');
        $this->callTool('timebank.consumption_context', $ref + $date)->assertOk()->assertJsonPath('remaining_minutes', 60);
        $this->assertDatabaseCount('client_contract_time_consumptions', 1);
        $this->assertDatabaseHas('client_contract_time_consumptions', ['id' => $registered['data']['id'], 'user_id' => $this->actor->id, 'minutes' => 30]);
        Http::assertNothingSent();
    }

    public function test_time_usage_lists_only_visible_customer_work_and_keeps_coupled_task_work_unchanged(): void
    {
        $context = app(ResolveWorkContext::class)->fromClientId($this->client->id);
        $ticket = Ticket::factory()->create(['client_id' => $this->client->id, 'work_context_id' => $context->id]);
        $owner = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $ticketTime = TicketTimeEntry::create(['ticket_id' => $ticket->id, 'user_id' => $this->actor->id, 'type' => 'manual', 'work_date' => today()->toDateString(),
            'note' => 'Fixture local ticket note', 'minutes' => 10, 'billable' => true, 'billing_status' => 'pending']);
        $task = app(StoreTask::class)->handle(['title' => 'Private fixture title', 'assigned_to' => $owner->id], $owner, $ticket);
        $task->forceFill(['visibility' => Task::VISIBILITY_PRIVATE])->save();
        $tracked = TaskTimeEntry::create(['task_id' => $task->id, 'user_id' => $this->actor->id, 'source_type' => 'manual',
            'work_date' => today()->toDateString(), 'minutes' => 13, 'note' => 'Actual work']);
        $billing = TicketTimeEntry::create(['ticket_id' => $ticket->id, 'task_id' => $task->id, 'user_id' => $this->actor->id,
            'type' => 'task_billing', 'work_date' => today()->toDateString(), 'minutes' => 30, 'billable' => true, 'billing_status' => 'pending']);
        $this->grant('clients.time_usage');
        $this->grant('clients.ticket_time_usage', $ticketTime->id);
        $this->grant('clients.update_ticket_time_usage', $ticketTime->id);
        $this->grant('clients.ticket_time_usage', $billing->id);
        $this->grant('clients.update_ticket_time_usage', $billing->id);
        $this->grant('clients.task_time_usage', $tracked->id);
        $this->grant('clients.update_task_time_usage', $tracked->id);
        $this->callTool('clients.time_usage')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $ticketTime->id)->assertDontSee('Private fixture title');
        $this->callTool('clients.time_usage', ['client_id' => Client::factory()->create()->id])->assertForbidden();
        $this->callTool('clients.ticket_time_usage', ['time_entry_id' => $billing->id])->assertForbidden();
        $this->allow('task.view');
        $this->callTool('clients.ticket_time_usage', ['time_entry_id' => $billing->id])->assertNotFound();
        $task->forceFill(['assigned_to' => $this->actor->id])->save();

        $args = ['work_date' => today()->toDateString(), 'minutes' => 18, 'note' => null, 'idempotency_key' => (string) Str::uuid()];
        $beforeActual = $tracked->fresh()->getRawOriginal();
        $beforeBilling = $billing->fresh()->getRawOriginal();
        $actual = $this->callTool('clients.task_time_usage', ['task_time_entry_id' => $tracked->id])->assertOk()->json('data');
        $this->callTool('clients.update_task_time_usage', $args + ['task_time_entry_id' => $tracked->id, 'expected_revision' => $actual['revision']])->assertUnprocessable();
        $projection = $this->callTool('clients.ticket_time_usage', ['time_entry_id' => $billing->id])->assertOk()->json('data');
        $this->callTool('clients.update_ticket_time_usage', $args + ['time_entry_id' => $billing->id, 'expected_revision' => $projection['revision']])->assertUnprocessable();

        $entry = $this->callTool('clients.ticket_time_usage', ['time_entry_id' => $ticketTime->id])->assertOk()->assertJsonPath('data.note', 'Fixture local ticket note')->json('data');
        $valid = $args + ['time_entry_id' => $ticketTime->id, 'expected_revision' => $entry['revision']];
        $result = $this->callTool('clients.update_ticket_time_usage', $valid)->assertOk()->assertJsonPath('data.minutes', 18)->json();
        $this->callTool('clients.update_ticket_time_usage', $valid)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('operation_id', $result['operation_id']);
        $this->assertSame($beforeActual, $tracked->fresh()->getRawOriginal());
        $this->assertSame($beforeBilling, $billing->fresh()->getRawOriginal());
        $this->assertDatabaseCount('client_api_commands', 1);

        $standalone = app(StoreTask::class)->handle(['title' => 'Fixture independent Task'], $this->actor, $this->client);
        $independent = $standalone->timeEntries()->create(['user_id' => $this->actor->id, 'source_type' => 'manual',
            'work_date' => today()->toDateString(), 'minutes' => 16, 'note' => 'Unlinked work']);
        $this->grant('clients.task_time_usage', $independent->id);
        $this->grant('clients.update_task_time_usage', $independent->id);
        $detail = $this->callTool('clients.task_time_usage', ['task_time_entry_id' => $independent->id])->assertOk()->json('data');
        $update = ['task_time_entry_id' => $independent->id, 'expected_revision' => $detail['revision'], 'work_date' => today()->toDateString(),
            'note' => $detail['note'], 'minutes' => 19, 'idempotency_key' => (string) Str::uuid()];
        $this->callTool('clients.update_task_time_usage', $update + ['invoice_text' => 'Wrong source'])->assertUnprocessable();
        $this->callTool('clients.update_task_time_usage', $update)->assertOk()->assertJsonPath('data.minutes', 19)->assertJsonPath('data.note', 'Unlinked work');
        $this->assertSame(19, $independent->fresh()->minutes);
    }

    public function test_quick_edit_keeps_the_existing_record_and_rolls_back_unauthorized_new_overuse(): void
    {
        $item = $this->timebank();
        $row = ClientContractTimeConsumption::create(['client_id' => $this->client->id, 'contract_id' => $item->contract_id,
            'contract_item_id' => $item->id, 'user_id' => $this->actor->id, 'work_date' => '2026-11-09', 'minutes' => 30, 'note' => 'Original local note',
            'source' => 'quick_client', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'included_minutes_snapshot' => 90,
            'used_before_minutes_snapshot' => 0, 'overused_minutes' => 0]);
        $this->grant('clients.quick_time_usage', $row->id);
        $this->grant('clients.update_quick_time_usage', $row->id);
        $ref = ['consumption_id' => $row->id];
        $read = $this->callTool('clients.quick_time_usage', $ref)->assertOk()->assertJsonPath('data.minutes', 30)->json('data');
        $args = $ref + ['minutes' => 100, 'work_date' => '2026-11-09', 'note' => $read['note'],
            'expected_revision' => $read['revision'], 'idempotency_key' => (string) Str::uuid()];
        $this->callTool('clients.update_quick_time_usage', $args)->assertForbidden();
        $this->assertSame(30, $row->fresh()->minutes);
        $this->assertDatabaseCount('client_api_commands', 0);
        $valid = array_replace($args, ['minutes' => 40]);
        $changed = $this->callTool('clients.update_quick_time_usage', $valid)->assertOk()->assertJsonPath('data.minutes', 40)
            ->assertJsonPath('data.id', $row->id)->assertJsonPath('data.note', 'Original local note')->json();
        $this->callTool('clients.update_quick_time_usage', $valid)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('operation_id', $changed['operation_id']);
        $this->assertDatabaseCount('client_contract_time_consumptions', 1);
        $this->assertDatabaseCount('client_api_commands', 1);
    }

    private function timebank(): ContractItem
    {
        $unit = Units::create(['name' => 'Hourly timebank', 'short' => 'fh']);
        $service = Services::create(['sku' => 'MCP-TIME-USAGE', 'name' => 'Fixtures', 'unitId' => $unit->id, 'status' => 'Active',
            'billing_cycle' => 'monthly', 'price_ex_vat' => 100, 'price_currency' => 'NOK', 'timebank_enabled' => true, 'timebank_minutes' => 90,
            'timebank_interval' => 'monthly', 'created_by_user_id' => $this->actor->id, 'updated_by_user_id' => $this->actor->id]);
        $contract = Contracts::create(['client_id' => $this->client->id, 'description' => 'Fixture bank', 'start_date' => '2026-01-01',
            'end_date' => '2026-12-31', 'approval_status' => 'won', 'created_by' => $this->actor->id]);

        return $contract->items()->create(['service_id' => $service->id, 'name' => 'Fixture line', 'quantity' => 1, 'unit_price' => 100,
            'price_currency' => 'NOK', 'billing_interval' => 'monthly', 'unit' => 'hour']);
    }

    private function allow(string ...$permissions): void
    {
        $this->actor->givePermissionTo(array_map(fn ($permission) => Permission::findOrCreate($permission, 'web'), $permissions));
    }

    private function grant(string $tool, int $object = 0): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $this->principal, 'client_id' => $this->client->id,
            'object_id' => $object, 'tool' => 'nexum.'.$tool]);
    }

    private function callTool(string $tool, array $args = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/nexum.'.$tool,
            ['arguments' => $args + ['client_id' => $this->client->id]], $this->headers);
    }
}
