<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Clients\ClientUser;
use App\Models\Core\User;
use App\Modules\Sales\Actions\StoreSalesOpportunity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentSalesStakeholderTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_active_contacts_of_the_granted_opportunity_customer_can_be_saved(): void
    {
        Queue::fake();
        $principal = (string) Str::uuid();
        $org = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $agent = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $agent->givePermissionTo(Permission::findOrCreate('sales.view', 'web'));
        $token = $agent->createToken('direct stakeholder fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $agent->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $org, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent',
            'X-Nexum-Expected-User' => (string) $agent->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $name, array $args) => $this->postJson('/api/v1/agent-access/tools/nexum.opportunities.'.$name, ['arguments' => $args], $headers);

        $client = Client::factory()->create();
        $foreign = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $foreignSite = ClientSite::factory()->create(['client_id' => $foreign->id]);
        $first = ClientUser::factory()->create(['client_site_id' => $site->id, 'active' => true, 'name' => 'Fixture buyer one']);
        $second = ClientUser::factory()->create(['client_site_id' => $site->id, 'active' => true, 'name' => 'Fixture buyer two']);
        $inactive = ClientUser::factory()->create(['client_site_id' => $site->id, 'active' => false, 'name' => 'Fixture buyer inactive']);
        $outside = ClientUser::factory()->create(['client_site_id' => $foreignSite->id, 'active' => true, 'name' => 'Fixture buyer outside']);
        $store = app(StoreSalesOpportunity::class);
        $opportunity = $store->handle(['client_id' => $client->id, 'title' => 'Granted opportunity'], $agent);
        $other = $store->handle(['client_id' => $client->id, 'title' => 'Other opportunity'], $agent);
        $target = ['client_id' => $client->id, 'opportunity_id' => $opportunity->id];

        $call('stakeholders', $target)->assertForbidden();
        foreach (['stakeholders', 'stakeholder_contact_options', 'save_stakeholder', 'save_stakeholder_receipt'] as $name) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id, 'tool' => 'nexum.opportunities.'.$name, 'object_id' => $opportunity->id]);
        }
        $call('stakeholders', array_replace($target, ['opportunity_id' => $other->id]))->assertForbidden();
        $call('stakeholder_contact_options', $target + ['q' => 'Fixture buyer', 'limit' => 1])->assertOk()
            ->assertJsonPath('items.0.id', $first->id)->assertJsonMissingPath('items.0.email')->assertJsonPath('next_after', $first->id);
        $call('stakeholder_contact_options', $target + ['q' => 'Fixture buyer', 'after' => $first->id])->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $second->id)->assertJsonPath('next_after', null);
        $list = fn () => $call('stakeholders', $target)->assertOk()->json();
        $save = fn (int $contact) => $target + ['expected_revision' => $list()['revision'], 'idempotency_key' => (string) Str::uuid(),
            'client_user_id' => $contact, 'role' => 'Buyer'];

        $call('save_stakeholder', $save($inactive->id))->assertNotFound();
        $call('save_stakeholder', $save($outside->id))->assertNotFound();
        $command = $save($first->id) + ['is_primary' => true, 'notes' => 'Confirmed decision maker'];
        $receipt = $call('save_stakeholder', $command)->assertOk()->assertJsonPath('object_id', $opportunity->id)->json();
        $call('save_stakeholder', $command)->assertOk()->assertExactJson($receipt);
        $call('save_stakeholder_receipt', ['client_id' => $client->id, 'scope_id' => $opportunity->id, 'idempotency_key' => $command['idempotency_key']])
            ->assertOk()->assertExactJson($receipt);
        $call('save_stakeholder', array_replace($command, ['client_user_id' => $second->id, 'idempotency_key' => (string) Str::uuid()]))->assertConflict();
        $call('save_stakeholder', $save($first->id) + ['is_primary' => false])->assertUnprocessable();
        $call('save_stakeholder', array_replace($save($first->id), ['role' => 'Sponsor']))->assertOk();
        $firstRecord = $list()['items'][0];
        $this->assertSame('Confirmed decision maker', $firstRecord['notes']);
        $this->assertTrue($firstRecord['is_primary']);

        $call('save_stakeholder', $save($second->id) + ['is_primary' => true])->assertOk();
        $this->assertSame($second->id, $opportunity->refresh()->primary_contact_id);
        $call('save_stakeholder', $save($first->id) + ['notes' => null])->assertOk();
        $after = $list()['items'];
        $this->assertCount(2, $after);
        $this->assertNull($after[0]['notes']);
        $this->assertFalse($after[0]['is_primary']);
        $this->assertTrue($after[1]['is_primary']);
        $this->assertDatabaseCount('sales_delivery_attempts', 0);
        Queue::assertNothingPushed();
    }
}
