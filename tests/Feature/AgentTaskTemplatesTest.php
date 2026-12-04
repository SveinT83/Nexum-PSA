<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Task\Actions\RunDueTaskTemplateSchedules;
use App\Modules\Task\Models\Task;
use App\Modules\Task\Models\TaskRecurringTemplate;
use App\Modules\Task\Models\TaskTemplateGroup;
use App\Modules\Task\Models\TaskTemplateRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTaskTemplatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_direct_agent_reads_scoped_templates_and_applies_them_as_its_own_identity(): void
    {
        $org = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        [$agent, $principal, $headers] = $this->identity($org, 'agent', ['task.create', 'task.view', 'client.view']);
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $client = Client::factory()->create(['active' => true]);
        $other = Client::factory()->create(['active' => true]);
        $template = TaskTemplateGroup::create(['name' => 'Customer checklist', 'is_active' => true]);
        $mainItem = $template->allItems()->create(['title' => 'Review {client}', 'sort_order' => 10]);
        $nextItem = $template->allItems()->create(['title' => 'Finish review', 'parent_id' => $mainItem->id, 'sort_order' => 20]);
        $unbound = TaskTemplateGroup::create(['name' => 'Unbound checklist', 'is_active' => true]);
        $mixed = TaskTemplateGroup::create(['name' => 'Shared checklist', 'is_active' => true]);
        $this->schedule($template, $client, $employee);
        $this->schedule($mixed, $client, $employee);
        $this->schedule($mixed, $other, $employee);
        $this->grant($principal, $client->id, 'targets');
        $this->grant($principal, $client->id, 'list');
        $customer = ['client_id' => $client->id];
        $this->tool('targets', $customer, $headers)->assertOk()->assertJsonPath('data.id', $client->id);
        $this->tool('list', $customer, $headers)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $template->id);

        foreach ([$template, $unbound, $mixed] as $candidate) {
            $this->grant($principal, $client->id, 'get', $candidate->id);
        }
        $this->tool('get', $customer + ['template_id' => $unbound->id], $headers)->assertNotFound();
        $this->tool('get', $customer + ['template_id' => $mixed->id], $headers)->assertNotFound();
        $target = $customer + ['template_id' => $template->id];
        $this->tool('get', $target, $headers)->assertOk()->assertJsonPath('data.name', 'Customer checklist');
        foreach (['preview', 'items', 'item', 'apply', 'runs'] as $name) {
            $this->grant($principal, $client->id, $name, $template->id);
        }
        $this->tool('items', $target + ['limit' => 1], $headers)->assertOk()->assertJsonPath('items.0.id', $mainItem->id)->assertJsonPath('next_after', $mainItem->id);
        $this->tool('item', $target + ['template_item_id' => $nextItem->id], $headers)->assertOk()->assertJsonPath('data.parent_id', $mainItem->id);
        $preview = $this->tool('preview', $target, $headers)->assertOk()->assertJsonPath('data.will_create_task_count', 2)->json('data');
        $request = $target + ['expected_template_snapshot' => $preview['expected_template_snapshot'], 'idempotency_key' => (string) Str::uuid()];
        $this->tool('apply', $request + ['owner_id' => $other->id], $headers)->assertUnprocessable();
        $run = $this->tool('apply', $request, $headers)->assertOk()->assertJsonPath('data.requested_by', $agent->id)
            ->assertJsonPath('data.actor_id', $agent->id)->assertJsonPath('data.client_id', $client->id)
            ->assertJsonPath('data.task_count', 2)->json('data');
        $this->tool('apply', $request, $headers)->assertOk()->assertJsonPath('data.id', $run['id']);
        $this->assertDatabaseCount('tasks', 2);
        $this->assertDatabaseHas('tasks', ['task_template_run_id' => $run['id'], 'created_by' => $agent->id,
            'client_id' => $client->id, 'work_context_id' => $run['work_context_id']]);

        $otherRun = TaskTemplateRun::create(['template_group_id' => $template->id, 'owner_type' => $client->getMorphClass(), 'owner_id' => $client->id,
            'actor_id' => $employee->id, 'trigger_type' => 'manual', 'status' => 'completed', 'idempotency_key' => 'other-direct-task-fixture',
            'template_name' => $template->name]);
        $this->tool('runs', $target, $headers)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $run['id']);
        $this->grant($principal, $client->id, 'run', $otherRun->id);
        $this->tool('run', $target + ['template_run_id' => $otherRun->id], $headers)->assertNotFound();
        $this->grant($principal, $client->id, 'run', $run['id']);
        $this->grant($principal, $client->id, 'run_tasks', $run['id']);
        $runTarget = $target + ['template_run_id' => $run['id']];
        $this->tool('run', $runTarget, $headers)->assertOk()->assertJsonPath('data.id', $run['id'])->assertJsonMissingPath('data.metadata');
        $this->tool('run_tasks', $runTarget, $headers)->assertForbidden();
        $task = Task::where('task_template_run_id', $run['id'])->orderBy('id')->firstOrFail();
        $this->grant($principal, $client->id, 'nexum.tasks.get', $task->id);
        $this->tool('run_tasks', $runTarget, $headers)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $task->id);
        $this->grant($principal, $other->id, 'run', $run['id']);
        $this->tool('run', array_replace($runTarget, ['client_id' => $other->id]), $headers)->assertNotFound();

        $stale = array_replace($request, ['expected_template_snapshot' => str_repeat('0', 64), 'idempotency_key' => (string) Str::uuid()]);
        $this->tool('apply', $stale, $headers)->assertUnprocessable();
        $this->assertDatabaseHas('task_template_runs', ['actor_id' => $agent->id, 'owner_id' => $client->id, 'status' => 'failed']);
        $this->tool('apply', $stale, $headers)->assertConflict();
        $this->assertDatabaseCount('tasks', 2);
    }

    public function test_schedule_runs_keep_a_distinct_configured_creator_and_live_scope(): void
    {
        $org = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        [$employee, $principal, $headers] = $this->identity($org, 'employee', ['task.manage_templates']);
        [, $agentPrincipal, $agentHeaders] = $this->identity($org, 'agent', ['task.manage_templates']);
        $creator = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $client = Client::factory()->create(['active' => true]);
        $other = Client::factory()->create(['active' => true]);
        $template = TaskTemplateGroup::create(['name' => 'Recurring customer checklist', 'is_active' => true]);
        $template->allItems()->create(['title' => 'Scheduled check']);
        $schedule = $this->schedule($template, $client, $creator);
        $foreign = $this->schedule($template, $other, $creator);
        $customer = ['client_id' => $client->id, 'template_id' => $template->id];
        $target = $customer + ['template_schedule_id' => $schedule->id];
        foreach (['schedule', 'schedule_run_preview', 'schedule_runs', 'run_schedule'] as $name) {
            $this->grant($principal, $client->id, $name, $schedule->id);
        }
        $this->grant($principal, $client->id, 'schedules', $template->id);
        $this->grant($principal, $client->id, 'schedule', $foreign->id);
        $this->grant($agentPrincipal, $client->id, 'schedule_run_preview', $schedule->id);
        $this->grant($agentPrincipal, $client->id, 'run_schedule', $schedule->id);
        $this->tool('schedules', $customer, $headers)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $schedule->id);
        $this->tool('schedule', $customer + ['template_schedule_id' => $foreign->id], $headers)->assertNotFound();
        $this->tool('schedule', $target, $headers)->assertOk()->assertJsonPath('data.created_by', $creator->id);
        $preview = $this->tool('schedule_run_preview', $target, $agentHeaders)->assertOk()
            ->assertJsonPath('data.configured_creator_id', $creator->id)->assertJsonPath('data.will_create_task_count', 1)->json('data');
        $run = $target + ['expected_template_snapshot' => $preview['expected_template_snapshot'],
            'expected_schedule_snapshot' => $preview['expected_schedule_snapshot'], 'idempotency_key' => (string) Str::uuid()];
        $this->tool('run_schedule', $run, $agentHeaders)->assertForbidden();
        $completed = $this->tool('run_schedule', $run, $headers)->assertOk()->assertJsonPath('data.actor_id', $creator->id)
            ->assertJsonPath('data.requested_by', $employee->id)->assertJsonPath('data.client_id', $client->id)->json('data');
        $this->tool('run_schedule', $run, $headers)->assertOk()->assertJsonPath('data.id', $completed['id']);
        $this->tool('schedule_runs', $target, $headers)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $completed['id']);
        $this->assertDatabaseHas('tasks', ['task_template_run_id' => $completed['id'], 'created_by' => $creator->id]);
        $schedule->update(['owner_id' => $other->id]);
        $this->tool('run_schedule', $run, $headers)->assertNotFound();
        $this->assertDatabaseCount('tasks', 1);
    }

    public function test_customer_schedule_configuration_requires_exact_grants_and_preserves_the_original_creator(): void
    {
        $org = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        [$creator, $principal, $headers] = $this->identity($org, 'employee', ['task.manage_templates']);
        [, $otherPrincipal, $otherHeaders] = $this->identity($org, 'employee', ['task.manage_templates']);
        $client = Client::factory()->create(['active' => true]);
        $other = Client::factory()->create(['active' => true]);
        $template = TaskTemplateGroup::create(['name' => 'Customer-owned schedule fixture', 'is_active' => true]);
        $template->allItems()->create(['title' => 'Recurring task']);
        $this->schedule($template, $client, $creator);
        $customer = ['client_id' => $client->id, 'template_id' => $template->id];
        $this->grant($principal, $client->id, 'get', $template->id);
        $templateSnapshot = $this->tool('get', $customer, $headers)->assertOk()->json('data.expected_template_snapshot');
        $next = now()->addDays(15)->startOfMinute()->toIso8601String();
        $config = ['schedule_name' => 'New customer run', 'interval' => 'weekly', 'timezone' => 'Europe/Oslo', 'next_run_at' => $next, 'due_offset_minutes' => 120];
        $create = $customer + $config + ['expected_template_snapshot' => $templateSnapshot, 'idempotency_key' => (string) Str::uuid()];
        $this->grant($principal, $client->id, 'create_schedule');
        $this->tool('create_schedule', $create, $headers)->assertForbidden();
        $this->grant($principal, $client->id, 'create_schedule', $template->id);
        $this->grant($principal, $client->id, 'create_schedule_receipt', $template->id);
        $this->tool('create_schedule', $create + ['owner_id' => $other->id], $headers)->assertUnprocessable();
        $result = $this->tool('create_schedule', $create, $headers)->assertOk()->assertJsonPath('data.created_by', $creator->id)
            ->assertJsonPath('data.owner_id', $client->id)->assertJsonPath('data.is_active', true)->json();
        $this->tool('create_schedule', $create, $headers)->assertOk()->assertExactJson($result);
        $this->tool('create_schedule_receipt', ['client_id' => $client->id, 'scope_id' => $template->id,
            'idempotency_key' => $create['idempotency_key']], $headers)->assertOk()->assertExactJson($result);
        $schedule = TaskRecurringTemplate::findOrFail($result['object_id']);
        $schedule->update(['assigned_to' => $creator->id]);
        $target = $customer + ['template_schedule_id' => $schedule->id];
        foreach (['schedule_run_preview', 'update_schedule', 'set_schedule_active', 'delete_schedule', 'delete_schedule_receipt'] as $name) {
            $this->grant($principal, $client->id, $name, $schedule->id);
        }
        $this->grant($otherPrincipal, $client->id, 'update_schedule', $schedule->id);
        $snapshot = fn () => $this->tool('schedule_run_preview', $target, $headers)->assertOk()->json('data.expected_schedule_snapshot');
        $old = $snapshot();
        $change = $target + array_replace($config, ['interval' => 'monthly', 'due_offset_minutes' => null])
            + ['expected_schedule_snapshot' => $old, 'idempotency_key' => (string) Str::uuid()];
        $this->tool('update_schedule', $change, $otherHeaders)->assertForbidden();
        $this->tool('update_schedule', $change, $headers)->assertOk()->assertJsonPath('data.interval', 'monthly')
            ->assertJsonPath('data.created_by', $creator->id)->assertJsonPath('data.owner_id', $client->id)
            ->assertJsonPath('data.assigned_to', $creator->id)->assertJsonPath('data.due_offset_minutes', null);
        $this->tool('update_schedule', array_replace($change, ['idempotency_key' => (string) Str::uuid()]), $headers)->assertConflict();
        $disabled = $target + ['is_active' => false, 'expected_schedule_snapshot' => $snapshot(), 'idempotency_key' => (string) Str::uuid()];
        $this->tool('set_schedule_active', $disabled, $headers)->assertOk()->assertJsonPath('data.is_active', false);
        $enable = $target + ['is_active' => true, 'expected_schedule_snapshot' => $snapshot(), 'idempotency_key' => (string) Str::uuid()];
        $template->update(['is_active' => false]);
        $this->tool('set_schedule_active', $enable, $headers)->assertConflict();
        $template->update(['is_active' => true]);
        $this->tool('set_schedule_active', $enable, $headers)->assertOk()->assertJsonPath('data.is_active', true);

        $schedule->update(['next_run_at' => now()->subMinute()]);
        $creator->update(['status' => User::STATUS_DISABLED]);
        $this->assertSame(['completed' => 0, 'failed' => 1], app(RunDueTaskTemplateSchedules::class)->handle());
        $this->assertDatabaseCount('tasks', 0);
        $creator->update(['status' => User::STATUS_ACTIVE]);
        $history = TaskTemplateRun::create(['template_group_id' => $template->id, 'actor_id' => $creator->id,
            'owner_type' => $client->getMorphClass(), 'owner_id' => $client->id, 'trigger_type' => 'schedule', 'source_type' => 'task_recurring_template',
            'source_id' => $schedule->id, 'template_name' => $template->name, 'idempotency_key' => 'config-schedule-fixture-history', 'status' => 'completed']);
        $delete = $target + ['confirm_delete' => true, 'expected_schedule_snapshot' => $snapshot(), 'idempotency_key' => (string) Str::uuid()];
        $this->tool('delete_schedule', array_replace($delete, ['confirm_delete' => false]), $headers)->assertUnprocessable();
        $receipt = $this->tool('delete_schedule', $delete, $headers)->assertOk()->assertJsonPath('data.deleted', true)->json();
        $this->tool('delete_schedule', $delete, $headers)->assertOk()->assertExactJson($receipt);
        $this->tool('delete_schedule_receipt', ['client_id' => $client->id, 'scope_id' => $schedule->id,
            'idempotency_key' => $delete['idempotency_key']], $headers)->assertOk()->assertExactJson($receipt);
        $this->assertDatabaseMissing('task_recurring_templates', ['id' => $schedule->id]);
        $this->assertDatabaseHas('task_template_runs', ['id' => $history->id, 'source_id' => $schedule->id]);
    }

    private function identity(string $org, string $kind, array $permissions): array
    {
        $principal = (string) Str::uuid();
        $user = $kind === 'agent' ? User::factory()->create(['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal])
            : User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $user->createToken('Task templates direct fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $user->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => $org, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return [$user, $principal, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $user->id, 'X-Correlation-ID' => (string) Str::uuid()]];
    }

    private function schedule(TaskTemplateGroup $template, Client $client, User $creator): TaskRecurringTemplate
    {
        return $template->recurringTemplates()->create(['name' => 'Fixture recurring schedule', 'owner_type' => $client->getMorphClass(), 'owner_id' => $client->id,
            'created_by' => $creator->id, 'interval' => 'weekly', 'timezone' => 'Europe/Oslo', 'next_run_at' => now()->addWeek(), 'is_active' => true]);
    }

    private function grant(string $principal, int $client, string $tool, int $object = 0): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client, 'object_id' => $object,
            'tool' => str_starts_with($tool, 'nexum.') ? $tool : 'nexum.task_templates.'.$tool]);
    }

    private function tool(string $name, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/nexum.task_templates.'.$name, ['arguments' => $args], $headers);
    }
}
