<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Clients\Reports\ClientTimeReportDefinition;
use App\Modules\Integration\Support\AgentClientTimeReports;
use App\Modules\Ticket\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AgentClientTimeReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_values_pagination_and_files_follow_the_granted_customer_and_current_native_rights(): void
    {
        $this->freezeTime();
        Queue::fake();
        $organization = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach (ClientTimeReportDefinition::PERMISSIONS as $permission) {
            $employee->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $bearer = $employee->createToken('report employee fixture', ['nexum.mcp.use'], now()->addHour());
        $api = $employee->createToken('native report fixture', ['clients.reports.time.read'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $employee->id, 'kind' => 'employee',
            'environment' => 'test', 'organization_id' => $organization, 'personal_access_token_id' => $bearer->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$bearer->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $employee->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $customer = Client::factory()->create();
        $foreign = Client::factory()->create();
        $current = Ticket::factory()->create(['client_id' => $customer->id]);
        $target = ['client_id' => $customer->id];
        $recordTime = fn ($ticket, $minutes) => $ticket->timeEntries()->create(['user_id' => $employee->id, 'type' => 'manual',
            'work_date' => '2026-11-01', 'minutes' => $minutes, 'billable' => true, 'billing_status' => 'pending', 'timebank_status' => 'pending']);
        $recordTime($current, 20);
        $recordTime(Ticket::factory()->create(['client_id' => $foreign->id]), 300);
        $call = function ($name, $args) use ($headers) {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/nexum.reports.'.$name, ['arguments' => $args], $headers);
        };
        $call('client_time', $target)->assertForbidden();
        foreach (array_keys(AgentClientTimeReports::definitions()) as $name) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $customer->id, 'tool' => $name]);
        }
        foreach (['client_time' => ['summary', ''], 'client_time_items' => ['items', '/items'], 'client_time_entries' => ['entries', '/entries']] as $name => [$action, $suffix]) {
            $options = $action === 'summary' ? [] : ['per_page' => 1];
            Auth::forgetGuards();
            $native = $this->getJson('/api/v1/clients/'.$customer->id.'/reports/time'.$suffix.($options ? '?per_page=1' : ''),
                ['Authorization' => 'Bearer '.$api->plainTextToken])->assertOk()->json();
            $call($name, $target + $options)->assertOk()->assertExactJson($native);
        }
        $call('client_time_items', $target + ['page' => 2, 'per_page' => 1])->assertOk()->assertJsonCount(0, 'data');
        $call('client_time', $target + ['date_to' => '2026-10-01'])->assertOk()->assertJsonPath('data.totals.work_minutes', 0);
        $call('client_time', $target + ['date_from' => '2026-11-02', 'date_to' => '2026-11-01'])->assertUnprocessable();
        $call('client_time', ['client_id' => $foreign->id])->assertForbidden();
        $transferred = Ticket::factory()->create(['client_id' => $customer->id, 'metadata' => ['transfer_message_cutoff' => 0]]);
        $recordTime($transferred, 400);
        $call('client_time_entries', $target)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.totals.work_minutes', 20);
        foreach (['pdf' => '%PDF-', 'xlsx' => 'PK'] as $format => $prefix) {
            $file = $call('export_client_time', $target + ['format' => $format])->assertOk()->json();
            $bytes = base64_decode($file['content_base64'], true);
            $this->assertStringStartsWith($prefix, $bytes);
            $this->assertSame(strlen($bytes), $file['size_bytes']);
            $this->assertSame(hash('sha256', $bytes), $file['sha256']);
        }
        $call('export_client_time', $target + ['format' => 'csv'])->assertUnprocessable();
        $employee->revokePermissionTo('task.view');
        $call('client_time', $target)->assertForbidden();
        $names = $this->getJson('/api/v1/agent-access/catalogue', $headers)->assertOk()->json('tools');
        $this->assertNotContains('nexum.reports.client_time', array_column($names, 'name'));
    }
}
