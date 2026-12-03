<?php

namespace App\Modules\Integration\Support;

use App\Modules\Email\Models\EmailAccount;
use App\Modules\Email\Models\EmailMailboxPlacement;
use App\Modules\Email\Models\EmailTicketConversationLink;
use App\Modules\Email\Services\MailboxAccess;
use App\Modules\Task\Services\TaskApiScope;
use App\Modules\Ticket\Controllers\Api\V1\TicketLifecycleController;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Resources\Api\V1\TicketTimeEntryResource;
use App\Modules\Ticket\Services\TicketAssignmentEngine;
use App\Modules\Ticket\Services\TicketWorkflowRuntime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

final class AgentTicketRecords
{
    private const RECORDS = [
        'nexum.tickets.conversation' => ['service', 'List current-customer ticket replies and internal notes in message order.', ['id', 'type', 'visibility', 'author_id', 'author_type', 'body', 'created_at']],
        'nexum.tickets.attachments' => ['service', 'List metadata for locally uploaded files attached to current-customer ticket messages.', ['id', 'ticket_message_id', 'filename', 'content_type', 'size_bytes']],
        'nexum.tickets.time_entries' => ['finance', 'List ticket work and billing status, including reversed customer charges.', ['id', 'work_date', 'minutes', 'billable', 'billing_status', 'timebank_status', 'customer_charge_reversed']],
        'nexum.tickets.cost_entries' => ['finance', 'List actual ticket cost items, quantities and their billing status.', ['id', 'item_name', 'quantity', 'unit_price_ex_vat', 'currency', 'status', 'billing_status']],
        'nexum.tickets.planned_lines' => ['finance', 'List planned delivery items, amounts and approval status on the ticket.', ['id', 'name', 'quantity', 'unit', 'unit_price_ex_vat', 'status']],
    ];

    public static function definitions(): array
    {
        $result = [];
        foreach (self::RECORDS as $name => [$pack,$description]) {
            $result[$name] = ['permission' => 'ticket.view', 'pack' => $pack, 'description' => $description.' Supply next_after as after for the next page.', 'fields' => ['client_id' => 'id', 'ticket_id' => 'id', 'after' => 'cursor?', 'limit' => 'limit?']];
        }
        $result['nexum.tickets.workflow_options'] = ['permission' => 'ticket.view', 'pack' => 'service', 'description' => 'Read the workflow transition keys, availability and terminal status currently calculated for this customer ticket.', 'fields' => ['client_id' => 'id', 'ticket_id' => 'id']];

        $result['nexum.tickets.assignment_preview'] = ['permission' => 'ticket.assign', 'pack' => 'service', 'description' => 'Preview whether native assignment is allowed on this ticket and the technician currently selected by its rules. The preview leaves assignment history unchanged. Use its revision for tickets.assign.', 'fields' => ['client_id' => 'id', 'ticket_id' => 'id']];
        $result['nexum.mail.ticket_threads'] = ['permission' => 'ticket.view', 'pack' => 'mail', 'description' => 'List active, customer-facing mailbox thread links exclusive to this ticket. Native mailbox read access is required. Returns link metadata only. Tickets with transferred ownership require separate provenance.', 'fields' => ['client_id' => 'id', 'ticket_id' => 'id', 'after' => 'cursor?', 'limit' => 'limit?']];

        return $result;
    }

