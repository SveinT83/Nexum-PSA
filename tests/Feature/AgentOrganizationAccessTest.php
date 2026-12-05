<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Integration\Support\AgentManagementTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentOrganizationAccessTest extends TestCase
{
    use RefreshDatabase;

    private const CONTEXT = 'nexum.org.commercial.services.context.get';

    private const NATIVE_PERMISSION = 'commercial.service_manage';

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
    }

    public function test_organization_access_requires_exact_assignment_separate_approval_and_current_identity_authority(): void
    {
        $requester = $this->bind('agent', ['integration.mcp.request']);
        $approver = $this->bind('approver', ['integration.mcp.approve']);
        $provisioner = $this->bind('provisioner', ['integration.mcp.provision']);
        $employee = $this->bind('employee', [self::NATIVE_PERMISSION]);
        $actor = User::findOrFail($employee['X-Nexum-Expected-User']);
        $native = $actor->createToken('Native commercial fixture', ['commercial.read'], now()->addHour());
        $authenticated = $employee + ['X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken];
        $customer = Client::factory()->create();
        DB::table('mcp_tool_grants')->insert(['principal_id' => $employee['X-Nexum-Principal'], 'tool' => self::CONTEXT,
            'client_id' => $customer->id, 'department' => 'fixtures', 'object_id' => 0]);

        $this->invokeTool(self::CONTEXT, [], $authenticated)->assertForbidden();
        $this->assertNotContains(self::CONTEXT, array_column($this->catalogue($authenticated)->assertOk()->json('tools'), 'name'));
        $expires = now()->addMinutes(15)->toRfc3339String();
        $request = $this->proposal($employee) + ['grant_expires_at' => $expires];
        $key = ['request_id' => $request['request_id']];
        $this->invokeTool(AgentManagementTools::REQUEST_ORGANIZATION, $request + ['client_id' => $customer->id], $requester)->assertUnprocessable();
        $this->invokeTool(AgentManagementTools::REQUEST_ORGANIZATION, array_replace($request, ['tool_name' => 'nexum.tickets.get']), $requester)->assertUnprocessable();
        $this->invokeTool('nexum.access.request', array_diff_key($request, ['grant_expires_at' => true]) + [
            'package' => 'native_organization', 'client_id' => $customer->id,
        ], $requester)->assertUnprocessable();
        $this->invokeTool(AgentManagementTools::REQUEST_ORGANIZATION, $request, $requester)->assertOk()
            ->assertJsonPath('scope', 'organization')->assertJsonPath('client_id', null)->assertJsonPath('tools', [self::CONTEXT]);
        $this->invokeTool(AgentManagementTools::REQUEST_ORGANIZATION, $request, $requester)->assertOk()->assertJsonPath('id', $request['request_id']);
        $this->invokeTool(AgentManagementTools::REQUEST_ORGANIZATION, array_replace($request, ['grant_expires_at' => now()->addMinutes(25)->toRfc3339String()]), $requester)
            ->assertConflict();
        $this->invokeTool('nexum.access.approve', $key, $requester)->assertForbidden();
        $this->invokeTool('nexum.access.apply', $key, $provisioner)->assertConflict();
        $this->invokeTool('nexum.access.approve', $key, $approver)->assertOk()->assertJsonPath('status', 'approved');
        $this->invokeTool('nexum.access.apply', $key, $approver)->assertForbidden();

        $actor->revokePermissionTo(self::NATIVE_PERMISSION);
        $this->invokeTool('nexum.access.apply', $key, $provisioner)->assertForbidden();
        $actor->givePermissionTo(self::NATIVE_PERMISSION);
        $this->invokeTool('nexum.access.apply', $key, $provisioner)->assertOk()->assertJsonPath('status', 'applied')
            ->assertJsonPath('executor_id', $provisioner['X-Nexum-Principal']);
        $this->invokeTool('nexum.access.apply', $key, $provisioner)->assertOk()->assertJsonPath('status', 'applied');
        $this->assertDatabaseCount('mcp_organization_tool_grants', 1);
        $this->assertDatabaseCount('mcp_tool_grants', 1);
        $assigned = $this->invokeTool(AgentManagementTools::ORGANIZATION_ASSIGNMENTS, ['target_id' => $employee['X-Nexum-Principal']], $provisioner)
            ->assertOk()->assertJsonPath('items.0.tool', self::CONTEXT)->assertJsonMissingPath('items.0.client_id');
        $this->assertSame($request['request_id'], $assigned->json('items.0.request_id'));
        $this->invokeTool(AgentManagementTools::ORGANIZATION_ASSIGNMENTS, ['target_id' => $employee['X-Nexum-Principal']], $employee)->assertForbidden();

        $listed = collect($this->catalogue($authenticated)->assertOk()->json('tools'))->firstWhere('name', self::CONTEXT);
        $this->assertSame('organization', $listed['scope']);
        $this->assertSame([], $listed['inputSchema']['required']);
        $this->invokeTool(self::CONTEXT, [], $authenticated)->assertOk();
        $this->invokeTool(self::CONTEXT, ['client_id' => $customer->id], $authenticated)->assertUnprocessable();
        $this->invokeTool(self::CONTEXT, [], $employee)->assertForbidden();
        $this->invokeTool(self::CONTEXT, [], array_replace($authenticated, ['X-Nexum-Expected-User' => $requester['X-Nexum-Expected-User']]))->assertForbidden();
        $otherActor = User::findOrFail($requester['X-Nexum-Expected-User']);
        $foreignToken = $otherActor->createToken('Other native fixture', ['commercial.read'], now()->addHour());
        $this->invokeTool(self::CONTEXT, [], array_replace($authenticated, ['X-Nexum-Native-Bearer' => 'Bearer '.$foreignToken->plainTextToken]))->assertForbidden();

        $actor->revokePermissionTo(self::NATIVE_PERMISSION);
        $this->invokeTool(self::CONTEXT, [], $authenticated)->assertForbidden();
        DB::table('mcp_organization_tool_grants')->where('principal_id', $employee['X-Nexum-Principal'])
            ->update(['department' => 'prior-department']);
        $revoke = $this->proposal($employee, 'revoke');
        $this->invokeTool(AgentManagementTools::REQUEST_ORGANIZATION, $revoke, $requester)->assertOk();
        $revokeKey = ['request_id' => $revoke['request_id']];
        $this->invokeTool('nexum.access.approve', $revokeKey, $approver)->assertOk();
        $this->invokeTool('nexum.access.apply', $revokeKey, $provisioner)->assertOk();
        $actor->givePermissionTo(self::NATIVE_PERMISSION);
        $this->invokeTool(self::CONTEXT, [], $authenticated)->assertForbidden();
        $this->assertDatabaseCount('mcp_organization_tool_grants', 0);
        $this->assertDatabaseCount('mcp_tool_grants', 1);
    }

    public function test_organization_grants_expire_and_cannot_cross_environment_organization_or_subject(): void
    {
        $requester = $this->bind('agent', ['integration.mcp.request']);
        $approver = $this->bind('approver', ['integration.mcp.approve']);
        $provisioner = $this->bind('provisioner', ['integration.mcp.provision']);
        $employee = $this->bind('employee', [self::NATIVE_PERMISSION]);
        $otherEnvironment = $this->bind('employee', [self::NATIVE_PERMISSION], ['environment' => 'development']);
        $otherOrganization = $this->bind('employee', [self::NATIVE_PERMISSION], ['organization_id' => (string) Str::uuid()]);
        $actor = User::findOrFail($employee['X-Nexum-Expected-User']);
        $native = $actor->createToken('Native commercial fixture', ['commercial.read'], now()->addHour());
        $authenticated = $employee + ['X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken];

        foreach ([$otherEnvironment, $otherOrganization] as $foreign) {
            $this->invokeTool(AgentManagementTools::REQUEST_ORGANIZATION, $this->proposal($foreign), $requester)->assertNotFound();
        }
        $this->invokeTool(AgentManagementTools::REQUEST_ORGANIZATION, $this->proposal($employee) + ['grant_expires_at' => now()->addHours(2)->toRfc3339String()], $requester)
            ->assertUnprocessable();
        $proposal = $this->proposal($employee) + ['grant_expires_at' => now()->addMinutes(2)->toRfc3339String()];
        $key = ['request_id' => $proposal['request_id']];
        Auth::forgetGuards();
        $this->postJson('/api/v1/agent-access/organization-requests', $proposal, $requester)->assertOk()->assertJsonPath('scope', 'organization');
        $this->invokeTool('nexum.access.approve', $key, $approver)->assertOk();
        $this->invokeTool('nexum.access.apply', $key, $provisioner)->assertOk();
        $this->invokeTool(self::CONTEXT, [], $authenticated)->assertOk();

        $grant = DB::table('mcp_organization_tool_grants')->where('principal_id', $employee['X-Nexum-Principal']);
        foreach (['organization_id' => (string) Str::uuid(), 'environment' => 'development',
            'user_id' => $otherOrganization['X-Nexum-Expected-User'], 'principal_kind' => 'agent', 'department' => 'other'] as $field => $wrong) {
            $original = $grant->value($field);
            $grant->update([$field => $wrong]);
            $this->invokeTool(self::CONTEXT, [], $authenticated)->assertForbidden();
            $grant->update([$field => $original]);
        }

        $this->travel(3)->minutes();
        $this->invokeTool(self::CONTEXT, [], $authenticated)->assertForbidden();
        $this->assertNotContains(self::CONTEXT, array_column($this->catalogue($authenticated)->assertOk()->json('tools'), 'name'));
        $this->invokeTool(AgentManagementTools::ORGANIZATION_ASSIGNMENTS, ['target_id' => $employee['X-Nexum-Principal']], $provisioner)
            ->assertOk()->assertJsonCount(0, 'items');
    }

    private function proposal(array $target, string $operation = 'grant'): array
    {
        return ['request_id' => (string) Str::uuid(), 'target_id' => $target['X-Nexum-Principal'], 'tool_name' => self::CONTEXT, 'operation' => $operation];
    }

    private function bind(string $kind, array $permissions, array $context = []): array
    {
        $id = (string) Str::uuid();
        $machine = in_array($kind, ['agent', 'provisioner'], true);
        $actor = User::factory()->create(['status' => $machine ? User::STATUS_DISABLED : User::STATUS_ACTIVE,
            'is_system_actor' => $machine, 'system_actor_key' => $machine ? 'agentkontoret:'.$id : null]);
        foreach ($permissions as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $audience = match ($kind) {
            'approver' => 'approve', 'provisioner' => 'provision', default => 'use',
        };
        $token = $actor->createToken('Agent access binding fixture', ['nexum.mcp.'.$audience], now()->addHour());
        $binding = $context + ['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'department' => 'fixtures', 'expires_at' => now()->addHour()];
        DB::table('mcp_principals')->insert($binding);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id];
    }

    private function invokeTool(string $tool, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }

    private function catalogue(array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->getJson('/api/v1/agent-access/catalogue', $headers);
    }
}
