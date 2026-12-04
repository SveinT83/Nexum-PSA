<?php

namespace App\Modules\Integration\Support;

use App\Modules\Sales\Actions\SalesWorkflow;
use App\Modules\Sales\Models\SalesOpportunity;
use App\Modules\Sales\Models\SalesQuote;
use App\Modules\Sales\Models\SalesQuoteLine;
use App\Modules\Sales\Models\SalesQuoteVersion;
use App\Modules\Sales\Resources\Api\V1\SalesProjection;
use App\Modules\Sales\Support\SalesRevision;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\InputBag;

final class AgentSalesQuotes
{
    public static function reads(): array
    {
        $parent = ['client_id' => 'id', 'opportunity_id' => 'id'];
        $page = $parent + ['after' => 'cursor?', 'limit' => 'limit?'];
        $version = $parent + ['version_id' => 'id'];
        $definitions = [];
        foreach ([
            'opportunity_quotes' => [$page, 'List the quotes belonging to one granted opportunity.'],
            'versions' => [$page, 'List quote versions for this opportunity. Use a version ID for its details or preview.'],
            'version' => [$version, 'Read the staff view of this quote version, including its revision, lines and totals.'],
            'customer_preview' => [$version, 'Read the customer presentation of a quote version before sending it.'],
            'acceptance' => [$version, 'Read recorded acceptance for this quote version, if present.'],
            'conversion_plans' => [$version, 'Read the conversion plans recorded for this quote version.'],
        ] as $key => [$fields, $description]) {
            $definitions['nexum.quotes.'.$key] = ['permission' => 'sales.view', 'pack' => 'sales', 'fields' => $fields, 'description' => $description];
        }

        return $definitions + [AgentSalesQuotePdf::TOOL => AgentSalesQuotePdf::definition()];
    }

    public static function commands(): array
    {
        $target = ['opportunity_id' => 'id', 'expected_revision' => 'revision'];
        $version = $target + ['version_id' => 'id'];
        $descriptions = [
            'draft' => [$target, 'Prepare the current draft using the revision from opportunities.get. The Sales workflow may start a new version.'],
            'revise' => [$version, 'Start a new revision of a sent quote in negotiation using its current version and revision.'],
            'request_approval' => [$version, 'Submit the current draft for evaluation under the Sales approval policy.'],
            'update_details' => [$version + [
                'title' => 'site_text', 'expires_at' => 'nullable_date?', 'intro_text' => 'quote_text?', 'scope_text' => 'quote_text?',
                'assumptions_text' => 'quote_text?', 'exclusions_text' => 'quote_text?', 'next_steps_text' => 'quote_text?',
                'acknowledgement_title' => 'nullable_quote_title?', 'acknowledgement_body' => 'quote_text?', 'acknowledgement_required' => 'nullable_boolean?',
            ], 'Update the current draft title, expiry, presentation and acknowledgement through the Sales workflow. Use the revision from quotes.version.'],
        ];
        $definitions = [];
        foreach ($descriptions as $key => [$fields, $description]) {
            $definitions['nexum.quotes.'.$key] = ['permission' => 'sales.quote_manage', 'pack' => 'sales', 'fields' => $fields, 'description' => $description];
        }

        return $definitions + AgentQuoteLines::commands();
    }

    public static function read(string $name, array $args): array
    {
        $opportunity = SalesOpportunity::query()->where('client_id', $args['client_id'])->findOrFail($args['opportunity_id']);
        if ($name === 'nexum.quotes.opportunity_quotes') {
            return AgentRecordPage::read($opportunity->quotes()->getQuery(), [], $args,
                static fn (SalesQuote $quote) => $quote->only(['id', 'quote_key', 'status', 'current_version_id']));
        }
        $versions = SalesQuoteVersion::query()->whereHas('quote', fn ($q) => $q->where('opportunity_id', $opportunity->id));
        if ($name === 'nexum.quotes.versions') {
            return AgentRecordPage::read($versions, [], $args, static fn (SalesQuoteVersion $version) =>
                $version->only(['id', 'quote_id', 'version_number', 'title', 'status', 'approval_status', 'expires_at']));
        }
        $version = $versions->findOrFail($args['version_id']);

        return ['data' => match ($name) {
            'nexum.quotes.version' => SalesProjection::version($version),
            'nexum.quotes.customer_preview' => SalesProjection::version($version, true),
            'nexum.quotes.acceptance' => SalesProjection::acceptance($version),
            'nexum.quotes.conversion_plans' => SalesProjection::version($version)['conversion_plans'],
        }];
    }

    /** @return array{SalesOpportunity, ?SalesQuoteVersion} */
    public static function lockTarget(array $args): array
    {
        $opportunity = SalesOpportunity::query()->where('client_id', $args['client_id'])->lockForUpdate()->findOrFail($args['opportunity_id']);
        $version = null;
        if (isset($args['version_id'])) {
            $version = SalesQuoteVersion::query()->whereHas('quote', fn ($q) => $q->where('opportunity_id', $opportunity->id))
                ->lockForUpdate()->findOrFail($args['version_id']);
            abort_unless((int) $opportunity->current_quote_version_id === $version->id, 409);
        }
        abort_unless(hash_equals(SalesRevision::of($version ?? $opportunity), $args['expected_revision']), 409);

        return [$opportunity, $version];
    }

    public static function execute(string $name, array $args, Request $request): SalesQuoteVersion|SalesQuoteLine
    {
        if (isset(AgentQuoteLines::commands()[$name])) {
            return AgentQuoteLines::execute($name, $args, $request);
        }
        [$opportunity] = self::lockTarget($args);
        $action = match ($name) {
            'nexum.quotes.draft' => 'ensureQuote',
            'nexum.quotes.revise' => 'reviseQuote',
            'nexum.quotes.update_details' => 'updateQuoteDetails',
            'nexum.quotes.request_approval' => 'requestQuoteApproval',
        };
        $sub = clone $request;
        $sub->query = new InputBag();
        $sub->setJson(new InputBag(Arr::except($args, ['client_id', 'opportunity_id', 'version_id', 'expected_revision'])));
        $result = app()->call([app(SalesWorkflow::class), $action], ['request' => $sub, 'sale' => $opportunity]);
        if ($action === 'reviseQuote') {
            abort_unless($result->level === 'success', 422);
        }

        return $opportunity->fresh()->currentQuoteVersion()->firstOrFail();
    }
}
