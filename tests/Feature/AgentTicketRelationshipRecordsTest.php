<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Integration\Support\AgentTicketRelationshipRecords;
use App\Modules\Relationship\Models\NexumRelationship;
use App\Modules\Relationship\Models\NexumSyncLink;
use App\Modules\Relationship\Support\RelationshipCapability;
use App\Modules\Relationship\Support\RelationshipDirection;
use App\Modules\Relationship\Support\RelationshipStatus;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Models\TicketEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTicketRelationshipRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_relationship_readbacks_do_not_expose_unrelated_tickets_and_transport_details(): void
    {
        $organization = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $owner = User::factory()->create();
        $agent = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $agent->givePermissionTo(Permission::findOrCreate('ticket.view', 'web'));
        $token = $agent->createToken('relationship record fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $agent->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => 'agent', 'X-Nexum-Expected-User' => (string) $agent->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $name, array $arguments) => $this->postJson('/api/v1/agent-access/tools/nexum.tickets.'.$name, ['arguments' => $arguments], $headers);
        $customer = Client::factory()->create();
        $otherCustomer = Client::factory()->create();
        $ticket = app(StoreTicket::class)->handle(['client_id' => $customer->id, 'subject' => 'Relationship metadata fixture'], $owner);
        $otherTicket = app(StoreTicket::class)->handle(['client_id' => $customer->id, 'subject' => 'Other relationship ticket'], $owner);
        $scope = ['client_id' => $customer->id, 'ticket_id' => $ticket->id];
        foreach (array_keys(AgentTicketRelationshipRecords::definitions()) as $name) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $customer->id, 'tool' => $name]);
        }
        $fields = ['status' => RelationshipStatus::ACTIVE, 'direction' => RelationshipDirection::WE_ARE_PROVIDER,
            'capabilities' => [RelationshipCapability::TICKET_SYNC => true], 'remote_base_url' => 'https://remote.invalid'];
        $relationship = NexumRelationship::query()->create($fields + ['name' => 'Fixture target', 'client_id' => $customer->id]);
        NexumRelationship::query()->create($fields + ['name' => 'Unrelated target', 'client_id' => $otherCustomer->id]);
        NexumRelationship::query()->create($fields + ['name' => 'Global target', 'client_id' => null]);
        $call('relationship_targets', $scope)->assertForbidden();
        $agent->givePermissionTo(Permission::findOrCreate('relationships.escalate', 'web'));
        $call('relationship_targets', $scope)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $relationship->id)
            ->assertJsonMissingPath('items.0.remote_base_url');

        $metadata = ['relationship_id' => $relationship->id, 'operation_status' => 'unresolved', 'safe_reason_code' => 'OUTBOUND_RESULT_UNRESOLVED',
            'request_fingerprint' => 'synthetic-fingerprint'];
        $receipt = TicketEvent::query()->create(['ticket_id' => $ticket->id, 'type' => 'api_relationship_escalation', 'metadata' => $metadata]);
        $outside = TicketEvent::query()->create(['ticket_id' => $otherTicket->id, 'type' => 'api_relationship_escalation', 'metadata' => $metadata]);
        $call('relationship_escalations', $scope)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $receipt->id)
            ->assertJsonMissingPath('items.0.metadata');
        $call('relationship_escalation', $scope + ['escalation_id' => $receipt->id])->assertOk()
            ->assertJsonPath('operation_status', 'unresolved')->assertJsonPath('safe_reason_code', 'OUTBOUND_RESULT_UNRESOLVED');
        $call('relationship_escalation', $scope + ['escalation_id' => $outside->id])->assertNotFound();

        $link = NexumSyncLink::query()->create(['relationship_id' => $relationship->id, 'domain' => 'ticket',
            'local_type' => $ticket->getMorphClass(), 'local_id' => $ticket->id, 'direction' => 'outbound',
            'remote_id' => 'external-reference', 'remote_url' => 'https://remote.invalid/raw', 'last_error' => 'provider detail']);
        $call('relationship_links', $scope)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $link->id)
            ->assertJsonMissingPath('items.0.remote_url')->assertJsonMissingPath('items.0.last_error');

        $ticket->update(['metadata' => ['transfer_message_cutoff' => 0]]);
        $call('relationship_escalations', $scope)->assertForbidden();
        $call('relationship_links', $scope)->assertForbidden();
    }
}
