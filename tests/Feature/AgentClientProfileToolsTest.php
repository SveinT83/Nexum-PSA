<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientUser;
use App\Models\Core\User;
use App\Models\System\Integrations\Integration;
use App\Modules\Clients\Support\ClientRevision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentClientProfileToolsTest extends TestCase
{
    use RefreshDatabase;

    private string $principal;

    private User $actor;

    private Client $client;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $organization = (string) Str::uuid();
        $this->principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $this->actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach (['client.view', 'client.update', 'client.manage_settings', 'client.delete', 'integration.mcp.request'] as $permission) {
            $this->actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $this->actor->createToken('synthetic client profile fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $this->principal, 'user_id' => $this->actor->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $this->headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $this->principal,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $this->actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $this->client = Client::factory()->create(['client_number' => '41093', 'org_no' => '987654321', 'notes' => 'Existing private note']);
    }

    public function test_profile_and_settings_preserve_provider_binding_and_use_durable_local_receipts(): void
    {
        foreach (['clients.profile', 'clients.update_profile', 'clients.settings', 'clients.update_settings'] as $tool) {
            $this->grant($tool);
        }
        $provider = Integration::create(['name' => 'Synthetic RMM', 'type' => 'rmm', 'status' => 'active']);
        $link = $this->client->rmmLinks()->create(['integration_id' => $provider->id, 'external_id' => 'synthetic-provider-link']);
        $foreign = Client::factory()->create();
        $this->callTool('clients.profile', ['client_id' => $foreign->id])->assertForbidden();
        $profile = $this->callTool('clients.profile')->assertOk()->assertJsonPath('org_no', '987654321')
            ->assertJsonMissingPath('notes')->assertJsonMissingPath('rmm')->json();
        $profileArgs = ['name' => 'Fixture local profile', 'website' => 'https://example.test', 'expected_revision' => $profile['revision'],
            'idempotency_key' => (string) Str::uuid()];
        $this->callTool('clients.update_profile', $profileArgs + ['client_number' => '41091'])->assertUnprocessable();
        $saved = $this->callTool('clients.update_profile', $profileArgs)->assertOk()->assertJsonPath('data.name', 'Fixture local profile')
            ->assertJsonPath('data.client_number', '41093')->assertJsonPath('replayed', false)->json();
        $this->callTool('clients.update_profile', $profileArgs)->assertOk()->assertJsonPath('operation_id', $saved['operation_id'])->assertJsonPath('replayed', true);
        $this->callTool('clients.update_profile', array_replace($profileArgs, ['idempotency_key' => (string) Str::uuid(), 'name' => 'Stale edit']))->assertConflict();
        $this->assertDatabaseHas('client_api_commands', ['id' => $saved['operation_id'], 'client_id' => $this->client->id, 'state' => 'completed']);

        $settings = $this->callTool('clients.settings')->assertOk()->assertJsonPath('notes', 'Existing private note')
            ->assertJsonPath('rmm_configured', true)->assertDontSee('synthetic-provider-link')->assertJsonMissingPath('custom_fields')->json();
        $settingsArgs = ['name' => 'Fixture local profile', 'notes' => null, 'billing_email' => 'billing@example.test',
            'expected_revision' => $settings['revision'], 'idempotency_key' => (string) Str::uuid()];
        $this->callTool('clients.update_settings', $settingsArgs + ['rmm_external_id' => 'forbidden-target'])->assertUnprocessable();
        $updated = $this->callTool('clients.update_settings', $settingsArgs)->assertOk()->assertJsonPath('data.notes', null)
            ->assertJsonPath('data.billing_email', 'billing@example.test')->assertJsonPath('data.org_no', '987654321')->json();
        $this->callTool('clients.update_settings', $settingsArgs)->assertOk()->assertJsonPath('operation_id', $updated['operation_id'])->assertJsonPath('replayed', true);
        $this->assertSame('synthetic-provider-link', $link->fresh()->external_id);
        $this->assertDatabaseCount('client_api_commands', 2);
        $this->actor->revokePermissionTo('client.manage_settings');
        $this->callTool('clients.settings')->assertForbidden();
        $this->callTool('clients.update_settings', $settingsArgs)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_site_lookup_and_delete_preserve_default_sites_linked_records_and_customer_scope(): void
    {
        $default = $this->client->sites()->create(['name' => 'Default office', 'city' => 'Trondheim', 'is_default' => true]);
        $branch = $this->client->sites()->create(['name' => 'Branch', 'city' => 'StjorDal', 'address' => 'Fixture address']);
        $linked = $this->client->sites()->create(['name' => 'Linked office']);
        $contact = ClientUser::factory()->create(['client_site_id' => $linked->id]);
        $foreign = Client::factory()->create()->sites()->create(['name' => 'Foreign Site']);
        $this->grant('sites.index');
        $this->grant('sites.context');
        $this->grant('sites.delete');
        $this->callTool('sites.index', ['q' => 'Fixture address'])->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $branch->id);
        $this->callTool('sites.index', ['q' => 'Foreign Site'])->assertOk()->assertJsonCount(0, 'items');
        $this->callTool('sites.context', ['site_id' => $foreign->id])->assertNotFound();
        $site = $this->callTool('sites.context', ['site_id' => $branch->id])->assertOk()->assertJsonPath('default_site_id', $default->id)->json();
        $delete = ['site_id' => $branch->id, 'expected_revision' => $site['revision'], 'idempotency_key' => (string) Str::uuid(), 'confirm_delete' => true];
        $this->callTool('sites.delete', $delete)->assertForbidden();
        foreach ([$default, $branch, $linked, $foreign] as $record) {
            $this->grant('sites.delete', $record->id);
        }
        $this->callTool('sites.delete', array_replace($delete, ['site_id' => $foreign->id, 'expected_revision' => ClientRevision::of($foreign)]))->assertNotFound();
        $this->callTool('sites.delete', array_replace($delete, ['site_id' => $default->id, 'expected_revision' => ClientRevision::of($default)]))->assertConflict();
        $this->callTool('sites.delete', array_replace($delete, ['site_id' => $linked->id, 'expected_revision' => ClientRevision::of($linked)]))->assertConflict();
        $this->callTool('sites.delete', array_replace($delete, ['confirm_delete' => false]))->assertUnprocessable();
        $this->callTool('sites.delete', array_replace($delete, ['expected_revision' => str_repeat('0', 64)]))->assertConflict();
        $deleted = $this->callTool('sites.delete', $delete)->assertOk()->assertJsonPath('data.deleted', true)->json();
        $this->callTool('sites.delete', $delete)->assertOk()->assertJsonPath('operation_id', $deleted['operation_id'])->assertJsonPath('replayed', true);
        $this->assertDatabaseMissing('client_sites', ['id' => $branch->id]);
        $this->assertDatabaseHas('client_users', ['id' => $contact->id, 'client_site_id' => $linked->id]);
        $this->assertDatabaseHas('client_api_commands', ['id' => $deleted['operation_id'], 'client_id' => $this->client->id, 'state' => 'completed']);
        $this->assertDatabaseCount('client_api_commands', 1);
    }

    private function grant(string $tool, int $site = 0): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $this->principal, 'client_id' => $this->client->id,
            'object_id' => $site, 'tool' => 'nexum.'.$tool]);
    }

    private function callTool(string $tool, array $arguments = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/nexum.'.$tool,
            ['arguments' => $arguments + ['client_id' => $this->client->id]], $this->headers);
    }
}
