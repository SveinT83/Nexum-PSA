<?php

namespace App\Modules\Integration\Support;

use App\Modules\Sales\Actions\SalesWorkflow;
use App\Modules\Sales\Models\SalesQuoteConversionPlan;
use App\Modules\Sales\Support\SalesRevision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use stdClass;
use Symfony\Component\HttpFoundation\InputBag;

final class AgentSalesQuoteConversionPlans
{
    public const PACKAGE = 'sales_quote_conversion';

    public const READ = 'nexum.quotes.conversion_plan';

    public const WRITE = 'nexum.quotes.update_conversion_plan';

    public const STATUSES = ['pending', 'in_progress', 'completed', 'deferred', 'blocked', 'not_applicable'];

    private const TARGET = ['opportunity_id' => 'id', 'version_id' => 'id', 'plan_id' => 'id'];

    public static function reads(): array
    {
        return [self::READ => ['permission' => 'sales.view', 'pack' => self::PACKAGE, 'principal_kinds' => ['employee'],
            'fields' => ['client_id' => 'id'] + self::TARGET,
            'description' => 'Read the exact granted accepted quote conversion plan and its current quote revision.']];
    }

    public static function commands(): array
    {
        return [self::WRITE => ['permission' => 'sales.quote_manage', 'pack' => self::PACKAGE, 'principal_kinds' => ['employee'],
            'fields' => self::TARGET + ['expected_revision' => 'revision', 'status' => 'quote_conversion_status',
                'target_reference' => 'nullable_quote_title?', 'operator_note' => 'sales_nullable_note?'],
            'description' => 'Record this granted conversion plan’s status and operator notes. Supply the current quote revision from quotes.conversion_plan. Omitted notes are cleared.']];
    }

    public static function nativeOperations(): array
    {
        $base = '/api/v1/sales/opportunities/{opportunity}/quote/versions/{version}/conversion-plans';

        return [
            self::READ => ['method' => 'GET', 'path' => $base, 'parity' => ['status' => 'partial', 'evidence' => 'Exact granted accepted plan with current quote revision.']],
            self::WRITE => ['method' => 'PATCH', 'path' => $base.'/{plan}', 'parity' => ['status' => 'partial', 'evidence' => 'Native plan status, reference and note workflow with accepted ancestry, current staff permission and durable receipt.']],
        ];
    }

    public static function authorize(string $tool, stdClass $principal, int $client, int $plan): void
    {
        abort_unless(AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('client_id', $client)->where('object_id', $plan)->exists(), 403);
    }

    public static function visible(stdClass $principal, string $tool): bool
    {
        return AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('object_id', '>', 0)->exists();
    }

    public static function plan(int $client, int $id, ?int $versionId = null, ?int $opportunityId = null): SalesQuoteConversionPlan
    {
        $versionId ??= (int) SalesQuoteConversionPlan::query()->findOrFail($id)->quote_version_id;
        $version = AgentSalesQuoteDraftTools::version($client, $versionId, $opportunityId);
        abort_unless($version->status === 'accepted' && $version->accepted_at, 404);

        return $version->conversionPlans()->whereHas('acceptanceSnapshot', fn (Builder $query) => $query->where('quote_version_id', $version->id))
            ->lockForUpdate()->findOrFail($id)->setRelation('quoteVersion', $version);
    }

    public static function read(array $args, stdClass $principal): array
    {
        self::authorize(self::READ, $principal, $args['client_id'], $args['plan_id']);

        return self::result(self::plan($args['client_id'], $args['plan_id'], $args['version_id'], $args['opportunity_id']));
    }

    public static function execute(array $args, Request $request, stdClass $principal): SalesQuoteConversionPlan
    {
        self::authorize(self::WRITE, $principal, $args['client_id'], $args['plan_id']);
        $plan = self::plan($args['client_id'], $args['plan_id'], $args['version_id'], $args['opportunity_id']);
        abort_unless(hash_equals(SalesRevision::of($plan->quoteVersion), $args['expected_revision']), 409, 'Read the current quote revision before recording plan status.');
        $sub = clone $request;
        $sub->query = new InputBag();
        $sub->setJson(new InputBag(Arr::only($args, ['status', 'target_reference', 'operator_note'])));
        app(SalesWorkflow::class)->updateConversionPlan($sub, $plan->quoteVersion->quote->opportunity, $plan);

        return $plan;
    }

    public static function result(SalesQuoteConversionPlan $plan): array
    {
        return $plan->only(['id', 'quote_version_id', 'target_domain', 'target_type', 'status', 'target_reference', 'operator_note', 'processed_at', 'processed_by'])
            + ['revision' => SalesRevision::of($plan->quoteVersion)];
    }
}
