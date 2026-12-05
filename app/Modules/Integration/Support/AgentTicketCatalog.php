<?php

namespace App\Modules\Integration\Support;

use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketPriority;
use App\Modules\Ticket\Models\TicketQueue;
use App\Modules\Ticket\Models\TicketStatus;
use App\Modules\Ticket\Models\TicketType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use stdClass;

final class AgentTicketCatalog
{
    private const CATALOGS = [
        'queues' => ['queue', 'queue_id', TicketQueue::class, ['is_default']],
        'types' => ['type', 'ticket_type_id', TicketType::class, ['is_system', 'is_deletable']],
        'statuses' => ['status', 'status_id', TicketStatus::class, ['state', 'is_closed', 'is_default']],
        'priorities' => ['priority', 'priority_id', TicketPriority::class, ['level', 'is_default']],
    ];

    public static function definitions(): array
    {
        $base = ['permission' => 'ticket.manage_settings', 'pack' => 'ticket_catalog_reads', 'principal_kinds' => ['employee']];
        $tools = [];
        foreach (self::CATALOGS as $plural => [$single]) {
            $tools['nexum.ticket_catalog.'.$plural] = $base + [
                'description' => 'Find '.$plural.' currently used on customer tickets this employee is granted permission to read.',
                'fields' => ['client_id' => 'id', 'q' => 'query?', 'active' => 'boolean?', 'after' => 'cursor?', 'limit' => 'limit?'],
            ];
            $tools['nexum.ticket_catalog.'.$single] = $base + [
                'description' => 'Read the '.$single.' currently assigned to one granted customer ticket.',
                'fields' => ['client_id' => 'id', 'ticket_id' => 'id'],
            ];
        }

        return $tools;
    }

    public static function nativeOperations(): array
    {
        $mappings = [];
        foreach (self::CATALOGS as $plural => [$single]) {
            $base = '/api/v1/ticket-'.$plural;
            $mapping = ['method' => 'GET', 'parity' => ['status' => 'partial',
                'evidence' => 'Returns operational catalog fields only from references used by customer tickets visible to this caller.']];
            $mappings['nexum.ticket_catalog.'.$plural] = $mapping + ['path' => $base];
            $mappings['nexum.ticket_catalog.'.$single] = $mapping + ['path' => $base.'/{'.$single.'}'];
        }

        return $mappings;
    }

    public static function read(string $name, array $args, Request $request, stdClass $principal): array
    {
        app(DomainApiAuthorization::class)->authorize($request, 'ticket.view');
        $client = (int) $args['client_id'];
        $kind = substr($name, strlen('nexum.ticket_catalog.'));
        $tickets = Ticket::query()->where('client_id', $client)
            ->whereHas('workContext', fn (Builder $context) => $context->where('type', 'client')->where('client_id', $client));
        $grants = AgentAccessIdentity::grants($principal)->where('tool', 'nexum.tickets.get')->where('client_id', $client);
        if (! (clone $grants)->where('object_id', 0)->exists()) {
            $tickets->whereIn('id', $grants->select('object_id'));
        }
        foreach (self::CATALOGS as $plural => [$singular, $column, $model, $extra]) {
            if ($kind !== $plural && $kind !== $singular) {
                continue;
            }
            $fields = ['id', 'name', 'slug', 'is_active', 'sort_order', ...$extra];
            $query = $model::query();
            if ($kind === $singular) {
                $ticket = $tickets->findOrFail($args['ticket_id']);

                return ['data' => $query->findOrFail($ticket->getAttribute($column))->only($fields)];
            }
            $query->whereIn('id', $tickets->select($column));
            if (array_key_exists('active', $args)) {
                $query->where('is_active', $args['active']);
            }

            return AgentRecordPage::read($query, ['name', 'slug'], $args, fn ($row) => $row->only($fields));
        }
        abort(404);
    }
}
