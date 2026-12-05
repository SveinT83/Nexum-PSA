<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Sales\Actions\EnsureSalesDefaults;
use App\Modules\Sales\Actions\SalesLeadWorkflow;
use App\Modules\Sales\Actions\StoreSalesOpportunity;
use App\Modules\Sales\Models\SalesOpportunity;
use App\Modules\Sales\Support\SalesRevision;
use App\Modules\Taxonomy\Models\Category;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\InputBag;

final class AgentSalesLeadTools
{
    private const ACCESS = ['permission' => 'sales.lead_manage', 'pack' => 'sales'];

    public static function reads(): array
    {
        $target = ['client_id' => 'id'];
        $page = $target + ['after' => 'cursor?', 'limit' => 'limit?', 'q' => 'query?'];

        return [
            'nexum.leads.context' => self::ACCESS + [
                'description' => 'Read this granted lead’s current classification, permitted opportunity types and revision. Find category and owner IDs with leads.category_options and leads.owner_options.',
                'fields' => $target,
            ],
            'nexum.leads.category_options' => self::ACCESS + [
                'description' => 'List active category IDs allowed in lead classification for this granted lead. Pass next_after as after to continue.',
                'fields' => $page,
            ],
            'nexum.leads.owner_options' => self::ACCESS + [
                'description' => 'List active staff who can own an opportunity started for this granted lead. Pass next_after as after to continue.',
                'fields' => $page,
            ],
        ];
    }

    public static function commands(): array
    {
        $target = ['expected_revision' => 'revision'];

        return [
            'nexum.leads.classify' => self::ACCESS + [
                'description' => 'Update the lead temperature, sales category or website using the current revision from leads.context. Omitted fields keep their values. Send null to clear the category or website.',
                'fields' => $target + ['sales_category_id' => 'nullable_id?', 'lead_temperature' => 'lead_temperature?', 'website' => 'nullable_website?'],
            ],
            'nexum.leads.start' => self::ACCESS + [
                'description' => 'Start a local sales opportunity at new_lead for this granted lead with an active owner. Use the current revision from leads.context and an owner from leads.owner_options.',
                'fields' => $target + ['title' => 'site_text', 'type' => 'lead_type', 'owner_id' => 'id', 'summary' => 'sales_note?', 'needs' => 'sales_note?',
                    'employee_count_estimate' => 'lead_estimate?', 'user_count_estimate' => 'lead_estimate?', 'workstation_count_estimate' => 'lead_estimate?',
                    'server_count_estimate' => 'lead_estimate?', 'site_count_estimate' => 'lead_estimate?', 'expected_close_date' => 'date?'],
            ],
        ];
    }

    public static function nativeOperations(): array
    {
        $collection = '/api/v1/sales/leads';
        $lead = $collection.'/{lead}';
        $routes = [
            'nexum.leads.context' => ['GET', $collection.'/context', 'Customer-specific classification and supported start options; no global grouping, filters or tag catalogue.'],
            'nexum.leads.category_options' => ['GET', $collection.'/context', 'Paginated active classification categories for a granted lead.'],
            'nexum.leads.owner_options' => ['GET', $collection.'/context', 'Paginated active staff with ID and name for a granted lead.'],
            'nexum.leads.classify' => ['PATCH', $lead.'/classification', 'Updates sales category, lead temperature and website via the native workflow. Existing tags are preserved.'],
            'nexum.leads.start' => ['POST', $lead.'/start', 'Starts an authorized opportunity via the native workflow with an active owner and initial new_lead status. Follow-up calendar fields are outside this tool.'],
        ];

        return array_map(static fn (array $route): array => ['method' => $route[0], 'path' => $route[1],
            'parity' => ['status' => 'partial', 'evidence' => $route[2]]], $routes);
    }

    public static function read(string $tool, array $args): array
    {
        $workflow = app(SalesLeadWorkflow::class);
        $lead = $workflow->leadCandidateQuery()->findOrFail($args['client_id']);

        return match ($tool) {
            'nexum.leads.context' => $lead->only(['id', 'name', 'client_number', 'lead_temperature', 'sales_category_id', 'website'])
                + ['revision' => SalesRevision::of($lead), 'types' => EnsureSalesDefaults::TYPES, 'initial_status' => 'new_lead',
                    'lead_temperature_range' => ['min' => 1, 'max' => 5]],
            'nexum.leads.category_options' => AgentRecordPage::read($workflow->classificationCategories(), ['name'], $args,
                static fn (Category $category): array => $category->only(['id', 'name', 'type'])),
            'nexum.leads.owner_options' => AgentRecordPage::read(self::owners(), ['name'], $args,
                static fn (User $user): array => $user->only(['id', 'name'])),
        };
    }

    public static function execute(string $tool, array $args, Request $request): Client|SalesOpportunity
    {
        $workflow = app(SalesLeadWorkflow::class);
        $lead = $workflow->leadCandidateQuery()->lockForUpdate()->findOrFail($args['client_id']);
        abort_unless(hash_equals(SalesRevision::of($lead), $args['expected_revision']), 409, 'Read the current lead revision before retrying.');
        $payload = Arr::except($args, ['client_id', 'expected_revision']);
        $sub = clone $request;
        $sub->query = new InputBag();
        $sub->setJson(new InputBag($payload));

        if ($tool === 'nexum.leads.classify') {
            abort_if($payload === [], 422, 'Supply a classification field to update.');
            if (isset($payload['sales_category_id']) && ! $workflow->classificationCategories()->lockForUpdate()->find($payload['sales_category_id'])) {
                throw ValidationException::withMessages(['sales_category_id' => 'Choose an active sales classification category.']);
            }
            $workflow->updateClassification($sub, $lead, partial: true);

            return $lead;
        }

        abort_unless($tool === 'nexum.leads.start', 404);
        if (! self::owners()->lockForUpdate()->find($payload['owner_id'])) {
            throw ValidationException::withMessages(['owner_id' => 'Choose an active employee.']);
        }
        $result = $workflow->start($sub, $lead, app(StoreSalesOpportunity::class));

        return SalesOpportunity::query()->where('client_id', $lead->id)->findOrFail($result->id);
    }

    private static function owners(): Builder
    {
        return User::query()->where('status', User::STATUS_ACTIVE)->where('is_system_actor', false);
    }
}
