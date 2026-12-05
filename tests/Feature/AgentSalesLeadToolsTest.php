<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentSalesLeadToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_granted_lead_classification_and_start_use_the_native_sales_workflow(): void
    {
        Queue::fake();
        $principal = (string) Str::uuid();
        $org = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $agent = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $permission = Permission::findOrCreate('sales.lead_manage', 'web');
        $agent->givePermissionTo($permission);
        $token = $agent->createToken('direct lead fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $agent->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $org, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent',
            'X-Nexum-Expected-User' => (string) $agent->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $name, array $args) => $this->postJson('/api/v1/agent-access/tools/nexum.leads.'.$name, ['arguments' => $args], $headers);

        $category = Category::create(['name' => 'Fixture Sales category', 'type' => 'sales_lead', 'is_active' => true]);
        $second = Category::create(['name' => 'Fixture Sales region', 'type' => 'industry', 'is_active' => true]);
        $ticketType = Category::create(['name' => 'Fixture Sales ticket', 'type' => 'ticket', 'is_active' => true]);
        Category::create(['name' => 'Fixture Sales inactive', 'type' => 'sales', 'is_active' => false]);
        $client = Client::factory()->create(['sales_category_id' => $category->id, 'lead_temperature' => 2, 'website' => 'https://lead.example',
            'billing_email' => 'billing@example.com', 'notes' => 'Internal fixture details']);
        $ungranted = Client::factory()->create();
        $contractClient = Client::factory()->create();
        Contracts::query()->create(['client_id' => $contractClient->id, 'description' => 'Approved fixture contract', 'start_date' => today()->toDateString(),
            'approval_status' => 'approved', 'created_by' => $agent->id]);
        $tag = Tag::create(['name' => 'Existing fixture tag', 'active' => true]);
        $client->tags()->attach($tag, ['module' => 'clients']);
        $owner = User::factory()->create(['name' => 'Fixture owner active', 'status' => User::STATUS_ACTIVE]);
        User::factory()->create(['name' => 'Fixture owner disabled', 'status' => User::STATUS_DISABLED]);
        $system = User::factory()->create(['name' => 'Fixture owner system', 'status' => User::STATUS_ACTIVE, 'is_system_actor' => true, 'system_actor_key' => 'lead-system']);

        $target = ['client_id' => $client->id];
        $call('context', $target)->assertForbidden();
        foreach (['context', 'category_options', 'owner_options', 'classify', 'classify_receipt', 'start', 'start_receipt'] as $name) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id, 'tool' => 'nexum.leads.'.$name]);
        }
        DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $contractClient->id, 'tool' => 'nexum.leads.context']);
        $call('context', ['client_id' => $ungranted->id])->assertForbidden();
        $call('context', ['client_id' => $contractClient->id])->assertNotFound();
        $context = fn () => $call('context', $target)->assertOk()->assertJsonMissingPath('billing_email')->assertJsonMissingPath('notes')->json();
        $before = $context();
        $this->assertSame('new_lead', $before['initial_status']);
        $this->assertArrayHasKey('project', $before['types']);
        $call('category_options', $target + ['q' => 'Fixture Sales', 'limit' => 1])->assertOk()
            ->assertJsonPath('items.0.id', $category->id)->assertJsonPath('next_after', $category->id);
        $call('category_options', $target + ['q' => 'Fixture Sales', 'after' => $category->id])->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $second->id)->assertJsonPath('next_after', null);
        $call('owner_options', $target + ['q' => 'Fixture owner'])->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $owner->id)->assertJsonMissingPath('items.0.email');

        $classification = $target + ['expected_revision' => $before['revision'], 'idempotency_key' => (string) Str::uuid()];
        $call('classify', $classification)->assertUnprocessable();
        $call('classify', $classification + ['tag_names' => ['Unexpected tag']])->assertUnprocessable();
        $call('classify', $classification + ['sales_category_id' => $ticketType->id])->assertUnprocessable();
        $call('classify', $classification + ['website' => 'ftp://lead.example'])->assertUnprocessable();
        $receipt = $call('classify', $classification + ['lead_temperature' => 4])->assertOk()->assertJsonPath('object_id', $client->id)->json();
        $call('classify', $classification + ['lead_temperature' => 4])->assertOk()->assertExactJson($receipt);
        $call('classify', $classification + ['lead_temperature' => 5])->assertConflict();
        $call('classify_receipt', $target + ['idempotency_key' => $classification['idempotency_key']])->assertOk()->assertExactJson($receipt);
        $this->assertSame('https://lead.example', $client->refresh()->website);
        $this->assertSame($category->id, $client->sales_category_id);
        $this->assertSame('clients', $client->tags()->firstOrFail()->pivot->module);
        $call('classify', array_replace($classification, ['idempotency_key' => (string) Str::uuid()]) + ['sales_category_id' => null])->assertConflict();
        $call('classify', $target + ['expected_revision' => $context()['revision'], 'idempotency_key' => (string) Str::uuid(),
            'sales_category_id' => null, 'website' => null])->assertOk();
        $this->assertNull($client->refresh()->sales_category_id);
        $this->assertNull($client->website);
        $this->assertSame(4, $client->lead_temperature);

        $start = $target + ['expected_revision' => $context()['revision'], 'idempotency_key' => (string) Str::uuid(), 'type' => 'project',
            'title' => 'Fixture opportunity', 'owner_id' => $owner->id, 'user_count_estimate' => 0, 'expected_close_date' => '2026-12-31'];
        $call('start', array_replace($start, ['owner_id' => $system->id]))->assertUnprocessable();
        $call('start', $start + ['status' => 'won'])->assertUnprocessable();
        $call('start', $start + ['next_follow_up_at' => '2026-12-25'])->assertUnprocessable();
        $started = $call('start', $start)->assertOk()->json();
        $call('start', $start)->assertOk()->assertExactJson($started);
        $call('start_receipt', $target + ['idempotency_key' => $start['idempotency_key']])->assertOk()->assertExactJson($started);
        $this->assertDatabaseCount('sales_opportunities', 1);
        $this->assertDatabaseHas('sales_opportunities', ['id' => $started['object_id'], 'client_id' => $client->id, 'owner_id' => $owner->id,
            'status' => 'new_lead', 'type' => 'project', 'user_count_estimate' => 0, 'created_by' => $agent->id, 'follow_up_calendar_event_id' => null]);
        $this->assertDatabaseHas('sales_activities', ['opportunity_id' => $started['object_id'], 'actor_id' => $agent->id, 'type' => 'system']);
        $this->assertDatabaseCount('sales_delivery_attempts', 0);
        Queue::assertNothingPushed();

        $agent->revokePermissionTo($permission);
        $call('context', $target)->assertForbidden();
        $call('start_receipt', $target + ['idempotency_key' => $start['idempotency_key']])->assertForbidden();
    }
}
