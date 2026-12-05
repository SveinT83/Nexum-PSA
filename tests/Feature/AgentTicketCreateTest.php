<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Ticket\Actions\EnsureTicketDefaults;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketPriority;
use App\Modules\Ticket\Models\TicketStatus;
use App\Modules\Ticket\Models\TicketType;
use App\Modules\Ticket\Models\TicketWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTicketCreateTest extends TestCase
{
    use RefreshDatabase;

    public function test_granted_machine_creates_a_ticket_with_native_defaults_and_own_identity(): void
    {
        $client = Client::factory()->create();
        [$actor, $headers] = $this->machine($client);
        $defaults = app(EnsureTicketDefaults::class)->handle();
        $tools = $this->getJson('/api/v1/agent-access/catalogue', $headers)->assertOk()->json('tools');
        $this->assertContains('nexum.tickets.create', array_column($tools, 'name'));

        $input = ['client_id' => $client->id, 'subject' => 'Synthetic support request', 'idempotency_key' => (string) Str::uuid()];
        $saved = $this->tool('create', $input, $headers)->assertOk()->assertJsonPath('status', 'committed')->json();
        $ticket = Ticket::findOrFail($saved['object_id']);

        $this->assertSame($actor->id, (int) $ticket->created_by);
        $this->assertSame($actor->id, (int) $ticket->events()->where('type', 'created')->sole()->actor_id);
        $this->assertSame($client->id, (int) $ticket->client_id);
        $this->assertSame($client->id, (int) $ticket->workContext->client_id);
        $this->assertSame($defaults['priority']->id, (int) $ticket->priority_id);
        $this->assertSame($defaults['type']->id, (int) $ticket->ticket_type_id);
        $this->assertFalse((bool) $ticket->status->is_closed);
        $this->assertSame('api', $ticket->channel);
        $this->tool('create', $input, $headers)->assertOk()->assertExactJson($saved);
        $this->assertDatabaseCount('tickets', 1);
    }

    public function test_creation_accepts_active_classification_and_preserves_customer_authority_and_retries(): void
    {
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        $otherSite = $other->sites()->create(['name' => 'Another customer site']);
        [$actor, $headers] = $this->machine($client);
        $defaults = app(EnsureTicketDefaults::class)->handle();
        $priority = TicketPriority::query()->where('slug', 'high')->firstOrFail();
        $deletedPriority = TicketPriority::create(['name' => 'Deleted fixture', 'slug' => 'deleted-fixture', 'level' => 5, 'is_active' => true]);
        $deletedPriority->delete();
        $type = TicketType::query()->where('slug', 'lead')->firstOrFail();
        $inactiveType = TicketType::create(['name' => 'Inactive fixture', 'slug' => 'inactive-fixture', 'is_active' => false]);
        $terminal = TicketStatus::query()->where('is_closed', true)->firstOrFail();
        $workflow = TicketWorkflow::query()->whereNotNull('published_version_id')->firstOrFail();
        $input = ['client_id' => $client->id, 'subject' => 'Synthetic classified ticket', 'description' => 'Fixture description',
            'idempotency_key' => (string) Str::uuid(), 'priority_id' => $priority->id, 'ticket_type_id' => $type->id];

        $tools = $this->getJson('/api/v1/agent-access/catalogue', $headers)->assertOk()->json('tools');
        $create = collect($tools)->firstWhere('name', 'nexum.tickets.create');
        $this->assertSame('integer', $create['inputSchema']['properties']['priority_id']['type']);
        $this->assertSame('integer', $create['inputSchema']['properties']['ticket_type_id']['type']);
        $this->assertNotContains('priority_id', $create['inputSchema']['required']);
        $this->assertNotContains('ticket_type_id', $create['inputSchema']['required']);

        $this->tool('create', array_replace($input, ['client_id' => $other->id]), $headers)->assertForbidden();
        foreach (['site_id' => $otherSite->id, 'workflow_id' => $workflow->id, 'status_id' => $terminal->id] as $field => $id) {
            $this->tool('create', $input + [$field => $id], $headers)->assertUnprocessable()->assertJsonValidationErrors('arguments');
        }
        $this->tool('create', array_replace($input, ['priority_id' => $deletedPriority->id]), $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('priority_id');
        $this->tool('create', array_replace($input, ['ticket_type_id' => $inactiveType->id]), $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('ticket_type_id');
        $this->tool('create', array_diff_key($input, ['subject' => true]), $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('subject');
        $this->assertDatabaseCount('tickets', 0);

        $saved = $this->tool('create', $input, $headers)->assertOk()->assertJsonPath('status', 'committed')->json();
        $ticket = Ticket::findOrFail($saved['object_id']);
        $this->assertSame($client->id, (int) $ticket->client_id);
        $this->assertSame($client->id, (int) $ticket->workContext->client_id);
        $this->assertSame($actor->id, (int) $ticket->created_by);
        $this->assertSame($priority->id, (int) $ticket->priority_id);
        $this->assertSame($type->id, (int) $ticket->ticket_type_id);
        $this->assertSame($defaults['status']->id, (int) $ticket->status_id);
        $this->assertSame('Fixture description', $ticket->description);

        $read = ['client_id' => $client->id, 'ticket_id' => $ticket->id];
        $actor->givePermissionTo(Permission::findOrCreate('ticket.view', 'web'));
        $this->tool('get', $read, $headers)->assertForbidden();
        DB::table('mcp_tool_grants')->insert(['principal_id' => $headers['X-Nexum-Principal'], 'client_id' => $client->id,
            'tool' => 'nexum.tickets.get', 'object_id' => $ticket->id]);
        $this->tool('get', $read, $headers)->assertOk()->assertJsonPath('priority_id', $priority->id)
            ->assertJsonPath('ticket_type_id', $type->id);
        $this->tool('get', array_replace($read, ['client_id' => $other->id]), $headers)->assertForbidden();

        $this->tool('create', $input, $headers)->assertOk()->assertExactJson($saved);
        $this->tool('create', array_replace($input, ['priority_id' => $defaults['priority']->id]), $headers)->assertConflict();
        $lookup = ['client_id' => $client->id, 'idempotency_key' => $input['idempotency_key']];
        $this->tool('create_receipt', $lookup, $headers)->assertOk()->assertExactJson($saved);
        $this->tool('create_receipt', array_replace($lookup, ['client_id' => $other->id]), $headers)->assertForbidden();
        $actor->revokePermissionTo('ticket.create');
        $this->tool('create', $input, $headers)->assertForbidden();
        $this->assertDatabaseCount('tickets', 1);
    }

    public function test_creation_uses_active_fallback_after_an_administrator_deletes_the_stock_default(): void
    {
        $client = Client::factory()->create();
        [, $headers] = $this->machine($client);
        $admin = $this->ticketCatalogueAdmin();
        $normal = app(EnsureTicketDefaults::class)->handle()['priority'];
        $critical = TicketPriority::query()->where('slug', 'critical')->sole();
        $this->deleteJson('/api/v1/ticket-priorities/'.$normal->id, [], $admin)->assertOk()
            ->assertJsonPath('data.id', $normal->id)->assertJsonPath('data.deleted', true);

        $saved = $this->tool('create', ['client_id' => $client->id, 'subject' => 'Synthetic fallback priority',
            'idempotency_key' => (string) Str::uuid()], $headers)->assertOk()->json();
        $this->assertSame($critical->id, (int) Ticket::findOrFail($saved['object_id'])->priority_id);
        $this->assertSoftDeleted('ticket_priorities', ['id' => $normal->id]);
        $this->assertSame(1, TicketPriority::withTrashed()->where('slug', 'normal')->count());
    }

    public function test_creation_reports_missing_active_priority_and_admin_can_restore_service(): void
    {
        $client = Client::factory()->create();
        [, $headers] = $this->machine($client);
        $admin = $this->ticketCatalogueAdmin();
        app(EnsureTicketDefaults::class)->handle();
        foreach (TicketPriority::query()->pluck('id') as $priority) {
            Auth::forgetGuards();
            $this->deleteJson('/api/v1/ticket-priorities/'.$priority, [], $admin)->assertOk()->assertJsonPath('data.deleted', true);
        }

        $input = ['client_id' => $client->id, 'subject' => 'Synthetic priority recovery', 'idempotency_key' => (string) Str::uuid()];
        $this->tool('create', $input, $headers)->assertUnprocessable()->assertJsonValidationErrors('priority_id')
            ->assertJsonPath('errors.priority_id.0', 'An administrator must configure an active ticket priority before creating a ticket.');
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('mcp_operation_receipts', 0);
        $this->assertSame(0, TicketPriority::count());

        Auth::forgetGuards();
        $priority = $this->postJson('/api/v1/ticket-priorities', ['name' => 'Restored support priority', 'level' => 2,
            'is_active' => true, 'is_default' => true], $admin)->assertCreated()->json('data.id');
        $saved = $this->tool('create', $input, $headers)->assertOk()->assertJsonPath('status', 'committed')->json();
        $this->assertSame($priority, (int) Ticket::findOrFail($saved['object_id'])->priority_id);
        $this->assertSame(1, TicketPriority::count());
        $this->assertSame(4, TicketPriority::onlyTrashed()->count());
    }

    private function ticketCatalogueAdmin(): array
    {
        $actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $actor->givePermissionTo(Permission::findOrCreate('ticket.manage_settings', 'web'));
        $token = $actor->createToken('Synthetic Ticket catalogue administrator', ['tickets.catalogs.manage'], now()->addHour());

        return ['Authorization' => 'Bearer '.$token->plainTextToken];
    }

    private function machine(Client $client): array
    {
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $principal = (string) Str::uuid();
        $actor = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $actor->givePermissionTo(Permission::findOrCreate('ticket.create', 'web'));
        $token = $actor->createToken('Synthetic Ticket creation agent', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $grant = ['principal_id' => $principal, 'client_id' => $client->id];
        DB::table('mcp_tool_grants')->insert([$grant + ['tool' => 'nexum.tickets.create'], $grant + ['tool' => 'nexum.tickets.create_receipt']]);

        return [$actor, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => 'agent', 'X-Nexum-Expected-User' => (string) $actor->id]];
    }

    private function tool(string $name, array $arguments, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/nexum.tickets.'.$name, ['arguments' => $arguments],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
