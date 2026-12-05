<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Integration\Support\AgentTicketCommands;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTicketWorkflowCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function test_workflow_mutations_reuse_native_checks_and_commit_once_per_key(): void
    {
        Queue::fake();
        $organization = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $client = Client::factory()->create();
        $owner = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $ticket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Agent workflow fixture'], $owner);
        $outside = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Other workflow ticket'], $owner);
        $scope = ['client_id' => $client->id, 'ticket_id' => $ticket->id];
        $writer = $this->bind($organization, $client->id, ['ticket.view', 'ticket.review_request', 'ticket.review_senior', 'ticket.evidence_classify', 'ticket.workflow_escalate', 'ticket.plan_cost'], [
            'request_workflow_review', 'request_workflow_review_receipt', 'decide_workflow_review', 'classify_workflow_evidence', 'classify_workflow_evidence_receipt',
            'escalate_workflow', 'escalate_workflow_receipt', 'workflow_options', 'create_manual_planned_line', 'create_manual_planned_line_receipt',
            'delete_manual_planned_line', 'delete_manual_planned_line_receipt',
        ]);
        $senior = $this->bind($organization, $client->id, ['ticket.review_senior'], ['decide_workflow_review', 'decide_workflow_review_receipt']);
        $arguments = static fn (Ticket $ticket): array => ['client_id' => $ticket->client_id, 'ticket_id' => $ticket->id,
            'idempotency_key' => (string) Str::uuid(), 'expected_revision' => AgentTicketCommands::revision($ticket->refresh())];
        $messageData = ['author_type' => 'contact', 'type' => 'customer_reply', 'visibility' => 'public', 'body' => 'Synthetic approval evidence'];
        $message = $ticket->messages()->create($messageData);
        $otherMessage = $outside->messages()->create($messageData);
        $evidenceArgs = $arguments($ticket) + ['source_type' => 'message', 'source_id' => $message->id, 'evidence_type' => 'customer_response'];
        $this->invokeTool('classify_workflow_evidence', $evidenceArgs, $writer)->assertForbidden();
        DB::table('mcp_tool_grants')->insert(['principal_id' => $writer['X-Nexum-Principal'], 'client_id' => $client->id, 'tool' => 'nexum.tickets.conversation']);
        $this->invokeTool('classify_workflow_evidence', array_replace($evidenceArgs, ['source_id' => $otherMessage->id]), $writer)->assertNotFound();
        $evidence = $this->invokeTool('classify_workflow_evidence', $evidenceArgs, $writer)->assertOk()->json();
        $this->invokeTool('classify_workflow_evidence', $evidenceArgs, $writer)->assertExactJson($evidence);
        $this->invokeTool('classify_workflow_evidence_receipt', ['client_id' => $client->id, 'idempotency_key' => $evidenceArgs['idempotency_key']], $writer)->assertExactJson($evidence);
        $this->assertSame(1, $ticket->workflowEvidence()->count());

        $reviewArgs = $arguments($ticket) + ['gate_key' => 'synthetic-review'];
        $this->invokeTool('request_workflow_review', array_replace($reviewArgs, ['expected_revision' => str_repeat('0', 64)]), $writer)->assertConflict();
        $review = $this->invokeTool('request_workflow_review', $reviewArgs, $writer)->assertOk()->json();
        $this->invokeTool('request_workflow_review', $reviewArgs, $writer)->assertExactJson($review);
        $this->invokeTool('request_workflow_review_receipt', ['client_id' => $client->id, 'idempotency_key' => $reviewArgs['idempotency_key']], $writer)->assertExactJson($review);
        $this->assertSame(1, $ticket->workflowReviews()->count());
        $decisionArgs = $arguments($ticket) + ['review_id' => $review['object_id'], 'decision' => 'approved'];
        $this->invokeTool('decide_workflow_review', $decisionArgs, $writer)->assertUnprocessable();
        $this->invokeTool('decide_workflow_review', $arguments($outside) + ['review_id' => $review['object_id'], 'decision' => 'approved'], $senior)->assertNotFound();
        $decision = $this->invokeTool('decide_workflow_review', $decisionArgs, $senior)->assertOk()->json();
        $this->invokeTool('decide_workflow_review', $decisionArgs, $senior)->assertExactJson($decision);
        $this->invokeTool('decide_workflow_review_receipt', ['client_id' => $client->id, 'idempotency_key' => $decisionArgs['idempotency_key']], $senior)->assertExactJson($decision);
        $this->assertSame('approved', $ticket->workflowReviews()->sole()->status);

        $lineArgs = $arguments($ticket) + ['name' => 'Synthetic scope', 'quantity' => 2.5, 'unit_price_ex_vat' => 0, 'vat_rate' => 0];
        $line = $this->invokeTool('create_manual_planned_line', $lineArgs, $writer)->assertOk()->json();
        $this->invokeTool('create_manual_planned_line', $lineArgs, $writer)->assertExactJson($line);
        $this->invokeTool('create_manual_planned_line_receipt', ['client_id' => $client->id, 'idempotency_key' => $lineArgs['idempotency_key']], $writer)->assertExactJson($line);
        $this->assertSame('2.50', $ticket->plannedLines()->sole()->quantity);
        $deleteLine = $arguments($ticket) + ['planned_line_id' => $line['object_id']];
        $this->invokeTool('delete_manual_planned_line', $arguments($outside) + ['planned_line_id' => $line['object_id']], $writer)->assertNotFound();
        $deleted = $this->invokeTool('delete_manual_planned_line', $deleteLine, $writer)->assertOk()->json();
        $this->invokeTool('delete_manual_planned_line', $deleteLine, $writer)->assertExactJson($deleted);
        $this->invokeTool('delete_manual_planned_line_receipt', ['client_id' => $client->id, 'idempotency_key' => $deleteLine['idempotency_key']], $writer)->assertExactJson($deleted);
        $this->assertSame(0, $ticket->plannedLines()->count());

        $state = static fn (string $key, int $status): array => ['state_key' => $key, 'ticket_status_id' => $status, 'name' => $key, 'is_initial' => true, 'is_terminal' => false];
        $publish = static function (string $key, array $definition): TicketWorkflow {
            $workflow = TicketWorkflow::query()->create(['name' => $key, 'slug' => $key, 'is_active' => true]);
            $version = $workflow->versions()->create(['version' => 1, 'status' => 'published', 'definition' => $definition, 'published_at' => now()]);
            $workflow->update(['published_version_id' => $version->id]);

            return $workflow;
        };
        $target = $publish('mcp-target', ['states' => [$state('target', $ticket->status_id)]]);
        $source = $publish('mcp-source', ['states' => [$state('source', $ticket->status_id)], 'escalation_paths' => [[
            'path_key' => 'synthetic-escalation', 'from_state_key' => 'source', 'target_workflow_id' => $target->id,
            'target_state_key' => 'target', 'assignment_strategy' => 'keep_if_eligible',
            'requirements' => ['match' => 'all', 'groups' => []],
        ]]]);
        $ticket->update(['workflow_id' => $source->id, 'workflow_version_id' => $source->published_version_id, 'workflow_state_key' => 'source']);
        $options = $this->invokeTool('workflow_options', $scope, $writer)->assertOk()->assertExactJson([
            'ticket_id' => $ticket->id, 'revision' => AgentTicketCommands::revision($ticket->refresh()), 'transitions' => [],
            'escalations' => [['key' => 'synthetic-escalation', 'requirements_met' => true]],
        ])->json();
        $escalate = $arguments($ticket) + ['path_key' => $options['escalations'][0]['key']];
        $this->invokeTool('escalate_workflow', array_replace($escalate, ['path_key' => 'unavailable']), $writer)->assertUnprocessable();
        $result = $this->invokeTool('escalate_workflow', $escalate, $writer)->assertOk()->json();
        $this->invokeTool('escalate_workflow', $escalate, $writer)->assertExactJson($result);
        $this->invokeTool('escalate_workflow_receipt', ['client_id' => $client->id, 'idempotency_key' => $escalate['idempotency_key']], $writer)->assertExactJson($result);
        $this->assertSame('target', $ticket->refresh()->workflow_state_key);
        $this->assertSame(1, $ticket->workflowHistory()->where('event_type', 'escalated')->count());
        $ticket->update(['metadata' => ['transfer_message_cutoff' => 0]]);
        $this->invokeTool('request_workflow_review', $arguments($ticket), $writer)->assertForbidden();
    }

    public function test_decision_grant_covers_one_ticket_and_still_requires_the_assigned_reviewer(): void
    {
        Queue::fake();
        $organization = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $client = Client::factory()->create();
        $owner = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $granted = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Granted review fixture', 'owner_id' => $owner->id], $owner);
        $sibling = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Sibling review fixture', 'owner_id' => $owner->id], $owner);
        $requester = $this->bind($organization, $client->id, ['ticket.review_request'], ['request_workflow_review']);
        $decisionTools = ['decide_workflow_review', 'decide_workflow_review_receipt'];
        $assigned = $this->bind($organization, $client->id, ['ticket.review_senior'], $decisionTools, objectId: $granted->id, employee: true);
        $colleague = $this->bind($organization, $client->id, ['ticket.review_senior'], $decisionTools, objectId: $granted->id, employee: true);
        $reviewerId = (int) $assigned['X-Nexum-Expected-User'];
        $arguments = static fn (Ticket $ticket): array => ['client_id' => $ticket->client_id, 'ticket_id' => $ticket->id,
            'idempotency_key' => (string) Str::uuid(), 'expected_revision' => AgentTicketCommands::revision($ticket->refresh())];
        $requestReview = function (Ticket $ticket) use ($arguments, $requester, $reviewerId): int {
            return $this->invokeTool('request_workflow_review', $arguments($ticket) + ['assigned_reviewer_id' => $reviewerId], $requester)
                ->assertOk()->json('object_id');
        };
        $review = $requestReview($granted);
        $siblingReview = $requestReview($sibling);
        $decision = $arguments($granted) + ['review_id' => $review, 'decision' => 'approved'];
        $siblingDecision = $arguments($sibling) + ['review_id' => $siblingReview, 'decision' => 'approved'];

        $this->invokeTool('decide_workflow_review', $decision, $colleague)->assertUnprocessable()
            ->assertJsonPath('errors.review.0', 'This review request is assigned to another senior technician.');
        $this->invokeTool('decide_workflow_review', $siblingDecision, $assigned)->assertForbidden();
        $this->assertSame('pending', $granted->workflowReviews()->findOrFail($review)->status);
        $this->assertSame('pending', $sibling->workflowReviews()->findOrFail($siblingReview)->status);
        $committed = $this->invokeTool('decide_workflow_review', $decision, $assigned)->assertOk()
            ->assertJsonPath('object_id', $review)->json();
        $record = $granted->workflowReviews()->findOrFail($review);
        $this->assertSame('approved', $record->status);
        $this->assertSame($reviewerId, (int) $record->reviewed_by);
        $this->assertSame('pending', $sibling->workflowReviews()->findOrFail($siblingReview)->status);

        $receipt = ['client_id' => $client->id, 'idempotency_key' => $decision['idempotency_key']];
        $this->invokeTool('decide_workflow_review_receipt', $receipt, $assigned)->assertForbidden();
        $this->invokeTool('decide_workflow_review_receipt', $receipt + ['scope_id' => $sibling->id], $assigned)->assertForbidden();
        $this->invokeTool('decide_workflow_review_receipt', $receipt + ['scope_id' => $granted->id], $assigned)->assertOk()->assertExactJson($committed);
    }

    private function bind(string $organization, int $clientId, array $permissions, array $tools, int $objectId = 0, bool $employee = false): array
    {
        $principal = (string) Str::uuid();
        $kind = $employee ? 'employee' : 'agent';
        $actor = User::factory()->create(['is_system_actor' => ! $employee, 'system_actor_key' => $employee ? null : 'agentkontoret:'.$principal,
            'status' => $employee ? User::STATUS_ACTIVE : User::STATUS_DISABLED]);
        foreach ($permissions as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('Agent workflow fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        foreach ($tools as $tool) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $clientId, 'tool' => 'nexum.tickets.'.$tool, 'object_id' => $objectId]);
        }

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id];
    }

    private function invokeTool(string $tool, array $arguments, array $headers): \Illuminate\Testing\TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/nexum.tickets.'.$tool, ['arguments' => $arguments],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
