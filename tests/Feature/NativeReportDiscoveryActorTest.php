<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Clients\Reports\ClientTimeReportDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class NativeReportDiscoveryActorTest extends TestCase
{
    use RefreshDatabase;

    public function test_native_discovery_accepts_its_own_scoped_managed_principal_and_filters_by_current_rights(): void
    {
        $actor = User::factory()->create(['status' => User::STATUS_DISABLED, 'is_system_actor' => true,
            'system_actor_key' => 'agentkontoret:'.Str::uuid()]);
        $actor->givePermissionTo(Permission::findOrCreate('report.view', 'web'));
        $native = $actor->createToken('Synthetic report discovery actor', ['report.read'])->plainTextToken;
        $otherScope = $actor->createToken('Synthetic unrelated scope', ['tasks.read'])->plainTextToken;
        Auth::forgetGuards();
        $this->getJson('/api/v1/reports?domain=Ticket', ['Authorization' => 'Bearer '.$native])->assertOk()
            ->assertJsonPath('data.0.key', 'ticket.sla');
        Auth::forgetGuards();
        $this->getJson('/api/v1/reports/ticket.sla', ['Authorization' => 'Bearer '.$native])->assertOk()
            ->assertJsonPath('data.key', 'ticket.sla');
        Auth::forgetGuards();
        $this->getJson('/api/v1/reports/ticket.sla', ['Authorization' => 'Bearer '.$otherScope])->assertForbidden();
        $actor->revokePermissionTo('report.view');
        Auth::forgetGuards();
        $this->getJson('/api/v1/reports/ticket.sla', ['Authorization' => 'Bearer '.$native])->assertNotFound();
    }

    public function test_direct_managed_actor_only_discovers_reports_with_own_customer_tool_grants_and_current_native_rights(): void
    {
        $principal = (string) Str::uuid();
        $organization = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $actor = User::factory()->create(['status' => User::STATUS_DISABLED, 'is_system_actor' => true,
            'system_actor_key' => 'agentkontoret:'.$principal]);
        $actor->givePermissionTo(array_map(static fn (string $right) => Permission::findOrCreate($right, 'web'), ClientTimeReportDefinition::PERMISSIONS));
        $native = $actor->createToken('Synthetic scoped report token', ['report.read'])->plainTextToken;
        $mcp = $actor->createToken('Synthetic report discovery MCP identity', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $organization, 'department' => 'verification', 'personal_access_token_id' => $mcp->accessToken->id,
            'expires_at' => now()->addHour()]);
        $customer = Client::factory()->create();
        $other = Client::factory()->create();
        $headers = ['Authorization' => 'Bearer '.$mcp->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent',
            'X-Nexum-Expected-User' => (string) $actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $listed = 'nexum.reports.customer_definitions';
        $single = 'nexum.reports.customer_definition';
        $request = function (string $tool, array $args = []) use ($headers, $customer): TestResponse {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args + ['client_id' => $customer->id]], $headers);
        };
        $grant = static fn (string $tool) => DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $customer->id,
            'department' => 'verification', 'tool' => $tool, 'object_id' => 0]);
        $catalogue = function () use ($headers): TestResponse {
            Auth::forgetGuards();

            return $this->getJson('/api/v1/agent-access/catalogue', $headers)->assertOk();
        };

        $catalogue()->assertDontSee($listed)->assertDontSee($single);
        $request($listed)->assertForbidden();
        $grant($listed);
        $request($single, ['report_key' => 'client.time'])->assertForbidden();
        $grant($single);
        $catalogue()->assertSee($listed)->assertSee($single);
        Auth::forgetGuards();
        $nativeReport = $this->getJson('/api/v1/reports/client.time', ['Authorization' => 'Bearer '.$native])->assertOk()
            ->assertJsonPath('data.key', 'client.time')->json('data');
        $request($listed, ['q' => 'time consumption', 'domain' => 'Client'])->assertOk()->assertJsonPath('client_id', $customer->id)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.key', 'client.time');
        $request($listed, ['domain' => 'Ticket'])->assertOk()->assertJsonCount(0, 'data');
        $request($listed, ['q' => 'not in the registry'])->assertOk()->assertJsonCount(0, 'data');
        $request($single, ['report_key' => 'client.time'])->assertOk()->assertJsonPath('data.api_endpoints', $nativeReport['api_endpoints']);
        $request($single, ['report_key' => 'ticket.sla'])->assertNotFound();
        $request($listed, ['client_id' => $other->id])->assertForbidden();
        $request($single, ['client_id' => $other->id, 'report_key' => 'client.time'])->assertForbidden();
        $actor->revokePermissionTo('commercial.timebank.view');
        $request($listed)->assertOk()->assertJsonCount(0, 'data');
        $request($single, ['report_key' => 'client.time'])->assertNotFound();
        $actor->revokePermissionTo('client.view');
        $catalogue()->assertDontSee($listed)->assertDontSee($single);
        $request($listed)->assertForbidden();
    }
}
