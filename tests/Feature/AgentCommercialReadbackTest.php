<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Models\CommercialDeliveryAttempt;
use App\Modules\Commercial\Models\Contracts\ClientContractTimeConsumption;
use App\Modules\Commercial\Models\Contracts\ContractItem;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Models\Economy\Units;
use App\Modules\Commercial\Models\Services\Services;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentCommercialReadbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_readiness_requires_the_delivery_customer_migration(): void
    {
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $migration = require database_path('migrations/2026_12_05_100000_bind_commercial_delivery_attempts_to_client.php');
        $migration->down();
        try {
            $this->getJson('/api/v1/agent-access/readiness')->assertServiceUnavailable()->assertJsonPath('ready', false);
        } finally {
            $migration->up();
        }
        $this->getJson('/api/v1/agent-access/readiness')->assertOk()->assertJsonPath('ready', true);
    }

    public function test_contract_reads_use_native_permission_and_exact_customer_and_object_grants(): void
    {
        $organization = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);

        $actor = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $token = $actor->createToken('fixture contract readback', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent',
            'X-Nexum-Expected-User' => (string) $actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $tool, array $args) => $this->postJson('/api/v1/agent-access/tools/nexum.contracts.'.$tool, ['arguments' => $args], $headers);

        $owner = User::factory()->create();
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        $fields = ['created_by' => $owner->id, 'start_date' => '2026-01-01', 'approval_status' => 'draft'];
        $contract = Contracts::query()->create($fields + ['client_id' => $client->id, 'description' => 'Granted contract', 'terms_snapshot' => 'private fixture text']);
        $otherContract = Contracts::query()->create($fields + ['client_id' => $other->id, 'description' => 'Other contract']);
        $item = ContractItem::withoutEvents(fn () => $contract->items()->create(['name' => 'Service fixture', 'unit_price' => 120,
            'quantity' => 3, 'unit' => 'hour', 'billing_interval' => 'monthly', 'cost_unit_price' => 30]));
        $nextItem = ContractItem::withoutEvents(fn () => $contract->items()->create(['name' => 'One time fixture', 'unit_price' => 40,
            'quantity' => 1, 'unit' => 'unit', 'billing_interval' => 'one_time']));
        $args = ['client_id' => $client->id, 'contract_id' => $contract->id];

        foreach (['items', 'pricing', 'terms_status'] as $tool) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id,
                'object_id' => $contract->id, 'tool' => 'nexum.contracts.'.$tool]);
            $call($tool, $args)->assertForbidden();
        }
        $actor->givePermissionTo(Permission::findOrCreate('commercial.contract_manage', 'web'));
        foreach (['items', 'pricing', 'terms_status'] as $tool) {
            $call($tool, array_replace($args, ['client_id' => $other->id, 'contract_id' => $otherContract->id]))->assertForbidden();
            $call($tool, array_replace($args, ['contract_id' => $otherContract->id]))->assertForbidden();
        }

        $first = $call('items', $args + ['limit' => 1])->assertOk()->assertJsonPath('contract_id', $contract->id)
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $item->id)->assertJsonPath('next_after', $item->id)
            ->assertJsonMissingPath('items.0.cost_unit_price');
        $call('items', $args + ['limit' => 1, 'after' => $first->json('next_after')])->assertOk()
            ->assertJsonPath('items.0.id', $nextItem->id)->assertJsonPath('next_after', null);
        $call('pricing', $args)->assertOk()->assertJsonPath('pricing.monthly.minor', 36000)
            ->assertJsonPath('revision', $first->json('revision'));
        $call('terms_status', $args)->assertOk()->assertJsonPath('snapshot_present.terms_snapshot', true)
            ->assertJsonPath('editable', true)->assertJsonMissingPath('terms_snapshot')->assertDontSee('private fixture text');
    }

    public function test_timebank_and_delivery_tools_check_customer_and_delivery_actor(): void
    {
        $organization = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $actor = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        foreach (['client.view', 'commercial.contract_manage'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('fixture timebank readback', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent',
            'X-Nexum-Expected-User' => (string) $actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $tool, array $args) => $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args], $headers);

        $owner = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        $unit = Units::query()->create(['name' => 'MCP hour', 'short' => 'mh']);
        $service = Services::query()->create(['sku' => 'MCP-TIMEBANK', 'name' => 'Fixture timebank', 'unitId' => $unit->id, 'status' => 'Active',
            'billing_cycle' => 'monthly', 'price_ex_vat' => 125, 'price_currency' => 'NOK', 'timebank_enabled' => true, 'timebank_minutes' => 600,
            'timebank_interval' => 'yearly', 'created_by_user_id' => $owner->id, 'updated_by_user_id' => $owner->id]);
        $fields = ['created_by' => $owner->id, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'];
        $bank = Contracts::query()->create($fields + ['client_id' => $client->id, 'description' => 'Fixture bank', 'approval_status' => 'won']);
        $draft = Contracts::query()->create($fields + ['client_id' => $client->id, 'description' => 'Fixture draft', 'approval_status' => 'draft']);
        $line = $bank->items()->create(['service_id' => $service->id, 'name' => 'Fixture line', 'quantity' => 1, 'unit_price' => 125,
            'price_currency' => 'NOK', 'billing_interval' => 'monthly', 'unit' => 'hour']);
        $consumption = ClientContractTimeConsumption::query()->create(['client_id' => $client->id, 'contract_id' => $bank->id,
            'contract_item_id' => $line->id, 'user_id' => $owner->id, 'work_date' => '2026-11-01', 'minutes' => 45, 'source' => 'quick_client',
            'note' => 'private employee note', 'period_start' => '2026-01-01', 'period_end' => '2026-12-31',
            'included_minutes_snapshot' => 600, 'used_before_minutes_snapshot' => 0, 'overused_minutes' => 0]);
        $deliveryFields = ['contract_id' => $draft->id, 'kind' => 'contract', 'state' => 'smtp_accepted', 'revision' => str_repeat('a', 64),
            'preview_hash' => str_repeat('b', 64), 'expires_at' => now()->addHour(), 'payload' => ['html' => 'private delivery payload']];
        $delivery = CommercialDeliveryAttempt::query()->create($deliveryFields + ['id' => (string) Str::uuid(), 'client_id' => $client->id, 'actor_id' => $actor->id]);
        $otherDelivery = CommercialDeliveryAttempt::query()->create($deliveryFields + ['id' => (string) Str::uuid(), 'client_id' => $client->id, 'actor_id' => $owner->id]);
        $legacyDelivery = CommercialDeliveryAttempt::query()->create($deliveryFields + ['id' => (string) Str::uuid(), 'actor_id' => $owner->id]);
        foreach (['nexum.timebank.balance' => 0, 'nexum.timebank.consumption' => $consumption->id, 'nexum.contracts.delivery' => $draft->id,
            'nexum.contracts.item_defaults' => $draft->id] as $tool => $object) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id, 'object_id' => $object, 'tool' => $tool]);
        }

        $args = ['client_id' => $client->id];
        $call('nexum.timebank.balance', $args + ['work_date' => '2026-11-09'])->assertOk()->assertJsonPath('items.0.contract_item_id', $line->id)
            ->assertJsonPath('items.0.used_minutes', 45)->assertJsonPath('items.0.remaining_minutes', 555)->assertJsonMissingPath('items.0.recent_consumptions');
        $call('nexum.timebank.balance', ['client_id' => $other->id])->assertForbidden();
        $call('nexum.timebank.consumption', $args + ['consumption_id' => $consumption->id])->assertOk()->assertJsonPath('minutes', 45)
            ->assertJsonPath('customer_charge_reversed', false)->assertJsonMissingPath('user_id')->assertDontSee('private employee note');
        $call('nexum.timebank.consumption', $args + ['consumption_id' => $consumption->id + 1])->assertForbidden();

        $contract = $args + ['contract_id' => $draft->id];
        $call('nexum.contracts.item_defaults', $contract + ['service_id' => $service->id])->assertOk()->assertJsonPath('item.service_id', $service->id)
            ->assertJsonPath('item.name', 'Fixture timebank')->assertJsonMissingPath('item.cost_unit_price');
        $this->assertFalse($draft->items()->exists());
        $call('nexum.contracts.delivery', $contract + ['delivery_id' => $delivery->id])->assertForbidden();
        $call('nexum.contracts.delivery', $contract + ['delivery_id' => $otherDelivery->id])->assertForbidden();

        $employee = (string) Str::uuid();
        $owner->givePermissionTo('commercial.contract_manage');
        $employeeToken = $owner->createToken('fixture employee delivery readback', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $employee, 'user_id' => $owner->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $employeeToken->accessToken->id, 'expires_at' => now()->addHour()]);
        $employeeHeaders = ['Authorization' => 'Bearer '.$employeeToken->plainTextToken, 'X-Nexum-Principal' => $employee,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $owner->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $readDelivery = function (array $arguments) use ($employeeHeaders) {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/nexum.contracts.delivery', ['arguments' => $arguments], $employeeHeaders);
        };
        DB::table('mcp_tool_grants')->insert(['principal_id' => $employee, 'client_id' => $client->id,
            'object_id' => $draft->id, 'tool' => 'nexum.contracts.delivery']);
        $readDelivery($contract + ['delivery_id' => $otherDelivery->id])->assertOk()->assertJsonPath('delivery.provider_submission_confirmed', true)
            ->assertJsonPath('delivery.inbox_delivery_confirmed', false)->assertDontSee('private delivery payload');
        $readDelivery($contract + ['delivery_id' => $delivery->id])->assertNotFound();
        $readDelivery($contract + ['delivery_id' => $legacyDelivery->id])->assertNotFound();

        $draft->forceFill(['client_id' => $other->id])->save();
        DB::table('mcp_tool_grants')->insert(['principal_id' => $employee, 'client_id' => $other->id,
            'object_id' => $draft->id, 'tool' => 'nexum.contracts.delivery']);
        $transferred = ['client_id' => $other->id, 'contract_id' => $draft->id];
        $readDelivery($contract + ['delivery_id' => $otherDelivery->id])->assertNotFound();
        $readDelivery($transferred + ['delivery_id' => $otherDelivery->id])->assertNotFound();
        $readDelivery($transferred + ['delivery_id' => $legacyDelivery->id])->assertNotFound();
        $newDelivery = CommercialDeliveryAttempt::query()->create($deliveryFields + ['id' => (string) Str::uuid(), 'client_id' => $other->id, 'actor_id' => $owner->id]);
        $readDelivery($transferred + ['delivery_id' => $newDelivery->id])->assertOk()->assertJsonPath('delivery.id', $newDelivery->id);
    }
}
