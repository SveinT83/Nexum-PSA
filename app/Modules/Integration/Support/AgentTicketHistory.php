<?php

namespace App\Modules\Integration\Support;

use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Resources\Api\V1\TicketHistoryApiResource;
use App\Modules\Ticket\Resources\Api\V1\TicketLifecycleResource;
use App\Modules\Ticket\Resources\Api\V1\TicketMessageSummaryResource;
use App\Modules\Ticket\Services\TicketMutationScopeGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use stdClass;

final class AgentTicketHistory
{
    private const BASE = '/api/v1/tickets/{ticket}/';

    private const ROUTES = [
        'nexum.tickets.lifecycle' => ['lifecycle-state', 'Read the current ownership, unread flag and lifecycle of an active or archived ticket.'],
        'nexum.tickets.history' => ['history', 'Read the ticket event history for the current customer, including event messages.'],
        'nexum.tickets.history_event' => ['history/{event}', 'Read one event on the customer ticket.'],
        'nexum.tickets.message_summaries' => ['messages', 'List message type, author type, visibility and date since the latest customer transfer.'],
        'nexum.tickets.message' => ['conversation/{message}', 'Read one current-customer ticket reply or internal note, including its subject and body.'],
    ];

    public static function definitions(): array
    {
        $tools = [];
        foreach (self::ROUTES as $name => [$path, $description]) {
            $fields = ['client_id' => 'id', 'ticket_id' => 'id'];
            $fields += match ($path) {
                'history', 'messages' => ['after' => 'cursor?', 'limit' => 'limit?'],
                'history/{event}' => ['event_id' => 'id'],
                'conversation/{message}' => ['message_id' => 'id'],
                default => [],
            };
            $tools[$name] = ['permission' => 'ticket.view', 'pack' => 'ticket_history',
                'principal_kinds' => ['employee'], 'fields' => $fields, 'description' => $description];
        }

        return $tools;
    }

    public static function nativeOperations(): array
    {
        return array_map(static fn (array $item) => ['method' => 'GET', 'path' => self::BASE.$item[0],
            'parity' => ['status' => 'partial', 'evidence' => $item[1]]], self::ROUTES);
    }

    public static function read(string $tool, array $args, Request $request, stdClass $principal): array
    {
        $client = $args['client_id'];
        $ticket = Ticket::withTrashed()->where('client_id', $client)->findOrFail($args['ticket_id']);
        app(TicketMutationScopeGuard::class)->assertReadable($ticket);
        if ($tool === 'nexum.tickets.lifecycle') {
            $data = (new TicketLifecycleResource($ticket))->resolve($request);
            $merged = $ticket->merged_into_ticket_id;
            if ($merged && (! AgentAccessIdentity::allows($principal, 'nexum.tickets.get', $client, $merged)
                || ! Ticket::query()->where('client_id', $client)->whereHas('workContext', fn ($q) => $q->where('type', 'client')
                    ->where('client_id', $client))->whereKey($merged)->exists())) {
                $data['merged_into_ticket_id'] = null;
            }

            return ['data' => $data];
        }
        abort_if($ticket->trashed(), 404);
        if (in_array($tool, ['nexum.tickets.history', 'nexum.tickets.history_event'], true)) {
            AgentTicketRecords::assertMailOwnership($ticket);
            $events = $ticket->events()->getQuery()->reorder();
            $project = static fn ($event) => (new TicketHistoryApiResource($event))->resolve($request);

            return $tool === 'nexum.tickets.history' ? AgentRecordPage::read($events, [], $args, $project)
                : ['data' => $project($events->findOrFail($args['event_id']))];
        }
        $cutoff = (int) data_get($ticket->metadata, 'transfer_message_cutoff', 0);
        $messages = $ticket->messages()->getQuery()->where('id', '>', $cutoff)->reorder();
        if ($tool === 'nexum.tickets.message_summaries') {
            return AgentRecordPage::read($messages, [], $args, static fn ($message) => (new TicketMessageSummaryResource($message))->resolve($request));
        }
        $message = $messages->whereIn('type', ['customer_reply', 'internal_note'])->findOrFail($args['message_id']);

        return ['data' => Arr::only($message->attributesToArray(), ['id', 'ticket_id', 'author_id', 'author_type', 'type',
            'visibility', 'subject', 'body', 'read_at', 'created_at', 'updated_at'])];
    }
}
