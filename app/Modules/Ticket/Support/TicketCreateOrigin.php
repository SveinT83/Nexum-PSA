<?php

namespace App\Modules\Ticket\Support;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Clients\ClientUser;
use App\Models\Tech\Work\Assets\Asset;
use App\Modules\Contact\Models\Contact;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Resolve trusted defaults and a local return route from a technician's entry point. */
class TicketCreateOrigin
{
    public ?int $clientId = null;
    public ?int $siteId = null;
    public ?int $contactId = null;
    public ?Asset $asset = null;
    public ?ClientUser $suggestion = null;
    public ?string $notice = null;
    public ?Collection $choices = null;
    public string $returnUrl;

    public static function fromRequest(Request $request): self
    {
        $origin = new self;
        $origin->returnUrl = route('tech.tickets.index');
        $from = $request->query('from');
        $clientId = $request->integer('client_id') ?: null;

        if ($from === null) {
            $origin->clientId = $clientId;
            $origin->siteId = $request->integer('site_id') ?: null;
            $origin->contactId = $request->integer('contact_id') ?: null;

            return $origin;
        }

        $tabs = ['client' => null, 'tickets' => 'tickets', 'contacts' => 'contacts', 'assets' => 'assets'];
        abort_unless(is_string($from), 404);
        if (array_key_exists($from, $tabs)) {
            abort_unless($request->user()->can('client.view'), 403);
            $client = Client::where('active', true)->findOrFail($clientId);
            $origin->clientId = $client->id;
            $origin->returnUrl = route('tech.clients.show', ['client' => $client, 'tab' => $tabs[$from]]);
        }

        if ($from === 'contact' || $from === 'contacts') {
            abort_unless($request->user()->can('contact.view'), 403);
            $contact = Contact::findOrFail($request->integer('source_contact_id'));
            if ($from === 'contact') {
                $origin->returnUrl = route('tech.contacts.show', $contact);
            }
            $origin->resolveContact($contact, $request->integer('contact_id') ?: null);
        } elseif ($from === 'asset' || $from === 'assets') {
            if ($from === 'asset') {
                abort_unless($request->user()->can('asset.view'), 403);
            }
            $asset = Asset::with(['client', 'site', 'user.site', 'user.contact'])->findOrFail($request->integer('asset_id'));
            abort_if($asset->client_id && ! $asset->client?->active, 404);
            abort_if($asset->site_id && (int) $asset->site?->client_id !== (int) $asset->client_id, 404);
            abort_if($from === 'assets' && (int) $asset->client_id !== $origin->clientId, 404);
            if ($from === 'asset') {
                $tab = $request->query('tab');
                $origin->returnUrl = route('tech.assets.show', [
                    'asset' => $asset, 'tab' => in_array($tab, ['summary', 'outage', 'checks'], true) ? $tab : null,
                ]);
            }
            $origin->asset = $asset;
            $origin->clientId = $asset->client_id;
            $origin->siteId = $asset->site_id;
            $person = $asset->user;
            if ($asset->client_id && $person?->active && (int) $person->site?->client_id === (int) $asset->client_id
                && (! $asset->site_id || (int) $person->client_site_id === (int) $asset->site_id)
                && self::isCurrentContactLink($person)) {
                $origin->suggestion = $person;
            }
        } else {
            abort_unless(in_array($from, ['client', 'tickets'], true), 404);
        }

        return $origin;
    }

    /** Legacy client users remain valid; a canonical identity must still own the selected link. */
    public static function isCurrentContactLink(ClientUser $bridge): bool
    {
        if (! $bridge->contact_id) {
            return true;
        }

        $contact = $bridge->contact;

        return $contact?->status === 'active' && self::matchesOwnership($bridge, self::ownership($contact));
    }

    private static function ownership(Contact $contact): array
    {
        $clientType = (new Client)->getMorphClass();
        $siteType = (new ClientSite)->getMorphClass();
        $relations = $contact->relations()->whereIn('related_type', [$clientType, $siteType])->get();
        $siteIds = $relations->where('related_type', $siteType)->pluck('related_id');

        return [
            'clients' => $relations->where('related_type', $clientType)->pluck('related_id'),
            'sites' => ClientSite::whereKey($siteIds->all())->pluck('client_id', 'id'),
        ];
    }

    private static function matchesOwnership(ClientUser $bridge, array $relations): bool
    {
        $clientId = $bridge->site?->client_id;
        if (! $clientId) {
            return false;
        }

        // Explicit site relationships take precedence over a client-wide relationship.
        if ($relations['sites']->contains($clientId)) {
            return $relations['sites']->has($bridge->client_site_id);
        }

        return $relations['clients']->contains($clientId);
    }

    private function resolveContact(Contact $contact, ?int $chosenId): void
    {
        $relations = self::ownership($contact);
        $allowedClients = $relations['clients']->merge($relations['sites']->values())->unique();
        abort_if($this->clientId && ! $allowedClients->contains($this->clientId), 404);
        $eligible = $contact->clientUsers()->with('site.client')->where('active', true)->get()
            ->filter(fn (ClientUser $bridge) => $contact->status === 'active' && $bridge->site?->client?->active
                && (! $this->clientId || (int) $bridge->site->client_id === $this->clientId)
                && self::matchesOwnership($bridge, $relations))
            ->values();

        if ($chosenId || $eligible->count() === 1) {
            $bridge = $chosenId ? $eligible->firstWhere('id', $chosenId) : $eligible->first();
            abort_unless($bridge, 404);
            $this->clientId = $bridge->site->client_id;
            $this->siteId = $bridge->client_site_id;
            $this->contactId = $bridge->id;
        } elseif ($eligible->isNotEmpty()) {
            $this->choices = $eligible;
        } else {
            if (! $this->clientId && $allowedClients->count() === 1) {
                $this->clientId = Client::where('active', true)->whereKey($allowedClients->first())->value('id');
            }
            $this->notice = 'This contact has no active ticket contact link for this context. Review the client before continuing without the contact.';
        }
    }
}
