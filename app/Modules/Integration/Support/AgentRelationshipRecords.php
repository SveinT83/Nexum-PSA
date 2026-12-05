<?php

namespace App\Modules\Integration\Support;

use App\Models\Core\User;
use App\Models\Knowledge\Article;
use App\Modules\Documentation\Models\Documentation;
use App\Modules\Relationship\Models\NexumRelationship;
use App\Modules\Relationship\Models\NexumSyncEvent;
use App\Modules\Relationship\Models\NexumSyncLink;
use App\Modules\Relationship\Support\RelationshipApiAccess;
use App\Modules\Relationship\Support\RelationshipCapability;
use App\Modules\Relationship\Support\RelationshipDirection;
use App\Modules\Relationship\Support\RelationshipStatus;
use App\Modules\Relationship\Support\RelationshipType;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use stdClass;

final class AgentRelationshipRecords
{
    public const PACKAGE = 'relationship_records';

    public const INDEX = 'nexum.relationships.list';

    public const DETAIL = 'nexum.relationships.get';

    public const CONTEXT = 'nexum.relationships.context';

    public const HEALTH = 'nexum.relationships.health';

    public const LINKS = 'nexum.relationships.sync_links';

    public const LINK = 'nexum.relationships.sync_link';

    public const EVENTS = 'nexum.relationships.sync_events';

    public const EVENT = 'nexum.relationships.sync_event';

    public const DOCUMENTS = 'nexum.relationships.eligible_documentations';

    public const ARTICLES = 'nexum.relationships.eligible_knowledge';

    private const VIEW = 'relationships.view';

    private const MANAGE = 'relationships.manage';

    private const SYNC = 'relationships.sync';

    private const SCOPE = ['client_id' => 'id', 'relationship_id' => 'id'];

    private const SOURCES = [
        'ticket' => ['class' => Ticket::class, 'permission' => 'ticket.view', 'tool' => 'nexum.tickets.get'],
        'documentation' => ['class' => Documentation::class, 'permission' => 'documentation.view', 'tool' => AgentDocumentationRecords::GET],
        'knowledge' => ['class' => Article::class, 'permission' => 'knowledge.view', 'tool' => AgentKnowledgeArticles::ARTICLE],
    ];

    public static function definitions(): array
    {
        $staff = ['pack' => self::PACKAGE, 'principal_kinds' => ['employee']];
        $view = $staff + ['permission' => self::VIEW];
        $sync = $staff + ['permission' => self::SYNC];
        $page = ['after' => 'cursor?', 'limit' => 'limit?'];

        return [
            self::INDEX => $view + ['fields' => ['client_id' => 'id'] + $page,
                'description' => 'List the granted provider relationships for a single customer.'],
            self::DETAIL => $view + ['fields' => self::SCOPE,
                'description' => 'Read state and supported synchronization capabilities of a granted customer relationship.'],
            self::CONTEXT => $staff + ['permission' => self::MANAGE, 'fields' => self::SCOPE,
                'description' => 'Read fixed relationship options and current state of a granted customer relationship.'],
            self::HEALTH => $view + ['fields' => self::SCOPE,
                'description' => 'Read counts and the latest time for visible synchronization records within a granted customer relationship.'],
            self::LINKS => $view + ['fields' => self::SCOPE + $page,
                'description' => 'Page synchronization links for already granted source tickets, documents and articles in this customer relationship.'],
            self::LINK => $view + ['fields' => self::SCOPE + ['sync_link_id' => 'id'],
                'description' => 'Read synchronization status of one link with a currently granted customer source.'],
            self::EVENTS => $view + ['fields' => self::SCOPE + $page,
                'description' => 'Page the recorded type, outcome and time of synchronization events tied to granted customer sources.'],
            self::EVENT => $view + ['fields' => self::SCOPE + ['sync_event_id' => 'id'],
                'description' => 'Read one synchronization event within a granted customer relationship and source.'],
            self::DOCUMENTS => $sync + ['fields' => self::SCOPE + $page,
                'description' => 'List documents with current customer access that are eligible for this granted relationship.'],
            self::ARTICLES => $sync + ['fields' => self::SCOPE + $page,
                'description' => 'List published customer knowledge articles with current access that are eligible for this granted relationship.'],
        ];
    }

