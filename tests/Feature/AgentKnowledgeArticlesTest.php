<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Models\Knowledge\Article;
use App\Models\Knowledge\ArticleRevision;
use App\Modules\Integration\Support\AgentKnowledgeArticles as Tools;
use App\Modules\Knowledge\Actions\CreateArticleRevision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentKnowledgeArticlesTest extends TestCase
{
    use RefreshDatabase;

    public function test_article_drafts_use_native_review_customer_and_revision_scopes(): void
    {
        Http::fake();
        Http::preventStrayRequests();
        Queue::fake();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $client = Client::factory()->create();
        $foreign = Client::factory()->create();
        $employee = $this->bind('employee');
        $employeeId = (int) $employee['X-Nexum-Expected-User'];
        $agent = $this->bind('agent');
        $customer = ['client_id' => $client->id];
        foreach ([Tools::ARTICLES, Tools::CREATE, Tools::CREATE.'_receipt'] as $tool) {
            $this->grant($employee, $client, $tool, 0);
        }
        $this->grant($agent, $client, Tools::ARTICLES, 0);
        $this->invokeTool(Tools::ARTICLES, $customer, $agent)->assertForbidden();

        $draft = $customer + ['idempotency_key' => (string) Str::uuid(), 'title' => 'Fixture customer article', 'body_markdown' => 'Norsk tekst i syntetisk dokument.'];
        $outcome = $this->invokeTool(Tools::CREATE, $draft, $employee)->assertOk()->assertJsonPath('status', 'committed')->json();
        $this->invokeTool(Tools::CREATE, $draft, $employee)->assertExactJson($outcome);
        $this->invokeTool(Tools::CREATE.'_receipt', $customer + ['idempotency_key' => $draft['idempotency_key']], $employee)->assertExactJson($outcome);
        $article = Article::findOrFail($outcome['object_id']);
        $initial = $article->revisions()->firstOrFail();
        $this->assertSame('draft', $article->status);
        $this->assertNull($article->published_revision_id);
        $this->assertSame('client-wide', $article->visibility);
        $this->assertSame($client->id, (int) $article->client_scope_id);
        $this->assertSame($employeeId, (int) $initial->created_by);
        $this->assertSame($initial->id, $outcome['data']['revision_id']);
        $this->assertSame(ArticleRevision::STATE_READY_FOR_REVIEW, $initial->state);
        $articleScope = $customer + ['article_id' => $article->id];
        $revisionScope = $articleScope + ['revision_id' => $initial->id];
        $foreignArticle = Article::create(['title' => 'Fixture foreign article', 'body_markdown' => 'Other customer',
            'visibility' => 'client-wide', 'status' => 'draft', 'client_scope_id' => $foreign->id, 'owner_id' => $employeeId]);
        Article::create(['title' => 'Fixture internal article', 'body_markdown' => 'Internal',
            'visibility' => 'internal', 'status' => 'draft', 'client_scope_id' => $client->id, 'owner_id' => $employeeId]);
        $this->invokeTool(Tools::ARTICLES, $customer + ['q' => 'Fixture', 'limit' => 1], $employee)->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $article->id)->assertJsonPath('next_after', null)
            ->assertJsonMissingPath('items.0.body_markdown');
        $this->grant($employee, $client, Tools::ARTICLE, $foreignArticle->id);
        $this->invokeTool(Tools::ARTICLE, array_replace($articleScope, ['article_id' => $foreignArticle->id]), $employee)->assertNotFound();
        $this->invokeTool(Tools::ARTICLE, $articleScope, $employee)->assertForbidden();

        $this->grant($employee, $client, Tools::ARTICLE, $article->id);
        $this->grant($employee, $client, Tools::REVISIONS, $article->id);
        $detail = $this->invokeTool(Tools::ARTICLE, $articleScope + ['offset' => 6], $employee)->assertOk()
            ->assertJsonPath('body_markdown', 'tekst i syntetisk dokument.')->assertJsonMissingPath('source_payload')->json();
        $this->assertSame(0, (int) $article->refresh()->view_count);
        $native = User::findOrFail($employeeId)->createToken('Native Knowledge fixture', ['knowledge.read'], now()->addHour());
        Auth::forgetGuards();
        $this->getJson('/api/v1/knowledge/articles/'.$article->id, ['Authorization' => 'Bearer '.$native->plainTextToken])
            ->assertOk()->assertHeader('ETag', '"'.$detail['revision'].'"');
        $this->invokeTool(Tools::REVISION, $revisionScope, $employee)->assertForbidden();
        $this->invokeTool(Tools::REVISIONS, $articleScope, $employee)->assertExactJson(['items' => [], 'next_after' => null]);
        $this->grant($employee, $client, Tools::REVISION, $initial->id);
        $this->invokeTool(Tools::REVISION, $revisionScope, $employee)->assertOk()->assertJsonPath('body_markdown', $draft['body_markdown']);
        $mismatched = app(CreateArticleRevision::class)->handle($article, ['body_markdown' => 'Different audience', 'client_scope_id' => $foreign->id],
            actorId: $employeeId);
        $this->grant($employee, $client, Tools::REVISION, $mismatched->id);
        $this->invokeTool(Tools::REVISION, array_replace($revisionScope, ['revision_id' => $mismatched->id]), $employee)->assertNotFound();
        $this->invokeTool(Tools::REVISIONS, $articleScope + ['limit' => 1], $employee)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $initial->id)->assertJsonPath('next_after', null);

        $this->grant($employee, $client, Tools::EDIT, $article->id);
        $this->grant($employee, $client, Tools::EDIT.'_receipt', $article->id);
        $edit = $articleScope + ['expected_revision' => $detail['revision'], 'idempotency_key' => (string) Str::uuid(),
            'body_markdown' => 'Revised synthetic text.'];
        $this->invokeTool(Tools::EDIT, array_replace($edit, ['expected_revision' => str_repeat('0', 64)]), $employee)->assertConflict();
        $this->invokeTool(Tools::EDIT, array_replace($edit, ['body_markdown' => null]), $employee)->assertUnprocessable();
        $this->invokeTool(Tools::EDIT, $edit + ['visibility' => 'public'], $employee)->assertUnprocessable();
        $proposal = $this->invokeTool(Tools::EDIT, $edit, $employee)->assertOk()->assertJsonPath('data.revision_state', 'ready_for_review')->json();
        $this->invokeTool(Tools::EDIT, $edit, $employee)->assertExactJson($proposal);
        $lookup = $customer + ['scope_id' => $article->id, 'idempotency_key' => $edit['idempotency_key']];
        $this->invokeTool(Tools::EDIT.'_receipt', $lookup, $employee)->assertExactJson($proposal);
        $saved = ArticleRevision::findOrFail($proposal['object_id']);
        $this->assertSame('Revised synthetic text.', $saved->body_markdown);
        $this->assertSame($client->id, (int) $saved->client_scope_id);
        $this->assertSame($draft['body_markdown'], $article->refresh()->body_markdown);
        $this->assertNull($article->published_revision_id);
        $this->assertSame(3, $article->revisions()->count());

        DB::table('mcp_tool_grants')->where('principal_id', $employee['X-Nexum-Principal'])->where('tool', Tools::ARTICLE)->where('object_id', $article->id)->delete();
        $this->invokeTool(Tools::EDIT.'_receipt', $lookup, $employee)->assertForbidden();
        $this->grant($employee, $client, Tools::ARTICLE, $article->id);
        User::findOrFail($employeeId)->revokePermissionTo('knowledge.view');
        $this->invokeTool(Tools::ARTICLE, $articleScope, $employee)->assertOk();
        $this->invokeTool(Tools::REVISION, $revisionScope, $employee)->assertForbidden();
        $article->update(['published_revision_id' => $mismatched->id]);
        $this->invokeTool(Tools::ARTICLE, $articleScope, $employee)->assertNotFound();
        $this->invokeTool(Tools::EDIT.'_receipt', $lookup, $employee)->assertNotFound();
        Http::assertNothingSent();
    }

    private function bind(string $kind): array
    {
        $id = (string) Str::uuid();
        $attributes = $kind === 'agent'
            ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE];
        $actor = User::factory()->create($attributes);
        foreach (['knowledge.view', 'knowledge.manage_drafts'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('Knowledge test fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id];
    }

    private function grant(array $auth, Client $client, string $tool, int $id): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $auth['X-Nexum-Principal'], 'client_id' => $client->id,
            'tool' => $tool, 'object_id' => $id]);
    }

    private function invokeTool(string $tool, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
