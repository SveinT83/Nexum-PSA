<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Task\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTaskCreateChecklistTest extends TestCase
{
    use RefreshDatabase;

    public function test_granted_machine_creates_a_native_unchecked_checklist_once_for_its_customer(): void
    {
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        $principal = (string) Str::uuid();
        $actor = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $actor->givePermissionTo(Permission::findOrCreate('task.create', 'web'));
        $actor->givePermissionTo(Permission::findOrCreate('task.view', 'web'));
        $token = $actor->createToken('Synthetic Task checklist agent', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $grant = ['principal_id' => $principal, 'client_id' => $client->id];
        DB::table('mcp_tool_grants')->insert([$grant + ['tool' => 'nexum.tasks.create'], $grant + ['tool' => 'nexum.tasks.create_receipt']]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => 'agent', 'X-Nexum-Expected-User' => (string) $actor->id];
        $input = ['client_id' => $client->id, 'title' => 'Synthetic checklist task', 'idempotency_key' => (string) Str::uuid(),
            'checklist_text' => "  Confirm scope\r\n\r\n Validate results  ", 'due_at' => '2026-12-20', 'estimated_minutes' => 45];

        $this->tool('create', array_replace($input, ['client_id' => $other->id]), $headers)->assertForbidden();
        $this->tool('create', array_replace($input, ['checklist_text' => str_repeat('x', 256)]), $headers)->assertUnprocessable();
        foreach ([0, -5, 1.5, 4294967296] as $invalidEstimate) {
            $this->tool('create', array_replace($input, ['estimated_minutes' => $invalidEstimate]), $headers)
                ->assertUnprocessable()->assertJsonValidationErrors('estimated_minutes');
        }
        $this->tool('create', array_replace($input, ['due_at' => '2026-02-30']), $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('due_at');
        $this->assertDatabaseCount('tasks', 0);
        $this->assertDatabaseCount('task_checklist_items', 0);
        $saved = $this->tool('create', $input, $headers)->assertOk()->assertJsonPath('status', 'committed')->json();
        $task = Task::findOrFail($saved['object_id']);
        $this->assertTrue($task->owner->is($client));
        $this->assertSame($client->id, (int) $task->client_id);
        $this->assertSame($actor->id, (int) $task->created_by);
        $this->assertSame('2026-12-20', $task->due_at->toDateString());
        $this->assertSame(45, $task->estimated_minutes);

        $scope = ['client_id' => $client->id, 'task_id' => $task->id];
        $this->tool('checklist', $scope, $headers)->assertForbidden();
        DB::table('mcp_tool_grants')->insert($grant + ['tool' => 'nexum.tasks.checklist', 'object_id' => $task->id]);
        $this->tool('checklist', $scope, $headers)->assertOk()->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.title', 'Confirm scope')->assertJsonPath('items.0.is_checked', false)->assertJsonPath('items.0.sort_order', 10)
            ->assertJsonPath('items.1.title', 'Validate results')->assertJsonPath('items.1.is_checked', false)->assertJsonPath('items.1.sort_order', 20);

        $this->tool('create', $input, $headers)->assertOk()->assertExactJson($saved);
        $this->tool('create', array_replace($input, ['checklist_text' => 'Different checklist']), $headers)->assertConflict();
        $this->tool('create', array_replace($input, ['estimated_minutes' => 60]), $headers)->assertConflict();
        $this->tool('create_receipt', ['client_id' => $client->id, 'idempotency_key' => $input['idempotency_key']], $headers)
            ->assertOk()->assertExactJson($saved);
        $this->assertDatabaseCount('tasks', 1);
        $this->assertDatabaseCount('task_checklist_items', 2);

        $plain = $this->tool('create', ['client_id' => $client->id, 'title' => 'Synthetic task without a checklist',
            'idempotency_key' => (string) Str::uuid()], $headers)->assertOk()->json();
        $this->assertSame(array_keys($saved), array_keys($plain));
        $plainTask = Task::findOrFail($plain['object_id']);
        $this->assertSame(0, $plainTask->checklistItems()->count());
        $this->assertNull($plainTask->due_at);
        $this->assertNull($plainTask->estimated_minutes);
    }

    private function tool(string $name, array $arguments, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/nexum.tasks.'.$name, ['arguments' => $arguments],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