    public static function read(string $name, Ticket $ticket, array $args, Request $request): array
    {
        if ($name === 'nexum.mail.ticket_threads') {
            self::assertMailOwnership($ticket);
            $accounts = app(MailboxAccess::class)->scopeAccounts(EmailAccount::query(), $request->user(), MailboxAccess::VIEW);
            $links = EmailTicketConversationLink::query()->where('ticket_id', $ticket->id)
                ->where('status', EmailTicketConversationLink::STATUS_ACTIVE)->where('audience', EmailTicketConversationLink::AUDIENCE_CUSTOMER)
                ->whereIn('account_id', $accounts->select('email_accounts.id'))
                ->whereHas('conversation', fn (Builder $thread) => $thread->whereColumn('email_conversations.account_id', 'email_ticket_conversation_links.account_id'))
                ->whereHas('message', fn (Builder $message) => $message->whereColumn('email_messages.account_id', 'email_ticket_conversation_links.account_id'))
                ->whereHas('placement', fn (Builder $placement) => $placement->where('local_state', EmailMailboxPlacement::LOCAL_ACTIVE)
                    ->whereColumn('email_mailbox_placements.account_id', 'email_ticket_conversation_links.account_id')
                    ->whereColumn('email_mailbox_placements.email_message_id', 'email_ticket_conversation_links.email_message_id')
                    ->whereColumn('email_mailbox_placements.email_conversation_id', 'email_ticket_conversation_links.email_conversation_id'))
                ->whereNotExists(fn ($other) => $other->selectRaw('1')->from('email_ticket_conversation_links as other_link')
                    ->whereColumn('other_link.email_conversation_id', 'email_ticket_conversation_links.email_conversation_id')
                    ->where('other_link.ticket_id', '!=', $ticket->id));

            return AgentRecordPage::read($links, [], $args, static fn (EmailTicketConversationLink $link): array => $link->only(['id', 'email_conversation_id', 'relationship_role', 'linked_at']));
        }
        if ($name === 'nexum.tickets.assignment_preview') {
            $preview = app(TicketLifecycleController::class)->assignmentPreview($request, $ticket, app(TicketAssignmentEngine::class))->getData(true)['data'];

            return \Illuminate\Support\Arr::only($preview, ['ticket_id', 'current_owner_id', 'planned_owner_id', 'allowed']) + ['revision' => AgentTicketCommands::revision($ticket)];
        }
        if ($name === 'nexum.tickets.workflow_options') {
            $options = app(TicketWorkflowRuntime::class)->availableTransitionDecisions($ticket);

            return ['ticket_id' => $ticket->id, 'revision' => AgentTicketCommands::revision($ticket), 'transitions' => array_values(array_map(static fn (array $option): array => [
                'key' => $option['transition_key'], 'allowed' => (bool) $option['allowed'], 'terminal' => (bool) data_get($option, 'target_state.is_terminal', false),
            ], $options))];
        }
        $cutoff = (int) data_get($ticket->metadata, 'transfer_message_cutoff', 0);
        if (in_array($name, ['nexum.tickets.time_entries', 'nexum.tickets.cost_entries', 'nexum.tickets.planned_lines'], true)) {
            // A transferred ticket has no per-financial-line record of its original customer.
            abort_if(array_key_exists('transfer_message_cutoff', $ticket->metadata ?? []), 403);
        }
        $query = match ($name) {
            'nexum.tickets.conversation' => $ticket->messages()->where('id', '>', $cutoff)->whereIn('type', ['internal_note', 'customer_reply']),
            'nexum.tickets.attachments' => $ticket->attachments()->whereNull('email_attachment_id')->whereHas('message', fn ($q) => $q->where('ticket_id', $ticket->id)->where('id', '>', $cutoff)->whereIn('type', ['internal_note', 'customer_reply'])),
            'nexum.tickets.time_entries' => $ticket->timeEntries(),
            'nexum.tickets.cost_entries' => $ticket->costEntries(),
            'nexum.tickets.planned_lines' => $ticket->plannedLines(),
        };
        if ($name === 'nexum.tickets.time_entries') {
            $actor = $request->user();
            $query->with('task')->where(function (Builder $entries) use ($actor, $ticket): void {
                $entries->whereNull('task_id');
                if ($actor->checkPermissionTo('task.view', 'web')) {
                    $entries->orWhereHas('task', fn (Builder $tasks): Builder => app(TaskApiScope::class)->visible($tasks, $actor)
                        ->where('client_id', $ticket->client_id)->where('work_context_id', $ticket->work_context_id)
                        ->where(fn (Builder $owners) => $owners->where('owner_type', '!=', $ticket->getMorphClass())->orWhere('owner_id', $ticket->id)));
                }
            });
        }
        $limit = (int) ($args['limit'] ?? 25);
        $rows = $query->where('id', '>', (int) ($args['after'] ?? 0))->orderBy('id')->limit($limit + 1)->get();
        $page = $rows->take($limit);
        $columns = self::RECORDS[$name][2];
        $items = $page->map(static function (Model $row) use ($name, $request, $columns): array {
            if ($name === 'nexum.tickets.time_entries') {
                if ($row->task) {
                    app(TaskApiScope::class)->assert($row->task, $request->user());
                }

                return \Illuminate\Support\Arr::only((new TicketTimeEntryResource($row))->resolve($request), $columns);
            }

            return $row->only($columns);
        });

        return ['items' => $items->values()->all(), 'next_after' => $rows->count() > $limit ? $page->last()->id : null];
    }

    public static function assertMailOwnership(Ticket $ticket): void
    {
        abort_if(array_key_exists('transfer_message_cutoff', $ticket->metadata ?? []), 403);
    }
}
