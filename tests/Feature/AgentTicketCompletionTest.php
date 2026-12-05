<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Clients\ClientUser;
use App\Models\Core\User;
use App\Modules\Commercial\Models\TimeRate;
use App\Modules\Task\Actions\StoreTask;
use App\Modules\Ticket\Actions\EnsureTicketDefaults;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketMessage;
use App\Modules\Ticket\Models\TicketStatus;
use App\Modules\Ticket\Models\TicketWorkflow;
use App\Modules\Ticket\Services\TicketWorkflowDefinitionService;
use App\Modules\Ticket\Support\TicketAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTicketCompletionTest extends TestCase
{
    use RefreshDatabase;

    private const GATE = 'completion-checkpoint';

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        Queue::fake();
        Http::fake();
        Mail::fake();
        Notification::fake();
        app(EnsureTicketDefaults::class)->handle();
    }

    public function test_bound_agent_finishes_a_resolved_ticket_after_native_evidence_time_tasks_and_independent_review(): void
    {
        [$technician, $employee] = $this->bind(['ticket.update', 'ticket.reply_customer', 'task.update', 'ticket.register_time']);
        [$reviewer, $senior] = $this->bind(['ticket.view', 'ticket.review_senior']);
        [$actor, $agent] = $this->bind(['ticket.view', 'ticket.update', 'ticket.reply_customer', 'ticket.evidence_classify',
            'ticket.review_request', 'ticket.review_senior', 'task.update', 'task.complete'], agent: true);
        [$ticket, $contact] = $this->ticket($technician, $this->workflow($technician));
        $task = app(StoreTask::class)->handle(['title' => 'Confirm approved work', 'blocks_owner_completion' => true,
            'checklist' => [['title' => 'Verify the resolved result']]], $technician, $ticket);
        $ticketTools = ['get', 'reply', 'transition', 'conversation', 'classify_workflow_evidence', 'request_workflow_review', 'decide_workflow_review', 'close', 'close_receipt'];
        foreach ($ticketTools as $tool) {
            $this->grant($agent, $ticket, 'nexum.tickets.'.$tool);
        }
        foreach (['get', 'decide_workflow_review'] as $tool) {
            $this->grant($senior, $ticket, 'nexum.tickets.'.$tool);
        }
        $this->grant($agent, $ticket, 'nexum.tasks.complete', $task->id);
        $this->grant($agent, $ticket, 'nexum.tasks.set_checklist_item', $task->id);
        $this->grant($employee, $ticket, 'nexum.tasks.register_time', $task->id);
        $this->grant($employee, $ticket, 'nexum.tickets.register_time');
        $closeKey = (string) Str::uuid();
        $close = fn (): array => array_replace($this->command($agent, $ticket), ['outcome' => 'completed',
            'reason' => 'Verified synthetic resolution', 'idempotency_key' => $closeKey]);
        $this->invokeTool($agent, 'nexum.tickets.close', $close())->assertForbidden();
        $actor->givePermissionTo(Permission::findOrCreate('ticket.close', 'web'));
        $this->invokeTool($agent, 'nexum.tickets.transition', $this->command($agent, $ticket) + ['transition_key' => 'resolve'])
            ->assertUnprocessable()->assertJsonValidationErrors('transition');

        // The original API keeps the technician's identity on the marked solution, with delivery faked above.
        $solutionToken = $technician->createToken('Synthetic original ticket reply', ['tickets.portal.publish', 'tickets.reply_customer'], now()->addHour());
        $nativeHeaders = ['Authorization' => 'Bearer '.$solutionToken->plainTextToken];
        Auth::forgetGuards();
        $this->postJson(route('api.v1.tickets.portal-visibility.store', $ticket), ['portal_visible' => true], $nativeHeaders)
            ->assertOk()->assertJsonPath('data.portal_visible_by', $technician->id);
        Auth::forgetGuards();
        $solution = $this->postJson(route('api.v1.tickets.messages.store', $ticket), [
            'body' => 'The checked solution is complete.', 'idempotency_key' => 'completion-solution-proof',
            'reply_intent' => TicketAction::SEND_SOLUTION, 'reply_contact_id' => $contact->id,
        ], $nativeHeaders)->assertCreated()
            ->assertJsonPath('data.message.author_type', 'user')->assertJsonPath('data.message.metadata.solution_marked_by', $technician->id)
            ->json('data.message.id');
        $this->invokeTool($agent, 'nexum.tickets.transition', $this->command($agent, $ticket) + ['transition_key' => 'resolve'])->assertOk();
        $this->assertSame('resolved', $ticket->refresh()->workflow_state_key);
        $this->assertNotNull($ticket->resolved_at);

        $agentReply = $this->invokeTool($agent, 'nexum.tickets.reply', $this->command($agent, $ticket) + ['body' => 'Synthetic Agent update'])
            ->assertOk()->json('object_id');
        $this->assertDatabaseHas('ticket_messages', ['id' => $agentReply, 'author_type' => 'system', 'author_id' => $actor->id]);
        foreach ([$agentReply, $solution] as $outgoing) {
            $this->invokeTool($agent, 'nexum.tickets.classify_workflow_evidence', $this->command($agent, $ticket) + [
                'source_type' => 'message', 'source_id' => $outgoing, 'evidence_type' => 'customer_response',
            ])->assertUnprocessable()->assertJsonValidationErrors('source_id');
        }
        // The gate also rejects pre-existing classifications whose original source cannot satisfy this Ticket.
        [$outside] = $this->ticket($technician);
        $outsideReply = $outside->messages()->create(['author_type' => 'contact', 'type' => 'customer_reply',
            'visibility' => 'public', 'body' => 'Synthetic confirmation on another customer’s ticket']);
        foreach ([$agentReply, $outsideReply->id] as $historicalSource) {
            $ticket->workflowEvidence()->create(['evidence_type' => 'customer_response', 'source_type' => $outsideReply->getMorphClass(),
                'source_id' => $historicalSource, 'fingerprint' => str_repeat('a', 64), 'created_by' => $actor->id, 'evidenced_at' => now()]);
        }
        $this->invokeTool($agent, 'nexum.tickets.close', $close())->assertUnprocessable()
            ->assertJsonPath('errors.status_id.0', 'Current customer response evidence exists is required.');
        $incoming = $ticket->messages()->create(['author_type' => 'contact', 'type' => 'customer_reply',
            'visibility' => 'public', 'body' => 'Synthetic inbound customer approval']);
        $evidenceId = $this->invokeTool($agent, 'nexum.tickets.classify_workflow_evidence', $this->command($agent, $ticket) + [
            'source_type' => 'message', 'source_id' => $incoming->id, 'evidence_type' => 'customer_response',
        ])->assertOk()->json('object_id');
        $this->assertDatabaseHas('ticket_workflow_evidence', ['id' => $evidenceId, 'ticket_id' => $ticket->id,
            'source_id' => $incoming->id, 'source_type' => $incoming->getMorphClass(), 'created_by' => $actor->id]);
        $this->invokeTool($agent, 'nexum.tickets.close', $close())->assertUnprocessable()
            ->assertJsonPath('errors.status_id.0', 'Time is registered is required.');

        $rate = TimeRate::create(['name' => 'Synthetic completion rate', 'slug' => 'completion-rate', 'code' => 'CLOSE-RATE',
            'rate_type' => 'hourly', 'unit' => 'hour', 'amount_ex_vat' => 1000, 'currency' => 'NOK',
            'applies_without_contract' => true, 'is_active' => true]);
        $taskScope = ['client_id' => $ticket->client_id, 'task_id' => $task->id, 'idempotency_key' => (string) Str::uuid()];
        $this->invokeTool($agent, 'nexum.tasks.complete', $taskScope)->assertUnprocessable()->assertJsonPath('code', 'ticket_task_time_required');
        $this->invokeTool($employee, 'nexum.tasks.register_time', $taskScope + ['minutes' => 20,
            'work_date' => now()->toDateString(), 'invoice_text' => 'Synthetic work', 'rate_key' => 'global:'.$rate->id])->assertOk();
        $this->assertSame($technician->id, $ticket->timeEntries()->sole()->user_id);
        $this->invokeTool($agent, 'nexum.tickets.close', $close())->assertUnprocessable()
            ->assertJsonPath('errors.status_id.0', 'Required tasks are complete is required.');
        $this->invokeTool($agent, 'nexum.tasks.complete', $taskScope)->assertUnprocessable()->assertJsonValidationErrors('task');
        $item = $task->checklistItems()->sole();
        $this->invokeTool($agent, 'nexum.tasks.set_checklist_item', $taskScope + ['item_id' => $item->id, 'is_checked' => true])->assertOk();
        $this->assertSame($actor->id, $item->refresh()->checked_by);
        $this->invokeTool($agent, 'nexum.tasks.complete', $taskScope)->assertOk();
        $this->assertSame($actor->id, $task->refresh()->completed_by);
        $this->invokeTool($agent, 'nexum.tickets.close', $close())->assertUnprocessable()
            ->assertJsonPath('errors.status_id.0', 'Senior review is approved is required.');

        $reviewId = $this->invokeTool($agent, 'nexum.tickets.request_workflow_review', $this->command($agent, $ticket) + [
            'gate_key' => self::GATE, 'assigned_reviewer_id' => $reviewer->id,
        ])->assertOk()->json('object_id');
        $this->invokeTool($agent, 'nexum.tickets.decide_workflow_review', $this->command($agent, $ticket) + ['review_id' => $reviewId, 'decision' => 'approved'])
            ->assertUnprocessable()->assertJsonValidationErrors('review');
        $this->invokeTool($agent, 'nexum.tickets.close', $close())->assertUnprocessable()->assertJsonValidationErrors('status_id');
        $this->assertNull($ticket->refresh()->closed_at);
        $this->assertNull($ticket->close_outcome);
        $this->assertDatabaseMissing('mcp_operation_receipts', ['tool' => 'nexum.tickets.close', 'idempotency_key' => $closeKey]);
        $this->invokeTool($senior, 'nexum.tickets.decide_workflow_review', $this->command($senior, $ticket) + [
            'review_id' => $reviewId, 'decision' => 'approved', 'comment' => 'Reviewed by the assigned independent technician',
        ])->assertOk();
        $this->assertDatabaseHas('ticket_workflow_reviews', ['id' => $reviewId, 'requested_by' => $actor->id,
            'reviewed_by' => $reviewer->id, 'status' => 'approved']);

        $arguments = $close();
        $receipt = $this->invokeTool($agent, 'nexum.tickets.close', $arguments)->assertOk()->assertJsonPath('status', 'committed')
            ->assertJsonPath('object_id', $ticket->id)->json();
        $this->invokeTool($agent, 'nexum.tickets.close', $arguments)->assertOk()->assertExactJson($receipt);
        $this->invokeTool($agent, 'nexum.tickets.close', array_replace($arguments, ['outcome' => 'cancelled']))->assertConflict();
        $this->invokeTool($agent, 'nexum.tickets.close_receipt', ['client_id' => $ticket->client_id, 'scope_id' => $ticket->id, 'idempotency_key' => $closeKey])
            ->assertOk()->assertExactJson($receipt);
        $this->assertSame(1, DB::table('mcp_operation_receipts')->where('tool', 'nexum.tickets.close')->where('idempotency_key', $closeKey)->count());
        $this->assertSame('completed', $ticket->refresh()->close_outcome);
        $this->assertSame('Verified synthetic resolution', $ticket->close_reason);
        $this->assertSame('closed', $ticket->workflow_state_key);
        $this->assertNotNull($ticket->closed_at);
        $this->assertSame($actor->id, $ticket->updated_by);
        $history = $ticket->workflowHistory()->where('transition_key', 'finish')->sole();
        $this->assertSame($actor->id, $history->actor_id);
        $this->assertTrue($history->requirements_snapshot['passed']);
        $this->assertDatabaseHas('ticket_events', ['ticket_id' => $ticket->id, 'actor_id' => $reviewer->id, 'type' => 'senior_review_approved']);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_only_proven_inbound_replies_on_the_current_ticket_can_be_used_as_customer_evidence(): void
    {
        [$employee] = $this->bind([]);
        [, $agent] = $this->bind(['ticket.view', 'ticket.evidence_classify'], agent: true);
        [$ticket] = $this->ticket($employee);
        [$other] = $this->ticket($employee);
        foreach ([$ticket, $other] as $granted) {
            foreach (['get', 'conversation', 'classify_workflow_evidence'] as $tool) {
                $this->grant($agent, $granted, 'nexum.tickets.'.$tool);
            }
        }
        $source = ['type' => 'customer_reply', 'visibility' => 'public', 'body' => 'Synthetic inbound provenance'];
        $send = fn (TicketMessage $message, Ticket $requested): TestResponse => $this->invokeTool($agent, 'nexum.tickets.classify_workflow_evidence',
            $this->command($agent, $requested) + ['source_type' => 'message', 'source_id' => $message->id, 'evidence_type' => 'customer_response']);
        $legacy = $ticket->messages()->create($source + ['author_type' => 'contact', 'author_id' => null]);
        $portal = $ticket->messages()->create($source + ['author_type' => 'portal_user']);
        $external = $ticket->messages()->create($source + ['author_type' => 'external']);
        $cloned = $ticket->messages()->create(array_replace($source, ['visibility' => 'internal']) + ['author_type' => 'contact']);

        $send($legacy, $other)->assertNotFound();
        $send($external, $ticket)->assertUnprocessable()->assertJsonValidationErrors('source_id');
        $send($cloned, $ticket)->assertUnprocessable()->assertJsonValidationErrors('source_id');
        $send($legacy, $ticket)->assertOk();
        $send($portal, $ticket)->assertOk();
        $this->assertSame(2, $ticket->workflowEvidence()->count());
        $this->assertSame(0, $other->workflowEvidence()->count());
    }

    private function workflow(User $publisher): TicketWorkflow
    {
        $workflow = TicketWorkflow::create(['name' => 'Synthetic guarded completion', 'slug' => 'agent-guarded-completion', 'is_active' => true]);
        $state = static fn (string $key, string $status, bool $initial = false, bool $terminal = false): array => [
            'state_key' => $key, 'ticket_status_id' => TicketStatus::query()->where('slug', $status)->firstOrFail()->id,
            'name' => ucfirst($key), 'is_initial' => $initial, 'is_terminal' => $terminal,
        ];
        $requires = static fn (array $conditions): array => ['match' => 'all', 'groups' => [['match' => 'all', 'conditions' => $conditions]]];
        $needs = static fn (string $fact): array => ['fact' => $fact, 'operator' => 'is_true'];
        $definitions = app(TicketWorkflowDefinitionService::class);
        $definitions->saveDraft($workflow, [
            'states' => [$state('intake', 'new', true), $state('resolved', 'resolved'), $state('closed', 'closed', terminal: true)],
            'transitions' => [
                ['transition_key' => 'resolve', 'from_state_key' => 'intake', 'to_state_key' => 'resolved', 'label' => 'Resolve',
                    'manual_enabled' => true, 'requirements' => $requires([$needs('ticket.solution')])],
                ['transition_key' => 'finish', 'from_state_key' => 'resolved', 'to_state_key' => 'closed', 'label' => 'Finish',
                    'manual_enabled' => true, 'requirements' => $requires([$needs('customer.response'), $needs('ticket.time_registered'),
                        $needs('ticket.tasks_complete'), $needs('review.approved') + ['value' => self::GATE]])],
            ],
        ]);
        $definitions->publish($workflow, $publisher);

        return $workflow->refresh();
    }

    private function ticket(User $owner, ?TicketWorkflow $workflow = null): array
    {
        $client = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id, 'active' => true, 'email' => 'completion@example.test']);
        $ticket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'site_id' => $site->id, 'contact_id' => $contact->id,
            'subject' => 'Synthetic completion', 'owner_id' => $owner->id, 'workflow_id' => $workflow?->id], $owner);

        return [$ticket, $contact];
    }

    private function bind(array $permissions, bool $agent = false): array
    {
        $principal = (string) Str::uuid();
        $actor = User::factory()->create($agent
            ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal]
            : ['status' => User::STATUS_ACTIVE]);
        foreach ($permissions as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $kind = $agent ? 'agent' : 'employee';
        $key = $actor->createToken('Synthetic ticket completion binding', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $key->accessToken->id, 'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$key->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-User' => (string) $actor->id, 'X-Nexum-Expected-Kind' => $kind]];
    }

    private function grant(array $headers, Ticket $ticket, string $tool, ?int $object = null): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $headers['X-Nexum-Principal'], 'client_id' => $ticket->client_id,
            'object_id' => $object ?? $ticket->id, 'tool' => $tool]);
    }

    private function command(array $headers, Ticket $ticket): array
    {
        $scope = ['client_id' => $ticket->client_id, 'ticket_id' => $ticket->id];

        return $scope + ['expected_revision' => $this->invokeTool($headers, 'nexum.tickets.get', $scope)->assertOk()->json('revision'),
            'idempotency_key' => (string) Str::uuid()];
    }

    private function invokeTool(array $headers, string $tool, array $arguments): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $arguments],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
