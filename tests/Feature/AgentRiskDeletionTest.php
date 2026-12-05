<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Models\Risk\RiskAssessment;
use App\Models\Risk\RiskItemUpdate;
use App\Modules\Risk\Support\RiskRevision;
use App\Modules\WorkContext\Actions\ResolveWorkContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class AgentRiskDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_deletions_preserve_native_ownership_history_and_original_receipt_scope(): void
    {
        $org = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        [$root, $rootId, $rootHeaders] = $this->employee($org, superuser: true);
        [$owner, $ownerId, $ownerHeaders] = $this->employee($org);
        [, $strangerId, $strangerHeaders] = $this->employee($org);
        $client = Client::factory()->create(['active' => true]);
        $foreign = Client::factory()->create(['active' => true]);
        $scope = ['client_id' => $client->id];
        $assessment = RiskAssessment::query()->create(['title' => 'Fixture assessment', 'status' => 'approved', 'client_id' => $client->id]);
        $item = $assessment->items()->create(['title' => 'Fixture item', 'status' => 'mitigated', 'likelihood' => 2, 'impact' => 2]);
        $initial = $item->updates()->create(['created_by' => $root->id, 'note' => 'Initial', 'status' => 'open', 'likelihood' => 3, 'impact' => 4]);
        $latest = $item->updates()->create(['created_by' => $owner->id, 'note' => 'Latest', 'status' => 'mitigated', 'likelihood' => 2, 'impact' => 2]);
        foreach ([$ownerId, $rootId, $strangerId] as $identity) {
            foreach (['operation' => null, 'delete_assessment' => $assessment->id, 'delete_assessment_receipt' => $assessment->id,
                'delete_item' => $item->id, 'delete_item_receipt' => $item->id,
                'delete_item_update' => $latest->id, 'delete_item_update_receipt' => $latest->id] as $name => $object) {
                $this->grant($identity, $client->id, $name, $object);
            }
        }
        foreach (['operation' => null, 'delete_item_update' => $latest->id, 'delete_item_update_receipt' => $latest->id] as $name => $object) {
            $this->grant($ownerId, $foreign->id, $name, $object);
        }

        $update = $scope + ['risk_update_id' => $latest->id, 'expected_revision' => RiskRevision::of($latest),
            'idempotency_key' => (string) Str::uuid(), 'confirm_delete' => true];
        $this->tool('delete_item_update', $update, $strangerHeaders)->assertForbidden();
        $this->tool('delete_item_update', array_replace($update, ['confirm_delete' => false]), $ownerHeaders)->assertUnprocessable();
        $this->assertNotNull(RiskItemUpdate::query()->find($latest->id));
        $historyReceipt = $this->tool('delete_item_update', $update, $ownerHeaders)->assertOk()
            ->assertJsonPath('data.deleted', true)->assertJsonPath('data.resource_type', 'update')->assertJsonMissingPath('_risk_deleted_update_scope')->json();
        $this->assertNull(RiskItemUpdate::query()->find($latest->id));
        $this->assertNotNull(RiskItemUpdate::query()->find($initial->id));
        $this->assertSame(12, $item->refresh()->score);
        $this->assertSame('open', $item->status);
        $this->assertSame('in_progress', $assessment->refresh()->status);
        $this->tool('delete_item_update', $update, $ownerHeaders)->assertOk()->assertExactJson($historyReceipt);
        $this->tool('delete_item_update', $update, $rootHeaders)->assertNotFound();
        $this->tool('delete_item_update', array_replace($update, ['client_id' => $foreign->id]), $ownerHeaders)->assertNotFound();
        $lookup = $scope + ['receipt_id' => $historyReceipt['receipt_id']];
        $this->tool('operation', $lookup, $ownerHeaders)->assertOk()->assertExactJson(['data' => ['id' => $historyReceipt['receipt_id'],
            'state' => 'completed', 'resource_type' => 'update', 'resource_id' => $latest->id]]);
        $this->tool('operation', $lookup, $rootHeaders)->assertNotFound();
        $this->tool('operation', array_replace($lookup, ['client_id' => $foreign->id]), $ownerHeaders)->assertNotFound();

        $itemInput = $scope + ['risk_item_id' => $item->id, 'expected_revision' => RiskRevision::of($item), 'idempotency_key' => (string) Str::uuid(), 'confirm_delete' => true];
        $this->tool('delete_item', $itemInput, $ownerHeaders)->assertForbidden();
        $this->tool('delete_item', array_replace($itemInput, ['expected_revision' => str_repeat('0', 64)]), $rootHeaders)->assertConflict();
        $itemReceipt = $this->tool('delete_item', $itemInput, $rootHeaders)->assertOk()->assertJsonPath('data.resource_type', 'item')->json();
        $this->assertSoftDeleted($item);
        $this->assertNotNull(RiskItemUpdate::query()->find($initial->id));
        $this->tool('delete_item', $itemInput, $rootHeaders)->assertOk()->assertExactJson($itemReceipt);
        $this->tool('delete_item_receipt', $scope + ['scope_id' => $item->id, 'idempotency_key' => $itemInput['idempotency_key']], $rootHeaders)
            ->assertOk()->assertExactJson($itemReceipt);

        $assessmentInput = $scope + ['risk_assessment_id' => $assessment->id, 'expected_revision' => RiskRevision::of($assessment),
            'idempotency_key' => (string) Str::uuid(), 'confirm_delete' => true];
        $this->tool('delete_assessment', $assessmentInput, $ownerHeaders)->assertForbidden();
        $assessmentReceipt = $this->tool('delete_assessment', $assessmentInput, $rootHeaders)->assertOk()->assertJsonPath('data.resource_type', 'assessment')->json();
        $this->assertSoftDeleted($assessment);
        $this->tool('delete_assessment', $assessmentInput, $rootHeaders)->assertOk()->assertExactJson($assessmentReceipt);
        $this->tool('operation', $scope + ['receipt_id' => $itemReceipt['receipt_id']], $rootHeaders)->assertOk()->assertJsonPath('data.resource_type', 'item');
        $this->tool('operation', $lookup, $ownerHeaders)->assertOk();

        DB::table('mcp_tool_grants')->where('principal_id', $ownerId)->where('tool', 'nexum.risk.delete_item_update')->where('client_id', $client->id)->delete();
        $this->tool('operation', $lookup, $ownerHeaders)->assertForbidden();
        $this->tool('delete_item_update_receipt', $scope + ['scope_id' => $latest->id, 'idempotency_key' => $update['idempotency_key']], $ownerHeaders)
            ->assertForbidden();
        $this->grant($ownerId, $client->id, 'delete_item_update', $latest->id);
        RiskAssessment::withTrashed()->whereKey($assessment->id)->update(['client_id' => $foreign->id,
            'work_context_id' => app(ResolveWorkContext::class)->fromClientId($foreign->id)->id]);
        $this->tool('operation', $lookup, $ownerHeaders)->assertNotFound();
        $this->tool('delete_item_update', $update, $ownerHeaders)->assertNotFound();
        $this->tool('delete_assessment', $assessmentInput, $rootHeaders)->assertNotFound();
        $this->assertDatabaseCount('mcp_operation_receipts', 3);
    }

    public function test_native_receipts_never_cross_into_direct_mcp_even_for_the_same_employee(): void
    {
        $org = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        [$owner, $ownerId, $ownerHeaders] = $this->employee($org);
        $client = Client::factory()->create(['active' => true]);
        $this->grant($ownerId, $client->id, 'operation');
        $this->grant($ownerId, $client->id, 'create_assessment');
        $nativeToken = $owner->createToken('native Risk fixture', ['risk.create', 'risk.operations.read'], now()->addHour());
        $nativeHeaders = ['Authorization' => 'Bearer '.$nativeToken->plainTextToken, 'Idempotency-Key' => 'native-risk-fixture'];
        Auth::forgetGuards();
        $native = $this->postJson('/api/v1/risk/assessments', ['title' => 'Native Risk fixture', 'client_id' => $client->id], $nativeHeaders)
            ->assertCreated()->json('operation.id');
        Auth::forgetGuards();
        $this->getJson('/api/v1/risk/operations/'.$native, $nativeHeaders)->assertOk();
        $this->tool('operation', ['client_id' => $client->id, 'receipt_id' => $native], $ownerHeaders)->assertNotFound();

        $direct = $this->tool('create_assessment', ['client_id' => $client->id, 'title' => 'Direct Risk fixture', 'idempotency_key' => (string) Str::uuid()], $ownerHeaders)
            ->assertOk()->json('receipt_id');
        $this->tool('operation', ['client_id' => $client->id, 'receipt_id' => $direct], $ownerHeaders)->assertOk()->assertJsonPath('data.id', $direct);
        Auth::forgetGuards();
        $this->getJson('/api/v1/risk/operations/'.$direct, $nativeHeaders)->assertNotFound();
    }

    private function employee(string $org, bool $superuser = false): array
    {
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach (['risk.view', 'risk.create', 'risk.delete'] as $permission) {
            $employee->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        if ($superuser) {
            $employee->assignRole(Role::findOrCreate('Superuser', 'web'));
        }
        $principal = (string) Str::uuid();
        $token = $employee->createToken('Risk deletion direct fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $employee->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => $org, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return [$employee, $principal, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $employee->id, 'X-Correlation-ID' => (string) Str::uuid()]];
    }

    private function grant(string $principal, int $clientId, string $name, ?int $object = null): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $clientId,
            'tool' => 'nexum.risk.'.$name, 'object_id' => $object ?? 0]);
    }

    private function tool(string $name, array $arguments, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/nexum.risk.'.$name, ['arguments' => $arguments], $headers);
    }
}
