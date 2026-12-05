<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Jobs\SendCommercialDelivery;
use App\Modules\Commercial\Models\CommercialDeliveryAttempt;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Models\Economy\Units;
use App\Modules\Commercial\Models\Services\Services;
use App\Modules\Commercial\Support\CommercialRevision;
use App\Modules\Commercial\Support\ContractTermSnapshotReadiness;
use App\Modules\Integration\Support\AgentCommercialCommunication;
use App\Modules\System\Support\CompanyProfileSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentCommercialCommunicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_previews_once_and_reads_only_current_customer_owned_communication(): void
    {
        Queue::fake();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        [$employee, $auth] = $this->bind();
        [, $colleague] = $this->bind();
        $contract = $this->readyContract($employee);
        $target = ['client_id' => $contract->client_id, 'contract_id' => $contract->id];
        $preview = AgentCommercialCommunication::PREVIEW;
        $review = 'nexum.contracts.review_communication_preview';
        $history = 'nexum.contracts.delivery_history';
        $status = 'nexum.contracts.delivery';
        $command = $target + ['expected_revision' => CommercialRevision::of($contract), 'idempotency_key' => (string) Str::uuid(), 'kind' => 'contract'];
        $this->invokeTool($preview, $command, $auth)->assertForbidden();
        foreach ([$preview, $preview.'_receipt', $review, $history, $status] as $tool) {
            $this->grant($auth, $target, $tool);
        }
        $this->grant($colleague, $target, $status);
        $this->invokeTool($preview, array_replace($command, ['kind' => 'resend']), $auth)->assertUnprocessable();
        $this->invokeTool($preview, array_replace($command, ['expected_revision' => str_repeat('a', 64)]), $auth)->assertConflict();
        $this->assertDatabaseCount('commercial_delivery_attempts', 0);

        $receipt = $this->invokeTool($preview, $command, $auth)->assertOk()->assertJsonPath('object_id', $contract->id)
            ->assertJsonPath('data.state', 'preview')->assertJsonMissingPath('data.preview_hash')->json();
        $id = $receipt['data']['id'];
        $receiptArgs = ['client_id' => $contract->client_id, 'scope_id' => $contract->id, 'idempotency_key' => $command['idempotency_key']];
        $deliveryArgs = $target + ['delivery_id' => $id];
        $this->invokeTool($preview, $command, $auth)->assertOk()->assertExactJson($receipt);
        $this->invokeTool($preview.'_receipt', $receiptArgs, $auth)->assertOk()->assertExactJson($receipt);
        $this->invokeTool($preview, array_replace($command, ['kind' => 'quote']), $auth)->assertConflict();
        $this->invokeTool($review, $deliveryArgs, $auth)->assertOk()->assertJsonPath('review.document.document.type', 'Avtale')
            ->assertJsonMissingPath('review.html')->assertJsonMissingPath('review.document.parties');
        $this->assertDatabaseHas('commercial_delivery_attempts', ['id' => $id, 'client_id' => $contract->client_id, 'actor_id' => $employee->id]);
        $this->assertSame('draft', $contract->refresh()->approval_status);
        $this->assertDatabaseCount('mcp_operation_receipts', 1);
        Queue::assertNotPushed(SendCommercialDelivery::class);

        $attempt = CommercialDeliveryAttempt::query()->findOrFail($id);
        $attempt->forceFill(['state' => 'smtp_accepted'])->save();
        $this->invokeTool($review, $deliveryArgs, $auth)->assertConflict();
        $this->invokeTool($status, $deliveryArgs, $colleague)->assertNotFound();
        $this->invokeTool($status, $deliveryArgs, $auth)->assertOk()->assertJsonPath('delivery.provider_submission_confirmed', true)
            ->assertJsonPath('delivery.inbox_delivery_confirmed', false);
        $legacy = $attempt->replicate()->forceFill(['id' => (string) Str::uuid(), 'client_id' => null]);
        $legacy->save();
        $this->invokeTool($status, $target + ['delivery_id' => $legacy->id], $auth)->assertNotFound();
        $this->invokeTool($history, $target + ['limit' => 1], $auth)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $id)->assertJsonPath('next_offset', null);

        $contract->forceFill(['client_id' => Client::factory()->create()->id])->save();
        $this->invokeTool($preview, $command, $auth)->assertNotFound();
        $this->invokeTool($preview.'_receipt', $receiptArgs, $auth)->assertNotFound();
        $foreign = array_replace($target, ['client_id' => $contract->client_id]);
        $this->grant($auth, $foreign, $status);
        $this->grant($auth, $foreign, $history);
        $this->invokeTool($status, $foreign + ['delivery_id' => $id], $auth)->assertNotFound();
        $this->invokeTool($history, $foreign, $auth)->assertOk()->assertJsonCount(0, 'items');
    }

    private function readyContract(User $employee): Contracts
    {
        app(CompanyProfileSettings::class)->update(['legal_name' => 'Supplier Fixture AS', 'organization_number' => '999888777']);
        $client = Client::factory()->create(['org_no' => '987654321', 'billing_email' => null]);
        $contract = Contracts::query()->create(['client_id' => $client->id, 'description' => 'Contract fixture', 'start_date' => today()->addMonth(),
            'created_by' => $employee->id, 'approval_status' => 'draft', 'terms_snapshot' => 'Fixture service terms']);
        $unit = Units::query()->create(['name' => 'Unit', 'short' => 'ea']);
        $service = Services::query()->create(['sku' => 'COMM-FIXTURE', 'name' => 'Support', 'unitId' => $unit->id, 'status' => 'Active',
            'billing_cycle' => 'monthly', 'price_ex_vat' => 123, 'price_currency' => 'NOK', 'created_by_user_id' => $employee->id, 'updated_by_user_id' => $employee->id]);
        $contract->items()->create(['service_id' => $service->id, 'name' => 'Support', 'quantity' => 3, 'unit_price' => 123, 'price_currency' => 'NOK',
            'billing_interval' => 'monthly', 'unit' => 'ea', 'setup_fee' => 0, 'uses_contract_default_sla' => true]);
        app(ContractTermSnapshotReadiness::class)->markReviewed($contract, $employee->id);

        return $contract->refresh();
    }

    private function bind(): array
    {
        $id = (string) Str::uuid();
        $actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $actor->givePermissionTo(Permission::findOrCreate('commercial.contract_manage', 'web'));
        $token = $actor->createToken('Direct Commercial communication fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $actor->id]];
    }

    private function grant(array $auth, array $scope, string $tool): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $auth['X-Nexum-Principal'], 'client_id' => $scope['client_id'],
            'tool' => $tool, 'object_id' => $scope['contract_id']]);
    }

    private function invokeTool(string $tool, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
