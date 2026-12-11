<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Models\Contracts\ContractItem;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Models\Economy\Units;
use App\Modules\Commercial\Models\Services\Services;
use App\Modules\Integration\Support\AgentContractAttestationPreview;
use App\Modules\System\Support\CompanyProfileSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentContractAttestationPreviewTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    private Contracts $contract;

    private string $principal;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake();
        Http::preventStrayRequests();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        app(CompanyProfileSettings::class)->update(['company_name' => 'Synthetic supplier', 'legal_name' => 'Synthetic Supplier AS',
            'organization_number' => '999888777', 'address_line_1' => 'Street 1', 'postal_code' => '7600', 'city' => 'Levanger', 'country' => 'Norway']);
        [$this->employee, $this->headers, $this->principal] = $this->bind('employee');
        $client = Client::factory()->create(['name' => 'Synthetic historical customer', 'org_no' => '987654321']);
        $this->contract = Contracts::query()->create(['client_id' => $client->id, 'created_by' => $this->employee->id,
            'start_date' => today()->toDateString(), 'sent_at' => now(), 'approval_status' => 'sent_contract',
            'description' => 'Synthetic historical conditions', 'terms_snapshot' => 'Synthetic historical terms']);
        $unit = Units::query()->create(['name' => 'Each', 'short' => 'ea']);
        $service = Services::query()->create(['sku' => 'SYNTHETIC-ATTESTATION', 'name' => 'Synthetic service', 'unitId' => $unit->id,
            'status' => 'Active', 'billing_cycle' => 'monthly', 'price_ex_vat' => '123.45', 'price_currency' => 'NOK',
            'created_by_user_id' => $this->employee->id, 'updated_by_user_id' => $this->employee->id]);
        ContractItem::query()->create(['contract_id' => $this->contract->id, 'service_id' => $service->id, 'name' => 'Synthetic historical line',
            'quantity' => 3, 'unit_price' => '123.45', 'price_currency' => 'NOK', 'billing_interval' => 'monthly', 'unit' => 'ea',
            'setup_fee' => 0, 'uses_contract_default_sla' => true]);
    }

    public function test_checks_native_reconstruction_availability_without_returning_or_persisting_document(): void
    {
        $this->grant($this->principal, $this->contract->client_id, $this->contract->id);
        $this->assertContains(AgentContractAttestationPreview::TOOL, $this->catalogue($this->headers));
        $before = $this->contract->fresh()->getRawOriginal();
        foreach (AgentContractAttestationPreview::DOCUMENT_TYPES as $type) {
            $this->native($type)->assertOk()->assertJsonPath('data.document_type', $type)
                ->assertJsonPath('data.internal_reconstruction.parties.customer.name', 'Synthetic historical customer')
                ->assertJsonStructure(['data' => ['fingerprint']]);
            $this->invoke($type)->assertOk()->assertExactJson(['contract_id' => $this->contract->id, 'document_type' => $type,
                'reconstruction_available' => true]);
        }
        $this->assertSame($before, $this->contract->fresh()->getRawOriginal());
        $this->contract->forceFill(['customer_document_snapshot' => ['synthetic_preserved_document' => true]])->saveQuietly();
        $this->native('Avtale')->assertConflict();
        $this->invoke()->assertOk()->assertExactJson(['contract_id' => $this->contract->id, 'document_type' => 'Avtale',
            'reconstruction_available' => false, 'reason' => 'stored_snapshot']);
        $this->contract->forceFill(['customer_document_snapshot' => null, 'approval_status' => 'draft'])->saveQuietly();
        $this->native('Avtale')->assertConflict();
        $this->invoke()->assertOk()->assertJsonPath('reconstruction_available', false)->assertJsonPath('reason', 'editable_contract');
        $this->assertDatabaseCount('commercial_command_receipts', 0);
        $this->assertDatabaseCount('commercial_delivery_attempts', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_requires_exact_current_contract_and_original_approval_authority(): void
    {
        $originalClient = $this->contract->client_id;
        $this->grant($this->principal, $originalClient, 0);
        $this->assertNotContains(AgentContractAttestationPreview::TOOL, $this->catalogue($this->headers));
        $this->invoke()->assertForbidden();
        $this->grant($this->principal, $originalClient, $this->contract->id);
        $reader = $this->employee->createToken('Synthetic insufficient read token', ['commercial.read']);
        $this->invoke(headers: ['X-Nexum-Native-Bearer' => 'Bearer '.$reader->plainTextToken] + $this->headers)->assertForbidden();
        [, $agentHeaders, $agent] = $this->bind('agent');
        $this->grant($agent, $originalClient, $this->contract->id);
        $this->assertNotContains(AgentContractAttestationPreview::TOOL, $this->catalogue($agentHeaders));
        $this->invoke(headers: $agentHeaders)->assertForbidden();
        $this->invoke(headers: ['X-Nexum-Native-Bearer' => $agentHeaders['X-Nexum-Native-Bearer']] + $this->headers)->assertForbidden();
        $this->invoke('unsupported')->assertUnprocessable();

        $newClient = Client::factory()->create();
        $this->grant($this->principal, $newClient->id, $this->contract->id);
        $this->invoke(client: $newClient->id)->assertNotFound();
        $this->contract->update(['client_id' => $newClient->id]);
        $this->invoke(client: $originalClient)->assertNotFound();
        $this->invoke()->assertOk()->assertExactJson(['contract_id' => $this->contract->id, 'document_type' => 'Avtale',
            'reconstruction_available' => true]);
        $this->employee->revokePermissionTo('commercial.contract_manage');
        $this->assertNotContains(AgentContractAttestationPreview::TOOL, $this->catalogue($this->headers));
        $this->invoke()->assertForbidden();
    }

    private function bind(string $kind): array
    {
        $id = (string) Str::uuid();
        $actor = User::factory()->create($kind === 'agent' ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE]);
        $actor->givePermissionTo(Permission::findOrCreate('commercial.contract_manage', 'web'));
        $mcp = $actor->createToken('Synthetic MCP fixture', ['nexum.mcp.use'], now()->addHour());
        $native = $actor->createToken('Synthetic original approval scope fixture', ['commercial.approve']);
        DB::table('mcp_principals')->insert(['id' => $id, 'kind' => $kind, 'organization_id' => config('agent-access.organization_id'), 'environment' => 'test',
            'user_id' => $actor->id, 'personal_access_token_id' => $mcp->accessToken->id, 'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$mcp->plainTextToken, 'X-Nexum-Native-Bearer' => 'Bearer '.$native->plainTextToken,
            'X-Nexum-Principal' => $id, 'X-Nexum-Expected-User' => (string) $actor->id, 'X-Nexum-Expected-Kind' => $kind,
            'X-Correlation-ID' => (string) Str::uuid()], $id];
    }

    private function grant(string $principal, int $client, int $contract): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'tool' => AgentContractAttestationPreview::TOOL,
            'client_id' => $client, 'object_id' => $contract]);
    }

    private function native(string $type): TestResponse
    {
        Auth::forgetGuards();

        return $this->getJson('/api/v1/commercial/contracts/'.$this->contract->id.'/customer-document/attestation-preview?'.http_build_query(['document_type' => $type]),
            ['Authorization' => $this->headers['X-Nexum-Native-Bearer']]);
    }

    private function invoke(string $type = 'Avtale', ?int $client = null, ?array $headers = null): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.AgentContractAttestationPreview::TOOL, ['arguments' => ['document_type' => $type,
            'client_id' => $client ?? $this->contract->client_id, 'contract_id' => $this->contract->id]], $headers ?? $this->headers);
    }

    private function catalogue(array $headers): array
    {
        Auth::forgetGuards();

        return array_column($this->getJson('/api/v1/agent-access/catalogue', $headers)->assertOk()->json('tools'), 'name');
    }
}
