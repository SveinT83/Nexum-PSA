<?php

namespace Tests\Feature;

use App\Models\Core\User;
use App\Modules\Storage\Models\Item;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class NativeStockOrganizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_tools_keep_native_actor_revision_and_receipts(): void
    {
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        [$actor, $caller] = $this->bind('employee', ['storage.view', 'storage.manage_settings', 'storage.item_manage',
            'storage.stock_adjust', 'integration.mcp.request']);
        [, $approver] = $this->bind('approver', ['integration.mcp.approve']);
        [, $provisioner] = $this->bind('provisioner', ['integration.mcp.provision']);
        $read = $actor->createToken('Synthetic native inventory read', ['storage.read'])->plainTextToken;
        $token = $actor->createToken('Synthetic native inventory commands', ['storage.read', 'storage.create', 'storage.update'])->plainTextToken;
        $headers = $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$token];
        $readOnlyHeaders = $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$read];
        $warehouseArgs = ['body' => ['name' => 'Synthetic inventory warehouse'], 'idempotency_key' => 'fixture-warehouse'];
        $this->tool('warehouses.store.post', $warehouseArgs, $headers)->assertForbidden();
        foreach (['warehouses.store.post', 'boxes.store.post', 'items.store.post', 'items.show.get', 'items.update.patch',
            'items.adjust.post', 'items.movements.get', 'items.destroy.delete'] as $tool) {
            $this->grant('nexum.org.storage.'.$tool, $caller, $approver, $provisioner);
        }
        $this->tool('warehouses.store.post', $warehouseArgs, $readOnlyHeaders)->assertForbidden();
        $warehouse = $this->tool('warehouses.store.post', $warehouseArgs, $headers)->assertOk()->assertJsonPath('status', 201)->json('body.data.id');
        $box = $this->tool('boxes.store.post', ['body' => ['warehouse_id' => $warehouse, 'barcode_type' => 'QR', 'status' => 'in_stock'],
            'idempotency_key' => 'fixture-box'], $headers)->assertOk()->assertJsonPath('status', 201)->json('body.data.id');
        $item = $this->tool('items.store.post', ['body' => ['warehouse_id' => $warehouse, 'box_id' => $box,
            'sku' => 'fixture-stock', 'name' => 'Synthetic stock item', 'purchase_price' => 32.50],
            'idempotency_key' => 'fixture-item'], $headers)->assertOk()->assertJsonPath('status', 201)->json('body.data.id');
        $scope = ['path' => ['item' => $item]];
        $etag = $this->tool('items.show.get', $scope, $headers)->assertOk()->assertJsonMissingPath('body.data.movements')->json('headers.ETag');
        $patch = $scope + ['headers' => ['If-Match' => $etag], 'body' => ['name' => 'Reviewed stock item'],
            'idempotency_key' => 'fixture-update'];
        $this->tool('items.update.patch', $patch, $headers)->assertOk()->assertJsonPath('body.data.name', 'Reviewed stock item');

        $adjust = $scope + ['headers' => ['If-Match' => $etag], 'body' => ['delta' => 3, 'reason' => 'Synthetic count'],
            'idempotency_key' => 'fixture-adjust'];
        $this->tool('items.adjust.post', $adjust, $headers)->assertStatus(412);
        $current = $this->tool('items.show.get', $scope, $headers)->assertOk()->json('headers.ETag');
        $adjust['headers']['If-Match'] = $current;
        $result = $this->tool('items.adjust.post', $adjust, $headers)->assertOk()->assertJsonPath('body.data.qty_on_hand', 3)
            ->assertJsonMissingPath('body.data.purchase_price')->assertJsonMissingPath('body.data.movements')->json();
        $this->tool('items.adjust.post', $adjust + ['receipt_only' => true], $headers)->assertOk()->assertExactJson($result);
        $this->tool('items.movements.get', $scope, $headers)->assertOk()->assertJsonPath('body.data.0.qty_after', 3)
            ->assertJsonMissingPath('body.data.0.actor')->assertJsonMissingPath('body.data.0.reason');
        $this->assertDatabaseCount('storage_movements', 1);
        $this->assertSame(3, (int) Item::findOrFail($item)->qty_on_hand);

        $current = $this->tool('items.show.get', $scope, $headers)->assertOk()->json('headers.ETag');
        $delete = $scope + ['headers' => ['If-Match' => $current], 'idempotency_key' => 'fixture-delete'];
        $this->tool('items.destroy.delete', $delete, $headers)->assertUnprocessable();
        $this->tool('items.adjust.post', $scope + ['headers' => ['If-Match' => $current],
            'body' => ['adjustment_mode' => 'set', 'quantity' => 0, 'reason' => 'Synthetic zero count'],
            'idempotency_key' => 'fixture-zero'], $headers)->assertOk()->assertJsonPath('body.data.qty_on_hand', 0);
        $delete['headers']['If-Match'] = $this->tool('items.show.get', $scope, $headers)->assertOk()->json('headers.ETag');
        $deleted = $this->tool('items.destroy.delete', $delete, $headers)->assertOk()->assertJsonPath('status', 204)->json();
        $this->tool('items.destroy.delete', $delete + ['receipt_only' => true], $headers)->assertExactJson($deleted);
        $this->assertSoftDeleted('storage_items', ['id' => $item]);

        $actor->revokePermissionTo(['storage.view', 'storage.item_manage']);
        $this->tool('items.adjust.post', $adjust + ['receipt_only' => true], $headers)->assertOk()->assertExactJson($result);
        $this->tool('items.show.get', $scope, $headers)->assertForbidden();
        $actor->revokePermissionTo('storage.stock_adjust');
        $this->tool('items.adjust.post', $adjust + ['receipt_only' => true], $headers)->assertForbidden();
        $this->assertDatabaseCount('storage_movements', 2);
    }

    public function test_disabled_system_actor_cannot_use_native_storage_with_a_role_and_real_token(): void
    {
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        [$agent, $caller] = $this->bind('agent', ['storage.view', 'storage.manage_settings', 'integration.mcp.request']);
        $native = $agent->createToken('Synthetic native agent stock scope', ['storage.read', 'storage.create'])->plainTextToken;
        $this->callWith('GET', '/api/v1/storage/items', [], ['Authorization' => 'Bearer '.$native])->assertForbidden();
        $this->callWith('POST', '/api/v1/storage/warehouses', ['name' => 'Denied warehouse'], ['Authorization' => 'Bearer '.$native])->assertForbidden();
        $this->callWith('POST', '/api/v1/agent-access/organization-requests', ['request_id' => (string) Str::uuid(),
            'target_id' => $caller['X-Nexum-Principal'], 'tool_name' => 'nexum.org.storage.items.index.get',
            'operation' => 'grant', 'grant_expires_at' => now()->addMinutes(10)->toRfc3339String()], $caller)->assertUnprocessable();
    }

    private function grant(string $tool, array $caller, array $approver, array $provisioner): void
    {
        $id = Str::uuid()->toString();
        $this->callWith('POST', '/api/v1/agent-access/organization-requests', ['request_id' => $id, 'target_id' => $caller['X-Nexum-Principal'],
            'tool_name' => $tool, 'operation' => 'grant', 'grant_expires_at' => now()->addMinutes(10)->toRfc3339String()], $caller)->assertOk();
        $this->callWith('POST', '/api/v1/agent-access/requests/'.$id.'/approve', [], $approver)->assertOk();
        $this->callWith('POST', '/api/v1/agent-access/requests/'.$id.'/apply', [], $provisioner)->assertOk();
    }

    private function bind(string $kind, array $permissions): array
    {
        $id = Str::uuid()->toString();
        $machine = in_array($kind, ['agent', 'provisioner'], true);
        $actor = User::factory()->create(['status' => $machine ? User::STATUS_DISABLED : User::STATUS_ACTIVE,
            'is_system_actor' => $machine, 'system_actor_key' => $machine ? 'agentkontoret:'.$id : null]);
        foreach ($permissions as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $audience = match ($kind) {
            'approver' => 'approve',
            'provisioner' => 'provision',
            default => 'use',
        };
        $token = $actor->createToken('Synthetic stock MCP', ['nexum.mcp.'.$audience], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind,
            'organization_id' => config('agent-access.organization_id'), 'environment' => 'test', 'department' => 'fixtures',
            'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id]];
    }

    private function tool(string $suffix, array $args, array $headers): TestResponse
    {
        return $this->callWith('POST', '/api/v1/agent-access/tools/nexum.org.storage.'.$suffix, ['arguments' => $args], $headers);
    }

    private function callWith(string $method, string $path, array $data, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->json($method, $path, $data, $headers + ['X-Correlation-ID' => Str::uuid()->toString()]);
    }
}
