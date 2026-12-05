<?php

namespace App\Modules\Integration\Support;

use App\Modules\Ticket\Actions\CloseTicket;
use App\Modules\Ticket\Actions\ReopenTicket;
use App\Modules\Ticket\Actions\StoreIdempotentTicketCustomerReply;
use App\Modules\Ticket\Actions\TransitionTicketWorkflow;
use App\Modules\Ticket\Controllers\Api\V1\TicketLifecycleController;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketStatus;
use App\Modules\Ticket\Services\TicketAssignmentEngine;
use App\Modules\Ticket\Services\TicketMutationScopeGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\InputBag;

final class AgentTicketCommands
{
    public static function definitions(): array
    {
        $operations = [
            'nexum.tickets.assign' => ['ticket.assign', 'Apply the current native assignment rules to this ticket. The selected technician and the assignment event are recorded by PSA. Supply the ticket revision from assignment_preview.', []],
            'nexum.tickets.close' => ['ticket.close', 'Close a ticket through its native closure rules. A reason and a supported closure outcome are recorded.', ['outcome' => 'outcome', 'reason' => 'reason?']],
            'nexum.tickets.reopen' => ['ticket.reopen', 'Reopen a terminal ticket using the specified native open status. Ordinary workflow notifications apply.', ['status_id' => 'id']],
            'nexum.tickets.transition' => ['ticket.update', 'Execute an available non-terminal workflow transition using its native transition key.', ['transition_key' => 'transition']],
            'nexum.tickets.reply' => ['ticket.reply_customer', 'Send a customer-visible reply using the ticket’s native recipient selection. The receipt confirms the PSA message, not inbox delivery.', ['body' => 'note']],
        ];
        $commands = [];
        foreach ($operations as $name => [$permission,$description,$fields]) {
            $commands[$name] = ['permission' => $permission, 'pack' => $name === 'nexum.tickets.reply' ? 'mail' : 'service', 'description' => $description,
                'fields' => ['ticket_id' => 'id', 'expected_revision' => 'revision'] + $fields];
        }

        return $commands;
    }

    public static function revision(Ticket $ticket): string
    {
        $fields = $ticket->getRawOriginal();
        ksort($fields);

        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
    }

    public static function execute(string $name, array $args, \Illuminate\Http\Request $request, string $key, string $correlation): Model
    {
        $actor = $request->user();
        $ticket = Ticket::query()->where('client_id', $args['client_id'])->lockForUpdate()->findOrFail($args['ticket_id']);
        app(TicketMutationScopeGuard::class)->assert($ticket);
        abort_unless(hash_equals(self::revision($ticket), $args['expected_revision']), 409);

        return match ($name) {
            'nexum.tickets.assign' => self::assign($ticket, $request, $key),
            'nexum.tickets.close' => app(CloseTicket::class)->handle($ticket, $actor, $args['outcome'], $args['reason'] ?? null),
            'nexum.tickets.reopen' => app(ReopenTicket::class)->handle($ticket, TicketStatus::query()->findOrFail($args['status_id']), $actor, $key),
            'nexum.tickets.transition' => app(TransitionTicketWorkflow::class)->handle($ticket, $args['transition_key'], $actor, $key,
                allowTerminal: false, ruleEventSourceChannel: 'api', ruleEventSourceAction: 'agent_access', correlationUuid: $correlation),
            'nexum.tickets.reply' => self::reply($ticket, $args['body'], $key, $request),
        };
    }

    private static function assign(Ticket $ticket, Request $request, string $key): Ticket
    {
        $command = clone $request;
        $command->setJson(new InputBag(['idempotency_key' => $key]));

        return app(TicketLifecycleController::class)->assign($command, $ticket, app(TicketAssignmentEngine::class))->resource;
    }

    private static function reply(Ticket $ticket, string $body, string $key, \Illuminate\Http\Request $request): Model
    {
        $action = app(StoreIdempotentTicketCustomerReply::class);
        $data = ['body' => $body, 'idempotency_key' => $key];
        $actor = $request->user();
        $result = $actor->isSystemActor() ? $action->handleForBoundAgent($ticket, $data, $request) : $action->handle($ticket, $data, $actor);

        return $result['message'];
    }
}
