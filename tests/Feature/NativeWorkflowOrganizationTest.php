<?php

namespace Tests\Feature;

use App\Models\Core\User;
use App\Modules\Integration\Support\AgentManagementTools;
use App\Modules\Task\Actions\EnsureTaskDefaults;
use App\Modules\Task\Models\Task;
use App\Modules\Task\Models\TaskTemplateRun;
use App\Modules\Ticket\Models\TicketStatus;
use App\Modules\Ticket\Models\TicketWorkflowVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class NativeWorkflowOrganizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        Http::preventStrayRequests();
        Mail::fake();
    }

    public function test_global_template_graph_operations_use_native_definition_rights_without_creating_tasks_or_runs(): void
    {
        app(EnsureTaskDefaults::class)->handle();
        $headers = $this->bind('employee', ['task.manage_templates'], ['tasks.templates.read', 'tasks.templates.manage']);
        $prefix = 'task_templates.';
        $names = ['index.get', 'show.get', 'store.post', 'update.put', 'destroy.delete', 'items.index.get',
            'items.show.get', 'items.store.post', 'items.update.put', 'items.destroy.delete', 'context.get'];
        $this->grant($headers, $prefix, $names);
        $createArgs = ['body' => ['name' => 'Global graph fixture', 'is_active' => true]];
        $template = $this->write($headers, $prefix.'store.post', $createArgs)->assertOk()->assertJsonPath('status', 201)->json('body.data.id');
        $path = ['path' => ['template' => $template]];
        $this->tool($headers, $prefix.'index.get', ['query' => ['q' => 'Global graph fixture', 'per_page' => 1]])
            ->assertOk()->assertJsonPath('body.data.0.id', $template);
        $this->tool($headers, $prefix.'show.get', $path)->assertOk()->assertJsonPath('body.data.is_active', true)->assertJsonMissingPath('body.data.settings');
        $this->write($headers, $prefix.'update.put', $path + ['body' => ['name' => 'Global graph revised']])
            ->assertOk()->assertJsonPath('body.data.name', 'Global graph revised');
        $item = $this->write($headers, $prefix.'items.store.post', $path + ['body' => ['title' => 'First definition node',
            'checklist_text' => "Verify graph\nRead documentation"]])->assertOk()->assertJsonPath('status', 201)->json('body.data.id');
        $pair = ['path' => ['template' => $template, 'item' => $item]];
        $this->tool($headers, $prefix.'items.index.get', $path + ['query' => ['per_page' => 1]])->assertOk()
            ->assertJsonPath('body.data.0.id', $item)->assertJsonCount(2, 'body.data.0.checklist_items');
        $this->tool($headers, $prefix.'items.show.get', $pair)->assertOk()->assertJsonPath('body.data.id', $item);
        $this->write($headers, $prefix.'items.update.put', $pair + ['body' => ['title' => 'Revised definition node']])
            ->assertOk()->assertJsonPath('body.data.title', 'Revised definition node');

        $catalogArgs = ['path' => ['catalog' => 'statuses'], 'query' => ['per_page' => 5]];
        $this->tool($headers, $prefix.'context.get', $catalogArgs)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonStructure(['body' => ['data' => [['id', 'name', 'is_done', 'is_cancelled']], 'meta', 'links']]);
        $this->tool($headers, $prefix.'context.get', ['path' => ['catalog' => 'clients']])->assertUnprocessable();
        $this->tool($headers, $prefix.'context.get', ['path' => ['catalog' => 'users']])->assertUnprocessable();
        $this->write($headers, $prefix.'items.destroy.delete', $pair)->assertOk()->assertJsonPath('body.data.deleted', true);
        $this->write($headers, $prefix.'destroy.delete', $path)->assertOk()->assertJsonPath('body.data.deleted', true);
        $this->tool($headers, $prefix.'show.get', $path)->assertNotFound();
        $this->assertSame(0, Task::count());
        $this->assertSame(0, TaskTemplateRun::count());
        Mail::assertNothingSent();
    }

    public function test_global_assignment_profiles_and_rules_keep_native_permission_and_effects(): void
    {
        $headers = $this->bind('employee', ['ticket.manage_settings', 'ticket.manage_rules'], ['tickets.assignment.read', 'tickets.assignment.manage']);
        $prefix = 'ticket_assignment.';
        $this->grant($headers, $prefix, ['profiles.index.get', 'profiles.show.get', 'profiles.store.post', 'profiles.update.put',
            'rules.index.get', 'rules.show.get', 'rules.store.post', 'rules.destroy.delete']);
        $user = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $fixture = $this->write($headers, $prefix.'profiles.store.post', ['body' => ['user_id' => $user->id]])
            ->assertOk()->assertJsonPath('status', 201)->json('body.data.id');
        $profile = ['path' => ['profile' => $fixture]];
        $this->tool($headers, $prefix.'profiles.index.get', ['query' => ['per_page' => 2]])
            ->assertOk()->assertJsonPath('body.data.0.id', $fixture);
        $this->tool($headers, $prefix.'profiles.show.get', $profile)->assertOk()->assertJsonPath('body.data.user_id', $user->id);
        $this->write($headers, $prefix.'profiles.update.put', $profile + ['body' => ['is_assignable' => true, 'max_open_tickets' => 4, 'notes' => 'Fixture']])
            ->assertOk()->assertJsonPath('body.data.max_open_tickets', 4);

        $ruleKey = (string) Str::uuid();
        $ruleArgs = ['idempotency_key' => $ruleKey, 'body' => ['name' => 'Fixture assignment rule', 'weight' => 23,
            'is_active' => false, 'action_value' => $user->id, 'idempotency_key' => $ruleKey,
            'conditions' => [['field' => 'channel', 'operator' => 'equals', 'value' => 'api']]]];
        $saved = $this->tool($headers, $prefix.'rules.store.post', $ruleArgs)->assertOk()->assertJsonPath('status', 201)->json();
        $this->tool($headers, $prefix.'rules.store.post', $ruleArgs)->assertOk()->assertExactJson($saved);
        $rule = ['path' => ['rule' => $saved['body']['data']['id']]];
        $this->tool($headers, $prefix.'rules.index.get', ['query' => ['per_page' => 2]])->assertOk()->assertJsonPath('body.data.0.name', 'Fixture assignment rule');
        $this->tool($headers, $prefix.'rules.show.get', $rule)->assertOk()->assertJsonPath('body.data.conditions_json.0.operator', 'equals');

        $actor = User::findOrFail($headers['X-Nexum-Expected-User']);
        $actor->revokePermissionTo('ticket.manage_rules');
        $this->write($headers, $prefix.'rules.destroy.delete', $rule)->assertForbidden();
        $this->tool($headers, $prefix.'rules.show.get', $rule)->assertOk();
        $actor->givePermissionTo('ticket.manage_rules');
        $this->write($headers, $prefix.'rules.destroy.delete', $rule)->assertOk()->assertJsonPath('body.data.deleted', true);
        $this->tool($headers, $prefix.'rules.show.get', $rule)->assertNotFound();
        $this->assertDatabaseCount('tickets', 0);
        Mail::assertNothingSent();
    }

    public function test_workflow_definition_publish_rechecks_both_permissions_and_rejects_stale_drafts(): void
    {
        $headers = $this->bind('employee', ['ticket.manage_workflows'], ['tickets.workflow.read', 'tickets.workflow.manage', 'tickets.workflow.publish']);
        $prefix = 'ticket_workflows.';
        $this->grant($headers, $prefix, ['catalog.get', 'index.get', 'show.get', 'store.post', 'update.put']);
        $this->tool($headers, $prefix.'catalog.get')->assertOk()->assertJsonStructure(['body' => ['data' => ['requirements', 'transition_triggers', 'actions']]]);
        $status = TicketStatus::query()->create(['name' => 'Workflow fixture status', 'slug' => 'workflow-fixture-status',
            'is_active' => true, 'is_closed' => false]);
        $draft = ['name' => 'Fixture workflow', 'definition' => ['states' => [[
            'state_key' => 'open', 'name' => 'Open', 'ticket_status_id' => $status->id, 'is_initial' => true,
            'assignment_policy' => ['eligible' => ['role' => ['fixture', true, null]]],
            'requirements' => ['match' => 'all', 'groups' => [['match' => 'all', 'groups' => [
                ['match' => 'all', 'conditions' => [['fact' => 'ticket.internal_note', 'operator' => 'is_true', 'value' => null]]],
            ]]]],
        ]]]];
        $stored = $this->write($headers, $prefix.'store.post', ['body' => $draft])->assertOk()->assertJsonPath('status', 201)
            ->assertJsonPath('body.data.draft_definition.states.0.assignment_policy.eligible.role.0', 'fixture')
            ->assertJsonPath('body.data.draft_definition.states.0.requirements.groups.0.groups.0.conditions.0.fact', 'ticket.internal_note')->json();
        $id = $stored['body']['data']['workflow']['id'];
        $path = ['path' => ['workflow' => $id]];
        $this->tool($headers, $prefix.'index.get', ['query' => ['per_page' => 2]])->assertOk()->assertJsonPath('body.data.0.id', $id);
        $oldETag = $this->tool($headers, $prefix.'show.get', $path)->assertOk()->json('headers.ETag');
        $unrecognized = $draft;
        $unrecognized['definition']['states'][0]['requirements']['groups'][0]['groups'][0]['conditions'][0]['fact'] = 'fixture.unknown';
        $this->write($headers, $prefix.'update.put', $path + ['body' => $unrecognized])->assertUnprocessable();
        $draft['definition']['states'][0]['name'] = 'Ready';
        $updated = $this->write($headers, $prefix.'update.put', $path + ['body' => $draft])->assertOk()
            ->assertJsonPath('body.data.draft_definition.states.0.name', 'Ready')->json();
        $currentETag = $updated['headers']['ETag'];
        $this->assertNotSame($oldETag, $currentETag);

        $publishTool = 'nexum.org.'.$prefix.'publish.post';
        $requester = $this->bind('employee', ['integration.mcp.request']);
        $approver = $this->bind('approver', ['integration.mcp.approve']);
        $provisioner = $this->bind('provisioner', ['integration.mcp.provision']);
        $idArgument = ['request_id' => (string) Str::uuid()];
        $this->invoke($requester, AgentManagementTools::REQUEST_ORGANIZATION, $idArgument + [
            'target_id' => $headers['X-Nexum-Principal'], 'tool_name' => $publishTool, 'operation' => 'grant',
        ])->assertOk();
        $this->invoke($approver, 'nexum.access.approve', $idArgument)->assertForbidden();
        $actor = User::findOrFail($headers['X-Nexum-Expected-User']);
        $actor->givePermissionTo(Permission::findOrCreate('ticket.workflow_publish', 'web'));
        $this->invoke($approver, 'nexum.access.approve', $idArgument)->assertOk();
        $actor->revokePermissionTo('ticket.workflow_publish');
        $this->invoke($provisioner, 'nexum.access.apply', $idArgument)->assertForbidden();
        $actor->givePermissionTo('ticket.workflow_publish');
        $this->invoke($provisioner, 'nexum.access.apply', $idArgument)->assertOk();
        $this->assertContains($publishTool, $this->catalogueToolNames($headers));

        $writeKey = (string) Str::uuid();
        $publish = $path + ['headers' => ['If-Match' => $currentETag], 'idempotency_key' => $writeKey];
        $this->tool($headers, $prefix.'publish.post', $path + ['idempotency_key' => $writeKey])->assertUnprocessable();
        $this->tool($headers, $prefix.'publish.post', $path + ['headers' => ['If-Match' => $oldETag], 'idempotency_key' => $writeKey])->assertStatus(412);
        $this->assertSame(0, TicketWorkflowVersion::where('ticket_workflow_id', $id)->count());

        $committed = $this->tool($headers, $prefix.'publish.post', $publish)->assertOk()
            ->assertJsonPath('status', 201)->assertJsonPath('body.data.definition.states.0.name', 'Ready')->json();
        $this->tool($headers, $prefix.'publish.post', $publish + ['receipt_only' => true])->assertOk()->assertExactJson($committed);
        $this->write($headers, $prefix.'publish.post', $path + ['headers' => ['If-Match' => $currentETag]])->assertStatus(412);
        $this->assertSame(1, TicketWorkflowVersion::where('ticket_workflow_id', $id)->count());
        $actor->revokePermissionTo('ticket.workflow_publish');
        $this->assertNotContains($publishTool, $this->catalogueToolNames($headers));
        $this->tool($headers, $prefix.'publish.post', $publish + ['receipt_only' => true])->assertForbidden();
        $this->assertDatabaseCount('tickets', 0);
        Mail::assertNothingSent();
    }

    private function bind(string $kind, array $permissions, array $abilities = []): array
    {
        $id = (string) Str::uuid();
        $machine = $kind === 'provisioner';
        $actor = User::factory()->create(['status' => $machine ? User::STATUS_DISABLED : User::STATUS_ACTIVE,
            'is_system_actor' => $machine, 'system_actor_key' => $machine ? 'agentkontoret:'.$id : null]);
        foreach ($permissions as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $audience = match ($kind) {
            'approver' => 'approve', 'provisioner' => 'provision', default => 'use',
        };
        $token = $actor->createToken('Fixture agent binding', ['nexum.mcp.'.$audience], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id];
        if ($abilities) {
            $native = $actor->createToken('Fixture native abilities', $abilities, now()->addHour());
            $headers['X-Nexum-Native-Bearer'] = 'Bearer '.$native->plainTextToken;
        }

        return $headers;
    }

    private function grant(array $headers, string $prefix, array $names): void
    {
        $principal = $headers['X-Nexum-Principal'];
        foreach ($names as $name) {
            $tool = 'nexum.org.'.$prefix.$name;
            $request = (string) Str::uuid();
            DB::table('mcp_access_requests')->insert(['id' => $request, 'requester_id' => $principal, 'target_id' => $principal,
                'target_tool' => $tool, 'scope' => 'organization', 'package' => 'native_organization',
                'tools' => json_encode([$tool], JSON_THROW_ON_ERROR), 'operation' => 'grant', 'status' => 'applied', 'expires_at' => now()->addHour()]);
            DB::table('mcp_organization_tool_grants')->insert(['principal_id' => $principal, 'organization_id' => config('agent-access.organization_id'),
                'environment' => 'test', 'user_id' => (int) $headers['X-Nexum-Expected-User'], 'principal_kind' => 'employee',
                'tool' => $tool, 'request_id' => $request, 'expires_at' => now()->addHour()]);
        }
    }

    private function write(array $headers, string $name, array $args): TestResponse
    {
        return $this->tool($headers, $name, $args + ['idempotency_key' => (string) Str::uuid()]);
    }

    private function tool(array $headers, string $name, array $args = []): TestResponse
    {
        return $this->invoke($headers, 'nexum.org.'.$name, $args);
    }

    private function invoke(array $headers, string $tool, array $args): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }

    private function catalogueToolNames(array $headers): array
    {
        Auth::forgetGuards();

        return array_column($this->getJson('/api/v1/agent-access/catalogue', $headers)->assertOk()->json('tools'), 'name');
    }
}
