<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Models\Knowledge\DocumentationRequest;
use App\Modules\Integration\Support\AgentTicketDocumentation as Tools;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Models\TicketWorkflow;
use App\Modules\Ticket\Support\TicketAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTicketDocumentationTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_request_commits_once_and_list_and_detail_follow_current_ticket_provenance(): void
    {
        [$ticket, $other, $writer] = $this->fixture();
        $scope = ['client_id' => $ticket->client_id, 'ticket_id' => $ticket->id];
        $args = $scope + ['idempotency_key' => (string) Str::uuid(), 'reason' => 'Fixture requested background documentation'];
        $receiptArgs = ['client_id' => $scope['client_id'], 'scope_id' => $scope['ticket_id'], 'idempotency_key' => $args['idempotency_key']];
        $this->invokeTool(Tools::REQUEST, array_replace($args, ['ticket_id' => $other->id]), $writer)->assertForbidden();
        $this->invokeTool(Tools::REQUEST, array_replace($args, ['client_id' => $scope['client_id'] + 1]), $writer)->assertForbidden();
        $this->invokeTool(Tools::REQUEST, array_replace($args, ['reason' => str_repeat('a', 1001)]), $writer)->assertUnprocessable();
        $this->invokeTool(Tools::REQUEST.'_receipt', $receiptArgs, $writer)->assertExactJson(['status' => 'not_found']);

        $result = $this->invokeTool(Tools::REQUEST, $args, $writer)->assertOk()->assertJsonPath('status', 'committed')->json();
        $this->invokeTool(Tools::REQUEST, $args, $writer)->assertExactJson($result);
        $this->invokeTool(Tools::REQUEST.'_receipt', $receiptArgs, $writer)->assertExactJson($result);
        $this->invokeTool(Tools::REQUEST, array_replace($args, ['reason' => 'Changed']), $writer)->assertConflict();
        $this->assertDatabaseCount('knowledge_documentation_requests', 1);
        $request = DocumentationRequest::findOrFail($result['object_id']);
        $this->assertSame((int) $writer['X-Nexum-Expected-User'], (int) $request->requested_by);
        $this->assertSame('agent_access', $request->requestEvent->metadata['source']);
        $this->assertSame($ticket->client_id, $request->requestEvent->metadata['client_id']);

        $detail = $scope + ['documentation_request_id' => $request->id];
        $this->invokeTool(Tools::DETAIL, $detail, $writer)->assertOk()->assertJsonPath('status', 'open')
            ->assertJsonMissingPath('reason')->assertJsonMissingPath('article_id')->assertJsonMissingPath('revision_id');
        $foreignEvent = $other->events()->create(['type' => 'documentation_requested', 'metadata' => ['client_id' => $ticket->client_id]]);
        $foreign = DocumentationRequest::create(['ticket_id' => $ticket->id, 'request_event_id' => $foreignEvent->id, 'status' => 'open']);
        $this->invokeTool(Tools::DETAIL, array_replace($detail, ['documentation_request_id' => $foreign->id]), $writer)->assertNotFound();
        $this->invokeTool(Tools::REQUESTS, $scope + ['limit' => 1], $writer)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $request->id)->assertJsonPath('next_after', null);

        $ticket->update(['metadata' => ['transfer_message_cutoff' => 0]]);
        $this->invokeTool(Tools::REQUEST, $args, $writer)->assertForbidden();
        $this->invokeTool(Tools::REQUEST.'_receipt', $receiptArgs, $writer)->assertForbidden();
        $this->invokeTool(Tools::DETAIL, $detail, $writer)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_request_with_automatic_workflow_trigger_is_rolled_back_before_dispatch(): void
    {
        [$ticket, , $writer] = $this->fixture();
        $state = static fn (string $key, bool $initial): array => ['state_key' => $key, 'ticket_status_id' => $ticket->status_id,
            'name' => $key, 'is_initial' => $initial, 'is_terminal' => false];
        $workflow = TicketWorkflow::create(['name' => 'Fixture documentation workflow', 'slug' => 'fixture-docs', 'is_active' => true]);
        $version = $workflow->versions()->create(['version' => 1, 'status' => 'published', 'published_at' => now(),
            'definition' => ['states' => [$state('start', true), $state('review', false)], 'transitions' => [[
                'transition_key' => 'start-docs-review', 'from_state_key' => 'start', 'to_state_key' => 'review',
                'trigger_actions' => [TicketAction::REQUEST_KNOWLEDGE_UPDATE], 'sort_order' => 1,
            ]]]]);
        $ticket->update(['workflow_id' => $workflow->id, 'workflow_version_id' => $version->id, 'workflow_state_key' => 'start']);
        $args = ['client_id' => $ticket->client_id, 'ticket_id' => $ticket->id, 'idempotency_key' => (string) Str::uuid()];
        $this->invokeTool(Tools::REQUEST, $args, $writer)->assertConflict();
        $this->assertDatabaseCount('knowledge_documentation_requests', 0);
        $this->assertDatabaseMissing('ticket_events', ['ticket_id' => $ticket->id, 'type' => 'documentation_requested']);
        $this->assertDatabaseCount('mcp_operation_receipts', 0);
        $this->assertSame('start', $ticket->refresh()->workflow_state_key);
        Http::assertNothingSent();
    }

    private function fixture(): array
    {
        Queue::fake();
        Http::fake();
        Http::preventStrayRequests();
        $organization = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $owner = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $customer = Client::factory()->create();
        $ticket = app(StoreTicket::class)->handle(['client_id' => $customer->id, 'subject' => 'Documentation ticket'], $owner);
        $other = app(StoreTicket::class)->handle(['client_id' => $customer->id, 'subject' => 'Other ticket'], $owner);
        $actor = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        foreach (['ticket.update', 'ticket.view'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('Fixture documentation tools', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        foreach ([Tools::REQUEST, Tools::REQUEST.'_receipt', Tools::REQUESTS, Tools::DETAIL] as $tool) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $customer->id, 'object_id' => $ticket->id, 'tool' => $tool]);
        }

        return [$ticket, $other, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => 'agent', 'X-Nexum-Expected-User' => (string) $actor->id]];
    }

    private function invokeTool(string $tool, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args], $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
