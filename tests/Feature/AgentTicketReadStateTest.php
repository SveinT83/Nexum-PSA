<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Clients\ClientUser;
use App\Models\Core\User;
use App\Modules\Email\Actions\EnsureDefaultEmailTemplates;
use App\Modules\Integration\Support\AgentTicketReadState as ReadState;
use App\Modules\Ticket\Actions\EnsureTicketDefaults;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Jobs\SendTicketWorkflowCustomerUpdate;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketMessage;
use App\Modules\Ticket\Models\TicketStatus;
use App\Modules\Ticket\Models\TicketWorkflow;
use App\Modules\Ticket\Services\TicketWorkflowDefinitionService;
use App\Modules\Ticket\Support\TicketAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTicketReadStateTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $this->employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $this->employee->givePermissionTo(Permission::findOrCreate('ticket.view', 'web'));
    }

    public function test_exact_message_and_ticket_marks_return_native_state_and_a_stable_receipt(): void
    {
        $ticket = $this->ticket();
        $first = $this->reply($ticket);
        $second = $this->reply($ticket);
        $headers = $this->binding($this->employee);
        $this->grant($headers, ReadState::MESSAGE, $ticket);
        $messageArgs = $this->arguments($ticket) + ['message_id' => $first->id];

        $this->invoke($headers, ReadState::MARK, $this->arguments($ticket))->assertForbidden();
        $messageResult = $this->invoke($headers, ReadState::MESSAGE, $messageArgs)->assertOk()
            ->assertJsonPath('object_id', $first->id)->assertJsonPath('data.is_unread', true)->json();
        $this->assertNotNull($first->refresh()->read_at);
        $this->assertNull($second->refresh()->read_at);
        $this->invoke($headers, ReadState::MESSAGE, $messageArgs)->assertOk()->assertExactJson($messageResult);
        $this->invoke($headers, ReadState::MESSAGE.'_receipt', $this->receiptArgs($messageArgs))->assertOk()->assertExactJson($messageResult);
        $this->invoke($headers, ReadState::MESSAGE, array_replace($messageArgs, ['message_id' => $second->id]))->assertConflict();
        $this->assertDatabaseHas('ticket_events', ['ticket_id' => $ticket->id, 'type' => 'message_marked_read', 'actor_id' => $this->employee->id]);
        $this->assertSame(1, $ticket->events()->where('type', 'message_marked_read')->count());

        $this->grant($headers, ReadState::MARK, $ticket);
        $ticketArgs = $this->arguments($ticket);
        $ticketResult = $this->invoke($headers, ReadState::MARK, $ticketArgs)->assertOk()->assertJsonPath('data.is_unread', false)->json();
        $this->assertNotNull($second->refresh()->read_at);
        $this->invoke($headers, ReadState::MARK.'_receipt', $this->receiptArgs($ticketArgs))->assertOk()->assertExactJson($ticketResult);

        $third = $this->reply($ticket);
        $this->invoke($headers, ReadState::MARK, $ticketArgs)->assertOk()->assertExactJson($ticketResult);
        $this->assertNull($third->refresh()->read_at);
        $this->assertTrue($ticket->refresh()->is_unread);
        $this->assertSame(1, $ticket->events()->where('type', 'marked_read')->count());
    }

    public function test_current_employee_scope_and_exact_ticket_grants_apply_on_write_retry_and_receipt(): void
    {
        $ticket = $this->ticket();
        $sibling = $this->ticket($ticket->client);
        $first = $this->reply($ticket);
        $wrong = $this->reply($sibling);
        $headers = $this->binding($this->employee);
        $args = $this->arguments($ticket) + ['message_id' => $first->id];
        $this->grant($headers, ReadState::MESSAGE, $ticket, 0);
        $this->grant($headers, ReadState::MESSAGE, $sibling);
        $this->invoke($headers, ReadState::MESSAGE, $args)->assertForbidden();
        $this->grant($headers, ReadState::MESSAGE, $ticket);
        $this->invoke($headers, ReadState::MESSAGE, array_replace($args, ['message_id' => $wrong->id]))->assertNotFound();
        $this->invoke($headers, ReadState::MESSAGE, $args + ['user_id' => $sibling->id])->assertUnprocessable();

        $other = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $other->givePermissionTo('ticket.view');
        $otherHeaders = $this->binding($other);
        $this->grant($otherHeaders, ReadState::MESSAGE, $ticket);
        $forged = array_replace($headers, ['X-Nexum-Native-Bearer' => $otherHeaders['X-Nexum-Native-Bearer']]);
        $unscoped = $this->nativeHeaders($this->employee, ['tickets.read']);
        $this->invoke($forged, ReadState::MESSAGE, $args)->assertForbidden();
        $this->invoke(array_replace($headers, $unscoped), ReadState::MESSAGE, $args)->assertForbidden();
        $this->invoke(array_diff_key($headers, $unscoped), ReadState::MESSAGE, $args)->assertForbidden();
        $this->assertNotContains(ReadState::MESSAGE, $this->catalogue(array_diff_key($headers, $unscoped))->pluck('name'));
        $this->assertTrue($this->catalogue($headers)->firstWhere('name', ReadState::MESSAGE)['nativeAuthorization']);

        $binding = (string) Str::uuid();
        $machine = User::factory()->create(['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$binding]);
        $machine->givePermissionTo('ticket.view');
        $machineHeaders = $this->binding($machine, $binding);
        $this->grant($machineHeaders, ReadState::MESSAGE, $ticket);
        $this->invoke($machineHeaders, ReadState::MESSAGE, $args)->assertForbidden();
        $this->assertNull($first->refresh()->read_at);

        $this->invoke($headers, ReadState::MESSAGE, $args)->assertOk();
        $receiptArgs = $this->receiptArgs($args);
        $receipt = ReadState::MESSAGE.'_receipt';
        $this->invoke($otherHeaders, $receipt, $receiptArgs)->assertOk()->assertJsonPath('status', 'not_found');
        $this->invoke(array_replace($headers, $unscoped), ReadState::MESSAGE, $args)->assertForbidden();
        $this->invoke($forged, $receipt, $receiptArgs)->assertForbidden();
        $this->employee->revokePermissionTo('ticket.view');
        $this->invoke($headers, $receipt, $receiptArgs)->assertForbidden();
        $this->employee->givePermissionTo('ticket.view');

        $first->forceFill(['type' => 'status_update'])->save();
        $this->invoke($headers, ReadState::MESSAGE, $args)->assertNotFound();
        $this->invoke($headers, $receipt, $receiptArgs)->assertNotFound();
        $first->forceFill(['type' => 'customer_reply'])->save();
        $ticket->forceFill(['metadata' => ['transfer_message_cutoff' => $first->id]])->save();
        $this->invoke($headers, ReadState::MESSAGE, $args)->assertForbidden();
        $this->invoke($headers, $receipt, $receiptArgs)->assertForbidden();
        $ticket->forceFill(['metadata' => []])->save();
        DB::table('mcp_tool_grants')->where('principal_id', $headers['X-Nexum-Principal'])->where('tool', ReadState::MESSAGE)
            ->where('object_id', $ticket->id)->delete();
        $this->invoke($headers, ReadState::MESSAGE, $args)->assertForbidden();
        $this->invoke($headers, $receipt, $receiptArgs)->assertForbidden();
        $this->assertNull($wrong->refresh()->read_at);
    }

    public function test_access_request_selects_one_exact_ticket_tool_and_its_receipt(): void
    {
        $ticket = $this->ticket();
        $headers = $this->binding($this->employee);
        $this->employee->givePermissionTo(Permission::findOrCreate('integration.mcp.request', 'web'));
        $request = ['target_id' => $headers['X-Nexum-Principal'], 'request_id' => (string) Str::uuid(), 'package' => ReadState::PACKAGE,
            'operation' => 'grant', 'client_id' => $ticket->client_id, 'tool_name' => ReadState::MARK];

        $this->invoke($headers, 'nexum.access.request', $request)->assertUnprocessable();
        $this->invoke($headers, 'nexum.access.request', $request + ['object_id' => $ticket->id])->assertOk()
            ->assertJsonPath('object_id', $ticket->id)->assertJsonPath('tools', [ReadState::MARK, ReadState::MARK.'_receipt']);
    }

    public function test_configured_read_trigger_keeps_native_notification_workflow_without_duplicate_queueing(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        app(EnsureDefaultEmailTemplates::class)->handle();
        $workflow = TicketWorkflow::create(['name' => 'Synthetic read flow', 'slug' => 'synthetic-read-flow', 'is_active' => true]);
        $client = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id, 'active' => true, 'email' => 'synthetic-read@example.test']);
        $state = fn (string $key, string $status, bool $initial): array => [
            'state_key' => $key, 'ticket_status_id' => TicketStatus::query()->where('slug', $status)->firstOrFail()->id,
            'name' => ucfirst($key), 'is_initial' => $initial, 'is_terminal' => false, 'sort_order' => $initial ? 10 : 20,
        ];
        $definitions = app(TicketWorkflowDefinitionService::class);
        $definitions->saveDraft($workflow, ['states' => [$state('intake', 'new', true), $state('work', 'in-progress', false)], 'transitions' => [[
            'transition_key' => 'acknowledged', 'from_state_key' => 'intake', 'to_state_key' => 'work', 'label' => 'Start work',
            'manual_enabled' => false, 'trigger_actions' => [TicketAction::MARK_READ],
            'customer_notification' => ['enabled' => true, 'channels' => ['email'], 'email_template_key' => 'ticket_status_update', 'message' => 'Synthetic work started.'],
            'sort_order' => 10,
        ]]]);
        $definitions->publish($workflow, $this->employee);
        $ticket = $this->ticket($client, ['site_id' => $site->id, 'contact_id' => $contact->id, 'workflow_id' => $workflow->id]);
        $ticket->forceFill(['portal_visible_at' => now(), 'portal_visible_by' => $this->employee->id])->save();
        $this->reply($ticket);
        $headers = $this->binding($this->employee);
        $this->grant($headers, ReadState::MARK, $ticket);
        $args = $this->arguments($ticket);

        $contract = $this->catalogue($headers)->firstWhere('name', ReadState::MARK);
        $this->assertTrue($contract['annotations']['openWorldHint']);
        $this->assertTrue($contract['annotations']['destructiveHint']);
        $result = $this->invoke($headers, ReadState::MARK, $args)->assertOk()->json();
        $this->assertSame('work', $ticket->refresh()->workflow_state_key);
        $message = $ticket->messages()->where('type', 'status_update')->sole();
        $this->invoke($headers, ReadState::MARK, $args)->assertOk()->assertExactJson($result);
        $this->invoke($headers, ReadState::MARK.'_receipt', $this->receiptArgs($args))->assertOk()->assertExactJson($result);
        Queue::assertPushed(SendTicketWorkflowCustomerUpdate::class, fn ($job) => $job->ticketMessageId === $message->id);
        Queue::assertPushed(SendTicketWorkflowCustomerUpdate::class, 1);
    }

    private function ticket(?Client $client = null, array $overrides = []): Ticket
    {
        $client ??= Client::factory()->create();

        return app(StoreTicket::class)->handle($overrides + [
            'client_id' => $client->id, 'subject' => 'Synthetic ticket read state', 'owner_id' => $this->employee->id,
        ], $this->employee);
    }

    private function reply(Ticket $ticket): TicketMessage
    {
        $ticket->refresh()->forceFill(['is_unread' => true])->save();

        return $ticket->messages()->create(['author_type' => 'contact', 'type' => 'customer_reply', 'visibility' => 'public', 'body' => 'Synthetic unread reply']);
    }

    private function arguments(Ticket $ticket): array
    {
        return ['client_id' => $ticket->client_id, 'ticket_id' => $ticket->id, 'idempotency_key' => (string) Str::uuid()];
    }

    private function receiptArgs(array $arguments): array
    {
        return ['client_id' => $arguments['client_id'], 'scope_id' => $arguments['ticket_id'], 'idempotency_key' => $arguments['idempotency_key']];
    }

    private function binding(User $user, ?string $machine = null): array
    {
        $kind = $machine === null ? 'employee' : 'agent';
        $principal = $machine ?? (string) Str::uuid();
        $token = $user->createToken('Synthetic MCP binding', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $user->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $user->id] + $this->nativeHeaders($user, ['tickets.read-state.write']);
    }

    private function nativeHeaders(User $user, array $abilities): array
    {
        return ['X-Nexum-Native-Bearer' => 'Bearer '.$user->createToken('Synthetic native ticket token', $abilities, now()->addHour())->plainTextToken];
    }

    private function grant(array $headers, string $tool, Ticket $ticket, ?int $scope = null): void
    {
        foreach ([$tool, $tool.'_receipt'] as $name) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $headers['X-Nexum-Principal'],
                'tool' => $name, 'client_id' => $ticket->client_id, 'object_id' => $scope ?? $ticket->id]);
        }
    }

    private function catalogue(array $headers): \Illuminate\Support\Collection
    {
        Auth::forgetGuards();

        return collect($this->getJson(route('api.v1.agent-access.catalogue'), $headers)->assertOk()->json('tools'));
    }

    private function invoke(array $headers, string $tool, array $arguments): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $arguments],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
