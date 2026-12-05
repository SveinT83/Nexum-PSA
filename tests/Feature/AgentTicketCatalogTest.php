<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Integration\Support\AgentTicketCatalog;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Models\TicketPriority;
use App\Modules\Ticket\Models\TicketQueue;
use App\Modules\Ticket\Models\TicketStatus;
use App\Modules\Ticket\Models\TicketType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AgentTicketCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_catalog_requires_a_current_customer_ticket_and_omits_installation_wide_totals(): void
    {
        $org = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach (['ticket.manage_settings', 'ticket.view'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'kind' => 'employee', 'user_id' => $actor->id,
            'organization_id' => $org, 'environment' => 'test', 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $client = Client::factory()->create();
        $ticket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Test catalog'], $actor);
        $other = app(StoreTicket::class)->handle(['client_id' => Client::factory()->create()->id, 'subject' => 'Other customer'], $actor);
        $grant = fn ($name, $object) => DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'tool' => $name,
            'client_id' => $client->id, 'object_id' => $object]);
        $call = function ($name, $args = []) use ($headers, $client) {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/nexum.ticket_catalog.'.$name, ['arguments' => $args + ['client_id' => $client->id]], $headers);
        };
        $priority = TicketPriority::create(['name' => 'Direct fixture priority', 'slug' => 'direct-fixture-priority', 'level' => 20, 'is_active' => true]);
        $queue = TicketQueue::create(['name' => 'Direct fixture queue', 'slug' => 'direct-fixture-queue', 'is_active' => true]);
        $status = TicketStatus::create(['name' => 'Direct fixture status', 'slug' => 'direct-fixture-status', 'state' => 'open', 'is_active' => true]);
        $type = TicketType::create(['name' => 'Direct fixture type', 'slug' => 'direct-fixture-type', 'is_active' => true]);
        $ticket->update(['priority_id' => $priority->id, 'queue_id' => $queue->id, 'status_id' => $status->id, 'ticket_type_id' => $type->id]);
        foreach (array_keys(AgentTicketCatalog::definitions()) as $name) {
            $grant($name, 0);
        }
        $call('priorities')->assertOk()->assertJsonCount(0, 'items');
        $call('priority', ['ticket_id' => $ticket->id])->assertNotFound();
        $grant('nexum.tickets.get', $ticket->id);
        foreach ([['priorities', 'priority', $priority], ['queues', 'queue', $queue],
            ['statuses', 'status', $status], ['types', 'type', $type]] as [$plural, $singular, $value]) {
            $call($plural, ['q' => 'fixture', 'active' => true])->assertOk()->assertJsonCount(1, 'items')
                ->assertJsonPath('items.0.id', $value->id)->assertJsonMissingPath('items.0.tickets_count');
            $call($singular, ['ticket_id' => $ticket->id])->assertOk()->assertJsonPath('data.name', $value->name);
            $call($singular, ['ticket_id' => $other->id])->assertNotFound();
        }
        $history = function ($name, $params = []) use ($headers, $client, $ticket) {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/nexum.tickets.'.$name,
                ['arguments' => $params + ['client_id' => $client->id, 'ticket_id' => $ticket->id]], $headers);
        };
        foreach (['history', 'history_event', 'message_summaries', 'message', 'lifecycle'] as $name) {
            $grant('nexum.tickets.'.$name, $ticket->id);
        }
        $event = $ticket->events()->create(['actor_id' => $actor->id, 'type' => 'marked_read', 'message' => 'Customer note']);
        $reply = $ticket->messages()->create(['author_id' => $actor->id, 'author_type' => 'user', 'type' => 'internal_note',
            'visibility' => 'internal', 'body' => 'Current customer']);
        $foreignEvent = $other->events()->create(['actor_id' => $actor->id, 'type' => 'marked_read', 'message' => 'Other note']);
        $history('history')->assertOk()->assertJsonFragment(['message' => 'Customer note']);
        $history('history_event', ['event_id' => $event->id])->assertOk()->assertJsonPath('data.message', 'Customer note');
        $history('history_event', ['event_id' => $foreignEvent->id])->assertNotFound();
        $history('message_summaries')->assertOk()->assertJsonFragment(['id' => $reply->id])->assertJsonMissingPath('items.0.body');
        $history('message', ['message_id' => $reply->id])->assertOk()->assertJsonPath('data.body', 'Current customer');
        $ticket->update(['metadata' => ['transfer_message_cutoff' => $reply->id]]);
        $history('history_event', ['event_id' => $event->id])->assertForbidden();
        $history('message', ['message_id' => $reply->id])->assertNotFound();
        $history('message_summaries')->assertOk()->assertJsonCount(0, 'items');
        $ticket->delete();
        $history('lifecycle')->assertOk()->assertJsonPath('data.id', $ticket->id);
        $history('message_summaries')->assertNotFound();
        $actor->revokePermissionTo('ticket.view');
        $call('priority', ['ticket_id' => $ticket->id])->assertForbidden();
    }
}
