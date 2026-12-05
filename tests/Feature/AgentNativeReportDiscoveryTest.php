<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Models\Settings\CommonSetting;
use App\Modules\Clients\Reports\ClientTimeReportDefinition;
use App\Modules\Integration\Support\AgentNativeOrganizationTools;
use App\Modules\Integration\Support\AgentNativeReportDiscoveryPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentNativeReportDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX = 'nexum.org.reports.index.get';

    private const SHOW = 'nexum.org.reports.show.get';

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test', 'workday.enabled' => true]);
        CommonSetting::query()->updateOrCreate(['type' => 'workday', 'name' => 'manual_workflow'], ['json' => json_encode(['enabled' => true], JSON_THROW_ON_ERROR)]);
        Permission::findOrCreate('workday.view_all', 'web');
        Http::preventStrayRequests();
    }

    public function test_employee_uses_native_workday_visibility_without_a_broad_report_permission(): void
    {
        [$employee, $caller, $id] = $this->bound('employee', ['integration.mcp.request', 'workday.view_all']);
        $token = $employee->createToken('Fixture native metadata', ['report.read'], now()->addHour());
        $headers = $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$token->plainTextToken];
        $this->grant($caller, $id, [self::INDEX, self::SHOW]);
        $this->assertFalse($employee->can('report.view'));
        $this->assertContains(self::INDEX, $this->catalogue($headers));
        $this->assertContains(self::SHOW, $this->catalogue($headers));

        $index = $this->assertNativeMatch(self::INDEX, '/api/v1/reports', [], $headers, $token->plainTextToken);
        $index->assertJsonCount(1, 'body.data')->assertJsonPath('body.data.0.key', 'workday.confirmed')
            ->assertJsonPath('body.data.0.api_endpoints.0.runtime', 'Existing Workday runtime and actor gates apply; follow official domain context.');
        $query = ['domain' => 'Workday', 'q' => 'Confirmed time'];
        $this->assertNativeMatch(self::INDEX, '/api/v1/reports?'.http_build_query($query), ['query' => $query], $headers, $token->plainTextToken)
            ->assertJsonCount(1, 'body.data');
        $this->assertNativeMatch(self::SHOW, '/api/v1/reports/workday.confirmed', ['path' => ['reportKey' => 'workday.confirmed']], $headers, $token->plainTextToken)
            ->assertJsonPath('body.data.ui_route_name', 'tech.workdays.overview');

        $employee->revokePermissionTo('workday.view_all');
        $this->assertNativeMatch(self::INDEX, '/api/v1/reports', [], $headers, $token->plainTextToken)->assertJsonCount(0, 'body.data');
        $this->native('/api/v1/reports/workday.confirmed', $token->plainTextToken)->assertNotFound();
        $this->invoke(self::SHOW, ['path' => ['reportKey' => 'workday.confirmed']], $headers)->assertNotFound()->assertJsonPath('status', 404);
        Http::assertNothingSent();
    }

    public function test_agent_gets_only_native_metadata_with_an_exact_organization_grant_and_own_report_pat(): void
    {
        [$agent, $caller, $id] = $this->bound('agent', ['integration.mcp.request']);
        $token = $agent->createToken('Fixture native metadata', ['report.read'], now()->addHour());
        $headers = $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$token->plainTextToken];
        DB::table('mcp_tool_grants')->insert(['principal_id' => $id, 'client_id' => Client::factory()->create()->id, 'object_id' => 0,
            'department' => 'report-test', 'tool' => self::INDEX]);
        $this->invoke(self::INDEX, [], $headers)->assertForbidden();
        $this->assertNotContains(self::INDEX, $this->catalogue($headers));

        $this->grant($caller, $id, [self::INDEX]);
        $this->assertNativeMatch(self::INDEX, '/api/v1/reports', [], $headers, $token->plainTextToken)->assertJsonCount(0, 'body.data');
        $this->invoke(self::SHOW, ['path' => ['reportKey' => 'ticket.sla']], $headers)->assertForbidden();
        $this->grant($caller, $id, [self::SHOW]);
        foreach ([...ClientTimeReportDefinition::PERMISSIONS, 'workday.view_all'] as $permission) {
            $agent->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $query = ['domain' => 'Client', 'q' => 'time'];
        $this->assertNativeMatch(self::INDEX, '/api/v1/reports?'.http_build_query($query), ['query' => $query], $headers, $token->plainTextToken)
            ->assertJsonPath('body.data.0.key', 'client.time')->assertJsonCount(4, 'body.data.0.api_endpoints');
        $this->assertNativeMatch(self::SHOW, '/api/v1/reports/ticket.sla', ['path' => ['reportKey' => 'ticket.sla']], $headers, $token->plainTextToken)
            ->assertJsonPath('body.data.links.self', route('api.v1.reports.show', ['reportKey' => 'ticket.sla']));
        $this->invoke(self::SHOW, ['path' => ['reportKey' => 'workday.confirmed']], $headers)->assertNotFound();

        $unscoped = $agent->createToken('Wrong native scope', ['tickets.read'], now()->addHour());
        $wrongScope = array_replace($headers, ['X-Nexum-Native-Bearer' => 'Bearer '.$unscoped->plainTextToken]);
        $this->assertNotContains(self::SHOW, $this->catalogue($wrongScope));
        $this->invoke(self::INDEX, [], $wrongScope)->assertForbidden();
        $other = User::factory()->create(['status' => User::STATUS_ACTIVE])->createToken('Other employee report token', ['report.read'], now()->addHour());
        $this->invoke(self::INDEX, [], array_replace($headers, ['X-Nexum-Native-Bearer' => 'Bearer '.$other->plainTextToken]))->assertForbidden();
        DB::table('mcp_organization_tool_grants')->where('principal_id', $id)->where('tool', self::INDEX)->update(['expires_at' => now()->subMinute()]);
        $this->invoke(self::INDEX, [], $headers)->assertForbidden();
        $this->assertNotContains(self::INDEX, $this->catalogue($headers));
        Http::assertNothingSent();
    }

    public function test_native_only_policy_is_fixed_to_the_two_reviewed_get_operations(): void
    {
        foreach ([self::INDEX, self::SHOW] as $tool) {
            $op = AgentNativeOrganizationTools::operations()[$tool];
            $this->assertTrue(AgentNativeReportDiscoveryPolicy::tool($tool));
            $this->assertTrue(AgentNativeReportDiscoveryPolicy::applies($op));
            foreach ([['method' => 'POST'], ['action' => 'Unreviewed@show'], ['routeName' => 'api.v1.worklog.technicians.index'],
                ['path' => '/api/v1/worklog/technicians'], ['nativeAbilities' => ['report.read', 'tickets.read']], ['principalKinds' => ['employee']]] as $drift) {
                $this->assertFalse(AgentNativeReportDiscoveryPolicy::applies(array_replace($op, $drift)));
            }
        }
    }

    private function assertNativeMatch(string $tool, string $path, array $args, array $headers, string $token): TestResponse
    {
        $expected = $this->native($path, $token)->assertOk();
        $actual = $this->invoke($tool, $args, $headers)->assertOk()->assertJsonPath('status', $expected->status());
        $expected->assertExactJson($actual->json('body'));

        return $actual;
    }

    private function grant(array $caller, string $target, array $tools): void
    {
        [, $approver] = $this->bound('approver', ['integration.mcp.approve']);
        [, $provisioner] = $this->bound('provisioner', ['integration.mcp.provision']);
        foreach ($tools as $tool) {
            $request = (string) Str::uuid();
            $this->mcp('POST', 'organization-requests', $caller, ['request_id' => $request, 'target_id' => $target, 'tool_name' => $tool,
                'operation' => 'grant', 'grant_expires_at' => now()->addMinutes(10)->toRfc3339String()])->assertOk();
            $this->mcp('POST', 'requests/'.$request.'/approve', $approver)->assertOk();
            $this->mcp('POST', 'requests/'.$request.'/apply', $provisioner)->assertOk();
        }
    }

    private function bound(string $kind, array $permissions): array
    {
        $id = (string) Str::uuid();
        $machine = in_array($kind, ['agent', 'provisioner'], true);
        $actor = User::factory()->create($machine ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE]);
        foreach ($permissions as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $ability = match ($kind) { 'approver' => 'nexum.mcp.approve', 'provisioner' => 'nexum.mcp.provision', default => 'nexum.mcp.use' };
        $token = $actor->createToken('Synthetic metadata fixture', [$ability], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'department' => 'report-test',
            'organization_id' => config('agent-access.organization_id'), 'environment' => 'test',
            'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id], $id];
    }

    private function native(string $path, string $token): TestResponse
    {
        Auth::forgetGuards();

        return $this->getJson($path, ['Authorization' => 'Bearer '.$token]);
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
