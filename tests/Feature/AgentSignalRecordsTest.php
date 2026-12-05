<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Contact\Models\Contact;
use App\Modules\Integration\Support\AgentSignalRecords as Tools;
use App\Modules\Signal\Models\Signal;
use App\Modules\Signal\Models\SignalRule;
use App\Modules\Ticket\Actions\StoreTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentSignalRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_signal_and_execution_metadata_require_current_customer_and_granted_parents(): void
    {
        Queue::fake();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $client = Client::factory()->create();
        $foreign = Client::factory()->create();
        $employee = $this->bind('employee');
        $agent = $this->bind('agent');
        $customer = ['client_id' => $client->id];
        $this->grant($employee, $client, Tools::LIST, 0);
        $this->grant($employee, $client, Tools::RELATED, 0);
        $this->grant($agent, $client, Tools::LIST, 0);
        $this->invokeTool(Tools::LIST, $customer, $agent)->assertForbidden();
        $this->invokeTool(Tools::LIST, ['client_id' => $foreign->id], $employee)->assertForbidden();

        $owned = $this->signal($customer + ['subject_type' => $client->getMorphClass(), 'subject_id' => $client->id]);
        $tiedToForeignSubject = $this->signal($customer + ['subject_type' => $client->getMorphClass(), 'subject_id' => $foreign->id]);
        $onlySubject = $this->signal(['subject_type' => $client->getMorphClass(), 'subject_id' => $client->id]);
        $wrongCustomer = $this->signal(['client_id' => $foreign->id]);
        $unsupportedSource = $this->signal($customer + ['source_type' => 'fixture_unverified_provider', 'source_id' => 1]);
        $owner = User::findOrFail($employee['X-Nexum-Expected-User']);
        $ticket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Fixture source ticket'], $owner);
        $foreignTicket = app(StoreTicket::class)->handle(['client_id' => $foreign->id, 'subject' => 'Foreign source ticket'], $owner);
        $linked = $this->signal($customer + ['source_type' => $ticket->getMorphClass(), 'source_id' => $ticket->id]);
        $wrongTicket = $this->signal($customer + ['source_type' => $foreignTicket->getMorphClass(), 'source_id' => $foreignTicket->id]);
        $contact = Contact::create(['display_name' => 'Fixture contact', 'type' => 'person', 'status' => 'active']);
        $contact->relations()->create(['related_type' => $client->getMorphClass(), 'related_id' => $client->id, 'relation_type' => 'customer']);
        $otherContact = Contact::create(['display_name' => 'Other fixture contact', 'type' => 'person', 'status' => 'active']);
        $otherContact->relations()->create(['related_type' => $client->getMorphClass(), 'related_id' => $client->id, 'relation_type' => 'customer']);
        $linkedContact = $this->signal($customer + ['contact_id' => $contact->id, 'subject_type' => $contact->getMorphClass(), 'subject_id' => $contact->id]);
        $conflictingContact = $this->signal($customer + ['contact_id' => $otherContact->id, 'subject_type' => $contact->getMorphClass(), 'subject_id' => $contact->id]);

        $this->invokeTool(Tools::LIST, $customer + ['q' => 'fixture', 'limit' => 1], $employee)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $owned->id)->assertJsonPath('next_after', null)
            ->assertJsonMissingPath('items.0.summary')->assertJsonMissingPath('items.0.payload');
        $this->invokeTool(Tools::RELATED, $customer, $employee)->assertForbidden();
        $this->grant($employee, $client, 'nexum.clients.get', 0);
        $this->invokeTool(Tools::RELATED, $customer, $employee)->assertOk()->assertJsonPath('items.0.id', $owned->id);

        foreach ([$owned, $tiedToForeignSubject, $onlySubject, $wrongCustomer, $unsupportedSource, $linked, $wrongTicket, $linkedContact, $conflictingContact] as $signal) {
            $this->grant($employee, $client, Tools::GET, $signal->id);
        }
        $get = $customer + ['signal_id' => $owned->id];
        $this->invokeTool(Tools::GET, $get, $employee)->assertOk()->assertJsonPath('severity', 'warning')
            ->assertJsonMissingPath('contact_id')->assertJsonMissingPath('source_id');
        foreach ([$tiedToForeignSubject, $onlySubject, $wrongCustomer, $unsupportedSource, $linked, $wrongTicket, $linkedContact, $conflictingContact] as $signal) {
            $this->invokeTool(Tools::GET, $customer + ['signal_id' => $signal->id], $employee)->assertNotFound();
        }
        $this->grant($employee, $client, 'nexum.tickets.get', $ticket->id);
        $this->grant($employee, $client, 'nexum.tickets.get', $foreignTicket->id);
        $this->grant($employee, $client, 'nexum.contacts.get', $contact->id);
        $this->grant($employee, $client, 'nexum.contacts.get', $otherContact->id);
        $this->invokeTool(Tools::GET, $customer + ['signal_id' => $linked->id], $employee)->assertOk();
        $this->invokeTool(Tools::GET, $customer + ['signal_id' => $linkedContact->id], $employee)->assertOk();
        $this->invokeTool(Tools::GET, $customer + ['signal_id' => $conflictingContact->id], $employee)->assertNotFound();
        $this->invokeTool(Tools::GET, $customer + ['signal_id' => $wrongTicket->id], $employee)->assertNotFound();
        $ticket->update(['metadata' => ['transfer_message_cutoff' => 0]]);
        $this->invokeTool(Tools::GET, $customer + ['signal_id' => $linked->id], $employee)->assertNotFound();

        $rule = SignalRule::create(['name' => 'Hidden fixture rule', 'is_active' => true, 'priority' => 100,
            'stop_processing' => false, 'conditions' => [], 'actions' => []]);
        $attempt = ['signal_rule_id' => $rule->id, 'attempt' => 1, 'status' => 'failed', 'actions' => [['fixture' => 'internal']],
            'results' => [['error' => 'private diagnostic']], 'error' => 'private diagnostic', 'executed_at' => now()];
        $visible = $owned->executions()->create($attempt);
        $foreignExecution = $wrongCustomer->executions()->create($attempt);
        $invalidRetry = $owned->executions()->create($attempt + ['retry_of_execution_id' => $foreignExecution->id]);
        $this->grant($employee, $client, Tools::EXECUTIONS, $owned->id);
        $this->invokeTool(Tools::EXECUTIONS, $get, $employee)->assertOk()->assertExactJson(['items' => [], 'next_after' => null]);
        $this->invokeTool(Tools::EXECUTION, $get + ['signal_execution_id' => $visible->id], $employee)->assertForbidden();
        foreach ([$visible, $foreignExecution, $invalidRetry] as $execution) {
            $this->grant($employee, $client, Tools::EXECUTION, $execution->id);
        }
        $this->invokeTool(Tools::EXECUTIONS, $get + ['limit' => 1], $employee)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $visible->id)->assertJsonPath('next_after', null);
        $detail = $get + ['signal_execution_id' => $visible->id];
        $this->invokeTool(Tools::EXECUTION, $detail, $employee)->assertOk()->assertJsonPath('status', 'failed')
            ->assertJsonMissingPath('results')->assertJsonMissingPath('error')->assertJsonMissingPath('signal_rule_id');
        $this->invokeTool(Tools::EXECUTION, array_replace($detail, ['signal_execution_id' => $foreignExecution->id]), $employee)->assertNotFound();
        $this->invokeTool(Tools::EXECUTION, array_replace($detail, ['signal_execution_id' => $invalidRetry->id]), $employee)->assertNotFound();
        DB::table('mcp_tool_grants')->where('principal_id', $employee['X-Nexum-Principal'])->where('tool', Tools::GET)->where('object_id', $owned->id)->delete();
        $this->invokeTool(Tools::EXECUTION, $detail, $employee)->assertForbidden();
    }

    private function signal(array $attributes): Signal
    {
        return Signal::create($attributes + ['source_domain' => 'fixture', 'signal_type' => 'fixture_notice', 'severity' => 'warning',
            'confidence' => 90, 'status' => 'new', 'summary' => 'Unprojected fixture', 'payload' => ['private' => 'fixture'], 'occurred_at' => now()]);
    }

    private function bind(string $kind): array
    {
        $id = (string) Str::uuid();
        $attributes = $kind === 'agent'
            ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE];
        $actor = User::factory()->create($attributes);
        foreach (['signal.view', 'client.view', 'contact.view', 'ticket.view'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('Signal fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id];
    }

    private function grant(array $auth, Client $client, string $tool, int $id): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $auth['X-Nexum-Principal'], 'client_id' => $client->id,
            'tool' => $tool, 'object_id' => $id]);
    }

    private function invokeTool(string $tool, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
