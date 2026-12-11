<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Models\TimeRate;
use App\Modules\Integration\Support\AgentBusinessCommands;
use App\Modules\Integration\Support\AgentTicketTimeTools;
use App\Modules\Task\Actions\StoreTask;
use App\Modules\Task\Models\Task;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTaskTimeRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    private Ticket $ticket;

    private Task $task;

    private array $time;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $this->employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $this->employee->givePermissionTo(Permission::findOrCreate('task.update', 'web'));
        $client = Client::factory()->create();
        $this->ticket = app(StoreTicket::class)->handle([
            'client_id' => $client->id, 'subject' => 'Synthetic task time ticket', 'owner_id' => $this->employee->id,
        ], $this->employee);
        $this->task = app(StoreTask::class)->handle(['title' => 'Synthetic ticket task'], $this->employee, $this->ticket);
        $rate = TimeRate::create(['name' => 'Synthetic task time rate', 'slug' => 'synthetic-task-time-rate', 'code' => 'TASK-RATE',
            'rate_type' => 'hourly', 'unit' => 'hour', 'amount_ex_vat' => 1000, 'currency' => 'NOK',
            'applies_without_contract' => true, 'is_active' => true]);
        $this->time = ['idempotency_key' => (string) Str::uuid(), 'task_id' => $this->task->id, 'client_id' => $client->id,
            'work_date' => now()->toDateString(), 'minutes' => 25, 'rate_key' => 'global:'.$rate->id, 'invoice_text' => 'Synthetic billable work'];
    }

    public function test_employee_needs_the_exact_parent_grant_and_ticket_time_right_to_register_and_read_back(): void
    {
        $tool = AgentBusinessCommands::REGISTER_TASK_TIME;
        $headers = $this->bind($this->employee);
        $this->grant($headers, $tool, $this->task);
        $this->grant($headers, $tool.'_receipt', $this->task);
        Auth::forgetGuards();
        $catalogue = $this->getJson(route('api.v1.agent-access.catalogue'), $headers)->assertOk()->json('tools');
        $contract = collect($catalogue)->firstWhere('name', $tool);
        $this->assertSame('string', data_get($contract, 'inputSchema.properties.rate_key.type'));
        $this->assertSame('string', data_get($contract, 'inputSchema.properties.invoice_text.type'));
        $this->assertNotContains('rate_key', $contract['inputSchema']['required']);
        $this->assertNotContains('invoice_text', $contract['inputSchema']['required']);

        $this->invoke($headers, $tool, $this->time)->assertForbidden();
        $this->employee->givePermissionTo(Permission::findOrCreate('ticket.register_time', 'web'));
        $this->invoke($headers, $tool, $this->time)->assertForbidden();
        $sibling = app(StoreTicket::class)->handle([
            'client_id' => $this->ticket->client_id, 'subject' => 'Sibling ticket', 'owner_id' => $this->employee->id,
        ], $this->employee);
        $this->grant($headers, AgentTicketTimeTools::REGISTER, $sibling);
        $this->grant($headers, AgentTicketTimeTools::REGISTER, $this->ticket, 0);
        $this->invoke($headers, $tool, $this->time)->assertForbidden();

        $this->grant($headers, AgentTicketTimeTools::REGISTER, $this->ticket);
        $this->invoke($headers, $tool, array_diff_key($this->time, ['rate_key' => true, 'invoice_text' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors(['rate_key', 'invoice_text']);
        $this->invoke($headers, $tool, array_replace($this->time, ['rate_key' => 'global:999999']))
            ->assertUnprocessable()->assertJsonValidationErrors('rate_key');
        $this->assertSame(0, $this->task->timeEntries()->count());
        $this->assertSame(0, $this->ticket->timeEntries()->count());

        $receipt = $this->invoke($headers, $tool, $this->time)->assertOk()->assertJsonPath('status', 'committed')
            ->assertJsonMissingPath('ticket_time_parent_id')->json();
        $receiptArguments = ['idempotency_key' => $this->time['idempotency_key'],
            'client_id' => $this->time['client_id'], 'scope_id' => $this->task->id];
        $this->invoke($headers, $tool, $this->time)->assertOk()->assertExactJson($receipt);
        $this->invoke($headers, $tool, array_replace($this->time, ['invoice_text' => 'Changed billing text']))->assertConflict();
        $this->invoke($headers, $tool.'_receipt', $receiptArguments)->assertOk()->assertExactJson($receipt);

        DB::table('mcp_tool_grants')->where('principal_id', $headers['X-Nexum-Principal'])
            ->where('tool', AgentTicketTimeTools::REGISTER)->where('object_id', $this->ticket->id)->delete();
        $this->invoke($headers, $tool, $this->time)->assertForbidden();
        $this->invoke($headers, $tool.'_receipt', $receiptArguments)->assertForbidden();
        $this->grant($headers, AgentTicketTimeTools::REGISTER, $this->ticket);
        $this->employee->revokePermissionTo('ticket.register_time');
        $this->invoke($headers, $tool, $this->time)->assertForbidden();
        $this->invoke($headers, $tool.'_receipt', $receiptArguments)->assertForbidden();
        $this->employee->givePermissionTo('ticket.register_time');
        DB::table('mcp_tool_grants')->where('principal_id', $headers['X-Nexum-Principal'])
            ->where('tool', $tool)->where('object_id', $this->task->id)->delete();
        $this->invoke($headers, $tool.'_receipt', $receiptArguments)->assertForbidden();

        $otherClient = Client::factory()->create();
        $otherTask = app(StoreTask::class)->handle(['title' => 'Other client task'], $this->employee, $otherClient);
        $this->grant($headers, $tool, $otherTask);
        $this->grant($headers, $tool.'_receipt', $otherTask);
        $this->invoke($headers, $tool, array_replace($this->time, ['client_id' => $otherClient->id, 'task_id' => $otherTask->id]))->assertNotFound();
        $this->invoke($headers, $tool.'_receipt', array_replace($receiptArguments, ['client_id' => $otherClient->id, 'scope_id' => $otherTask->id]))
            ->assertOk()->assertJsonPath('status', 'not_found');

        $entry = $this->task->timeEntries()->sole();
        $billing = $this->ticket->timeEntries()->sole();
        $this->assertSame($receipt['object_id'], $entry->id);
        $this->assertSame($this->employee->id, $entry->user_id);
        $this->assertSame($this->employee->id, $billing->user_id);
        $this->assertSame($this->task->id, $billing->task_id);
        $this->assertSame('task_billing', $billing->type);
        $this->assertSame('TASK-RATE', $billing->rate_code);
        $this->assertSame($this->time['invoice_text'], $billing->invoice_text);
        $this->assertSame('pending', $billing->billing_status);
        $this->assertSame(25, $billing->minutes);
    }

    public function test_managed_actor_keeps_client_task_time_and_completion_after_ticket_time_is_registered(): void
    {
        $id = (string) Str::uuid();
        $machine = User::factory()->create(['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]);
        foreach (['task.update', 'task.complete', 'ticket.register_time'] as $permission) {
            $machine->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $headers = $this->bind($machine, $id);
        $tool = AgentBusinessCommands::REGISTER_TASK_TIME;
        $this->grant($headers, $tool, $this->task);
        $this->grant($headers, 'nexum.tasks.complete', $this->task);
        $this->grant($headers, AgentTicketTimeTools::REGISTER, $this->ticket);
        $this->invoke($headers, $tool, $this->time)->assertForbidden();
        $completion = ['client_id' => $this->time['client_id'], 'task_id' => $this->task->id, 'idempotency_key' => (string) Str::uuid()];
        $this->invoke($headers, 'nexum.tasks.complete', $completion)->assertUnprocessable();
        $this->assertSame(0, $this->ticket->timeEntries()->count());

        $regular = app(StoreTask::class)->handle(['title' => 'Synthetic customer task'], $this->employee, $this->ticket->client);
        $this->grant($headers, $tool, $regular);
        $this->grant($headers, $tool.'_receipt', $regular);
        $regularTime = array_diff_key(array_replace($this->time, ['task_id' => $regular->id]), ['rate_key' => true, 'invoice_text' => true]);
        $regularReceipt = $this->invoke($headers, $tool, $regularTime)->assertOk()->assertJsonPath('status', 'committed')->json();
        $this->invoke($headers, $tool.'_receipt', [
            'idempotency_key' => $regularTime['idempotency_key'], 'client_id' => $regular->client_id, 'scope_id' => $regular->id,
        ])->assertOk()->assertExactJson($regularReceipt);
        $ordinaryEntry = $regular->timeEntries()->sole();
        $this->assertSame($machine->id, $ordinaryEntry->user_id);
        $this->assertSame('manual', $ordinaryEntry->source_type);
        $this->assertFalse($ordinaryEntry->billable);
        $this->assertSame(0, $this->ticket->timeEntries()->count());

        $this->employee->givePermissionTo('ticket.register_time');
        $employee = $this->bind($this->employee);
        $this->grant($employee, $tool, $this->task);
        $this->grant($employee, AgentTicketTimeTools::REGISTER, $this->ticket);
        $this->invoke($employee, $tool, $this->time)->assertOk();
        $this->invoke($headers, 'nexum.tasks.complete', $completion)->assertOk()->assertJsonPath('object_id', $this->task->id);
        $this->assertSame($machine->id, $this->task->refresh()->completed_by);
        $this->assertSame($this->employee->id, $this->ticket->timeEntries()->sole()->user_id);
        $this->assertSame(1, $this->task->timeEntries()->count());
    }

    private function bind(User $user, ?string $id = null): array
    {
        $kind = $id === null ? 'employee' : 'agent';
        $principal = $id ?? (string) Str::uuid();
        $token = $user->createToken('Synthetic Task time binding', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $user->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $user->id];
    }

    private function grant(array $headers, string $tool, Task|Ticket $object, ?int $scope = null): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $headers['X-Nexum-Principal'],
            'tool' => $tool, 'client_id' => $object->client_id, 'object_id' => $scope ?? $object->id]);
    }

    private function invoke(array $headers, string $tool, array $arguments): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $arguments],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
