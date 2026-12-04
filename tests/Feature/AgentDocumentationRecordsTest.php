<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Core\User;
use App\Modules\CustomerPortal\Models\CustomerPortalAuditEvent;
use App\Modules\Documentation\Models\Documentation;
use App\Modules\Documentation\Models\DocumentationTemplate;
use App\Modules\Documentation\Support\DocumentationApiPayload;
use App\Modules\Integration\Support\AgentDocumentationRecords as Tools;
use App\Modules\Taxonomy\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentDocumentationRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_documents_enforce_native_employee_tenant_site_and_receipt_access(): void
    {
        Http::fake();
        Http::preventStrayRequests();
        Notification::fake();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $client = Client::factory()->create();
        $foreign = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id, 'name' => 'Fixture authorized site']);
        $ungrantedSite = ClientSite::factory()->create(['client_id' => $client->id, 'name' => 'Fixture restricted site']);
        $foreignSite = ClientSite::factory()->create(['client_id' => $foreign->id]);
        $category = Category::create(['name' => 'Fixture runbooks', 'type' => 'documentation', 'slug' => 'fixture-runbooks', 'is_active' => true]);
        $template = DocumentationTemplate::create(['category_id' => $category->id, 'name' => 'Fixture runbook', 'fields' => [], 'is_active' => true]);
        $employee = $this->bind('employee');
        $machine = $this->bind('agent');
        $customer = ['client_id' => $client->id];
        $form = ['category_id' => $category->id, 'template_id' => $template->id];
        foreach ([Tools::LIST, Tools::CONTEXT, Tools::SITES, Tools::CREATE, Tools::CREATE.'_receipt'] as $tool) {
            $this->grant($employee, $client, $tool, 0);
        }
        $this->grant($machine, $client, Tools::LIST, 0);
        $this->invokeTool(Tools::LIST, $customer, $machine)->assertForbidden();
        $this->invokeTool(Tools::CONTEXT, $customer, $employee)->assertOk()->assertJsonPath('scope_types', ['client', 'site']);
        $this->invokeTool(Tools::SITES, $customer, $employee)->assertOk()->assertExactJson(['items' => [], 'next_after' => null]);

        $create = $customer + $form + ['site_id' => $site->id, 'title' => 'Fixture document', 'content' => 'Syntetisk innhold.',
            'idempotency_key' => (string) Str::uuid()];
        $this->invokeTool(Tools::CREATE, $create, $employee)->assertForbidden();
        $this->grant($employee, $client, 'nexum.sites.get', $foreignSite->id);
        $this->invokeTool(Tools::CREATE, array_replace($create, ['site_id' => $foreignSite->id]), $employee)->assertNotFound();
        $this->grant($employee, $client, 'nexum.sites.get', $site->id);
        $this->invokeTool(Tools::SITES, $customer, $employee)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $site->id);
        $success = $this->invokeTool(Tools::CREATE, $create, $employee)->assertOk()->assertJsonPath('status', 'committed')->json();
        $document = Documentation::findOrFail($success['object_id']);
        $this->assertSame('site', $document->scope_type);
        $this->assertSame($site->id, (int) $document->site_id);
        $this->assertSame($client->id, (int) $document->workContext->client_id);
        $this->assertFalse($document->isPortalVisible());
        $this->invokeTool(Tools::CREATE, $create, $employee)->assertExactJson($success);
        $this->invokeTool(Tools::CREATE.'_receipt', $customer + ['scope_id' => $site->id, 'idempotency_key' => $create['idempotency_key']], $employee)
            ->assertExactJson($success);
        $this->assertDatabaseCount('documentations', 1);

        $payload = app(DocumentationApiPayload::class);
        $siteDocument = Documentation::create($payload->createPayload($customer + $form + ['site_id' => $ungrantedSite->id, 'title' => 'Fixture restricted']));
        $foreignDocument = Documentation::create($payload->createPayload($form + ['client_id' => $foreign->id, 'title' => 'Fixture foreign']));
        $corrupt = Documentation::create($payload->createPayload($customer + $form + ['title' => 'Fixture mismatched context']));
        $corrupt->forceFill(['work_context_id' => $foreignDocument->work_context_id])->save();
        $this->invokeTool(Tools::LIST, $customer + ['q' => 'Fixture', 'limit' => 1], $employee)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $document->id)->assertJsonPath('next_after', null);
        $target = $customer + ['documentation_id' => $document->id];
        $this->invokeTool(Tools::GET, $target, $employee)->assertForbidden();
        foreach ([$document, $siteDocument, $foreignDocument, $corrupt] as $record) {
            $this->grant($employee, $client, Tools::GET, $record->id);
        }
        $this->invokeTool(Tools::GET, array_replace($target, ['documentation_id' => $siteDocument->id]), $employee)->assertForbidden();
        $this->invokeTool(Tools::GET, array_replace($target, ['documentation_id' => $foreignDocument->id]), $employee)->assertNotFound();
        $this->invokeTool(Tools::GET, array_replace($target, ['documentation_id' => $corrupt->id]), $employee)->assertNotFound();

        $document->update(['data_json' => ['content' => 'Syntetisk innhold.', 'private_field' => 'Unreturned fixture']]);
        $detail = $this->invokeTool(Tools::GET, $target + ['offset' => 10], $employee)->assertOk()->assertJsonPath('content', 'innhold.')
            ->assertJsonMissingPath('fields')->assertJsonMissingPath('template_snapshot')->json();
        $native = User::findOrFail((int) $employee['X-Nexum-Expected-User'])->createToken('Native documentation fixture', ['knowledge.read'], now()->addHour());
        Auth::forgetGuards();
        $this->getJson('/api/v1/knowledge/documentations/'.$document->id, ['Authorization' => 'Bearer '.$native->plainTextToken])
            ->assertOk()->assertHeader('ETag', '"'.$detail['revision'].'"');

        foreach ([Tools::EDIT, Tools::EDIT.'_receipt', Tools::HIDE, Tools::ARCHIVE, Tools::ARCHIVE.'_receipt'] as $tool) {
            $this->grant($employee, $client, $tool, $document->id);
        }
        $edit = $target + ['expected_revision' => $detail['revision'], 'idempotency_key' => (string) Str::uuid(), 'content' => 'Endret innhold.'];
        $this->invokeTool(Tools::EDIT, array_replace($edit, ['expected_revision' => str_repeat('0', 64)]), $employee)->assertConflict();
        $this->invokeTool(Tools::EDIT, $edit + ['site_id' => $ungrantedSite->id], $employee)->assertUnprocessable();
        $edited = $this->invokeTool(Tools::EDIT, $edit, $employee)->assertOk()->json();
        $this->invokeTool(Tools::EDIT, $edit, $employee)->assertExactJson($edited);
        $this->assertSame('Unreturned fixture', $document->refresh()->data_json['private_field']);
        $this->assertSame('Endret innhold.', $document->data_json['content']);

        $document->update(['portal_visible_at' => now()]);
        $published = $this->invokeTool(Tools::GET, $target, $employee)->assertOk()->json('revision');
        $visibility = $target + ['expected_revision' => $published, 'idempotency_key' => (string) Str::uuid()];
        $this->invokeTool(Tools::EDIT, $visibility + ['title' => 'Blocked while published'], $employee)->assertConflict();
        $this->invokeTool(Tools::ARCHIVE, $visibility, $employee)->assertConflict();
        $hidden = $this->invokeTool(Tools::HIDE, $visibility, $employee)->assertOk()->assertJsonPath('data.portal_visible', false)->json();
        $this->invokeTool(Tools::HIDE, $visibility, $employee)->assertExactJson($hidden);
        $this->assertSame(1, CustomerPortalAuditEvent::query()->where('client_id', $client->id)
            ->where('event', 'portal_documentation_visibility_disabled')->count());
        $archive = $target + ['expected_revision' => $hidden['data']['revision'], 'idempotency_key' => (string) Str::uuid()];
        $archived = $this->invokeTool(Tools::ARCHIVE, $archive, $employee)->assertOk()->assertJsonPath('data.archived', true)->json();
        $this->invokeTool(Tools::ARCHIVE, $archive, $employee)->assertExactJson($archived);
        $this->invokeTool(Tools::GET, $target, $employee)->assertNotFound();
        $receipt = $customer + ['scope_id' => $document->id, 'idempotency_key' => $archive['idempotency_key']];
        $this->invokeTool(Tools::ARCHIVE.'_receipt', $receipt, $employee)->assertExactJson($archived);
        DB::table('mcp_tool_grants')->where('principal_id', $employee['X-Nexum-Principal'])->where('tool', 'nexum.sites.get')
            ->where('object_id', $site->id)->delete();
        $this->invokeTool(Tools::ARCHIVE.'_receipt', $receipt, $employee)->assertForbidden();
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    private function bind(string $kind): array
    {
        $id = (string) Str::uuid();
        $attributes = $kind === 'agent'
            ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE];
        $actor = User::factory()->create($attributes);
        foreach (['documentation.view', 'documentation.create', 'documentation.update', 'documentation.delete', 'client.view'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('Documentation fixture', ['nexum.mcp.use'], now()->addHour());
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
