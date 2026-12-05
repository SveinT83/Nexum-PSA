<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Clients\ClientUser;
use App\Models\Core\User;
use App\Modules\Integration\Models\AiAgent;
use App\Modules\Integration\Models\AiChat;
use App\Modules\Integration\Services\AiAgentResolver;
use App\Modules\Integration\Services\AiChatResponder;
use App\Modules\Integration\Support\AgentTicketTimeMaintenance as Tools;
use App\Modules\Integration\Support\AgentTicketTimeTools;
use App\Modules\Task\Models\Task;
use App\Modules\Ticket\Actions\EnsureTicketDefaults;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketEvent;
use App\Modules\Ticket\Models\TicketTimeEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class AgentTicketTimeMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        Role::findOrCreate('Tech', 'web');
        Queue::fake();
        Http::preventStrayRequests();
        app(EnsureTicketDefaults::class)->handle();
    }

    public function test_fresh_preview_deletes_only_the_reviewed_entry_and_exact_receipt_stays_bound_to_current_caller(): void
    {
        [$operator, $headers] = $this->bind(['tickets.time.delete']);
        [$worker, $colleague] = $this->bind(['tickets.time.delete']);
        $client = Client::factory()->create();
        $ticket = $this->ticket($client, $operator);
        $scope = ['client_id' => $client->id, 'ticket_id' => $ticket->id];
        $preserved = $this->entry($ticket, $worker);
        $duplicate = $this->entry($ticket, $worker);
        $selection = $scope + ['time_entry_id' => $duplicate->id];
        foreach ([Tools::PREVIEW, Tools::DELETE, Tools::RECEIPT] as $tool) {
            $this->grant($headers, $scope, $tool);
            $this->grant($colleague, $scope, $tool);
        }
        $auditCount = TicketEvent::count();
        $preview = $this->invokeTool(Tools::PREVIEW, $selection, $headers)->assertOk()->assertJsonPath('data.allowed', true)
            ->assertJsonPath('data.entry.user_id', $worker->id)->assertJsonMissingPath('data.entry.note')->json('data');
        $this->assertSame(AgentTicketTimeTools::revision($duplicate->fresh()), $preview['revision']);
        $this->assertSame($auditCount, TicketEvent::count());
        $payload = $selection + ['preview_token' => $preview['preview_token'], 'reason' => 'Reviewed duplicate time entry',
            'idempotency_key' => (string) Str::uuid()];
        $this->invokeTool(Tools::DELETE, $payload, $colleague)->assertConflict();
        $duplicate->update(['minutes' => 25]);
        $this->invokeTool(Tools::DELETE, $payload, $headers)->assertConflict();
        $this->assertModelExists($duplicate);
        $this->assertSame($auditCount, TicketEvent::count());

        $fresh = $this->invokeTool(Tools::PREVIEW, $selection, $headers)->assertOk()->assertJsonPath('data.entry.minutes', 25)->json('data');
        $this->assertNotSame($preview['revision'], $fresh['revision']);
        $payload['preview_token'] = $fresh['preview_token'];
        $requestCorrelation = (string) Str::uuid();
        $deleted = $this->invokeTool(Tools::DELETE, $payload, $headers + ['X-Correlation-ID' => $requestCorrelation])->assertOk()
            ->assertJsonPath('data.deleted', true)->assertJsonPath('data.actor_id', $operator->id)
            ->assertJsonPath('data.time_entry_id', $duplicate->id)->assertJsonMissingPath('data.before')->json();
        $receipt = $scope + ['audit_event_id' => $deleted['data']['audit_event_id']];
        $event = TicketEvent::findOrFail($receipt['audit_event_id']);
        $this->assertSame($worker->id, (int) $event->before['user_id']);
        $this->assertSame($headers['X-Nexum-Principal'], $event->metadata['mcp_principal_id']);
        $this->assertSame($requestCorrelation, $event->metadata['mcp_correlation_id']);
        $this->assertSame($auditCount + 1, TicketEvent::count());
        $this->assertModelMissing($duplicate);
        $this->assertModelExists($preserved);
        $this->invokeTool(Tools::RECEIPT, $receipt, $headers)->assertOk()->assertExactJson($deleted);
        $this->invokeTool(Tools::RECEIPT, $receipt, $colleague)->assertNotFound();
        $this->invokeTool(Tools::DELETE, array_replace($payload, ['reason' => 'Different reason']), $headers)->assertConflict();

        $mutex = (int) DB::table('economy_write_mutex')->value('revision');
        $this->travel(11)->minutes();
        $this->invokeTool(Tools::DELETE, $payload, $headers)->assertOk()->assertExactJson($deleted);
        $this->assertSame($mutex, (int) DB::table('economy_write_mutex')->value('revision'));
        $this->assertSame($auditCount + 1, TicketEvent::count());

        $operator->revokePermissionTo('ticket.update');
        $this->invokeTool(Tools::RECEIPT, $receipt, $headers)->assertForbidden();
        $this->invokeTool(Tools::DELETE, $payload, $headers)->assertForbidden();
    }

    public function test_exact_ticket_grant_native_bearer_and_retained_billing_state_are_checked(): void
    {
        [$operator, $headers] = $this->bind(['tickets.time.delete']);
        [, $otherBearer] = $this->bind(['tickets.time.delete']);
        $client = Client::factory()->create();
        $ticket = $this->ticket($client, $operator);
        $scope = ['client_id' => $client->id, 'ticket_id' => $ticket->id];
        $entry = $this->entry($ticket, $operator);
        $selection = $scope + ['time_entry_id' => $entry->id];
        $this->grant($headers, $scope, Tools::PREVIEW, object: 0);
        $this->invokeTool(Tools::PREVIEW, $selection, $headers)->assertForbidden();
        foreach ([Tools::PREVIEW, Tools::DELETE, Tools::RECEIPT] as $tool) {
            $this->grant($headers, $scope, $tool);
        }
        $this->invokeTool(Tools::PREVIEW, $selection, array_diff_key($headers, ['X-Nexum-Native-Bearer' => true]))->assertForbidden();
        $this->invokeTool(Tools::PREVIEW, $selection, array_replace($headers, ['X-Nexum-Native-Bearer' => $otherBearer['X-Nexum-Native-Bearer']]))->assertForbidden();

        $available = $this->catalogue($headers)->assertOk()->json('tools');
        $this->assertTrue(collect($available)->firstWhere('name', Tools::DELETE)['nativeAuthorization']);
        $this->assertNotContains(Tools::DELETE, array_column($this->catalogue(array_diff_key($headers, ['X-Nexum-Native-Bearer' => true]))
            ->assertOk()->json('tools'), 'name'));

        $preview = $this->invokeTool(Tools::PREVIEW, $selection, $headers)->assertOk()->assertJsonPath('data.allowed', true)->json('data.preview_token');
        $entry->update(['billing_status' => 'billed']);
        $this->invokeTool(Tools::PREVIEW, $selection, $headers)->assertOk()->assertJsonPath('data.allowed', false)
            ->assertJsonPath('data.blockers.0', 'time_already_processed')->assertJsonPath('data.preview_token', null);
        $payload = $selection + ['preview_token' => $preview, 'reason' => 'Attempted deletion after billing', 'idempotency_key' => 'fixture-billed-entry'];
        $this->invokeTool(Tools::DELETE, $payload, $headers)->assertConflict();
        $this->assertModelExists($entry);

        $linkedTask = Task::create(['title' => 'Protected task fixture', 'owner_type' => Ticket::class, 'owner_id' => $ticket->id,
            'created_by' => $operator->id]);
        $linkedEntry = $this->entry($ticket, $operator, ['task_id' => $linkedTask->id]);
        $this->invokeTool(Tools::PREVIEW, array_replace($selection, ['time_entry_id' => $linkedEntry->id]), $headers)->assertNotFound();

        $other = Client::factory()->create();
        $this->grant($headers, ['client_id' => $other->id, 'ticket_id' => $ticket->id], Tools::PREVIEW);
        $this->invokeTool(Tools::PREVIEW, array_replace($selection, ['client_id' => $other->id]), $headers)->assertNotFound();
        $ticket->forceFill(['metadata' => ['transfer_message_cutoff' => 10]])->save();
        $this->invokeTool(Tools::DELETE, $payload, $headers)->assertForbidden();
        $this->assertModelExists($entry);
        $this->assertDatabaseMissing('ticket_events', ['type' => 'time_entry_deleted']);
    }

    public function test_invoice_suggestion_uses_native_actor_and_only_the_authorized_snapshot(): void
    {
        $abilities = ['tickets.time.suggest', 'tickets.messages.read', 'tickets.read'];
        [$operator, $headers] = $this->bind($abilities);
        $client = Client::factory()->create();
        $otherClient = Client::factory()->create();
        $foreignSite = ClientSite::factory()->create(['client_id' => $otherClient->id]);
        $foreignContact = ClientUser::factory()->create(['client_site_id' => $foreignSite->id, 'name' => 'Unrelated Customer Contact Fixture']);
        $ticket = $this->ticket($client, $operator);
        $ticket->forceFill(['contact_id' => $foreignContact->id])->save();
        $scope = ['client_id' => $client->id, 'ticket_id' => $ticket->id];
        $this->grant($headers, $scope, Tools::SUGGEST);
        $this->entry($ticket, $operator, ['invoice_text' => 'Authorized direct work fixture']);
        $linkedTask = Task::create(['title' => 'Protected task fixture', 'owner_type' => Ticket::class, 'owner_id' => $ticket->id,
            'created_by' => $operator->id]);
        $this->entry($ticket, $operator, ['task_id' => $linkedTask->id, 'invoice_text' => 'Protected Task Projection Fixture']);
        $agent = AiAgent::create(['name' => 'Fixture suggestion agent', 'slug' => 'fixture-time-agent', 'instructions' => 'Fixture', 'is_active' => true]);

        $this->mock(AiAgentResolver::class)->shouldReceive('defaultAgent')->once()->withArgs(
            fn (User $actor, string $domain) => $actor->id === $operator->id && $domain === 'tickets'
                && array_diff($abilities, $actor->currentAccessToken()->abilities) === []
        )->andReturn($agent);
        $this->mock(AiChatResponder::class)->shouldReceive('respond')->once()->andReturnUsing(function (AiChat $chat, int $reply) use ($operator, $ticket): void {
            $this->assertSame($operator->id, (int) $chat->user_id);
            $this->assertSame($ticket->id, (int) $chat->metadata['ticket_id']);
            $prompt = $chat->messages()->where('role', 'user')->firstOrFail()->body;
            $this->assertStringContainsString('Authorized direct work fixture', $prompt);
            $this->assertStringContainsString('Existing draft: Driver upkeep', $prompt);
            $this->assertStringNotContainsString('Protected Task Projection Fixture', $prompt);
            $this->assertStringNotContainsString('Unrelated Customer Contact Fixture', $prompt);
            $chat->messages()->findOrFail($reply)->update(['body' => 'Vedlikehold av drivere']);
        });

        $narrow = $operator->createToken('Narrow fixture native', ['tickets.time.suggest', 'tickets.read'], now()->addHour());
        $this->invokeTool(Tools::SUGGEST, $scope, array_replace($headers, ['X-Nexum-Native-Bearer' => 'Bearer '.$narrow->plainTextToken]))->assertForbidden();
        $this->invokeTool(Tools::SUGGEST, $scope + ['existing_text' => 'Driver upkeep', 'rate_key' => null], $headers)
            ->assertOk()->assertExactJson(['data' => ['text' => 'Vedlikehold av drivere']]);
        $this->assertSame(2, TicketTimeEntry::count());
        $this->assertDatabaseCount('ai_chats', 1);
        $operator->revokePermissionTo('ticket.view');
        $this->invokeTool(Tools::SUGGEST, $scope, $headers)->assertForbidden();
    }

    private function ticket(Client $client, User $actor): Ticket
    {
        return app(StoreTicket::class)->handle(['subject' => 'Synthetic customer time fixture', 'client_id' => $client->id,
            'owner_id' => $actor->id], $actor);
    }

    private function entry(Ticket $ticket, User $worker, array $extra = []): TicketTimeEntry
    {
        return $ticket->timeEntries()->create($extra + ['user_id' => $worker->id, 'type' => 'manual',
            'work_date' => '2026-12-02', 'minutes' => 24, 'invoice_text' => 'Synthetic work', 'note' => 'Private fixture note',
            'billing_status' => 'pending', 'timebank_status' => 'pending']);
    }

    private function bind(array $abilities): array
    {
        $id = (string) Str::uuid();
        $actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $actor->assignRole('Tech');
        foreach (['ticket.view', 'ticket.update', 'ticket.register_time'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $binding = $actor->createToken('Fixture caller', ['nexum.mcp.use'], now()->addHour());
        $native = $actor->createToken('Fixture native Ticket API', $abilities, now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $binding->accessToken->id,
            'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$binding->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $actor->id,
            'X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken]];
    }

    private function grant(array $headers, array $scope, string $tool, ?int $object = null): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $headers['X-Nexum-Principal'], 'client_id' => $scope['client_id'],
            'tool' => $tool, 'object_id' => $object ?? $scope['ticket_id']]);
    }

    private function invokeTool(string $tool, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }

    private function catalogue(array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->getJson('/api/v1/agent-access/catalogue', $headers);
    }
}
