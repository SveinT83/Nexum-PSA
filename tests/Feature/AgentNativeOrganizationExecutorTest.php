<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Models\Economy\Units;
use App\Modules\Documentation\Models\Vendor;
use App\Modules\Integration\Support\DomainApiAudit;
use App\Modules\Task\Actions\EnsureTaskDefaults;
use App\Modules\Task\Models\TaskStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentNativeOrganizationExecutorTest extends TestCase
{
    use RefreshDatabase;

    private const TOOL = 'nexum.org.commercial.costs.index.get';

    public function test_native_request_runs_original_sanctum_middleware_and_restores_the_direct_actor(): void
    {
        [$actor, $principal, $headers, $mcpTokenId] = $this->bind();
        $native = $actor->createToken('Nexum Commercial native fixture', ['commercial.read'], now()->addHour());
        $this->grant($actor, $principal);
        $response = $this->invokeTool($headers + ['X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken], ['query' => ['per_page' => 2]]);

        $response->assertOk()->assertJsonPath('status', 200)->assertJsonPath('body.meta.per_page', 2)->assertDontSee($native->plainTextToken);
        $this->assertNotNull($native->accessToken->fresh()->last_used_at);
        $this->assertSame('/api/v1/agent-access/tools/'.self::TOOL, app('request')->getPathInfo());
        $this->assertSame(app('request')->route(), app('router')->current());
        $this->assertSame(app('request'), app('router')->getCurrentRequest());
        $this->assertSame($mcpTokenId, app('request')->user()->currentAccessToken()->id);

        $actor->revokePermissionTo('commercial.cost_manage');
        $this->invokeTool($headers + ['X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken])->assertForbidden();
    }

    public function test_native_credentials_are_separate_from_the_machine_key_and_customer_grants(): void
    {
        [$actor, $principal, $headers] = $this->bind();
        $native = $actor->createToken('Nexum valid fixture', ['commercial.read'], now()->addHour());
        $nativeHeaders = $headers + ['X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken];
        DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => Client::factory()->create()->id,
            'object_id' => 0, 'tool' => self::TOOL]);
        $this->invokeTool($nativeHeaders)->assertForbidden();
        $this->grant($actor, $principal);
        $this->invokeTool($headers)->assertForbidden();
        $this->invokeTool($headers + ['X-Nexum-Native-Bearer' => $headers['Authorization']])->assertForbidden();

        $other = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $other->givePermissionTo('commercial.cost_manage');
        foreach ([
            $other->createToken('Other actor native fixture', ['commercial.read'], now()->addHour()),
            $actor->createToken('Wildcard fixture', ['*'], now()->addHour()),
            $actor->createToken('Wrong ability fixture', ['commercial.update'], now()->addHour()),
            $actor->createToken('Embedded MCP scope fixture', ['commercial.read', 'nexum.mcp.use'], now()->addHour()),
            $actor->createToken('Expired fixture', ['commercial.read'], now()->subMinute()),
        ] as $rejected) {
            $this->invokeTool($headers + ['X-Nexum-Native-Bearer' => 'Bearer '.$rejected->plainTextToken])->assertForbidden();
        }
        $this->invokeTool($nativeHeaders, ['query' => ['q' => 'Fixture'], 'url' => '/api/v1/commercial/services'])->assertUnprocessable();
        $native->accessToken->delete();
        $this->invokeTool($nativeHeaders)->assertForbidden();
    }

    public function test_a_real_native_write_records_both_receipts_and_preserves_native_validation(): void
    {
        [$actor, $principal, $headers] = $this->bind();
        $tool = 'nexum.org.commercial.costs.store.post';
        $this->grant($actor, $principal, $tool);
        $native = $actor->createToken('Native Commercial create fixture', ['commercial.create'], now()->addHour());
        $headers += ['X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken];
        $unit = Units::query()->create(['name' => 'Fixture unit', 'short' => 'fx']);
        $vendor = Vendor::query()->create(['name' => 'Fixture vendor']);
        $input = ['idempotency_key' => 'commercial-native-executor', 'body' => ['name' => 'Fixture native cost', 'cost' => 12.34,
            'unitId' => $unit->id, 'recurrence' => 'month', 'vendor_id' => $vendor->id + 10000]];

        $this->invokeTool($headers, $input, $tool)->assertUnprocessable()->assertJsonPath('status', 422)
            ->assertJsonStructure(['body' => ['errors' => ['vendor_id']]]);
        $this->assertDatabaseCount('mcp_organization_operation_receipts', 0);
        $input['body']['vendor_id'] = $vendor->id;
        $receipt = $this->invokeTool($headers, $input, $tool)->assertOk()->assertJsonPath('status', 201)->assertJsonPath('body.data.name', 'Fixture native cost')->json();
        $this->invokeTool($headers, $input + ['receipt_only' => true], $tool)->assertOk()->assertExactJson($receipt);
        $this->assertDatabaseCount('mcp_organization_operation_receipts', 1);
        $this->assertDatabaseCount('commercial_command_receipts', 1);
    }

    public function test_customer_format_creation_and_revision_keep_native_business_rules(): void
    {
        [$actor, $principal, $headers] = $this->bind();
        $actor->givePermissionTo(Permission::findOrCreate('client.manage_settings', 'web'));
        $token = $actor->createToken('Native formats fixture', ['clients.settings.read', 'clients.settings.update'], now()->addHour());
        $headers['X-Nexum-Native-Bearer'] = 'Bearer '.$token->plainTextToken;
        $create = 'nexum.org.clients.formats.store.post';
        $read = 'nexum.org.clients.formats.show.get';
        $update = 'nexum.org.clients.formats.update.patch';
        foreach ([$create, $read, $update] as $name) {
            $this->grant($actor, $principal, $name);
        }
        $args = ['body' => ['name' => 'Customer group fixture', 'code' => 'GRP', 'sort_order' => 17, 'is_active' => true],
            'idempotency_key' => 'customer-format-create'];
        $created = $this->invokeTool($headers, $args, $create)->assertOk()->assertJsonPath('status', 201);
        $this->invokeTool($headers, $args + ['receipt_only' => true], $create)->assertExactJson($created->json());
        $path = ['clientFormat' => $created->json('body.data.id')];
        $revision = $this->invokeTool($headers, ['path' => $path], $read)->assertOk()->json('body.data.revision');
        $updateArgs = ['path' => $path, 'body' => ['name' => 'Revised group'], 'headers' => ['If-Match' => $revision],
            'idempotency_key' => 'customer-format-update'];
        $this->invokeTool($headers, $updateArgs, $update)->assertOk()->assertJsonPath('body.data.name', 'Revised group')
            ->assertJsonPath('body.data.sort_order', 17);
        $this->invokeTool($headers, array_replace($updateArgs, ['idempotency_key' => 'customer-format-stale']), $update)->assertConflict();
        $actor->revokePermissionTo('client.manage_settings');
        $this->invokeTool($headers, $args + ['receipt_only' => true], $create)->assertForbidden();
    }

    public function test_related_sections_and_workspace_require_the_exact_customer_and_native_domain_rights(): void
    {
        [$actor, $principal, $headers] = $this->bind();
        $client = Client::factory()->create(['name' => 'Granted workspace']);
        $other = Client::factory()->create(['name' => 'Foreign workspace']);
        $abilities = ['clients.read'];
        $actor->givePermissionTo(Permission::findOrCreate('client.view', 'web'));
        $workspace = 'nexum.clients.workspace';
        $grant = fn (string $tool) => DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'tool' => $tool, 'client_id' => $client->id, 'object_id' => 0]);
        $grant($workspace);
        foreach (\App\Modules\Clients\Controllers\Api\V1\ClientRelatedController::SECTIONS as $section => [$ability, $right]) {
            $grant('nexum.clients.related_'.$section);
            $abilities[] = $ability;
            $actor->givePermissionTo(Permission::findOrCreate($right, 'web'));
        }
        $token = $actor->createToken('Customer workspace fixture', $abilities, now()->addHour());
        $headers['X-Nexum-Native-Bearer'] = 'Bearer '.$token->plainTextToken;
        $this->invokeTool($headers, ['client_id' => $client->id], $workspace)->assertOk()
            ->assertJsonPath('data.client.name', 'Granted workspace')->assertJsonMissingPath('data.client.custom_fields');
        $this->invokeTool($headers, ['client_id' => $other->id], $workspace)->assertForbidden();
        foreach (array_keys(\App\Modules\Clients\Controllers\Api\V1\ClientRelatedController::SECTIONS) as $section) {
            $tool = 'nexum.clients.related_'.$section;
            $this->invokeTool($headers, ['client_id' => $client->id, 'per_page' => 3], $tool)->assertOk()
                ->assertJsonPath('meta.per_page', 3)->assertJsonStructure(['data', 'meta' => ['total', 'current_page']]);
            $this->invokeTool($headers, ['client_id' => $other->id], $tool)->assertForbidden();
        }
        $this->invokeTool($headers, ['client_id' => $client->id, 'section' => 'tasks'], 'nexum.clients.related_tickets')->assertUnprocessable();
        $actor->revokePermissionTo('ticket.view');
        $this->invokeTool($headers, ['client_id' => $client->id], 'nexum.clients.related_tickets')->assertForbidden();
        $token->accessToken->delete();
        $this->invokeTool($headers, ['client_id' => $client->id], $workspace)->assertForbidden();
    }

    public function test_each_shared_domain_settings_operation_runs_under_its_own_authority(): void
    {
        [$actor, $principal, $headers] = $this->bind();
        $registry = \App\Modules\Integration\Support\AgentNativeOrganizationTools::operations();
        $domains = [
            'assets' => ['settings.get', 'settings.update.put'],
            'contacts' => ['settings.show.get', 'settings.update.put'],
            'economy' => ['settings.show.get', 'settings.update.patch'],
            'risk' => ['settings.get', 'updateSettings.patch.patch', 'updateSettings.put.put'],
        ];
        foreach ($domains as $domain => $suffixes) {
            $names = array_map(static fn ($suffix) => 'nexum.org.'.$domain.'.'.$suffix, $suffixes);
            $abilities = [];
            foreach ($names as $name) {
                $this->grant($actor, $principal, $name);
                $actor->givePermissionTo(Permission::findOrCreate($registry[$name]['permission'], 'web'));
                array_push($abilities, ...$registry[$name]['nativeAbilities']);
            }
            $native = $actor->createToken('Native settings fixture '.$domain, array_unique($abilities), now()->addHour());
            $authenticated = $headers + ['X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken];
            $read = array_shift($names);
            foreach ($names as $name) {
                $response = $this->invokeTool($authenticated, [], $read)->assertOk();
                $fields = $registry[$name]['inputSchema']['properties']['body']['properties'];
                $body = array_intersect_key($response->json('body.data'), $fields);
                if ($domain === 'economy' && isset($body['default_vat_rate'])) {
                    // The native read model returns a decimal string; the PATCH schema accepts a JSON number.
                    $body['default_vat_rate'] = (float) $body['default_vat_rate'];
                }
                $revision = $response->json('headers.ETag') ?? $response->json('body.data.revision') ?? $response->json('body.revision');
                $this->assertIsString($revision, $name);
                $args = ['body' => $body, 'headers' => ['If-Match' => $revision], 'idempotency_key' => 'fixture-'.$name];
                $result = $this->invokeTool($authenticated, $args, $name)->assertOk()->assertJsonPath('status', 200);
                $this->invokeTool($authenticated, $args + ['receipt_only' => true], $name)->assertExactJson($result->json());
            }
        }
    }

    public function test_task_settings_history_reads_only_configuration_receipts_with_exact_authority(): void
    {
        [$actor, $principal, $headers] = $this->bind();
        $tool = 'nexum.org.task_settings.history.get';
        $permission = Permission::findOrCreate('task.manage_settings', 'web');
        $actor->givePermissionTo($permission);
        $reader = $actor->createToken('Task settings read fixture', ['tasks.settings.read'], now()->addHour());
        $writer = $actor->createToken('Task settings update fixture', ['tasks.settings.update'], now()->addHour());
        $authenticated = $headers + ['X-Nexum-Native-Bearer' => 'Bearer '.$reader->plainTextToken];
        app(EnsureTaskDefaults::class)->handle();
        $status = TaskStatus::query()->where('is_active', true)->where('is_default', false)->firstOrFail();

        foreach ([41, 42] as $minutes) {
            Auth::forgetGuards();
            $this->putJson('/api/v1/task-settings', ['default_status_id' => $status->id,
                'default_estimated_minutes' => $minutes, 'ticket_billing_minutes_mode' => 'actual'],
                ['Authorization' => 'Bearer '.$writer->plainTextToken])->assertOk();
        }
        $client = Client::factory()->create();
        app(DomainApiAudit::class)->record($actor, 'task', 'task.schedule.saved', $client, [], ['name' => 'Unrelated fixture'], ['schedule_id' => 42]);

        $this->grant($actor, $principal, 'nexum.org.task_settings.show.get');
        $this->invokeTool($authenticated, [], $tool)->assertForbidden();
        $this->grant($actor, $principal, $tool);
        $this->invokeTool($headers, [], $tool)->assertForbidden();
        $this->invokeTool($headers + ['X-Nexum-Native-Bearer' => 'Bearer '.$writer->plainTextToken], [], $tool)->assertForbidden();

        Auth::forgetGuards();
        $native = $this->getJson('/api/v1/task-settings/history?page=2&per_page=1', [
            'Authorization' => 'Bearer '.$reader->plainTextToken,
        ])->assertOk();
        $direct = $this->invokeTool($authenticated, ['query' => ['page' => 2, 'per_page' => 1]], $tool)
            ->assertOk()->assertJsonPath('status', 200)->assertJsonPath('body.meta.current_page', 2)
            ->assertJsonPath('body.meta.total', 2)->assertJsonCount(1, 'body.data')
            ->assertJsonPath('body.data.0.event', 'task.settings.updated')->assertJsonPath('body.data.0.causer_id', $actor->id)
            ->assertJsonPath('body.data.0.subject_id', null)->assertJsonMissingPath('body.data.0.properties.before');
        $this->assertSame($native->json('data'), $direct->json('body.data'));
        $this->invokeTool($authenticated, ['query' => ['per_page' => 101]], $tool)->assertUnprocessable();

        $actor->revokePermissionTo($permission);
        $this->invokeTool($authenticated, [], $tool)->assertForbidden();
    }

    public function test_company_profile_uses_current_etag_and_current_organization_grant(): void
    {
        [$actor, $principal, $headers] = $this->bind();
        $actor->givePermissionTo(Permission::findOrCreate('system.settings_manage', 'web'));
        $token = $actor->createToken('Native profile fixture', ['system.settings.read', 'system.settings.write'], now()->addHour());
        $headers['X-Nexum-Native-Bearer'] = 'Bearer '.$token->plainTextToken;
        $read = 'nexum.org.system.company_profile.show.get';
        $update = 'nexum.org.system.company_profile.update.put';
        $this->grant($actor, $principal, $read);
        $etag = $this->invokeTool($headers, [], $read)->assertOk()->json('headers.ETag');
        $this->assertIsString($etag);
        $input = ['idempotency_key' => 'company-profile-revision', 'body' => ['company_name' => 'MCP fixture company'], 'headers' => ['If-Match' => $etag]];
        $this->invokeTool($headers, $input, $update)->assertForbidden();
        $this->grant($actor, $principal, $update);
        $saved = $this->invokeTool($headers, $input, $update)->assertOk()->assertJsonPath('body.data.company_name', 'MCP fixture company');
        $this->invokeTool($headers, $input + ['receipt_only' => true], $update)->assertExactJson($saved->json());
        $this->invokeTool($headers, [], $read)->assertOk()->assertJsonPath('body.data.company_name', 'MCP fixture company');
        $this->invokeTool($headers, array_replace($input, ['idempotency_key' => 'company-profile-stale']), $update)->assertStatus(412);
    }

    public function test_sales_policy_reads_and_revises_the_native_policy_under_separate_organization_grants(): void
    {
        $read = 'nexum.org.sales.settings.approval_policy.get';
        $write = 'nexum.org.sales.settings.approval_policy.update.patch';
        $path = '/api/v1/sales/settings/approval-policy';
        [$actor, $principal, $headers] = $this->bind();
        $actor->givePermissionTo(Permission::findOrCreate('sales.manage_settings', 'web'));
        $readonly = $actor->createToken('Policy read fixture', ['sales.settings.read'], now()->addHour());
        $editor = $actor->createToken('Policy editor fixture', ['sales.settings.read', 'sales.settings.manage'], now()->addHour());
        $asEditor = $headers + ['X-Nexum-Native-Bearer' => 'Bearer '.$editor->plainTextToken];
        $this->grant($actor, $principal, $read);
        $initial = $this->invokeTool($asEditor, [], $read)->assertOk()->json('body');
        Auth::forgetGuards();
        $this->getJson($path, ['Authorization' => 'Bearer '.$readonly->plainTextToken])->assertOk()->assertExactJson($initial);
        $input = [
            'body' => ['enabled' => true, 'discount_percent_threshold' => 14, 'minimum_margin_percent' => 11,
                'quote_total_ex_vat_threshold' => 22000, 'manual_line_ex_vat_threshold' => 5500],
            'headers' => ['If-Match' => $initial['data']['revision']], 'idempotency_key' => (string) Str::uuid(),
        ];
        $this->invokeTool($asEditor, $input, $write)->assertForbidden();
        $this->grant($actor, $principal, $write);
        $this->invokeTool($headers + ['X-Nexum-Native-Bearer' => 'Bearer '.$readonly->plainTextToken], $input, $write)->assertForbidden();
        $saved = $this->invokeTool($asEditor, $input, $write)->assertOk()->assertJsonPath('body.data.enabled', true);
        $this->invokeTool($asEditor, $input + ['receipt_only' => true], $write)->assertExactJson($saved->json());
        $this->invokeTool($asEditor, $input, $write)->assertExactJson($saved->json());
        $this->invokeTool($asEditor, array_replace($input, ['idempotency_key' => (string) Str::uuid()]), $write)->assertConflict();
        Auth::forgetGuards();
        $this->getJson($path, ['Authorization' => 'Bearer '.$readonly->plainTextToken])->assertOk()
            ->assertExactJson(['data' => $saved->json('body.data')]);
        $actor->revokePermissionTo('sales.manage_settings');
        $this->invokeTool($asEditor, $input + ['receipt_only' => true], $write)->assertForbidden();
    }

    public function test_staff_only_native_operation_rejects_a_genuine_separately_bound_agent_pat(): void
    {
        [$actor, $principal, $headers] = $this->bind('agent');
        $native = $actor->createToken('Machine Commercial fixture', ['commercial.read'], now()->addHour());
        $this->grant($actor, $principal);

        $this->invokeTool($headers + ['X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken])->assertForbidden();
        $this->assertNull($native->accessToken->fresh()->last_used_at);
    }

    public function test_task_settings_history_excludes_a_machine_with_an_exact_grant_and_native_pat(): void
    {
        [$actor, $principal, $headers] = $this->bind('agent');
        $tool = 'nexum.org.task_settings.history.get';
        $actor->givePermissionTo(Permission::findOrCreate('task.manage_settings', 'web'));
        $native = $actor->createToken('Machine Task settings fixture', ['tasks.settings.read'], now()->addHour());
        $this->grant($actor, $principal, $tool);

        $this->invokeTool($headers + ['X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken], [], $tool)->assertForbidden();
        $this->assertNull($native->accessToken->fresh()->last_used_at);
    }

    public function test_mcp_receipt_protects_a_native_write_without_a_native_idempotency_key(): void
    {
        [$actor, $principal, $headers] = $this->bind();
        $actor->givePermissionTo(Permission::findOrCreate('ticket.manage_settings', 'web'));
        $tool = 'nexum.org.ticket_queues.store.post';
        $this->grant($actor, $principal, $tool);
        $native = $actor->createToken('Native catalog fixture', ['tickets.catalogs.manage'], now()->addHour());
        $headers['X-Nexum-Native-Bearer'] = 'Bearer '.$native->plainTextToken;
        $args = ['idempotency_key' => 'fixture-queue-once', 'body' => ['name' => 'Direct queue',
            'slug' => 'direct-org-queue', 'description' => 'password=fixture-secret-phrase', 'is_active' => true]];
        $this->invokeTool($headers, $args + ['receipt_only' => true], $tool)->assertNotFound();
        $saved = $this->invokeTool($headers, $args, $tool)->assertOk()->assertJsonPath('body.data.name', 'Direct queue')
            ->assertDontSee('fixture-secret-phrase')->json();
        $this->invokeTool($headers, $args, $tool)->assertExactJson($saved);
        $this->invokeTool($headers, $args + ['receipt_only' => true], $tool)->assertExactJson($saved);
        $this->assertSame(1, DB::table('ticket_queues')->where('slug', 'direct-org-queue')->count());
        $stored = DB::table('mcp_organization_operation_receipts')->where('id', $saved['receipt_id'])->value('result');
        $this->assertStringNotContainsString('fixture-secret-phrase', $stored);
        $oldReceipt = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
        $oldReceipt['body']['data']['internal_history'] = 'fixture-internal-only';
        $oldReceipt['body']['data']['name'] = ['previous_field' => 'fixture-internal-only'];
        DB::table('mcp_organization_operation_receipts')->where('id', $saved['receipt_id'])
            ->update(['result' => json_encode($oldReceipt, JSON_THROW_ON_ERROR)]);
        $this->invokeTool($headers, $args + ['receipt_only' => true], $tool)->assertOk()
            ->assertJsonPath('receipt_id', $saved['receipt_id'])->assertJsonPath('body.data.name', null)
            ->assertJsonMissingPath('body.data.internal_history')->assertDontSee('fixture-internal-only');
        $changed = $args;
        $changed['body']['name'] = 'Different input';
        $this->invokeTool($headers, $changed, $tool)->assertConflict();
        $other = $actor->createToken('Separate native token', ['tickets.catalogs.manage'], now()->addHour());
        $this->invokeTool(array_replace($headers, ['X-Nexum-Native-Bearer' => 'Bearer '.$other->plainTextToken]),
            $args + ['receipt_only' => true], $tool)->assertForbidden();
        $native->accessToken->delete();
        $this->invokeTool($headers, $args + ['receipt_only' => true], $tool)->assertForbidden();
    }

    private function bind(string $kind = 'employee'): array
    {
        $id = (string) Str::uuid();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $actor = User::factory()->create($kind === 'agent'
            ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE]);
        $actor->givePermissionTo(Permission::findOrCreate('commercial.cost_manage', 'web'));
        $token = $actor->createToken('MCP fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);

        return [$actor, $id, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id], $token->accessToken->id];
    }

    private function grant(User $actor, string $principal, string $tool = self::TOOL): void
    {
        $id = (string) Str::uuid();
        $scope = ['organization_id' => config('agent-access.organization_id'), 'environment' => 'test'];
        $kind = $actor->isSystemActor() ? 'agent' : 'employee';
        DB::table('mcp_access_requests')->insert($scope + ['id' => $id, 'requester_id' => $principal, 'target_id' => $principal,
            'target_user_id' => $actor->id, 'target_kind' => $kind, 'scope' => 'organization', 'package' => 'native_organization',
            'target_tool' => $tool, 'tools' => json_encode([$tool], JSON_THROW_ON_ERROR), 'operation' => 'grant',
            'status' => 'applied', 'expires_at' => now()->addHour(), 'grant_expires_at' => now()->addHour()]);
        DB::table('mcp_organization_tool_grants')->insert($scope + ['principal_id' => $principal, 'user_id' => $actor->id, 'principal_kind' => $kind,
            'request_id' => $id, 'tool' => $tool, 'expires_at' => now()->addHour()]);
    }

    private function invokeTool(array $headers, array $args = [], string $tool = self::TOOL): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
