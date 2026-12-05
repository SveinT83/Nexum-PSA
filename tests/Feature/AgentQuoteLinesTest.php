<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Sales\Actions\EnsureSalesQuoteDraft;
use App\Modules\Sales\Actions\StoreSalesOpportunity;
use App\Modules\Sales\Support\SalesRevision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentQuoteLinesTest extends TestCase
{
    use RefreshDatabase;

    public function test_current_draft_line_writes_are_scoped_versioned_and_replayable(): void
    {
        $principal = (string) Str::uuid();
        $organization = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $agent = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $agent->givePermissionTo(Permission::findOrCreate('sales.quote_manage', 'web'));
        $token = $agent->createToken('direct quote line fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $agent->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent',
            'X-Nexum-Expected-User' => (string) $agent->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $name, array $args) => $this->postJson('/api/v1/agent-access/tools/nexum.quotes.'.$name, ['arguments' => $args], $headers);

        $client = Client::factory()->create();
        $foreign = Client::factory()->create();
        $owner = User::factory()->create();
        $store = app(StoreSalesOpportunity::class);
        $drafts = app(EnsureSalesQuoteDraft::class);
        $opportunity = $store->handle(['client_id' => $client->id, 'title' => 'Line fixture'], $owner);
        $other = $store->handle(['client_id' => $client->id, 'title' => 'Separate opportunity fixture'], $owner);
        $version = $drafts->handle($opportunity, $owner);
        $secondVersion = $drafts->handle($other, $owner);
        $target = ['client_id' => $client->id, 'opportunity_id' => $opportunity->id, 'version_id' => $version->id];
        $price = ['section' => 'implementation', 'downstream_type' => 'implementation', 'name' => 'Manual work', 'quantity' => 2.5,
            'unit_price_ex_vat' => 500, 'discount_type' => 'amount', 'vat_rate' => 25, 'billing_cadence' => 'monthly'];
        $add = $target + $price + ['expected_revision' => SalesRevision::of($version), 'idempotency_key' => (string) Str::uuid()];
        $call('add_line', $add)->assertForbidden();
        foreach (['add_line', 'update_line', 'delete_line'] as $name) {
            foreach ([$name, $name.'_receipt'] as $tool) {
                DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id, 'tool' => 'nexum.quotes.'.$tool, 'object_id' => 0]);
            }
        }

        $call('add_line', array_replace($add, ['client_id' => $foreign->id]))->assertForbidden();
        $call('add_line', array_replace($add, ['version_id' => $secondVersion->id]))->assertNotFound();
        $call('add_line', array_replace($add, ['quantity' => 0]))->assertUnprocessable();
        $added = $call('add_line', $add)->assertOk()->assertJsonPath('status', 'committed')->json();
        $call('add_line', $add)->assertExactJson($added);
        $call('add_line', array_replace($add, ['quantity' => 4]))->assertConflict();
        $line = $version->lines()->sole();
        $this->assertSame($line->id, $added['object_id']);
        $this->assertSame('custom', $line->source_type);
        $call('add_line_receipt', ['client_id' => $client->id, 'scope_id' => $opportunity->id, 'idempotency_key' => $add['idempotency_key']])->assertExactJson($added);

        $update = $target + array_replace($price, ['name' => 'Adjusted manual work']) + ['line_id' => $line->id,
            'expected_revision' => $add['expected_revision'], 'idempotency_key' => (string) Str::uuid()];
        unset($update['billing_cadence']);
        $call('update_line', $update)->assertConflict();
        $update['expected_revision'] = SalesRevision::of($version);
        $call('update_line', array_replace($update, ['opportunity_id' => $other->id, 'version_id' => $secondVersion->id,
            'expected_revision' => SalesRevision::of($secondVersion)]))->assertNotFound();
        $changed = $call('update_line', $update)->assertOk()->assertJsonPath('object_id', $line->id)->json();
        $call('update_line', $update)->assertExactJson($changed);
        $this->assertSame('Adjusted manual work', $line->refresh()->name);
        $this->assertSame('monthly', $line->billing_cadence);

        $delete = $target + ['line_id' => $line->id, 'expected_revision' => SalesRevision::of($version), 'idempotency_key' => (string) Str::uuid()];
        $deleted = $call('delete_line', $delete)->assertOk()->assertJsonPath('object_id', $line->id)->json();
        $call('delete_line', $delete)->assertExactJson($deleted);
        $call('delete_line_receipt', ['client_id' => $client->id, 'scope_id' => $opportunity->id, 'idempotency_key' => $delete['idempotency_key']])->assertExactJson($deleted);
        $this->assertCount(0, $version->lines()->get());
        $this->assertDatabaseCount('mcp_operation_receipts', 3);
    }
}
