<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentNativeDataExchangeCatalogTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX = 'nexum.org.data_exchange.sources.index.get';

    private const SHOW = 'nexum.org.data_exchange.sources.show.get';

    private const SOURCES = '/api/v1/data-exchange/sources';

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
    }

    public function test_employee_gets_exact_native_catalogue_and_schema_with_current_source_visibility(): void
    {
        [$employee, $caller, $id] = $this->bind('employee', ['integration.mcp.request', 'data_exchange.view', 'client.view']);
        $nativeToken = $employee->createToken('Synthetic native sources fixture', ['data_exchange.read'])->plainTextToken;
        $headers = $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$nativeToken];
        $client = Client::factory()->create(['name' => 'Synthetic hidden customer', 'billing_email' => 'private-customer@example.test']);
        DB::table('mcp_tool_grants')->insert(['principal_id' => $id, 'client_id' => $client->id, 'tool' => self::INDEX]);
        $this->invoke(self::INDEX, [], $headers)->assertForbidden();
        $this->assertNotContains(self::INDEX, $this->catalogue($headers));

        [, $approver] = $this->bind('approver', ['integration.mcp.approve']);
        [, $provisioner] = $this->bind('provisioner', ['integration.mcp.provision']);
        $this->grant(self::INDEX, $caller, $id, $approver, $provisioner);
        $this->assertContains(self::INDEX, $this->catalogue($headers));
        $this->invoke(self::SHOW, ['path' => ['sourceKey' => 'clients']], $headers)->assertForbidden();
        $this->grant(self::SHOW, $caller, $id, $approver, $provisioner);
        $this->assertContains(self::SHOW, $this->catalogue($headers));

        $this->compare(self::INDEX, self::SOURCES, [], $headers, $nativeToken)->assertOk()
            ->assertJsonCount(1, 'body.data')->assertJsonPath('body.data.0.key', 'clients');
        $this->compare(self::SHOW, self::SOURCES.'/clients', ['path' => ['sourceKey' => 'clients']], $headers, $nativeToken)
            ->assertJsonPath('body.data.module', 'Clients')->assertDontSee('private-customer@example.test');
        $this->compare(self::SHOW, self::SOURCES.'/economy.orders', ['path' => ['sourceKey' => 'economy.orders']], $headers, $nativeToken)
            ->assertNotFound();

        $employee->givePermissionTo(Permission::findOrCreate('economy.view', 'web'));
        $this->compare(self::INDEX, self::SOURCES, [], $headers, $nativeToken)->assertJsonCount(2, 'body.data');
        $this->compare(self::SHOW, self::SOURCES.'/economy.orders', ['path' => ['sourceKey' => 'economy.orders']], $headers, $nativeToken)
            ->assertJsonPath('body.data.key', 'economy.orders')->assertJsonPath('body.data.relations.0.key', 'client');
        $employee->revokePermissionTo('client.view');
        $this->compare(self::SHOW, self::SOURCES.'/clients', ['path' => ['sourceKey' => 'clients']], $headers, $nativeToken)->assertNotFound();
        $this->compare(self::INDEX, self::SOURCES, [], $headers, $nativeToken)
            ->assertJsonCount(1, 'body.data')->assertJsonPath('body.data.0.key', 'economy.orders');
        $employee->revokePermissionTo('data_exchange.view');
        $this->assertNotContains(self::INDEX, $this->catalogue($headers));
        $this->invoke(self::INDEX, [], $headers)->assertForbidden();
    }

    public function test_matching_native_token_and_employee_actor_are_required(): void
    {
        [$agent, $caller, $id] = $this->bind('agent', ['integration.mcp.request', 'data_exchange.view', 'client.view']);
        $agentToken = $agent->createToken('Synthetic machine native fixture', ['data_exchange.read'])->plainTextToken;
        $this->mcp('POST', 'organization-requests', $caller, $this->grantRequest(self::INDEX, $id, (string) Str::uuid()))->assertUnprocessable();
        $agentHeaders = $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$agentToken];
        $this->assertNotContains(self::INDEX, $this->catalogue($agentHeaders));
        $this->invoke(self::INDEX, [], $agentHeaders)->assertForbidden();

        [$employee, $caller, $id] = $this->bind('employee', ['integration.mcp.request', 'data_exchange.view', 'client.view']);
        [, $approver] = $this->bind('approver', ['integration.mcp.approve']);
        [, $provisioner] = $this->bind('provisioner', ['integration.mcp.provision']);
        $this->grant(self::INDEX, $caller, $id, $approver, $provisioner);
        $this->invoke(self::INDEX, [], $caller)->assertForbidden();
        $this->invoke(self::INDEX, [], $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$agentToken])->assertForbidden();
        $wrongAbility = $employee->createToken('Synthetic unscoped fixture', ['tickets.read'])->plainTextToken;
        $wrongHeaders = $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$wrongAbility];
        $this->assertNotContains(self::INDEX, $this->catalogue($wrongHeaders));
        $this->invoke(self::INDEX, [], $wrongHeaders)->assertForbidden();
    }

    private function compare(string $tool, string $path, array $args, array $headers, string $nativeToken): TestResponse
    {
        Auth::forgetGuards();
        $native = $this->getJson($path, ['Authorization' => 'Bearer '.$nativeToken]);
        $direct = $this->invoke($tool, $args, $headers)->assertStatus($native->status())->assertJsonPath('status', $native->status());
        $native->assertExactJson($direct->json('body'));

        return $direct;
    }

    private function grant(string $tool, array $caller, string $target, array $approver, array $provisioner): void
    {
        $requestId = (string) Str::uuid();
        $this->mcp('POST', 'organization-requests', $caller, $this->grantRequest($tool, $target, $requestId))->assertOk();
        $this->mcp('POST', 'requests/'.$requestId.'/approve', $approver)->assertOk();
        $this->mcp('POST', 'requests/'.$requestId.'/apply', $provisioner)->assertOk();
    }

    private function grantRequest(string $tool, string $target, string $requestId): array
    {
        return ['request_id' => $requestId, 'target_id' => $target, 'tool_name' => $tool,
            'operation' => 'grant', 'grant_expires_at' => now()->addMinutes(10)->toRfc3339String()];
    }

    private function bind(string $kind, array $permissions): array
    {
        $id = (string) Str::uuid();
        $machine = in_array($kind, ['agent', 'provisioner'], true);
        $actor = User::factory()->create($machine ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE]);
        foreach ($permissions as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $ability = match ($kind) { 'approver' => 'nexum.mcp.approve', 'provisioner' => 'nexum.mcp.provision', default => 'nexum.mcp.use' };
        $token = $actor->createToken('Synthetic catalogue fixture', [$ability], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'department' => 'data-exchange-test',
            'organization_id' => config('agent-access.organization_id'), 'environment' => 'test',
            'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id], $id];
    }

    private function catalogue(array $headers): array
    {
        return array_column($this->mcp('GET', 'catalogue', $headers)->assertOk()->json('tools'), 'name');
    }

    private function invoke(string $tool, array $args, array $headers): TestResponse
    {
        return $this->mcp('POST', 'tools/'.$tool, $headers, ['arguments' => $args]);
    }

    private function mcp(string $method, string $path, array $headers, array $data = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->json($method, '/api/v1/agent-access/'.$path, $data, $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
