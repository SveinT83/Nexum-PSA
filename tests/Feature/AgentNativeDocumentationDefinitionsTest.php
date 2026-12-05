<?php

namespace Tests\Feature;

use App\Models\Core\User;
use App\Modules\Documentation\Models\DocumentationTemplate;
use App\Modules\Taxonomy\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentNativeDocumentationDefinitionsTest extends TestCase
{
    use RefreshDatabase;

    private const PREFIX = 'nexum.org.knowledge.documentation_';

    private const CATEGORY_PATH = '/api/v1/knowledge/documentation-categories';

    private const TEMPLATE_PATH = '/api/v1/knowledge/documentation-templates';

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        Queue::fake();
        Http::fake();
        Http::preventStrayRequests();
    }

    public function test_category_create_reads_and_both_updates_use_real_native_rights_etag_and_receipts(): void
    {
        [$employee, $caller, $id] = $this->bound('employee', ['integration.mcp.request', 'documentation.view', 'taxonomy.manage_categories']);
        $token = $employee->createToken('Synthetic native category fixture', ['knowledge.read', 'knowledge.create', 'knowledge.update'])->plainTextToken;
        $headers = $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$token];
        $tools = ['categories.index.get', 'categories.show.get', 'categories.store.post', 'categories.update.put', 'categories.update.patch'];
        $this->grant($caller, $id, $tools);

        $create = ['body' => ['name' => 'Synthetic documentation definition', 'description' => 'Organization category'],
            'idempotency_key' => 'test-documentation-category-create'];
        $created = $this->invoke('categories.store.post', $create, $headers)->assertOk()->assertJsonPath('status', 201)
            ->assertJsonPath('body.data.type', 'documentation')->assertJsonPath('body.replayed', false);
        $category = $created->json('body.data.id');
        $nativeId = $created->json('body.operation_id');
        $this->assertSame($nativeId, $created->json('headers.X-Operation-Id'));
        $this->native('POST', self::CATEGORY_PATH, $create['body'], $token, ['Idempotency-Key' => $create['idempotency_key']])
            ->assertCreated()->assertJsonPath('operation_id', $nativeId)->assertJsonPath('replayed', true);
        $this->invoke('categories.store.post', $create + ['receipt_only' => true], $headers)
            ->assertOk()->assertJsonPath('receipt_id', $created->json('receipt_id'))->assertJsonPath('body.data.id', $category);

        $foreign = Category::query()->create(['name' => 'Synthetic non-documentation category', 'type' => Category::TYPE_EMAIL, 'is_active' => true]);
        $index = $this->invoke('categories.index.get', ['query' => ['q' => 'Synthetic', 'page' => 1, 'per_page' => 10]], $headers)->assertOk()
            ->assertJsonCount(1, 'body.data')->assertJsonPath('body.data.0.id', $category);
        $this->native('GET', self::CATEGORY_PATH.'?q=Synthetic&page=1&per_page=10', [], $token)->assertExactJson($index->json('body'));
        $path = ['category' => $category];
        $nativePath = self::CATEGORY_PATH.'/'.$category;
        $show = $this->invoke('categories.show.get', ['path' => $path], $headers)->assertOk();
        $original = $this->native('GET', $nativePath, [], $token)->assertOk();
        $original->assertExactJson($show->json('body'));
        $etag = $original->headers->get('ETag');
        $this->assertSame($etag, $show->json('headers.ETag'));
        $this->invoke('categories.show.get', ['path' => ['category' => $foreign->id]], $headers)->assertNotFound();

        $args = ['path' => $path, 'headers' => ['If-Match' => $etag],
            'body' => ['description' => 'Updated reusable definition'], 'idempotency_key' => 'test-documentation-category-put'];
        $updated = $this->invoke('categories.update.put', $args, $headers)->assertOk()->assertJsonPath('body.data.description', 'Updated reusable definition');
        $this->native('PUT', $nativePath, $args['body'], $token, $args['headers'] + ['Idempotency-Key' => $args['idempotency_key']])
            ->assertOk()->assertJsonPath('operation_id', $updated->json('body.operation_id'))->assertJsonPath('replayed', true);
        $patch = ['path' => $path, 'headers' => ['If-Match' => $etag], 'body' => ['name' => 'Revised category name'],
            'idempotency_key' => 'test-documentation-category-patch'];
        $this->invoke('categories.update.patch', $patch, $headers)->assertStatus(412);
        $patch['headers']['If-Match'] = $updated->json('headers.ETag');
        $this->invoke('categories.update.patch', $patch, $headers)->assertOk()->assertJsonPath('body.data.name', 'Revised category name')
            ->assertJsonPath('body.data.description', 'Updated reusable definition');
        $this->assertSame('Revised category name', Category::query()->findOrFail($category)->name);
        $employee->revokePermissionTo('taxonomy.manage_categories');
        $this->assertNotContains(self::PREFIX.'categories.update.patch', $this->catalogue($headers));
        $this->invoke('categories.update.patch', $patch + ['receipt_only' => true], $headers)->assertForbidden();
        $this->invoke('categories.index.get', ['query' => ['include_inactive' => true]], $headers)->assertForbidden();
        $this->invoke('categories.show.get', ['path' => $path], $headers)->assertOk();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_template_reads_project_structure_only_and_keep_original_employee_scope(): void
    {
        [$employee, $caller, $id] = $this->bound('employee', ['integration.mcp.request', 'documentation.manage_templates']);
        $token = $employee->createToken('Synthetic native template fixture', ['knowledge.read'])->plainTextToken;
        $headers = $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$token];
        $this->grant($caller, $id, ['templates.index.get']);
        $category = Category::query()->create(['name' => 'Synthetic definition category', 'type' => 'documentation', 'is_active' => true]);
        $fields = [
            ['Name' => 'notes', 'labelName' => 'Notes', 'type' => 'textarea', 'layout' => null,
                'value' => 'legacy private value', 'options' => ['legacy private option'], 'default' => 'legacy private default'],
            ['Name' => ['unexpected' => 'nested private name'], 'labelName' => ['unexpected' => 'nested private label'],
                'type' => ['nested private type'], 'layout' => ['unexpected' => 'nested private layout']],
        ];
        $template = DocumentationTemplate::query()->create(['category_id' => $category->id, 'name' => 'Synthetic reusable schema',
            'is_active' => true, 'fields' => $fields]);
        $path = ['documentationTemplate' => $template->id];
        $nativePath = self::TEMPLATE_PATH.'/'.$template->id;
        $this->native('GET', $nativePath, [], $token)->assertOk()->assertJsonPath('data.fields.0.value', 'legacy private value')
            ->assertJsonPath('data.fields.1.labelName.unexpected', 'nested private label');
        $this->invoke('templates.show.get', ['path' => $path], $headers)->assertForbidden();
        $this->grant($caller, $id, ['templates.show.get']);
        $expected = [
            ['Name' => 'notes', 'labelName' => 'Notes', 'type' => 'textarea', 'layout' => null],
            ['Name' => null, 'labelName' => null, 'type' => null, 'layout' => null],
        ];
        $read = $this->invoke('templates.show.get', ['path' => $path], $headers)->assertOk()->assertJsonPath('body.data.category.id', $category->id)
            ->assertJsonMissingPath('body.data.revision')->assertDontSee('legacy private')->assertDontSee('nested private');
        $this->assertSame($expected, $read->json('body.data.fields'));
        $index = $this->invoke('templates.index.get', ['query' => ['category_id' => $category->id]], $headers)->assertOk()
            ->assertJsonCount(1, 'body.data')->assertJsonPath('body.data.0.id', $template->id)
            ->assertDontSee('legacy private')->assertDontSee('nested private');
        $this->assertSame($expected, $index->json('body.data.0.fields'));
        $this->assertSame($fields, $template->fresh()->fields);
        $this->assertNotContains(self::PREFIX.'templates.store.post', $this->catalogue($headers));
        $wrongAbility = $employee->createToken('Wrong native scope fixture', ['knowledge.update']);
        $this->invoke('templates.show.get', ['path' => $path], ['X-Nexum-Native-Bearer' => 'Bearer '.$wrongAbility->plainTextToken] + $headers)->assertForbidden();
        [$agent, $agentCaller, $agentId] = $this->bound('agent', ['integration.mcp.request', 'documentation.manage_templates']);
        $this->mcp('POST', 'organization-requests', $agentCaller, $this->grantPayload($agentId, 'templates.show.get', (string) Str::uuid()))->assertUnprocessable();
        $agentToken = $agent->createToken('Synthetic machine scope', ['knowledge.read']);
        $this->invoke('templates.show.get', ['path' => $path], $agentCaller + ['X-Nexum-Native-Bearer' => 'Bearer '.$agentToken->plainTextToken])->assertForbidden();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    private function grant(array $caller, string $target, array $tools): void
    {
        [, $approver] = $this->bound('approver', ['integration.mcp.approve']);
        [, $provisioner] = $this->bound('provisioner', ['integration.mcp.provision']);
        foreach ($tools as $tool) {
            $id = (string) Str::uuid();
            $this->mcp('POST', 'organization-requests', $caller, $this->grantPayload($target, $tool, $id))->assertOk();
            $this->mcp('POST', 'requests/'.$id.'/approve', $approver)->assertOk();
            $this->mcp('POST', 'requests/'.$id.'/apply', $provisioner)->assertOk();
        }
    }

    private function grantPayload(string $target, string $tool, string $id): array
    {
        return ['request_id' => $id, 'target_id' => $target, 'tool_name' => self::PREFIX.$tool,
            'operation' => 'grant', 'grant_expires_at' => now()->addMinutes(10)->toRfc3339String()];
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
        $token = $actor->createToken('Synthetic MCP fixture', [$ability], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'kind' => $kind, 'department' => 'documentation-test',
            'organization_id' => config('agent-access.organization_id'), 'environment' => 'test', 'user_id' => $actor->id,
            'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id], $id];
    }

    private function native(string $method, string $path, array $body, string $token, array $headers = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->json($method, $path, $body, ['Authorization' => 'Bearer '.$token] + $headers);
    }

    private function catalogue(array $headers): array
    {
        return array_column($this->mcp('GET', 'catalogue', $headers)->assertOk()->json('tools'), 'name');
    }

    private function invoke(string $tool, array $args, array $headers): TestResponse
    {
        return $this->mcp('POST', 'tools/'.self::PREFIX.$tool, $headers, ['arguments' => $args]);
    }

    private function mcp(string $method, string $path, array $headers, array $data = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->json($method, '/api/v1/agent-access/'.$path, $data, $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
