<?php

namespace App\Modules\Integration\Support;

use App\Http\Middleware\EnforceTechRoutePermission;
use App\Models\Core\User;
use App\Modules\Ticket\Actions\DeleteTicketTimeEntry;
use App\Modules\Ticket\Actions\DraftTicketTimeInvoiceText;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketEvent;
use App\Modules\Ticket\Resources\Api\V1\TicketTimeEntryResource;
use App\Modules\Ticket\Services\TicketActionGuard;
use App\Modules\Ticket\Support\TicketAction;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use stdClass;

final class AgentTicketTimeMaintenance
{
    public const PACKAGE = 'ticket_time_maintenance';

    public const PREVIEW = 'nexum.tickets.delete_time_entry_preview';

    public const DELETE = 'nexum.tickets.delete_time_entry';

    public const RECEIPT = 'nexum.tickets.delete_time_entry_receipt';

    public const SUGGEST = 'nexum.tickets.suggest_time_invoice_text';

    private const SCOPE = ['client_id' => 'id', 'ticket_id' => 'id'];

    public static function definitions(): array
    {
        $access = ['pack' => self::PACKAGE, 'principal_kinds' => ['employee'], 'nativeAuthorization' => true];
        $deletion = $access + ['permission' => 'ticket.view', 'additionalPermissions' => ['ticket.register_time', 'ticket.update'],
            'nativeAbilities' => ['tickets.time.delete']];
        $entry = self::SCOPE + ['time_entry_id' => 'id'];

        return [
            self::PREVIEW => $deletion + ['fields' => $entry,
                'description' => 'Review the selected direct time entry and deletion blockers. If allowed, use the returned preview token with the unchanged entry.'],
            self::DELETE => $deletion + ['fields' => $entry + ['reason' => 'reason', 'preview_token' => 'ticket_time_delete_preview',
                'idempotency_key' => 'ticket_time_delete_key'], 'write' => true, 'destructive' => true,
                'description' => 'Remove one reviewed direct time entry if it remains eligible. Paste the current preview token and reuse the same idempotency key on retry.'],
            self::RECEIPT => $deletion + ['fields' => self::SCOPE + ['audit_event_id' => 'id'],
                'description' => 'Read the exact receipt for a deletion committed by your MCP identity on the granted ticket.'],
            self::SUGGEST => $access + ['permission' => 'ticket.register_time', 'additionalPermissions' => ['ticket.view'],
                'nativeAbilities' => ['tickets.time.suggest', 'tickets.messages.read', 'tickets.read'],
                'fields' => self::SCOPE + ['existing_text' => 'nullable_ticket_invoice_text?', 'rate_key' => 'nullable_ticket_rate_key?'],
                'write' => true, 'idempotent' => false, 'openWorld' => true,
                'description' => 'Ask Nexum’s configured AI provider for an invoice text suggestion using this ticket’s context. The suggestion creates no time entry or billing line.'],
        ];
    }

    public static function nativeOperations(): array
    {
        $ticket = '/api/v1/tickets/{ticket}';
        $entry = $ticket.'/time-entries/{timeEntry}';
        $routes = [
            self::PREVIEW => ['GET', $entry.'/delete-preview', 'Native eligibility and expiring employee preview for a granted direct Ticket time entry.'],
            self::DELETE => ['DELETE', $entry, 'Native deletion locks and audit, with current customer and exact Ticket grant rechecked under lock.'],
            self::RECEIPT => ['GET', $ticket.'/time-entry-deletions/{event}', 'Native audit receipt limited to the original MCP principal and employee under current grants.'],
            self::SUGGEST => ['POST', $ticket.'/time-entries/invoice-text-suggestion', 'Native configured suggestion on a customer-bound Ticket snapshot, excluding time projected from Tasks.'],
        ];

        return array_map(fn (array $route) => ['method' => $route[0], 'path' => $route[1],
            'parity' => ['status' => 'partial', 'evidence' => $route[2]]], $routes);
    }

    public static function grant(stdClass $principal, string $tool): \Illuminate\Database\Query\Builder
    {
        return AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('object_id', '>', 0);
    }

    public static function validateGrant(string $tool, int $client, int $id, User $target): void
    {
        abort_unless($target->isActive() && ! $target->isSystemActor(), 403);
        foreach (self::requiredPermissions($tool) as $permission) {
            abort_unless(app(EnforceTechRoutePermission::class)->allowsActor($target, $permission), 403);
        }
        AgentTicketTimeTools::ticket($client, $id, lock: true);
    }

    public static function dispatch(Request $request, string $tool, array $args, string $correlation, ?string $taskReference): array
    {
        $client = (int) $args['client_id'];
        $ticketId = (int) $args['ticket_id'];
        [$principal, $actor] = self::authorize($request, $tool, $client, $ticketId);
        $data = match ($tool) {
            self::DELETE => self::delete($request, $args, $principal, $actor, $correlation, $taskReference),
            self::SUGGEST => self::suggest($request, $client, $ticketId, $args),
            default => DB::transaction(function () use ($request, $tool, $client, $ticketId, $args): array {
                [$principal, $actor] = self::authorize($request, $tool, $client, $ticketId);
                $ticket = AgentTicketTimeTools::ticket($client, $ticketId, lock: true);

                return $tool === self::PREVIEW
                    ? self::preview($request, $ticket, (int) $args['time_entry_id'], $actor)
                    : self::receipt($ticket, (int) $args['audit_event_id'], $principal, $actor);
            }),
        };
        Log::info('agent_access.tool', ['principal' => $principal->id, 'user_id' => $principal->user_id,
            'organization' => $principal->organization_id, 'environment' => $principal->environment, 'tool' => $tool,
            'scope' => 'customer', 'client_id' => $client, 'ticket_id' => $ticketId,
            'correlation_id' => $correlation, 'task_reference' => $taskReference, 'result' => 'success']);

        return ['data' => $data];
    }

