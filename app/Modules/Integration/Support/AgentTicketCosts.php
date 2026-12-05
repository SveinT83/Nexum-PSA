<?php

namespace App\Modules\Integration\Support;

use App\Modules\Economy\Models\EconomyOrderLine;
use App\Modules\Storage\Models\Item;
use App\Modules\Storage\Models\Reservation;
use App\Modules\Ticket\Actions\ReleaseTicketStorageReservation;
use App\Modules\Ticket\Actions\StoreTicketCostOrQuoteScope;
use App\Modules\Ticket\Actions\UpdateTicketStorageReservation;
use App\Modules\Ticket\Controllers\Api\V1\TicketLedgerController;
use App\Modules\Ticket\Controllers\Api\V1\TicketWorkflowActionController;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketCostEntry;
use App\Modules\Ticket\Models\TicketPlannedLine;
use App\Modules\Ticket\Services\TicketMutationScopeGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\InputBag;

final class AgentTicketCosts
{
    public const PACKAGE = 'ticket_cost_commands';

    private const ADD = 'nexum.tickets.add_manual_cost';

    private const UPDATE = 'nexum.tickets.update_reserved_cost';

    private const RELEASE = 'nexum.tickets.release_reserved_cost';

    public const PICK_PREVIEW = 'nexum.tickets.cost_pick_preview';

    private const ACCESS = ['pack' => self::PACKAGE, 'permission' => 'ticket.update', 'principal_kinds' => ['employee']];

    public static function commands(): array
    {
        $ticket = ['ticket_id' => 'id', 'expected_revision' => 'revision'];
        $entry = $ticket + ['cost_entry_id' => 'id'];
        $text = ['invoice_text' => 'client_time_note?', 'note' => 'client_time_note?'];

        return [
            self::ADD => self::ACCESS + ['fields' => $ticket + ['item_name' => 'site_text', 'quantity' => 'ticket_cost_quantity',
                'unit_price_ex_vat' => 'ticket_cost_amount', 'currency' => 'ticket_cost_currency?'] + $text,
                'description' => 'Add a manual cost using the current ticket revision. Nexum records a pending cost or routes it into planned quote scope when approval is required.'],
            self::UPDATE => self::ACCESS + ['fields' => $entry + ['quantity' => 'ticket_cost_quantity'] + $text,
                'description' => 'Update a pending ticket-owned stock reservation using its cost-entry revision. Omitted text stays intact. Set note to null to clear it.'],
            self::RELEASE => self::ACCESS + ['fields' => $entry, 'destructive' => true,
                'description' => 'Release a pending ticket-owned stock reservation using its cost-entry revision. Nexum cancels the pending cost and restores any linked approved line.'],
        ];
    }

    public static function reads(): array
    {
        return [self::PICK_PREVIEW => self::ACCESS + [
            'fields' => ['client_id' => 'id', 'ticket_id' => 'id', 'cost_entry_id' => 'id'],
            'description' => 'Check whether a pending ticket-owned stock reservation can be picked under current workflow and stock rules. Returns the reservation revision and decision.',
        ]];
    }

    public static function nativeOperations(): array
    {
        $base = '/api/v1/tickets/{ticket}/cost-entries';
        $entry = $base.'/{costEntry}';
        $routes = [
            self::ADD => ['POST', $base, 'Native manual cost and quote-routing policies; verified current ticket revision and durable receipt.'],
            self::UPDATE => ['PATCH', $entry, 'Native stock reservation update with current cost revision and pending billing safeguards.'],
            self::RELEASE => ['DELETE', $entry, 'Native release of exactly one pending ticket-owned reservation, restoring proved planned scope as applicable.'],
            self::PICK_PREVIEW => ['GET', $entry.'/pick-preview', 'Native stock and workflow decision for the owned reservation; omits warehouse quantities and the native pick capability token.'],
        ];

        return array_map(static fn (array $route): array => ['method' => $route[0], 'path' => $route[1],
            'parity' => ['status' => 'partial', 'evidence' => $route[2]]], $routes);
    }

    public static function permitted(Request $request, string $tool): bool
    {
        $operation = str_ends_with($tool, '_receipt') ? substr($tool, 0, -8) : $tool;
        $permission = match ($operation) {
            self::UPDATE, self::RELEASE => 'storage.reserve',
            self::PICK_PREVIEW => 'storage.pick',
            default => null,
        };

        return $permission === null || app(DomainApiAuthorization::class)->permits($request, $permission);
    }

