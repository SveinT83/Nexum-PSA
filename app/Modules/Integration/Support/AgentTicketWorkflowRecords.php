<?php

namespace App\Modules\Integration\Support;

use App\Modules\Ticket\Models\Ticket;
use Illuminate\Database\Eloquent\Model;

final class AgentTicketWorkflowRecords
{
    private const REVIEWS = ['id', 'ticket_id', 'state_key', 'gate_key', 'status', 'decided_at', 'invalidated_at', 'created_at'];

    private const EVIDENCE = ['id', 'ticket_id', 'evidence_type', 'source_type', 'evidenced_at', 'invalidated_at', 'created_at'];

    public static function definitions(): array
    {
        $base = ['permission' => 'ticket.view', 'pack' => 'service'];
        $ticket = ['client_id' => 'id', 'ticket_id' => 'id'];
        $page = $ticket + ['after' => 'cursor?', 'limit' => 'limit?'];

        return [
            'nexum.tickets.workflow_reviews' => $base + [
                'description' => 'List workflow review status and decision dates for a granted ticket. Use next_after as after for the next page.',
                'fields' => $page,
            ],
            'nexum.tickets.workflow_review' => $base + [
                'description' => 'Read the status and decision dates of one workflow review on a granted ticket.',
                'fields' => $ticket + ['review_id' => 'id'],
            ],
            'nexum.tickets.workflow_evidence' => $base + [
                'description' => 'List classification metadata for workflow evidence on a granted ticket. Use next_after as after for the next page.',
                'fields' => $page,
            ],
            'nexum.tickets.workflow_evidence_record' => $base + [
                'description' => 'Read classification metadata for one workflow evidence record on a granted ticket.',
                'fields' => $ticket + ['evidence_id' => 'id'],
            ],
        ];
    }

    public static function read(string $name, Ticket $ticket, array $args): array
    {
        // Workflow history does not identify the customer at the time of the event.
        abort_if(array_key_exists('transfer_message_cutoff', $ticket->metadata ?? []), 403);

        [$relation, $fields, $idField] = match ($name) {
            'nexum.tickets.workflow_reviews' => [$ticket->workflowReviews(), self::REVIEWS, null],
            'nexum.tickets.workflow_review' => [$ticket->workflowReviews(), self::REVIEWS, 'review_id'],
            'nexum.tickets.workflow_evidence' => [$ticket->workflowEvidence(), self::EVIDENCE, null],
            'nexum.tickets.workflow_evidence_record' => [$ticket->workflowEvidence(), self::EVIDENCE, 'evidence_id'],
        };
        $query = $relation->getQuery()->select($fields)->reorder();
        $project = static fn (Model $record): array => $record->only($fields);

        if ($idField !== null) {
            return $project($query->findOrFail($args[$idField]));
        }

        return AgentRecordPage::read($query, [], $args, $project);
    }
}