    private static function authorize(Request $request, string $tool, int $client, int $ticket): array
    {
        $principal = app(AgentAccessIdentity::class)->require($request);
        abort_unless($principal->kind === 'employee'
            && self::grant($principal, $tool)->where('client_id', $client)->where('object_id', $ticket)->exists(), 403);
        $token = AgentNativeOrganizationExecutor::nativeTokenFor($request, $principal);
        abort_unless($token && array_diff(self::definitions()[$tool]['nativeAbilities'], $token->abilities) === [], 403);
        foreach (self::requiredPermissions($tool) as $permission) {
            app(DomainApiAuthorization::class)->authorize($request, $permission);
        }

        return [$principal, (clone $request->user())->withAccessToken($token)];
    }

    private static function requiredPermissions(string $tool): array
    {
        $definition = self::definitions()[$tool];

        return [$definition['permission'], ...$definition['additionalPermissions']];
    }

    private static function preview(Request $request, Ticket $ticket, int $entryId, User $actor): array
    {
        $entry = $ticket->timeEntries()->whereNull('task_id')->findOrFail($entryId);
        $native = app(DeleteTicketTimeEntry::class)->preview($ticket, $entry, $actor);
        $native['entry'] = Arr::only((new TicketTimeEntryResource($entry))->resolve($request), [
            'id', 'ticket_id', 'user_id', 'type', 'work_date', 'minutes', 'invoice_text', 'billing_status', 'timebank_status',
        ]);
        $native['revision'] = AgentTicketTimeTools::revision($entry);

        return $native;
    }

    private static function delete(Request $request, array $args, stdClass $principal, User $actor, string $correlation, ?string $taskReference): array
    {
        $client = (int) $args['client_id'];
        $ticketId = (int) $args['ticket_id'];
        $ticket = AgentTicketTimeTools::ticket($client, $ticketId);
        $input = Arr::only($args, ['reason', 'preview_token', 'idempotency_key']);
        $input['idempotency_key'] = 'mcp:'.hash('sha256', $principal->id.':'.$input['idempotency_key']);
        $event = app(DeleteTicketTimeEntry::class)->handle($ticket, (int) $args['time_entry_id'], $actor, $input,
            function (Ticket $locked, User $nativeActor) use ($request, $client, $ticketId, $principal, $correlation, $taskReference): array {
                abort_unless((int) $locked->client_id === $client, 404);
                abort_if(array_key_exists('transfer_message_cutoff', $locked->metadata ?? []), 403);
                [$current, $actor] = self::authorize($request, self::DELETE, $client, $ticketId);
                abort_unless($current->id === $principal->id && (int) $actor->id === (int) $nativeActor->id
                    && (int) $actor->currentAccessToken()->id === (int) $nativeActor->currentAccessToken()->id, 403);

                return ['mcp_principal_id' => $current->id, 'mcp_client_id' => $client,
                    'mcp_correlation_id' => $correlation, 'mcp_task_reference' => $taskReference];
            });

        return self::receipt(AgentTicketTimeTools::ticket($client, $ticketId), (int) $event->id, $principal, $actor);
    }

    private static function receipt(Ticket $ticket, int $eventId, stdClass $principal, User $actor): array
    {
        $event = TicketEvent::query()->where('ticket_id', $ticket->id)->where('type', 'time_entry_deleted')
            ->where('actor_id', $actor->id)->where('metadata->mcp_principal_id', $principal->id)
            ->where('metadata->mcp_client_id', (int) $ticket->client_id)->findOrFail($eventId);

        return app(DeleteTicketTimeEntry::class)->receipt($ticket, $event, $actor);
    }

    private static function suggest(Request $request, int $client, int $ticketId, array $args): array
    {
        // Capture the authorized context while holding the customer's Ticket lock.
        // The configured provider sees this snapshot after the database lock is released.
        [$ticket, $actor] = DB::transaction(function () use ($request, $client, $ticketId): array {
            [, $actor] = self::authorize($request, self::SUGGEST, $client, $ticketId);
            $ticket = AgentTicketTimeTools::ticket($client, $ticketId, lock: true);
            if ($reason = app(TicketActionGuard::class)->reason($ticket, TicketAction::REGISTER_TIME, $actor)) {
                throw ValidationException::withMessages(['ticket' => $reason]);
            }
            $ticket->load(['status', 'client', 'messages.author',
                'contact' => fn ($contact) => $contact->whereHas('site', fn ($site) => $site->where('client_id', $client)),
                'timeEntries' => fn ($query) => $query->whereNull('task_id')->where('type', 'manual')->with('user')]);

            return [$ticket, $actor];
        });

        return app(DraftTicketTimeInvoiceText::class)->handle($ticket, $actor, Arr::only($args, ['existing_text', 'rate_key']));
    }
}
