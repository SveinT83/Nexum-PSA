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
        foreach (['ticket_id', 'task_id', 'opportunity_id', 'site_id', 'contract_id', 'consumption_id', 'correction_id', 'relationship_id', 'record_id',
            'risk_assessment_id', 'risk_item_id', 'risk_update_id', 'scope_id'] as $field) {
            if (isset($definition['fields'][$field])) {
                return $field;
            }
        }

        return null;
    }

    public static function validate(string $tool, int $client, int $id, User $target): void
    {
        $definition = AgentToolCatalogue::definitions()[$tool];
        match (self::field($definition)) {
            'ticket_id' => app(TicketMutationScopeGuard::class)->assert(Ticket::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id)),
            'task_id' => app(TaskApiScope::class)->assert(Task::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id), $target),
            'record_id' => isset(AgentAssetRecords::definitions()[$tool])
                ? AgentAssetRecords::asset($client, $id)
                : AgentCustomerRecords::read($tool, ['client_id' => $client, 'record_id' => $id], $target),
            'opportunity_id' => \App\Modules\Sales\Models\SalesOpportunity::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id),
            'site_id' => \App\Models\Clients\ClientSite::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id),
            'contract_id' => AgentCommercialRecords::contract($client, $id),
            'consumption_id' => AgentCommercialRecords::consumptionScope($client, $id),
            'correction_id' => AgentCommercialRecords::correctionScope($client, $id),
            'relationship_id' => AgentExternalTicketCommands::destination($client, $id),
            'risk_assessment_id', 'risk_item_id', 'risk_update_id' => AgentRiskTools::scope(self::field($definition), $client, $id),
            default => abort(422),
        };
    }

    public static function receipt(string $name): string
    {
        return $name === 'nexum.tickets.add_internal_note' ? 'nexum.tickets.note_receipt' : $name.'_receipt';
    }
}
