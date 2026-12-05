<?php

namespace App\Modules\Integration\Support;

use App\Modules\Ticket\Actions\AcknowledgeTicketMessage;
use App\Modules\Ticket\Actions\MarkTicketRead;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketMessage;
use Illuminate\Http\Request;
use stdClass;

final class AgentTicketReadState
{
    public const PACKAGE = 'ticket_read_state';

    public const MARK = 'nexum.tickets.mark_read';

    public const MESSAGE = 'nexum.tickets.mark_message_read';

    private const ACCESS = ['pack' => self::PACKAGE, 'permission' => 'ticket.view', 'principal_kinds' => ['employee'],
        'nativeAuthorization' => true, 'nativeAbilities' => ['tickets.read-state.write']];

    public static function commands(): array
    {
        $write = self::ACCESS + ['openWorld' => true, 'destructive' => true];
        $ticket = ['ticket_id' => 'id'];
        $effects = ' This changes shared read state under your employee identity. A configured workflow transition can notify the customer. Requires a Nexum API token with tickets.read-state.write.';

        return [
            self::MARK => $write + ['fields' => $ticket,
                'description' => 'Mark an explicitly granted ticket and its unread messages as read.'.$effects],
            self::MESSAGE => $write + ['fields' => $ticket + ['message_id' => 'id'],
                'description' => 'Mark one message listed by tickets.conversation as read on the explicitly granted ticket. Other unread customer replies stay unread.'.$effects],
        ];
    }

    public static function nativeFilterDefinitions(): array
    {
        return array_fill_keys([self::MARK, self::MESSAGE, self::MARK.'_receipt', self::MESSAGE.'_receipt'], true);
    }

    public static function nativeOperations(): array
    {
        $ticket = '/api/v1/tickets/{ticket}';

        return [
            self::MARK => ['method' => 'POST', 'path' => $ticket.'/read', 'parity' => ['status' => 'partial',
                'evidence' => 'Uses the native shared read action and workflow under the bound active employee with the original scoped PAT and an exact current-customer Ticket grant. Returns a minimized committed receipt.']],
            self::MESSAGE => ['method' => 'POST', 'path' => $ticket.'/messages/{message}/read', 'parity' => ['status' => 'partial',
                'evidence' => 'Uses the native message acknowledgement and workflow on the granted active Ticket with the original scoped employee PAT. Limits message types to the direct conversation and returns a minimized committed receipt.']],
        ];
    }

    public static function scope(Request $request, stdClass $principal, string $tool, string $operation, int $client, int $ticket): Ticket
    {
        abort_unless(AgentNativeOrganizationExecutor::canInvoke($request, $principal, self::ACCESS), 403);
        $grants = AgentAccessIdentity::grants($principal)->where('client_id', $client)->where('object_id', $ticket);
        abort_unless((clone $grants)->where('tool', $tool)->exists()
            && ($tool === $operation || $grants->where('tool', $operation)->exists()), 403);

        return self::ticket($client, $ticket);
    }

    public static function ticket(int $client, int $id): Ticket
    {
        return AgentTicketTimeTools::ticket($client, $id, lock: true);
    }

    public static function visible(stdClass $principal, string $tool): bool
    {
        return AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('object_id', '>', 0)->exists();
    }

    public static function execute(string $operation, array $args, Request $request, Ticket $ticket): array
    {
        if ($operation === self::MARK) {
            app(MarkTicketRead::class)->handle($ticket, $request->user());

            return [$ticket, ['ticket_id' => $ticket->id, 'is_unread' => (bool) $ticket->refresh()->is_unread]];
        }

        $message = self::message($ticket, (int) $args['message_id']);
        $after = app(AcknowledgeTicketMessage::class)->handle($ticket, $message, $request->user());

        return [$message, ['ticket_id' => $ticket->id, 'message_id' => $message->id, 'is_unread' => (bool) $after->is_unread]];
    }

    public static function checkReceipt(Ticket $ticket, string $operation, array $result): void
    {
        if ($operation === self::MESSAGE) {
            self::message($ticket, (int) $result['data']['message_id']);
        }
    }

    private static function message(Ticket $ticket, int $id): TicketMessage
    {
        return $ticket->messages()->whereIn('type', ['internal_note', 'customer_reply'])->lockForUpdate()->findOrFail($id);
    }
}
