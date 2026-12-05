<?php

namespace App\Modules\Integration\Support;

use App\Models\Core\User;
use App\Modules\Economy\Support\EconomyMutex;
use App\Modules\Ticket\Actions\RecordTicketTimerStarted;
use App\Modules\Ticket\Actions\RegisterTicketTimeEntry;
use App\Modules\Ticket\Actions\UpdateTicketTimeEntry;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketTimeEntry;
use App\Modules\Ticket\Queries\TicketTimeRateOptions;
use App\Modules\Ticket\Services\TicketActionGuard;
use App\Modules\Ticket\Services\TicketMutationScopeGuard;
use App\Modules\Ticket\Services\TicketTimeEntryProtection;
use App\Modules\Ticket\Support\TicketAction;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use stdClass;

final class AgentTicketTimeTools
{
    public const PACKAGE = 'ticket_time_commands';

    public const REGISTER = 'nexum.tickets.register_time';

    public const UPDATE = 'nexum.tickets.update_time_entry';

    public const TIMER = 'nexum.tickets.start_timer';

    private const INPUT = ['work_date' => 'date', 'minutes' => 'minutes', 'rate_key' => 'ticket_rate_key',
        'invoice_text' => 'ticket_invoice_text', 'note' => 'client_time_note?'];

    public static function commands(): array
    {
        $base = ['pack' => self::PACKAGE, 'permission' => 'ticket.register_time', 'principal_kinds' => ['employee']];
        $ticket = ['ticket_id' => 'id'];

        return [
            self::REGISTER => $base + ['fields' => $ticket + self::INPUT,
                'description' => 'Register your own work on this ticket using a rate key from tickets.time_rate_options. This records pending billing time. Reuse your original idempotency key for a retry.'],
            self::UPDATE => $base + ['fields' => $ticket + ['time_entry_id' => 'id', 'expected_revision' => 'revision'] + self::INPUT,
                'destructive' => true, 'description' => 'Correct one unprocessed manual time entry using the revision from tickets.time_entry. Workday, task and financial records with linked time are protected.'],
            self::TIMER => $base + ['fields' => $ticket,
                'description' => 'Record a ticket stopwatch start under your own identity. Nexum can assign or advance the ticket according to its workflow. Use register_time to record the actual minutes.'],
        ];
    }

    public static function nativeOperations(): array
    {
        $path = '/api/v1/tickets/{ticket}';

        return [
            self::REGISTER => ['method' => 'POST', 'path' => $path.'/time-entries', 'parity' => ['status' => 'partial',
                'evidence' => 'Native employee time registration, rate and workflow rules on the expressly granted ticket; returns an idempotent receipt with entry ID.']],
            self::UPDATE => ['method' => 'PATCH', 'path' => $path.'/time-entries/{timeEntry}', 'parity' => ['status' => 'partial',
                'evidence' => 'Native rate and correction on current, pending direct manual time with revision and ticket grant; protects retained Workday and financial records.']],
            self::TIMER => ['method' => 'POST', 'path' => $path.'/timer/start', 'parity' => ['status' => 'partial',
                'evidence' => 'Native stopwatch event, self-claim and workflow triggers; returns the committed operation receipt with ticket ID.']],
        ];
    }

    public static function visible(stdClass $principal, string $tool): bool
    {
        return AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('object_id', '>', 0)->exists();
    }

    public static function dispatch(Request $request, string $tool, array $args, string $correlation, ?string $taskReference): array
    {
        $principal = app(AgentAccessIdentity::class)->require($request);
        self::authorize($request, $principal, $tool, (int) $args['client_id'], (int) $args['ticket_id']);
        // Fetch the worker outside the transaction so a Workday commit cannot be missed after a lock wait.
        $worker = $tool === self::UPDATE
            ? TicketTimeEntry::query()->where('ticket_id', $args['ticket_id'])->whereKey($args['time_entry_id'])->value('user_id')
            : null;

        return app(EconomyMutex::class)->run(function () use ($request, $tool, $args, $correlation, $taskReference, $worker): array {
            // Same ordering as native time deletion: Economy, employee, entry, Ticket.
            User::query()->whereIn('id', array_filter([$request->user()->id, $worker]))->orderBy('id')->lockForUpdate()->get();
            $principal = app(AgentAccessIdentity::class)->require($request, true);
            self::authorize($request, $principal, $tool, (int) $args['client_id'], (int) $args['ticket_id']);
            if ($tool === self::UPDATE) {
                $current = TicketTimeEntry::query()->where('ticket_id', $args['ticket_id'])->lockForUpdate()->findOrFail($args['time_entry_id']);
                abort_unless((int) $current->user_id === (int) $worker, 409, 'The time entry worker changed. Read the entry again.');
            }
            self::ticket((int) $args['client_id'], (int) $args['ticket_id'], lock: true);

            return AgentBusinessCommands::execute($request, $principal, $tool, $args, $correlation, $taskReference);
        }, advance: false);
    }

    public static function execute(string $tool, array $args, Request $request): Ticket|TicketTimeEntry
    {
        $ticket = self::ticket((int) $args['client_id'], (int) $args['ticket_id'], lock: true);
        $actor = $request->user();
        if ($tool === self::TIMER) {
            return app(RecordTicketTimerStarted::class)->handle($ticket, $actor)['ticket'];
        }

        $rate = app(TicketTimeRateOptions::class)->findForTicket($ticket, $args['rate_key']);
        if (! $rate) {
            throw ValidationException::withMessages(['rate_key' => 'Select an available time rate for this Ticket.']);
        }
        $input = Arr::only($args, array_keys(self::INPUT));
        if ($tool === self::REGISTER) {
            return app(RegisterTicketTimeEntry::class)->handle($ticket, $input, $rate, $actor);
        }

        $entry = $ticket->timeEntries()->lockForUpdate()->findOrFail($args['time_entry_id']);
        abort_unless(hash_equals(self::revision($entry), $args['expected_revision']), 409, 'The time entry changed. Read it again.');
        if ($reason = app(TicketActionGuard::class)->reason($ticket, TicketAction::REGISTER_TIME, $actor)) {
            throw ValidationException::withMessages(['ticket' => $reason]);
        }
        $blockers = app(TicketTimeEntryProtection::class)->blockers($entry, lock: true);
        abort_if($blockers !== [], 409, 'The time entry is protected: '.implode(', ', $blockers).'.');

        return app(UpdateTicketTimeEntry::class)->handle($ticket, $entry, $input, $rate, $actor);
    }

    public static function receiptScope(Request $request, stdClass $principal, string $tool, int $client, int $ticket): void
    {
        self::authorize($request, $principal, $tool, $client, $ticket);
        self::ticket($client, $ticket, lock: true);
    }

    public static function ticket(int $client, int $id, bool $lock = false): Ticket
    {
        $ticket = Ticket::query()->where('client_id', $client)->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($id);
        abort_if(array_key_exists('transfer_message_cutoff', $ticket->metadata ?? []), 403);
        app(TicketMutationScopeGuard::class)->assert($ticket);

        return $ticket;
    }

    public static function revision(TicketTimeEntry $entry): string
    {
        return hash('sha256', json_encode($entry->attributesToArray(), JSON_THROW_ON_ERROR));
    }

    private static function authorize(Request $request, stdClass $principal, string $tool, int $client, int $ticket): void
    {
        abort_unless($principal->kind === 'employee', 403);
        app(DomainApiAuthorization::class)->authorize($request, 'ticket.register_time');
        abort_unless(AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('client_id', $client)
            ->where('object_id', $ticket)->exists(), 403);
    }
}
