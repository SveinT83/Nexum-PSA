<?php

namespace App\Modules\Integration\Support;

use App\Modules\Sales\Models\SalesQuoteVersion;
use App\Modules\Sales\Support\SalesApiAccess;
use App\Modules\Sales\Support\TicketQuotePdfEvidence;
use App\Modules\Ticket\Models\TicketSalesContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use stdClass;

final class AgentSalesQuotePdf
{
    public const TOOL = 'nexum.quotes.download_pdf';

    private const MAX_BYTES = 12 * 1024 * 1024;

    public static function definition(): array
    {
        return ['permission' => 'sales.view', 'pack' => 'sales', 'principal_kinds' => ['employee'],
            'fields' => ['client_id' => 'id', 'opportunity_id' => 'id', 'version_id' => 'id', 'offset' => 'cursor?'],
            'description' => 'Read a base64 chunk of the original locally archived Ticket quote PDF for this granted opportunity and customer. Also requires access to the source ticket. Start at offset 0 and follow next_offset. Only customer-attested PDFs up to 12 MiB are available.'];
    }

    public static function nativeOperations(): array
    {
        return [self::TOOL => ['method' => 'GET', 'path' => '/api/v1/sales/opportunities/{opportunity}/quote/versions/{version}/pdf',
            'parity' => ['status' => 'partial', 'evidence' => 'Exact locally archived Ticket PDF bytes for the attested and current customer, with independent Ticket and Sales authorization. Historical unproven PDFs, on-demand rendering and remote fetch are excluded.']]];
    }

    public static function read(array $args, Request $request, stdClass $principal): array
    {
        SalesApiAccess::authorize($request, 'sales.view');
        app(DomainApiAuthorization::class)->authorize($request, 'ticket.view');
        $client = (int) $args['client_id'];
        $context = TicketSalesContext::query()->where('opportunity_id', $args['opportunity_id'])->firstOrFail();
        abort_unless(AgentAccessIdentity::allows($principal, 'nexum.tickets.get', $client, (int) $context->ticket_id), 403);
        $ticket = $context->ticket()->where('client_id', $client)->lockForUpdate()->firstOrFail();
        abort_if(array_key_exists('transfer_message_cutoff', $ticket->metadata ?? []), 403);
        $opportunity = $context->opportunity()->where('client_id', $client)->lockForUpdate()->firstOrFail();
        $version = SalesQuoteVersion::query()->with('quote')->where('quote_id', $context->quote_id)
            ->whereHas('quote', fn ($query) => $query->where('opportunity_id', $opportunity->id))->findOrFail($args['version_id']);

        $sha = $version->pdf_snapshot_sha256;
        $key = $version->quote->quote_key;
        abort_unless($version->pdf_snapshot_disk === 'local' && is_string($sha) && preg_match('/\A[a-f0-9]{64}\z/', $sha)
            && is_string($key) && preg_match('/\AQ-[0-9]{4}-[A-Z0-9]{6}\z/', $key), 404);
        $basename = 'v'.(int) $version->version_number;
        $path = 'sales/quote-snapshots/'.$key.'/'.$basename.'-'.$sha.'.pdf';
        abort_unless($version->pdf_snapshot_path === $path && $ticket->events()->where('type', 'sales_quote_sent')
            ->where('after->quote_version_id', $version->id)->where('after->pdf_sha256', $sha)
            ->where('after->'.TicketQuotePdfEvidence::ARCHIVE_CUSTOMER, $client)->exists(), 404);

        return ['filename' => $key.'-'.$basename.'.pdf', 'mime_type' => 'application/pdf', 'sha256' => $sha]
            + self::chunk($path, $sha, (int) ($args['offset'] ?? 0));
    }

    private static function chunk(string $path, string $sha, int $offset): array
    {
        abort_unless(config('filesystems.disks.local.driver') === 'local', 404);
        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        $file = realpath($disk->path($path));
        abort_unless($root !== false && $file !== false && is_file($file)
            && str_starts_with($file, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR), 404);
        $stream = $disk->readStream($path);
        abort_unless(is_resource($stream), 404);

        try {
            $size = fstat($stream)['size'] ?? null;
            abort_unless(is_int($size) && $size > 5 && $size <= self::MAX_BYTES, 413);
            $content = stream_get_contents($stream, $size);
            abort_unless(is_string($content) && str_starts_with($content, '%PDF-') && hash_equals($sha, hash('sha256', $content)), 409,
                'Stored quote PDF does not match its archived checksum.');
        } finally {
            fclose($stream);
        }

        $verified = fopen('php://temp', 'w+b');
        abort_unless(is_resource($verified), 503);
        if (fwrite($verified, $content) !== $size) {
            fclose($verified);
            abort(503);
        }

        return AgentFileChunk::read($verified, $offset);
    }
}
