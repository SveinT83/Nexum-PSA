<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Core\User;
use App\Models\Tech\Work\Assets\Asset;
use App\Modules\Integration\Support\AgentManualAssets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AgentManualAssetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_asset_writes_preserve_ownership_revision_and_native_defaults(): void
    {
        $org = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach (['asset.view', 'asset.create', 'asset.update'] as $permission) {
            $employee->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $employee->createToken('asset staff fixture', ['nexum.mcp.use'], now()->addHour());
        $api = $employee->createToken('native guide fixture', ['assets.read'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'kind' => 'employee', 'user_id' => $employee->id,
            'organization_id' => $org, 'environment' => 'test', 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'employee',
            'X-Nexum-Expected-User' => (string) $employee->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $customer = Client::factory()->create();
        $other = Client::factory()->create();
        $localSite = ClientSite::factory()->create(['client_id' => $customer->id]);
        $foreignSite = ClientSite::factory()->create(['client_id' => $other->id]);
        $target = ['client_id' => $customer->id];
        $call = function ($name, $args) use ($headers) {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/'.$name, ['arguments' => $args], $headers);
        };
        $key = (string) Str::uuid();
        $create = $target + ['name' => 'Test machine', 'location_id' => $localSite->id, 'idempotency_key' => $key];
        $call(AgentManualAssets::CREATE, $create)->assertForbidden();
        $grant = fn ($name, $object = 0) => DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'tool' => $name, 'client_id' => $customer->id, 'object_id' => $object]);
        $grant(AgentManualAssets::CREATE);
        $grant(AgentManualAssets::CREATE.'_receipt');
        $grant(AgentManualAssets::GUIDE);
        Auth::forgetGuards();
        $guide = $this->getJson('/api/v1/assets/docs', ['Authorization' => 'Bearer '.$api->plainTextToken])->assertOk()->json();
        $call(AgentManualAssets::GUIDE, $target)->assertOk()->assertExactJson($guide);
        $call(AgentManualAssets::CREATE, array_replace($create, ['client_id' => $other->id]))->assertForbidden();
        $call(AgentManualAssets::CREATE, array_replace($create, ['location_id' => $foreignSite->id]))->assertUnprocessable();
        $receipt = $call(AgentManualAssets::CREATE, $create)->assertOk()->assertJsonPath('data.site_id', $localSite->id)->json();
        $call(AgentManualAssets::CREATE, $create)->assertExactJson($receipt);
        $id = $receipt['object_id'];
        $grant(AgentManualAssets::FIELDS, $id);
        $grant(AgentManualAssets::UPDATE, $id);
        $grant(AgentManualAssets::UPDATE.'_receipt', $id);
        $fields = $call(AgentManualAssets::FIELDS, $target + ['asset_id' => $id])->assertOk()->json();
        $update = $target + ['asset_id' => $id, 'expected_revision' => $fields['revision'], 'model' => 'Manual example', 'idempotency_key' => (string) Str::uuid()];
        $updated = $call(AgentManualAssets::UPDATE, $update)->assertOk()->assertJsonPath('data.model', 'Manual example')->assertJsonPath('data.site_id', $localSite->id)->json();
        $call(AgentManualAssets::UPDATE, $update + ['metadata' => ['changed' => true]])->assertUnprocessable();
        $call(AgentManualAssets::UPDATE, $update)->assertExactJson($updated);
        $call(AgentManualAssets::UPDATE, array_replace($update, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        $lookup = $target + ['scope_id' => $id, 'idempotency_key' => $update['idempotency_key']];
        $call(AgentManualAssets::UPDATE.'_receipt', $lookup)->assertExactJson($updated);
        Asset::whereKey($id)->update(['client_id' => $other->id]);
        $call(AgentManualAssets::UPDATE.'_receipt', $lookup)->assertNotFound();
        $call(AgentManualAssets::CREATE, $create)->assertNotFound();
    }
}
