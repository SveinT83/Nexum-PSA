<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Core\User;
use App\Models\Knowledge\Article;
use App\Modules\Documentation\Models\Documentation;
use App\Modules\Documentation\Models\DocumentationTemplate;
use App\Modules\Documentation\Support\DocumentationApiPayload;
use App\Modules\Integration\Support\AgentDocumentationRecords;
use App\Modules\Integration\Support\AgentKnowledgeArticles;
use App\Modules\Integration\Support\AgentRelationshipRecords as Tools;
use App\Modules\Relationship\Models\NexumRelationship;
use App\Modules\Relationship\Models\NexumSyncEvent;
use App\Modules\Relationship\Models\NexumSyncLink;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketMessage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentRelationshipRecordsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        Http::preventStrayRequests();
    }

    public function test_relationship_scope_and_sync_history_require_native_staff_and_independent_current_source_access(): void
    {
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        $employee = $this->bind();
        $machine = $this->bind('agent');
        $actor = User::findOrFail($employee['X-Nexum-Expected-User']);
        $relationship = $this->relationship($client);
        $ungranted = $this->relationship($client);
        $foreign = $this->relationship($other);
        $upstream = $this->relationship($client, ['direction' => 'we_use_provider']);
        $args = ['client_id' => $client->id, 'relationship_id' => $relationship->id];
        $this->grant($employee, $client, Tools::INDEX, 0);
        $this->grant($employee, $client, Tools::DETAIL, 0);
        $this->grant($machine, $client, Tools::DETAIL, $relationship->id);
        $this->invokeTool(Tools::DETAIL, $args, $employee)->assertForbidden();
        $this->invokeTool(Tools::DETAIL, $args, $machine)->assertForbidden();
        foreach ([Tools::DETAIL, Tools::CONTEXT, Tools::HEALTH, Tools::LINKS, Tools::LINK, Tools::EVENTS, Tools::EVENT] as $tool) {
            $this->grant($employee, $client, $tool, $relationship->id);
        }
        foreach ([$foreign, $upstream] as $notCustomerProvider) {
            $this->grant($employee, $client, Tools::DETAIL, $notCustomerProvider->id);
            $this->invokeTool(Tools::DETAIL, array_replace($args, ['relationship_id' => $notCustomerProvider->id]), $employee)->assertNotFound();
        }
        $this->invokeTool(Tools::DETAIL, array_replace($args, ['relationship_id' => $ungranted->id]), $employee)->assertForbidden();
        $this->invokeTool(Tools::INDEX, ['client_id' => $client->id], $employee)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $relationship->id)->assertJsonMissingPath('items.0.remote_base_url');
        $this->invokeTool(Tools::DETAIL, $args, $employee)->assertOk()->assertJsonPath('data.capabilities.ticket_sync', true)
            ->assertJsonMissingPath('data.credentials')->assertJsonMissingPath('data.ticket_policy');
        $this->invokeTool(Tools::CONTEXT, $args, $employee)->assertOk()->assertJsonPath('data.type', 'customer_provider');

        $ticket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Valid ticket'], $actor);
        $foreignTicket = app(StoreTicket::class)->handle(['client_id' => $other->id, 'subject' => 'Foreign ticket'], $actor);
        $ungrantedTicket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Ungrantable ticket'], $actor);
        $this->grant($employee, $client, 'nexum.tickets.get', $foreignTicket->id);
        $localLink = $this->link($relationship, $ticket);
        $foreignLink = $this->link($relationship, $foreignTicket);
        $this->link($relationship, $ungrantedTicket);
        $ungrantedLink = $this->link($ungranted, $ticket);
        $this->invokeTool(Tools::LINKS, $args, $employee)->assertOk()->assertJsonCount(0, 'items');
        $this->grant($employee, $client, 'nexum.tickets.get', $ticket->id);
        $this->invokeTool(Tools::LINKS, $args + ['limit' => 1], $employee)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $localLink->id)->assertJsonPath('next_after', null);
        $this->invokeTool(Tools::LINK, $args + ['sync_link_id' => $localLink->id], $employee)->assertOk()
            ->assertJsonPath('data.local_id', $ticket->id)->assertJsonMissingPath('data.remote_id');
        $this->invokeTool(Tools::LINK, $args + ['sync_link_id' => $foreignLink->id], $employee)->assertNotFound();

        $event = $this->event($relationship, $localLink, $ticket);
        $message = TicketMessage::create(['ticket_id' => $ticket->id, 'type' => 'customer_reply',
            'author_type' => 'external', 'metadata' => ['external_source' => $relationship->syncSource()],
            'visibility' => 'public', 'body' => 'Unreturned message']);
        $messageEvent = $this->event($relationship, $localLink, $message);
        $this->event($relationship, $localLink, TicketMessage::create(['ticket_id' => $ticket->id, 'type' => 'customer_reply',
            'author_type' => 'external', 'metadata' => ['external_source' => $foreign->syncSource()],
            'visibility' => 'public', 'body' => 'Mismatched sender message']));
        $this->event($relationship, $localLink, $foreignTicket);
        $this->event($relationship, $ungrantedLink, $ticket);
        $this->event($relationship, $foreignLink, $foreignTicket);
        $this->event($relationship, $localLink, $ticket, ['capability' => 'knowledge_sync']);
        $this->invokeTool(Tools::EVENTS, $args, $employee)->assertOk()->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.id', $event->id)->assertJsonPath('items.1.id', $messageEvent->id)
            ->assertJsonMissingPath('items.0.machine_identity')->assertJsonMissingPath('items.0.payload_checksum');
        $this->invokeTool(Tools::EVENT, $args + ['sync_event_id' => $messageEvent->id], $employee)->assertOk()->assertJsonPath('data.outcome', 'synced');
        $this->invokeTool(Tools::HEALTH, $args, $employee)->assertOk()->assertJsonPath('data.sync_link_count', 1)->assertJsonPath('data.sync_event_count', 2);

        $ticket->update(['metadata' => ['transfer_message_cutoff' => $message->id]]);
        $this->invokeTool(Tools::EVENT, $args + ['sync_event_id' => $messageEvent->id], $employee)->assertNotFound();
        $this->invokeTool(Tools::LINK, $args + ['sync_link_id' => $localLink->id], $employee)->assertNotFound();
        $actor->revokePermissionTo('relationships.view');
        $this->invokeTool(Tools::LINKS, $args, $employee)->assertForbidden();
    }

    public function test_eligible_content_requires_customer_article_document_and_site_grants(): void
    {
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        $employee = $this->bind();
        $actor = User::findOrFail($employee['X-Nexum-Expected-User']);
        $relationship = $this->relationship($client);
        $args = ['client_id' => $client->id, 'relationship_id' => $relationship->id];
        foreach ([Tools::DOCUMENTS, Tools::ARTICLES, Tools::LINKS, Tools::EVENTS] as $tool) {
            $this->grant($employee, $client, $tool, $relationship->id);
        }
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $category = Category::create(['name' => 'Fixture runbook', 'type' => 'documentation', 'slug' => 'fixture-runbook', 'is_active' => true]);
        $template = DocumentationTemplate::create(['category_id' => $category->id, 'name' => 'Fixture runbook', 'fields' => [], 'is_active' => true]);
        $payload = app(DocumentationApiPayload::class);
        $docFields = ['category_id' => $category->id, 'template_id' => $template->id, 'title' => 'Fixture runbook'];
        $document = Documentation::create($payload->createPayload($docFields + ['client_id' => $client->id, 'site_id' => $site->id]));
        $foreignDocument = Documentation::create($payload->createPayload($docFields + ['client_id' => $other->id]));
        $article = Article::create(['title' => 'Granted customer article', 'body_markdown' => 'Never returned',
            'visibility' => 'client-wide', 'status' => 'published', 'client_scope_id' => $client->id, 'owner_id' => $actor->id]);
        $publicArticle = Article::create(['title' => 'A global article', 'body_markdown' => 'Never returned',
            'visibility' => 'public', 'status' => 'published', 'owner_id' => $actor->id]);

        $docLink = $this->link($relationship, $document);
        $this->link($relationship, $foreignDocument);
        $articleLink = $this->link($relationship, $article);
        $this->link($relationship, $publicArticle);
        foreach ([$document, $foreignDocument] as $row) {
            $this->grant($employee, $client, AgentDocumentationRecords::GET, $row->id);
        }
        foreach ([$article, $publicArticle] as $row) {
            $this->grant($employee, $client, AgentKnowledgeArticles::ARTICLE, $row->id);
        }
        $this->event($relationship, $articleLink, $article, ['capability' => 'knowledge_sync']);
        $this->event($relationship, $docLink, $document, ['capability' => 'documentation_sync']);

        $this->invokeTool(Tools::ARTICLES, $args, $employee)->assertOk()->assertExactJson([
            'items' => [['id' => $article->id, 'title' => $article->title]], 'next_after' => null,
        ]);
        $this->invokeTool(Tools::DOCUMENTS, $args, $employee)->assertOk()->assertJsonCount(0, 'items');
        $this->invokeTool(Tools::LINKS, $args, $employee)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $articleLink->id);
        $this->grant($employee, $client, 'nexum.sites.get', $site->id);
        $this->invokeTool(Tools::DOCUMENTS, $args, $employee)->assertOk()->assertJsonPath('items.0.id', $document->id)->assertJsonCount(1, 'items');
        $this->invokeTool(Tools::EVENTS, $args, $employee)->assertOk()->assertJsonCount(2, 'items');
        $actor->revokePermissionTo('knowledge.view');
        $this->invokeTool(Tools::ARTICLES, $args, $employee)->assertForbidden();
        $this->invokeTool(Tools::EVENTS, $args, $employee)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.sync_link_id', $docLink->id);
    }

    private function relationship(Client $client, array $extra = []): NexumRelationship
    {
        return NexumRelationship::create($extra + ['client_id' => $client->id, 'name' => 'Fixture provider relationship',
            'status' => 'active', 'direction' => 'we_are_provider', 'relationship_type' => 'customer_provider',
            'remote_base_url' => 'https://example.test', 'capabilities' => ['ticket_sync' => true],
            'outbound_token_encrypted' => 'unreturned-fixture-secret']);
    }

    private function link(NexumRelationship $relationship, Model $source): NexumSyncLink
    {
        return $relationship->syncLinks()->create(['domain' => match (true) {
            $source instanceof Ticket => 'ticket', $source instanceof Documentation => 'documentation', default => 'knowledge',
        }, 'local_id' => $source->id, 'local_type' => $source::class, 'remote_id' => 'nonpublic-reference',
            'direction' => 'outbound', 'sync_status' => 'synced']);
    }

    private function event(NexumRelationship $relationship, NexumSyncLink $link, Model $source, array $extra = []): NexumSyncEvent
    {
        return $relationship->syncEvents()->create($extra + ['sync_link_id' => $link->id, 'local_type' => $source::class,
            'local_id' => $source->id, 'direction' => 'inbound', 'capability' => 'ticket_sync', 'event_type' => 'fixture',
            'outcome' => 'synced', 'machine_identity' => 'unreturned-identity', 'payload_checksum' => 'unreturned-checksum',
            'occurred_at' => now()]);
    }

    private function bind(string $kind = 'employee'): array
    {
        $id = (string) Str::uuid();
        $actor = User::factory()->create($kind === 'agent'
            ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE]);
        foreach (['relationships.view', 'relationships.manage', 'relationships.sync', 'ticket.view', 'documentation.view', 'knowledge.view', 'client.view'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('Relationship fixture', ['nexum.mcp.use'], now()->addHour());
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
