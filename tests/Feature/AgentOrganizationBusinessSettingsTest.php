<?php

namespace Tests\Feature;

use App\Models\Core\User;
use App\Modules\Knowledge\Support\KnowledgeSettings;
use App\Modules\Integration\Support\AgentNativeOrganizationTools;
use App\Modules\LeadIntelligence\Models\LeadSegment;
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

final class AgentOrganizationBusinessSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const WORKDAY = 'nexum.org.workdays.settings.get';

    private const WORKDAY_WRITE = 'nexum.org.workdays.settings.update.patch';

    private const RETENTION_PREVIEW = 'nexum.org.workdays.retention_preview.post';

    private const KNOWLEDGE = 'nexum.org.knowledge.settings.get';

    private const KNOWLEDGE_WRITE = 'nexum.org.knowledge.updateSettings.put';

    private const LOOKUPS = 'nexum.org.knowledge.lookups.get';

    private const SEGMENTS = 'nexum.org.lead_segments.index.get';

    private const SEGMENT = 'nexum.org.lead_segments.show.get';

    public function test_business_settings_use_native_employee_authority_and_keep_the_native_receipt(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        [$actor, $id, $headers] = $this->bind(['workday.manage_settings', 'knowledge.manage_settings'],
            ['workdays.settings', 'knowledge.settings.read', 'knowledge.settings.write', 'knowledge.read']);
        $this->invoke(self::WORKDAY, $headers)->assertForbidden();
        foreach ([self::WORKDAY, self::KNOWLEDGE, self::KNOWLEDGE_WRITE, self::LOOKUPS] as $tool) {
            $this->grant($actor, $id, $tool);
        }
        $this->invoke(self::WORKDAY, $headers)->assertOk()->assertJsonPath('status', 200)->assertJsonPath('body.data.retention_years', 3)
            ->assertJsonMissingPath('body.data.employee_id');
        $category = Category::query()->create(['name' => 'Fixture business settings category', 'slug' => 'fixture-business-settings', 'is_active' => true]);
        $this->invoke(self::LOOKUPS, $headers, ['query' => ['type' => 'categories', 'q' => $category->name]])->assertOk()
            ->assertJsonPath('body.data.0.id', $category->id)->assertJsonMissingPath('body.data.0.description');
        foreach (['clients', 'shelves', 'books', 'chapters'] as $foreignLookup) {
            $this->invoke(self::LOOKUPS, $headers, ['query' => ['type' => $foreignLookup]])->assertUnprocessable();
        }
        $get = $this->invoke(self::KNOWLEDGE, $headers)->assertOk();
        $input = ['idempotency_key' => 'knowledge-defaults-customer-side', 'headers' => ['If-Match' => $get->json('headers.ETag')],
            'body' => ['default_visibility' => 'internal', 'default_status' => 'draft', 'default_review_days' => 180, 'default_priority' => 12]];
        $changed = $this->invoke(self::KNOWLEDGE_WRITE, $headers, $input)->assertOk()
            ->assertJsonPath('body.data.default_status', 'draft')->assertJsonStructure(['receipt_id', 'headers' => ['ETag', 'X-Operation-Id']])->json();
        $this->assertSame(180, app(KnowledgeSettings::class)->get()['default_review_days']);
        $this->invoke(self::KNOWLEDGE_WRITE, $headers, $input + ['receipt_only' => true])->assertOk()->assertExactJson($changed);
        $this->invoke(self::KNOWLEDGE_WRITE, $headers, array_replace($input, ['idempotency_key' => 'stale-knowledge-defaults']))
            ->assertStatus(412)->assertJsonPath('status', 412);
        $this->assertDatabaseCount('knowledge_api_commands', 1);
        $this->assertDatabaseCount('mcp_organization_operation_receipts', 1);

        $actor->revokePermissionTo('workday.manage_settings');
        $this->invoke(self::WORKDAY, $headers)->assertForbidden();
        $actor->revokePermissionTo('knowledge.manage_settings');
        $this->invoke(self::KNOWLEDGE_WRITE, $headers, $input + ['receipt_only' => true])->assertForbidden();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_workday_settings_require_separate_grants_and_keep_native_version_identity_and_retention(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        config(['workday.enabled' => false]);
        [$actor, $id, $headers] = $this->bind(['workday.manage_settings'], ['workdays.settings']);
        $this->grant($actor, $id, self::WORKDAY);
        $before = $this->invoke(self::WORKDAY, $headers)->assertOk()->json('body.data');
        $args = ['idempotency_key' => 'workday-settings-fixture', 'body' => ['enabled' => true, 'version' => $before['version']]];
        $this->invoke(self::WORKDAY_WRITE, $headers, $args)->assertForbidden();
        $this->invoke(self::RETENTION_PREVIEW, $headers)->assertForbidden();
        $this->grant($actor, $id, self::WORKDAY_WRITE);
        $this->grant($actor, $id, self::RETENTION_PREVIEW);
        $keySchema = AgentNativeOrganizationTools::operations()[self::WORKDAY_WRITE]['inputSchema']['properties']['idempotency_key'];
        $this->assertSame(100, $keySchema['maxLength']);
        $this->assertSame('^[A-Za-z0-9_.:-]+$', $keySchema['pattern']);
        $this->assertTrue(AgentNativeOrganizationTools::contract(self::RETENTION_PREVIEW)['annotations']['readOnlyHint']);
        $this->invoke(self::RETENTION_PREVIEW, $headers)->assertOk()
            ->assertJsonPath('body.data.work_retention_years', 3)->assertJsonPath('body.data.eligible.workdays', 0);
        $this->invoke(self::RETENTION_PREVIEW, $headers, ['body' => ['cutoff' => '2100-01-01']])->assertUnprocessable();
        $this->assertDatabaseCount('mcp_organization_operation_receipts', 0);
        $saved = $this->invoke(self::WORKDAY_WRITE, $headers, $args)->assertOk()
            ->assertJsonPath('body.data.enabled', true)->assertJsonPath('body.data.effective_enabled', false)
            ->assertJsonPath('body.data.version', $before['version'] + 1)->json();
        $receipt = $args + ['receipt_only' => true];
        $this->invoke(self::WORKDAY_WRITE, $headers, $receipt)->assertOk()->assertExactJson($saved);
        $this->invoke(self::WORKDAY_WRITE, $headers, array_replace($args, ['idempotency_key' => 'workday-stale-version']))->assertConflict();
        $this->assertDatabaseCount('mcp_organization_operation_receipts', 1);
        $this->assertDatabaseCount('workday_mutation_receipts', 1);

        $native = \Laravel\Sanctum\PersonalAccessToken::findToken(substr($headers['X-Nexum-Native-Bearer'], 7));
        $profile = \App\Modules\Integration\Models\AiWorkloadProfile::create(['name' => 'Fixture coordinator', 'slug' => 'workday-organization-fixture',
            'purpose' => 'Identity isolation', 'processing_mode' => 'local_only', 'maximum_data_profile' => 'pseudonymized',
            'abilities' => ['worklog.read'], 'is_approved' => true, 'is_active' => true, 'expires_at' => now()->addHour(),
            'approved_by' => $actor->id, 'approved_at' => now(), 'created_by' => $actor->id]);
        $binding = \App\Modules\Integration\Models\AiWorkloadTokenBinding::create(['personal_access_token_id' => $native->id,
            'ai_workload_profile_id' => $profile->id, 'expires_at' => now()->addHour(), 'created_by' => $actor->id]);
        $this->invoke(self::WORKDAY_WRITE, $headers, $receipt)->assertForbidden();
        $this->invoke(self::RETENTION_PREVIEW, $headers)->assertForbidden();
        $binding->delete();
        DB::table('workday_mutation_receipts')->where('actor_id', $actor->id)->update(['expires_at' => now()->subMinute()]);
        $this->invoke(self::WORKDAY_WRITE, $headers, $receipt)->assertStatus(410);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_sales_initialization_and_reporting_have_independent_grants_and_preserve_existing_settings_and_rights(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $setup = 'nexum.org.sales.initialize.post';
        $report = 'nexum.org.sales.reports.quotes.get';
        [$actor, $id, $headers] = $this->bind(['sales.manage_settings'], ['sales.settings.manage', 'sales.reports.read']);
        $args = ['idempotency_key' => str_repeat('s', 200)];
        $this->invoke($setup, $headers, $args)->assertForbidden();
        $this->grant($actor, $id, $report);
        $this->invoke($setup, $headers, $args)->assertForbidden();
        $this->invoke($report, $headers)->assertOk()->assertJsonStructure(['body' => ['data' => [
            'templates', 'active_templates', 'accepted_snapshots', 'pending_conversion_plans', 'declined_quotes', 'expired_sent_quotes',
        ]]]);
        $templateCount = \App\Modules\Sales\Models\SalesQuoteTemplate::count();
        $roles = DB::table('role_has_permissions')->count();
        \App\Modules\Sales\Models\SalesSetting::updateOrCreate(['key' => 'quote_expiry_days'], ['value' => 54]);
        $this->grant($actor, $id, $setup);
        $this->invoke($setup, $headers, ['idempotency_key' => str_repeat('s', 201)])->assertUnprocessable();
        $this->invoke($setup, $headers, $args + ['body' => ['grantPermissions' => true]])->assertUnprocessable();
        $saved = $this->invoke($setup, $headers, $args)->assertOk()->assertJsonPath('body.data.initialized', true)
            ->assertJsonPath('body.operation.type', 'setup')->assertJsonPath('body.operation.initialized', true)->json();
        $this->assertSame(54, \App\Modules\Sales\Models\SalesSetting::get('quote_expiry_days'));
        $this->assertDatabaseHas('sales_quote_templates', ['template_key' => 'QUOTE_TEMPLATES']);
        $this->assertDatabaseHas('sales_api_command_receipts', ['id' => $saved['body']['operation']['operation_id'],
            'actor_key' => hash('sha256', 'staff:'.$actor->id)]);
        $this->invoke($setup, $headers, $args + ['receipt_only' => true])->assertOk()->assertExactJson($saved);
        $after = \App\Modules\Sales\Models\SalesQuoteTemplate::count();
        $this->assertGreaterThanOrEqual($templateCount, $after);
        $this->invoke($report, $headers)->assertOk()->assertJsonPath('body.data.templates', $after);
        $this->assertSame($roles, DB::table('role_has_permissions')->count());
        $this->assertDatabaseCount('sales_api_command_receipts', 1);
        $this->assertDatabaseCount('mcp_organization_operation_receipts', 1);
        $actor->revokePermissionTo('sales.manage_settings');
        $this->invoke($report, $headers)->assertForbidden();
        $this->invoke($setup, $headers, $args + ['receipt_only' => true])->assertForbidden();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_booking_settings_preserve_slug_binding_native_revisions_write_switch_and_receipt(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        config(['booking.api_staff_writes_enabled' => false]);
        [$actor, $id, $headers] = $this->bind(['booking.view', 'booking.manage'], ['booking.read', 'booking.settings.write']);
        $prefix = 'nexum.org.booking.';
        foreach (['context.get', 'summary.get', 'settings.get', 'setting.get', 'saveSetting.post', 'updateSetting.put', 'toggle.post'] as $suffix) {
            $this->grant($actor, $id, $prefix.$suffix);
        }
        $unit = \App\Modules\Commercial\Models\Economy\Units::create(['name' => 'Appointment', 'short' => 'apt', 'common_code' => 'HUR']);
        $service = \App\Modules\Commercial\Models\Services\Services::create(['name' => 'Fixture appointment', 'sku' => 'mcp-booking-test', 'unitId' => $unit->id,
            'status' => 'published', 'orderable' => true, 'taxable' => 25, 'billing_cycle' => 'one_time',
            'price_including_tax' => 125, 'price_ex_vat' => 100, 'created_by_user_id' => $actor->id]);
        $body = ['service_id' => $service->id, 'public_name' => 'Fixture appointment', 'slug' => 'fixture-appointment',
            'status' => 'draft', 'technician_routing_mode' => 'fixed', 'assigned_user_id' => $actor->id, 'working_hours_source' => 'company',
            'duration_minutes' => 60, 'slot_step_minutes' => 15, 'min_notice_hours' => 0, 'horizon_days' => 30];
        $create = ['body' => $body, 'idempotency_key' => 'fixture-create-appointment'];
        $this->invoke($prefix.'saveSetting.post', $headers, $create)->assertServiceUnavailable();
        config(['booking.api_staff_writes_enabled' => true]);
        $first = $this->invoke($prefix.'saveSetting.post', $headers, $create)->assertStatus(200)->assertJsonPath('status', 201)
            ->assertJsonPath('body.data.slug', 'fixture-appointment')->json();
        $this->assertNotEmpty($first['body']['command_id']);
        $this->invoke($prefix.'saveSetting.post', $headers, $create + ['receipt_only' => true])->assertOk()->assertExactJson($first);
        $this->invoke($prefix.'settings.get', $headers, ['query' => ['per_page' => 1]])->assertOk()->assertJsonPath('body.data.items.0.slug', 'fixture-appointment');
        $this->invoke($prefix.'summary.get', $headers)->assertOk()->assertJsonPath('body.data.settings_count', 1);
        $this->invoke($prefix.'context.get', $headers, ['query' => ['capability' => 'configuration']])->assertOk()
            ->assertJsonPath('body.data.capability', 'configuration')->assertJsonPath('body.data.constraints.duration_max', 480);
        $path = ['setting' => 'fixture-appointment'];
        $read = $this->invoke($prefix.'setting.get', $headers, ['path' => $path])->assertOk()->json('body.data');
        $revise = ['path' => $path, 'body' => array_replace($body, ['duration_minutes' => 45, 'expected_revision' => $read['revision']]),
            'idempotency_key' => 'fixture-update-appointment'];
        $changed = $this->invoke($prefix.'updateSetting.put', $headers, $revise)->assertOk()->assertJsonPath('body.data.duration_minutes', 45)->json('body.data');
        $toggle = ['path' => $path, 'body' => ['expected_revision' => $read['revision']], 'idempotency_key' => 'fixture-toggle-appointment'];
        $this->invoke($prefix.'toggle.post', $headers, $toggle)->assertConflict();
        $toggle['body']['expected_revision'] = $changed['revision'];
        $this->invoke($prefix.'toggle.post', $headers, $toggle)->assertOk()->assertJsonPath('body.data.status', 'active');
        $this->assertDatabaseCount('booking_requests', 0);
        $this->assertDatabaseCount('booking_api_commands', 3);
        $this->assertDatabaseCount('mcp_organization_operation_receipts', 3);
        config(['booking.api_staff_writes_enabled' => false]);
        $this->invoke($prefix.'saveSetting.post', $headers, $create + ['receipt_only' => true])->assertServiceUnavailable();
        $actor->revokePermissionTo('booking.manage');
        $this->invoke($prefix.'setting.get', $headers, ['path' => $path])->assertForbidden();
        $this->invoke($prefix.'context.get', $headers, ['query' => ['capability' => 'configuration']])->assertForbidden();
        $this->invoke($prefix.'context.get', $headers, ['query' => ['capability' => 'overview']])->assertOk()->assertJsonMissingPath('body.data.users');
        $this->invoke($prefix.'summary.get', $headers)->assertOk();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_lead_segment_reads_return_definition_fields_without_raw_configuration(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        [$actor, $id, $headers] = $this->bind(['sales.lead_manage'], ['lead-intelligence.read']);
        foreach ([self::SEGMENTS, self::SEGMENT] as $tool) {
            $this->assertSame(['employee'], AgentNativeOrganizationTools::definitions()[$tool]['principal_kinds']);
            $this->grant($actor, $id, $tool);
        }
        $segment = LeadSegment::query()->create(['name' => 'Synthetic lead policy', 'enabled' => false, 'schedule_enabled' => false,
            'geography_json' => ['Trøndelag'], 'settings_json' => ['private_provider_text' => 'private fixture setting']]);

        $this->invoke(self::SEGMENTS, $headers, ['query' => ['per_page' => 1, 'enabled' => false]])->assertOk()
            ->assertJsonPath('body.data.0.id', $segment->id)->assertJsonPath('body.meta.per_page', 1)->assertJsonMissingPath('body.data.0.settings');
        $this->invoke(self::SEGMENT, $headers, ['path' => ['segment' => $segment->id]])->assertOk()
            ->assertJsonPath('body.data.geography.0', 'Trøndelag')->assertJsonMissingPath('body.data.marketing_list_ids')
            ->assertJsonMissingPath('body.data.settings')->assertDontSee('private fixture setting');
        $this->invoke(self::SEGMENT, $headers, ['path' => ['segment' => $segment->id + 200]])->assertNotFound();
        $wrong = $actor->createToken('Unrelated native scope fixture', ['knowledge.settings.read'], now()->addHour());
        $this->invoke(self::SEGMENTS, array_replace($headers, ['X-Nexum-Native-Bearer' => 'Bearer '.$wrong->plainTextToken]))->assertForbidden();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    private function bind(array $permissions, array $abilities): array
    {
        $id = (string) Str::uuid();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach ($permissions as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $mcp = $actor->createToken('Business settings MCP fixture', ['nexum.mcp.use'], now()->addHour());
        $native = $actor->createToken('Business settings native fixture', $abilities, now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $mcp->accessToken->id, 'expires_at' => now()->addHour()]);

        return [$actor, $id, ['Authorization' => 'Bearer '.$mcp->plainTextToken, 'X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken,
            'X-Nexum-Principal' => $id, 'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $actor->id]];
    }

    private function grant(User $actor, string $principal, string $tool): void
    {
        $id = (string) Str::uuid();
        $scope = ['organization_id' => config('agent-access.organization_id'), 'environment' => 'test'];
        DB::table('mcp_access_requests')->insert($scope + ['id' => $id, 'requester_id' => $principal, 'target_id' => $principal,
            'target_user_id' => $actor->id, 'target_kind' => 'employee', 'scope' => 'organization', 'package' => 'native_organization',
            'target_tool' => $tool, 'tools' => json_encode([$tool], JSON_THROW_ON_ERROR), 'operation' => 'grant',
            'status' => 'applied', 'expires_at' => now()->addHour(), 'grant_expires_at' => now()->addHour()]);
        DB::table('mcp_organization_tool_grants')->insert($scope + ['principal_id' => $principal, 'user_id' => $actor->id, 'principal_kind' => 'employee',
            'request_id' => $id, 'tool' => $tool, 'expires_at' => now()->addHour()]);
    }

    private function invoke(string $tool, array $headers, array $input = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $input], $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
