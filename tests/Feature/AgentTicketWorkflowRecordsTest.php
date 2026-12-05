<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Integration\Support\AgentTicketWorkflowRecords;
use App\Modules\Ticket\Actions\StoreTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTicketWorkflowRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_reads_only_granted_workflow_metadata_in_ticket_and_customer_scope(): void
    {
        $organization = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $owner = User::factory()->create();
        $agent = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $agent->givePermissionTo(Permission::findOrCreate('ticket.view', 'web'));
        $token = $agent->createToken('workflow record fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $agent->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => 'agent', 'X-Nexum-Expected-User' => (string) $agent->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $name, array $arguments) => $this->postJson('/api/v1/agent-access/tools/nexum.tickets.'.$name, ['arguments' => $arguments], $headers);
        $client = Client::factory()->create();
        $otherClient = Client::factory()->create();
        $ticket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Workflow metadata fixture'], $owner);
        $otherTicket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Other workflow ticket'], $owner);
        $scope = ['client_id' => $client->id, 'ticket_id' => $ticket->id];

        $call('workflow_reviews', $scope)->assertForbidden();
        foreach (array_keys(AgentTicketWorkflowRecords::definitions()) as $name) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id, 'tool' => $name]);
        }

        $reviewFields = ['state_key' => 'waiting', 'gate_key' => 'approval', 'status' => 'approved', 'comment' => 'Private note',
            'evidence_fingerprint' => str_repeat('a', 64), 'requirements_snapshot' => ['private' => true]];
        $review = $ticket->workflowReviews()->create($reviewFields);
        $unrelatedReview = $otherTicket->workflowReviews()->create($reviewFields);
        $evidenceFields = ['evidence_type' => 'manual_approval', 'source_type' => 'message', 'source_id' => 99999,
            'subject_name' => 'Private identity', 'fingerprint' => str_repeat('b', 64), 'comment' => 'Private note'];
        $evidence = $ticket->workflowEvidence()->create($evidenceFields);
        $second = $ticket->workflowEvidence()->create($evidenceFields);
        $unrelatedEvidence = $otherTicket->workflowEvidence()->create($evidenceFields);

        $call('workflow_reviews', $scope)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $review->id)
            ->assertJsonMissingPath('items.0.comment')->assertJsonMissingPath('items.0.requirements_snapshot');
        $call('workflow_review', $scope + ['review_id' => $review->id])->assertOk()->assertJsonPath('status', 'approved')
            ->assertJsonMissingPath('comment')->assertJsonMissingPath('evidence_fingerprint');
        $call('workflow_review', $scope + ['review_id' => $unrelatedReview->id])->assertNotFound();
        $call('workflow_evidence', $scope + ['limit' => 1])->assertOk()->assertJsonPath('items.0.id', $evidence->id)
            ->assertJsonPath('next_after', $evidence->id)->assertJsonMissingPath('items.0.source_id');
        $call('workflow_evidence', $scope + ['limit' => 1, 'after' => $evidence->id])->assertOk()->assertJsonPath('items.0.id', $second->id)
            ->assertJsonPath('next_after', null);
        $call('workflow_evidence_record', $scope + ['evidence_id' => $evidence->id])->assertOk()->assertJsonPath('source_type', 'message')
            ->assertJsonMissingPath('subject_name')->assertJsonMissingPath('source_id');
        $call('workflow_evidence_record', $scope + ['evidence_id' => $unrelatedEvidence->id])->assertNotFound();
        $call('workflow_evidence', ['client_id' => $otherClient->id, 'ticket_id' => $ticket->id])->assertForbidden();

        $ticket->update(['metadata' => ['transfer_message_cutoff' => 0]]);
        $call('workflow_reviews', $scope)->assertForbidden();
        $call('workflow_review', $scope + ['review_id' => $review->id])->assertForbidden();
        $call('workflow_evidence', $scope)->assertForbidden();
        $call('workflow_evidence_record', $scope + ['evidence_id' => $evidence->id])->assertForbidden();
    }
}