    public static function read(array $args, Request $request): array
    {
        abort_unless(self::permitted($request, self::PICK_PREVIEW), 403);
        $ticket = self::ticket((int) $args['client_id'], (int) $args['ticket_id']);
        $entry = self::stockCost($ticket, (int) $args['cost_entry_id']);
        $preview = app(TicketLedgerController::class)->pickPreview($request, $ticket, $entry)->getData(true)['data'];

        return Arr::only($preview, ['cost_entry_id', 'quantity', 'allowed', 'reason']) + ['revision' => self::revision($entry)];
    }

    public static function execute(string $tool, array $args, Request $request): array
    {
        abort_unless(self::permitted($request, $tool), 403);
        $ticket = self::ticket((int) $args['client_id'], (int) $args['ticket_id']);
        $sub = clone $request;
        $sub->query = new InputBag();

        if ($tool === self::ADD) {
            abort_unless(hash_equals(AgentTicketCommands::revision($ticket), $args['expected_revision']), 409);
            $sub->setJson(new InputBag(['cost_mode' => 'manual'] + Arr::only($args, ['item_name', 'quantity', 'unit_price_ex_vat', 'currency', 'invoice_text', 'note'])));
            $result = app(TicketWorkflowActionController::class)->storeCostEntry($sub, $ticket, app(StoreTicketCostOrQuoteScope::class))->getData(true);
            $record = $result['data_type'] === 'planned_line' ? $ticket->plannedLines() : $ticket->costEntries();

            return [$record->findOrFail($result['data']['id']), Arr::only($result, ['data_type', 'routed_to', 'reason'])];
        }

        $entry = self::stockCost($ticket, (int) $args['cost_entry_id']);
        abort_unless(hash_equals(self::revision($entry), $args['expected_revision']), 409);
        abort_unless($entry->billing_status === 'pending' || ($tool === self::RELEASE && $entry->billing_status === 'cancelled'), 409);
        abort_if(EconomyOrderLine::query()->where('source_type', $entry->getMorphClass())->where('source_id', $entry->id)->exists(), 409,
            'The cost entry already has a financial order line.');

        $ledger = app(TicketLedgerController::class);
        $release = app(ReleaseTicketStorageReservation::class);
        if ($tool === self::UPDATE) {
            $sub->setJson(new InputBag(Arr::only($args, ['quantity', 'invoice_text', 'note']) + ['note' => $entry->note]));
            $result = $ledger->updateCost($sub, $ticket, $entry, app(UpdateTicketStorageReservation::class), $release);
        } else {
            $result = $ledger->releaseCost($sub, $ticket, $entry, $release);
        }

        return [$result->resource, ['data_type' => 'cost_entry'] + $result->resource->only(['quantity', 'status', 'billing_status'])];
    }

    public static function authorizeReceipt(string $tool, int $client, int $ticketId, Request $request): void
    {
        abort_unless(self::permitted($request, $tool), 403);
        self::ticket($client, $ticketId);
    }

    public static function revision(TicketCostEntry $entry): string
    {
        return hash('sha256', json_encode($entry->getRawOriginal(), JSON_THROW_ON_ERROR));
    }

    private static function ticket(int $client, int $id): Ticket
    {
        $ticket = Ticket::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id);
        app(TicketMutationScopeGuard::class)->assert($ticket);
        abort_if(array_key_exists('transfer_message_cutoff', $ticket->metadata ?? []), 403);

        return $ticket;
    }

    private static function stockCost(Ticket $ticket, int $id): TicketCostEntry
    {
        $entry = $ticket->costEntries()->whereNotNull('storage_item_id')->whereNotNull('storage_reservation_id')->lockForUpdate()->findOrFail($id);
        $item = Item::query()->where('status', 'active')->lockForUpdate()->findOrFail($entry->storage_item_id);
        $reservation = Reservation::query()->where('item_id', $item->id)->where('source_type', 'ticket')->where('source_id', (string) $ticket->id)
            ->lockForUpdate()->findOrFail($entry->storage_reservation_id);
        abort_if($item->requiresUnitAwareInventoryMutation(), 409, 'Unit-tracked stock requires unit-aware inventory operations.');
        abort_if(TicketCostEntry::query()->where('storage_reservation_id', $reservation->id)->whereKeyNot($entry->id)->exists()
            || TicketPlannedLine::query()->where('converted_cost_entry_id', $entry->id)->where('ticket_id', '<>', $ticket->id)->exists(), 409,
            'The reservation or planned scope is shared with another ledger entry.');
        if ($entry->status === 'reserved') {
            abort_unless($reservation->status === 'active' && (int) $reservation->qty === (int) $entry->quantity, 409,
                'The quantity or status on the native reservation has changed.');
        }

        return $entry;
    }
}
