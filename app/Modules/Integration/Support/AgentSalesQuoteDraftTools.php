<?php

namespace App\Modules\Integration\Support;

use App\Modules\Sales\Actions\ApplySalesQuoteTemplate;
use App\Modules\Sales\Models\SalesOpportunity;
use App\Modules\Sales\Models\SalesQuoteTemplate;
use App\Modules\Sales\Models\SalesQuoteVersion;
use App\Modules\Sales\Support\SalesRevision;
use App\Modules\Sales\Support\TicketQuotePdfEvidence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use stdClass;

final class AgentSalesQuoteDraftTools
{
    public const PACKAGE = 'sales_quote_drafts';

    public const APPLY = 'nexum.quotes.apply_template';

    private const TEMPLATES = 'nexum.quotes.template_options';

    private const APPROVAL = 'nexum.quotes.approval_status';

    private const TARGET = ['opportunity_id' => 'id', 'version_id' => 'id'];

    public static function reads(): array
    {
        $target = ['client_id' => 'id'] + self::TARGET;
        $access = ['permission' => 'sales.view', 'pack' => self::PACKAGE];

        return [
            self::TEMPLATES => $access + ['fields' => $target + ['after' => 'cursor?', 'limit' => 'limit?', 'q' => 'query?'],
                'description' => 'Find active global quote templates with manual lines for this granted draft. Read both current revisions before applying a template.'],
            self::APPROVAL => $access + ['fields' => $target,
                'description' => 'Read the current approval state and revision of a specifically granted quote version.'],
        ];
    }

    public static function commands(): array
    {
        return [self::APPLY => ['permission' => 'sales.quote_manage', 'pack' => self::PACKAGE,
            'fields' => self::TARGET + ['template_id' => 'id', 'expected_revision' => 'revision', 'expected_template_revision' => 'revision'],
            'description' => 'Copy an active global manual template into an empty, unapproved draft. Use the exact draft and template revisions from quotes.template_options.']];
    }

    public static function nativeOperations(): array
    {
        $opportunity = '/api/v1/sales/opportunities/{opportunity}';
        $quote = $opportunity.'/quote/versions/{version}';
        $routes = [
            self::TEMPLATES => ['GET', $opportunity.'/context', 'Current granted draft and paginated global templates with manual lines.'],
            self::APPROVAL => ['GET', $quote, 'Current approval state and revision with exact version access.'],
            self::APPLY => ['POST', $quote.'/template', 'Native copy of an eligible manual template into the current empty draft using both revisions.'],
        ];

        return array_map(static fn (array $route): array => ['method' => $route[0], 'path' => $route[1],
            'parity' => ['status' => 'partial', 'evidence' => $route[2]]], $routes);
    }

    public static function visible(stdClass $principal, string $tool): bool
    {
        return AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('object_id', '>', 0)->exists();
    }

    public static function authorize(string $tool, stdClass $principal, int $client, int $version): void
    {
        abort_unless(AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('client_id', $client)->where('object_id', $version)->exists(), 403);
    }

    public static function version(int $client, int $id, ?int $opportunityId = null): SalesQuoteVersion
    {
        $opportunityId ??= SalesQuoteVersion::query()->with('quote')->findOrFail($id)->quote?->opportunity_id ?? abort(404);
        $opportunity = SalesOpportunity::query()->where('client_id', $client)->lockForUpdate()->findOrFail($opportunityId);
        abort_if(array_key_exists(TicketQuotePdfEvidence::CUSTOMER_REVISION, $opportunity->metadata ?? []), 403);

        return SalesQuoteVersion::query()->whereHas('quote', fn (Builder $query) => $query->where('opportunity_id', $opportunity->id))
            ->lockForUpdate()->findOrFail($id);
    }

    public static function read(string $tool, array $args, stdClass $principal): array
    {
        self::authorize($tool, $principal, (int) $args['client_id'], (int) $args['version_id']);
        $version = self::version((int) $args['client_id'], (int) $args['version_id'], (int) $args['opportunity_id']);
        $revision = SalesRevision::of($version);
        if ($tool === self::APPROVAL) {
            return $version->only(['id', 'status', 'approval_status', 'approval_requested_at', 'approval_decided_at']) + ['revision' => $revision];
        }

        return ['version_id' => $version->id, 'revision' => $revision, 'can_apply_template' => self::isEmptyCurrentDraft($version)]
            + AgentRecordPage::read(self::templates($version->quote->opportunity), ['name'], $args,
                static fn (SalesQuoteTemplate $template): array => $template->only(['id', 'template_key', 'name', 'target_type'])
                    + ['revision' => SalesRevision::of($template)]);
    }

    public static function apply(array $args, Request $request, stdClass $principal): SalesQuoteVersion
    {
        self::authorize(self::APPLY, $principal, (int) $args['client_id'], (int) $args['version_id']);
        $version = self::version((int) $args['client_id'], (int) $args['version_id'], (int) $args['opportunity_id']);
        abort_unless(hash_equals(SalesRevision::of($version), $args['expected_revision']) && self::isEmptyCurrentDraft($version), 409,
            'Read the current empty, unapproved draft before applying a template.');
        $template = self::templates($version->quote->opportunity)->lockForUpdate()->findOrFail($args['template_id']);
        $template->setRelation('lines', $template->lines()->lockForUpdate()->get());
        $template->setRelation('acknowledgements', $template->acknowledgements()->lockForUpdate()->get());
        $template->setRelation('optionGroups', $template->optionGroups()->lockForUpdate()->get());
        abort_unless($template->lines->isNotEmpty() && hash_equals(SalesRevision::of($template), $args['expected_template_revision']), 409,
            'Read the current template revision.');
        foreach ($template->lines as $line) {
            $snapshot = $line->source_snapshot ?? [];
            abort_if($line->source_type !== 'custom' || $line->source_id !== null
                || ! is_array($snapshot) || array_diff(array_keys($snapshot), ['configured_source_type', 'configured_source_id', 'configured_at', 'seeded_default'])
                || ($snapshot['configured_source_type'] ?? 'custom') !== 'custom' || ($snapshot['configured_source_id'] ?? null) !== null
                || (isset($snapshot['seeded_default']) && ! is_bool($snapshot['seeded_default']))
                || (isset($snapshot['configured_at']) && (! is_string($snapshot['configured_at'])
                    || ! preg_match('/\A[0-9T:.+Z-]{19,40}\z/', $snapshot['configured_at']))), 409,
                'This template contains a line with an unverified source.');
        }

        return app(ApplySalesQuoteTemplate::class)->handle($version, $template, $request->user());
    }

    private static function templates(SalesOpportunity $opportunity): Builder
    {
        return SalesQuoteTemplate::query()->where('is_active', true)->whereNull('customer_segment')
            ->where(fn (Builder $query) => $query->whereNull('target_type')->orWhere('target_type', $opportunity->type))
            ->whereHas('lines')
            ->whereDoesntHave('lines', fn (Builder $query) => $query->where('source_type', '!=', 'custom')->orWhereNull('source_type')->orWhereNotNull('source_id'));
    }

    private static function isEmptyCurrentDraft(SalesQuoteVersion $version): bool
    {
        return (int) $version->quote->opportunity->current_quote_version_id === (int) $version->id && $version->isEditable()
            && $version->approval_status === 'not_required' && $version->source_template_id === null
            && ! $version->lines()->exists() && ! $version->optionGroups()->exists() && ! $version->acknowledgements()->exists();
    }
}
