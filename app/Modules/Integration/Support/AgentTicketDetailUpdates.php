<?php

namespace App\Modules\Integration\Support;

use App\Modules\Ticket\Controllers\Api\V1\TicketController;
use App\Modules\Ticket\Models\Ticket;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use stdClass;

final class AgentTicketDetailUpdates
{
    public const PACKAGE = 'ticket_detail_updates';
    public const UPDATE = 'nexum.tickets.update_details';

    private const ACCESS = ['pack' => self::PACKAGE, 'principal_kinds' => ['employee'],
        'permission' => 'ticket.update', 'nativeAuthorization' => true, 'nativeAbilities' => ['tickets.update']];

    public static function commands(): array
    {
        return [self::UPDATE => self::ACCESS + ['openWorld' => true,
            'fields' => ['ticket_id' => 'id', 'expected_revision' => 'revision', 'subject' => 'site_text?', 'description' => 'nullable_note?'],
            'description' => 'Edit the subject or description of the granted ticket using the current revision from tickets.get. Use null to clear description. An omitted subject or description stays unchanged. Requires a Nexum API token with tickets.update. Native workflow and assignment rules still apply.']];
    }

    public static function operation(): array
    {
        return self::ACCESS + ['method' => 'PATCH', 'path' => '/api/v1/tickets/{ticket}', 'routeName' => 'api.v1.tickets.update',
            'action' => TicketController::class.'@update', 'requestMedia' => ['application/json'],
            'parameters' => [['in' => 'path', 'name' => 'ticket', 'required' => true]]];
    }

    public static function nativeOperations(): array
    {
        $operation = self::operation();

        return [self::UPDATE => array_map(static fn (string $method): array => ['method' => $method, 'path' => $operation['path'],
            'parity' => ['status' => 'partial', 'evidence' => 'PUT and PATCH share the native Ticket update handler and omitted-field semantics. MCP uses the original employee scope and workflow to update subject and description only.']], ['PATCH', 'PUT'])];
    }

    public static function nativeFilterDefinitions(): array
    {
        return array_fill_keys([self::UPDATE, self::UPDATE.'_receipt'], true);
    }

    public static function grants(stdClass $principal, string $tool): Builder
    {
        return AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('object_id', '>', 0);
    }

    public static function authorize(Request $request, stdClass $principal, string $tool, int $client, int $ticket): Ticket
    {
        $grants = static fn (string $name): Builder => self::grants($principal, $name)->where('client_id', $client)->where('object_id', $ticket);
        abort_unless(AgentNativeOrganizationExecutor::canInvoke($request, $principal, self::ACCESS)
            && $grants($tool)->exists() && ($tool === self::UPDATE || $grants(self::UPDATE)->exists()), 403);

        return AgentTicketTimeTools::ticket($client, $ticket, lock: true);
    }
}
