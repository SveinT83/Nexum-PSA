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
