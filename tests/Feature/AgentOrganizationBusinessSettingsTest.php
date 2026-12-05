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
