<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Models\TimeRate;
use App\Modules\Integration\Support\AgentTicketTimeTools;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketTimeEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class AgentTicketTimeToolsTest extends TestCase
{
    use RefreshDatabase;

    private Ticket $ticket;

    private User $employee;

    private array $headers;

    private array $scope;

    private array $input;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $this->employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $this->employee->assignRole(Role::findOrCreate('Tech', 'web'));
        foreach (['ticket.view', 'ticket.register_time', 'integration.mcp.request'] as $permission) {
            $this->employee->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $client = Client::factory()->create();
        $this->ticket = $this->newTicket($client);
        $this->headers = $this->bind($this->employee);
        $this->scope = ['client_id' => $client->id, 'ticket_id' => $this->ticket->id];
        $rate = TimeRate::create(['name' => 'Synthetic MCP rate', 'slug' => 'synthetic-mcp-rate', 'code' => 'MCP-RATE',
            'rate_type' => 'hourly', 'unit' => 'hour', 'amount_ex_vat' => 999, 'currency' => 'NOK', 'applies_without_contract' => true, 'is_active' => true]);
        $this->input = ['work_date' => '2026-11-04', 'minutes' => 30, 'rate_key' => 'global:'.$rate->id,
            'invoice_text' => 'Synthetic registered work', 'note' => 'Internal synthetic note'];
    }

    public function test_time_and_timer_require_current_ticket_grants_and_produce_one_native_event_each(): void
    {
        $register = AgentTicketTimeTools::REGISTER;
        $timer = AgentTicketTimeTools::TIMER;
        $args = $this->scope + $this->input + ['idempotency_key' => (string) Str::uuid()];
        $timerArgs = $this->scope + ['idempotency_key' => (string) Str::uuid()];
        $this->grant($register, 0);
        $this->assertNotContains($register, $this->catalogue());
        $this->invoke($register, $args)->assertForbidden();
        foreach ([$register, $register.'_receipt', $timer, $timer.'_receipt'] as $tool) {
            $this->grant($tool);
        }
        $this->assertContains($register, $this->catalogue());
        $this->invoke($register, array_replace($args, ['rate_key' => 'global:999999']))
            ->assertUnprocessable()->assertJsonValidationErrors('rate_key');
        $this->invoke($register, $args + ['user_id' => 1001])->assertUnprocessable();
        $this->invoke($register, array_replace($args, ['ticket_id' => $this->newTicket($this->ticket->client)->id]))->assertForbidden();
        $time = $this->invoke($register, $args)->assertOk()->assertJsonPath('status', 'committed')->json();
        $this->invoke($register, $args)->assertOk()->assertExactJson($time);
        $this->invoke($register, array_replace($args, ['minutes' => 45]))->assertConflict();
        $this->invoke($register.'_receipt', $this->receipt($args))->assertExactJson($time);
        $entry = $this->ticket->timeEntries()->sole();
        $this->assertSame($time['object_id'], $entry->id);
        $this->assertSame($this->employee->id, $entry->user_id);
        $this->assertSame(30, $entry->minutes);
        $this->assertSame('MCP-RATE', $entry->rate_code);
        $this->assertSame('pending', $entry->billing_status);
        $this->assertSame('pending', $entry->timebank_status);
        $this->assertSame(1, $this->ticket->events()->where('type', 'time_entry_added')->count());

        $started = $this->invoke($timer, $timerArgs)->assertOk()->assertJsonPath('object_id', $this->ticket->id)->json();
        $this->invoke($timer, $timerArgs)->assertExactJson($started);
        $this->invoke($timer.'_receipt', $this->receipt($timerArgs))->assertExactJson($started);
        $this->assertSame($this->employee->id, $this->ticket->events()->where('type', 'timer_started')->sole()->actor_id);
        $this->assertSame(1, $this->ticket->timeEntries()->count());
        $this->employee->revokePermissionTo('ticket.register_time');
        $this->invoke($timer, $timerArgs)->assertForbidden();
        $this->invoke($register.'_receipt', $this->receipt($args))->assertForbidden();
    }

    public function test_current_nested_entry_correction_preserves_worker_and_protects_retained_work(): void
    {
        foreach ([AgentTicketTimeTools::UPDATE, AgentTicketTimeTools::UPDATE.'_receipt', 'nexum.tickets.time_entry'] as $tool) {
            $this->grant($tool);
        }
        $worker = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $entry = $this->entry($this->ticket, ['user_id' => $worker->id]);
        $other = $this->entry($this->newTicket($this->ticket->client));
        $args = $this->correction($entry, $this->revision($entry));
        $this->invoke(AgentTicketTimeTools::UPDATE, array_replace($args, ['time_entry_id' => $other->id]))->assertNotFound();
        $this->invoke(AgentTicketTimeTools::UPDATE, array_replace($args, ['expected_revision' => str_repeat('0', 64)]))->assertConflict();
        $updated = $this->invoke(AgentTicketTimeTools::UPDATE, $args)->assertOk()->assertJsonPath('object_id', $entry->id)->json();
        $this->invoke(AgentTicketTimeTools::UPDATE, $args)->assertExactJson($updated);
        $this->invoke(AgentTicketTimeTools::UPDATE.'_receipt', $this->receipt($args))->assertExactJson($updated);
        $this->assertSame($worker->id, $entry->refresh()->user_id);
        $this->assertSame(30, $entry->minutes);
        $this->assertSame(15, $other->refresh()->minutes);
        $this->assertSame(1, $this->ticket->events()->where('type', 'time_entry_updated')->count());

        foreach ([['billing_status' => 'invoiced'], ['type' => 'task_billing'], [], []] as $index => $protected) {
            $row = $this->entry($this->ticket, $protected);
            if ($index === 2) {
                $row->allocation()->create(['ticket_id' => $this->ticket->id, 'client_id' => $this->ticket->client_id,
                    'period_start' => '2026-11-01', 'period_end' => '2026-11-30']);
            }
            if ($index === 3) {
                $day = DB::table('workdays')->insertGetId(['uuid' => (string) Str::uuid(), 'user_id' => $row->user_id,
                    'work_date' => '2026-11-04', 'timezone' => 'Europe/Oslo', 'version' => 2, 'expires_at' => now()->addYear(),
                    'created_at' => now(), 'updated_at' => now()]);
                DB::table('workday_revisions')->insert(['uuid' => (string) Str::uuid(), 'workday_id' => $day,
                    'version' => 1, 'state' => 'draft', 'snapshot' => json_encode(['allocations' => [['source_key' => 'ticket:'.$row->id]]]),
                    'author_id' => $row->user_id, 'origin' => 'api', 'created_at' => now()]);
            }
            $this->invoke(AgentTicketTimeTools::UPDATE, $this->correction($row, $this->revision($row)))->assertConflict();
            $this->assertSame(15, $row->refresh()->minutes);
        }

        $this->ticket->update(['metadata' => ['transfer_message_cutoff' => 0]]);
        $this->invoke(AgentTicketTimeTools::UPDATE, $args)->assertForbidden();
        $this->invoke(AgentTicketTimeTools::UPDATE.'_receipt', $this->receipt($args))->assertForbidden();
        $this->assertSame(1, $this->ticket->events()->where('type', 'time_entry_updated')->count());
    }

    public function test_employee_boundary_remains_independent_of_native_token_abilities(): void
    {
        $tool = AgentTicketTimeTools::REGISTER;
        $args = $this->scope + $this->input + ['idempotency_key' => (string) Str::uuid()];
        $this->grant($tool);
        Auth::forgetGuards();
        $this->postJson(route('api.v1.tickets.time-entries.store', $this->ticket), $this->input, $this->headers)->assertForbidden();
        Auth::forgetGuards();
        $this->postJson(route('api.v1.agent-access.requests.store'), ['request_id' => (string) Str::uuid(), 'target_id' => $this->headers['X-Nexum-Principal'],
            'package' => AgentTicketTimeTools::PACKAGE, 'client_id' => $this->ticket->client_id, 'operation' => 'grant', 'tool_name' => $tool],
            $this->headers + ['X-Correlation-ID' => (string) Str::uuid()])->assertUnprocessable();

        $principal = (string) Str::uuid();
        $machine = User::factory()->create(['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal]);
        $machine->givePermissionTo('ticket.register_time');
        $machineHeaders = $this->bind($machine, $principal);
        $this->grant($tool, headers: $machineHeaders);
        $this->invoke($tool, $args, $machineHeaders)->assertForbidden();
        $this->assertSame(0, $this->ticket->timeEntries()->count());
    }

    private function grant(string $tool, ?int $scope = null, ?array $headers = null): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => ($headers ?? $this->headers)['X-Nexum-Principal'],
            'client_id' => $this->ticket->client_id, 'tool' => $tool, 'object_id' => $scope ?? $this->ticket->id]);
    }

    private function bind(User $user, ?string $id = null): array
    {
        $kind = $id ? 'agent' : 'employee';
        $id ??= (string) Str::uuid();
        $token = $user->createToken('Synthetic ticket time MCP', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $user->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $user->id];
    }

    private function invoke(string $tool, array $args, ?array $headers = null): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args],
            ($headers ?? $this->headers) + ['X-Correlation-ID' => (string) Str::uuid()]);
    }

    private function catalogue(): array
    {
        Auth::forgetGuards();

        return array_column($this->getJson(route('api.v1.agent-access.catalogue'), $this->headers)->assertOk()->json('tools'), 'name');
    }

    private function receipt(array $args): array
    {
        return ['client_id' => $args['client_id'], 'scope_id' => $args['ticket_id'], 'idempotency_key' => $args['idempotency_key']];
    }

    private function newTicket(Client $client): Ticket
    {
        return app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Synthetic ticket time', 'owner_id' => $this->employee->id], $this->employee);
    }

    private function entry(Ticket $ticket, array $fields = []): TicketTimeEntry
    {
        return $ticket->timeEntries()->create($fields + ['user_id' => $this->employee->id, 'type' => 'manual',
            'work_date' => '2026-11-04', 'minutes' => 15, 'billing_status' => 'pending', 'timebank_status' => 'pending']);
    }

    private function revision(TicketTimeEntry $entry): string
    {
        return $this->invoke('nexum.tickets.time_entry', $this->scope + ['time_entry_id' => $entry->id])->assertOk()->json('revision');
    }

    private function correction(TicketTimeEntry $entry, string $revision): array
    {
        return $this->scope + $this->input + ['time_entry_id' => $entry->id, 'expected_revision' => $revision, 'idempotency_key' => (string) Str::uuid()];
    }
}
