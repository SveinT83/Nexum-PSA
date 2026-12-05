<?php

namespace App\Modules\Sales\Support;

use App\Modules\Sales\Models\SalesOpportunity;
use App\Modules\Sales\Models\SalesQuoteVersion;
use App\Modules\Ticket\Models\Ticket;

final class TicketQuotePdfEvidence
{
    public const CUSTOMER_REVISION = 'ticket_pdf_customer_revision';

    public const ARCHIVE_CUSTOMER = 'pdf_customer_id';

    private const DRAFT = 'ticket_pdf_draft_origin';

    public static function recordDraft(Ticket $ticket, SalesOpportunity $opportunity, SalesQuoteVersion $version, ?SalesQuoteVersion $previous): void
    {
        $origin = self::origin($ticket, $opportunity);
        if ($origin !== null && $version->id !== $previous?->id
            && ($previous === null || ($previous->snapshots[self::DRAFT] ?? null) == $origin)) {
            $version->forceFill(['snapshots' => array_merge($version->snapshots ?? [], [self::DRAFT => $origin])])->save();
        }
    }

    public static function archiveCustomer(Ticket $ticket, SalesOpportunity $opportunity, SalesQuoteVersion $version): ?int
    {
        $origin = self::origin($ticket, $opportunity);
        if ($origin === null || ($version->snapshots[self::DRAFT] ?? null) != $origin
            || $version->pdf_snapshot_disk !== null || $version->pdf_snapshot_path !== null || $version->pdf_snapshot_sha256 !== null) {
            return null;
        }

        return $origin['client_id'];
    }

    private static function origin(Ticket $ticket, SalesOpportunity $opportunity): ?array
    {
        if (! $ticket->client_id || (int) $ticket->client_id !== (int) $opportunity->client_id
            || array_key_exists('transfer_message_cutoff', $ticket->metadata ?? [])) {
            return null;
        }

        return ['ticket_id' => (int) $ticket->id, 'client_id' => (int) $ticket->client_id,
            'customer_revision' => $opportunity->metadata[self::CUSTOMER_REVISION] ?? null];
    }
}
