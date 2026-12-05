<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Models\Cost;
use App\Modules\Commercial\Models\Economy\Units;
use App\Modules\Commercial\Models\Services\Services;
use App\Modules\Commercial\Models\Sla\Sla;
use App\Modules\Commercial\Models\Terms\terms;
use App\Modules\Commercial\Models\TimeRate;
use App\Modules\Documentation\Models\Vendor;
use App\Modules\Integration\Support\AgentCommercialCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AgentCommercialCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_contexts_match_native_and_only_records_referenced_on_current_contract_can_be_read(): void
    {
        $org = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $tools = AgentCommercialCatalog::definitions();
        foreach (array_unique(array_column($tools, 'permission')) as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('fixture', ['nexum.mcp.use'], now()->addHour());
        $native = $actor->createToken('native fixture', ['commercial.read'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'kind' => 'employee', 'user_id' => $actor->id,
            'organization_id' => $org, 'environment' => 'test', 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        $call = function ($name, $args = []) use ($headers, $client) {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/nexum.commercial_catalog.'.$name,
                ['arguments' => $args + ['client_id' => $client->id]], $headers);
        };
        $grant = fn ($name, $object) => DB::table('mcp_tool_grants')->insert(['principal_id' => $principal,
            'tool' => $name, 'object_id' => $object, 'client_id' => $client->id]);
        $unit = Units::create(['name' => 'Catalog unit', 'short' => 'cu']);
        $service = Services::create(['sku' => 'CATALOG', 'name' => 'Catalog service', 'unitId' => $unit->id, 'status' => 'Active',
            'billing_cycle' => 'monthly', 'price_ex_vat' => 25, 'price_currency' => 'NOK', 'created_by_user_id' => $actor->id,
            'updated_by_user_id' => $actor->id]);
        $slaFields = ['name' => 'Catalog SLA', 'description' => 'fixture', 'created_by_user_id' => $actor->id];
        foreach (['low', 'medium', 'high'] as $priority) {
            foreach (['firstResponse', 'onsite'] as $measure) {
                $slaFields[$priority.'_'.$measure] = 2;
                $slaFields[$priority.'_'.$measure.'_type'] = 'Hours';
            }
        }
        $sla = Sla::create($slaFields);
        $contract = Contracts::create(['client_id' => $client->id, 'description' => 'Fixture contract', 'sla_id' => $sla->id,
            'start_date' => '2026-01-01', 'approval_status' => 'draft', 'created_by' => $actor->id]);
        $item = $contract->items()->create(['service_id' => $service->id, 'name' => 'Catalog line', 'unit_price' => 25, 'quantity' => 1,
            'price_currency' => 'NOK', 'billing_interval' => 'monthly', 'unit' => 'hour']);
        $rate = TimeRate::create(['name' => 'Catalog rate', 'slug' => 'catalog-rate', 'code' => 'CATALOG', 'unit' => 'hour', 'amount_ex_vat' => 120]);
        $item->timeRates()->create(['time_rate_id' => $rate->id, 'name' => 'Catalog rate copy', 'amount_ex_vat' => 120]);
        $term = terms::create(['name' => 'Catalog terms', 'type' => 'terms', 'content' => 'fixture']);
        $service->serviceTerms()->attach($term);
        $cost = Cost::create(['name' => 'Catalog cost', 'note' => 'Fixture', 'cost' => 5, 'unitId' => $unit->id, 'recurrence' => 'month',
            'vendor_id' => Vendor::create(['name' => 'Catalog vendor'])->id, 'created_by_user_id' => $actor->id, 'updated_by_user_id' => $actor->id]);
        $service->costRelations()->create(['costId' => $cost->id]);
        $scope = ['contract_id' => $contract->id];
        foreach ($tools as $name => $definition) {
            $grant($name, isset($definition['fields']['contract_id']) ? $contract->id : 0);
        }
        $call('services_list', $scope)->assertForbidden();
        $grant('nexum.contracts.items', $contract->id);
        $refs = ['services' => $service, 'costs' => $cost, 'terms' => $term, 'units' => $unit, 'slas' => $sla, 'time_rates' => $rate];
        foreach ([...array_keys($refs), 'packages'] as $kind) {
            Auth::forgetGuards();
            $path = '/api/v1/commercial/'.str_replace('_', '-', $kind).'/context';
            $expected = $this->getJson($path, ['Authorization' => 'Bearer '.$native->plainTextToken])->assertOk()->json();
            $call($kind.'_context')->assertExactJson($expected);
            $lookup = match ($kind) {
                'services', 'costs', 'packages' => 'units', 'time_rates' => 'time-rates', default => $kind,
            };
            $call($kind.'_lookup', $scope + ['lookup' => $lookup])->assertOk()
                ->assertJsonPath('items.0.id', $refs[str_replace('-', '_', $lookup)]->id);
            if (isset($refs[$kind])) {
                $call($kind.'_list', $scope)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $refs[$kind]->id);
                $call($kind.'_get', $scope + ['catalog_id' => $refs[$kind]->id])->assertOk()->assertJsonPath('data.name', $refs[$kind]->name);
            }
        }
        $notReferenced = Units::create(['name' => 'Other unit', 'short' => 'ou']);
        $call('units_get', $scope + ['catalog_id' => $notReferenced->id])->assertNotFound();
        $call('packages_lookup', $scope + ['lookup' => 'vendors'])->assertUnprocessable();
        DB::table('mcp_tool_grants')->where('principal_id', $principal)->where('tool', 'nexum.commercial_catalog.units_list')->delete();
        $call('services_lookup', $scope + ['lookup' => 'units'])->assertForbidden();
        $contract->update(['client_id' => $other->id]);
        $call('services_get', $scope + ['catalog_id' => $service->id])->assertNotFound();
        $actor->revokePermissionTo('commercial.service_manage');
        $call('services_context')->assertForbidden();
    }
}
