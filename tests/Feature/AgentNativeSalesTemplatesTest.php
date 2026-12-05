<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Models\Economy\Units;
use App\Modules\Commercial\Models\Services\Services;
use App\Modules\Sales\Models\SalesQuoteTemplate;
use App\Modules\Sales\Support\SalesRevision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentNativeSalesTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private const TOOL_PREFIX = 'nexum.org.sales.quote_templates.';

    private const BASE = '/api/v1/sales/quote-templates';

    private const TOOLS = ['catalog.get', 'index.get', 'show.get', 'store.post', 'update.put', 'destroy.delete',
        'lines.store.post', 'lines.destroy.delete', 'acknowledgements.store.post', 'acknowledgements.destroy.delete'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        Queue::fake();
        Http::fake();
        Http::preventStrayRequests();
    }

    public function test_all_ten_original_operations_manage_only_reusable_organization_definitions(): void
    {
        [$employee, $caller, $id] = $this->bound('employee', ['integration.mcp.request', 'sales.manage_settings']);
        $token = $employee->createToken('Original Sales catalog fixture', ['sales.quote_templates.read', 'sales.quote_templates.manage'])->plainTextToken;
        $headers = $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$token];
        $this->grants($caller, $id, self::TOOLS);
        $this->assertEqualsCanonicalizing(array_map(fn (string $suffix): string => self::TOOL_PREFIX.$suffix, self::TOOLS),
            array_values(array_filter($this->catalogue($headers), fn (string $name): bool => str_starts_with($name, self::TOOL_PREFIX))));
        Client::factory()->create(['name' => 'Confidential synthetic client', 'billing_email' => 'customer@example.test']);
        $service = $this->service($employee);
        $before = [DB::table('sales_quotes')->count(), DB::table('sales_quote_acknowledgements')->count()];

        $catalog = $this->invoke('catalog.get', [], $headers)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('body.data.line_catalogs.service.0.value', 'service:'.$service->id)
            ->assertDontSee('Confidential synthetic client')->assertDontSee('customer@example.test');
        $this->native('GET', '/api/v1/sales/quote-template-catalog', [], $token)->assertExactJson($catalog->json('body'));

        $create = ['body' => ['name' => 'Synthetic base offer', 'is_active' => true, 'target_type' => 'service_agreement',
            'customer_segment' => 'smb', 'seller_checklist' => ['Verify service'], 'approval_policy_hints_text' => 'Check pricing'],
            'idempotency_key' => 'synthetic-template-create'];
        $created = $this->invoke('store.post', $create, $headers)->assertOk()->assertJsonPath('status', 201)
            ->assertJsonPath('body.operation.replayed', false)->assertJsonPath('body.data.seller_checklist.0', 'Verify service')
            ->assertJsonPath('body.data.approval_policy_hints.0', 'Check pricing');
        $template = $created->json('body.data.id');
        $this->assertDatabaseHas('sales_quote_templates', ['id' => $template, 'created_by' => $employee->id]);
        $this->invoke('store.post', $create + ['receipt_only' => true], $headers)
            ->assertOk()->assertJsonPath('receipt_id', $created->json('receipt_id'))->assertJsonPath('body.data.id', $template);
        $this->native('POST', self::BASE, $create['body'], $token, ['Idempotency-Key' => $create['idempotency_key']])
            ->assertCreated()->assertJsonPath('operation.replayed', true)
            ->assertJsonPath('operation.operation_id', $created->json('body.operation.operation_id'));
        $this->invoke('store.post', array_replace($create, ['body' => ['name' => 'Conflicting retry']]), $headers)->assertConflict();
        $path = ['template' => $template];
        $nativePath = self::BASE.'/'.$template;
        $index = $this->invoke('index.get', ['query' => ['page' => 1, 'per_page' => 10]], $headers)->assertOk();
        $this->native('GET', self::BASE.'?page=1&per_page=10', [], $token)->assertExactJson($index->json('body'));
        $show = $this->invoke('show.get', ['path' => $path], $headers)->assertOk();
        $this->native('GET', $nativePath, [], $token)->assertExactJson($show->json('body'));

        $update = ['path' => $path, 'headers' => ['If-Match' => $show->json('body.data.revision')],
            'body' => ['name' => 'Reviewed offer', 'customer_segment' => 'enterprise', 'intro_text' => 'Reusable greeting'],
            'idempotency_key' => 'synthetic-template-update'];
        $this->invoke('update.put', array_replace($update, ['headers' => ['If-Match' => str_repeat('0', 64)]]), $headers)->assertConflict();
        $updated = $this->invoke('update.put', $update, $headers)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('body.data.name', 'Reviewed offer');
        $this->native('PUT', $nativePath, $update['body'], $token, $update['headers'] + ['Idempotency-Key' => $update['idempotency_key']])
            ->assertOk()->assertJsonPath('operation.replayed', true)->assertJsonPath('operation.operation_id', $updated->json('body.operation.operation_id'));

        $lineArgs = ['path' => $path, 'headers' => ['If-Match' => $updated->json('body.data.revision')],
            'body' => ['source_reference' => 'service:'.$service->id, 'option_group_name' => 'Reusable choices', 'section' => 'monthly_services',
                'downstream_type' => 'recurring_contract', 'billing_cadence' => 'monthly', 'quantity' => 2, 'discount_type' => 'amount'],
            'idempotency_key' => 'synthetic-template-add-line'];
        $line = $this->invoke('lines.store.post', $lineArgs, $headers)->assertOk()->assertJsonPath('status', 201)
            ->assertJsonPath('body.data.source_reference', 'service:'.$service->id)->assertJsonPath('body.data.option_group_name', 'Reusable choices')
            ->json('body.data.id');
        $this->native('POST', $nativePath.'/lines', $lineArgs['body'], $token,
            $lineArgs['headers'] + ['Idempotency-Key' => $lineArgs['idempotency_key']])->assertCreated()
            ->assertJsonPath('operation.replayed', true)->assertJsonPath('data.id', $line);

        $ackArgs = ['path' => $path, 'headers' => ['If-Match' => $this->revision($template)],
            'body' => ['template_line_id' => $line, 'title' => 'Standard acknowledgement', 'body' => 'Reusable term text.', 'is_required' => true],
            'idempotency_key' => 'synthetic-template-add-ack'];
        $acknowledgement = $this->invoke('acknowledgements.store.post', $ackArgs, $headers)->assertOk()->assertJsonPath('status', 201)
            ->assertJsonPath('body.data.template_line_id', $line)->assertJsonPath('body.data.body', 'Reusable term text.')
            ->json('body.data.id');
        $this->native('POST', $nativePath.'/acknowledgements', $ackArgs['body'], $token,
            $ackArgs['headers'] + ['Idempotency-Key' => $ackArgs['idempotency_key']])->assertCreated()
            ->assertJsonPath('operation.replayed', true)->assertJsonPath('data.id', $acknowledgement);
        $this->native('GET', $nativePath, [], $token)->assertExactJson($this->invoke('show.get', ['path' => $path], $headers)->assertOk()->json('body'));

        $other = SalesQuoteTemplate::query()->create(['name' => 'Another template', 'template_key' => 'SYNTHETIC_OTHER']);
        $this->invoke('lines.destroy.delete', ['path' => ['template' => $other->id, 'line' => $line],
            'idempotency_key' => 'synthetic-foreign-line'], $headers)->assertNotFound();
        $this->deleteByBothPaths('acknowledgements.destroy.delete', $path + ['acknowledgement' => $acknowledgement],
            $nativePath.'/acknowledgements/'.$acknowledgement, $headers, $token);
        $this->deleteByBothPaths('lines.destroy.delete', $path + ['line' => $line], $nativePath.'/lines/'.$line, $headers, $token);
        $this->deleteByBothPaths('destroy.delete', $path, $nativePath, $headers, $token);
        $this->native('GET', $nativePath, [], $token)->assertNotFound();
        $this->invoke('show.get', ['path' => $path], $headers)->assertNotFound();
        $this->assertSoftDeleted('sales_quote_templates', ['id' => $template]);
        $this->assertSame($before, [DB::table('sales_quotes')->count(), DB::table('sales_quote_acknowledgements')->count()]);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_current_employee_authority_and_exact_native_scope_and_grants_apply(): void
    {
        [$employee, $caller, $id] = $this->bound('employee', ['integration.mcp.request', 'sales.manage_settings']);
        $read = $employee->createToken('Synthetic read scope', ['sales.quote_templates.read']);
        $manage = $employee->createToken('Synthetic manage scope', ['sales.quote_templates.manage']);
        $readHeaders = $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$read->plainTextToken];
        $manageHeaders = $caller + ['X-Nexum-Native-Bearer' => 'Bearer '.$manage->plainTextToken];
        $this->invoke('index.get', [], $readHeaders)->assertForbidden();
        $this->grants($caller, $id, ['index.get', 'store.post']);
        $this->invoke('index.get', [], $readHeaders)->assertOk();
        $this->invoke('index.get', [], $manageHeaders)->assertForbidden();
        $this->invoke('catalog.get', [], $readHeaders)->assertForbidden();
        $this->invoke('index.get', [], $caller)->assertForbidden();
        $this->assertNotContains(self::TOOL_PREFIX.'store.post', $this->catalogue($readHeaders));
        $create = ['body' => ['name' => 'Synthetic settings'], 'idempotency_key' => 'synthetic-template-revoke'];
        $this->invoke('store.post', $create, $readHeaders)->assertForbidden();
        $this->invoke('store.post', $create, $manageHeaders)->assertOk()->assertJsonPath('status', 201);
        $employee->revokePermissionTo('sales.manage_settings');
        $this->assertNotContains(self::TOOL_PREFIX.'index.get', $this->catalogue($readHeaders));
        $this->invoke('store.post', $create + ['receipt_only' => true], $manageHeaders)->assertForbidden();

        [$machine, $machineCaller, $machineId] = $this->bound('agent', ['integration.mcp.request', 'sales.manage_settings']);
        $request = $this->grantRequest('index.get', $machineId, (string) Str::uuid());
        $this->mcp('POST', 'organization-requests', $machineCaller, $request)->assertUnprocessable();
        $machineToken = $machine->createToken('Synthetic machine scope', ['sales.quote_templates.read']);
        $machineHeaders = $machineCaller + ['X-Nexum-Native-Bearer' => 'Bearer '.$machineToken->plainTextToken];
        $this->invoke('index.get', [], $machineHeaders)->assertForbidden();
    }

    private function service(User $employee): Services
    {
        $unit = Units::query()->create(['name' => 'Hour', 'short' => 'h']);

        return Services::query()->create(['name' => 'Synthetic reusable service', 'sku' => 'MCP-SYNTHETIC', 'unitId' => $unit->id,
            'status' => 'active', 'billing_cycle' => 'monthly', 'price_ex_vat' => '125.00', 'price_currency' => 'NOK',
            'created_by_user_id' => $employee->id, 'updated_by_user_id' => $employee->id]);
    }

    private function deleteByBothPaths(string $tool, array $path, string $nativePath, array $headers, string $token): void
    {
        $nativeHeaders = ['If-Match' => $this->revision($path['template'])];
        $args = ['path' => $path, 'headers' => $nativeHeaders, 'idempotency_key' => (string) Str::uuid()];
        $direct = $this->invoke($tool, $args, $headers)->assertOk()->assertJsonPath('status', 204)->assertJsonPath('body', null);
        $this->native('DELETE', $nativePath, [], $token, $nativeHeaders + ['Idempotency-Key' => $args['idempotency_key']])->assertNoContent();
        $this->invoke($tool, $args + ['receipt_only' => true], $headers)->assertOk()->assertJsonPath('receipt_id', $direct->json('receipt_id'));
    }

    private function revision(int $template): string
    {
        return SalesRevision::of(SalesQuoteTemplate::query()->findOrFail($template));
    }

    private function grants(array $caller, string $target, array $tools): void
    {
        [, $approver] = $this->bound('approver', ['integration.mcp.approve']);
        [, $provisioner] = $this->bound('provisioner', ['integration.mcp.provision']);
        foreach ($tools as $tool) {
            $id = (string) Str::uuid();
            $this->mcp('POST', 'organization-requests', $caller, $this->grantRequest($tool, $target, $id))->assertOk();
            $this->mcp('POST', 'requests/'.$id.'/approve', $approver)->assertOk();
            $this->mcp('POST', 'requests/'.$id.'/apply', $provisioner)->assertOk();
        }
    }

    private function grantRequest(string $tool, string $target, string $id): array
    {
        return ['request_id' => $id, 'target_id' => $target, 'tool_name' => self::TOOL_PREFIX.$tool,
            'operation' => 'grant', 'grant_expires_at' => now()->addMinutes(10)->toRfc3339String()];
    }

    private function bound(string $kind, array $permissions): array
    {
        $id = (string) Str::uuid();
        $machine = in_array($kind, ['agent', 'provisioner'], true);
        $actor = User::factory()->create($machine ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE]);
        foreach ($permissions as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $ability = match ($kind) { 'approver' => 'nexum.mcp.approve', 'provisioner' => 'nexum.mcp.provision', default => 'nexum.mcp.use' };
        $token = $actor->createToken('Synthetic MCP fixture', [$ability], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'kind' => $kind, 'department' => 'sales-template-test',
            'organization_id' => config('agent-access.organization_id'), 'environment' => 'test', 'user_id' => $actor->id,
            'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id], $id];
    }

    private function native(string $method, string $path, array $body, string $token, array $headers = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->json($method, $path, $body, ['Authorization' => 'Bearer '.$token] + $headers);
    }

    private function catalogue(array $headers): array
    {
        return array_column($this->mcp('GET', 'catalogue', $headers)->assertOk()->json('tools'), 'name');
    }

    private function invoke(string $tool, array $args, array $headers): TestResponse
    {
        return $this->mcp('POST', 'tools/'.self::TOOL_PREFIX.$tool, $headers, ['arguments' => $args]);
    }

    private function mcp(string $method, string $path, array $headers, array $data = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->json($method, '/api/v1/agent-access/'.$path, $data, $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
