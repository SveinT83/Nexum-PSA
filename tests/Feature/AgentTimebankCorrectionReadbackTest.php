<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Models\CommercialCommandReceipt;
use App\Modules\Commercial\Models\Contracts\ClientContractTimeConsumption;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Models\Economy\Units;
use App\Modules\Commercial\Models\Services\Services;
use App\Modules\Commercial\Models\TimebankCorrection;
use App\Modules\Economy\Support\EconomyMutex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTimebankCorrectionReadbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_reads_require_native_permissions_customer_scope_and_the_original_receipt_actor(): void
    {
        $organization = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test',
            'commercial.timebank_corrections_enabled' => true]);
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $otherActor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $clientView = Permission::findOrCreate('client.view', 'web');
        $timebankView = Permission::findOrCreate('commercial.timebank.view', 'web');
        $employee->givePermissionTo($clientView, $timebankView);
        $machineId = (string) Str::uuid();
        $machine = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$machineId, 'status' => User::STATUS_DISABLED]);
        $machine->givePermissionTo($clientView, $timebankView);
        $employeeId = (string) Str::uuid();
        $employeeHeaders = $this->registerPrincipal($employeeId, $employee, $organization, 'employee');
        $machineHeaders = $this->registerPrincipal($machineId, $machine, $organization, 'agent');
        $customer = Client::factory()->create();
        $otherCustomer = Client::factory()->create();

        $createCorrection = fn (Client $client, string $date): TimebankCorrection => TimebankCorrection::query()->create([
            'client_id' => $client->id, 'actor_id' => $employee->id, 'kind' => 'adjustment', 'effective_date' => $date,
            'reason' => 'private correction reason', 'snapshot' => ['result' => ['draft_line_ids' => [47]]], 'created_at' => now(),
        ]);
        $current = $createCorrection($customer, '2026-11-11');
        $older = $createCorrection($customer, '2026-10-11');
        $other = $createCorrection($otherCustomer, '2026-11-11');
        $current->effects()->create(['adjustment_minutes' => -35]);
        $createReceipt = fn (User $actor, TimebankCorrection $correction): CommercialCommandReceipt => CommercialCommandReceipt::query()->create([
            'actor_key' => hash('sha256', 'staff:'.$actor->id), 'operation' => 'api.v1.commercial.timebank.corrections.adjustments',
            'key_hash' => hash('sha256', 'fixture receipt '.$correction->id), 'request_hash' => str_repeat('a', 64),
            'result' => ['data' => ['id' => $correction->id]], 'created_at' => now(),
        ]);
        $ownReceipt = $createReceipt($employee, $current);
        $otherActorReceipt = $createReceipt($otherActor, $current);
        $otherCustomerReceipt = $createReceipt($employee, $other);
        foreach ([$employeeId, $machineId] as $principal) {
            foreach (['history' => 0, 'correction' => $current->id, 'correction_operation' => 0] as $tool => $object) {
                DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $customer->id,
                    'object_id' => $object, 'tool' => 'nexum.timebank.'.$tool]);
            }
        }

        $args = ['client_id' => $customer->id];
        $this->callTool($employeeHeaders, 'history', $args + ['limit' => 1])->assertOk()
            ->assertJsonPath('items.0.correction_id', $current->id)->assertJsonPath('next_offset', 1)
            ->assertJsonMissingPath('items.0.detail')->assertDontSee('private correction reason');
        $this->callTool($employeeHeaders, 'history', $args + ['limit' => 1, 'offset' => 1])->assertOk()
            ->assertJsonPath('items.0.correction_id', $older->id)->assertJsonPath('next_offset', null);
        $this->callTool($employeeHeaders, 'history', $args + ['date_from' => '2026-11-01'])->assertOk()->assertJsonCount(1, 'items');
        $this->callTool($employeeHeaders, 'history', $args + ['source_type' => 'quick'])->assertOk()->assertJsonCount(0, 'items');
        $this->callTool($employeeHeaders, 'history', $args + ['date_from' => '2026-11-01', 'date_to' => '2026-10-01'])->assertUnprocessable();
        $this->callTool($employeeHeaders, 'history', ['client_id' => $otherCustomer->id])->assertForbidden();

        $this->callTool($employeeHeaders, 'correction', $args + ['correction_id' => $current->id])->assertOk()
            ->assertJsonPath('id', $current->id)->assertJsonPath('effects.0.adjustment_minutes', -35)
            ->assertJsonPath('preserved_employee_time', true)->assertJsonMissingPath('actor_id')
            ->assertJsonMissingPath('result')->assertDontSee('private correction reason');
        $this->callTool($employeeHeaders, 'correction', $args + ['correction_id' => $older->id])->assertForbidden();

        $this->callTool($employeeHeaders, 'correction_operation', $args + ['operation_id' => $ownReceipt->id])->assertOk()
            ->assertJsonPath('operation_id', $ownReceipt->id)->assertJsonPath('correction.id', $current->id)
            ->assertJsonMissingPath('correction.result')->assertDontSee('private correction reason');
        $this->callTool($employeeHeaders, 'correction_operation', $args + ['operation_id' => $otherActorReceipt->id])->assertNotFound();
        $this->callTool($employeeHeaders, 'correction_operation', $args + ['operation_id' => $otherCustomerReceipt->id])->assertNotFound();
        $employee->revokePermissionTo($clientView);
        $this->callTool($employeeHeaders, 'history', $args)->assertForbidden();

        Auth::forgetGuards();
        $this->getJson('/api/v1/agent-access/catalogue', $machineHeaders)->assertOk()
            ->assertDontSee('nexum.timebank.history')->assertDontSee('nexum.timebank.correction');
        $this->callTool($machineHeaders, 'history', $args)->assertForbidden();
    }

    public function test_employee_adjustment_requires_a_reviewed_revision_and_reuses_the_native_receipt(): void
    {
        $organization = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test',
            'commercial.timebank_corrections_enabled' => true]);
        $this->travelTo(now()->setDate(2026, 11, 12)->startOfDay());
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $employee->givePermissionTo(Permission::findOrCreate('client.view', 'web'), Permission::findOrCreate('commercial.timebank.view', 'web'),
            Permission::findOrCreate('commercial.timebank.adjust', 'web'));
        $headers = $this->registerPrincipal($principal, $employee, $organization, 'employee');

        $client = Client::factory()->create();
        $otherClient = Client::factory()->create();
        $unit = Units::create(['name' => 'Fixture timebank hour', 'short' => 'fh']);
        $service = Services::create(['sku' => 'MCP-ADJUSTMENT-FIXTURE', 'name' => 'Fixture timebank', 'unitId' => $unit->id,
            'status' => 'Active', 'billing_cycle' => 'monthly', 'price_ex_vat' => 100, 'price_currency' => 'NOK',
            'timebank_enabled' => true, 'timebank_minutes' => 600, 'timebank_interval' => 'yearly',
            'created_by_user_id' => $employee->id, 'updated_by_user_id' => $employee->id]);
        $contractFields = ['description' => 'Fixture bank', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'approval_status' => 'won', 'created_by' => $employee->id];
        $contract = Contracts::create($contractFields + ['client_id' => $client->id]);
        $otherContract = Contracts::create($contractFields + ['client_id' => $otherClient->id]);
        $lineFields = ['service_id' => $service->id, 'name' => 'Fixture hours', 'quantity' => 1, 'unit_price' => 100,
            'price_currency' => 'NOK', 'billing_interval' => 'monthly', 'unit' => 'hour'];
        $line = $contract->items()->create($lineFields);
        $otherLine = $otherContract->items()->create($lineFields);
        $original = ClientContractTimeConsumption::create(['client_id' => $client->id, 'contract_id' => $contract->id,
            'contract_item_id' => $line->id, 'user_id' => $employee->id, 'work_date' => '2026-11-01', 'minutes' => 120,
            'source' => 'quick_client', 'note' => 'fixture employee work', 'period_start' => '2026-01-01', 'period_end' => '2026-12-31',
            'included_minutes_snapshot' => 600, 'used_before_minutes_snapshot' => 0, 'overused_minutes' => 0]);
        $originalWork = $original->fresh()->getRawOriginal();
        foreach (['adjustment_preview', 'apply_adjustment', 'apply_adjustment_receipt'] as $tool) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id,
                'object_id' => $contract->id, 'tool' => 'nexum.timebank.'.$tool]);
        }
        $reference = ['client_id' => $client->id, 'contract_id' => $contract->id, 'contract_item_id' => $line->id];
        $arguments = $reference + ['effective_date' => '2026-11-12', 'mode' => 'custom', 'target_minutes' => 300, 'reason' => 'reviewed test adjustment'];
        $this->callTool($headers, 'adjustment_preview', array_replace($arguments, ['contract_item_id' => $otherLine->id]))->assertNotFound();
        $this->callTool($headers, 'adjustment_preview', Arr::except($arguments, ['target_minutes']))->assertUnprocessable();
        $revision = EconomyMutex::revision();
        $preview = $this->callTool($headers, 'adjustment_preview', $arguments)->assertOk()->assertJsonPath('allowed', true)
            ->assertJsonPath('before_signed_minutes', 480)->assertJsonPath('adjustment_minutes', -180)
            ->assertJsonMissingPath('dependency')->assertJsonMissingPath('preview_token')->json();
        $this->assertSame($revision, EconomyMutex::revision());
        $this->assertDatabaseCount('commercial_timebank_corrections', 0);
        $key = (string) Str::uuid();
        $apply = $arguments + ['preview_proof' => $preview['preview_proof'], 'expected_revision' => $preview['revision'], 'idempotency_key' => $key];
        $this->callTool($headers, 'apply_adjustment', array_replace($apply, ['expected_revision' => str_repeat('0', 64)]))->assertConflict();
        $this->assertDatabaseCount('commercial_timebank_corrections', 0);
        $applied = $this->callTool($headers, 'apply_adjustment', $apply)->assertOk()->assertJsonPath('replayed', false)
            ->assertJsonPath('correction.effects.0.adjustment_minutes', -180)->assertJsonPath('correction.preserved_employee_time', true)
            ->assertDontSee('reviewed test adjustment');
        $this->assertSame($revision + 1, EconomyMutex::revision());
        $this->callTool($headers, 'apply_adjustment', $apply)->assertOk()->assertJsonPath('replayed', true)
            ->assertJsonPath('operation_id', $applied->json('operation_id'));
        $this->assertDatabaseCount('commercial_timebank_corrections', 1);
        $this->assertDatabaseCount('commercial_command_receipts', 1);
        $this->assertSame($originalWork, $original->fresh()->getRawOriginal());
        $this->callTool($headers, 'apply_adjustment_receipt', $reference + ['idempotency_key' => $key])->assertOk()
            ->assertJsonPath('operation_status', 'committed')->assertJsonPath('operation_id', $applied->json('operation_id'));
        $this->callTool($headers, 'apply_adjustment_receipt', $reference + ['idempotency_key' => (string) Str::uuid()])->assertOk()
            ->assertJsonPath('operation_status', 'not_found');
    }

    private function registerPrincipal(string $principal, User $actor, string $organization, string $kind): array
    {
        $token = $actor->createToken('fixture correction readback', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => $kind,
            'X-Nexum-Expected-User' => (string) $actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
    }

    private function callTool(array $headers, string $tool, array $arguments): \Illuminate\Testing\TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/nexum.timebank.'.$tool, ['arguments' => $arguments], $headers);
    }
}
