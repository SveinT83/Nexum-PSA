<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Clients\ClientUser;
use App\Models\Core\User;
use App\Models\Tech\Work\Assets\Asset;
use App\Modules\WorkContext\Actions\ResolveWorkContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentAssetAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_asset_context_and_lookups_require_matching_agent_grants(): void
    {
        $organization = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $agent = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $agent->givePermissionTo(Permission::findOrCreate('asset.view', 'web'));
        $token = $agent->createToken('asset access fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $agent->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent',
            'X-Nexum-Expected-User' => (string) $agent->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $name, array $arguments) => $this->postJson('/api/v1/agent-access/tools/nexum.assets.'.$name, ['arguments' => $arguments], $headers);

        $client = Client::factory()->create();
        $foreign = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id, 'name' => 'Factory test site']);
        $nextSite = ClientSite::factory()->create(['client_id' => $client->id, 'name' => 'Factory test second site']);
        $foreignSite = ClientSite::factory()->create(['client_id' => $foreign->id, 'name' => 'Factory test foreign site']);
        $owner = ClientUser::factory()->create(['client_site_id' => $site->id, 'name' => 'Factory test owner']);
        ClientUser::factory()->create(['client_site_id' => $foreignSite->id, 'name' => 'Factory test foreign owner']);
        $context = app(ResolveWorkContext::class)->fromClientId($client->id);
        $assetFields = ['client_id' => $client->id, 'work_context_id' => $context->id, 'name' => 'Asset fixture', 'type' => 'server', 'status' => 'online'];
        $asset = Asset::create($assetFields + ['site_id' => $site->id, 'user_id' => $owner->id]);
        $otherAsset = Asset::create($assetFields + ['site_id' => $nextSite->id]);
        $brokenAsset = Asset::create($assetFields + ['site_id' => $foreignSite->id]);
        $scope = ['client_id' => $client->id];
        $contextInput = $scope + ['record_id' => $asset->id];
        $call('context', $contextInput)->assertForbidden();

        $grants = DB::table('mcp_tool_grants');
        foreach (['context' => $asset->id, 'site_options' => 0, 'owner_options' => 0] as $name => $object) {
            $grants->insert(['principal_id' => $principal, 'client_id' => $client->id, 'tool' => 'nexum.assets.'.$name, 'object_id' => $object]);
        }
        $call('context', $contextInput)->assertOk()->assertJsonPath('asset_id', $asset->id)
            ->assertJsonPath('client_id', $client->id)->assertJsonPath('site_id', $site->id)->assertJsonPath('type', 'server')
            ->assertJsonPath('status', 'online')->assertJsonMissingPath('provider_execution_enabled');
        $call('context', $scope + ['record_id' => $otherAsset->id])->assertForbidden();
        $grants->where(['principal_id' => $principal, 'client_id' => $client->id, 'tool' => 'nexum.assets.context'])->update(['object_id' => 0]);
        $call('context', $scope + ['record_id' => $brokenAsset->id])->assertNotFound();
        $call('context', ['client_id' => $foreign->id, 'record_id' => $asset->id])->assertForbidden();

        $firstPage = $call('site_options', $scope + ['q' => 'Factory test', 'limit' => 1])->assertOk()->assertJsonCount(1, 'items');
        $firstPage->assertJsonPath('items.0.id', $site->id)->assertJsonPath('next_after', $site->id);
        $call('site_options', $scope + ['q' => 'Factory test', 'limit' => 1, 'after' => $site->id])->assertOk()
            ->assertExactJson(['items' => [['id' => $nextSite->id, 'name' => $nextSite->name]], 'next_after' => null]);
        $call('owner_options', $scope + ['q' => 'Factory test'])->assertOk()
            ->assertExactJson(['items' => [['id' => $owner->id, 'name' => $owner->name]], 'next_after' => null]);
        $call('owner_options', ['client_id' => $foreign->id, 'q' => 'Factory test'])->assertForbidden();
    }
}
