<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Sales\Actions\StoreSalesOpportunity;
use App\Modules\Sales\Models\SalesActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentSalesOpportunityToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_activity_and_read_marks_stay_within_the_granted_opportunity(): void
    {
        Queue::fake();
        $principal = (string) Str::uuid();
        $org = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $agent = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $agent->givePermissionTo(Permission::findOrCreate('sales.view', 'web'));
        $token = $agent->createToken('direct sales activity fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $agent->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $org, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent',
            'X-Nexum-Expected-User' => (string) $agent->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $name, array $args) => $this->postJson('/api/v1/agent-access/tools/nexum.opportunities.'.$name, ['arguments' => $args], $headers);

        $client = Client::factory()->create();
        $foreign = Client::factory()->create();
        $owner = User::factory()->create();
        $store = app(StoreSalesOpportunity::class);
        $opportunity = $store->handle(['client_id' => $client->id, 'title' => 'Current opportunity'], $owner);
        $other = $store->handle(['client_id' => $client->id, 'title' => 'Different opportunity'], $owner);
        $data = ['actor_id' => $owner->id, 'type' => 'email_in', 'direction' => 'inbound', 'body' => 'Fixture activity', 'is_unread' => true];
        $first = SalesActivity::create($data + ['opportunity_id' => $opportunity->id]);
        $second = SalesActivity::create($data + ['opportunity_id' => $opportunity->id]);
        $elsewhere = SalesActivity::create($data + ['opportunity_id' => $other->id]);
        $opportunity->update(['is_unread' => true]);
        $target = ['client_id' => $client->id, 'opportunity_id' => $opportunity->id];
        $call('context', $target)->assertForbidden();
        foreach (['context', 'add_activity', 'add_activity_receipt', 'mark_activity_read', 'mark_activity_read_receipt', 'mark_read', 'mark_read_receipt'] as $name) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id, 'tool' => 'nexum.opportunities.'.$name, 'object_id' => $opportunity->id]);
        }
        $call('context', array_replace($target, ['client_id' => $foreign->id]))->assertForbidden();
        $read = fn () => $call('context', $target)->assertOk()->json();
        $context = $read();
        $this->assertTrue($context['is_unread']);
        $note = $target + ['type' => 'internal_note', 'subject' => 'Fixture', 'body' => 'Internal only', 'expected_revision' => $context['revision'], 'idempotency_key' => (string) Str::uuid()];
        $call('add_activity', array_replace($note, ['type' => 'email_out']))->assertUnprocessable();
        $call('add_activity', $note + ['notify_user_id' => $owner->id])->assertUnprocessable();
        $recorded = $call('add_activity', $note)->assertOk()->json();
        $call('add_activity', $note)->assertExactJson($recorded);
        $this->assertDatabaseHas('sales_activities', ['id' => $recorded['object_id'], 'type' => 'internal_note', 'actor_id' => $agent->id]);
        $this->assertDatabaseCount('sales_delivery_attempts', 0);
        Queue::assertNothingPushed();

        $markOne = $target + ['activity_id' => $first->id, 'expected_revision' => $read()['revision'], 'idempotency_key' => (string) Str::uuid()];
        $call('mark_activity_read', array_replace($markOne, ['activity_id' => $elsewhere->id]))->assertNotFound();
        $marked = $call('mark_activity_read', $markOne)->assertOk()->assertJsonPath('object_id', $first->id)->json();
        $call('mark_activity_read_receipt', ['client_id' => $client->id, 'scope_id' => $opportunity->id, 'idempotency_key' => $markOne['idempotency_key']])->assertExactJson($marked);
        $this->assertFalse($first->refresh()->is_unread);
        $this->assertTrue($second->refresh()->is_unread);
        $this->assertTrue($read()['is_unread']);

        $markAll = $target + ['expected_revision' => $read()['revision'], 'idempotency_key' => (string) Str::uuid()];
        $call('mark_read', $markAll)->assertOk();
        $this->assertFalse($second->refresh()->is_unread);
        $this->assertTrue($elsewhere->refresh()->is_unread);
        $this->assertFalse($read()['is_unread']);
    }
}
