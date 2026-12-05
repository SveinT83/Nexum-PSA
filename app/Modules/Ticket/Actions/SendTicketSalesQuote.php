<?php

namespace App\Modules\Ticket\Actions;

use App\Models\Core\User;
use App\Modules\Sales\Actions\EvaluateSalesQuoteApproval;
use App\Modules\Sales\Actions\RecalculateSalesQuoteVersion;
use App\Modules\Sales\Models\SalesActivity;
use App\Modules\Sales\Models\SalesQuoteVersion;
use App\Modules\Sales\Support\SalesQuotePresentation;
use App\Modules\Sales\Support\TicketQuotePdfEvidence;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketEvent;
use App\Modules\Ticket\Services\TicketActionGuard;
use App\Modules\Ticket\Support\TicketAction;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class SendTicketSalesQuote
{
    public function __construct(
        private readonly TicketActionGuard $guard,
        private readonly RecalculateSalesQuoteVersion $recalculate,
        private readonly EvaluateSalesQuoteApproval $approval,
        private readonly AddTicketMessage $addMessage,
        private readonly StoreTicketAttachment $attachments,
        private readonly SalesQuotePresentation $quotePresentation,
    ) {}

    public function handle(Ticket $ticket, array $data, User $actor)
    {
        if ($reason = $this->guard->reason($ticket, TicketAction::SEND_QUOTE, $actor)) {
            throw ValidationException::withMessages(['quote' => $reason]);
        }

        $ticket->loadMissing('salesContext.opportunity.currentQuoteVersion.quote');
        $version = $ticket->salesContext?->opportunity?->currentQuoteVersion;

        if (! $version || $version->status !== 'draft') {
            throw ValidationException::withMessages(['quote' => 'A current draft Ticket quote is required.']);
        }

        if ($ticket->client_id && ! $ticket->isPortalVisible()) {
            throw ValidationException::withMessages(['quote' => 'Publish the Ticket to the customer portal before sending the quote as a customer reply.']);
        }

        if ($version->lines()->count() < 1) {
            throw ValidationException::withMessages(['quote' => 'Add at least one quote line before sending.']);
        }

        $this->recalculate->handle($version);
        $approvalResult = $this->approval->handle($version);
        if ($approvalResult['required'] && $version->approval_status !== 'approved') {
            $version->forceFill([
                'approval_status' => 'pending',
                'approval_required_reasons' => $approvalResult['reasons'],
                'approval_policy_snapshot' => $approvalResult['policy'],
                'approval_requested_at' => $version->approval_requested_at ?: now(),
                'approval_requested_by' => $version->approval_requested_by ?: $actor->id,
                'approval_decided_at' => null,
                'approval_decided_by' => null,
                'approval_decision_note' => null,
            ])->save();

            throw ValidationException::withMessages(['quote' => 'Quote requires internal approval before sending.']);
        }

        $sent = DB::transaction(function () use ($ticket, $data, $actor, $version) {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            $context = $ticket->salesContext()->firstOrFail();
            $opportunity = $context->opportunity()->lockForUpdate()->firstOrFail();
            $version = SalesQuoteVersion::query()->with('quote')->lockForUpdate()->findOrFail($version->id);
            if ($version->status !== 'draft' || (int) $opportunity->current_quote_version_id !== $version->id
                || (int) $version->quote->opportunity_id !== $opportunity->id) {
                throw ValidationException::withMessages(['quote' => 'A current draft Ticket quote is required.']);
            }
            $version->quote->setRelation('opportunity', $opportunity->loadMissing(['client', 'primaryContact']));
            $version->loadMissing('lines');
            $alreadyArchived = $ticket->events()->where('type', 'sales_quote_sent')->where('after->quote_version_id', $version->id)->exists();
            $archiveCustomer = $alreadyArchived || (int) $context->quote_id !== $version->quote_id
                ? null
                : TicketQuotePdfEvidence::archiveCustomer($ticket, $opportunity, $version);
            $pdf = $this->renderPdf($version);
            $sha = hash('sha256', $pdf);
            $path = 'sales/quote-snapshots/'.$version->quote->quote_key.'/v'.$version->version_number.'-'.$sha.'.pdf';
            Storage::disk('local')->put($path, $pdf);

            $version->forceFill([
                'status' => 'sent',
                'sent_at' => now(),
                'updated_by' => $actor->id,
                'pdf_snapshot_disk' => 'local',
                'pdf_snapshot_path' => $path,
                'pdf_snapshot_sha256' => $sha,
            ])->save();
            $version->quote->forceFill(['status' => 'sent', 'current_version_id' => $version->id])->save();
            $opportunity = $version->quote->opportunity;
            $opportunity->forceFill([
                'status' => 'quote_sent',
                'probability_percent' => 50,
                'weighted_value_ex_vat' => round((float) $version->total_ex_vat * 0.5, 2),
                'current_quote_version_id' => $version->id,
            ])->save();

            $url = route('sales.quotes.public.view', $version->secure_token);
            $body = trim((string) ($data['body'] ?? ''));
            $body .= ($body === '' ? '' : "\n\n").'Quote '.$version->quote->quote_key.' v'.$version->version_number
                .' totals '.number_format((float) $version->total_ex_vat, 2, '.', ' ').' NOK ex VAT.'
                ."\nReview and accept: ".$url;

            $message = $this->addMessage->handle($ticket, [
                'type' => 'customer_reply',
                'visibility' => 'public',
                'subject' => $data['subject'] ?? 'Quote '.$version->quote->quote_key.' for '.$ticket->ticket_key,
                'body' => $body,
                'reply_intent' => TicketAction::CUSTOMER_UPDATE,
                'reply_contact_id' => $data['reply_contact_id'] ?? $ticket->contact_id,
                'cc' => $data['cc'] ?? null,
                'suppress_workflow_trigger' => true,
                'metadata' => [
                    'quote_version_id' => $version->id,
                    'quote_key' => $version->quote->quote_key,
                    'secure_quote_url' => $url,
                ],
            ], $actor);

            $attachment = $this->attachments->fromContent(
                $message,
                $version->quote->quote_key.'-v'.$version->version_number.'.pdf',
                $pdf,
                'application/pdf',
                $actor,
                'sales_quote_snapshot',
            );

            SalesActivity::query()->create([
                'opportunity_id' => $opportunity->id,
                'actor_id' => $actor->id,
                'type' => 'quote_sent_from_ticket',
                'subject' => 'Quote sent from Ticket',
                'body' => 'Quote sent as Ticket reply with immutable PDF and acceptance link.',
                'metadata' => ['ticket_id' => $ticket->id, 'ticket_message_id' => $message->id, 'quote_version_id' => $version->id],
            ]);

            TicketEvent::query()->create([
                'ticket_id' => $ticket->id,
                'actor_id' => $actor->id,
                'type' => 'sales_quote_sent',
                'message' => 'Sales quote sent for customer approval.',
                'after' => [
                    'quote_version_id' => $version->id,
                    'ticket_message_id' => $message->id,
                    'attachment_id' => $attachment->id,
                    'pdf_sha256' => $sha,
                ] + ($archiveCustomer === null ? [] : [TicketQuotePdfEvidence::ARCHIVE_CUSTOMER => $archiveCustomer]),
            ]);

            return $version->refresh();
        });

        app(ApplyTicketWorkflowActionTrigger::class)->handle($ticket->refresh(), TicketAction::SEND_QUOTE, $actor);

        return $sent;
    }

    private function renderPdf($version): string
    {
        $html = view('sales::Public.quote-pdf', [
            'version' => $version,
            'opportunity' => $version->quote->opportunity,
            'quotePresentation' => $this->quotePresentation->forVersion($version),
        ])->render();
        $dompdf = new Dompdf(['isRemoteEnabled' => true]);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4');
        $dompdf->render();

        return $dompdf->output();
    }
}
