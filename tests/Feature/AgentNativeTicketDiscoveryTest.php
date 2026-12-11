<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Ticket\Queries\TicketApiReferenceQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentNativeTicketDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private const CAPABILITIES = 'nexum.org.tickets.capabilities.get';

    private const CONTEXT = 'nexum.org.tickets.context.get';

    private const ORIGIN = 'https://psa-discovery.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
    }

    public function test_capabilities_preserve_per_route_employee_and_native_token_flags(): void
    {
        $employee = $this->employee('ticket.create');
        [$id, $headers] = $this->bind($employee);
        $this->grant($employee, $id, self::CAPABILITIES);
        $readToken = $this->native($employee, ['tickets.read']);
        $extendedToken = $this->native($employee, ['tickets.read', 'tickets.create']);
        foreach ([false => $readToken, true => $extendedToken] as $canCreate => $native) {
            Auth::forgetGuards();
            $original = $this->getJson(self::ORIGIN.'/api/v1/tickets/capabilities', ['Authorization' => $native['X-Nexum-Native-Bearer']])->assertOk()->json();
            foreach ($original['data']['operations'] as &$operation) {
                unset($operation['conditional_authorization']);
            }
            unset($operation);
            $result = $this->invoke(self::CAPABILITIES, $headers + $native)->assertOk()->assertJsonPath('status', 200)->json('body');
            $this->assertEquals($original, $result);
            $operations = collect($result['data']['operations']);
            $create = $operations->firstWhere('name', 'api.v1.tickets.store');
            $this->assertSame((bool) $canCreate, $create['token_authorized']);
            $this->assertTrue($create['actor_authorized']);
            $this->assertFalse($operations->firstWhere('name', 'api.v1.tickets.show')['actor_authorized']);
        }
    }

    public function test_context_matches_native_link_and_limit_shape_without_loading_customer_records(): void
    {
        $employee = $this->employee('ticket.view');
        [$id, $headers] = $this->bind($employee);
        $this->grant($employee, $id, self::CONTEXT);
        $native = $this->native($employee, ['tickets.read']);
        Auth::forgetGuards();
        $original = $this->getJson(self::ORIGIN.'/api/v1/tickets/context', ['Authorization' => $native['X-Nexum-Native-Bearer']])->assertOk()->json();

        DB::enableQueryLog();
        try {
            $result = $this->invoke(self::CONTEXT, $headers + $native)->assertOk()->assertJsonPath('status', 200)->json('body');
            $queries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertSame($original, $result);
        $this->assertSame(['client_id', 'site_id', 'contact_id'], $result['data']['context_fields']);
        foreach (TicketApiReferenceQuery::CATALOGS as $name) {
            $this->assertSame(self::ORIGIN.'/api/v1/tickets/context/'.$name, $result['data']['catalogs'][$name]);
        }
        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression('/\b(?:from|join)\s+["`]*(?:clients|tickets|client_sites|contacts)\b/i', $query);
        }

        URL::forceRootUrl('https://unrelated-discovery.example.test');
        try {
            $this->invoke(self::CONTEXT, $headers + $native)->assertStatus(502)->assertDontSee('unrelated-discovery.example.test');
        } finally {
            URL::forceRootUrl(null);
        }
    }

    public function test_both_tools_require_separate_organization_grants_and_current_employee_authority(): void
    {
        $employee = $this->employee('ticket.update');
        [$id, $headers] = $this->bind($employee);
        $native = $this->native($employee, ['tickets.read']);
        $this->grant($employee, $id, self::CAPABILITIES);
        DB::table('mcp_tool_grants')->insert(['principal_id' => $id, 'tool' => self::CONTEXT,
            'client_id' => Client::factory()->create()->id, 'object_id' => 0]);
        $this->invoke(self::CONTEXT, $headers + $native)->assertForbidden();
        $this->invoke(self::CAPABILITIES, $headers)->assertForbidden();
        $this->invoke(self::CAPABILITIES, $headers + $this->native($employee, ['tickets.update']))->assertForbidden();
        $this->invoke(self::CAPABILITIES, $headers + $this->native($this->employee('ticket.update'), ['tickets.read']))->assertForbidden();
        $this->invoke(self::CAPABILITIES, $headers + $native, ['query' => ['client_id' => 1]])->assertUnprocessable();
        $this->grant($employee, $id, self::CONTEXT);
        $this->invoke(self::CONTEXT, $headers + $native)->assertOk();
        $employee->revokePermissionTo('ticket.update');
        $this->invoke(self::CONTEXT, $headers + $native)->assertForbidden();
        $this->invoke(self::CAPABILITIES, $headers + $native)->assertForbidden();

        $managedId = (string) Str::uuid();
        $agent = User::factory()->create(['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$managedId]);
        $agent->givePermissionTo(Permission::findOrCreate('ticket.view', 'web'));
        [, $managed] = $this->bind($agent, $managedId);
        foreach ([self::CAPABILITIES, self::CONTEXT] as $tool) {
            $this->grant($agent, $managedId, $tool, 'agent');
            $this->invoke($tool, $managed + $this->native($agent, ['tickets.read']))->assertForbidden();
        }
        $this->assertDatabaseCount('mcp_organization_operation_receipts', 0);
    }

    private function employee(string $permission): User
    {
        $user = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));

        return $user;
    }

    private function bind(User $actor, ?string $agentId = null): array
    {
        $id = $agentId ?? (string) Str::uuid();
        $kind = $agentId === null ? 'employee' : 'agent';
        $token = $actor->createToken('Synthetic direct binding', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return [$id, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id]];
    }

    private function native(User $actor, array $abilities): array
    {
        return ['X-Nexum-Native-Bearer' => 'Bearer '.$actor->createToken('Synthetic native Ticket token', $abilities, now()->addHour())->plainTextToken];
    }

    private function grant(User $actor, string $id, string $tool, string $kind = 'employee'): void
    {
        $request = (string) Str::uuid();
        $scope = ['organization_id' => config('agent-access.organization_id'), 'environment' => 'test'];
        DB::table('mcp_access_requests')->insert($scope + ['id' => $request, 'requester_id' => $id, 'target_id' => $id,
            'target_user_id' => $actor->id, 'target_kind' => $kind, 'scope' => 'organization', 'package' => 'native_organization',
            'target_tool' => $tool, 'tools' => json_encode([$tool], JSON_THROW_ON_ERROR), 'operation' => 'grant',
            'status' => 'applied', 'expires_at' => now()->addHour(), 'grant_expires_at' => now()->addHour()]);
        DB::table('mcp_organization_tool_grants')->insert($scope + ['principal_id' => $id, 'user_id' => $actor->id, 'principal_kind' => $kind,
            'request_id' => $request, 'tool' => $tool, 'expires_at' => now()->addHour()]);
    }

    private function invoke(string $tool, array $headers, array $arguments = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson(self::ORIGIN.'/api/v1/agent-access/tools/'.$tool, ['arguments' => $arguments],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
