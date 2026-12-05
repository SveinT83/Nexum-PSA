<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Task\Actions\StoreTask;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Ticket\Models\TicketPriority;
use App\Modules\Ticket\Models\TicketQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTaskClassificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_managed_agent_changes_only_explicitly_granted_customer_task_classification(): void
    {
        $id = (string) Str::uuid();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $agent = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id, 'status' => User::STATUS_DISABLED]);
        foreach (['task.view', 'task.update'] as $permission) {
            $agent->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $mcp = $agent->createToken('Task classification MCP fixture', ['nexum.mcp.use'], now()->addHour());
        $native = $agent->createToken('Task classification native fixture', ['tasks.update'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $agent->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $mcp->accessToken->id,
            'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$mcp->plainTextToken, 'X-Nexum-Principal' => $id, 'X-Nexum-Expected-Kind' => 'agent',
            'X-Nexum-Expected-User' => (string) $agent->id];
        $invoke = function (string $name, array $args) use ($headers) {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/nexum.tasks.'.$name, ['arguments' => $args],
                $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
        };

        $employee = User::factory()->create();
        $client = Client::factory()->create();
        $task = app(StoreTask::class)->handle(['title' => 'Keep this task title', 'description' => 'Keep this task description'], $employee, $client);
        $other = app(StoreTask::class)->handle(['title' => 'Other task'], $employee, $client);
        $queue = TicketQueue::query()->create(['name' => 'Classification queue', 'slug' => 'classification-queue', 'is_active' => true]);
        $priority = TicketPriority::query()->create(['name' => 'Classification priority', 'slug' => 'classification-priority', 'level' => 21, 'is_active' => true]);
        $category = Category::query()->create(['name' => 'Classification category', 'slug' => 'classification-category', 'type' => Category::TYPE_TICKET, 'is_active' => true]);
        $retired = Category::query()->create(['name' => 'Retired category', 'slug' => 'retired-category', 'type' => Category::TYPE_TICKET, 'is_active' => false]);

        $this->patchJson(route('api.v1.tasks.update', $task), ['queue_id' => $queue->id], ['Authorization' => 'Bearer '.$native->plainTextToken])->assertForbidden();
        $args = ['client_id' => $client->id, 'task_id' => $task->id];
        $invoke('classification', $args)->assertForbidden();
        foreach (['classification', 'set_classification', 'set_classification_receipt'] as $tool) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $id, 'client_id' => $client->id, 'object_id' => $task->id, 'tool' => 'nexum.tasks.'.$tool]);
        }
        $revision = $invoke('classification', $args)->assertOk()->json('revision');
        $command = $args + ['expected_revision' => $revision, 'idempotency_key' => (string) Str::uuid()];
        $invoke('set_classification', $command)->assertUnprocessable();
        $invoke('set_classification', $command + ['category_id' => $retired->id])->assertNotFound();
        $invoke('set_classification', array_replace($command, ['task_id' => $other->id, 'queue_id' => $queue->id]))->assertForbidden();

        $command += ['queue_id' => $queue->id, 'priority_id' => $priority->id, 'category_id' => $category->id];
        $receipt = $invoke('set_classification', $command)->assertOk()->assertJsonPath('object_id', $task->id)->json();
        $receiptArgs = ['client_id' => $client->id, 'scope_id' => $task->id, 'idempotency_key' => $command['idempotency_key']];
        $invoke('set_classification_receipt', $receiptArgs)->assertOk()->assertExactJson($receipt);
        $invoke('set_classification', array_replace($command, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        $after = $invoke('classification', $args)->assertOk()->assertJsonPath('queue_id', $queue->id)
            ->assertJsonPath('priority_id', $priority->id)->assertJsonPath('category_id', $category->id);
        $task->refresh();
        $this->assertSame('Keep this task title', $task->title);
        $this->assertSame('Keep this task description', $task->description);
        $this->assertSame($agent->id, $task->updated_by);
        $this->assertSame(1, $task->activities()->where('type', 'updated')->where('user_id', $agent->id)->count());

        $invoke('set_classification', $args + ['expected_revision' => $after->json('revision'), 'idempotency_key' => (string) Str::uuid(), 'queue_id' => null])->assertOk();
        $this->assertNull($task->refresh()->queue_id);
        $this->assertSame($category->id, $task->category_id);
        $task->forceFill(['owner_type' => $employee->getMorphClass(), 'owner_id' => $employee->id])->save();
        $invoke('classification', $args)->assertNotFound();
        $invoke('set_classification_receipt', $receiptArgs)->assertNotFound();
    }
}
