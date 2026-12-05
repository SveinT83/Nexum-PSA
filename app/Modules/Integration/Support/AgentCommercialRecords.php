<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Modules\Commercial\Actions\BuildContractTermSnapshots;
use App\Modules\Commercial\Actions\CalculateClientTimebankBalances;
use App\Modules\Commercial\Actions\ContractItemWorkflow;
use App\Modules\Commercial\Actions\TimebankCorrectionWorkflow;
use App\Modules\Commercial\Controllers\Api\V1\TimebankCorrectionController;
use App\Modules\Commercial\Models\CommercialDeliveryAttempt;
use App\Modules\Commercial\Models\Contracts\ClientContractTimeConsumption;
use App\Modules\Commercial\Models\Contracts\ContractItem;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Models\Services\Services;
use App\Modules\Commercial\Models\TimebankCorrection;
use App\Modules\Commercial\Services\CommercialDelivery;
use App\Modules\Commercial\Support\ClientTimebankQuickPolicy;
use App\Modules\Commercial\Support\CommercialRevision;
use App\Modules\Commercial\Support\ContractTermSnapshotReadiness;
use App\Modules\Commercial\Support\TimebankLedger;
use App\Modules\Commercial\Support\TimebankRevision;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\InputBag;

final class AgentCommercialRecords
{
    private const LINE_FIELDS = ['name', 'quantity', 'unit', 'unit_price', 'price_currency', 'billing_interval', 'discount_type', 'discount_value', 'setup_fee'];

    private const HISTORY_FILTERS = ['date_from', 'date_to', 'source_type', 'contract_item_id'];

    public static function definitions(): array
    {
        $base = ['permission' => 'commercial.contract_manage', 'pack' => 'commercial'];
        $contract = ['client_id' => 'id', 'contract_id' => 'id'];
        $correction = ['permission' => 'commercial.timebank.view', 'pack' => 'commercial', 'principal_kinds' => ['employee']];

        return [
            'nexum.contracts.items' => $base + [
                'description' => 'List customer-facing line pricing and quantities on one granted contract. Use next_after as after for the next page.',
                'fields' => $contract + ['after' => 'cursor?', 'limit' => 'limit?'],
            ],
            'nexum.contracts.pricing' => $base + [
                'description' => 'Read the native sales pricing totals by billing cadence for one granted contract.',
                'fields' => $contract,
            ],
            'nexum.contracts.terms_status' => $base + [
                'description' => 'Check whether a granted contract has the required term snapshots and whether the snapshots are current. Returns status and the contract revision.',
                'fields' => $contract,
            ],
            'nexum.contracts.item_defaults' => $base + [
                'description' => 'Read the native customer-facing defaults for one Service on a granted editable contract.',
                'fields' => $contract + ['service_id' => 'id'],
            ],
            'nexum.contracts.delivery' => $base + [
                'description' => 'Read the authenticated actor’s delivery status for a granted contract. Provider acceptance does not confirm inbox delivery.',
                'fields' => $contract + ['delivery_id' => 'uuid'],
            ],
            'nexum.timebank.balance' => ['permission' => 'client.view', 'pack' => 'commercial',
                'description' => 'Read native timebank balances for a granted customer and date. Follow next_offset for additional contract lines.',
                'fields' => ['client_id' => 'id', 'work_date' => 'date?', 'offset' => 'cursor?', 'limit' => 'limit?']],
            'nexum.timebank.consumption' => ['permission' => 'client.view', 'pack' => 'commercial',
                'description' => 'Read the financial metadata and reversal state for one granted customer timebank consumption.',
                'fields' => ['client_id' => 'id', 'consumption_id' => 'id']],
            'nexum.timebank.history' => $correction + [
                'description' => 'List authorized charges and corrections for a granted customer. Follow next_offset for more entries.',
                'fields' => ['client_id' => 'id', 'date_from' => 'date?', 'date_to' => 'date?', 'source_type' => 'timebank_history_source?', 'contract_item_id' => 'id?',
                    'offset' => 'cursor?', 'limit' => 'limit?'],
            ],
            'nexum.timebank.correction' => $correction + [
                'description' => 'Read the balance effects and outcome of a granted timebank correction.',
                'fields' => ['client_id' => 'id', 'correction_id' => 'id'],
            ],
            'nexum.timebank.correction_operation' => $correction + [
                'description' => 'Look up the employee’s own operation receipt and current outcome for a timebank correction on a granted customer.',
                'fields' => ['client_id' => 'id', 'operation_id' => 'id'],
            ],
        ];
    }

