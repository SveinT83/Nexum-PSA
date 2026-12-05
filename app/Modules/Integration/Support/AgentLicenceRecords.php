<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\System\Integrations\Integration;
use App\Modules\Clients\Support\ClientLicenceRevision;
use App\Modules\Commercial\Models\Contracts\ContractItem;
use App\Modules\Integration\Models\CloudFactory\Operation;
use App\Modules\Integration\Models\CloudFactory\Subscription;

final class AgentLicenceRecords
{
    public static function definitions(): array
    {
        $base = ['permission' => 'client.view', 'pack' => 'customers'];
        $scope = ['client_id' => 'id'];
        $page = $scope + ['after' => 'uuid?', 'limit' => 'limit?'];

        return [
            'nexum.licenses.list' => $base + ['fields' => $page, 'description' => 'List current licence subscriptions, quantities and renewal status for one customer. Use next_after to continue.'],
            'nexum.licenses.context' => $base + ['fields' => $scope + ['after' => 'cursor?', 'limit' => 'limit?'], 'description' => 'Read eligible contracted offers for this customer, order capability flags and the current licence revision. Use next_after for further contract items.'],
            'nexum.licenses.operations' => $base + ['fields' => $page, 'description' => 'List licence operation receipts recorded for this customer. Use next_after to continue.'],
            'nexum.licenses.operation' => $base + ['fields' => $scope + ['operation_id' => 'uuid'], 'description' => 'Check whether a customer licence operation is confirmed or still requires provider reconciliation.'],
        ];
    }

    public static function read(string $tool, array $args): array
    {
        $client = Client::query()->findOrFail($args['client_id']);
        if (in_array($tool, ['nexum.licenses.operation', 'nexum.licenses.operations'], true)) {
            $query = Operation::query()->where('client_id', $client->id)
                ->where(fn ($q) => $q->whereNull('subscription_id')->orWhereHas('subscription', fn ($s) => $s->where('client_id', $client->id)));
            $project = static fn (Operation $row) => $row->only(['id', 'subscription_id', 'action', 'status', 'submitted_at', 'confirmed_at', 'failed_at'])
                + ['confirmed' => $row->status === 'confirmed', 'reconciliation_required' => in_array($row->status, ['failed', 'unknown', 'pending'], true)];

            return $tool === 'nexum.licenses.operation' ? $project($query->findOrFail($args['operation_id'])) : AgentRecordPage::read($query, [], $args, $project);
        }
        $integration = Integration::query()->where('type', 'cloudfactory')->first();
        $revision = ClientLicenceRevision::of($client);
        if ($tool === 'nexum.licenses.list') {
            $query = Subscription::query()->where('client_id', $client->id)->where('integration_id', $integration?->id);

            return ['revision' => $revision] + AgentRecordPage::read($query, [], $args, static fn (Subscription $row) =>
                $row->only(['id', 'name', 'provider_family', 'quantity', 'status', 'auto_renew', 'renewal_quantity', 'commitment_start_date', 'commitment_end_date']));
        }
        abort_unless($tool === 'nexum.licenses.context', 404);
        $items = ContractItem::query()->whereHas('contract', fn ($q) => $q->where('client_id', $client->id)->where('approval_status', 'won')
            ->whereDate('start_date', '<=', today())->where(fn ($end) => $end->whereNull('end_date')->orWhereDate('end_date', '>=', today())))
            ->whereHas('cloudFactoryOffer', fn ($q) => $q->where('integration_id', $integration?->id)->where('sell_enabled', true)->where('purchasable', true)->where('excluded', false));

        return [
            'client_id' => $client->id, 'revision' => $revision,
            'provider_configured' => $integration?->status === 'active',
            'api_provider_writes_enabled' => (bool) config('clients-api.provider_writes_enabled'),
            'provider_writes_enabled' => (bool) data_get($integration?->config, 'writes_enabled', false),
        ] + AgentRecordPage::read($items, [], $args, static fn (ContractItem $item) =>
            $item->only(['id', 'contract_id', 'name', 'cloudfactory_offer_id', 'quantity', 'unit_price']));
    }
}
