<?php

namespace App\Modules\Ticket\Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Clients\ClientUser;
use App\Models\Core\User;
use App\Models\Tech\Work\Assets\Asset;
use App\Modules\Contact\Models\Contact;
use App\Modules\Ticket\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ContextualTicketCreationTest extends TestCase
{
    use RefreshDatabase;

    protected User $tech;
    protected Client $client;
    protected ClientSite $site;
    protected Contact $person;
    protected ClientUser $bridge;
    protected Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();
        Role::create(['name' => 'Tech']);
        $this->tech = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $this->tech->assignRole('Tech');
        $this->tech->givePermissionTo(['client.view', 'asset.view', 'contact.view', 'ticket.create', 'ticket.view']);
        $this->actingAs($this->tech);
        $this->client = Client::factory()->create();
        $this->site = ClientSite::factory()->create(['client_id' => $this->client->id]);
        $this->person = Contact::create(['display_name' => 'Support Contact', 'type' => 'person', 'status' => 'active']);
        ClientUser::factory()->create(); // A canonical ID must never be interpreted as a bridge ID.
        $this->bridge = $this->linkPerson($this->site);
        $this->asset = Asset::create([
            'name' => 'Support Laptop', 'type' => 'laptop', 'client_id' => $this->client->id,
            'site_id' => $this->site->id, 'user_id' => $this->bridge->id,
        ]);
    }

    private function linkPerson(ClientSite $site): ClientUser
    {
        $this->person->relations()->create([
            'related_type' => $site->getMorphClass(), 'related_id' => $site->id, 'relation_type' => 'contact',
        ]);

        return ClientUser::factory()->create([
            'client_site_id' => $site->id, 'contact_id' => $this->person->id,
        ]);
    }

    public function test_each_source_opens_the_expected_context_and_returns_to_its_source(): void
    {
        $entries = [
            ['client', 'tech.clients.show', ['client' => $this->client], ['client_id' => $this->client->id]],
            ['tickets', 'tech.clients.show', ['client' => $this->client, 'tab' => 'tickets'], ['client_id' => $this->client->id]],
            ['contact', 'tech.contacts.show', [$this->person], ['source_contact_id' => $this->person->id]],
            ['contacts', 'tech.clients.show', ['client' => $this->client, 'tab' => 'contacts'], ['client_id' => $this->client->id, 'source_contact_id' => $this->person->id]],
            ['asset', 'tech.assets.show', ['asset' => $this->asset, 'tab' => 'summary'], ['asset_id' => $this->asset->id, 'tab' => 'summary']],
            ['assets', 'tech.clients.show', ['client' => $this->client, 'tab' => 'assets'], ['client_id' => $this->client->id, 'asset_id' => $this->asset->id]],
        ];
        foreach ($entries as [$from, $route, $source, $parameters]) {
            $url = route('tech.tickets.create', ['from' => $from] + $parameters);
            $back = route($route, $source);
            $this->get($back)->assertOk()->assertSee($url);
            $response = $this->get($url)->assertOk()->assertSee($back)
                ->assertViewHas('selectedClient', fn ($client) => $client->is($this->client));
            $origin = $response->viewData('origin');
            $this->assertSame($back, $origin->returnUrl);
            $this->assertEquals(in_array($from, ['contact', 'contacts']) ? $this->bridge->id : null, $origin->contactId);
            $this->assertEquals(in_array($from, ['asset', 'assets']) ? $this->asset->id : null, $origin->asset?->id);
            $this->assertEquals(in_array($from, ['client', 'tickets']) ? null : $this->site->id, $origin->siteId);
            $this->assertEquals($origin->asset ? $this->bridge->id : null, $origin->suggestion?->id);
        }
    }

    public function test_ambiguous_contact_requires_current_ownership_and_missing_link_is_explained(): void
    {
        $otherSite = ClientSite::factory()->create();
        $other = $this->linkPerson($otherSite);
        $base = ['from' => 'contact', 'source_contact_id' => $this->person->id];
        $this->get(route('tech.tickets.create', $base))->assertOk()->assertSee($this->client->name)
            ->assertSee($otherSite->client->name)->assertDontSee('name="subject"', false);
        $this->get(route('tech.tickets.create', $base + ['contact_id' => $other->id]))->assertOk()
            ->assertViewHas('selectedContact', fn ($contact) => $contact->is($other));
        $this->get(route('tech.tickets.create', [
            'from' => 'contacts', 'source_contact_id' => $this->person->id,
            'client_id' => $this->client->id, 'contact_id' => $other->id,
        ]))->assertNotFound();
        $this->person->relations()->delete();
        $this->get(route('tech.tickets.create', $base))->assertOk()->assertSee('no active ticket contact link')
            ->assertViewHas('selectedContact', null)->assertViewHas('selectedClient', null);
    }

    public function test_asset_suggestion_is_optional_and_internal_assets_remain_internal(): void
    {
        foreach ([null, $this->bridge->id] as $contactId) {
            $fields = ['subject' => 'Asset issue', 'client_id' => $this->client->id, 'site_id' => $this->site->id,
                'asset_id' => $this->asset->id, 'contact_id' => $contactId];
            $this->post(route('tech.tickets.store'), $fields + ['customer_portal_visibility' => 'unpublished'])
                ->assertSessionHasNoErrors()->assertRedirect();
            $ticket = Ticket::latest('id')->firstOrFail();
            $this->assertDatabaseHas('tickets', ['id' => $ticket->id] + $fields);
        }
        $internal = Asset::create(['name' => 'Internal router', 'type' => 'other']);
        $this->get(route('tech.tickets.create', ['from' => 'asset', 'asset_id' => $internal->id]))
            ->assertOk()->assertViewHas('selectedClient', null)->assertViewHas('selectedAssetId', $internal->id)
            ->assertDontSee('id="use_asset_contact"', false);
        $this->post(route('tech.tickets.store'), ['subject' => 'Internal', 'asset_id' => $internal->id])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('tickets', ['subject' => 'Internal', 'asset_id' => $internal->id, 'client_id' => null]);
        $this->person->relations()->delete();
        $this->get(route('tech.tickets.create', ['from' => 'asset', 'asset_id' => $this->asset->id]))
            ->assertOk()->assertDontSee('id="use_asset_contact"', false);
        $this->post(route('tech.tickets.store'), $fields)->assertSessionHasErrors('contact_id');
        $this->asset->update(['user_id' => ClientUser::factory()->create()->id]);
        $this->get(route('tech.tickets.create', ['from' => 'asset', 'asset_id' => $this->asset->id]))
            ->assertOk()->assertDontSee('id="use_asset_contact"', false);
    }

    public function test_retry_restores_submitted_context_and_cross_client_combinations_fail(): void
    {
        $other = ClientSite::factory()->create();
        $url = route('tech.tickets.create', ['from' => 'asset', 'asset_id' => $this->asset->id]);
        $this->from($url)->post(route('tech.tickets.store'), ['client_id' => $other->client_id,
            'site_id' => $other->id, 'description' => 'Still here'])->assertSessionHasErrors('subject');
        $this->get($url)->assertOk()->assertSee('Still here')->assertViewHas('selectedAssetId', null)
            ->assertViewHas('selectedClient', fn ($client) => $client->id === $other->client_id)
            ->assertViewHas('selectedSite', fn ($site) => $site->is($other));
        $this->post(route('tech.tickets.store'), ['subject' => 'Wrong site', 'site_id' => $other->id,
            'client_id' => $this->client->id])->assertSessionHasErrors('site_id');
        $this->get(route('tech.tickets.create', ['from' => 'assets', 'client_id' => $other->client_id,
            'asset_id' => $this->asset->id]))->assertNotFound();
        $this->post(route('tech.tickets.store'), ['subject' => 'Wrong asset', 'client_id' => $other->client_id,
            'asset_id' => $this->asset->id])->assertSessionHasErrors('asset_id');
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_create_and_read_permissions_apply_to_links_form_and_dynamic_context(): void
    {
        $url = route('tech.tickets.create', ['from' => 'client', 'client_id' => $this->client->id]);
        $context = route('tech.tickets.create.context', ['client_id' => $this->client->id]);
        Ticket::factory()->create(['client_id' => $this->client->id, 'subject' => 'Restricted ticket']);
        $this->tech->revokePermissionTo('ticket.view');
        $this->get($url)->assertOk()->assertDontSee('Restricted ticket')->assertDontSee('id="open_client_tickets"', false);
        $this->getJson($context)->assertOk()->assertJsonCount(0, 'openTickets');
        $this->tech->revokePermissionTo('ticket.create');
        $this->get(route('tech.clients.show', $this->client))->assertOk()->assertDontSee($url);
        $this->get($url)->assertForbidden();
        $this->getJson($context)->assertForbidden();
        $this->post(route('tech.tickets.store'), ['subject' => 'Forbidden'])->assertForbidden();
    }
}
