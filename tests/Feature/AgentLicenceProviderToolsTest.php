<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Clients\Support\ClientLicenceRevision;
use App\Modules\Commercial\Models\Contracts\ContractItem;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Models\Economy\Units;
use App\Modules\Commercial\Models\Services\Services;
use App\Modules\Integration\Jobs\CloudFactorySyncJob;
use App\Modules\Integration\Models\CloudFactory\ClientLink;
use App\Modules\Integration\Models\CloudFactory\Offer;
use App\Modules\Integration\Models\CloudFactory\Operation;
use App\Modules\Integration\Models\CloudFactory\Subscription;
use App\Modules\Integration\Services\CloudFactory\CloudFactoryIntegration;
use App\Modules\Integration\Support\AgentLicenceProviderTools;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ProviderRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentLicenceProviderToolsTest extends TestCase
{
    private const PROVIDER = 'https://cloudfactory.fixture.test';

    private const CUSTOMER = '44444444-4444-4444-8444-444444444444';

    protected function setUp(): void
    {
        parent::setUp();
        // The fake transport must observe genuinely committed intent outside a test transaction.
        $this->artisan('migrate:fresh', ['--force' => true]);
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test', 'clients-api.provider_writes_enabled' => false]);
        Http::preventStrayRequests();
        Queue::fake();
    }

    public function test_four_employee_operations_submit_once_under_native_intent_and_have_read_only_receipts(): void
    {
        [$employee, $client, $offer, $subscription, $headers] = $this->fixture();
        $send = function (ProviderRequest $request) {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseHas('client_api_commands', ['state' => 'running']);
            $this->assertContains($request->method(), ['POST', 'PATCH']);

            return Http::response(['id' => 'fixture-submission']);
        };
        $base = self::PROVIDER;
        $externalClient = self::CUSTOMER;
        Http::fake([
            "$base/Microsoft/Seats/$externalClient" => $send,
            "$base/Microsoft/Seat/$externalClient/Quantity?acceptedTOS=true" => $send,
            "$base/MicrosoftSubscriptionsManagement/$externalClient/Subscription/fixture-subscription/ToogleAutoRenew" => $send,
            "$base/Microsoft/Seat/$externalClient/Status/Suspend?acceptedTOS=true" => $send,
        ]);
        $issue = $this->arguments($client, ['offer_id' => $offer->id, 'quantity' => 2]);
        $this->invokeTool('issue', $issue, $headers)->assertConflict();
        Http::assertNothingSent();
        $this->assertDatabaseCount('client_api_commands', 0);
        config(['clients-api.provider_writes_enabled' => true]);
        $this->invokeTool('issue', $this->arguments($client, ['offer_id' => $offer->id, 'quantity' => 2]), array_diff_key($headers, ['X-Nexum-Native-Bearer' => true]))
            ->assertForbidden();
        $this->invokeTool('issue_receipt', $issue, $headers)->assertNotFound();
        Http::assertNothingSent();

        $other = Client::factory()->create();
        $foreignLink = ClientLink::create(['integration_id' => $subscription->integration_id, 'client_id' => $other->id,
            'external_customer_id' => (string) Str::uuid(), 'match_method' => 'manual']);
        $subscription->forceFill(['client_link_id' => $foreignLink->id])->save();
        $badOwnership = $this->arguments($client, ['subscription_id' => $subscription->id, 'status' => 'suspend']);
        $this->invokeTool('status', $badOwnership, $headers)->assertNotFound();
        $subscription->forceFill(['client_link_id' => ClientLink::where('client_id', $client->id)->value('id')])->save();
        $this->invokeTool('status', array_replace($badOwnership, ['client_id' => $other->id]), $headers)->assertForbidden();
        Http::assertNothingSent();

        $submitted = [];
        foreach (['issue' => ['offer_id' => $offer->id, 'quantity' => 2], 'quantity' => ['quantity' => 3],
            'renewal' => ['enabled' => false], 'status' => ['status' => 'suspend']] as $kind => $body) {
            $arguments = $this->arguments($client, $body + ($kind === 'issue' ? [] : ['subscription_id' => $subscription->id]));
            $submitted[$kind] = $arguments;
            $response = $this->invokeTool($kind, $arguments, $headers)->assertAccepted()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.confirmed', false);
            $this->invokeTool($kind, $arguments, $headers)->assertAccepted()->assertJsonPath('replayed', true);
            $this->invokeTool($kind.'_receipt', $arguments, $headers)->assertOk()->assertJsonPath('operation_id', $response->json('operation_id'))
                ->assertJsonPath('state', 'completed')->assertJsonPath('data.status', 'submitted')->assertJsonPath('confirmed', false);
        }
        $this->assertDatabaseCount('client_api_commands', 4);
        $this->assertDatabaseCount('cloudfactory_operations', 4);
        Http::assertSentCount(4);
        Queue::assertPushed(CloudFactorySyncJob::class, 4);

        $otherToken = $employee->createToken('Different native token', ['clients.licenses.write'], now()->addHour());
        $this->invokeTool('status_receipt', $arguments, array_replace($headers, ['X-Nexum-Native-Bearer' => 'Bearer '.$otherToken->plainTextToken]))->assertNotFound();
        $this->invokeTool('status_receipt', array_replace($arguments, ['status' => 'activate']), $headers)->assertConflict();
        config(['clients-api.provider_writes_enabled' => false]);
        $this->invokeTool('status_receipt', $arguments, $headers)->assertOk();

        DB::table('mcp_tool_grants')->where('principal_id', $headers['X-Nexum-Principal'])->where('tool', 'nexum.licenses.status')->delete();
        $this->invokeTool('status_receipt', $arguments, $headers)->assertForbidden();
        $employee->revokePermissionTo('integration.cloudfactory_write');
        $this->invokeTool('issue', $issue, $headers)->assertForbidden();
        $employee->givePermissionTo('integration.cloudfactory_write');
        $this->invokeTool('issue_receipt', $submitted['issue'], $headers)->assertOk();
        $employee->tokens()->where('name', 'Native fixture')->delete();
        $this->invokeTool('issue_receipt', $submitted['issue'], $headers)->assertForbidden();
        Http::assertSentCount(4);
    }

    public function test_uncertain_native_outcome_is_read_back_without_another_provider_attempt(): void
    {
        [, $client, $offer, , $headers] = $this->fixture();
        config(['clients-api.provider_writes_enabled' => true]);
        $calls = 0;
        Http::fake([self::PROVIDER.'/Microsoft/Seats/'.self::CUSTOMER => function () use (&$calls) {
            $calls++;
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseHas('client_api_commands', ['state' => 'running']);

            throw new ConnectionException('Synthetic response lost');
        }]);
        $arguments = $this->arguments($client, ['offer_id' => $offer->id, 'quantity' => 2]);
        $receipt = $this->invokeTool('issue', $arguments, $headers)->assertAccepted()->assertJsonPath('state', 'unknown')
            ->assertJsonPath('reconciliation_required', true)->json('operation_id');
        $this->assertGreaterThan(0, $calls);
        $before = $calls;
        $this->invokeTool('issue_receipt', $arguments, $headers)->assertOk()->assertJsonPath('operation_id', $receipt)
            ->assertJsonPath('state', 'unknown')->assertJsonPath('confirmed', false);
        $this->invokeTool('issue', $arguments, $headers)->assertAccepted()->assertJsonPath('replayed', true);
        $this->invokeTool('issue', $this->arguments($client, ['offer_id' => $offer->id, 'quantity' => 3]), $headers)->assertConflict();
        $this->assertSame($before, $calls);
        $this->assertSame(1, Operation::sole()->attempts);
        Queue::assertNothingPushed();
    }

    private function fixture(): array
    {
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach (['client.view', 'integration.cloudfactory_write'] as $permission) {
            $employee->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $client = Client::factory()->create();
        $settings = app(CloudFactoryIntegration::class);
        $integration = $settings->getOrCreate();
        $integration->forceFill(['server' => self::PROVIDER, 'status' => 'active', 'is_healthy' => true,
            'config' => array_replace($settings->defaults(), ['roles' => ['Partner', 'Microsoft Full Access'], 'capabilities' => ['microsoft' => true],
                'writes_enabled' => true, 'write_scope' => 'all', 'access_token_expires_at' => now()->addHours(12)->toIso8601String()])]);
        $integration->setSecret('access_token', 'synthetic-access');
        $integration->save();
        $unit = Units::create(['name' => 'Fixture licence', 'short' => 'lic']);
        $service = Services::create(['name' => 'Fixture Microsoft', 'sku' => 'FIXTURE-MS', 'unitId' => $unit->id, 'source' => 'cloudfactory',
            'status' => 'Active', 'availability_audience' => 'business', 'orderable' => true, 'taxable' => 25, 'billing_cycle' => 'monthly',
            'price_ex_vat' => 100, 'price_including_tax' => 125, 'created_by_user_id' => $employee->id, 'updated_by_user_id' => $employee->id]);
        $offer = Offer::create(['integration_id' => $integration->id, 'external_product_id' => 'fixture-product', 'sku' => $service->sku, 'name' => $service->name,
            'provider_family' => 'microsoft', 'service_id' => $service->id, 'currency' => 'NOK', 'sell_enabled' => true, 'purchasable' => true]);
        $contract = Contracts::create(['client_id' => $client->id, 'created_by' => $employee->id, 'description' => 'Synthetic licence contract',
            'approval_status' => 'won', 'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addYear()->toDateString(),
            'allow_license_additions' => true, 'allow_license_increases' => true, 'allow_license_decreases' => false]);
        $item = ContractItem::create(['contract_id' => $contract->id, 'service_id' => $service->id, 'cloudfactory_offer_id' => $offer->id,
            'name' => $service->name, 'sku' => $service->sku, 'unit_price' => 100, 'quantity' => 1, 'unit' => 'licence', 'billing_interval' => 'monthly']);
        $link = ClientLink::create(['integration_id' => $integration->id, 'client_id' => $client->id,
            'external_customer_id' => self::CUSTOMER, 'match_method' => 'manual']);
        $subscription = Subscription::create(['integration_id' => $integration->id, 'client_id' => $client->id, 'client_link_id' => $link->id,
            'offer_id' => $offer->id, 'service_id' => $service->id, 'contract_id' => $contract->id, 'contract_item_id' => $item->id,
            'external_subscription_id' => 'fixture-subscription', 'provider_family' => 'microsoft', 'name' => 'Fixture subscription',
            'quantity' => 1, 'auto_renew' => true, 'status' => 'active']);
        $mcp = $employee->createToken('MCP fixture', ['nexum.mcp.use'], now()->addHour());
        $native = $employee->createToken('Native fixture', ['clients.licenses.write'], now()->addHour());
        $principal = (string) Str::uuid();
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $employee->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $mcp->accessToken->id, 'expires_at' => now()->addHour()]);
        foreach (array_keys(AgentLicenceProviderTools::definitions()) as $tool) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id, 'tool' => $tool, 'object_id' => 0]);
        }

        return [$employee, $client, $offer, $subscription, ['Authorization' => 'Bearer '.$mcp->plainTextToken,
            'X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $employee->id]];
    }

    private function arguments(Client $client, array $body): array
    {
        return ['client_id' => $client->id, 'idempotency_key' => (string) Str::uuid(), 'expected_revision' => ClientLicenceRevision::of($client)] + $body;
    }

    private function invokeTool(string $tool, array $args, array $headers)
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/nexum.licenses.'.$tool, ['arguments' => $args], $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
