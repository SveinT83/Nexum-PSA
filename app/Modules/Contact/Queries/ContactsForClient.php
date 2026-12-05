<?php

namespace App\Modules\Contact\Queries;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Modules\Contact\Models\Contact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class ContactsForClient
{
    public function query(Client $client): Builder
    {
        return Contact::query()->whereHas('relations', function (Builder $relations) use ($client): void {
            $relations->where(function (Builder $owner) use ($client): void {
                $owner->where('related_type', $client->getMorphClass())->where('related_id', $client->id);
            })->orWhere(function (Builder $owner) use ($client): void {
                $owner->where('related_type', (new ClientSite)->getMorphClass())
                    ->whereIn('related_id', $client->sites()->select('id'));
            });
        });
    }

    /**
     * Return the canonical Contact records related to one Client.
     *
     * Compatibility client_users rows are loaded only to provide fallback
     * presentation metadata. They are not used to decide visible ownership.
     */
    public function handle(Client $client): Collection
    {
        $clientType = $client->getMorphClass();
        $siteType = (new ClientSite)->getMorphClass();

        return $this->query($client)
            ->with([
                'emails',
                'phones',
                'relations.related',
                'clientUsers.site',
            ])
            ->orderBy('display_name')
            ->get()
            ->each(function (Contact $contact) use ($client, $clientType, $siteType): void {
                $clientRelation = $contact->relations->first(
                    fn ($relation): bool => $relation->related_type === $clientType
                        && (int) $relation->related_id === (int) $client->id
                );
                $siteRelation = $contact->relations->first(
                    fn ($relation): bool => $relation->related_type === $siteType
                        && $relation->related instanceof ClientSite
                        && (int) $relation->related->client_id === (int) $client->id
                );
                $bridge = $contact->clientUsers->first(
                    fn ($clientUser): bool => (int) $clientUser->site?->client_id === (int) $client->id
                );

                $isDefaultForClient = $contact->clientUsers->contains(
                    fn ($clientUser): bool => (int) $clientUser->site?->client_id === (int) $client->id
                        && (bool) $clientUser->is_default_for_client
                );
                $contact->setRelation('contextSite', $siteRelation?->related ?: $bridge?->site);
                $contact->setAttribute(
                    'client_context_role',
                    $clientRelation?->relation_type ?: $siteRelation?->relation_type ?: $bridge?->role
                );
                $contact->setAttribute(
                    'is_primary_for_client',
                    $isDefaultForClient
                );
            });
    }
}
