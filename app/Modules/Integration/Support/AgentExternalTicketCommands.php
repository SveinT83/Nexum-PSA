<?php

namespace App\Modules\Integration\Support;

use App\Modules\Relationship\Models\NexumRelationship;
use App\Modules\Ticket\Actions\EscalateTicketRelationshipViaApi;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class AgentExternalTicketCommands
{
    public const PACKAGE = 'relationship_dispatch';

    public const ESCALATE = 'nexum.tickets.escalate_relationship';

    public const RECEIPT = self::ESCALATE.'_receipt';

    public const DESTINATION = 'nexum.relationships.outbound_destination';

    public static function definitions(): array
    {
        $base = ['permission' => 'relationships.escalate', 'pack' => self::PACKAGE];
        $destination = ['client_id' => 'id', 'relationship_id' => 'id'];
        $operation = $destination + ['ticket_id' => 'id', 'idempotency_key' => 'uuid'];

        return [
            self::ESCALATE => $base + [
                'description' => 'Send the customer-visible ticket summary to one explicitly authorized relationship destination. Requires individual grants for both the ticket and destination. Reuse the same key and read back an unresolved receipt before any repeat.',
                'fields' => $operation,
                'write' => true,
            ],
            self::RECEIPT => $base + [
                'description' => 'Read your own outbound escalation receipt by the original ticket, destination and idempotency key. An unresolved outcome still needs reconciliation.',
                'fields' => $operation,
            ],
            self::DESTINATION => $base + [
                'description' => 'Read the name and current status of one granted outbound relationship destination for this customer.',
                'fields' => $destination,
            ],
        ];
    }

    public static function nativeOperations(): array
    {
        return [self::ESCALATE => ['method' => 'POST', 'path' => '/api/v1/tickets/{ticket}/relationships/escalate']];
    }

    public static function destination(int $clientId, int $relationshipId): NexumRelationship
    {
        return NexumRelationship::query()->where('client_id', $clientId)->active()->ticketCapable()->findOrFail($relationshipId);
    }

    public static function visible(Request $request, stdClass $principal, string $name): bool
    {
        $grant = AgentAccessIdentity::grants($principal)->where('tool', $name)->where('object_id', '>', 0);
        if ($name === self::DESTINATION) {
            return $grant->exists();
        }

        $destinations = AgentAccessIdentity::grants($principal)->select('client_id')
            ->where('tool', self::DESTINATION)->where('object_id', '>', 0);

        return self::permitted($request, $principal, 'ticket.view') && $grant->whereIn('client_id', $destinations)->exists();
    }

    public static function readDestination(stdClass $principal, array $args): array
    {
        $client = (int) $args['client_id'];
        $relationship = (int) $args['relationship_id'];
        self::requireGrant($principal, self::DESTINATION, $client, $relationship);

        return self::destination($client, $relationship)->only(['id', 'name', 'direction', 'status', 'health_status']);
    }

    public static function readReceipt(Request $request, array $args): array
    {
        $client = (int) $args['client_id'];
        $ticketId = (int) $args['ticket_id'];
        $relationshipId = (int) $args['relationship_id'];
        $principal = self::authorize($request, $client, $ticketId, $relationshipId);
        $ticket = Ticket::query()->where('client_id', $client)->findOrFail($ticketId);
        abort_if(array_key_exists('transfer_message_cutoff', $ticket->metadata ?? []), 403);
        NexumRelationship::query()->where('client_id', $client)->findOrFail($relationshipId);
        $receipt = TicketEvent::query()->where('ticket_id', $ticketId)->where('actor_id', $principal->user_id)
            ->where('type', 'api_relationship_escalation')->where('metadata->relationship_id', $relationshipId)
            ->where('metadata->mcp_principal_id', $principal->id)
            ->where('metadata->request_key_hash', hash('sha256', self::nativeKey($principal, $args['idempotency_key'])))->first();

        return $receipt ? self::projectReceipt($receipt, $ticketId, $relationshipId) : ['operation_status' => 'not_found'];
    }

    public static function dispatch(Request $request, array $args, string $correlation): array
    {
        $client = (int) $args['client_id'];
        $relationshipId = (int) $args['relationship_id'];
        $ticketId = (int) $args['ticket_id'];
        $principal = self::authorize($request, $client, $ticketId, $relationshipId);
        $ticket = Ticket::query()->where('client_id', $client)->findOrFail($ticketId);
        abort_if(array_key_exists('transfer_message_cutoff', $ticket->metadata ?? []), 403);
        self::destination($client, $relationshipId);

        // The native TicketEvent reservation must commit before the provider call starts.
        abort_if(DB::transactionLevel() !== 0, 503);
        $data = ['relationship_id' => $relationshipId, 'idempotency_key' => self::nativeKey($principal, $args['idempotency_key'])];
        $receipt = app(EscalateTicketRelationshipViaApi::class)->handle($ticket, $request->user(), $data, $client,
            authorizeReservation: function () use ($request, $client, $ticketId, $relationshipId, $principal): void {
                $current = self::authorize($request, $client, $ticketId, $relationshipId, true);
                abort_unless($current->id === $principal->id, 403);
            },
            authorizeDispatch: function (Ticket $source, NexumRelationship $destination) use ($request, $client, $ticketId, $relationshipId, $principal): bool {
                try {
                    $current = self::authorize($request, $client, $ticketId, $relationshipId);
                } catch (HttpExceptionInterface) {
                    return false;
                }

                return $current->id === $principal->id && ! $source->trashed() && (int) $source->client_id === $client
                    && (int) $destination->client_id === $client && ! array_key_exists('transfer_message_cutoff', $source->metadata ?? []);
            }, mcpPrincipalId: $principal->id);

        $status = data_get($receipt->metadata, 'operation_status');
        Log::info('agent_access.external_ticket', ['principal' => $principal->id, 'user_id' => $principal->user_id,
            'client_id' => $client, 'ticket_id' => $ticketId, 'relationship_id' => $relationshipId,
            'receipt_id' => $receipt->id, 'correlation_id' => $correlation, 'result' => $status]);

        return self::projectReceipt($receipt, $ticketId, $relationshipId);
    }

    private static function nativeKey(stdClass $principal, string $key): string
    {
        return 'mcp:'.hash('sha256', $principal->id.':'.strtolower($key));
    }

    private static function projectReceipt(TicketEvent $receipt, int $ticket, int $relationship): array
    {
        return ['receipt_id' => $receipt->id, 'ticket_id' => $ticket, 'relationship_id' => $relationship,
            'operation_status' => data_get($receipt->metadata, 'operation_status'), 'safe_reason_code' => data_get($receipt->metadata, 'safe_reason_code')];
    }

    private static function authorize(Request $request, int $client, int $ticket, int $relationship, bool $lock = false): stdClass
    {
        $principal = app(AgentAccessIdentity::class)->require($request, $lock);
        foreach (['ticket.view', 'relationships.escalate'] as $permission) {
            abort_unless(self::permitted($request, $principal, $permission), 403);
        }
        self::requireGrant($principal, self::ESCALATE, $client, $ticket);
        self::requireGrant($principal, self::DESTINATION, $client, $relationship);

        return $principal;
    }

    private static function permitted(Request $request, stdClass $principal, string $permission): bool
    {
        return $principal->kind === 'agent' ? $request->user()->checkPermissionTo($permission, 'web')
            : app(DomainApiAuthorization::class)->permits($request, $permission);
    }

    private static function requireGrant(stdClass $principal, string $tool, int $client, int $object): void
    {
        abort_unless(AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('client_id', $client)->where('object_id', $object)->exists(), 403);
    }
}
