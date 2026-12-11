<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class McpAdminConnectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_can_save_their_key_once_and_remove_only_their_connection(): void
    {
        $manage = Permission::findOrCreate('integration.api_manage', 'web');
        $owner = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $other = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $owner->givePermissionTo($manage);
        $other->givePermissionTo($manage);
        $secret = $owner->createToken('owner', ['report.read'], now()->addDay())->plainTextToken;
        $save = route('tech.admin.system.integrations.api.mcp.connections.store');
        $this->actingAs($other)->post($save, ['name' => 'Other', 'password' => $secret])->assertForbidden();
        $this->actingAs($owner)->post($save, ['name' => 'Min PSA', 'password' => $secret])->assertRedirect();
        $this->post($save, ['name' => 'Min PSA', 'password' => $secret])->assertRedirect();
        $row = DB::table('mcp_admin_connections')->sole();
        $this->assertNotSame($secret, $row->encrypted_credential);
        $this->assertSame($secret, Crypt::decryptString($row->encrypted_credential));
        $this->withoutVite()->get(route('tech.admin.system.integrations.api.mcp.connections'))->assertOk()->assertSee('Min PSA')->assertDontSee($secret);
        $remove = route('tech.admin.system.integrations.api.mcp.connections.destroy', $row->id);
        $this->actingAs($other)->get(route('tech.admin.system.integrations.api.mcp.connections'))->assertOk()->assertDontSee('Min PSA');
        $this->delete($remove)->assertNotFound();
        $this->actingAs($owner)->delete($remove)->assertRedirect();
        $this->assertDatabaseCount('mcp_admin_connections', 0);
    }

    public function test_missing_management_permission_and_expired_or_revoked_keys_are_rejected(): void
    {
        $user = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $user->givePermissionTo(Permission::findOrCreate('integration.view', 'web'));
        $this->actingAs($user)->get(route('tech.admin.system.integrations.api.mcp.connections'))->assertForbidden();
        $user->givePermissionTo(Permission::findOrCreate('integration.api_manage', 'web'));
        $save = route('tech.admin.system.integrations.api.mcp.connections.store');
        $expired = $user->createToken('expired', ['report.read'], now()->subMinute());
        $this->post($save, ['name' => 'Expired', 'password' => $expired->plainTextToken])->assertForbidden();
        $revoked = $user->createToken('revoked', ['report.read']);
        $revoked->accessToken->delete();
        $this->post($save, ['name' => 'Revoked', 'password' => $revoked->plainTextToken])->assertForbidden();
        $this->assertDatabaseCount('mcp_admin_connections', 0);
    }

    public function test_operator_orders_customer_access_with_their_own_current_employee_binding(): void
    {
        $org = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $manager = Permission::findOrCreate('integration.api_manage', 'web');
        $request = Permission::findOrCreate('integration.mcp.request', 'web');
        $employee->givePermissionTo([$manager, $request]);
        $other = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $other->givePermissionTo([$manager, $request]);
        $targetId = (string) Str::uuid();
        $actorId = (string) Str::uuid();
        $target = User::factory()->create(['status' => User::STATUS_DISABLED,
            'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$targetId]);
        foreach ([[$employee, $actorId, 'employee'], [$target, $targetId, 'agent']] as [$user, $id, $kind]) {
            $token = $user->createToken('test', ['nexum.mcp.use'], now()->addDay());
            DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $user->id, 'kind' => $kind,
                'personal_access_token_id' => $token->accessToken->id, 'department' => 'Support', 'environment' => 'test',
                'organization_id' => $org, 'expires_at' => now()->addDay()]);
            if ($kind === 'employee') {
                $this->actingAs($employee)->post(route('tech.admin.system.integrations.api.mcp.connections.store'),
                    ['name' => 'Support', 'password' => $token->plainTextToken])->assertRedirect();
            }
        }
        $saved = DB::table('mcp_admin_connections')->sole();
        $route = route('tech.admin.system.integrations.api.mcp.connections.customer-access', $saved->id);
        $customer = Client::factory()->create();
        $payload = ['request_id' => (string) Str::uuid(), 'operation' => 'grant', 'tool_name' => 'nexum.clients.notes',
            'target_id' => $targetId, 'client_id' => $customer->id];
        $this->withoutVite()->get(route('tech.admin.system.integrations.api.mcp.connections'))->assertOk()->assertSee('Bestill kundetilgang');
        $this->post($route, $payload)->assertRedirect()->assertSessionHas('mcp_access_request', $payload['request_id']);
        $this->post($route, $payload)->assertRedirect();
        $this->assertDatabaseCount('mcp_access_requests', 1);
        $this->assertDatabaseHas('mcp_access_requests', ['requester_id' => $actorId, 'target_id' => $targetId,
            'target_tool' => $payload['tool_name'], 'client_id' => $customer->id, 'status' => 'requested']);
        $this->assertDatabaseCount('mcp_tool_grants', 0);
        $this->actingAs($other)->post($route, $payload)->assertNotFound();
        $this->actingAs($employee);
        DB::table('mcp_principals')->where('id', $targetId)->update(['department' => 'Other']);
        $this->post($route, $payload)->assertNotFound();
        DB::table('mcp_principals')->where('id', $targetId)->update(['department' => 'Support']);
        $employee->tokens()->whereKey($saved->personal_access_token_id)->update(['expires_at' => now()->subSecond()]);
        $this->post($route, $payload)->assertForbidden();
    }
}
