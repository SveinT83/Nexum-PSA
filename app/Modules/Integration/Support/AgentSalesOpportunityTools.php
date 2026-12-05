<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\ClientUser;
use App\Modules\Sales\Actions\SalesOpportunityWorkflow;
use App\Modules\Sales\Actions\SalesWorkflow;
use App\Modules\Sales\Models\SalesActivity;
use App\Modules\Sales\Models\SalesOpportunity;
use App\Modules\Sales\Models\SalesOpportunityStakeholder;
use App\Modules\Sales\Support\SalesApiAccess;
use App\Modules\Sales\Support\SalesRevision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\InputBag;

final class AgentSalesOpportunityTools
{
    public const LOCAL_ACTIVITY_TYPES = ['journal', 'internal_note'];

    public const UPDATE_COMMERCIAL = 'nexum.opportunities.update_commercial';

    private const ACCESS = ['permission' => 'sales.view', 'pack' => 'sales'];

    private const COMMERCIAL_FIELDS = [
        'summary' => 'sales_nullable_note?',
        'needs' => 'sales_nullable_note?',
        'employee_count_estimate' => 'sales_count?',
        'user_count_estimate' => 'sales_count?',
        'workstation_count_estimate' => 'sales_count?',
        'server_count_estimate' => 'sales_count?',
        'site_count_estimate' => 'sales_count?',
        'estimated_value_ex_vat' => 'sales_value?',
        'probability_percent' => 'sales_probability?',
        'expected_close_date' => 'nullable_date?',
    ];

    public static function reads(): array
    {
        $target = ['client_id' => 'id', 'opportunity_id' => 'id'];
        $page = $target + ['after' => 'cursor?', 'limit' => 'limit?'];

        return [
            'nexum.opportunities.context' => self::ACCESS + [
                'description' => 'Read the current status, follow-up and revision of this granted sales opportunity.',
                'fields' => $target,
            ],
            'nexum.opportunities.commercial_context' => self::ACCESS + [
                'principal_kinds' => ['employee'],
                'description' => 'Read the current commercial notes, forecasts, expected close date and revision of this granted sales opportunity.',
                'fields' => $target,
            ],
            'nexum.opportunities.stakeholders' => self::ACCESS + [
                'description' => 'Read current stakeholders and the revision of this granted opportunity. Pass next_after as after for the next page.',
                'fields' => $page,
            ],
            'nexum.opportunities.stakeholder_contact_options' => self::ACCESS + [
                'description' => 'Find active contacts at sites of this granted opportunity’s customer. Pass next_after as after for the next page.',
                'fields' => $page + ['q' => 'query?'],
            ],
        ];
    }

    public static function commands(): array
    {
        $target = ['opportunity_id' => 'id', 'expected_revision' => 'revision'];

        return [
            self::UPDATE_COMMERCIAL => [
                'permission' => 'sales.opportunity_manage',
                'pack' => 'sales',
                'principal_kinds' => ['employee'],
                'description' => 'Update the current sales opportunity’s commercial notes, forecasts or expected close date using its revision from opportunities.commercial_context. Supply at least one field. Null resets the estimated value to zero and probability to the status default.',
                'fields' => $target + self::COMMERCIAL_FIELDS,
            ],
            'nexum.opportunities.add_activity' => self::ACCESS + [
                'description' => 'Record a local journal or internal note on the current opportunity using its revision. This operation does not send email or notifications.',
                'fields' => $target + ['type' => 'sales_local_activity_type', 'subject' => 'site_text?', 'body' => 'note'],
            ],
            'nexum.opportunities.mark_read' => self::ACCESS + [
                'description' => 'Mark this opportunity and all its unread activities as read in the shared workspace. Use the current opportunity revision.',
                'fields' => $target,
            ],
            'nexum.opportunities.mark_activity_read' => self::ACCESS + [
                'description' => 'Mark one activity on this opportunity as read in the shared workspace. Use its current opportunity revision.',
                'fields' => $target + ['activity_id' => 'id'],
            ],
            'nexum.opportunities.save_stakeholder' => self::ACCESS + [
                'description' => 'Add or update an active contact from this customer as a stakeholder using the current opportunity revision. Set is_primary true to select the primary contact. Omitted notes stay intact; send null to clear them.',
                'fields' => $target + ['client_user_id' => 'id', 'role' => 'locality', 'is_primary' => 'boolean?', 'notes' => 'stakeholder_note?'],
            ],
        ];
    }

    public static function nativeOperations(): array
    {
        $base = '/api/v1/sales/opportunities/{opportunity}';
        $routes = [
            'nexum.opportunities.context' => ['GET', $base.'/context', 'Scoped opportunity status, current follow-up and revision.'],
            'nexum.opportunities.commercial_context' => ['GET', $base, 'Commercial fields and revision for the granted customer opportunity, using the active employee’s native Sales access.'],
            'nexum.opportunities.stakeholder_contact_options' => ['GET', $base.'/context', 'Contact IDs, name, role and site scoped to the opportunity customer; no email or phone.'],
            'nexum.opportunities.stakeholders' => ['GET', $base.'/stakeholders', 'Customer-bound stakeholders with cursor pagination, omitting contact addresses and phone.'],
            'nexum.opportunities.save_stakeholder' => ['POST', $base.'/stakeholders', 'Native stakeholder upsert and primary selection for active same-customer contacts; returns an operation receipt.'],
            'nexum.opportunities.add_activity' => ['POST', $base.'/activities', 'Local journal/internal notes only; provider sends and employee notifications are outside this tool.'],
            'nexum.opportunities.mark_read' => ['POST', $base.'/read', 'Native shared read mark; returns an operation receipt.'],
            'nexum.opportunities.mark_activity_read' => ['POST', $base.'/activities/{activity}/read', 'Native activity read mark with opportunity binding; returns an operation receipt.'],
        ];

        return array_map(static fn (array $route): array => ['method' => $route[0], 'path' => $route[1],
            'parity' => ['status' => 'partial', 'evidence' => $route[2]]], $routes) + [
            self::UPDATE_COMMERCIAL => array_map(static fn (string $method): array => [
                'method' => $method,
                'path' => $base,
                'parity' => ['status' => 'partial', 'evidence' => 'Native validation, forecasts and audit attribution for the granted opportunity’s commercial fields. The customer, contacts, owner, status, scheduling and calendar are outside this tool.'],
            ], ['PATCH', 'PUT']),
        ];
    }

