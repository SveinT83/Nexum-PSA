<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Integration\Models\CloudFactory\Operation;
use App\Modules\Integration\Models\CloudFactory\Subscription;
use App\Modules\Integration\Services\CloudFactory\CloudFactoryIntegration;
use App\Modules\Integration\Support\AgentLicenceRecords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentLicenceRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_machine_can_read_only_its_customers_licence_state_and_page_by_uuid(): void
    {
        Http::fake();
        $org = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $actor = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $actor->givePermissionTo(Permission::findOrCreate('client.view', 'web'));
        $token = $actor->createToken('licence fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $org, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Expected-User' => (string) $actor->id,
            'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent', 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $tool, array $args) => $this->postJson('/api/v1/agent-access/tools/nexum.licenses.'.$tool, ['arguments' => $args], $headers);
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        $scope = ['client_id' => $client->id];
        $call('list', $scope)->assertForbidden();
        foreach (array_keys(AgentLicenceRecords::definitions()) as $name) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id, 'tool' => $name]);
        }
        $call('context', $scope)->assertOk()->assertJsonPath('provider_configured', false)->assertJsonCount(0, 'items');
        $integration = app(CloudFactoryIntegration::class)->getOrCreate();
        $sub = fn (int $customer) => Subscription::create(['client_id' => $customer, 'integration_id' => $integration->id,
            'provider_family' => 'microsoft', 'external_subscription_id' => (string) Str::uuid(), 'status' => 'active', 'name' => 'Test subscription']);
        $one = $sub($client->id);
        $two = $sub($client->id);
        $another = $sub($other->id);
        $createOperation = fn (int $customer, Subscription $target) => Operation::create(['client_id' => $customer, 'integration_id' => $integration->id,
            'subscription_id' => $target->id, 'action' => 'quantity', 'status' => 'pending', 'fingerprint' => hash('sha256', (string) Str::uuid()), 'idempotency_key' => (string) Str::uuid()]);
        $op = $createOperation($client->id, $one);
        $foreignOp = $createOperation($other->id, $another);
        $badLink = $createOperation($client->id, $another);
        $first = $call('list', $scope + ['limit' => 1])->assertOk()->assertJsonMissingPath('items.0.provider_payload')->json();
        $last = $call('list', $scope + ['limit' => 1, 'after' => $first['next_after']])->assertOk()->assertJsonPath('next_after', null)->json();
        $this->assertEqualsCanonicalizing([$one->id, $two->id], [$first['items'][0]['id'], $last['items'][0]['id']]);
        $call('list', ['client_id' => $other->id])->assertForbidden();
        $call('operations', $scope)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $op->id);
        $call('operation', $scope + ['operation_id' => $op->id])->assertOk()->assertJsonPath('reconciliation_required', true)->assertJsonMissingPath('response_payload');
        $call('operation', $scope + ['operation_id' => $foreignOp->id])->assertNotFound();
        $call('operation', $scope + ['operation_id' => $badLink->id])->assertNotFound();
        Http::assertNothingSent();
    }
}
