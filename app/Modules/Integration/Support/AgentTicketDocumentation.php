<?php

namespace App\Modules\Integration\Support;

use App\Models\Core\User;
use App\Models\Knowledge\DocumentationRequest;
use App\Modules\Ticket\Actions\RequestTicketDocumentation;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Services\TicketActionGuard;
use App\Modules\Ticket\Services\TicketMutationScopeGuard;
use App\Modules\Ticket\Support\TicketAction;
use Illuminate\Database\Eloquent\Builder;

final class AgentTicketDocumentation
{
    public const REQUEST = 'nexum.tickets.request_documentation';

    public const REQUESTS = 'nexum.tickets.documentation_requests';

    public const DETAIL = 'nexum.tickets.documentation_request';

    private const FIELDS = ['id', 'ticket_id', 'status', 'completed_at', 'publication_read_back_at', 'created_at', 'updated_at'];

    public static function reads(): array
    {
        $base = ['permission' => 'ticket.view', 'pack' => 'service'];
        $scope = ['client_id' => 'id', 'ticket_id' => 'id'];

        return [
            self::REQUESTS => $base + ['fields' => $scope + ['after' => 'cursor?', 'limit' => 'limit?'],
                'description' => 'List status and publication readback dates for documentation requests on one granted ticket. Use next_after to continue.'],
            self::DETAIL => $base + ['fields' => $scope + ['documentation_request_id' => 'id'],
                'description' => 'Read the current status of one documentation request on the granted ticket.'],
        ];
    }

    public static function commands(): array
    {
        return [self::REQUEST => ['permission' => 'ticket.update', 'pack' => 'service',
            'fields' => ['ticket_id' => 'id', 'reason' => 'short_reason?'],
            'description' => 'Create a local documentation follow-up for a granted ticket. Requires a ticket without an automatic documentation workflow transition. Read the receipt and follow-up status before proceeding.']];
    }

    public static function nativeOperations(): array
    {
        $base = '/api/v1/tickets/{ticket}/documentation-requests';
        $projection = ['status' => 'partial', 'evidence' => 'Uses current-ticket provenance and status timestamps. Excludes reasons, linked Knowledge records and history after transfer.'];

        return [
            self::REQUESTS => ['method' => 'GET', 'path' => $base, 'parity' => $projection],
            self::DETAIL => ['method' => 'GET', 'path' => $base.'/{documentationRequest}', 'parity' => $projection],
            self::REQUEST => ['method' => 'POST', 'path' => $base, 'parity' => ['status' => 'partial',
                'evidence' => 'Uses native local creation and an atomic MCP receipt. Tickets with automatic documentation transitions or transferred history are outside this command.']],
        ];
    }

    public static function read(string $tool, Ticket $ticket, array $args): array
    {
        self::assertProvenance($ticket);
        $records = DocumentationRequest::query()->where('ticket_id', $ticket->id)
            ->whereHas('requestEvent', fn (Builder $event) => $event->where('ticket_id', $ticket->id)->where('type', 'documentation_requested')
                ->where('metadata->client_id', $ticket->client_id))->select(self::FIELDS);
        $project = static fn (DocumentationRequest $record): array => $record->only(self::FIELDS);

        return $tool === self::DETAIL ? $project($records->findOrFail($args['documentation_request_id']))
            : AgentRecordPage::read($records, [], $args, $project);
    }

    public static function request(array $args, User $actor): DocumentationRequest
    {
        $ticket = self::currentTicket((int) $args['client_id'], (int) $args['ticket_id']);
        $reason = app(TicketActionGuard::class)->reason($ticket, TicketAction::REQUEST_KNOWLEDGE_UPDATE, $actor);
        abort_if($reason !== null, 422, $reason ?? '');

        return app(RequestTicketDocumentation::class)->handle($ticket, $actor, $args['reason'] ?? null, localOnly: true);
    }

    public static function currentTicket(int $client, int $id): Ticket
    {
        $ticket = Ticket::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id);
        app(TicketMutationScopeGuard::class)->assert($ticket);
        self::assertProvenance($ticket);

        return $ticket;
    }

    private static function assertProvenance(Ticket $ticket): void
    {
        abort_if(array_key_exists('transfer_message_cutoff', $ticket->metadata ?? []), 403);
    }
}
