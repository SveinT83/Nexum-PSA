<?php

namespace App\Modules\Integration\Support;

use App\Models\Core\User;
use App\Modules\Ticket\Controllers\Api\V1\TicketEmailDraftApiController;
use App\Modules\Ticket\Models\Ticket;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use stdClass;

final class AgentTicketReplyDraft
{
    public const PACKAGE = 'ticket_mail_reply_draft';

    public const TOOL = 'nexum.mail.prepare_ticket_reply_draft';

    private const PATH = '/api/v1/tickets/{ticket}/email-relationships/{relationship}/reply-draft';

    public const MODES = ['reply', 'reply_all'];

    public static function operation(): array
    {
        return [
            'method' => 'POST',
            'path' => self::PATH,
            'routeName' => 'api.v1.tickets.email-relationships.reply-draft',
            'action' => TicketEmailDraftApiController::class.'@prepare',
            'nativeAbilities' => ['tickets.email-drafts.create', 'email.drafts.write'],
            'permission' => 'ticket.reply_customer',
            'additionalPermissions' => ['ticket.view'],
            'parameters' => [
                ['in' => 'path', 'name' => 'ticket', 'required' => true],
                ['in' => 'path', 'name' => 'relationship', 'required' => true],
            ],
            'requestMedia' => ['application/json'],
        ];
    }

    public static function definitions(): array
    {
        return [self::TOOL => [
            'pack' => self::PACKAGE,
            'principal_kinds' => ['employee'],
            'permission' => self::operation()['permission'],
            'nativeAuthorization' => true,
            'write' => true,
            'fields' => ['client_id' => 'id', 'ticket_id' => 'id', 'relationship_id' => 'id',
                'mode' => 'ticket_mail_reply_mode', 'idempotency_key' => 'uuid'],
            'description' => 'Prepare a local Nexum Mail reply or reply-all draft for the specified customer-facing ticket thread. This does not send it. Supply a stable idempotency UUID and an explicit grant for the ticket. Returns the persisted draft and communication metadata.',
        ]];
    }

    public static function nativeOperations(): array
    {
        return [self::TOOL => ['method' => 'POST', 'path' => self::PATH, 'parity' => ['status' => 'partial',
            'evidence' => 'Original Ticket draft preparation and employee receipt replay with the same employee PAT, current Mail View and Send, and an explicit customer and ticket grant. Requires a customer-facing thread exclusive to the ticket and omits composer links.']]];
    }

    public static function grants(stdClass $principal): Builder
    {
        return AgentAccessIdentity::grants($principal)->where('tool', self::TOOL)->where('object_id', '>', 0);
    }

    public static function authorize(Request $request, array $args): Ticket
    {
        $principal = app(AgentAccessIdentity::class)->require($request, lock: true);
        $client = (int) $args['client_id'];
        $ticketId = (int) $args['ticket_id'];
        abort_unless(AgentNativeOrganizationExecutor::canInvoke($request, $principal, self::operation())
            && self::grants($principal)->where('client_id', $client)->where('object_id', $ticketId)->lockForUpdate()->first(), 403);

        // Match the lock order used by native draft preparation before checking its customer binding.
        User::query()->lockForUpdate()->findOrFail($principal->user_id);
        $ticket = Ticket::query()->where('client_id', $client)->lockForUpdate()->findOrFail($ticketId);
        AgentTicketRecords::assertMailOwnership($ticket);
        AgentTicketRecords::exclusiveCustomerMailThreads($ticket)->lockForUpdate()->findOrFail($args['relationship_id']);

        return $ticket;
    }

    public static function project(array $body): array
    {
        abort_unless(is_array($body['data'] ?? null), 502);

        return ['data' => Arr::only($body['data'], [
            'id', 'public_id', 'ticket_id', 'relationship_id', 'source_placement_id', 'draft_public_id',
            'draft_scope', 'draft_version', 'operation_kind', 'state', 'version',
        ])];
    }
}
