<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Integration\Support\AgentTicketCommands;
use App\Modules\Integration\Support\AgentTicketDetailUpdates as Tools;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\WorkContext\Actions\ResolveWorkContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTicketDetailUpdatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_native_put_and_patch_preserve_omitted_fields_and_accept_explicit_null(): void
    {
        $client = Client::factory()->create();
        [$employee] = $this->bind();
        $token = $employee->createToken('Synthetic ticket editor', ['tickets.update'], now()->addHour());
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken];

        foreach (['PATCH', 'PUT'] as $method) {
            $ticket = $this->ticket($client, $employee);
            $path = '/api/v1/tickets/'.$ticket->getRouteKey();
            Auth::forgetGuards();
            $this->json($method, $path, ['subject' => 'Edited native subject'], $headers)->assertOk();
            $this->assertSame('Synthetic original description', $ticket->fresh()->description);
            Auth::forgetGuards();
            $this->json($method, $path, ['description' => null], $headers)->assertOk();
            $this->assertSame('Edited native subject', $ticket->fresh()->subject);
            $this->assertNull($ticket->fresh()->description);
            Auth::forgetGuards();
            $this->json($method, $path, ['subject' => null], $headers)->assertUnprocessable()->assertJsonValidationErrors('subject');
        }
        $this->assertSame(['PATCH', 'PUT'], array_column(Tools::nativeOperations()[Tools::UPDATE], 'method'));
    }

    public function test_employee_edit_preserves_native_actor_and_committed_idempotent_receipt(): void
    {
        $client = Client::factory()->create();
        [$employee, $headers] = $this->bind();
        $ticket = $this->ticket($client, $employee);
        $token = $employee->createToken('Synthetic native update', ['tickets.update'], now()->addHour());
        $authenticated = $this->withNative($headers, $token->plainTextToken);
        $scope = ['client_id' => $client->id, 'ticket_id' => $ticket->id];
        $this->grant($headers, $client, 'nexum.tickets.get', $ticket->id);
        $this->grant($headers, $client, Tools::UPDATE, $ticket->id);
        $this->grant($headers, $client, Tools::UPDATE.'_receipt', $ticket->id);
        $revision = $this->invoke('nexum.tickets.get', $scope, $headers)->assertOk()->json('revision');
        $input = $scope + ['expected_revision' => $revision, 'idempotency_key' => (string) Str::uuid()];
        $names = $this->catalogue($authenticated);
        $this->assertContains(Tools::UPDATE, $names);
        $this->assertContains(Tools::UPDATE.'_receipt', $names);
        $this->assertNotContains(Tools::UPDATE, $this->catalogue($headers));

        $this->invoke(Tools::UPDATE, $input, $authenticated)->assertUnprocessable();
        $this->invoke(Tools::UPDATE, $input + ['subject' => null], $authenticated)->assertUnprocessable();
        $update = $input + ['subject' => 'Edited MCP subject'];
        $saved = $this->invoke(Tools::UPDATE, $update, $authenticated)->assertOk()->assertJsonPath('status', 'committed')
            ->assertJsonPath('object_id', $ticket->id)->assertJsonMissingPath('data.description')->json();
        $ticket->refresh();
        $this->assertSame('Edited MCP subject', $ticket->subject);
        $this->assertSame('Synthetic original description', $ticket->description);
        $this->assertSame($employee->id, (int) $ticket->updated_by);
        $this->assertSame($employee->id, (int) $ticket->events()->where('type', 'fields_updated')->sole()->actor_id);
        $this->assertNotNull($token->accessToken->fresh()->last_used_at);
        $this->assertSame(AgentTicketCommands::revision($ticket), $saved['data']['revision']);

        $this->invoke(Tools::UPDATE, $update, $authenticated)->assertOk()->assertExactJson($saved);
        $this->invoke(Tools::UPDATE, array_replace($update, ['subject' => 'Different update']), $authenticated)->assertConflict();
        $lookup = ['client_id' => $client->id, 'scope_id' => $ticket->id, 'idempotency_key' => $input['idempotency_key']];
        $this->invoke(Tools::UPDATE.'_receipt', $lookup, $authenticated)->assertOk()->assertExactJson($saved);
        $this->assertSame(1, $ticket->events()->where('type', 'fields_updated')->count());

        $clear = $scope + ['expected_revision' => $saved['data']['revision'], 'description' => null, 'idempotency_key' => (string) Str::uuid()];
        $this->invoke(Tools::UPDATE, array_replace($clear, ['expected_revision' => $revision]), $authenticated)->assertConflict();
        $this->invoke(Tools::UPDATE, $clear, $authenticated)->assertOk();
        $this->assertNull($ticket->fresh()->description);
        $this->assertSame('Edited MCP subject', $ticket->fresh()->subject);

        $employee->revokePermissionTo('ticket.update');
        $this->invoke(Tools::UPDATE.'_receipt', $lookup, $authenticated)->assertForbidden();
        $this->invoke(Tools::UPDATE, $update, $authenticated)->assertForbidden();
    }

    public function test_current_ticket_grant_and_original_policy_guard_edits_and_receipts(): void
    {
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        [$employee, $headers] = $this->bind();
        $ticket = $this->ticket($client, $employee);
        $sibling = $this->ticket($client, $employee);
        $token = $employee->createToken('Own native fixture', ['tickets.update'], now()->addHour());
        $auth = $this->withNative($headers, $token->plainTextToken);
        $input = ['client_id' => $client->id, 'ticket_id' => $ticket->id, 'idempotency_key' => (string) Str::uuid(),
            'expected_revision' => AgentTicketCommands::revision($ticket), 'subject' => 'New fixture subject'];

        $this->grant($headers, $client, Tools::UPDATE, 0);
        $this->invoke(Tools::UPDATE, $input, $auth)->assertForbidden();
        $this->assertNotContains(Tools::UPDATE, $this->catalogue($auth));
        $this->grant($headers, $client, Tools::UPDATE, $ticket->id);
        $this->grant($headers, $client, Tools::UPDATE.'_receipt', $ticket->id);
        $this->invoke(Tools::UPDATE, array_replace($input, ['ticket_id' => $sibling->id]), $auth)->assertForbidden();
        $this->invoke(Tools::UPDATE, array_replace($input, ['client_id' => $other->id]), $auth)->assertForbidden();
        $this->grant($headers, $other, Tools::UPDATE, $ticket->id);
        $this->invoke(Tools::UPDATE, array_replace($input, ['client_id' => $other->id]), $auth)->assertNotFound();
        $this->invoke(Tools::UPDATE, $input + ['owner_id' => $employee->id], $auth)->assertUnprocessable();
        $this->invoke(Tools::UPDATE, $input, $headers)->assertForbidden();
        $wrongScope = $employee->createToken('Wrong native ability fixture', ['tickets.read'], now()->addHour());
        $this->invoke(Tools::UPDATE, $input, $this->withNative($headers, $wrongScope->plainTextToken))->assertForbidden();
        $otherActor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $otherToken = $otherActor->createToken('Wrong native owner fixture', ['tickets.update'], now()->addHour());
        $this->invoke(Tools::UPDATE, $input, $this->withNative($headers, $otherToken->plainTextToken))->assertForbidden();
        [$agent, $machine] = $this->bind('agent');
        $agentToken = $agent->createToken('Machine native fixture', ['tickets.update'], now()->addHour());
        $this->grant($machine, $client, Tools::UPDATE, $ticket->id);
        $this->invoke(Tools::UPDATE, $input, $this->withNative($machine, $agentToken->plainTextToken))->assertForbidden();

        $workContext = $ticket->work_context_id;
        $ticket->update(['work_context_id' => app(ResolveWorkContext::class)->fromClientId($other->id)->id]);
        $this->invoke(Tools::UPDATE, $input, $auth)->assertUnprocessable()->assertJsonValidationErrors('ticket');
        $ticket->update(['work_context_id' => $workContext]);
        $ticket->update(['closed_at' => now()]);
        $closed = array_replace($input, ['expected_revision' => AgentTicketCommands::revision($ticket->fresh())]);
        $this->invoke(Tools::UPDATE, $closed, $auth)->assertUnprocessable()->assertJsonValidationErrors('ticket');
        $this->assertDatabaseCount('mcp_operation_receipts', 0);
        $ticket->update(['closed_at' => null, 'owner_id' => null]);
        $input['expected_revision'] = AgentTicketCommands::revision($ticket->fresh());
        $this->invoke(Tools::UPDATE, $input, $auth)->assertOk();
        $this->assertSame($employee->id, (int) $ticket->fresh()->owner_id);

        $ticket->update(['metadata' => ['transfer_message_cutoff' => 0]]);
        $this->invoke(Tools::UPDATE, $input, $auth)->assertForbidden();
        $this->invoke(Tools::UPDATE.'_receipt', ['client_id' => $client->id, 'scope_id' => $ticket->id,
            'idempotency_key' => $input['idempotency_key']], $auth)->assertForbidden();
        $this->assertSame('New fixture subject', $ticket->fresh()->subject);
        $this->assertDatabaseCount('mcp_operation_receipts', 1);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
    }

    private function bind(string $kind = 'employee'): array
    {
        $id = (string) Str::uuid();
        $actor = User::factory()->create($kind === 'agent'
            ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE]);
        foreach (['ticket.update', 'ticket.view'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('Synthetic MCP ticket editor', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id]];
    }

    private function grant(array $headers, Client $client, string $tool, int $ticket): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $headers['X-Nexum-Principal'], 'client_id' => $client->id,
            'tool' => $tool, 'object_id' => $ticket]);
    }

    private function ticket(Client $client, User $actor): Ticket
    {
        return app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Synthetic original subject',
            'description' => 'Synthetic original description'], $actor);
    }

    private function withNative(array $headers, string $token): array
    {
        return $headers + ['X-Nexum-Native-Bearer' => 'Bearer '.$token];
    }

    private function catalogue(array $headers): array
    {
        Auth::forgetGuards();

        return array_column($this->getJson('/api/v1/agent-access/catalogue', $headers)->assertOk()->json('tools'), 'name');
    }

    private function invoke(string $tool, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
