<?php

namespace Tests\Feature;

use App\Models\Core\User;
use App\Models\System\Integrations\Integration;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentNativeBookStackToolsTest extends TestCase
{
    private const STATUS = 'nexum.org.integrations.book_stack.status.get';

    private const PROBE = 'nexum.org.integrations.book_stack.test.post';

    private const BASE = '/api/v1/agent-access/';

    private const PROVIDER = 'https://documentation.fixture.invalid';

    private const TOKEN_ID = 'fixture-provider-token-id';

    private const TOKEN_SECRET = 'fixture-provider-token-secret';

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh', ['--force' => true]);
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $this->freezeSecond();
        Sleep::fake();
        Http::preventStrayRequests();
    }

    public function test_status_is_a_safe_projection_with_a_separate_installation_grant_role_and_pat(): void
    {
        $integration = $this->integration();
        $integration->update(['server' => 'https://user:fixture-userinfo@documentation.fixture.invalid/signed-path?key=fixture-query',
            'last_error' => 'HTTP 401 '.self::TOKEN_SECRET, 'config' => ['sync_interval_minutes' => 20,
                'token_id' => self::TOKEN_ID, 'two_way_sync_enabled' => true,
                'last_sync_summary' => ['failed' => 1, 'errors' => ['Page fixture: HTTP 401 '.self::TOKEN_ID], 'raw' => self::TOKEN_SECRET]]]);
        [$actor, $caller] = $this->agent();
        $read = $this->native($actor, ['integration.bookstack.read']);
        $run = $this->native($actor, ['integration.bookstack.run']);
        $headers = $this->headers($caller, $read);
        $this->invoke(self::STATUS, [], $headers)->assertForbidden();
        $this->grant($caller, $actor, self::STATUS);

        $native = $this->requestApi('GET', '/api/v1/integrations/book-stack/status', ['Authorization' => 'Bearer '.$read])->assertOk()
            ->assertJsonPath('data.active', true)->assertJsonPath('data.sync_mode', 'two_way');
        $this->assertSame($integration->server, $native->json('data.server'));
        $mcp = $this->invoke(self::STATUS, [], $headers)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('body.data.active', true)->assertJsonPath('body.data.sync_mode', 'two_way')
            ->assertJsonPath('body.data.sync_interval_minutes', 20)->assertJsonPath('body.data.server', self::PROVIDER)
            ->assertJsonPath('body.data.last_error', 'BookStack authentication failed.')
            ->assertJsonPath('body.data.last_pull_summary.failed', 1)->assertJsonPath('body.data.last_pull_summary.errors.0', 'BookStack authentication failed.')
            ->assertJsonMissingPath('body.data.last_pull_summary.raw');
        foreach ([self::TOKEN_ID, self::TOKEN_SECRET, 'fixture-userinfo', 'fixture-query', 'signed-path'] as $hidden) {
            $mcp->assertDontSee($hidden);
        }
        $this->assertContains(self::STATUS, array_column($this->catalogue($headers)->assertOk()->json('tools'), 'name'));
        $this->invoke(self::STATUS, [], $this->headers($caller, $run))->assertForbidden();
        $this->invoke(self::STATUS, [], $caller)->assertForbidden();
        [$colleague] = $this->agent();
        $this->invoke(self::STATUS, [], $this->headers($caller, $this->native($colleague, ['integration.bookstack.read'])))->assertForbidden();
        $actor->revokePermissionTo('integration.bookstack_manage');
        $this->invoke(self::STATUS, [], $headers)->assertForbidden();
        $this->assertNotContains(self::STATUS, array_column($this->catalogue($headers)->assertOk()->json('tools'), 'name'));
        Http::assertNothingSent();
    }

    public function test_active_probe_uses_run_scope_records_native_health_and_replays_only_its_committed_receipt(): void
    {
        $integration = $this->integration();
        $calls = 0;
        Http::fake([self::PROVIDER.'/api/books*' => function (Request $request) use (&$calls) {
            $this->assertSame('GET', $request->method());
            $this->assertSame(0, DB::transactionLevel());
            $this->assertTrue($request->hasHeader('Authorization', 'Token '.self::TOKEN_ID.':'.self::TOKEN_SECRET));

            return ++$calls < 3 ? Http::response(['data' => []])
                : Http::response(['message' => 'HTTP 401 invalid token '.self::TOKEN_SECRET], 401);
        }]);
        [$actor, $caller] = $this->agent();
        $read = $this->native($actor, ['integration.bookstack.read']);
        $run = $this->native($actor, ['integration.bookstack.run']);
        $headers = $this->headers($caller, $run);
        $args = ['idempotency_key' => (string) Str::uuid()];
        $this->invoke(self::PROBE, $args, $headers)->assertForbidden();
        $this->grant($caller, $actor, self::PROBE);
        $this->invoke(self::PROBE, $args, $this->headers($caller, $read))->assertForbidden();
        $this->invoke('nexum.org.integrations.book_stack.pull.post', $args, $headers)->assertForbidden();
        $this->invoke('nexum.org.integrations.book_stack.push.post', $args, $headers)->assertForbidden();
        $this->invoke(self::PROBE, $args + ['body' => ['server' => 'https://unrequested.fixture.invalid']], $headers)->assertUnprocessable();
        Http::assertNothingSent();

        $native = $this->requestApi('POST', '/api/v1/integrations/book-stack/test', ['Authorization' => 'Bearer '.$run])->assertOk();
        $integration->update(['is_healthy' => false]);
        $saved = $this->invoke(self::PROBE, $args, $headers)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('state', 'completed')->assertJsonPath('body.data.is_healthy', true)->json();
        $this->assertNotEmpty($saved['receipt_id']);
        $native->assertExactJson($saved['body']);
        $this->assertTrue($integration->fresh()->is_healthy);
        $this->invoke(self::PROBE, $args + ['receipt_only' => true], $headers)->assertOk()->assertExactJson($saved);
        $this->invoke(self::PROBE, $args, $headers)->assertOk()->assertExactJson($saved);
        $differentNative = $this->native($actor, ['integration.bookstack.run']);
        $this->invoke(self::PROBE, $args + ['receipt_only' => true], $this->headers($caller, $differentNative))->assertForbidden();
        Http::assertSentCount(2);

        $failedArgs = ['idempotency_key' => (string) Str::uuid()];
        $failed = $this->invoke(self::PROBE, $failedArgs, $headers)->assertUnprocessable()->assertJsonPath('status', 422)
            ->assertJsonPath('state', 'completed_with_errors')
            ->assertJsonPath('body.data.is_healthy', false)->assertJsonPath('body.data.last_error', 'BookStack authentication failed.')
            ->assertDontSee(self::TOKEN_SECRET)->json();
        $this->assertNotEmpty($failed['receipt_id']);
        $this->assertFalse($integration->fresh()->is_healthy);
        $this->assertSame('BookStack authentication failed.', $integration->fresh()->last_error);
        $this->assertNotNull($integration->fresh()->config['last_error_at']);
        $this->invoke(self::PROBE, $failedArgs + ['receipt_only' => true], $headers)->assertOk()->assertExactJson($failed);
        $actor->revokePermissionTo('integration.bookstack_manage');
        $this->invoke(self::PROBE, $args + ['receipt_only' => true], $headers)->assertForbidden();
        Http::assertSentCount(3);
    }

    private function integration(): Integration
    {
        $integration = Integration::create(['name' => 'Synthetic BookStack', 'type' => 'book_stack', 'server' => self::PROVIDER,
            'status' => 'active', 'is_healthy' => false]);
        $integration->setSecret('token_id', self::TOKEN_ID);
        $integration->setSecret('token_secret', self::TOKEN_SECRET);
        $integration->save();

        return $integration;
    }

    private function agent(): array
    {
        $id = (string) Str::uuid();
        $actor = User::factory()->create(['is_system_actor' => true, 'status' => User::STATUS_DISABLED, 'system_actor_key' => 'agentkontoret:'.$id]);
        $actor->givePermissionTo(Permission::findOrCreate('integration.bookstack_manage', 'web'));
        $primary = $actor->createToken('Synthetic operator binding', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => 'agent', 'department' => 'verification',
            'personal_access_token_id' => $primary->accessToken->id, 'organization_id' => config('agent-access.organization_id'),
            'environment' => 'test', 'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$primary->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-User' => (string) $actor->id, 'X-Nexum-Expected-Kind' => 'agent']];
    }

    private function native(User $actor, array $scopes): string
    {
        return $actor->createToken('Synthetic scoped BookStack API', $scopes, now()->addHour())->plainTextToken;
    }

    private function headers(array $caller, string $native): array
    {
        return $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$native];
    }

    private function grant(array $caller, User $actor, string $tool): void
    {
        $principal = $caller['X-Nexum-Principal'];
        $request = (string) Str::uuid();
        $scope = ['organization_id' => config('agent-access.organization_id'), 'environment' => 'test'];
        DB::table('mcp_access_requests')->insert($scope + ['id' => $request, 'requester_id' => $principal, 'target_id' => $principal,
            'target_user_id' => $actor->id, 'target_kind' => 'agent', 'scope' => 'organization', 'package' => 'native_organization',
            'target_tool' => $tool, 'tools' => json_encode([$tool], JSON_THROW_ON_ERROR), 'operation' => 'grant', 'status' => 'applied',
            'expires_at' => now()->addHour(), 'grant_expires_at' => now()->addHour()]);
        DB::table('mcp_organization_tool_grants')->insert($scope + ['principal_id' => $principal, 'user_id' => $actor->id,
            'principal_kind' => 'agent', 'department' => 'verification', 'request_id' => $request, 'tool' => $tool, 'expires_at' => now()->addHour()]);
    }

    private function catalogue(array $headers): TestResponse
    {
        return $this->requestApi('GET', self::BASE.'catalogue', $headers);
    }

    private function invoke(string $tool, array $arguments, array $headers): TestResponse
    {
        return $this->requestApi('POST', self::BASE.'tools/'.$tool, $headers, ['arguments' => $arguments]);
    }

    private function requestApi(string $method, string $path, array $headers, array $body = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->json($method, $path, $body, $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
