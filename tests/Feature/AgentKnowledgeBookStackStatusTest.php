<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Models\Knowledge\Article;
use App\Models\Knowledge\ArticleBookStackSyncState;
use App\Models\System\Integrations\Integration;
use App\Modules\Integration\Support\AgentKnowledgeBookStackStatus as Status;
use App\Modules\Knowledge\Support\ArticleRevisionIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentKnowledgeBookStackStatusTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER = 'https://knowledge-sync.example.test/bookstack';

    private const URL = self::SERVER.'/books/customer/page/setup';

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        Http::fake();
        Queue::fake();
        $this->employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $this->employee->givePermissionTo(Permission::findOrCreate('knowledge.view', 'web'));
    }

    public function test_native_local_and_outbound_status_use_no_provider_and_only_return_attributable_links(): void
    {
        $integration = Integration::create(['name' => 'Synthetic BookStack', 'type' => 'book_stack', 'status' => 'active', 'server' => self::SERVER]);
        $integration->setSecret('token_secret', 'synthetic-provider-secret-knowledge');
        $integration->save();
        $article = $this->article(Client::factory()->create());
        $headers = $this->bind($this->employee);
        $this->grant($headers, $article);
        $this->invoke($headers, $article)->assertOk()->assertExactJson(['data' => ['article_id' => $article->id,
            'sync_status' => 'local', 'state' => null]]);

        $state = $this->outbound($article);
        Auth::forgetGuards();
        $native = $this->getJson('/api/v1/knowledge/articles/'.$article->id.'/book-stack',
            ['Authorization' => $headers['X-Nexum-Native-Bearer']])->assertOk()->assertJsonPath('data.state.external_url', self::URL)->json('data');
        $this->invoke($headers, $article)->assertOk()->assertExactJson(['data' => ['article_id' => $native['article_id'],
            'sync_status' => $native['sync_status'], 'state' => ['status' => $native['state']['status'], 'external_url' => $native['state']['external_url'],
                'last_direction' => $native['state']['last_direction'], 'last_synced_at' => $native['state']['last_synced_at']]]]);

        $permalink = self::SERVER.'/link/17';
        $article->forceFill(['source_url' => $permalink])->save();
        $state->forceFill(['external_url' => $permalink])->save();
        $this->invoke($headers, $article)->assertOk()->assertJsonPath('data.state.external_url', $permalink);
        foreach (['https://other.example.test/books/customer/page/setup', self::SERVER.'/books/other/page/setup', self::URL.'?token=synthetic-secret',
            self::SERVER.'/books/%2e%2e/page/setup', self::SERVER.'/link/999'] as $untrusted) {
            $article->forceFill(['source_url' => $untrusted])->save();
            $state->forceFill(['external_url' => $untrusted])->save();
            $this->invoke($headers, $article)->assertOk()->assertJsonPath('data.state.external_url', null)->assertDontSee($untrusted);
        }
        $this->assertSame(1, $article->revisions()->count());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_exact_article_grant_native_scope_role_and_identity_are_independent(): void
    {
        $client = Client::factory()->create();
        $article = $this->article($client);
        $sibling = $this->article($client);
        $foreign = $this->article(Client::factory()->create());
        $headers = $this->bind($this->employee);
        $this->grant($headers, $sibling);
        $this->grant($headers, $article, 0);
        $this->invoke($headers, $article)->assertForbidden();
        $this->grant($headers, $article);

        $noNative = array_diff_key($headers, ['X-Nexum-Native-Bearer' => true]);
        $this->invoke($noNative, $article)->assertForbidden();
        $this->invoke($noNative + $this->native($this->employee, 'knowledge.update'), $article)->assertForbidden();
        $other = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $other->givePermissionTo('knowledge.view');
        $this->invoke($noNative + $this->native($other), $article)->assertForbidden();
        $this->invoke($headers, $article, ['client_id' => $foreign->client_scope_id])->assertForbidden();
        $this->invoke($headers, $article)->assertOk();

        Auth::forgetGuards();
        $this->getJson(route('api.v1.agent-access.catalogue'), $headers)->assertOk()
            ->assertJsonFragment(['name' => Status::TOOL, 'nativeAuthorization' => true]);
        Auth::forgetGuards();
        $this->getJson(route('api.v1.agent-access.catalogue'), $noNative)->assertOk()->assertJsonMissing(['name' => Status::TOOL]);
        $this->employee->revokePermissionTo('knowledge.view');
        $this->invoke($headers, $article)->assertForbidden();

        $agent = (string) Str::uuid();
        $machine = User::factory()->create(['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$agent]);
        $machine->givePermissionTo('knowledge.view');
        $machineHeaders = $this->bind($machine, $agent);
        $this->grant($machineHeaders, $article);
        $this->invoke($machineHeaders, $article)->assertForbidden();
    }

    public function test_mixed_shared_or_unproven_sources_cannot_expose_bookstack_state(): void
    {
        $client = Client::factory()->create();
        $foreign = Client::factory()->create();
        $article = $this->article($client);
        $other = $this->article($foreign);
        $headers = $this->bind($this->employee);
        $this->grant($headers, $article);
        $state = $this->outbound($article);
        $state->update(['pending_revision_id' => $other->published_revision_id]);
        $this->invoke($headers, $article)->assertNotFound();
        $state->update(['pending_revision_id' => null, 'last_direction' => 'inbound', 'origin' => 'book_stack']);
        $this->invoke($headers, $article)->assertNotFound();
        $state->update(['last_direction' => 'outbound', 'origin' => 'nexum']);

        $article->update(['source_checksum' => str_repeat('b', 64)]);
        $this->invoke($headers, $article)->assertNotFound();
        $article->update(['source_checksum' => $state->last_synced_remote_hash]);

        $article->update(['visibility' => 'internal']);
        $this->invoke($headers, $article)->assertNotFound();
        $article->update(['visibility' => 'client-wide']);
        $this->invoke($headers, $article)->assertOk();
        $article->update(['title' => 'Previously belonging to another customer', 'client_scope_id' => $foreign->id]);
        app(ArticleRevisionIdentity::class)->recordCurrent($article);
        $article->update(['title' => 'Restored current customer', 'client_scope_id' => $client->id]);
        $this->invoke($headers, $article)->assertNotFound();
        Http::assertNothingSent();
    }

    private function article(Client $client): Article
    {
        $article = Article::create(['title' => 'Synthetic knowledge '.Str::uuid(), 'body_markdown' => 'Synthetic article',
            'visibility' => 'client-wide', 'status' => 'published', 'sync_status' => 'local', 'client_scope_id' => $client->id,
            'owner_id' => $this->employee->id, 'created_by' => $this->employee->id]);
        $revision = app(ArticleRevisionIdentity::class)->recordCurrent($article);
        $article->update(['published_revision_id' => $revision->id]);

        return $article;
    }

    private function outbound(Article $article): ArticleBookStackSyncState
    {
        $article->update(['source_system' => 'book_stack', 'source_type' => 'page', 'source_id' => '17',
            'source_url' => self::URL, 'source_checksum' => str_repeat('a', 64), 'sync_status' => 'synced']);

        return $article->bookStackSyncState()->create(['last_synced_revision_id' => $article->published_revision_id,
            'last_synced_local_hash' => $article->publishedRevision->content_hash, 'last_synced_remote_hash' => str_repeat('a', 64),
            'external_type' => 'page', 'external_id' => '17', 'external_url' => self::URL, 'status' => 'synced',
            'last_direction' => 'outbound', 'origin' => 'nexum', 'last_synced_at' => now(),
            'remote_snapshot' => ['id' => 17, 'book' => ['slug' => 'customer'], 'slug' => 'setup', 'secret' => 'synthetic remote evidence']]);
    }

    private function bind(User $actor, ?string $agentId = null): array
    {
        $id = $agentId ?? (string) Str::uuid();
        $kind = $agentId === null ? 'employee' : 'agent';
        $token = $actor->createToken('Synthetic MCP binding', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id] + $this->native($actor);
    }

    private function native(User $actor, string $ability = 'knowledge.read'): array
    {
        return ['X-Nexum-Native-Bearer' => 'Bearer '.$actor->createToken('Synthetic native Knowledge key', [$ability], now()->addHour())->plainTextToken];
    }

    private function grant(array $headers, Article $article, ?int $scope = null): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $headers['X-Nexum-Principal'],
            'tool' => Status::TOOL, 'client_id' => $article->client_scope_id, 'object_id' => $scope ?? $article->id]);
    }

    private function invoke(array $headers, Article $article, array $overrides = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.Status::TOOL,
            ['arguments' => $overrides + ['client_id' => $article->client_scope_id, 'article_id' => $article->id]],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
