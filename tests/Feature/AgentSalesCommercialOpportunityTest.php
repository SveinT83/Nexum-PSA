<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Calendar\Models\CalendarEvent;
use App\Modules\Integration\Support\AgentSalesOpportunityTools;
use App\Modules\Sales\Actions\StoreSalesOpportunity;
use App\Modules\Sales\Support\SalesRevision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentSalesCommercialOpportunityTest extends TestCase
{
    use RefreshDatabase;

    private const READ = 'nexum.opportunities.commercial_context';

    private const WRITE = AgentSalesOpportunityTools::UPDATE_COMMERCIAL;

    public function test_active_employee_updates_granted_commercial_fields_and_gets_a_replayable_receipt(): void
    {
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        Queue::fake();
        [$employee, $headers] = $this->bind('employee');
        $owner = User::factory()->create();
        $client = Client::factory()->create();
        $opportunity = app(StoreSalesOpportunity::class)->handle(['client_id' => $client->id, 'title' => 'Fixture forecast', 'owner_id' => $owner->id,
            'status' => 'contacted', 'summary' => 'Original scope', 'needs' => 'Original needs', 'employee_count_estimate' => 80], $owner);
        $opportunity->forceFill(['next_follow_up_at' => now()->addWeek()->startOfHour(), 'next_follow_up_type' => 'call',
            'next_follow_up_note' => 'Planning call'])->save();
        $followUp = $opportunity->next_follow_up_at->toDateTimeString();
        $target = ['client_id' => $client->id, 'opportunity_id' => $opportunity->id];
        foreach ([self::READ, self::WRITE, self::WRITE.'_receipt'] as $tool) {
            $this->grant($headers, $tool, $target);
        }
        $revision = $this->invokeTool(self::READ, $target, $headers)->assertOk()->assertJsonPath('summary', 'Original scope')->json('revision');
        $command = $target + ['expected_revision' => $revision, 'idempotency_key' => (string) Str::uuid()];
        $this->invokeTool(self::WRITE, $command, $headers)->assertUnprocessable();
        $this->invokeTool(self::WRITE, $command + ['status' => 'won'], $headers)->assertUnprocessable();
        $this->invokeTool(self::WRITE, $command + ['site_count_estimate' => -1], $headers)->assertUnprocessable();
        $this->assertDatabaseCount('mcp_operation_receipts', 0);

        $command += ['summary' => null, 'user_count_estimate' => 0, 'estimated_value_ex_vat' => 12345.6,
            'probability_percent' => 25, 'expected_close_date' => '2030-04-02'];
        $receipt = $this->invokeTool(self::WRITE, $command, $headers)->assertOk()->assertJsonPath('object_id', $opportunity->id)->json();
        $this->invokeTool(self::WRITE, $command, $headers)->assertOk()->assertExactJson($receipt);
        $receiptArgs = ['client_id' => $client->id, 'idempotency_key' => $command['idempotency_key'], 'scope_id' => $opportunity->id];
        $this->invokeTool(self::WRITE.'_receipt', $receiptArgs, $headers)->assertOk()->assertExactJson($receipt);
        $this->invokeTool(self::WRITE, array_replace($command, ['idempotency_key' => (string) Str::uuid()]), $headers)->assertConflict();
        $this->invokeTool(self::WRITE, array_replace($command, ['probability_percent' => 26]), $headers)->assertConflict();

        $after = $this->invokeTool(self::READ, $target, $headers)->assertOk()->assertJsonPath('summary', null)
            ->assertJsonPath('user_count_estimate', 0)->assertJsonPath('employee_count_estimate', 80)
            ->assertJsonPath('needs', 'Original needs')->assertJsonPath('probability_percent', 25)
            ->assertJsonPath('expected_close_date', '2030-04-02')->assertJsonPath('weighted_value_ex_vat', '3086.40');
        $opportunity->refresh();
        $this->assertSame($employee->id, $opportunity->updated_by);
        $this->assertSame($owner->id, $opportunity->owner_id);
        $this->assertSame('contacted', $opportunity->status);
        $this->assertSame('Planning call', $opportunity->next_follow_up_note);
        $this->assertSame($followUp, $opportunity->next_follow_up_at->toDateTimeString());
        $this->assertSame(0, CalendarEvent::query()->count());
        Queue::assertNothingPushed();

        $this->invokeTool(self::WRITE, $target + ['expected_revision' => $after->json('revision'), 'idempotency_key' => (string) Str::uuid(),
            'probability_percent' => null, 'estimated_value_ex_vat' => null], $headers)->assertOk();
        $this->invokeTool(self::READ, $target, $headers)->assertOk()->assertJsonPath('probability_percent', 20)
            ->assertJsonPath('estimated_value_ex_vat', '0.00')->assertJsonPath('weighted_value_ex_vat', '0.00');

        $foreign = Client::factory()->create();
        $opportunity->forceFill(['client_id' => $foreign->id])->save();
        $this->invokeTool(self::READ, $target, $headers)->assertNotFound();
        $this->invokeTool(self::WRITE, $command, $headers)->assertNotFound();
        $this->invokeTool(self::WRITE.'_receipt', $receiptArgs, $headers)->assertNotFound();
        $this->assertDatabaseCount('mcp_operation_receipts', 2);
    }

    public function test_native_sales_authority_and_specific_opportunity_scope_cannot_be_bypassed(): void
    {
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        [$employee, $employeeHeaders] = $this->bind('employee');
        [, $agentHeaders] = $this->bind('agent');
        $client = Client::factory()->create();
        $store = app(StoreSalesOpportunity::class);
        $opportunity = $store->handle(['client_id' => $client->id, 'title' => 'Granted opportunity'], $employee);
        $other = $store->handle(['client_id' => $client->id, 'title' => 'Other opportunity'], $employee);
        $target = ['opportunity_id' => $opportunity->id, 'client_id' => $client->id];
        $command = $target + ['expected_revision' => SalesRevision::of($opportunity), 'idempotency_key' => (string) Str::uuid(), 'summary' => 'Changed'];
        foreach ([self::READ, self::WRITE] as $tool) {
            $this->grant($agentHeaders, $tool, $target);
        }
        $this->invokeTool(self::READ, $target, $agentHeaders)->assertForbidden();
        $this->invokeTool(self::WRITE, $command, $agentHeaders)->assertForbidden();
        $this->invokeTool(self::WRITE, $command, $employeeHeaders)->assertForbidden();

        $this->grant($employeeHeaders, self::WRITE, $target);
        $this->invokeTool(self::WRITE, array_replace($command, ['opportunity_id' => $other->id]), $employeeHeaders)->assertForbidden();
        $employee->revokePermissionTo('sales.opportunity_manage');
        $this->invokeTool(self::WRITE, $command, $employeeHeaders)->assertForbidden();
        $this->assertDatabaseCount('mcp_operation_receipts', 0);
    }

    private function bind(string $kind): array
    {
        $id = (string) Str::uuid();
        $actor = User::factory()->create($kind === 'agent'
            ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE]);
        foreach (['sales.view', 'sales.opportunity_manage'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('Direct sales forecast fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id];

        return [$actor, $headers];
    }

    private function grant(array $headers, string $tool, array $target): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $headers['X-Nexum-Principal'], 'client_id' => $target['client_id'],
            'tool' => $tool, 'object_id' => $target['opportunity_id']]);
    }

    private function invokeTool(string $tool, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
