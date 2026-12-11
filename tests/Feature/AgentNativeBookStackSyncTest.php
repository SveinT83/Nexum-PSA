<?php

namespace Tests\Feature;

use App\Models\Core\User;
use App\Models\Knowledge\Article;
use App\Models\Knowledge\Shelf;
use App\Models\System\Integrations\Integration;
use Illuminate\Http\Client\Request as ProviderRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentNativeBookStackSyncTest extends TestCase
{
    private const HOST = 'https://bookstack.fixture.test';

    private const BASE = 'nexum.org.integrations.book_stack.';

    protected function setUp(): void
    {
        parent::setUp();
        // Recreate data without a test transaction to verify commitment before provider transport.
        $this->artisan('migrate:fresh', ['--force' => true]);
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        Sleep::fake();
        Http::preventStrayRequests();
    }

    public function test_pull_requires_exact_organization_and_personal_native_authority_and_uses_the_original_actor(): void
    {
        $integration = $this->integration();
        [$employee, $headers] = $this->employee();
        $this->grant($employee, $headers, ['status.get']);
        $key = 'fixture-native-pull-run';
        $args = ['idempotency_key' => $key];
        $this->invoke('pull.post', $args, $headers)->assertForbidden();
        $this->grant($employee, $headers, ['pull.post']);
        $this->invoke('pull.post', $args, array_diff_key($headers, ['X-Nexum-Native-Bearer' => true]))->assertForbidden();
        $readOnly = $employee->createToken('Fixture BookStack readonly', ['integration.bookstack.read'], now()->addHour());
        $this->invoke('pull.post', $args, array_replace($headers, ['X-Nexum-Native-Bearer' => 'Bearer '.$readOnly->plainTextToken]))->assertForbidden();
        $other = User::factory()->create(['status' => User::STATUS_ACTIVE])->createToken('Different BookStack employee', ['integration.bookstack.run'], now()->addHour());
        $this->invoke('pull.post', $args, array_replace($headers, ['X-Nexum-Native-Bearer' => 'Bearer '.$other->plainTextToken]))->assertForbidden();
        $this->invoke('pull.post', $args + ['receipt_only' => true], $headers)->assertNotFound();
        DB::transaction(fn () => $this->invoke('pull.post', $args, $headers)->assertStatus(503));
        $this->assertDatabaseCount('mcp_organization_operation_receipts', 0);
        Http::assertNothingSent();

        Http::fake([self::HOST.'/*' => function (ProviderRequest $request) use ($key) {
            $this->assertCommittedIntent($request, 'pull.post', $key);
            $this->assertSame('GET', $request->method());

            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/api/shelves', '/api/chapters' => Http::response(['data' => [], 'total' => 0]),
                '/api/books' => Http::response(['data' => [['id' => 7, 'name' => 'Fixture book', 'slug' => 'fixture-book']], 'total' => 1]),
                '/api/pages' => Http::response(['data' => [['id' => 42]], 'total' => 1]),
                '/api/pages/42' => Http::response(['id' => 42, 'book_id' => 7, 'name' => 'Fixture pulled page', 'slug' => 'fixture-page',
                    'markdown' => 'Synthetic imported text', 'html' => '<p>Synthetic imported text</p>', 'draft' => false,
                    'priority' => 0, 'book' => ['id' => 7, 'slug' => 'fixture-book']]),
                default => throw new \LogicException('Unexpected fixture pull request.'),
            };
        }]);
        $receipt = $this->invoke('pull.post', $args, $headers)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('state', 'completed')->assertJsonPath('body.data.summary.created', 1)
            ->assertJsonPath('body.data.summary.failed', 0)->json();
        $this->assertSame($employee->id, Article::where('source_id', '42')->sole()->created_by);
        $this->assertSame('Synthetic imported text', Article::where('source_id', '42')->sole()->body_markdown);
        $this->assertSame(1, $integration->fresh()->config['last_sync_summary']['created']);
        $this->invoke('status.get', [], $headers)->assertOk()->assertJsonPath('body.data.last_pull_summary.created', 1);
        $this->invoke('pull.post', $args, $headers)->assertOk()->assertExactJson($receipt);
        $this->invoke('pull.post', $args + ['receipt_only' => true], $headers)->assertOk()->assertExactJson($receipt);
        Http::assertSentCount(5);

        $employee->revokePermissionTo('integration.bookstack_manage');
        $this->invoke('pull.post', $args + ['receipt_only' => true], $headers)->assertForbidden();
        DB::table('mcp_organization_tool_grants')->where('tool', self::BASE.'pull.post')->update(['expires_at' => now()->subMinute()]);
        $employee->givePermissionTo('integration.bookstack_manage');
        $this->invoke('pull.post', $args, $headers)->assertForbidden();
        Http::assertSentCount(5);
    }

    public function test_push_persists_partial_native_422_and_never_repeats_a_completed_or_unconfirmed_intent(): void
    {
        $integration = $this->integration();
        [$employee, $headers] = $this->employee();
        $this->grant($employee, $headers, ['push.post']);
        $accepted = Shelf::query()->create(['name' => 'Accepted fixture shelf', 'slug' => 'fixture-accepted-shelf', 'sync_status' => 'pending_push']);
        $failed = Shelf::query()->create(['name' => 'Failed fixture shelf', 'slug' => 'fixture-failed-shelf', 'sync_status' => 'pending_push']);
        $shelf = ['id' => 97, 'name' => $accepted->name, 'slug' => $accepted->slug, 'books' => []];
        $key = 'fixture-native-partial-push';
        $args = ['idempotency_key' => $key];
        Http::fake([self::HOST.'/*' => function (ProviderRequest $request) use ($key, $shelf) {
            $this->assertCommittedIntent($request, 'push.post', $key);
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match ($request->method().' '.$path) {
                'GET /api/shelves' => Http::response(['data' => [], 'total' => 0]),
                'POST /api/shelves' => $request['name'] === $shelf['name'] ? Http::response($shelf, 201) : Http::response(['message' => 'synthetic rejected shelf'], 400),
                'GET /api/shelves/97', 'PUT /api/shelves/97' => Http::response($shelf),
                default => throw new \LogicException('Unexpected fixture push request.'),
            };
        }]);
        $receipt = $this->invoke('push.post', $args, $headers)->assertUnprocessable()->assertJsonPath('status', 422)
            ->assertJsonPath('state', 'completed_with_errors')->assertJsonPath('reconciliation_required', true)
            ->assertJsonPath('body.data.summary.shelves', 1)->assertJsonPath('body.data.summary.failed', 1)->json();
        $this->assertSame('97', $accepted->fresh()->source_id);
        $this->assertSame('pending_push', $failed->fresh()->sync_status);
        $this->assertSame(1, $integration->fresh()->config['last_push_summary']['shelves']);
        $this->invoke('push.post', $args, $headers)->assertUnprocessable()->assertExactJson($receipt);
        $this->invoke('push.post', $args + ['receipt_only' => true], $headers)->assertOk()->assertExactJson($receipt);

        // Simulate the durable reservation left by a caller losing its result before the final update.
        $pending = ['receipt_id' => $receipt['receipt_id'], 'state' => 'unconfirmed', 'reconciliation_required' => true, 'status' => 202, 'headers' => [], 'body' => null];
        DB::table('mcp_organization_operation_receipts')->where('id', $receipt['receipt_id'])->update(['result' => json_encode($pending, JSON_THROW_ON_ERROR)]);
        $this->invoke('push.post', $args, $headers)->assertOk()->assertExactJson($pending);
        $this->invoke('push.post', $args + ['receipt_only' => true], $headers)->assertOk()->assertExactJson($pending);
        Http::assertSentCount(7);
    }

    private function integration(): Integration
    {
        $integration = new Integration(['name' => 'Synthetic BookStack', 'type' => 'book_stack', 'server' => self::HOST, 'status' => 'active',
            'config' => ['two_way_sync_enabled' => true, 'automatic_inbound_sync_enabled' => true]]);
        $integration->setSecret('token_id', 'fixture-id');
        $integration->setSecret('token_secret', 'fixture-secret');
        $integration->save();

        return $integration;
    }

    private function employee(): array
    {
        $id = (string) Str::uuid();
        $user = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $user->givePermissionTo(Permission::findOrCreate('integration.bookstack_manage', 'web'));
        $mcp = $user->createToken('Fixture direct MCP', ['nexum.mcp.use'], now()->addHour());
        $native = $user->createToken('Fixture native BookStack rights', ['integration.bookstack.read', 'integration.bookstack.run'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $user->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $mcp->accessToken->id, 'expires_at' => now()->addHour()]);

        return [$user, ['Authorization' => 'Bearer '.$mcp->plainTextToken, 'X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken,
            'X-Nexum-Principal' => $id, 'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $user->id]];
    }

    private function grant(User $user, array $headers, array $tools): void
    {
        $scope = ['organization_id' => config('agent-access.organization_id'), 'environment' => 'test'];
        $principal = $headers['X-Nexum-Principal'];
        foreach ($tools as $suffix) {
            $request = (string) Str::uuid();
            $name = self::BASE.$suffix;
            DB::table('mcp_access_requests')->insert($scope + ['id' => $request, 'requester_id' => $principal, 'target_id' => $principal,
                'target_user_id' => $user->id, 'target_kind' => 'employee', 'scope' => 'organization', 'package' => 'native_organization',
                'target_tool' => $name, 'tools' => json_encode([$name], JSON_THROW_ON_ERROR), 'operation' => 'grant',
                'status' => 'applied', 'expires_at' => now()->addHour(), 'grant_expires_at' => now()->addHour()]);
            DB::table('mcp_organization_tool_grants')->insert($scope + ['principal_id' => $principal, 'user_id' => $user->id, 'principal_kind' => 'employee',
                'request_id' => $request, 'tool' => $name, 'expires_at' => now()->addHour()]);
        }
    }

    private function assertCommittedIntent(ProviderRequest $request, string $suffix, string $key): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $this->assertTrue($request->hasHeader('Authorization', 'Token fixture-id:fixture-secret'));
        $claim = DB::table('mcp_organization_operation_receipts')->where('tool', self::BASE.$suffix)->where('key_hash', hash('sha256', $key))->sole();
        $this->assertSame('unconfirmed', json_decode($claim->result, true, flags: JSON_THROW_ON_ERROR)['state']);
    }

    private function invoke(string $suffix, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.self::BASE.$suffix, ['arguments' => $args], $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
