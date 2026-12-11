<?php

namespace Tests\Feature;

use App\Models\Core\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AgentBootstrapOrderTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/agent-access/bootstrap-orders';

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        if (! Schema::hasTable('vault_installations')) {
            Schema::create('vault_installations', function (Blueprint $table): void {
                $table->uuid('installation_id')->primary();
                $table->timestamp('created_at');
            });
        }
        DB::table('vault_installations')->insert(['installation_id' => (string) Str::uuid7(), 'created_at' => now()]);
    }

    /** @return array<string,string> */
    private function caller(string $kind, string $department): array
    {
        $id = (string) Str::uuid();
        $machine = $kind === 'agent';
        $user = User::factory()->create(['status' => $machine ? User::STATUS_DISABLED : User::STATUS_ACTIVE,
            'is_system_actor' => $machine, 'system_actor_key' => $machine ? 'agentkontoret:'.$id : null]);
        $review = $kind === 'approver';
        $user->givePermissionTo(Permission::findOrCreate($review ? 'integration.mcp.approve' : 'integration.mcp.request', 'web'));
        $token = $user->createToken('bootstrap order QA', [$review ? 'nexum.mcp.approve' : 'nexum.mcp.use'], now()->addDays(2));
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $user->id, 'personal_access_token_id' => $token->accessToken->id,
            'organization_id' => config('agent-access.organization_id'), 'kind' => $kind, 'environment' => 'test', 'department' => $department, 'expires_at' => now()->addDays(2)]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $user->id];
    }

    /** @return array<string,string> */
    private function order(): array
    {
        return ['request_id' => (string) Str::uuid(), 'agent_id' => (string) Str::uuid(),
            'display_name' => 'Service test', 'task_reference' => 'QA-417'];
    }

    public function test_independent_decision_is_bound_to_one_order_and_never_grants_access(): void
    {
        $requester = $this->caller('agent', 'Service');
        $approver = $this->caller('approver', 'Service');
        $other = $this->caller('approver', 'Finance');
        $order = $this->order();
        $path = self::PATH.'/'.$order['request_id'];
        $this->postJson(self::PATH, $order, $requester)->assertOk()->assertJsonPath('decision', null);
        $this->postJson(self::PATH, $order, $requester)->assertOk();
        $this->postJson(self::PATH, ['display_name' => 'Changed'] + $order, $requester)->assertConflict();
        $this->postJson($path.'/approve', [], $requester)->assertForbidden();
        Auth::forgetGuards();
        $this->getJson($path, $other)->assertNotFound();
        $this->postJson($path.'/approve', [], $other)->assertNotFound();
        Auth::forgetGuards();
        $this->postJson($path.'/approve', [], $approver)->assertOk()->assertJsonPath('approver_id', $approver['X-Nexum-Principal']);
        $this->postJson($path.'/approve', [], $approver)->assertOk();
        $this->postJson($path.'/reject', [], $approver)->assertConflict();
        $this->assertDatabaseCount('mcp_agent_bootstrap_orders', 1);
        $this->assertDatabaseMissing('mcp_principals', ['id' => $order['agent_id']]);
        $this->assertDatabaseCount('mcp_tool_grants', 0);
    }

    public function test_management_tools_expose_role_filtered_orders_and_dispatch_the_same_receipt(): void
    {
        $employee = $this->caller('employee', 'Service');
        $approver = $this->caller('approver', 'Service');
        $order = $this->order();
        $tools = '/api/v1/agent-access/tools/nexum.access.';
        $employee['X-Correlation-ID'] = (string) Str::uuid();
        $approver['X-Correlation-ID'] = (string) Str::uuid();
        $names = $this->getJson('/api/v1/agent-access/catalogue', $employee)->assertOk()->json('tools');
        $this->assertContains('nexum.access.request_identity', array_column($names, 'name'));
        $this->assertNotContains('nexum.access.approve_identity', array_column($names, 'name'));
        $receipt = $this->postJson($tools.'request_identity', ['arguments' => $order], $employee)->assertOk()->json();
        $ref = ['arguments' => ['request_id' => $order['request_id']]];
        $this->assertSame($receipt, $this->postJson($tools.'identity_order', $ref, $employee)->assertOk()->json());
        $this->postJson($tools.'approve_identity', $ref, $employee)->assertForbidden();
        Auth::forgetGuards();
        $this->postJson($tools.'reject_identity', $ref, $approver)->assertOk()->assertJsonPath('decision', 'reject');
        $this->postJson($tools.'approve_identity', $ref, $approver)->assertConflict();
        $this->assertDatabaseMissing('mcp_principals', ['id' => $order['agent_id']]);
    }

    public function test_database_preserves_the_approved_subject_and_the_decision(): void
    {
        $requester = $this->caller('employee', 'Service');
        $approver = $this->caller('approver', 'Service');
        $order = $this->order();
        $this->postJson(self::PATH, $order, $requester)->assertOk();
        $row = DB::table('mcp_agent_bootstrap_orders')->where('id', $order['request_id']);
        $this->assertGuardDenied(fn () => (clone $row)->update(['display_name' => 'Another subject']));
        $this->assertGuardDenied(fn () => (clone $row)->update(['decision' => 'approve', 'decided_at' => now(), 'approver_id' => $requester['X-Nexum-Principal']]));
        Auth::forgetGuards();
        $this->postJson(self::PATH.'/'.$order['request_id'].'/approve', [], $approver)->assertOk();
        $this->assertGuardDenied(fn () => (clone $row)->update(['decision' => 'reject']));
        $this->assertGuardDenied(fn () => (clone $row)->delete());
        $this->assertSame('approve', $row->value('decision'));
    }

    private function assertGuardDenied(\Closure $write): void
    {
        try {
            $write();
            $this->fail('Expected the order guard to reject the write.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Agent identity order rejected', $exception->getMessage());
        }
    }

    public function test_scope_expiry_existing_subject_and_missing_installation_fail_closed(): void
    {
        $requester = $this->caller('employee', 'Service');
        $approver = $this->caller('approver', 'Service');
        $order = $this->order();
        $this->postJson(self::PATH, ['department' => 'Finance'] + $order, $requester)->assertUnprocessable();
        $this->postJson(self::PATH, ['agent_id' => $requester['X-Nexum-Principal']] + $order, $requester)->assertForbidden();
        $this->postJson(self::PATH, ['agent_id' => $approver['X-Nexum-Principal']] + $order, $requester)->assertConflict();
        $this->postJson(self::PATH, $order, $requester)->assertOk();
        $this->travel(25)->hours();
        Auth::forgetGuards();
        $this->postJson(self::PATH.'/'.$order['request_id'].'/approve', [], $approver)->assertConflict();
        DB::table('vault_installations')->delete();
        $this->getJson(self::PATH.'/'.$order['request_id'], $approver)->assertServiceUnavailable();
    }
}
