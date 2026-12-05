<?php

namespace App\Modules\Integration\Support;

use App\Modules\Ticket\Actions\ClassifyTicketWorkflowEvidence;
use App\Modules\Ticket\Actions\DecideTicketWorkflowReview;
use App\Modules\Ticket\Actions\DeleteTicketPlannedLine;
use App\Modules\Ticket\Actions\EscalateTicketWorkflow;
use App\Modules\Ticket\Actions\RequestTicketWorkflowReview;
use App\Modules\Ticket\Actions\StoreTicketPlannedLine;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketMessage;
use App\Modules\Ticket\Services\TicketMutationScopeGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use stdClass;

final class AgentWorkflowCommands
{
    public static function definitions(): array
    {
        $base = ['pack' => 'service'];
        $target = ['ticket_id' => 'id', 'expected_revision' => 'revision'];

        return [
            'nexum.tickets.request_workflow_review' => $base + [
                'permission' => 'ticket.review_request',
                'description' => 'Request independent senior review for a ticket. Supply the current revision from tickets.workflow_options.',
                'fields' => $target + ['gate_key' => 'transition?', 'assigned_reviewer_id' => 'id?', 'comment' => 'reason?'],
            ],
            'nexum.tickets.decide_workflow_review' => $base + [
                'permission' => 'ticket.review_senior',
                'description' => 'Record an approved or sent_back decision on a pending review. A sent_back decision requires a comment. Supply the current ticket revision.',
                'fields' => $target + ['review_id' => 'id', 'decision' => 'transition', 'comment' => 'reason?'],
            ],
            'nexum.tickets.classify_workflow_evidence' => $base + [
                'permission' => 'ticket.evidence_classify',
                'description' => 'Classify an accessible message or local attachment as customer_response, signature or manual_approval. Customer response requires an inbound customer reply from email or the customer portal. Supply the current ticket revision and source_type of message or attachment.',
                'fields' => $target + ['source_type' => 'transition', 'source_id' => 'id', 'evidence_type' => 'transition',
                    'scope_key' => 'site_text?', 'subject_name' => 'site_text?', 'evidenced_at' => 'date?', 'comment' => 'reason?'],
            ],
            'nexum.tickets.escalate_workflow' => $base + [
                'permission' => 'ticket.workflow_escalate',
                'description' => 'Escalate a ticket with a currently available native workflow path. Supply the current revision and the exact path key.',
                'fields' => $target + ['path_key' => 'transition', 'reason' => 'reason?'],
            ],
            'nexum.tickets.create_manual_planned_line' => $base + [
                'permission' => 'ticket.plan_cost',
                'description' => 'Add a manual planned line using the native quote and review lifecycle. This does not reserve stock or post a charge. Use the current ticket revision.',
                'fields' => $target + ['name' => 'site_text', 'description' => 'reason?', 'quantity' => 'quote_quantity',
                    'unit' => 'transition?', 'unit_cost_ex_vat' => 'quote_amount?', 'unit_price_ex_vat' => 'quote_amount?', 'vat_rate' => 'quote_vat?'],
            ],
            'nexum.tickets.delete_manual_planned_line' => $base + [
                'permission' => 'ticket.plan_cost',
                'description' => 'Delete one unapproved manual planned line from a granted ticket. Use the current ticket revision.',
                'fields' => $target + ['planned_line_id' => 'id'],
            ],
        ];
    }

    public static function nativeOperations(): array
    {
        return [
            'nexum.tickets.request_workflow_review' => ['method' => 'POST', 'path' => '/api/v1/tickets/{ticket}/workflow-reviews'],
            'nexum.tickets.decide_workflow_review' => ['method' => 'POST', 'path' => '/api/v1/tickets/{ticket}/workflow-reviews/{review}/decision'],
            'nexum.tickets.classify_workflow_evidence' => ['method' => 'POST', 'path' => '/api/v1/tickets/{ticket}/workflow-evidence'],
            'nexum.tickets.escalate_workflow' => ['method' => 'POST', 'path' => '/api/v1/tickets/{ticket}/workflow-escalations/{pathKey}'],
            'nexum.tickets.create_manual_planned_line' => ['method' => 'POST', 'path' => '/api/v1/tickets/{ticket}/planned-lines'],
            'nexum.tickets.delete_manual_planned_line' => ['method' => 'DELETE', 'path' => '/api/v1/tickets/{ticket}/planned-lines/{plannedLine}'],
        ];
    }

