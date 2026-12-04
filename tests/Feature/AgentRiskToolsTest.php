<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Models\Risk\RiskAssessment;
use App\Models\Risk\RiskItem;
use App\Modules\Integration\Support\AgentRiskTools;
use App\Modules\Risk\Actions\RenderRiskPdf;
use App\Modules\Risk\Support\RiskRevision;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\WorkContext\Actions\ResolveWorkContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class AgentRiskToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_direct_tools_require_employee_and_exact_customer_grants_and_replay_full_readback(): void
    {
        $org = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach (['risk.view', 'risk.create', 'risk.update'] as $permission) {
            $employee->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $employee->createToken('direct risk fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $employee->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => $org, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'employee',
            'X-Nexum-Expected-User' => (string) $employee->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $name, array $args) => $this->postJson('/api/v1/agent-access/tools/nexum.risk.'.$name, ['arguments' => $args], $headers);
        $customer = Client::factory()->create(['active' => true]);
        $foreign = Client::factory()->create(['active' => true]);
        $target = ['client_id' => $customer->id];
        $create = $target + ['title' => 'Direct Risk fixture', 'description' => 'Original', 'idempotency_key' => (string) Str::uuid()];
        $call('create_assessment', $create)->assertForbidden();
        foreach (['create_assessment', 'create_assessment_receipt', 'assessments'] as $tool) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $customer->id, 'tool' => 'nexum.risk.'.$tool]);
        }
        $call('create_assessment', array_replace($create, ['client_id' => $foreign->id]))->assertForbidden();
        $call('create_assessment', $create + ['scope' => 'internal'])->assertUnprocessable();
        $call('create_assessment', array_replace($create, ['status' => 'approved']))->assertUnprocessable();
        $result = $call('create_assessment', $create)->assertOk()->assertJsonPath('data.title', 'Direct Risk fixture')
            ->assertJsonPath('data.description', 'Original')->assertJsonPath('data.client_id', $customer->id)->json();
        $call('create_assessment', $create)->assertOk()->assertExactJson($result);
        $call('create_assessment_receipt', $target + ['idempotency_key' => $create['idempotency_key']])->assertOk()->assertExactJson($result);
        $call('create_assessment', array_replace($create, ['title' => 'Different command']))->assertConflict();

        $assessment = (int) $result['object_id'];
        $this->assertSame($assessment, (int) $result['data']['id']);
        $call('assessment', $target + ['risk_assessment_id' => $assessment])->assertForbidden();
        $call('assessment_pdf', $target + ['risk_assessment_id' => $assessment])->assertForbidden();
        foreach (['assessment', 'assessment_pdf', 'update_assessment', 'update_assessment_receipt'] as $tool) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $customer->id, 'tool' => 'nexum.risk.'.$tool, 'object_id' => $assessment]);
        }
        $call('assessment', $target + ['risk_assessment_id' => $assessment])->assertOk()->assertJsonPath('data.id', $assessment);
        $call('assessment', $target + ['risk_assessment_id' => $assessment + 1])->assertForbidden();
        $call('assessment_pdf', $target + ['risk_assessment_id' => $assessment + 1])->assertForbidden();
        $pdf = $call('assessment_pdf', $target + ['risk_assessment_id' => $assessment])->assertOk()
            ->assertJsonPath('assessment_id', $assessment)->assertJsonPath('media_type', 'application/pdf')
            ->assertJsonPath('filename', 'risk-assessment-'.$assessment.'.pdf')->json();
        $bytes = base64_decode($pdf['content_base64'], true);
        $this->assertIsString($bytes);
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertStringEndsWith("%%EOF\n", $bytes);
        $this->assertSame(strlen($bytes), $pdf['size_bytes']);
        $this->assertSame(hash('sha256', $bytes), $pdf['sha256']);
        $update = $target + ['risk_assessment_id' => $assessment, 'idempotency_key' => (string) Str::uuid(),
            'expected_revision' => $result['data']['revision'], 'title' => 'Updated'];
        $committed = $call('update_assessment', $update)->assertOk()->assertJsonPath('data.title', 'Updated')->assertJsonPath('data.description', 'Original')->json();
        $call('update_assessment_receipt', $target + ['scope_id' => $assessment, 'idempotency_key' => $update['idempotency_key']])
            ->assertOk()->assertExactJson($committed);
        $call('update_assessment', array_replace($update, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        $record = RiskAssessment::query()->findOrFail($assessment);
        $record->update(['client_id' => $foreign->id, 'work_context_id' => app(ResolveWorkContext::class)->fromClientId($foreign->id)->id]);
        $call('assessment', $target + ['risk_assessment_id' => $assessment])->assertNotFound();
        $call('assessment_pdf', $target + ['risk_assessment_id' => $assessment])->assertNotFound();
        $call('update_assessment', $update)->assertNotFound();
        $call('update_assessment_receipt', $target + ['scope_id' => $assessment, 'idempotency_key' => $update['idempotency_key']])->assertNotFound();
    }

    public function test_pdf_render_has_a_fresh_customer_scope_and_bounds_large_input(): void
    {
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        $assessment = RiskAssessment::query()->create(['title' => 'Large Risk fixture', 'status' => 'new', 'client_id' => $client->id]);
        $html = str_repeat('a', 60_000);
        for ($index = 0; $index < 10; $index++) {
            $assessment->items()->create(['title' => 'Fixture item', 'description' => $html, 'status' => 'open', 'likelihood' => 1, 'impact' => 1]);
        }
        $renderer = app(RenderRiskPdf::class);
        $this->assertHttpStatus(422, fn () => $renderer->handle($assessment, forClient: $client->id));
        RiskAssessment::query()->whereKey($assessment->id)->update(['client_id' => $other->id]);
        $this->assertModelMissingFromCustomer(fn () => $renderer->handle($assessment, forClient: $client->id));
    }

    public function test_native_risk_workflow_returns_full_state_preserves_history_and_binds_the_customer(): void
    {
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $otherEmployee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach (['risk.view', 'risk.create', 'risk.update'] as $permission) {
            $employee->givePermissionTo(Permission::findOrCreate($permission, 'web'));
            $otherEmployee->givePermissionTo($permission);
        }
        $request = $this->requestFor($employee);
        $customer = Client::factory()->create(['active' => true]);
        $other = Client::factory()->create(['active' => true]);
        $category = Category::create(['name' => 'Fixture Risk', 'type' => 'risk', 'is_active' => true]);
        Category::create(['name' => 'Fixture Ticket', 'type' => 'ticket', 'is_active' => true]);
        $args = ['client_id' => $customer->id];
        $created = AgentRiskTools::execute('nexum.risk.create_assessment', $args + ['title' => 'Fixture assessment', 'description' => 'Initial intake'], $request);
        $foreign = AgentRiskTools::execute('nexum.risk.create_assessment', ['client_id' => $other->id, 'title' => 'Foreign assessment'], $request);
        $internal = RiskAssessment::query()->create(['title' => 'Internal assessment', 'status' => 'new']);
        $conflicting = RiskAssessment::query()->create(['title' => 'Conflicting linkage', 'status' => 'new', 'client_id' => $customer->id,
            'work_context_id' => app(ResolveWorkContext::class)->fromClientId($other->id)->id]);
        $target = $args + ['risk_assessment_id' => $created->id];
        $list = AgentRiskTools::read('nexum.risk.assessments', $args, $request);
        $this->assertSame([$created->id], array_column($list['items'], 'id'));
        $this->assertSame([$category->id], array_column(AgentRiskTools::read('nexum.risk.categories', $args, $request)['items'], 'id'));
        $this->assertSame($customer->id, AgentRiskTools::read('nexum.risk.customer', $args, $request)['data']['id']);
        $this->assertSame('client', AgentRiskTools::read('nexum.risk.context', $args, $request)['data']['defaults']['assessment']['scope']);
        foreach ([$foreign, $internal, $conflicting] as $record) {
            $this->assertModelMissingFromCustomer(fn () => AgentRiskTools::scope('risk_assessment_id', $customer->id, $record->id));
        }

        $before = AgentRiskTools::read('nexum.risk.assessment', $target, $request)['data'];
        $this->assertSame('Initial intake', $before['description']);
        $this->assertSame($customer->id, $before['client']['id']);
        $this->assertSame('client', $before['work_context']['type']);
        $this->assertFalse($before['is_approvable']);
        $this->assertHttpStatus(409, fn () => AgentRiskTools::execute('nexum.risk.approve_assessment', $target + ['expected_revision' => $before['revision']], $request));
        $assessment = AgentRiskTools::execute('nexum.risk.update_assessment', $target + ['expected_revision' => $before['revision'], 'title' => 'Edited assessment'], $request);
        $this->assertSame('Initial intake', $assessment->description);
        $this->assertHttpStatus(409, fn () => AgentRiskTools::execute('nexum.risk.create_item', $target + ['expected_revision' => $before['revision'], 'title' => 'Stale item'], $request));
        $item = AgentRiskTools::execute('nexum.risk.create_item', $target + ['expected_revision' => RiskRevision::of($assessment),
            'title' => 'Fixture item', 'category_id' => $category->id, 'likelihood' => 3, 'impact' => 4], $request);
        $this->assertSame(12, $item->score);
        $this->assertSame($employee->id, $item->updates()->firstOrFail()->created_by);
        $this->assertSame([$item->id], array_column(AgentRiskTools::read('nexum.risk.items', $target, $request)['items'], 'id'));
        $itemTarget = $args + ['risk_item_id' => $item->id];
        $this->assertSame(['likelihood', 'impact', 'status'], AgentRiskTools::read('nexum.risk.item_context', $itemTarget, $request)['data']['locked_fields']);
        $this->assertModelMissingFromCustomer(fn () => AgentRiskTools::scope('risk_item_id', $other->id, $item->id));

        $otherRequest = $this->requestFor($otherEmployee);
        $patch = $itemTarget + ['expected_revision' => RiskRevision::of($item), 'title' => 'Fixture description edit'];
        $this->assertHttpStatus(403, fn () => AgentRiskTools::execute('nexum.risk.update_item', $patch, $otherRequest));
        $request = $this->requestFor($employee);
        $updated = AgentRiskTools::execute('nexum.risk.update_item', $patch, $request);
        $this->assertSame('Fixture description edit', $updated->title);
        $this->assertSame(2, $updated->updates()->count());
        $history = AgentRiskTools::execute('nexum.risk.add_item_update', $itemTarget + ['expected_revision' => RiskRevision::of($updated),
            'note' => 'Fixture mitigation', 'status' => 'mitigated', 'likelihood' => 1], $request);
        $this->assertSame($employee->id, $history->created_by);
        $this->assertSame(4, $history->score);
        $this->assertSame(3, count(AgentRiskTools::read('nexum.risk.item_updates', $itemTarget, $request)['items']));
        $this->assertSame('Fixture mitigation', AgentRiskTools::read('nexum.risk.item_update', $args + ['risk_update_id' => $history->id], $request)['data']['note']);
        $this->assertSame('mitigated', AgentRiskTools::read('nexum.risk.item', $itemTarget, $request)['data']['status']);
        $this->assertModelMissingFromCustomer(fn () => AgentRiskTools::scope('risk_update_id', $other->id, $history->id));
        $signed = AgentRiskTools::execute('nexum.risk.approve_assessment', $target + ['expected_revision' => RiskRevision::of($assessment)], $request);
        $data = AgentRiskTools::readback($signed, $request);
        $this->assertTrue($data['approval_valid']);
        $this->assertSame($employee->id, $data['approved_by']);
        $this->assertSame(4, $data['total_score']);

        AgentRiskTools::authorizeReplay('nexum.risk.add_item_update', $customer->id, ['object_id' => $history->id], $request);
        $signed->update(['client_id' => $other->id, 'work_context_id' => $foreign->work_context_id]);
        $this->assertModelMissingFromCustomer(fn () => AgentRiskTools::authorizeReplay('nexum.risk.add_item_update', $customer->id, ['object_id' => $history->id], $request));
        $machine = User::factory()->create(['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'risk-test-machine']);
        $machine->givePermissionTo('risk.view');
        $machineRequest = $this->requestFor($machine);
        $this->assertHttpStatus(403, fn () => AgentRiskTools::read('nexum.risk.context', $args, $machineRequest));
    }

    private function requestFor(User $user): Request
    {
        $this->actingAs($user);
        $request = Request::create('/api/v1/agent-access/tools/risk', 'POST', server: ['CONTENT_TYPE' => 'application/json']);
        $request->setUserResolver(static fn () => $user);

        return $request;
    }

    private function assertModelMissingFromCustomer(callable $read): void
    {
        try {
            $read();
            $this->fail('A Risk record was reachable outside its customer.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }

    private function assertHttpStatus(int $expected, callable $call): void
    {
        try {
            $call();
            $this->fail('The Risk operation did not return the expected denial.');
        } catch (HttpException $error) {
            $this->assertSame($expected, $error->getStatusCode());
        }
    }
}
