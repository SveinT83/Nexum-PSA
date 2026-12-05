<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Economy\Models\EconomyOrder;
use App\Modules\Economy\Support\EconomyMutex;
use App\Modules\Integration\Support\AgentEconomyOrders as Tools;
use App\Modules\Ticket\Actions\StoreTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentEconomyOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_economy_reads_and_unpublished_transitions_use_bound_active_employee_and_current_scope(): void
    {
        Http::fake();
        Http::preventStrayRequests();
        Queue::fake();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $client = Client::factory()->create();
        $foreign = Client::factory()->create();
        $employee = $this->bind('employee');
        $machine = $this->bind('agent');
        $orderData = ['period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => 'draft'];
        $order = EconomyOrder::create($orderData + ['client_id' => $client->id, 'order_number' => 'FIXTURE-LOCAL']);
        $published = EconomyOrder::create($orderData + ['client_id' => $client->id, 'order_number' => 'FIXTURE-PUBLIC', 'portal_visible_at' => now()]);
        $foreignOrder = EconomyOrder::create($orderData + ['client_id' => $foreign->id, 'order_number' => 'FIXTURE-FOREIGN']);
        foreach ([Tools::WORKFLOW_CONTEXT, Tools::LINES, Tools::READY, Tools::READY.'_receipt', Tools::DRAFT, Tools::DRAFT.'_receipt'] as $tool) {
            $this->grant($employee, $client, $tool, $order->id);
        }
        $this->grant($employee, $client, Tools::READY, $published->id);
        $this->grant($employee, $client, Tools::WORKFLOW_CONTEXT, $published->id);
        $this->grant($employee, $client, Tools::WORKFLOW_CONTEXT, $foreignOrder->id);
        $this->grant($employee, $client, Tools::CONTEXT, 0);
        $this->grant($machine, $client, Tools::CONTEXT, 0);
        $this->grant($machine, $client, Tools::WORKFLOW_CONTEXT, $order->id);
        foreach ([$employee, $machine] as $binding) {
            $this->grant($binding, $client, 'nexum.orders.list', 0);
            $this->grant($binding, $client, 'nexum.orders.get', $order->id);
        }
        $scope = ['client_id' => $client->id, 'order_id' => $order->id];
        $this->invokeTool(Tools::CONTEXT, ['client_id' => $client->id], $employee)->assertOk()->assertJsonPath('statuses.0', 'draft');
        $this->invokeTool(Tools::CONTEXT, ['client_id' => $client->id], $machine)->assertForbidden();
        $this->invokeTool(Tools::WORKFLOW_CONTEXT, $scope, $machine)->assertForbidden();
        $get = ['client_id' => $client->id, 'record_id' => $order->id];
        $this->invokeTool('nexum.orders.list', ['client_id' => $client->id], $employee)->assertOk()->assertJsonCount(2, 'items');
        $this->invokeTool('nexum.orders.get', $get, $employee)->assertOk()->assertJsonPath('id', $order->id);
        $this->invokeTool('nexum.orders.list', ['client_id' => $client->id], $machine)->assertForbidden();
        $this->invokeTool('nexum.orders.get', $get, $machine)->assertForbidden();
        $this->invokeTool(Tools::WORKFLOW_CONTEXT, array_replace($scope, ['order_id' => $foreignOrder->id]), $employee)->assertNotFound();
        $this->invokeTool(Tools::LINES, array_replace($scope, ['client_id' => $foreign->id]), $employee)->assertForbidden();

        $line = ['line_type' => 'time', 'description' => 'Fixture private text', 'quantity' => 1, 'unit' => 'hour', 'line_total_ex_vat' => 100, 'status' => 'active'];
        $allowed = $order->lines()->create($line + ['client_id' => $client->id]);
        $wrongClient = $order->lines()->create($line + ['client_id' => $foreign->id]);
        $owner = User::findOrFail((int) $employee['X-Nexum-Expected-User']);
        $foreignTicket = app(StoreTicket::class)->handle(['client_id' => $foreign->id, 'subject' => 'Foreign source ticket'], $owner);
        $wrongTicket = $order->lines()->create($line + ['client_id' => $client->id, 'ticket_id' => $foreignTicket->id]);
        $this->invokeTool(Tools::LINES, $scope + ['limit' => 1], $employee)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $allowed->id)->assertJsonPath('next_after', null)->assertJsonMissingPath('items.0.description');
        $context = $this->invokeTool(Tools::WORKFLOW_CONTEXT, $scope, $employee)->assertOk()->assertJsonPath('status', 'draft')->json();
        $forward = $scope + ['expected_revision' => $context['revision'], 'idempotency_key' => (string) Str::uuid()];
        $this->invokeTool(Tools::READY, $forward, $employee)->assertConflict();
        $this->assertSame('draft', $order->refresh()->status);
        $wrongClient->delete();
        $wrongTicket->delete();
        $this->invokeTool(Tools::READY, $forward, $employee)->assertConflict();
        $forward['expected_revision'] = $this->invokeTool(Tools::WORKFLOW_CONTEXT, $scope, $employee)->assertOk()->json('revision');

        $revision = EconomyMutex::revision();
        $result = $this->invokeTool(Tools::READY, $forward, $employee)->assertOk()->assertJsonPath('status', 'committed')->json();
        $this->assertSame($revision + 1, EconomyMutex::revision());
        $this->assertSame('ready', $order->refresh()->status);
        $this->assertSame($owner->id, (int) $order->updated_by);
        $this->invokeTool(Tools::READY, $forward, $employee)->assertExactJson($result);
        $this->invokeTool(Tools::READY.'_receipt', ['client_id' => $client->id, 'scope_id' => $order->id,
            'idempotency_key' => $forward['idempotency_key']], $employee)->assertExactJson($result);
        $this->assertSame($revision + 1, EconomyMutex::revision());
        $publishedScope = ['client_id' => $client->id, 'order_id' => $published->id];
        $publishedRevision = $this->invokeTool(Tools::WORKFLOW_CONTEXT, $publishedScope, $employee)->assertOk()->json('revision');
        $this->invokeTool(Tools::READY, $publishedScope + ['expected_revision' => $publishedRevision,
            'idempotency_key' => (string) Str::uuid()], $employee)->assertConflict();
        $this->assertSame('draft', $published->refresh()->status);
        $back = $scope + ['expected_revision' => $this->invokeTool(Tools::WORKFLOW_CONTEXT, $scope, $employee)->assertOk()->json('revision'),
            'idempotency_key' => (string) Str::uuid()];
        $this->invokeTool(Tools::DRAFT, $back, $employee)->assertOk();
        $this->assertSame('draft', $order->refresh()->status);
        $this->assertNull($order->ready_at);
        $this->assertDatabaseCount('economy_notification_intents', 0);
        Http::assertNothingSent();
    }

    private function bind(string $kind): array
    {
        $id = (string) Str::uuid();
        $attributes = $kind === 'agent'
            ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE];
        $actor = User::factory()->create($attributes);
        $actor->givePermissionTo(Permission::findOrCreate('economy.order_manage', 'web'));
        $token = $actor->createToken('Economy test fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id];
    }

    private function grant(array $auth, Client $client, string $tool, int $id): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $auth['X-Nexum-Principal'], 'client_id' => $client->id, 'tool' => $tool, 'object_id' => $id]);
    }

    private function invokeTool(string $tool, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