    public static function nativeOperations(): array
    {
        $collection = '/api/v1/relationships';
        $row = $collection.'/{relationship}';
        $routes = [
            self::INDEX => [$collection, 'Customer provider relationships with individual read grants and a safe projection.'],
            self::DETAIL => [$row, 'Current relationship state and capability flags for this customer and object.'],
            self::CONTEXT => [$row.'/context', 'Current relationship state and typed native options within the customer grant.'],
            self::HEALTH => [$row.'/health', 'Counts and latest time only across individually readable customer links and events.'],
            self::LINKS => [$row.'/sync-links', 'Pages links after checking independent native source authorization, current ownership and the source grant.'],
            self::LINK => [$row.'/sync-links/{link}', 'One approved relationship link with a separately readable customer source.'],
            self::EVENTS => [$row.'/sync-events', 'Pages events tied to currently readable links and matching local source records.'],
            self::EVENT => [$row.'/sync-events/{event}', 'One relationship event tied to a verified customer link and source.'],
            self::DOCUMENTS => [$row.'/eligible-documentations', 'Customer documents matching native scope plus current document and site grants.'],
            self::ARTICLES => [$row.'/eligible-knowledge', 'Published customer articles matching native scope plus current article grants.'],
        ];

        return array_map(static fn (array $route): array => ['method' => 'GET', 'path' => $route[0],
            'parity' => ['status' => 'partial', 'evidence' => $route[1]]], $routes);
    }

    public static function visible(stdClass $principal, string $tool): bool
    {
        $grants = AgentAccessIdentity::grants($principal)->where('tool', $tool);
        if ($tool === self::INDEX) {
            return $grants->where('object_id', 0)->whereIn('client_id', AgentAccessIdentity::grants($principal)
                ->select('client_id')->where('tool', self::DETAIL)->where('object_id', '>', 0))->exists();
        }

        return $grants->where('object_id', '>', 0)->exists();
    }

    public static function validateGrant(string $tool, int $client, int $id, User $actor): void
    {
        abort_unless($actor->isActive() && ! $actor->isSystemActor(), 403);
        RelationshipApiAccess::permit($actor, self::definitions()[$tool]['permission']);
        self::relationships($client)->findOrFail($id);
    }

    public static function read(string $tool, array $args, User $actor, stdClass $principal): array
    {
        $native = RelationshipApiAccess::actor();
        abort_unless((int) $actor->id === (int) $native->id, 403);
        RelationshipApiAccess::permit($native, self::definitions()[$tool]['permission']);
        $client = (int) $args['client_id'];
        $relationships = self::relationships($client);
        if ($tool === self::INDEX) {
            $relationships->whereIn('id', self::objectGrants($principal, $client, self::DETAIL)->where('object_id', '>', 0));

            return AgentRecordPage::read($relationships, [], $args, self::relationship(...));
        }

        $id = (int) $args['relationship_id'];
        abort_unless(self::objectGrants($principal, $client, $tool)->where('object_id', $id)->exists(), 403);
        $relationship = $relationships->findOrFail($id);
        $links = $relationship->syncLinks()->getQuery();
        $events = $relationship->syncEvents()->getQuery();
        if (in_array($tool, [self::LINKS, self::LINK, self::HEALTH], true)) {
            self::scopedLinks($links, $client, $native, $principal);
        }
        if (in_array($tool, [self::EVENTS, self::EVENT, self::HEALTH], true)) {
            self::scopeEvents($events, $relationship, $client, $native, $principal);
        }

        return match ($tool) {
            self::DETAIL => ['data' => self::relationship($relationship)],
            self::CONTEXT => ['data' => ['relationship' => self::relationship($relationship),
                'direction' => RelationshipDirection::WE_ARE_PROVIDER, 'type' => RelationshipType::CUSTOMER_PROVIDER,
                'statuses' => RelationshipStatus::values(), 'capabilities' => RelationshipCapability::values()]],
            self::HEALTH => ['data' => self::health($links, $events)],
            self::LINKS => AgentRecordPage::read($links, [], $args, self::link(...)),
            self::LINK => ['data' => self::link($links->findOrFail($args['sync_link_id']))],
            self::EVENTS => AgentRecordPage::read($events, [], $args, self::event(...)),
            self::EVENT => ['data' => self::event($events->findOrFail($args['sync_event_id']))],
            self::DOCUMENTS => self::eligible('documentation', $client, $native, $principal, $args),
            self::ARTICLES => self::eligible('knowledge', $client, $native, $principal, $args),
        };
    }

    private static function relationships(int $client): Builder
    {
        return NexumRelationship::query()->where('client_id', $client)->whereNull('vendor_id')
            ->where('direction', RelationshipDirection::WE_ARE_PROVIDER)->where('relationship_type', RelationshipType::CUSTOMER_PROVIDER);
    }

    private static function objectGrants(stdClass $principal, int $client, string $tool): \Illuminate\Database\Query\Builder
    {
        return AgentAccessIdentity::grants($principal)->select('object_id')->where('tool', $tool)->where('client_id', $client);
    }

