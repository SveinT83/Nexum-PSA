<?php

namespace App\Modules\Integration\Support;

use App\Models\Core\User;
use App\Modules\Task\Models\Task;
use App\Modules\Task\Services\TaskApiScope;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Services\TicketMutationScopeGuard;

final class AgentGrantObject
{
    public static function field(array $definition): ?string
    {
        if (($definition['pack'] ?? null) === AgentSignalRecords::CONTACT_PACKAGE) {
            return 'contact_id';
        }
        if (($definition['pack'] ?? null) === AgentContacts::PACKAGE) {
            return isset($definition['fields']['contact_id']) ? 'contact_id' : (isset($definition['fields']['scope_id']) ? 'scope_id' : null);
        }
        if (($definition['pack'] ?? null) === AgentQuickTimebankTools::PACKAGE) {
            return 'contract_item_id';
        }
        if (($definition['pack'] ?? null) === AgentSalesQuoteDraftTools::PACKAGE) {
            return isset($definition['fields']['version_id']) ? 'version_id' : 'scope_id';
        }
        if (($definition['pack'] ?? null) === AgentSalesQuoteConversionPlans::PACKAGE) {
            return isset($definition['fields']['plan_id']) ? 'plan_id' : 'scope_id';
        }
        foreach (['intake_form_id', 'submission_id', 'ticket_id', 'task_id', 'opportunity_id', 'site_id', 'asset_id', 'contract_id', 'consumption_id', 'correction_id', 'relationship_id', 'record_id',
            'risk_assessment_id', 'risk_item_id', 'risk_update_id', 'order_id', 'calendar_event_id', 'revision_id', 'article_id', 'documentation_id', 'time_entry_id', 'task_time_entry_id',
            'purchase_order_id', 'template_schedule_id', 'template_run_id', 'template_id', 'signal_execution_id', 'signal_id',
            'marketing_campaign_id', 'marketing_list_id', 'scope_id'] as $field) {
            if (isset($definition['fields'][$field])) {
                return $field;
            }
        }

        return null;
    }

    public static function validate(string $tool, int $client, int $id, User $target): void
    {
        $definition = AgentToolCatalogue::definitions()[$tool];
        if (in_array($definition['pack'], [AgentTicketTimeTools::PACKAGE, AgentTicketReadState::PACKAGE, AgentTicketDetailUpdates::PACKAGE], true)) {
            AgentTicketTimeTools::ticket($client, $id, lock: true);

            return;
        }
        if ($definition['pack'] === AgentTicketTimeMaintenance::PACKAGE) {
            AgentTicketTimeMaintenance::validateGrant($tool, $client, $id, $target);

            return;
        }
        if ($definition['pack'] === AgentTicketPlannedLineTools::PACKAGE) {
            AgentTicketPlannedLineTools::validateGrant($tool, $client, $id, $target);

            return;
        }
        match (self::field($definition)) {
            'ticket_id' => app(TicketMutationScopeGuard::class)->assert(Ticket::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id)),
            'task_id' => in_array($tool, [AgentTaskClassification::READ, AgentTaskClassification::WRITE], true)
                ? AgentTaskClassification::task($client, $id, $target)
                : app(TaskApiScope::class)->assert(Task::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id), $target),
            'record_id' => isset(AgentAssetRecords::definitions()[$tool])
                ? AgentAssetRecords::asset($client, $id)
                : AgentCustomerRecords::read($tool, ['client_id' => $client, 'record_id' => $id], $target),
            'opportunity_id' => \App\Modules\Sales\Models\SalesOpportunity::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id),
            'version_id' => AgentSalesQuoteDraftTools::version($client, $id),
            'plan_id' => AgentSalesQuoteConversionPlans::plan($client, $id),
            'site_id' => \App\Models\Clients\ClientSite::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id),
            'asset_id' => AgentAssetRecords::asset($client, $id),
            'order_id' => AgentEconomyOrders::order($client, $id, true),
            'article_id' => AgentKnowledgeArticles::article($client, $id, true),
            'intake_form_id', 'submission_id' => AgentIntakeRecords::scope(self::field($definition), $client, $id),
            'documentation_id' => AgentDocumentationRecords::document($client, $id, lock: true),
            'revision_id' => AgentKnowledgeArticles::revision($client, $id),
            'contract_id' => AgentCommercialRecords::contract($client, $id),
            'contact_id' => AgentContacts::contact($client, $id, lock: true),
            'contract_item_id' => AgentQuickTimebankTools::contractItem($client, $id, lock: true),
            'consumption_id' => AgentCommercialRecords::consumptionScope($client, $id),
            'time_entry_id' => AgentTimebankCommands::validateTicketGrant($client, $id, $target),
            'task_time_entry_id' => AgentClientTimeUsage::validateTaskTimeGrant($client, $id, $target),
            'correction_id' => AgentCommercialRecords::correctionScope($client, $id),
            'relationship_id' => $definition['pack'] === AgentRelationshipRecords::PACKAGE
                ? AgentRelationshipRecords::validateGrant($tool, $client, $id, $target)
                : AgentExternalTicketCommands::destination($client, $id),
            'risk_assessment_id', 'risk_item_id', 'risk_update_id' => AgentRiskTools::scope(self::field($definition), $client, $id),
            'calendar_event_id' => AgentCalendarTools::scope($client, $id, $target),
            'purchase_order_id' => AgentStoragePurchases::order($client, $id),
            'signal_execution_id', 'signal_id' => AgentSignalRecords::scope(self::field($definition), $client, $id),
            'marketing_campaign_id', 'marketing_list_id' => AgentMarketingRecords::validateGrant(self::field($definition), $client, $id, $target),
            'template_schedule_id', 'template_run_id', 'template_id' => $definition['pack'] === AgentTaskScheduleCommands::PACKAGE
                ? AgentTaskScheduleCommands::validateGrant($tool, $client, $id, $target)
                : AgentTaskTemplates::scope($tool, self::field($definition), $client, $id, $target),
            default => abort(422),
        };
    }

    public static function receipt(string $name): string
    {
        return $name === 'nexum.tickets.add_internal_note' ? 'nexum.tickets.note_receipt' : $name.'_receipt';
    }
}
