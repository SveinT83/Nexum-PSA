<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Clients\ClientUser;
use App\Models\Core\User;
use App\Modules\Commercial\Models\TimeRate;
use App\Modules\Ticket\Actions\StoreTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTicketReadbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_ticket_readback_uses_the_granted_ticket_and_returns_bounded_current_customer_data(): void
    {
        $organization = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);

        $actor = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $actor->givePermissionTo(Permission::findOrCreate('ticket.view', 'web'));
        $token = $actor->createToken('fixture ticket readback', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent',
            'X-Nexum-Expected-User' => (string) $actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $tool, array $args) => $this->postJson('/api/v1/agent-access/tools/nexum.tickets.'.$tool, ['arguments' => $args], $headers);

        $owner = User::factory()->create();
        $customer = Client::factory()->create();
        $otherCustomer = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $customer->id]);
        $otherSite = ClientSite::factory()->create(['client_id' => $otherCustomer->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id]);
        $otherContact = ClientUser::factory()->create(['client_site_id' => $otherSite->id]);
        $store = app(StoreTicket::class);
        $ticket = $store->handle(['client_id' => $customer->id, 'site_id' => $site->id, 'contact_id' => $contact->id, 'subject' => 'Granted ticket'], $owner);
        $otherTicket = $store->handle(['client_id' => $customer->id, 'subject' => 'Ungranted ticket'], $owner);
        $args = ['client_id' => $customer->id, 'ticket_id' => $ticket->id];

        foreach (['context', 'activities', 'time_rate_options'] as $tool) {
            $call($tool, $args)->assertForbidden();
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $customer->id,
                'object_id' => $ticket->id, 'tool' => 'nexum.tickets.'.$tool]);
            $call($tool, array_replace($args, ['client_id' => $otherCustomer->id]))->assertForbidden();
            $call($tool, array_replace($args, ['ticket_id' => $otherTicket->id]))->assertForbidden();
        }

        $context = $call('context', $args)->assertOk()->assertJsonPath('ticket_id', $ticket->id)->assertJsonPath('ticket_key', $ticket->ticket_key)
            ->assertJsonPath('client_id', $customer->id)->assertJsonPath('work_context_id', $ticket->work_context_id)
            ->assertJsonPath('site_id', $site->id)->assertJsonPath('contact_id', $contact->id)->json('native_actions');
        $this->assertNotEmpty($context);
        $this->assertSame($context, array_filter($context, 'is_bool'));

        $event = $ticket->events()->create(['type' => 'fixture', 'actor_id' => $owner->id, 'message' => 'private event payload', 'metadata' => ['fixture' => 'private']]);
        $page = $call('activities', $args + ['after' => $event->id - 1, 'limit' => 1])->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $event->id)->assertJsonPath('items.0.type', 'fixture');
        $page->assertJsonMissingPath('items.0.message')->assertJsonMissingPath('items.0.metadata');

        $first = TimeRate::query()->create(['name' => '000 fixture A', 'slug' => 'mcp-fixture-a', 'code' => 'MCP_FIX_A', 'unit' => 'hour', 'amount_ex_vat' => 110, 'applies_without_contract' => true]);
        $second = TimeRate::query()->create(['name' => '001 fixture B', 'slug' => 'mcp-fixture-b', 'code' => 'MCP_FIX_B', 'unit' => 'hour', 'amount_ex_vat' => 120, 'applies_without_contract' => true]);
        $rate = $call('time_rate_options', $args + ['limit' => 1])->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('next_offset', 1);
        $rate->assertJsonPath('items.0.key', 'global:'.$first->id)->assertJsonMissingPath('items.0.rate_amount_ex_vat');
        $call('time_rate_options', $args + ['limit' => 1, 'offset' => $rate->json('next_offset')])->assertOk()->assertJsonPath('items.0.key', 'global:'.$second->id);

        DB::table('tickets')->where('id', $ticket->id)->update(['site_id' => $otherSite->id, 'contact_id' => $otherContact->id]);
        $call('context', $args)->assertOk()->assertJsonPath('site_id', null)->assertJsonPath('contact_id', null)->assertJsonPath('native_actions', []);
        $ticket->update(['metadata' => ['transfer_message_cutoff' => 0]]);
        $call('activities', $args)->assertForbidden();
    }
}
