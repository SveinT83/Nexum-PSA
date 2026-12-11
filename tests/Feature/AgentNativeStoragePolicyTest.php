<?php

namespace Tests\Feature;

use App\Models\Core\User;
use App\Modules\Integration\Support\AgentNativeOrganizationTools;
use App\Modules\Storage\Models\PurchaseOrderAutomationPolicy;
use App\Modules\Storage\Models\StorageApiCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentNativeStoragePolicyTest extends TestCase
{
    use RefreshDatabase;

    private const SHOW = 'nexum.org.storage.policy.show.get';
    private const PREVIEW = 'nexum.org.storage.policy.preview.post';
    private const UPDATE = 'nexum.org.storage.policy.update.put';
    private const POLICY = '/api/v1/storage/automation-policy';
    private const PERMISSION = 'storage.purchase_import_policy_manage';

    public function test_read_and_preview_match_the_native_responses_without_any_policy_or_receipt_mutation(): void
    {
        [$actor, $headers] = $this->bind();
        $readToken = $actor->createToken('Synthetic native policy reader', ['storage.policy.read'], now()->addHour())->plainTextToken;
        $updateToken = $actor->createToken('Synthetic native policy editor', ['storage.policy.update'], now()->addHour())->plainTextToken;
        $reader = $this->withNative($headers, $readToken);
        $editor = $this->withNative($headers, $updateToken);
        $body = array_replace($this->body(), ['runtime_mode' => 'review']);
        $this->invoke(self::SHOW, [], $reader)->assertForbidden();
        $this->invoke(self::PREVIEW, ['body' => $body], $editor)->assertForbidden();
        $this->grant($headers, self::SHOW);
        $this->grant($headers, self::PREVIEW);
        $this->invoke(self::SHOW, [], $editor)->assertForbidden();
        $this->invoke(self::PREVIEW, ['body' => $body], $reader)->assertForbidden();
        $this->assertNotContains(self::PREVIEW, array_column($this->catalogue($reader), 'name'));
        $this->assertNotContains(self::SHOW, array_column($this->catalogue($editor), 'name'));
        $preview = collect($this->catalogue($editor))->firstWhere('name', self::PREVIEW);
        $this->assertTrue($preview['annotations']['readOnlyHint']);
        $this->assertFalse($preview['annotations']['destructiveHint']);
        $this->assertArrayNotHasKey('idempotency_key', $preview['inputSchema']['properties']);
        $this->assertArrayNotHasKey('receipt_only', $preview['inputSchema']['properties']);
        $otherPost = AgentNativeOrganizationTools::contract('nexum.org.storage.warehouses.store.post');
        $this->assertFalse($otherPost['annotations']['readOnlyHint']);
        $this->assertContains('idempotency_key', $otherPost['inputSchema']['required']);

        $nativeRead = $this->native('GET', self::POLICY, [], $readToken)->assertOk()->assertHeader('ETag');
        $read = $this->invoke(self::SHOW, [], $reader)->assertOk()->assertJsonPath('status', 200);
        $this->assertSame($nativeRead->json(), $read->json('body'));
        $this->assertSame($nativeRead->headers->get('ETag'), $read->json('headers.ETag'));
        $nativePreview = $this->native('POST', self::POLICY.'/preview', $body, $updateToken)->assertOk();
        $direct = $this->invoke(self::PREVIEW, ['body' => $body], $editor)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonMissingPath('receipt_id')->assertJsonPath('body.data.proposed_policy.runtime_mode', 'review')
            ->assertJsonPath('body.data.import_id', null)->assertJsonPath('body.data.profile_id', null);
        $this->assertSame($nativePreview->json(), $direct->json('body'));
        $this->assertSame($nativePreview->headers->get('ETag'), $direct->json('headers.ETag'));
        $this->invoke(self::PREVIEW, ['body' => $body + ['import_id' => 1]], $editor)->assertUnprocessable();
        $this->invoke(self::UPDATE, ['body' => $body, 'idempotency_key' => 'write-not-granted'], $editor)->assertForbidden();
        $this->assertDatabaseCount('storage_purchase_order_automation_policies', 0);
        $this->assertDatabaseCount('storage_purchase_order_automation_policy_revisions', 0);
        $this->assertDatabaseCount('storage_api_commands', 0);
        $this->assertDatabaseCount('mcp_organization_operation_receipts', 0);
        Http::assertNothingSent();
    }

    public function test_update_preserves_original_confirmation_etag_idempotency_and_employee_audit(): void
    {
        [$actor, $headers] = $this->bind();
        $token = $actor->createToken('Synthetic scoped Storage update', ['storage.policy.update'], now()->addHour());
        $editor = $this->withNative($headers, $token->plainTextToken);
        $this->grant($headers, self::PREVIEW);
        $this->grant($headers, self::UPDATE);
        $body = $this->body();
        $update = ['body' => $body, 'idempotency_key' => 'synthetic-storage-policy'];
        $candidate = array_replace($body, ['runtime_mode' => 'review']);

        $this->invoke(self::UPDATE, ['body' => $candidate + ['confirm' => true], 'idempotency_key' => 'automation-disabled'], $editor)->assertConflict();
        config(['storage_api.automation_enabled' => true]);
        $this->invoke(self::UPDATE, ['body' => $candidate, 'idempotency_key' => 'confirmation-missing'], $editor)->assertUnprocessable();
        config(['storage_api.automation_enabled' => false]);
        $this->invoke(self::UPDATE, ['body' => array_replace($body, ['max_lines' => 501]), 'idempotency_key' => 'invalid-native-threshold'], $editor)->assertUnprocessable();
        $this->invoke(self::UPDATE, ['body' => $body + ['automation_user_id' => $actor->id], 'idempotency_key' => 'forbidden-runtime-field'], $editor)->assertUnprocessable();
        $this->invoke(self::UPDATE, $update + ['headers' => ['If-Match' => '"stale"']], $editor)->assertStatus(412);
        $this->assertDatabaseCount('storage_purchase_order_automation_policies', 0);
        $this->assertDatabaseCount('storage_api_commands', 0);

        $etag = $this->invoke(self::PREVIEW, ['body' => $body], $editor)->assertOk()->json('headers.ETag');
        $withRevision = $update + ['headers' => ['If-Match' => $etag]];
        $saved = $this->invoke(self::UPDATE, $withRevision, $editor)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('body.data.runtime_mode', 'off')->assertJsonPath('body.replayed', false)->json();
        $policy = PurchaseOrderAutomationPolicy::query()->sole();
        $this->assertSame('off', $policy->ai_mode);
        $this->assertSame(24, $policy->max_lines);
        $this->assertSame($actor->id, (int) $policy->revisions()->latest('revision_number')->firstOrFail()->created_by);
        $nativeReceipt = StorageApiCommand::query()->sole();
        $this->assertSame($nativeReceipt->id, $saved['body']['operation_id']);
        $this->assertSame($actor->id, (int) $nativeReceipt->actor_id);
        $this->assertSame(hash('sha256', (string) $token->accessToken->id), $nativeReceipt->token_hash);
        $nativeReplay = $this->native('PUT', self::POLICY, $body, $token->plainTextToken,
            ['Idempotency-Key' => $update['idempotency_key'], 'If-Match' => $etag])->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame($saved['body']['data'], $nativeReplay->json('data'));
        $this->invoke(self::UPDATE, $withRevision + ['receipt_only' => true], $editor)->assertOk()->assertExactJson($saved);
        $this->invoke(self::UPDATE, $withRevision, $editor)->assertOk()->assertExactJson($saved);
        $this->invoke(self::UPDATE, array_replace($withRevision, ['body' => array_replace($body, ['max_lines' => 20])]), $editor)->assertConflict();
        $this->assertDatabaseCount('storage_api_commands', 1);

        $withoutRevision = ['body' => array_replace($body, ['max_lines' => 36]), 'idempotency_key' => 'synthetic-no-etag'];
        $this->invoke(self::UPDATE, $withoutRevision, $editor)->assertOk()->assertJsonPath('status', 200);
        $this->assertSame(36, $policy->fresh()->max_lines);
        $rotated = $actor->createToken('Different native token', ['storage.policy.update'], now()->addHour())->plainTextToken;
        $this->invoke(self::UPDATE, $withRevision + ['receipt_only' => true], $this->withNative($headers, $rotated))->assertForbidden();
        $actor->revokePermissionTo(self::PERMISSION);
        $this->invoke(self::UPDATE, $withRevision, $editor)->assertForbidden();
        $this->assertDatabaseCount('storage_api_commands', 2);
        $this->assertDatabaseCount('mcp_organization_operation_receipts', 2);
        $this->assertDatabaseCount('storage_purchase_orders', 0);
        Http::assertNothingSent();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test', 'storage_api.automation_enabled' => false]);
    }

    private function body(): array
    {
        return ['runtime_mode' => 'off', 'ai_mode' => 'off', 'default_warehouse_id' => null, 'ai_agent_id' => null,
            'amount_tolerance' => 0.25, 'max_lines' => 24, 'max_quantity_per_line' => 30, 'max_order_total' => '4800.25',
            'max_new_items' => 0, 'supplier_bootstrap_mode' => 'existing_only', 'new_item_mode' => 'review_only',
            'silent_success' => false, 'daily_digest_enabled' => false];
    }

    private function bind(): array
    {
        $id = (string) Str::uuid();
        $actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $actor->givePermissionTo(Permission::findOrCreate(self::PERMISSION, 'web'));
        $token = $actor->createToken('Synthetic MCP Storage fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $actor->id]];
    }

    private function grant(array $headers, string $tool): void
    {
        $id = (string) Str::uuid();
        $principal = $headers['X-Nexum-Principal'];
        $actor = (int) $headers['X-Nexum-Expected-User'];
        $scope = ['organization_id' => config('agent-access.organization_id'), 'environment' => 'test'];
        DB::table('mcp_access_requests')->insert($scope + ['id' => $id, 'requester_id' => $principal, 'target_id' => $principal,
            'target_user_id' => $actor, 'target_kind' => 'employee', 'scope' => 'organization', 'package' => 'native_organization',
            'target_tool' => $tool, 'tools' => json_encode([$tool], JSON_THROW_ON_ERROR), 'operation' => 'grant',
            'status' => 'applied', 'expires_at' => now()->addHour(), 'grant_expires_at' => now()->addHour()]);
        DB::table('mcp_organization_tool_grants')->insert($scope + ['principal_id' => $principal, 'user_id' => $actor, 'principal_kind' => 'employee',
            'request_id' => $id, 'tool' => $tool, 'expires_at' => now()->addHour()]);
    }

    private function withNative(array $headers, string $token): array
    {
        return $headers + ['X-Nexum-Native-Bearer' => 'Bearer '.$token];
    }

    private function catalogue(array $headers): array
    {
        Auth::forgetGuards();

        return $this->getJson('/api/v1/agent-access/catalogue', $headers)->assertOk()->json('tools');
    }

    private function native(string $method, string $path, array $body, string $token, array $headers = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->json($method, $path, $body, $headers + ['Authorization' => 'Bearer '.$token]);
    }

    private function invoke(string $tool, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
