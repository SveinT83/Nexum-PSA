<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Actions\CaptureContractCustomerDocument;
use App\Modules\Commercial\Models\CommercialCommandReceipt;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Models\Economy\Units;
use App\Modules\Commercial\Models\Services\Services;
use App\Modules\Commercial\Support\CommercialRevision;
use App\Modules\Commercial\Support\ContractTermSnapshotReadiness;
use App\Modules\System\Support\CompanyProfileSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class AgentContractDraftsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private string $principal;

    private Client $client;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $organization = (string) Str::uuid();
        $this->principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $this->actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $this->actor->givePermissionTo(Permission::findOrCreate('commercial.contract_manage', 'web'));
        $token = $this->actor->createToken('synthetic contract draft', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $this->principal, 'user_id' => $this->actor->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $this->headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $this->principal,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $this->actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $this->client = Client::factory()->create(['org_no' => '987654321']);
    }

    public function test_draft_and_line_actions_preserve_the_owner_and_replay_native_receipts(): void
    {
        $this->grant('create_draft');
        $create = ['metadata' => ['description' => 'Fixture contract draft', 'start_date' => now()->addMonth()->toDateString()]];
        $create['idempotency_key'] = (string) Str::uuid();
        $draft = $this->write('create_draft', $create);
        $this->assertSame('draft', $draft['approval_status']);
        $this->assertSame($this->client->id, $draft['client_id']);
        $this->assertSame($this->actor->id, Contracts::findOrFail($draft['id'])->created_by);
        $this->assertSame($draft['operation_id'], $this->write('create_draft', $create)['operation_id']);
        $this->assertDatabaseCount('contracts', 1);
        $this->callTool('create_draft', ['metadata' => $create['metadata'] + ['created_by' => 999], 'idempotency_key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors(['metadata']);

        $scope = ['contract_id' => $draft['id'], 'expected_revision' => $draft['revision']];
        $this->grant('update_draft');
        Auth::forgetGuards();
        $names = array_column($this->getJson('/api/v1/agent-access/catalogue', $this->headers)->assertOk()->json('tools'), 'name');
        $this->assertContains('nexum.contracts.create_draft', $names);
        $this->assertNotContains('nexum.contracts.update_draft', $names);
        $this->expectHttp(403, fn () => $this->write('update_draft', $scope + ['metadata' => ['description' => 'No object grant']]));
        foreach (['update_draft', 'add_item', 'update_item', 'remove_item', 'sync_item_cadence', 'preview_pricing', 'update_terms', 'refresh_terms', 'delete_draft'] as $tool) {
            $this->grant($tool, $draft['id']);
        }
        $saved = $this->write('update_draft', $scope + ['metadata' => ['description' => 'Updated draft']]);
        $this->assertSame('Updated draft', $saved['description']);
        $this->expectHttp(409, fn () => $this->write('update_draft', $scope + ['metadata' => ['description' => 'Stale draft']]));

        $service = $this->service();
        $scope['expected_revision'] = $saved['revision'];
        $line = $this->write('add_item', $scope + ['line' => ['service_id' => $service->id, 'quantity' => 3, 'billing_interval' => 'yearly']]);
        $this->assertSame('yearly', $line['billing_interval']);
        $this->assertArrayNotHasKey('cost_unit_price', $line);
        $scope['item_id'] = $line['id'];
        $scope['expected_revision'] = $line['contract_revision'];
        $preview = $this->read('preview_pricing', ['contract_id' => $draft['id'], 'items' => [['item_id' => $line['id'],
            'unit_price' => '0.10', 'quantity' => 3, 'billing_interval' => 'monthly']]]);
        $this->assertSame('0.30', $preview['pricing']['monthly']['decimal']);
        $this->assertArrayNotHasKey('editor', $preview);
        $this->assertSame(3, Contracts::findOrFail($draft['id'])->items()->findOrFail($line['id'])->quantity);

        $updatedLine = $this->write('update_item', $scope + ['line' => ['quantity' => 4]]);
        $this->assertSame(4, $updatedLine['quantity']);
        $scope['expected_revision'] = $updatedLine['contract_revision'];
        $synced = $this->write('sync_item_cadence', $scope);
        $this->assertSame('monthly', $synced['billing_interval']);
        unset($scope['item_id']);
        $scope['expected_revision'] = $synced['contract_revision'];
        $termsResponse = $this->write('update_terms', $scope + ['terms' => ['terms_snapshot' => 'Fixture draft terms']]);
        $this->assertArrayNotHasKey('terms_snapshot', $termsResponse);
        $this->assertSame('Fixture draft terms', Contracts::findOrFail($draft['id'])->terms_snapshot);
        $scope['expected_revision'] = $termsResponse['revision'];
        $freshTerms = $this->write('refresh_terms', $scope);
        $this->assertArrayNotHasKey('terms_snapshot', $freshTerms);
        $scope['expected_revision'] = $freshTerms['revision'];
        $scope['item_id'] = $line['id'];

        $this->expectHttp(422, fn () => $this->write('remove_item', $scope + ['confirm_delete' => false]));
        $remove = $scope + ['confirm_delete' => true, 'idempotency_key' => (string) Str::uuid()];
        $removed = $this->write('remove_item', $remove);
        $this->assertTrue($removed['deleted']);
        $this->assertSame($removed['operation_id'], $this->write('remove_item', $remove)['operation_id']);
        $delete = ['contract_id' => $draft['id'], 'expected_revision' => $removed['contract_revision'], 'confirm_delete' => true,
            'idempotency_key' => (string) Str::uuid()];
        $deleted = $this->write('delete_draft', $delete);
        $this->assertTrue($deleted['deleted']);
        $this->assertSame($deleted['operation_id'], $this->write('delete_draft', $delete)['operation_id']);
        $this->assertNotNull(CommercialCommandReceipt::find($deleted['operation_id']));
        $this->assertSoftDeleted('contracts', ['id' => $draft['id']]);
    }

    public function test_lookups_and_approved_pdf_enforce_current_native_authority(): void
    {
        $this->grant('draft_context');
        $this->grant('draft_lookup');
        $other = Client::factory()->create();
        $context = $this->read('draft_context', []);
        $this->assertSame(['clients', 'slas', 'services', 'time-rates'], $context['lookups']);
        $this->assertSame($this->client->id, $this->read('draft_lookup', ['lookup' => 'clients'])['items'][0]['id']);
        $this->expectHttp(403, fn () => $this->read('draft_context', ['client_id' => $other->id]));
        $this->expectHttp(422, fn () => $this->read('draft_lookup', ['lookup' => 'offers']));
        $service = $this->service();
        $this->assertSame($service->id, $this->read('draft_lookup', ['lookup' => 'services'])['items'][0]['id']);

        $contract = Contracts::create(['client_id' => $this->client->id, 'created_by' => $this->actor->id, 'description' => 'Fixture captured document',
            'start_date' => now()->addMonth()->toDateString(), 'approval_status' => 'draft', 'terms_snapshot' => 'Synthetic approved terms']);
        $this->grant('approved_pdf', $contract->id);
        $pdf = ['contract_id' => $contract->id];
        $this->expectHttp(409, fn () => $this->read('approved_pdf', $pdf));
        $contract->items()->create(['service_id' => $service->id, 'name' => 'Fixture PDF line', 'quantity' => 1, 'unit_price' => '100.00',
            'price_currency' => 'NOK', 'billing_interval' => 'monthly', 'unit' => 'fh']);
        app(CompanyProfileSettings::class)->update(['company_name' => 'Fixture supplier', 'legal_name' => 'Fixture Supplier AS', 'organization_number' => '999888777']);
        app(ContractTermSnapshotReadiness::class)->markReviewed($contract, $this->actor->id);
        app(CaptureContractCustomerDocument::class)->replace($contract, 'won');
        $contract->forceFill(['approval_status' => 'won'])->save();
        $document = $this->read('approved_pdf', $pdf);
        $this->assertSame('application/pdf', $document['media_type']);
        $bytes = base64_decode($document['content_base64'], true);
        $this->assertStringStartsWith('%PDF', $bytes);
        $this->assertSame(hash('sha256', $bytes), $document['sha256']);
        $this->grant('update_draft', $contract->id);
        $this->expectHttp(409, fn () => $this->write('update_draft', $pdf + ['expected_revision' => CommercialRevision::of($contract),
            'metadata' => ['description' => 'Rejected approved write']]));
        $this->actor->revokePermissionTo('commercial.contract_manage');
        $this->expectHttp(403, fn () => $this->read('approved_pdf', $pdf));
    }

    public function test_draft_grant_requests_require_a_named_tool_and_the_correct_scope(): void
    {
        $this->actor->givePermissionTo(Permission::findOrCreate('integration.mcp.request', 'web'));
        $contract = Contracts::create(['client_id' => $this->client->id, 'created_by' => $this->actor->id,
            'description' => 'Fixture draft grant', 'start_date' => now()->addMonth()->toDateString(), 'approval_status' => 'draft']);
        $request = function (array $fields): TestResponse {
            Auth::forgetGuards();
            $arguments = $fields + ['request_id' => (string) Str::uuid(), 'target_id' => $this->principal,
                'client_id' => $this->client->id, 'package' => 'contract_drafts', 'operation' => 'grant'];

            return $this->postJson('/api/v1/agent-access/tools/nexum.access.request', ['arguments' => $arguments], $this->headers);
        };
        $request([])->assertUnprocessable();
        $request(['tool_name' => 'nexum.contracts.update_draft'])->assertUnprocessable();
        $request(['tool_name' => 'nexum.contracts.create_draft', 'object_id' => $contract->id])->assertUnprocessable();
        $request(['tool_name' => 'nexum.contracts.update_draft', 'object_id' => $contract->id])->assertOk()->assertJsonPath('status', 'requested');
        $request(['tool_name' => 'nexum.contracts.create_draft'])->assertOk()->assertJsonPath('status', 'requested');
        $this->assertDatabaseCount('mcp_tool_grants', 0);
    }

    private function service(): Services
    {
        $unit = Units::create(['name' => 'Fixture hours', 'short' => 'fh']);

        return Services::create(['sku' => 'DRAFT-MCP-TEST', 'name' => 'Fixture contract service', 'unitId' => $unit->id, 'status' => 'Active',
            'billing_cycle' => 'monthly', 'price_ex_vat' => 100, 'price_currency' => 'NOK', 'created_by_user_id' => $this->actor->id,
            'updated_by_user_id' => $this->actor->id]);
    }

    private function grant(string $tool, int $contract = 0): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $this->principal, 'client_id' => $this->client->id,
            'object_id' => $contract, 'tool' => 'nexum.contracts.'.$tool]);
    }

    private function read(string $tool, array $args): array
    {
        $response = $this->callTool($tool, $args);
        if ($response->getStatusCode() !== 200) {
            throw new HttpException($response->getStatusCode(), $response->json('message') ?? 'MCP read failed.');
        }

        return $response->json();
    }

    private function write(string $tool, array $args): array
    {
        return $this->read($tool, $args + ['idempotency_key' => (string) Str::uuid()]);
    }

    private function callTool(string $tool, array $args): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/nexum.contracts.'.$tool,
            ['arguments' => $args + ['client_id' => $this->client->id]], $this->headers);
    }

    private function expectHttp(int $status, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected a denied contract operation.');
        } catch (HttpException $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }
}