    public static function read(string $tool, array $args, Request $request): array
    {
        $opportunity = self::currentOpportunity($args['client_id'], $args['opportunity_id']);

        return match ($tool) {
            'nexum.opportunities.context' => $opportunity->only(['id', 'client_id', 'opportunity_key', 'status', 'type', 'is_unread',
                'expected_close_date', 'next_follow_up_at', 'next_follow_up_type']) + ['revision' => SalesRevision::of($opportunity)],
            'nexum.opportunities.commercial_context' => self::commercialContext($opportunity, $request),
            'nexum.opportunities.stakeholders' => ['revision' => SalesRevision::of($opportunity)] + AgentRecordPage::read(
                $opportunity->stakeholders()->getQuery()->whereHas('clientUser.site', fn (Builder $site) => $site->where('client_id', $opportunity->client_id)),
                [], $args, static fn (SalesOpportunityStakeholder $record): array => $record->only(['id', 'client_user_id', 'role', 'is_primary', 'notes'])),
            'nexum.opportunities.stakeholder_contact_options' => AgentRecordPage::read(self::activeContacts($opportunity), ['name'], $args,
                static fn (ClientUser $record): array => $record->only(['id', 'client_site_id', 'name', 'role'])),
        };
    }

    public static function execute(string $name, array $args, Request $request): SalesActivity|SalesOpportunity
    {
        [$opportunity] = AgentSalesQuotes::lockTarget($args);
        $sub = clone $request;
        $sub->query = new InputBag();
        $sub->setJson(new InputBag());

        if ($name === self::UPDATE_COMMERCIAL) {
            SalesApiAccess::authorize($sub, 'sales.opportunity_manage');
            $fields = Arr::only($args, array_keys(self::COMMERCIAL_FIELDS));
            abort_if($fields === [], 422, 'Supply at least one commercial field.');
            $sub->setJson(new InputBag($fields));

            return app(SalesOpportunityWorkflow::class)->update($sub, $opportunity, syncFollowUp: false);
        }

        $workflow = app(SalesWorkflow::class);

        if ($name === 'nexum.opportunities.add_activity') {
            abort_unless(in_array($args['type'], self::LOCAL_ACTIVITY_TYPES, true), 422);
            $sub->setJson(new InputBag(Arr::only($args, ['type', 'subject', 'body'])));
            $result = $workflow->storeActivity($sub, $opportunity);

            return $opportunity->activities()->findOrFail($result->data['activity_id']);
        }
        if ($name === 'nexum.opportunities.mark_activity_read') {
            $activity = $opportunity->activities()->lockForUpdate()->findOrFail($args['activity_id']);
            $workflow->markActivityRead($sub, $opportunity, $activity);

            return $activity;
        }
        if ($name === 'nexum.opportunities.save_stakeholder') {
            $contact = self::activeContacts($opportunity)->lockForUpdate()->findOrFail($args['client_user_id']);
            $contact->site()->where('client_id', $opportunity->client_id)->lockForUpdate()->firstOrFail();
            $current = $opportunity->stakeholders()->where('client_user_id', $contact->id)->first();
            $primary = $contact->id === (int) $opportunity->primary_contact_id || (bool) $current?->is_primary;
            $newPrimary = $args['is_primary'] ?? $primary;
            abort_if($primary && ! $newPrimary, 422, 'Select another stakeholder as primary before demoting this contact.');
            $sub->setJson(new InputBag(Arr::only($args, ['client_user_id', 'role', 'notes']) + ['notes' => $current?->notes, 'is_primary' => $newPrimary]));
            $workflow->storeStakeholder($sub, $opportunity);

            return $opportunity;
        }
        abort_unless($name === 'nexum.opportunities.mark_read', 404);
        $workflow->markRead($sub, $opportunity);

        return $opportunity;
    }

    public static function currentOpportunity(int $client, int $id): SalesOpportunity
    {
        return SalesOpportunity::query()->where('client_id', $client)->findOrFail($id);
    }

    private static function commercialContext(SalesOpportunity $opportunity, Request $request): array
    {
        SalesApiAccess::authorize($request, 'sales.view');

        return ['expected_close_date' => $opportunity->expected_close_date?->toDateString()]
            + $opportunity->only(['id', 'client_id', 'opportunity_key', 'status', 'weighted_value_ex_vat', ...array_keys(self::COMMERCIAL_FIELDS)])
            + ['revision' => SalesRevision::of($opportunity)];
    }

    private static function activeContacts(SalesOpportunity $opportunity): Builder
    {
        return ClientUser::query()->where('active', true)
            ->whereHas('site', fn (Builder $site) => $site->where('client_id', $opportunity->client_id));
    }
}
