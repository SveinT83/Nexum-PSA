<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Integration\Support\AgentTicketLinkedRecords as Tools;
use App\Modules\Sales\Actions\StoreSalesOpportunity;
use App\Modules\Sales\Models\SalesQuoteVersion;
use App\Modules\Task\Actions\StoreTask;
use App\Modules\Task\Models\Task;
use App\Modules\Ticket\Actions\StoreTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTicketLinkedRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_linked_records_require_native_task_visibility_and_current_ticket_and_child_grants(): void
    {
        Queue::fake();
        $organization = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $owner = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $actor = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $actor->givePermissionTo(Permission::findOrCreate('ticket.view', 'web'));
        $token = $actor->createToken('Fixture linked ticket records', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent',
            'X-Nexum-Expected-User' => (string) $actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $invoke = function (string $tool, array $args) use ($headers) {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args], $headers);
        };
        $client = Client::factory()->create();
        $ticket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Linked records ticket'], $owner);
        $other = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Other ticket'], $owner);
        $foreign = app(StoreTicket::class)->handle(['client_id' => Client::factory()->create()->id, 'subject' => 'Foreign ticket'], $owner);
        $scope = ['client_id' => $client->id, 'ticket_id' => $ticket->id];
        $grant = static function (string $tool, int $id) use ($principal, $client): void {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id, 'object_id' => $id, 'tool' => $tool]);
        };
        $grant(Tools::TASKS, $ticket->id);
        $grant(Tools::SCHEDULE, $ticket->id);
        $grant(Tools::QUOTE_VERSIONS, $ticket->id);
        $grant(Tools::QUOTE_VERSION, $ticket->id);
        $invoke(Tools::TASKS, $scope)->assertForbidden();
        $actor->givePermissionTo(Permission::findOrCreate('task.view', 'web'));
        $invoke(Tools::SCHEDULE, $scope)->assertOk()->assertExactJson(['schedule' => null]);

        $tasks = app(StoreTask::class);
        $visible = $tasks->handle(['title' => 'Visible task'], $owner, $ticket);
        $private = $tasks->handle(['title' => 'Private task', 'visibility' => Task::VISIBILITY_PRIVATE], $owner, $ticket);
        $tasks->handle(['title' => 'No child grant'], $owner, $ticket);
        $otherTask = $tasks->handle(['title' => 'Task of another ticket'], $owner, $other);
        $wrongContext = $tasks->handle(['title' => 'Mismatched work context'], $owner, $ticket);
        DB::table('tasks')->where('id', $wrongContext->id)->update(['work_context_id' => $foreign->work_context_id]);
        foreach ([$private, $otherTask, $wrongContext] as $unavailable) {
            $grant('nexum.tasks.get', $unavailable->id);
        }
        $invoke(Tools::TASKS, $scope + ['limit' => 1])->assertOk()->assertExactJson(['items' => [], 'next_after' => null]);
        $grant('nexum.tasks.get', $visible->id);
        $invoke(Tools::TASKS, $scope + ['limit' => 1])->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $visible->id)
            ->assertJsonPath('next_after', null)->assertJsonMissingPath('items.0.description');

        $schedule = $ticket->schedule()->create(['status' => 'scheduled', 'schedule_type' => 'one_time', 'timezone' => 'UTC',
            'task_template_group_id' => 9999, 'calendar_event_id' => 9999, 'metadata' => ['private' => 'fixture']]);
        $invoke(Tools::SCHEDULE, $scope)->assertOk()->assertJsonPath('schedule.id', $schedule->id)->assertJsonPath('schedule.status', 'scheduled')
            ->assertJsonMissingPath('schedule.calendar_event_id')->assertJsonMissingPath('schedule.task_template_group_id')->assertJsonMissingPath('schedule.metadata');
        $invoke(Tools::SCHEDULE, array_replace($scope, ['ticket_id' => $other->id]))->assertForbidden();
        $invoke(Tools::TASKS, array_replace($scope, ['client_id' => $foreign->client_id]))->assertForbidden();

        $invoke(Tools::QUOTE_VERSIONS, $scope)->assertForbidden();
        $actor->givePermissionTo(Permission::findOrCreate('sales.view', 'web'));
        $invoke(Tools::QUOTE_VERSIONS, $scope)->assertOk()->assertExactJson(['items' => [], 'next_after' => null]);
        $sales = app(StoreSalesOpportunity::class);
        $sale = $sales->handle(['client_id' => $client->id, 'title' => 'Linked opportunity'], $owner);
        $foreignSale = $sales->handle(['client_id' => $foreign->client_id, 'title' => 'Foreign opportunity'], $owner);
        $quote = $sale->quotes()->create(['quote_key' => 'SQ-TICKET-READ-FIXTURE', 'status' => 'draft']);
        $version = SalesQuoteVersion::create(['quote_id' => $quote->id, 'version_number' => 1, 'status' => 'draft',
            'title' => 'Private quote title', 'secure_token' => Str::random(48), 'total_ex_vat' => 100]);
        $link = $ticket->salesContext()->create(['opportunity_id' => $sale->id, 'quote_id' => $quote->id]);
        $invoke(Tools::QUOTE_VERSIONS, $scope)->assertForbidden();
        $grant('nexum.quotes.versions', $sale->id);
        $invoke(Tools::QUOTE_VERSIONS, $scope + ['limit' => 1])->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $version->id)->assertJsonMissingPath('items.0.total_ex_vat');
        $quoteScope = $scope + ['version_id' => $version->id];
        $invoke(Tools::QUOTE_VERSION, $quoteScope)->assertForbidden();
        $grant('nexum.quotes.version', $sale->id);
        $invoke(Tools::QUOTE_VERSION, $quoteScope)->assertOk()->assertJsonPath('status', 'draft')
            ->assertJsonMissingPath('title')->assertJsonMissingPath('secure_token');
        $link->update(['opportunity_id' => $foreignSale->id, 'quote_id' => null]);
        $invoke(Tools::QUOTE_VERSION, $quoteScope)->assertNotFound();

        $ticket->update(['metadata' => ['transfer_message_cutoff' => 0]]);
        $invoke(Tools::SCHEDULE, $scope)->assertForbidden();
        $invoke(Tools::TASKS, $scope)->assertForbidden();
        $invoke(Tools::QUOTE_VERSIONS, $scope)->assertForbidden();
    }
}
