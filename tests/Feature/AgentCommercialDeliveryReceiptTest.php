<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Models\CommercialCommandReceipt;
use App\Modules\Commercial\Models\CommercialDeliveryAttempt;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Services\CommercialDeliveryTransport;
use App\Modules\Integration\Support\AgentCommercialDeliveryReceipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentCommercialDeliveryReceiptTest extends TestCase
{
    use RefreshDatabase;

    private const SUBMIT = 'api.v1.commercial.contracts.send-contract';

    private const PREVIEW = 'api.v1.commercial.contracts.communication-preview';

    private User $employee;

    private Contracts $contract;

    private string $principal;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        Http::fake();
        Http::preventStrayRequests();
        Queue::fake();
        $transport = $this->mock(CommercialDeliveryTransport::class);
        $transport->shouldNotReceive('ready');
        $transport->shouldNotReceive('send');
        [$this->employee, $this->headers, $this->principal] = $this->bind('employee');
        $this->contract = Contracts::query()->create(['client_id' => Client::factory()->create()->id, 'created_by' => $this->employee->id,
            'start_date' => today()->toDateString(), 'approval_status' => 'draft', 'description' => 'Synthetic contract']);
    }

    public function test_original_durable_receipt_returns_only_recorded_delivery_metadata(): void
    {
        $this->grant($this->principal, $this->contract->client_id, $this->contract->id);
        $attempt = $this->attempt();
        $recorded = $this->receipt($attempt);
        Auth::forgetGuards();
        $this->getJson('/api/v1/commercial/operations/'.$recorded->id, ['Authorization' => $this->headers['X-Nexum-Native-Bearer']])
            ->assertOk()->assertJsonPath('data.id', $recorded->id)->assertJsonPath('data.result.data.state', 'queued')
            ->assertJsonPath('data.result.data.preview_hash', 'synthetic-secret-preview-proof');

        $this->assertContains(AgentCommercialDeliveryReceipt::TOOL, $this->catalogue($this->headers));
        $expected = ['operation_id' => $recorded->id, 'operation' => self::SUBMIT, 'recorded_at' => $recorded->fresh()->created_at->toISOString(),
            'contract_id' => $this->contract->id, 'delivery_id' => $attempt->id, 'kind' => 'contract', 'recorded_state' => 'queued'];
        $this->invoke($recorded->id)->assertOk()->assertExactJson($expected);
        $attempt->update(['state' => 'smtp_accepted']);
        $this->invoke($recorded->id)->assertOk()->assertExactJson($expected);
        $preview = $this->receipt($attempt, self::PREVIEW, changes: ['state' => 'preview']);
        $this->invoke($preview->id)->assertOk()->assertJsonPath('recorded_state', 'preview')
            ->assertDontSee('synthetic-secret-preview-proof')->assertDontSee('private mail');
        $this->assertDatabaseCount('commercial_command_receipts', 2);
        $this->assertDatabaseCount('commercial_delivery_attempts', 1);
        $this->assertSame('draft', $this->contract->fresh()->approval_status);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_foreign_unbound_and_unrelated_receipts_are_hidden_even_after_a_customer_transfer(): void
    {
        $originalClient = $this->contract->client_id;
        $this->grant($this->principal, $originalClient, $this->contract->id);
        $attempt = $this->attempt();
        $foreignActor = User::factory()->create();
        $foreignReceipt = $this->receipt($attempt, owner: $foreignActor);
        $this->invoke($foreignReceipt->id)->assertNotFound();
        $foreignAttempt = $this->attempt(['actor_id' => $foreignActor->id]);
        $this->invoke($this->receipt($foreignAttempt)->id)->assertNotFound();
        $this->invoke($this->receipt($attempt, 'api.v1.commercial.contracts.update')->id)->assertNotFound();
        $this->invoke($this->receipt($attempt, changes: ['kind' => 'quote'])->id)->assertNotFound();
        $this->invoke($this->receipt($attempt, changes: ['state' => 'preview'])->id)->assertNotFound();
        $legacyAttempt = $this->attempt(['client_id' => null]);
        $this->invoke($this->receipt($legacyAttempt)->id)->assertNotFound();

        $receipt = $this->receipt($attempt);
        $this->invoke($receipt->id)->assertOk();
        $otherClient = Client::factory()->create();
        $this->grant($this->principal, $otherClient->id, $this->contract->id);
        $this->invoke($receipt->id, client: $otherClient->id)->assertNotFound();
        $this->contract->update(['client_id' => $otherClient->id]);
        $this->invoke($receipt->id, client: $otherClient->id)->assertNotFound();
        $this->invoke($receipt->id, client: $originalClient)->assertNotFound();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_exact_contract_grant_current_permission_and_own_native_scope_are_required(): void
    {
        $receipt = $this->receipt($this->attempt());
        Auth::forgetGuards();
        $this->postJson('/api/v1/agent-access/requests', ['request_id' => (string) Str::uuid(), 'target_id' => $this->principal,
            'client_id' => $this->contract->client_id, 'package' => AgentCommercialDeliveryReceipt::PACKAGE,
            'tool_name' => AgentCommercialDeliveryReceipt::TOOL, 'operation' => 'grant'], $this->headers)->assertUnprocessable();

        $this->grant($this->principal, $this->contract->client_id, 0);
        $this->assertNotContains(AgentCommercialDeliveryReceipt::TOOL, $this->catalogue($this->headers));
        $this->invoke($receipt->id)->assertForbidden();
        $this->grant($this->principal, $this->contract->client_id, $this->contract->id);
        $this->invoke($receipt->id, headers: Arr::except($this->headers, ['X-Nexum-Native-Bearer']))->assertForbidden();
        $partial = $this->employee->createToken('Wrong native scope fixture', ['commercial.send']);
        $this->invoke($receipt->id, headers: ['X-Nexum-Native-Bearer' => 'Bearer '.$partial->plainTextToken] + $this->headers)->assertForbidden();
        [, $machineHeaders, $machine] = $this->bind('agent');
        $this->grant($machine, $this->contract->client_id, $this->contract->id);
        $this->assertNotContains(AgentCommercialDeliveryReceipt::TOOL, $this->catalogue($machineHeaders));
        $this->invoke($receipt->id, headers: $machineHeaders)->assertForbidden();
        $this->invoke($receipt->id, headers: ['X-Nexum-Native-Bearer' => $machineHeaders['X-Nexum-Native-Bearer']] + $this->headers)->assertForbidden();
        $this->invoke($receipt->id)->assertOk();
        $this->employee->revokePermissionTo('commercial.contract_manage');
        $this->assertNotContains(AgentCommercialDeliveryReceipt::TOOL, $this->catalogue($this->headers));
        $this->invoke($receipt->id)->assertForbidden();
        $this->employee->givePermissionTo('commercial.contract_manage');
        DB::table('mcp_tool_grants')->where('principal_id', $this->principal)->where('object_id', $this->contract->id)->delete();
        $this->invoke($receipt->id)->assertForbidden();
    }

    private function attempt(array $changes = []): CommercialDeliveryAttempt
    {
        return CommercialDeliveryAttempt::query()->create(array_replace(['id' => (string) Str::uuid(), 'contract_id' => $this->contract->id,
            'client_id' => $this->contract->client_id, 'actor_id' => $this->employee->id, 'kind' => 'contract', 'state' => 'queued',
            'revision' => str_repeat('a', 64), 'preview_hash' => str_repeat('b', 64), 'expires_at' => now()->addMinutes(15),
            'payload' => ['html' => 'private mail', 'token' => 'private signing capability']], $changes));
    }

    private function receipt(CommercialDeliveryAttempt $attempt, string $operation = self::SUBMIT, ?User $owner = null, array $changes = []): CommercialCommandReceipt
    {
        $data = array_replace(['id' => $attempt->id, 'state' => 'queued', 'kind' => $attempt->kind, 'contract_id' => $attempt->contract_id,
            'preview_hash' => 'synthetic-secret-preview-proof', 'review' => ['html' => 'private mail']], $changes);

        return CommercialCommandReceipt::query()->create(['operation' => $operation,
            'actor_key' => hash('sha256', 'staff:'.($owner ?? $this->employee)->id), 'key_hash' => hash('sha256', Str::uuid()->toString()),
            'request_hash' => str_repeat('a', 64), 'created_at' => now(), 'result' => ['data' => $data]]);
    }

    private function bind(string $kind): array
    {
        $id = (string) Str::uuid();
        $actor = User::factory()->create($kind === 'agent' ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE]);
        foreach (['commercial.contract_manage', 'integration.mcp.request'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $mcp = $actor->createToken('Synthetic MCP fixture', ['nexum.mcp.use'], now()->addHour());
        $native = $actor->createToken('Synthetic original API fixture', ['commercial.operations.read']);
        DB::table('mcp_principals')->insert(['id' => $id, 'kind' => $kind, 'organization_id' => config('agent-access.organization_id'), 'environment' => 'test',
            'user_id' => $actor->id, 'personal_access_token_id' => $mcp->accessToken->id, 'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$mcp->plainTextToken, 'X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken,
            'X-Nexum-Principal' => $id, 'X-Nexum-Expected-User' => (string) $actor->id, 'X-Nexum-Expected-Kind' => $kind,
            'X-Correlation-ID' => (string) Str::uuid()], $id];
    }

    private function grant(string $principal, int $client, int $contract): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'tool' => AgentCommercialDeliveryReceipt::TOOL,
            'client_id' => $client, 'object_id' => $contract]);
    }

    private function invoke(int $operation, ?int $client = null, ?array $headers = null): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.AgentCommercialDeliveryReceipt::TOOL, ['arguments' => ['operation_id' => $operation,
            'client_id' => $client ?? $this->contract->client_id, 'contract_id' => $this->contract->id]], $headers ?? $this->headers);
    }

    private function catalogue(array $headers): array
    {
        Auth::forgetGuards();

        return array_column($this->getJson('/api/v1/agent-access/catalogue', $headers)->assertOk()->json('tools'), 'name');
    }
}
