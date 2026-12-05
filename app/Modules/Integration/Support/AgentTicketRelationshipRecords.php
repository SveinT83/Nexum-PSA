<?php

namespace App\Modules\Integration\Support;

use App\Modules\Relationship\Models\NexumRelationship;
use App\Modules\Relationship\Models\NexumSyncLink;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketEvent;
use Illuminate\Http\Request;

final class AgentTicketRelationshipRecords
{
    public static function definitions(): array
    {
        $base = ['permission' => 'ticket.view', 'pack' => 'service'];
        $ticket = ['client_id' => 'id', 'ticket_id' => 'id'];
        $page = $ticket + ['after' => 'cursor?', 'limit' => 'limit?'];

        return [
            'nexum.tickets.relationship_targets' => ['permission' => 'relationships.escalate', 'pack' => 'service',
                'description' => 'List active ticket destinations linked to the customer of this granted ticket. Requires separate ticket view permission.', 'fields' => $page],
            'nexum.tickets.relationship_escalations' => $base + [
                'description' => 'List outbound escalation receipt metadata for a granted ticket. Use next_after as after for the next page.', 'fields' => $page],
            'nexum.tickets.relationship_escalation' => $base + [
                'description' => 'Read the current status and safe reason of one outbound escalation receipt belonging to a granted ticket.',
                'fields' => $ticket + ['escalation_id' => 'id']],
            'nexum.tickets.relationship_links' => $base + [
                'description' => 'List synchronization status for relationship links on a granted ticket. Use next_after as after for the next page.', 'fields' => $page],
        ];
    }

    public static function nativeOperations(): array
    {
        return [
            'nexum.tickets.relationship_targets' => ['method' => 'GET', 'path' => '/api/v1/tickets/{ticket}/relationship-targets'],
            'nexum.tickets.relationship_escalations' => ['method' => 'GET', 'path' => '/api/v1/tickets/{ticket}/relationship-escalations'],
            'nexum.tickets.relationship_escalation' => ['method' => 'GET', 'path' => '/api/v1/tickets/{ticket}/relationship-escalations/{escalation}'],
            'nexum.tickets.relationship_links' => ['method' => 'GET', 'path' => '/api/v1/tickets/{ticket}/relationship-links'],
        ];
    }

    public static function read(string $name, Ticket $ticket, array $args, Request $request): array
    {
        if ($name === 'nexum.tickets.relationship_targets') {
            $actor = $request->user();
            $canView = $actor->isSystemActor() ? $actor->checkPermissionTo('ticket.view', 'web')
                : app(DomainApiAuthorization::class)->permits($request, 'ticket.view');
            abort_unless($canView, 403);
            $fields = ['id', 'name', 'direction', 'status', 'health_status'];

            return AgentRecordPage::read(NexumRelationship::query()->active()->ticketCapable()
                ->where('client_id', $ticket->client_id)->select($fields), [], $args,
                static fn (NexumRelationship $target): array => $target->only($fields));
        }

        abort_if(array_key_exists('transfer_message_cutoff', $ticket->metadata ?? []), 403);
        if ($name === 'nexum.tickets.relationship_links') {
            $fields = ['id', 'relationship_id', 'direction', 'sync_status', 'conflict_status', 'last_synced_at'];
            $links = NexumSyncLink::query()->where('domain', 'ticket')->where('local_type', $ticket->getMorphClass())
                ->where('local_id', $ticket->id)->select($fields);

            return AgentRecordPage::read($links, [], $args, static fn (NexumSyncLink $link): array => $link->only($fields));
        }
        $receipts = TicketEvent::query()->where('ticket_id', $ticket->id)->where('type', 'api_relationship_escalation')
            ->select(['id', 'ticket_id', 'metadata', 'created_at', 'updated_at']);
        $project = static fn (TicketEvent $receipt): array => $receipt->only(['id', 'ticket_id', 'created_at', 'updated_at']) + [
            'relationship_id' => data_get($receipt->metadata, 'relationship_id'),
            'operation_status' => data_get($receipt->metadata, 'operation_status'),
            'safe_reason_code' => data_get($receipt->metadata, 'safe_reason_code'),
        ];

        return $name === 'nexum.tickets.relationship_escalation' ? $project($receipts->findOrFail($args['escalation_id']))
            : AgentRecordPage::read($receipts, [], $args, $project);
    }
}