    private static function sources(string $domain, int $client, User $actor, stdClass $principal): Builder
    {
        $source = self::SOURCES[$domain];
        $rows = match ($domain) {
            'ticket' => Ticket::query()->where('client_id', $client)
                ->whereHas('workContext', fn (Builder $work) => $work->clientContext()->where('client_id', $client))
                ->whereJsonDoesntContainKey('metadata->transfer_message_cutoff'),
            'documentation' => AgentDocumentationRecords::documents($client),
            'knowledge' => AgentKnowledgeArticles::articles($client)->where('status', 'published'),
        };
        if (! $actor->checkPermissionTo($source['permission'], 'web')) {
            return $rows->whereRaw('1 = 0');
        }
        $grants = self::objectGrants($principal, $client, $source['tool']);
        $rows->where(fn (Builder $row) => $row->whereIn($rows->getModel()->qualifyColumn('id'), clone $grants)
            ->orWhereExists($grants->where('object_id', 0)));
        if ($domain === 'documentation') {
            $rows->where(function (Builder $documents) use ($client, $actor, $principal): void {
                $documents->whereNull('site_id');
                if ($actor->checkPermissionTo('client.view', 'web')) {
                    $sites = self::objectGrants($principal, $client, 'nexum.sites.get');
                    $documents->orWhereIn('site_id', clone $sites)->orWhereExists($sites->where('object_id', 0));
                }
            });
        }

        return $rows;
    }

    private static function scopedLinks(Builder $links, int $client, User $actor, stdClass $principal): Builder
    {
        return $links->where(function (Builder $match) use ($client, $actor, $principal): void {
            foreach (self::SOURCES as $domain => $source) {
                $rows = self::sources($domain, $client, $actor, $principal);

                $match->orWhere(fn (Builder $link) => $link->where('domain', $domain)->where('local_type', $source['class'])
                    ->whereIn('local_id', $rows->select($rows->getModel()->qualifyColumn('id'))));
            }
        });
    }

    private static function scopeEvents(Builder $events, NexumRelationship $relationship, int $client, User $actor, stdClass $principal): void
    {
        $events->whereHas('syncLink', fn (Builder $link) => self::scopedLinks($link, $client, $actor, $principal)
            ->whereColumn('nexum_sync_links.relationship_id', 'nexum_sync_events.relationship_id')
            ->where(fn (Builder $record) => $record
                ->where(fn (Builder $same) => $same->whereColumn('nexum_sync_links.local_type', 'nexum_sync_events.local_type')
                    ->whereColumn('nexum_sync_links.local_id', 'nexum_sync_events.local_id'))
                ->orWhere(fn (Builder $ticket) => $ticket->where('nexum_sync_links.local_type', Ticket::class)
                    ->where('nexum_sync_events.local_type', TicketMessage::class)
                    ->whereExists(TicketMessage::query()->selectRaw('1')
                        ->whereColumn('ticket_messages.id', 'nexum_sync_events.local_id')
                        ->whereColumn('ticket_messages.ticket_id', 'nexum_sync_links.local_id')
                        ->where('ticket_messages.metadata->external_source', $relationship->syncSource())
                        ->where('ticket_messages.visibility', 'public'))))
            ->where(fn (Builder $kind) => $kind
                ->where(fn (Builder $ticket) => $ticket->where('nexum_sync_links.domain', 'ticket')
                    ->whereIn('nexum_sync_events.capability', [RelationshipCapability::TICKET_SYNC,
                        RelationshipCapability::STATUS_SYNC, RelationshipCapability::ATTACHMENT_SYNC]))
                ->orWhere(fn (Builder $document) => $document->where('nexum_sync_links.domain', 'documentation')
                    ->where('nexum_sync_events.capability', RelationshipCapability::DOCUMENTATION_SYNC))
                ->orWhere(fn (Builder $knowledge) => $knowledge->where('nexum_sync_links.domain', 'knowledge')
                    ->where('nexum_sync_events.capability', RelationshipCapability::KNOWLEDGE_SYNC))));
    }

    private static function eligible(string $domain, int $client, User $actor, stdClass $principal, array $args): array
    {
        RelationshipApiAccess::permit($actor, self::SOURCES[$domain]['permission']);

        return AgentRecordPage::read(self::sources($domain, $client, $actor, $principal), [], $args,
            fn (Model $row) => $row->only(['id', 'title']));
    }

    private static function relationship(NexumRelationship $row): array
    {
        $capabilities = [];
        foreach (RelationshipCapability::values() as $capability) {
            $capabilities[$capability] = $row->supports($capability);
        }

        return $row->only(['id', 'name', 'status', 'direction', 'relationship_type']) + ['capabilities' => $capabilities];
    }

    private static function health(Builder $links, Builder $events): array
    {
        $latest = (clone $events)->orderByDesc('occurred_at')->first(['occurred_at']);

        return ['sync_link_count' => $links->count(), 'sync_event_count' => $events->count(),
            'latest_visible_event_at' => $latest?->occurred_at?->toISOString()];
    }

    private static function link(NexumSyncLink $row): array
    {
        return $row->only(['id', 'relationship_id', 'domain', 'local_id', 'direction', 'sync_status', 'conflict_status'])
            + ['last_synced_at' => $row->last_synced_at?->toISOString()];
    }

    private static function event(NexumSyncEvent $row): array
    {
        return $row->only(['id', 'relationship_id', 'sync_link_id', 'direction', 'capability', 'event_type', 'outcome'])
            + ['occurred_at' => $row->occurred_at?->toISOString()];
    }
}
