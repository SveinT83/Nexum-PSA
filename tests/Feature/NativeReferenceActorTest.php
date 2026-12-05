<?php

namespace Tests\Feature;

use App\Models\Core\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class NativeReferenceActorTest extends TestCase
{
    use RefreshDatabase;

    public function test_taxonomy_accepts_an_individually_scoped_native_token_for_a_managed_actor(): void
    {
        $actor = $this->machine(['taxonomy.view', 'taxonomy.manage_categories', 'taxonomy.manage_tags']);
        $token = $actor->createToken('Synthetic managed taxonomy', ['taxonomy.read', 'taxonomy.create', 'taxonomy.update', 'taxonomy.delete'])->plainTextToken;
        $readOnly = $actor->createToken('Synthetic taxonomy read', ['taxonomy.read'])->plainTextToken;
        $unrelated = $actor->createToken('Synthetic unrelated scope', ['tickets.read'])->plainTextToken;

        foreach (['categories' => 'category', 'tags' => 'tag'] as $collection => $singular) {
            $path = '/api/v1/taxonomy/'.$collection;
            $label = 'Synthetic managed '.$singular;
            $id = $this->native('POST', $path, $token, ['name' => $label])->assertCreated()->json('data.id');
            $this->native('GET', $path, $readOnly)->assertOk()->assertJsonPath('data.0.id', $id);
            $this->native('GET', $path.'/'.$id, $token)->assertOk()->assertJsonPath('data.name', $label);
            $this->native('PUT', $path.'/'.$id, $token, ['name' => $label.' put'])->assertOk()
                ->assertJsonPath('data.name', $label.' put');
            $this->native('PATCH', $path.'/'.$id, $token, ['name' => $label.' patch'])->assertOk()
                ->assertJsonPath('data.name', $label.' patch');

            $this->native('GET', $path.'/'.$id, $unrelated)->assertForbidden();
            $this->native('POST', $path, $readOnly, ['name' => 'Unapproved create'])->assertForbidden();
            $this->native('PATCH', $path.'/'.$id, $readOnly, ['name' => 'Unapproved update'])->assertForbidden();
            $this->native('DELETE', $path.'/'.$id, $readOnly)->assertForbidden();
            $this->native('DELETE', $path.'/'.$id, $token)->assertNoContent();
            $this->assertSoftDeleted($collection, ['id' => $id]);
        }
    }

    public function test_native_internal_domains_continue_to_require_an_active_actor(): void
    {
        $actor = $this->machine(['task.manage_settings', 'ticket.manage_settings', 'customfield.manage_settings', 'commercial.service_manage']);
        $token = $actor->createToken('Synthetic active-only check', ['tasks.settings.read', 'tasks.settings.update',
            'tickets.settings.read', 'tickets.settings.update', 'tickets.catalogs.read', 'tickets.catalogs.manage',
            'custom-fields.read', 'custom-fields.create', 'commercial.read', 'commercial.create'])->plainTextToken;

        foreach (['task-settings', 'task-settings/context/statuses', 'ticket-settings', 'ticket-settings/context/categories',
            'ticket-types', 'custom-fields', 'custom-fields/context', 'commercial/services'] as $path) {
            $this->native('GET', '/api/v1/'.$path, $token)->assertForbidden();
        }
        $this->native('POST', '/api/v1/task-settings/initialize', $token)->assertForbidden();
        $this->native('PUT', '/api/v1/ticket-settings/solution-policy', $token, ['allow_internal_solution_notes' => true])->assertForbidden();
        $this->native('POST', '/api/v1/ticket-types', $token, ['name' => 'Synthetic hidden write'])->assertForbidden();
        $this->native('POST', '/api/v1/custom-fields', $token, ['model_type' => 'ticket', 'key' => 'synthetic_deny',
            'label' => 'Synthetic hidden definition', 'field_type' => 'text'])->assertForbidden();
        $this->native('POST', '/api/v1/commercial/services', $token, ['name' => 'Synthetic hidden service'])->assertForbidden();
    }

    public function test_twelve_taxonomy_tools_match_the_native_status_and_complete_resources(): void
    {
        $this->freezeSecond();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $id = (string) Str::uuid();
        $actor = $this->machine(['taxonomy.view', 'taxonomy.manage_categories', 'taxonomy.manage_tags'], $id);
        $caller = $this->bind($actor, $id, 'agent', 'nexum.mcp.use');
        $token = $actor->createToken('Synthetic resource comparison', ['taxonomy.read', 'taxonomy.create',
            'taxonomy.update', 'taxonomy.delete'], now()->addHour())->plainTextToken;
        $headers = $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$token];
        foreach (['categories' => 'category', 'tags' => 'tag'] as $collection => $singular) {
            $resource = '/api/v1/taxonomy/'.$collection;
            $record = null;
            $label = 'Synthetic resource comparison '.$singular;
            $fields = $collection === 'categories' ? ['type' => 'service', 'is_active' => false] : [
                'color' => '#466677', 'active' => false, 'icon' => 'archive',
            ];
            foreach (['store' => 'POST', 'index' => 'GET', 'show' => 'GET', 'update.put' => 'PUT',
                'update.patch' => 'PATCH', 'destroy' => 'DELETE'] as $action => $method) {
                $name = 'nexum.org.taxonomy.'.$collection.'.'.explode('.', $action)[0].'.'.strtolower($method);
                $requestId = (string) Str::uuid();
                $scope = ['organization_id' => config('agent-access.organization_id'), 'environment' => 'test'];
                DB::table('mcp_access_requests')->insert($scope + ['id' => $requestId, 'requester_id' => $id, 'target_id' => $id,
                    'target_user_id' => $actor->id, 'target_kind' => 'agent', 'scope' => 'organization', 'package' => 'native_organization',
                    'target_tool' => $name, 'tools' => json_encode([$name], JSON_THROW_ON_ERROR), 'operation' => 'grant',
                    'status' => 'applied', 'expires_at' => now()->addHour(), 'grant_expires_at' => now()->addHour()]);
                DB::table('mcp_organization_tool_grants')->insert($scope + ['principal_id' => $id, 'user_id' => $actor->id, 'department' => 'fixtures',
                    'principal_kind' => 'agent', 'request_id' => $requestId, 'tool' => $name, 'expires_at' => now()->addHour()]);

                $args = $method === 'GET' ? [] : ['idempotency_key' => (string) Str::uuid()];
                $path = $resource;
                if (! in_array($action, ['store', 'index'], true)) {
                    $args['path'] = [$singular => $record];
                    $path .= '/'.$record;
                }
                if ($action === 'index') {
                    $args['query'] = ['q' => $label, 'page' => 1, 'per_page' => 1];
                    $path .= '?'.http_build_query($args['query'], '', '&', PHP_QUERY_RFC3986);
                }
                if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                    $args['body'] = ['name' => $label.' '.$method, 'description' => 'Synthetic metadata'] + $fields;
                }
                // Run both routes from the same database state, including the generated record ID.
                DB::beginTransaction();
                try {
                    $expected = $this->native($method, $path, $token, $args['body'] ?? [])->assertSuccessful();
                } finally {
                    DB::rollBack();
                }
                $response = $this->mcp('POST', '/api/v1/agent-access/tools/'.$name, $headers, ['arguments' => $args])->assertOk();
                $response->assertJsonPath('status', $expected->status());
                if ($method === 'DELETE') {
                    $response->assertJsonPath('body', null);
                    $this->assertSoftDeleted($collection, ['id' => $record]);
                } else {
                    $expected->assertExactJson($response->json('body'));
                }
                if ($action === 'store') {
                    $record = $response->json('body.data.id');
                }
            }
        }
    }

    public function test_named_organization_tools_allow_taxonomy_machine_and_recheck_its_current_role(): void
    {
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $id = (string) Str::uuid();
        $actor = $this->machine(['taxonomy.view', 'taxonomy.manage_tags', 'integration.mcp.request'], $id);
        $caller = $this->bind($actor, $id, 'agent', 'nexum.mcp.use');
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->givePermissionTo(Permission::findOrCreate('integration.mcp.approve', 'web'));
        $approver = $this->bind($admin, (string) Str::uuid(), 'approver', 'nexum.mcp.approve');
        $provisionerId = (string) Str::uuid();
        $operator = User::factory()->create(['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$provisionerId]);
        $operator->givePermissionTo(Permission::findOrCreate('integration.mcp.provision', 'web'));
        $provisioner = $this->bind($operator, $provisionerId, 'provisioner', 'nexum.mcp.provision');
        $native = $actor->createToken('Synthetic scoped taxonomy for MCP', ['taxonomy.read', 'taxonomy.create', 'taxonomy.delete'], now()->addHour())->plainTextToken;
        $authenticated = $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$native];
        $readTool = 'nexum.org.taxonomy.tags.index.get';
        $writeTool = 'nexum.org.taxonomy.tags.store.post';
        $deleteTool = 'nexum.org.taxonomy.tags.destroy.delete';
        $write = ['body' => ['name' => 'Synthetic machine MCP tag'], 'idempotency_key' => 'synthetic-taxonomy-create'];
        $base = '/api/v1/agent-access/';
        $this->mcp('POST', $base.'tools/'.$writeTool, $authenticated, ['arguments' => $write])->assertForbidden();

        foreach ([$readTool, $writeTool, $deleteTool] as $tool) {
            $request = (string) Str::uuid();
            $this->mcp('POST', $base.'organization-requests', $caller, ['request_id' => $request,
                'target_id' => $id, 'tool_name' => $tool, 'operation' => 'grant', 'grant_expires_at' => now()->addMinutes(10)->toRfc3339String()])->assertOk();
            $this->mcp('POST', $base.'requests/'.$request.'/approve', $approver)->assertOk();
            $this->mcp('POST', $base.'requests/'.$request.'/apply', $provisioner)->assertOk();
        }
        $listed = $this->mcp('GET', $base.'catalogue', $authenticated)->assertOk()->json('tools');
        $this->assertContains($readTool, array_column($listed, 'name'));
        $this->assertContains($writeTool, array_column($listed, 'name'));
        $saved = $this->mcp('POST', $base.'tools/'.$writeTool, $authenticated, ['arguments' => $write])->assertOk()
            ->assertJsonPath('status', 201)->assertJsonPath('body.data.name', $write['body']['name'])->json();
        $this->mcp('POST', $base.'tools/'.$writeTool, $authenticated, ['arguments' => $write])->assertOk()->assertExactJson($saved);
        $this->mcp('POST', $base.'tools/'.$readTool, $authenticated, ['arguments' => []])->assertOk()
            ->assertJsonPath('body.data.0.id', $saved['body']['data']['id']);
        $this->assertDatabaseCount('tags', 1);
        $tagId = $saved['body']['data']['id'];
        $this->mcp('POST', $base.'tools/'.$deleteTool, $authenticated, ['arguments' => ['path' => ['tag' => $tagId],
            'idempotency_key' => 'synthetic-taxonomy-delete']])->assertOk()->assertJsonPath('status', 204)->assertJsonPath('body', null);
        $this->assertSoftDeleted('tags', ['id' => $tagId]);

        $actor->roles()->firstOrFail()->revokePermissionTo('taxonomy.manage_tags');
        $this->mcp('POST', $base.'tools/'.$writeTool, $authenticated, ['arguments' => $write + ['receipt_only' => true]])->assertForbidden();
        $this->mcp('POST', $base.'tools/'.$readTool, $authenticated, ['arguments' => []])->assertOk();
        $updated = $this->mcp('GET', $base.'catalogue', $authenticated)->assertOk()->json('tools');
        $this->assertNotContains($writeTool, array_column($updated, 'name'));
        $this->assertContains($readTool, array_column($updated, 'name'));
    }

    private function machine(array $permissions, ?string $id = null): User
    {
        Queue::fake();
        $role = Role::findOrCreate('Synthetic managed reference fixture', 'web');
        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $actor = User::factory()->create(['status' => User::STATUS_DISABLED, 'is_system_actor' => true,
            'system_actor_key' => 'agentkontoret:'.($id ?? (string) Str::uuid())]);
        $actor->assignRole($role);
        $this->assertTrue($actor->isDisabled());
        $this->assertTrue($actor->isSystemActor());

        return $actor;
    }

    private function native(string $method, string $path, string $token, array $data = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->json($method, $path, $data, ['Authorization' => 'Bearer '.$token]);
    }

    private function bind(User $actor, string $id, string $kind, string $ability): array
    {
        $token = $actor->createToken('Synthetic MCP binding', [$ability], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind,
            'organization_id' => config('agent-access.organization_id'), 'environment' => 'test', 'department' => 'fixtures',
            'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id];
    }

    private function mcp(string $method, string $path, array $headers, array $data = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->json($method, $path, $data, $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
