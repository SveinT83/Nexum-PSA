<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Integration\Support\AgentSalesQuoteConversionPlans;
use App\Modules\Sales\Actions\AcceptSalesQuote;
use App\Modules\Sales\Actions\EnsureSalesQuoteDraft;
use App\Modules\Sales\Actions\StoreSalesOpportunity;
use App\Modules\Sales\Support\TicketQuotePdfEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentSalesQuoteConversionPlansTest extends TestCase
{
    use RefreshDatabase;

    public function test_plan_updates_require_the_current_employee_and_the_exact_accepted_plan(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $customer = Client::factory()->create();
        $opportunity = app(StoreSalesOpportunity::class)->handle(['client_id' => $customer->id, 'title' => 'Granted conversion plan'], $employee);
        $version = app(EnsureSalesQuoteDraft::class)->handle($opportunity, $employee);
        foreach (['Installation', 'Review'] as $name) {
            $version->lines()->create(['section' => 'implementation', 'source_type' => 'custom', 'downstream_type' => 'implementation',
                'name' => $name, 'quantity' => 1, 'unit_price_ex_vat' => 100, 'is_required' => true]);
        }
        $version->forceFill(['status' => 'sent'])->save();
        app(AcceptSalesQuote::class)->handle($version, ['name' => 'Fixture customer']);
        [$plan, $other] = $version->conversionPlans()->orderBy('id')->get();
        $target = ['client_id' => $customer->id, 'opportunity_id' => $opportunity->id, 'version_id' => $version->id, 'plan_id' => $plan->id];

        $principal = (string) Str::uuid();
        $machine = User::factory()->create(['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal]);
        $machineHeaders = $this->grantAccess($machine, $principal, 'agent', $customer->id, $plan->id);
        $headers = $this->grantAccess($employee, (string) Str::uuid(), 'employee', $customer->id, $plan->id);
        $read = AgentSalesQuoteConversionPlans::READ;
        $write = AgentSalesQuoteConversionPlans::WRITE;
        $this->invokeTool($read, $target, $machineHeaders)->assertForbidden();
        $this->invokeTool($read, array_replace($target, ['plan_id' => $other->id]), $headers)->assertForbidden();
        $revision = $this->invokeTool($read, $target, $headers)->assertOk()->assertJsonPath('status', 'pending')->json('revision');
        $args = $target + ['expected_revision' => $revision, 'status' => 'completed', 'target_reference' => 'Fixture work record',
            'operator_note' => 'Verified fixture', 'idempotency_key' => (string) Str::uuid()];
        $this->invokeTool($write, $args, $machineHeaders)->assertForbidden();
        $this->invokeTool($write, array_replace($args, ['version_id' => $version->id + 10]), $headers)->assertNotFound();
        $this->invokeTool($write, array_replace($args, ['status' => 'invalid']), $headers)->assertUnprocessable();
        $this->invokeTool($write, array_replace($args, ['expected_revision' => str_repeat('0', 64)]), $headers)->assertConflict();
        $receipt = $this->invokeTool($write, $args, $headers)->assertOk()->assertJsonPath('object_id', $plan->id)
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.processed_by', $employee->id)->json();
        $this->assertNotSame($revision, $receipt['data']['revision']);
        $this->assertDatabaseHas('sales_quote_conversion_plans', ['id' => $plan->id, 'status' => 'completed', 'processed_by' => $employee->id]);
        $this->assertSame('pending', $other->refresh()->status);
        $this->invokeTool($read, $target, $headers)->assertOk()->assertExactJson($receipt['data']);
        $receiptArgs = ['client_id' => $customer->id, 'scope_id' => $plan->id, 'idempotency_key' => $args['idempotency_key']];
        $this->invokeTool($write.'_receipt', $receiptArgs, $headers)->assertOk()->assertExactJson($receipt);
        $this->invokeTool($write, $args, $headers)->assertOk()->assertExactJson($receipt);
        $this->assertSame(1, $opportunity->activities()->where('type', 'quote_conversion_plan_updated')->count());

        $employee->revokePermissionTo('sales.quote_manage');
        $this->invokeTool($write.'_receipt', $receiptArgs, $headers)->assertForbidden();
        $employee->givePermissionTo('sales.quote_manage');
        DB::table('mcp_tool_grants')->where('principal_id', $headers['X-Nexum-Principal'])->where('tool', $write)->delete();
        $this->invokeTool($write, $args, $headers)->assertForbidden();
        $opportunity->forceFill(['metadata' => [TicketQuotePdfEvidence::CUSTOMER_REVISION => (string) Str::uuid()]])->save();
        $this->invokeTool($read, $target, $headers)->assertForbidden();
        $this->invokeTool($write.'_receipt', $receiptArgs, $headers)->assertForbidden();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    private function grantAccess(User $actor, string $principal, string $kind, int $client, int $plan): array
    {
        foreach (['sales.view', 'sales.quote_manage'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('Conversion plan fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        foreach ([AgentSalesQuoteConversionPlans::READ, AgentSalesQuoteConversionPlans::WRITE, AgentSalesQuoteConversionPlans::WRITE.'_receipt'] as $tool) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client, 'object_id' => $plan, 'tool' => $tool]);
        }

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => $kind,
            'X-Nexum-Expected-User' => (string) $actor->id];
    }

    private function invokeTool(string $tool, array $args, array $headers)
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args], $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
