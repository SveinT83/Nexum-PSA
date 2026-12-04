<?php

namespace App\Modules\Integration\Support;

use App\Modules\Email\Models\EmailAccount;
use App\Modules\Email\Models\EmailMailboxPlacement;
use App\Modules\Email\Resources\Api\V1\EmailMailboxPlacementResource;
use App\Modules\Email\Services\MailboxAccess;
use App\Modules\Email\Support\EmailApiAccess;
use App\Modules\Ticket\Models\Ticket;
use Illuminate\Http\Request;

final class AgentTicketMailbox
{
    public static function definitions(): array
    {
        $base = ['permission' => 'email.inbox_view', 'pack' => 'mail', 'principal_kinds' => ['employee']];
        $scope = ['client_id' => 'id', 'ticket_id' => 'id'];
        $page = ['after' => 'cursor?', 'limit' => 'limit?'];
        return [
            'nexum.mail.ticket_placements' => $base + ['fields' => $scope + $page, 'description' => 'Find shared-mailbox messages linked to a granted ticket. Returns placement and conversation IDs and subjects.'],
            'nexum.mail.placement' => $base + ['fields' => $scope + ['placement_id' => 'id'], 'description' => 'Read one shared-mailbox message on this ticket using your current mailbox access.'],
            'nexum.mail.placement_thread' => $base + ['fields' => $scope + ['placement_id' => 'id'] + $page, 'description' => 'Read messages linked to this ticket in the same accessible shared-mailbox conversation as the specified placement.'],
            'nexum.mail.ticket_conversation' => $base + ['fields' => $scope + ['conversation_id' => 'id'] + $page, 'description' => 'Page through shared-mailbox messages from one conversation that belong to this ticket.'],
        ];
    }

    public static function nativeOperations(): array
    {
        $routes = [
            'ticket_placements' => 'conversations', 'placement' => 'placements/{placement}',
            'placement_thread' => 'placements/{placement}/conversation', 'ticket_conversation' => 'conversations/{conversation}',
        ];
        $mappings = [];
        foreach ($routes as $name => $path) {
            $mappings['nexum.mail.'.$name] = ['method' => 'GET', 'path' => '/api/v1/email/mailbox/'.$path, 'parity' => ['status' => 'partial',
                'evidence' => 'Active employee, shared mailbox, explicit ticket grant and current ticket-linked source placements only.']];
        }
        return $mappings;
    }

    public static function read(string $tool, Ticket $ticket, array $args, Request $request): array
    {
        AgentTicketRecords::assertMailOwnership($ticket);
        app(DomainApiAuthorization::class)->authorize($request, 'ticket.view');
        $access = app(EmailApiAccess::class);
        $actor = $access->reader($request);
        $accounts = app(MailboxAccess::class)->scopeAccounts(EmailAccount::query()->where('account_kind', EmailAccount::KIND_SHARED), $actor);
        $placements = EmailMailboxPlacement::query()->whereIn('account_id', $accounts->select('id'))
            ->where('local_state', EmailMailboxPlacement::LOCAL_ACTIVE)->whereNull('provider_missing_at')
            ->whereHas('message', fn ($q) => $q->where('ticket_id', $ticket->id)->whereColumn('email_messages.account_id', 'email_mailbox_placements.account_id'));
        $detail = $tool !== 'nexum.mail.ticket_placements';
        $project = static function (EmailMailboxPlacement $placement) use ($access, $request, $detail): array {
            $source = $access->placement($request, $placement);
            $result = (new EmailMailboxPlacementResource($source, $detail))->resolve($request);
            return \Illuminate\Support\Arr::only($result, ['id', 'account_id', 'conversation_id', 'source_message_id', 'subject', 'from_name', 'from_email', 'received_at', 'message']);
        };
        if (isset($args['placement_id'])) {
            $placement = (clone $placements)->findOrFail($args['placement_id']);
            if ($tool === 'nexum.mail.placement') {
                return $project($placement);
            }
            $access->placement($request, $placement);
            $placements->where('account_id', $placement->account_id);
            if ($placement->email_conversation_id === null) {
                $placements->whereKey($placement->id);
            } else {
                $placements->where('email_conversation_id', $placement->email_conversation_id);
            }
        } elseif (isset($args['conversation_id'])) {
            $placements->where('email_conversation_id', $args['conversation_id']);
            abort_unless((clone $placements)->exists(), 404);
        }

        return AgentRecordPage::read($placements, [], $args, $project);
    }
}