    public static function nativeOperations(): array
    {
        $contract = '/api/v1/commercial/contracts/{contract}';
        $timebank = '/api/v1/commercial/clients/{client}/timebank';
        $routes = [
            'nexum.contracts.items' => [$contract.'/items', 'Paginated customer line pricing; internal cost, snapshot and rate details are excluded.'],
            'nexum.contracts.pricing' => [$contract.'/pricing', 'Native totals and revision; internal editor profit/cost summaries are excluded.'],
            'nexum.contracts.terms_status' => [$contract.'/terms', 'Returns snapshot presence and readiness, without snapshot text or generated terms.'],
            'nexum.contracts.item_defaults' => [$contract.'/item-defaults', 'Returns the native customer-facing fields without cost, snapshot, provider or rate details.'],
            'nexum.contracts.delivery' => [$contract.'/deliveries/{delivery}', 'Actor-owned delivery status without provider identifiers, preview hashes or recipients.'],
            'nexum.timebank.balance' => [$timebank, 'Paginated balance and revision; omits policy, rates and consumption details.'],
            'nexum.timebank.consumption' => [$timebank.'/consumptions/{consumption}', 'Returns source and reversal metadata without employee identity, notes or price details.'],
            'nexum.timebank.history' => [$timebank.'/history', 'Employee history with native source visibility and bounded pagination; omits reasons and detailed results.'],
            'nexum.timebank.correction' => [$timebank.'/corrections/{correction}', 'Employee correction metadata and minutes effects; omits reasons and sensitive result fields.'],
            'nexum.timebank.correction_operation' => [$timebank.'/operations/{operation}', 'Employee operation receipt scoped to original actor and customer; omits reasons and sensitive result fields.'],
        ];

        return array_map(static fn (array $route): array => ['method' => 'GET', 'path' => $route[0],
            'parity' => ['status' => 'partial', 'evidence' => $route[1]]], $routes);
    }

