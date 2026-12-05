<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Integration\Support\AgentExternalTicketCommands as Tools;
use App\Modules\Relationship\Models\NexumRelationship;
use App\Modules\Relationship\Support\RelationshipCapability;
use App\Modules\Relationship\Support\RelationshipDirection;
use App\Modules\Relationship\Support\RelationshipStatus;
use App\Modules\Relationship\Support\RelationshipType;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketEvent;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentExternalTicketCommandsTest extends TestCase
{
    private Ticket $ticket;

    private NexumRelationship $destination;

    protected function setUp(): void
    {
        parent::setUp();
        // Exercise a real commit without wrapping the request in the suite's normal test transaction.
        config(['database.default' => 'external_ticket_testing',
            'database.connections.external_ticket_testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]]);
        $this->artisan('migrate:fresh')->assertSuccessful();
        Queue::fake();
        Http::preventStrayRequests();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $customer = Client::factory()->create(['active' => true]);
        $owner = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $this->ticket = app(StoreTicket::class)->handle(['subject' => 'Synthetic escalation', 'client_id' => $customer->id], $owner);
        $this->ticket->forceFill(['portal_visible_at' => now()])->save();
        $this->destination = NexumRelationship::create(['name' => 'Synthetic peer', 'direction' => RelationshipDirection::WE_ARE_PROVIDER,
            'relationship_type' => RelationshipType::CUSTOMER_PROVIDER, 'client_id' => $customer->id,
            'remote_base_url' => 'https://peer.example.test', 'remote_organization_name' => 'Synthetic peer', 'remote_organization_identifier' => 'synthetic-peer',
            'status' => RelationshipStatus::ACTIVE, 'capabilities' => [RelationshipCapability::TICKET_SYNC => true],
            'outbound_token_encrypted' => 'synthetic-token', 'webhook_secret_encrypted' => 'synthetic-webhook']);
    }

    public function test_sends_once_after_committed_reservation_with_exact_grants_and_principal_owned_receipt(): void
    {
        $args = $this->arguments();
        $first = $this->bind();
        $this->invokeTool(Tools::ESCALATE, $args, $first)->assertForbidden();
        $this->grant($first, Tools::DESTINATION, 0);
        $this->invokeTool(Tools::ESCALATE, $args, $first)->assertForbidden();
        $this->grant($first, Tools::DESTINATION, $this->destination->id);
        $this->invokeTool(Tools::DESTINATION, ['client_id' => (int) $this->ticket->client_id, 'relationship_id' => $this->destination->id], $first)
            ->assertOk()->assertJsonPath('id', $this->destination->id)->assertJsonMissingPath('outbound_token_encrypted');
        $this->invokeTool(Tools::ESCALATE, array_replace($args, ['ticket_id' => $this->ticket->id + 1]), $first)->assertForbidden();
        DB::transaction(function () use ($args, $first): void {
            $this->invokeTool(Tools::ESCALATE, array_replace($args, ['client_id' => $this->ticket->client_id + 1]), $first)->assertForbidden();
            $this->invokeTool(Tools::ESCALATE, $args, $first)->assertServiceUnavailable();
        });
        Http::assertNothingSent();

        $requestHash = hash('sha256', 'mcp:'.hash('sha256', $first['X-Nexum-Principal'].':'.$args['idempotency_key']));
        TicketEvent::create(['ticket_id' => $this->ticket->id, 'actor_id' => (int) $first['X-Nexum-Expected-User'],
            'type' => 'api_relationship_escalation', 'metadata' => ['relationship_id' => $this->destination->id,
                'request_key_hash' => $requestHash, 'operation_status' => 'completed']]);
        $this->invokeTool(Tools::RECEIPT, $args, $first)->assertOk()->assertExactJson(['operation_status' => 'not_found']);
        Http::fake(['https://peer.example.test/*' => function () use ($requestHash, $first) {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertTrue(TicketEvent::query()->where('ticket_id', $this->ticket->id)
                ->where('metadata->request_key_hash', $requestHash)->where('metadata->mcp_principal_id', $first['X-Nexum-Principal'])
                ->where('metadata->operation_status', 'reserved')->exists());

            return Http::response(['data' => ['remote_id' => 'SYNTHETIC', 'url' => 'https://peer.example.test/tickets/SYNTHETIC']]);
        }]);
        $receipt = $this->invokeTool(Tools::ESCALATE, $args, $first)->assertOk()->assertJsonPath('operation_status', 'completed')->json();
        $this->invokeTool(Tools::RECEIPT, $args, $first)->assertOk()->assertExactJson($receipt);
        $this->invokeTool(Tools::ESCALATE, $args, $first)->assertOk()->assertExactJson($receipt);

        $another = $this->bind();
        $this->grant($another, Tools::DESTINATION, $this->destination->id);
        $this->invokeTool(Tools::RECEIPT, $args, $another)->assertOk()->assertExactJson(['operation_status' => 'not_found']);
        Http::assertSentCount(1);
    }

    public function test_records_unknown_outcome_and_blocks_a_blind_new_attempt(): void
    {
        $actor = $this->bind();
        $this->grant($actor, Tools::DESTINATION, $this->destination->id);
        $args = $this->arguments();
        $attempts = 0;
        Http::fake(['https://peer.example.test/*' => static function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('private-synthetic-diagnostic');
        }]);
        $response = $this->invokeTool(Tools::ESCALATE, $args, $actor)->assertOk()->assertJsonPath('operation_status', 'unresolved');
        $this->assertStringNotContainsString('private-synthetic-diagnostic', $response->getContent());
        $this->invokeTool(Tools::RECEIPT, $args, $actor)->assertOk()->assertExactJson($response->json());
        $this->invokeTool(Tools::ESCALATE, $args, $actor)->assertOk()->assertExactJson($response->json());
        $this->invokeTool(Tools::ESCALATE, array_replace($args, ['idempotency_key' => (string) Str::uuid()]), $actor)->assertConflict();
        $this->assertSame(1, $attempts);
    }

    public function test_checks_recipient_grant_after_reservation_and_stops_before_contacting_provider(): void
    {
        $actor = $this->bind();
        $this->grant($actor, Tools::DESTINATION, $this->destination->id);
        $args = $this->arguments();
        TicketEvent::created(function (TicketEvent $event) use ($actor): void {
            if ($event->type === 'api_relationship_escalation' && (int) $event->ticket_id === $this->ticket->id) {
                DB::table('mcp_tool_grants')->where('principal_id', $actor['X-Nexum-Principal'])
                    ->where('tool', Tools::DESTINATION)->delete();
            }
        });
        Http::fake();
        $response = $this->invokeTool(Tools::ESCALATE, $args, $actor)->assertOk()->assertJsonPath('operation_status', 'failed_pre_send')
            ->assertJsonPath('safe_reason_code', 'CALLER_AUTHORIZATION_CHANGED');
        $this->assertSame('failed_pre_send', data_get(TicketEvent::findOrFail($response->json('receipt_id'))->metadata, 'operation_status'));
        $this->invokeTool(Tools::RECEIPT, $args, $actor)->assertForbidden();
        $this->invokeTool(Tools::ESCALATE, $args, $actor)->assertForbidden();
        Http::assertNothingSent();
    }

    private function arguments(): array
    {
        return ['client_id' => (int) $this->ticket->client_id, 'ticket_id' => $this->ticket->id,
            'relationship_id' => $this->destination->id, 'idempotency_key' => (string) Str::uuid()];
    }

    private function bind(): array
    {
        $principal = (string) Str::uuid();
        $actor = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        foreach (['ticket.view', 'relationships.escalate'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('External relationship fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => 'agent', 'X-Nexum-Expected-User' => (string) $actor->id];
        $this->grant($headers, Tools::ESCALATE, $this->ticket->id);
        $this->grant($headers, Tools::RECEIPT, $this->ticket->id);

        return $headers;
    }

    private function grant(array $headers, string $tool, int $object): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $headers['X-Nexum-Principal'], 'client_id' => $this->ticket->client_id,
            'tool' => $tool, 'object_id' => $object]);
    }

    private function invokeTool(string $tool, array $arguments, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $arguments],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
