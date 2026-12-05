<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Integration\Support\AgentSalesQuotes;
use App\Modules\Sales\Actions\StoreSalesOpportunity;
use App\Modules\Sales\Models\SalesQuoteVersion;
use App\Modules\Sales\Support\SalesRevision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentSalesQuotesTest extends TestCase
{
    use RefreshDatabase;

    public function test_machine_manages_only_granted_opportunity_and_can_reconcile_writes(): void
    {
        $org = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $owner = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $owner->assignRole(\Spatie\Permission\Models\Role::findOrCreate('Tech', 'web'));
        $actor = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        foreach (['sales.view', 'sales.quote_manage'] as $name) {
            $actor->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $token = $actor->createToken('quote fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => 'agent',
            'environment' => 'test', 'organization_id' => $org, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Expected-User' => (string) $actor->id,
            'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent', 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $tool, array $args) => $this->postJson('/api/v1/agent-access/tools/nexum.quotes.'.$tool, ['arguments' => $args], $headers);
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        $sale = app(StoreSalesOpportunity::class)->handle(['client_id' => $client->id, 'title' => 'Scoped sale'], $owner);
        $otherSale = app(StoreSalesOpportunity::class)->handle(['client_id' => $client->id, 'title' => 'Second sale'], $owner);
        $scope = ['client_id' => $client->id, 'opportunity_id' => $sale->id];
        $call('versions', $scope)->assertForbidden();
        $commandNames = array_keys(AgentSalesQuotes::commands());
        foreach ([...array_keys(AgentSalesQuotes::reads()), ...$commandNames, ...array_map(fn ($n) => $n.'_receipt', $commandNames)] as $tool) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id, 'object_id' => $sale->id, 'tool' => $tool]);
        }
        $call('versions', ['client_id' => $other->id, 'opportunity_id' => $sale->id])->assertForbidden();
        $call('versions', ['client_id' => $client->id, 'opportunity_id' => $otherSale->id])->assertForbidden();
        $draft = $scope + ['expected_revision' => SalesRevision::of($sale), 'idempotency_key' => (string) Str::uuid()];
        $receipt = $call('draft', $draft)->assertOk()->assertJsonPath('status', 'committed')->json();
        $versionId = $receipt['object_id'];
        $this->assertEquals($actor->id, SalesQuoteVersion::findOrFail($versionId)->created_by);
        $call('draft', $draft)->assertOk()->assertJsonPath('receipt_id', $receipt['receipt_id']);
        $call('draft_receipt', ['client_id' => $client->id, 'scope_id' => $sale->id, 'idempotency_key' => $draft['idempotency_key']])
            ->assertOk()->assertJsonPath('receipt_id', $receipt['receipt_id']);
        $target = $scope + ['version_id' => $versionId];
        $call('opportunity_quotes', $scope)->assertOk()->assertJsonPath('items.0.current_version_id', $versionId);
        $call('versions', $scope)->assertOk()->assertJsonPath('items.0.id', $versionId);
        $version = $call('version', $target)->assertOk()->assertJsonMissingPath('data.secure_token')->json('data');
        $edit = $target + ['title' => 'Revised scope', 'scope_text' => 'Reviewed scope', 'expected_revision' => $version['revision'], 'idempotency_key' => (string) Str::uuid()];
        $call('update_details', $edit)->assertOk();
        $call('update_details', array_replace($edit, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        $call('customer_preview', $target)->assertOk()->assertJsonPath('data.title', 'Revised scope')
            ->assertJsonPath('data.scope_text', 'Reviewed scope')->assertJsonMissingPath('data.margin_amount')->assertJsonMissingPath('data.secure_token');
        $call('acceptance', $target)->assertOk()->assertJsonPath('data', null);
        $call('conversion_plans', $target)->assertOk()->assertJsonCount(0, 'data');
        $record = SalesQuoteVersion::findOrFail($versionId);
        $snapshot = $record->acceptanceSnapshot()->create([
            'accepted_at' => now(), 'accepted_by_name' => 'Fixture customer', 'accepted_by_email' => 'fixture@example.test',
            'selected_line_ids' => [], 'selected_lines' => [], 'totals' => [], 'customer_identity' => [], 'public_text_snapshot' => [],
        ]);
        $record->conversionPlans()->create(['acceptance_snapshot_id' => $snapshot->id, 'target_domain' => 'task', 'target_type' => 'task',
            'idempotency_key' => (string) Str::uuid(), 'accepted_line_snapshot' => []]);
        $owner->givePermissionTo(Permission::findOrCreate('sales.view', 'web'));
        $nativeToken = $owner->createToken('native sales fixture', ['sales.quotes.read'], now()->addHour());
        $nativeHeaders = ['Authorization' => 'Bearer '.$nativeToken->plainTextToken];
        $path = '/api/v1/sales/opportunities/'.$sale->opportunity_key.'/quote/versions/'.$versionId;
        foreach (['version' => '', 'customer_preview' => '/customer-preview', 'acceptance' => '/acceptance', 'conversion_plans' => '/conversion-plans'] as $name => $suffix) {
            app('auth')->forgetGuards();
            $nativeResponse = $this->getJson($path.$suffix, $nativeHeaders);
            $this->assertSame(200, $nativeResponse->status(), (string) $nativeResponse->json('message'));
            $native = $nativeResponse->json('data');
            app('auth')->forgetGuards();
            $this->assertSame($native, $call($name, $target)->assertOk()->json('data'));
        }
        $foreign = app(\App\Modules\Sales\Actions\EnsureSalesQuoteDraft::class)->handle($otherSale, $owner);
        $call('customer_preview', $scope + ['version_id' => $foreign->id])->assertNotFound();
        $revision = fn () => SalesRevision::of(SalesQuoteVersion::findOrFail($versionId));
        $call('request_approval', $target + ['expected_revision' => $revision(), 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $call('revise', $target + ['expected_revision' => $revision(), 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $sale->update(['status' => 'negotiation']);
        SalesQuoteVersion::findOrFail($versionId)->update(['status' => 'sent']);
        $newId = $call('revise', $target + ['expected_revision' => $revision(), 'idempotency_key' => (string) Str::uuid()])->assertOk()->json('object_id');
        $this->assertNotEquals($newId, $versionId);
        $this->assertEquals($newId, $sale->fresh()->current_quote_version_id);
        $call('update_details', array_replace($edit, ['expected_revision' => $revision(), 'idempotency_key' => (string) Str::uuid()]))->assertConflict();
    }
}
