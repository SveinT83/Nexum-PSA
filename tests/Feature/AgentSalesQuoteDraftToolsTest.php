<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Sales\Actions\EnsureSalesQuoteDraft;
use App\Modules\Sales\Actions\StoreSalesOpportunity;
use App\Modules\Sales\Models\SalesQuoteTemplate;
use App\Modules\Sales\Support\SalesRevision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentSalesQuoteDraftToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_machine_can_apply_a_manual_template_once_to_the_exact_granted_draft(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $actor = User::factory()->create(['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal]);
        foreach (['sales.view', 'sales.quote_manage'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('Quote template fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent',
            'X-Nexum-Expected-User' => (string) $actor->id];
        $invoke = function (string $operation, array $args) use ($headers) {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/nexum.quotes.'.$operation, ['arguments' => $args],
                $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
        };

        $employee = User::factory()->create();
        $customer = Client::factory()->create();
        $first = app(StoreSalesOpportunity::class)->handle(['client_id' => $customer->id, 'title' => 'Other opportunity'], $employee);
        $opportunity = app(StoreSalesOpportunity::class)->handle(['client_id' => $customer->id, 'title' => 'Granted opportunity', 'type' => 'project'], $employee);
        $version = app(EnsureSalesQuoteDraft::class)->handle($opportunity, $employee);
        $other = app(EnsureSalesQuoteDraft::class)->handle($first, $employee);
        $target = ['client_id' => $customer->id, 'opportunity_id' => $opportunity->id, 'version_id' => $version->id];

        $template = SalesQuoteTemplate::query()->create(['template_key' => 'FIXTURE-PROJECT', 'name' => 'Fixture project template', 'intro_text' => 'Fixture project scope',
            'target_type' => 'project', 'is_active' => true, 'created_by' => $employee->id]);
        $group = $template->optionGroups()->create(['name' => 'Fixture choices', 'type' => 'optional', 'sort_order' => 10]);
        $line = $template->lines()->create(['template_option_group_id' => $group->id, 'section' => 'implementation', 'source_type' => 'custom',
            'downstream_type' => 'implementation', 'name' => 'Fixture setup', 'quantity' => 2, 'unit_price_ex_vat' => 125, 'is_required' => true]);
        $template->acknowledgements()->create(['template_line_id' => $line->id, 'title' => 'Fixture review', 'body' => 'Fixture acceptance terms', 'is_required' => true]);
        $unsafe = SalesQuoteTemplate::query()->create(['template_key' => 'FIXTURE-STOCK', 'name' => 'Fixture stock template', 'is_active' => true, 'created_by' => $employee->id]);
        $unsafe->lines()->create(['section' => 'equipment', 'source_type' => 'storage_item', 'source_id' => 99,
            'downstream_type' => 'equipment', 'name' => 'Fixture out-of-scope stock', 'quantity' => 1]);

        DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $customer->id, 'object_id' => 0, 'tool' => 'nexum.quotes.template_options']);
        $invoke('template_options', $target)->assertForbidden();
        foreach (['template_options', 'approval_status', 'apply_template', 'apply_template_receipt'] as $tool) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $customer->id, 'object_id' => $version->id, 'tool' => 'nexum.quotes.'.$tool]);
        }
        $invoke('template_options', array_replace($target, ['opportunity_id' => $first->id]))->assertNotFound();
        $invoke('template_options', array_replace($target, ['version_id' => $other->id]))->assertForbidden();
        $options = $invoke('template_options', $target + ['q' => 'Fixture'])->assertOk()->assertJsonPath('can_apply_template', true)
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $template->id)->json();
        $args = $target + ['expected_revision' => $options['revision'], 'expected_template_revision' => $options['items'][0]['revision'],
            'template_id' => $template->id, 'idempotency_key' => (string) Str::uuid()];
        $invoke('apply_template', array_replace($args, ['template_id' => $unsafe->id, 'expected_template_revision' => SalesRevision::of($unsafe)]))->assertNotFound();
        $invoke('apply_template', array_replace($args, ['expected_template_revision' => str_repeat('0', 64)]))->assertConflict();

        $receipt = $invoke('apply_template', $args)->assertOk()->assertJsonPath('object_id', $version->id)->json();
        $receiptArgs = ['client_id' => $customer->id, 'scope_id' => $version->id, 'idempotency_key' => $args['idempotency_key']];
        $invoke('apply_template_receipt', $receiptArgs)->assertOk()->assertExactJson($receipt);
        $invoke('apply_template', $args)->assertOk()->assertExactJson($receipt);
        $invoke('template_options', $target)->assertOk()->assertJsonPath('can_apply_template', false);
        $invoke('approval_status', $target)->assertOk()->assertJsonPath('approval_status', 'not_required')->assertJsonMissingPath('approval_decision_note');
        $this->assertSame($template->id, $version->refresh()->source_template_id);
        $this->assertSame($actor->id, $version->updated_by);
        $this->assertSame('250.00', $version->total_ex_vat);
        $this->assertSame($version->lines()->sole()->id, $version->acknowledgements()->sole()->quote_line_id);
        $this->assertSame(1, $version->optionGroups()->count());
        $this->assertSame(1, $opportunity->activities()->where('type', 'quote_template_applied')->count());

        $actor->revokePermissionTo('sales.quote_manage');
        $invoke('apply_template', $args)->assertForbidden();
        $invoke('apply_template_receipt', $receiptArgs)->assertForbidden();
        $actor->givePermissionTo('sales.quote_manage');
        $opportunity->forceFill(['client_id' => Client::factory()->create()->id])->save();
        $invoke('approval_status', $target)->assertNotFound();
        $invoke('apply_template_receipt', $receiptArgs)->assertNotFound();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }
}
