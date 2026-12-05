<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Contact\Actions\StoreContact;
use App\Modules\Contact\Models\Contact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentContactsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Client $client;

    private string $principal;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Notification::fake();
        $organization = (string) Str::uuid();
        $this->principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $this->actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $this->allow('client.view', 'contact.view', 'contact.create');
        $token = $this->actor->createToken('synthetic customer contacts', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $this->principal, 'user_id' => $this->actor->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $this->headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $this->principal, 'X-Nexum-Expected-Kind' => 'employee',
            'X-Nexum-Expected-User' => (string) $this->actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $this->client = Client::factory()->create(['name' => 'Fixture customer']);
    }

    public function test_contact_search_and_lookup_use_only_canonical_contacts_and_the_current_customer(): void
    {
        $site = $this->client->sites()->create(['name' => 'Fixture site', 'is_default' => true]);
        $foreign = Client::factory()->create(['name' => 'Other customer']);
        $foreignSite = $foreign->sites()->create(['name' => 'Other site', 'is_default' => true]);
        $own = $this->contact($this->client, ['display_name' => 'Visible fixture', 'email' => 'here@example.test', 'job_title' => 'Local technician']);
        $other = $this->contact($foreign, ['display_name' => 'Foreign fixture', 'phone' => '+4798765432', 'job_title' => 'Foreign title']);
        $own->relations()->create(['related_type' => $foreign->getMorphClass(), 'related_id' => $foreign->id, 'relation_type' => 'manager']);
        $own->relations()->create(['related_type' => $foreignSite->getMorphClass(), 'related_id' => $foreignSite->id, 'relation_type' => 'manager']);
        foreach (['search', 'form_context', 'lookup', 'duplicate_matches', 'statistics'] as $tool) {
            $this->grant($tool);
        }
        $this->grant('profile', $own->id);
        $this->grant('profile', $other->id);
        $this->callTool('search')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $own->id)->assertDontSee('Foreign fixture');
        $this->callTool('search', ['q' => 'Foreign fixture'])->assertOk()->assertJsonPath('total', 0);
        $this->callTool('search', ['site_id' => $foreignSite->id])->assertNotFound();
        $this->callTool('profile', ['contact_id' => $own->id])->assertOk()->assertJsonPath('data.primary_email', 'here@example.test')
            ->assertJsonCount(2, 'data.relations')->assertJsonMissingPath('data.compatibility')->assertDontSee('manager');
        $this->callTool('profile', ['contact_id' => $other->id])->assertNotFound();
        $this->callTool('form_context')->assertOk()->assertJsonPath('data.client.id', $this->client->id)->assertJsonPath('data.site.id', $site->id)
            ->assertJsonMissingPath('data.defaults.send_portal_invitation_by_default');
        $this->callTool('lookup', ['kind' => 'clients'])->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $this->client->id);
        $this->callTool('lookup', ['kind' => 'sites'])->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $site->id);
        $this->callTool('lookup', ['kind' => 'titles'])->assertOk()->assertJsonPath('items.0', 'Local technician')->assertDontSee('Foreign title');
        $this->callTool('statistics')->assertOk()->assertJsonPath('data.total', 1);
        $this->callTool('duplicate_matches', ['email' => 'HERE@example.test', 'phone' => '98765432'])->assertOk()->assertJsonPath('ambiguous', false)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id)->assertDontSee('Foreign fixture');
        $this->callTool('duplicate_matches', ['phone' => '004798765432'])->assertOk()->assertJsonCount(0, 'data');
        Auth::forgetGuards();
        $this->getJson('/api/v1/contacts?client_id='.$this->client->id, $this->headers)->assertForbidden();
    }

    public function test_contact_creation_uses_a_rolled_back_preview_and_durable_owned_receipt(): void
    {
        $site = $this->client->sites()->create(['name' => 'Fixture site', 'is_default' => true]);
        $foreign = Client::factory()->create();
        $foreignSite = $foreign->sites()->create(['name' => 'Foreign site']);
        $existing = $this->contact($foreign, ['display_name' => 'Existing canonical contact', 'email' => 'existing@example.test']);
        foreach (['preview_create', 'create', 'create_receipt'] as $tool) {
            $this->grant($tool);
        }
        $payload = ['display_name' => 'New fixture contact', 'email' => 'new@example.test', 'site_id' => $site->id];
        $this->callTool('preview_create', $payload)->assertForbidden();
        $this->allow('contact.update');
        $this->callTool('preview_create', array_replace($payload, ['site_id' => $foreignSite->id]))->assertNotFound();
        $this->callTool('preview_create', array_replace($payload, ['email' => 'existing@example.test']))->assertConflict()->assertDontSee($existing->display_name);
        $preview = $this->callTool('preview_create', $payload)->assertOk()->assertJsonPath('dry_run', true)
            ->assertJsonPath('data.display_name', 'New fixture contact')->assertJsonMissingPath('data.id')->json();
        $this->assertDatabaseCount('contacts', 1);
        $this->assertDatabaseCount('mcp_operation_receipts', 0);
        $ref = ['idempotency_key' => (string) Str::uuid()];
        $apply = $payload + $ref + ['expected_revision' => $preview['revision']];
        $this->callTool('create', $apply + ['send_customer_portal_invitation' => true])->assertUnprocessable();
        $this->callTool('create', array_replace($apply, ['display_name' => 'Stale proposed contact']))->assertStatus(412);
        $created = $this->callTool('create', $apply)->assertOk()->assertJsonPath('status', 'committed')->json();
        $id = $created['object_id'];
        $this->callTool('create', $apply)->assertOk()->assertJsonPath('receipt_id', $created['receipt_id'])->assertJsonPath('object_id', $id);
        $this->callTool('create_receipt', $ref)->assertOk()->assertJsonPath('receipt_id', $created['receipt_id']);
        $this->assertDatabaseCount('contacts', 2);
        $this->assertDatabaseHas('client_users', ['contact_id' => $id, 'client_site_id' => $site->id]);
        $this->assertDatabaseHas('activity_log', ['subject_id' => $id, 'log_name' => 'contact', 'event' => 'contact.created', 'causer_id' => $this->actor->id]);
        $this->assertDatabaseCount('customer_portal_invitations', 0);
        $this->assertDatabaseCount('contact_api_commands', 0);
        $this->assertSame('Existing canonical contact', $existing->fresh()->display_name);
        $this->actor->revokePermissionTo('contact.update');
        $this->callTool('create_receipt', $ref)->assertForbidden();
        Http::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_contact_updates_keep_customer_relations_and_block_cross_owner_or_provider_edits(): void
    {
        $this->allow('contact.update');
        $site = $this->client->sites()->create(['name' => 'Fixture site', 'is_default' => true]);
        $foreign = Client::factory()->create();
        $own = $this->contact($this->client, ['display_name' => 'Editable name', 'email' => 'same@example.test']);
        foreach (['profile', 'update', 'update_receipt'] as $tool) {
            $this->grant($tool, $own->id);
        }
        $reference = ['contact_id' => $own->id];
        $profile = $this->callTool('profile', $reference)->assertOk()->json('data');
        $args = $reference + ['job_title' => 'Updated title', 'expected_revision' => $profile['revision'], 'idempotency_key' => (string) Str::uuid()];
        $this->callTool('update', $args + ['site_id' => $site->id])->assertUnprocessable();
        $saved = $this->callTool('update', $args)->assertOk()->assertJsonPath('object_id', $own->id)->json();
        $this->callTool('update', $args)->assertOk()->assertJsonPath('receipt_id', $saved['receipt_id']);
        $this->callTool('update_receipt', ['scope_id' => $own->id, 'idempotency_key' => $args['idempotency_key']])->assertOk()->assertJsonPath('receipt_id', $saved['receipt_id']);
        $this->assertSame('Updated title', $own->fresh()->job_title);
        $this->assertSame('same@example.test', $own->emails()->firstOrFail()->email);
        $this->assertDatabaseHas('client_users', ['contact_id' => $own->id, 'client_site_id' => $site->id]);
        $this->callTool('update', array_replace($args, ['idempotency_key' => (string) Str::uuid()]))->assertStatus(412);

        $foreignLink = $own->relations()->create(['related_type' => $foreign->getMorphClass(), 'related_id' => $foreign->id, 'relation_type' => 'contact']);
        $newArgs = array_replace($args, ['expected_revision' => $this->callTool('profile', $reference)->assertOk()->json('data.revision'),
            'idempotency_key' => (string) Str::uuid(), 'job_title' => 'Forbidden']);
        $this->callTool('update', $newArgs)->assertConflict();
        $this->callTool('update_receipt', ['scope_id' => $own->id, 'idempotency_key' => $args['idempotency_key']])->assertConflict();
        $foreignLink->delete();
        $own->externalRefs()->create(['source' => 'fixture', 'external_id' => 'fake-provider-reference']);
        $this->callTool('update', $newArgs)->assertConflict();
        $this->assertSame('Updated title', $own->fresh()->job_title);
        $this->assertDatabaseCount('mcp_operation_receipts', 1);
    }

    private function contact(Client $client, array $fields): Contact
    {
        return app(StoreContact::class)->handle($fields + ['client_id' => $client->id]);
    }

    private function allow(string ...$permissions): void
    {
        $this->actor->givePermissionTo(array_map(fn ($permission) => Permission::findOrCreate($permission, 'web'), $permissions));
    }

    private function grant(string $tool, int $object = 0): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $this->principal, 'client_id' => $this->client->id,
            'object_id' => $object, 'tool' => 'nexum.contacts.'.$tool]);
    }

    private function callTool(string $tool, array $args = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/nexum.contacts.'.$tool,
            ['arguments' => $args + ['client_id' => $this->client->id]], $this->headers);
    }
}