    public static function execute(string $name, array $args, Request $request, stdClass $principal): Model
    {
        $ticket = Ticket::query()->where('client_id', $args['client_id'])->lockForUpdate()->findOrFail($args['ticket_id']);
        app(TicketMutationScopeGuard::class)->assert($ticket);
        // This workflow history has no immutable customer provenance after a transfer.
        abort_if(array_key_exists('transfer_message_cutoff', $ticket->metadata ?? []), 403);
        abort_unless(hash_equals(AgentTicketCommands::revision($ticket), $args['expected_revision']), 409);
        $actor = $request->user();

        return match ($name) {
            'nexum.tickets.request_workflow_review' => app(RequestTicketWorkflowReview::class)->handle($ticket,
                array_intersect_key($args, array_flip(['gate_key', 'assigned_reviewer_id', 'comment'])), $actor),
            'nexum.tickets.decide_workflow_review' => app(DecideTicketWorkflowReview::class)->handle(
                $ticket->workflowReviews()->findOrFail($args['review_id']), $args['decision'], $args['comment'] ?? null, $actor),
            'nexum.tickets.classify_workflow_evidence' => self::classify($ticket, $args, $request, $principal),
            'nexum.tickets.escalate_workflow' => app(EscalateTicketWorkflow::class)->handle($ticket, $args['path_key'],
                ['reason' => $args['reason'] ?? null], $actor, ruleEventSourceChannel: 'api', ruleEventSourceAction: 'agent_access'),
            'nexum.tickets.create_manual_planned_line' => self::createManualPlannedLine($ticket, $args, $request),
            'nexum.tickets.delete_manual_planned_line' => self::deleteManualPlannedLine($ticket, $args['planned_line_id'], $request),
        };
    }

    private static function createManualPlannedLine(Ticket $ticket, array $args, Request $request): Model
    {
        $data = array_intersect_key($args, array_flip(['name', 'description', 'quantity', 'unit', 'unit_cost_ex_vat', 'unit_price_ex_vat', 'vat_rate']));
        if (isset($data['unit']) && mb_strlen($data['unit']) > 50) {
            throw ValidationException::withMessages(['unit' => 'The unit must not exceed 50 characters.']);
        }

        return app(StoreTicketPlannedLine::class)->handle($ticket, $data, $request->user());
    }

    private static function deleteManualPlannedLine(Ticket $ticket, int $lineId, Request $request): Model
    {
        $line = $ticket->plannedLines()->where('source_type', 'custom')->whereNull('storage_item_id')->lockForUpdate()->findOrFail($lineId);
        app(DeleteTicketPlannedLine::class)->handle($ticket, $line, $request->user());

        return $line;
    }

    private static function classify(Ticket $ticket, array $args, Request $request, stdClass $principal): Model
    {
        $type = $args['source_type'];
        if (! in_array($type, ['message', 'attachment'], true)) {
            throw ValidationException::withMessages(['source_type' => 'Evidence source must be a Ticket message or attachment.']);
        }
        $tool = $type === 'message' ? 'nexum.tickets.conversation' : 'nexum.tickets.attachment';
        abort_unless($request->user()->checkPermissionTo('ticket.view', 'web')
            && AgentAccessIdentity::allows($principal, $tool, $ticket->client_id, $ticket->id), 403);
        $messageTypes = ['internal_note', 'customer_reply'];
        $sources = $type === 'message' ? $ticket->messages()->whereIn('type', $messageTypes)
            : $ticket->attachments()->whereNull('email_attachment_id')->whereHas('message',
                fn (Builder $message) => $message->where('ticket_id', $ticket->id)->whereIn('type', $messageTypes));
        $source = $sources->findOrFail($args['source_id']);
        if ($args['evidence_type'] === 'customer_response' && $source instanceof TicketMessage
            && ($source->type !== 'customer_reply' || $source->visibility !== 'public'
                || ! in_array($source->author_type, TicketMessage::CUSTOMER_REPLY_AUTHOR_TYPES, true))) {
            throw ValidationException::withMessages(['source_id' => 'Customer response evidence requires an inbound customer reply.']);
        }
        $data = array_intersect_key($args, array_flip(['source_type', 'source_id', 'evidence_type', 'scope_key', 'subject_name', 'evidenced_at', 'comment']));

        return app(ClassifyTicketWorkflowEvidence::class)->handle($ticket, $data, $request->user());
    }
}