    public static function contract(int $client, int $id): Contracts
    {
        return Contracts::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id);
    }

    public static function consumptionScope(int $client, int $id): ClientContractTimeConsumption
    {
        return ClientContractTimeConsumption::query()->where('client_id', $client)
            ->whereHas('contract', fn ($contract) => $contract->where('client_id', $client))
            ->whereHas('contractItem', fn ($item) => $item->whereColumn('contract_items.contract_id', 'client_contract_time_consumptions.contract_id'))
            ->lockForUpdate()->findOrFail($id);
    }

    public static function correctionScope(int $client, int $id): TimebankCorrection
    {
        return TimebankCorrection::query()->where('client_id', $client)->lockForUpdate()->findOrFail($id);
    }

    public static function read(string $tool, array $args, Request $request): array
    {
        $clientId = (int) $args['client_id'];
        if (str_starts_with($tool, 'nexum.timebank.')) {
            $client = Client::query()->whereKey($clientId)->lockForUpdate()->firstOrFail();

            return match ($tool) {
                'nexum.timebank.balance' => self::balance($client, $args),
                'nexum.timebank.consumption' => self::consumption($client, (int) $args['consumption_id'], $request),
                'nexum.timebank.history' => self::timebankHistory($client, $args, $request),
                'nexum.timebank.correction' => self::timebankCorrection($client, (int) $args['correction_id'], $request),
                'nexum.timebank.correction_operation' => self::timebankOperation($client, (int) $args['operation_id'], $request),
            };
        }

        $contract = self::contract($clientId, (int) $args['contract_id']);
        $identity = ['contract_id' => $contract->id, 'revision' => CommercialRevision::of($contract)];

        return $identity + match ($tool) {
            'nexum.contracts.items' => AgentRecordPage::read($contract->items()->getQuery(), [], $args,
                static fn (ContractItem $item): array => $item->only(['id', ...self::LINE_FIELDS])),
            'nexum.contracts.pricing' => ['pricing' => $contract->pricingTotals()],
            'nexum.contracts.terms_status' => [
                'current' => app(ContractTermSnapshotReadiness::class)->isCurrent($contract),
                'editable' => $contract->isEditable(),
                'snapshot_present' => array_combine(BuildContractTermSnapshots::SNAPSHOT_FIELDS, array_map(
                    static fn (string $field): bool => filled($contract->{$field}), BuildContractTermSnapshots::SNAPSHOT_FIELDS)),
            ],
            'nexum.contracts.item_defaults' => ['item' => self::itemDefaults($contract, (int) $args['service_id'])],
            'nexum.contracts.delivery' => ['delivery' => self::delivery($contract, $args['delivery_id'], (int) $request->user()->id)],
        };
    }

    private static function itemDefaults(Contracts $contract, int $service): array
    {
        Services::query()->findOrFail($service);

        return Arr::only((new ContractItemWorkflow($contract))->defaults($service), ['service_id', ...self::LINE_FIELDS]);
    }

    private static function delivery(Contracts $contract, string $id, int $actor): array
    {
        $delivery = CommercialDeliveryAttempt::query()
            ->where('client_id', $contract->client_id)
            ->where('contract_id', $contract->id)
            ->where('actor_id', $actor)
            ->findOrFail($id);

        return Arr::only(app(CommercialDelivery::class)->projection($delivery), ['id', 'kind', 'state', 'expires_at', 'started_at', 'finished_at',
            'inbox_delivery_confirmed', 'provider_submission_confirmed', 'recovery_allowed', 'needs_reconciliation']);
    }

    private static function balance(Client $client, array $args): array
    {
        $date = isset($args['work_date']) ? Carbon::parse($args['work_date']) : today();
        $policy = app(ClientTimebankQuickPolicy::class)->get();
        $balances = app(CalculateClientTimebankBalances::class)->forClient($client, $date);
        $offset = (int) ($args['offset'] ?? 0);
        $items = $balances->slice($offset, (int) ($args['limit'] ?? 25))->map(static function (array $balance) use ($policy): array {
            return ['contract_id' => $balance['contract']->id, 'contract_item_id' => $balance['contract_item']->id,
                'service_id' => $balance['service']->id, 'period_start' => $balance['period_start']->toDateString(),
                'period_end' => $balance['period_end']->toDateString(), 'revision' => TimebankRevision::of($balance, $policy)]
                + Arr::only($balance, ['adjustment_minutes', 'effective_included_minutes', 'signed_balance_minutes', 'included_minutes', 'used_minutes',
                    'remaining_minutes', 'overused_minutes', 'allocated_ticket_minutes', 'pending_ticket_minutes', 'quick_minutes']);
        })->values();
        $next = $offset + $items->count();

        return ['client_id' => $client->id, 'work_date' => $date->toDateString(), 'items' => $items->all(),
            'next_offset' => $next < $balances->count() ? $next : null];
    }

    private static function consumption(Client $client, int $id, Request $request): array
    {
        $row = self::consumptionScope($client->id, $id);
        app(TimebankCorrectionWorkflow::class)->source($request, $client, 'quick', $row->id);
        $reversal = TimebankLedger::reversal('quick', $row->id);

        return $row->only(['id', 'client_id', 'contract_id', 'contract_item_id', 'work_date', 'minutes', 'source', 'rate_name', 'rate_unit',
            'rate_currency', 'period_start', 'period_end', 'overused_minutes'])
            + ['customer_charge_reversed' => $reversal !== null, 'correction_id' => $reversal?->id];
    }

    private static function timebankHistory(Client $client, array $args, Request $request): array
    {
        $nativeRequest = clone $request;
        $nativeRequest->query->replace([]);
        $nativeRequest->setJson(new InputBag(Arr::only($args, self::HISTORY_FILTERS)));
        $history = app(TimebankCorrectionWorkflow::class)->history($nativeRequest, $client);
        $offset = (int) ($args['offset'] ?? 0);
        $items = $history->slice($offset, (int) ($args['limit'] ?? 25))->map(static fn (array $row): array => Arr::only($row, [
            'kind', 'source_type', 'source_id', 'contract_item_id', 'effective_date', 'recorded_at', 'minutes', 'reversed', 'correction_id',
        ]))->values();
        $next = $offset + $items->count();

        return ['client_id' => $client->id, 'items' => $items->all(), 'next_offset' => $next < $history->count() ? $next : null];
    }

    private static function timebankCorrection(Client $client, int $id, Request $request): array
    {
        $workflow = app(TimebankCorrectionWorkflow::class);
        $workflow->authorize($request);

        return self::correctionProjection($workflow->read($request, $client, self::correctionScope($client->id, $id)));
    }

    public static function timebankOperation(Client $client, int $id, Request $request): array
    {
        $receipt = app(TimebankCorrectionController::class)->operation($request, $client, $id, app(TimebankCorrectionWorkflow::class))->getData(true);

        return ['operation_id' => $receipt['operation_id'], 'correction' => self::correctionProjection($receipt['data'])];
    }

    public static function correctionProjection(array $correction): array
    {
        return Arr::only($correction, ['id', 'client_id', 'kind', 'source_type', 'source_id', 'effective_date', 'created_at',
            'preserved_employee_time', 'financial_outcome']) + ['effects' => array_map(static fn (array $effect): array => Arr::only($effect, [
                'contract_item_id', 'period_start', 'period_end', 'adjustment_minutes', 'reversed_usage_minutes', 'reversed_covered_minutes',
                'reversed_billable_minutes',
            ]), $correction['effects'])];
    }
}
