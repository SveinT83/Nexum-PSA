<?php

namespace Tests\Feature;

use App\Models\Core\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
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
}
