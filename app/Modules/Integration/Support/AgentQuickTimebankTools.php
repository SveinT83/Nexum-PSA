<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Actions\CalculateClientTimebankBalances;
use App\Modules\Commercial\Actions\ExecuteCommercialCommand;
use App\Modules\Commercial\Controllers\Api\V1\CommercialTimebankController;
use App\Modules\Commercial\Http\Middleware\CommercialApiErrors;
use App\Modules\Commercial\Models\CommercialCommandReceipt;
use App\Modules\Commercial\Models\Contracts\ContractItem;
use App\Modules\Commercial\Support\ClientTimebankQuickPolicy;
use App\Modules\Commercial\Support\TimebankRevision;
use App\Modules\Economy\Support\EconomyMutex;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use stdClass;

final class AgentQuickTimebankTools
{
    public const PACKAGE = 'quick_timebank_consumption';

    private const CONTEXT = 'nexum.timebank.consumption_context';

    public const REGISTER = 'nexum.timebank.register_consumption';

    private const RECEIPT = self::REGISTER.'_receipt';

    private const OPERATION = 'api.v1.commercial.clients.timebank.consumptions.store';

    private const FIELDS = ['id', 'client_id', 'contract_id', 'contract_item_id', 'time_rate_id', 'work_date', 'minutes', 'source',
        'rate_name', 'rate_unit', 'rate_currency', 'period_start', 'period_end', 'overused_minutes'];

    public static function definitions(): array
    {
        $base = ['pack' => self::PACKAGE, 'principal_kinds' => ['employee']];
        $write = $base + ['permission' => 'commercial.timebank.quick-consume'];
        $line = ['client_id' => 'id', 'contract_item_id' => 'id'];

        return [
            self::CONTEXT => $base + ['permission' => 'client.view', 'description' => 'Read the native timebank balance revision, quick-registration rules and available rates for one granted contract line and date.',
                'fields' => $line + ['work_date' => 'date']],
            self::REGISTER => $write + ['write' => true, 'description' => 'Register quick timebank usage under your own identity on one granted contract line. Use the date, rate and revision from the consumption context. Reuse the same UUID if you retry.',
                'fields' => $line + ['work_date' => 'date', 'minutes' => 'id', 'note' => 'client_time_note?', 'time_rate_source' => 'client_time_rate',
                    'expected_revision' => 'revision', 'idempotency_key' => 'uuid']],
            self::RECEIPT => $write + ['description' => 'Read your own committed timebank registration using its original contract line and UUID.',
                'fields' => $line + ['idempotency_key' => 'uuid']],
        ];
    }

    public static function nativeOperations(): array
    {
        $path = '/api/v1/commercial/clients/{client}/timebank';

        return [
            self::CONTEXT => ['method' => 'GET', 'path' => $path, 'parity' => ['status' => 'partial',
                'evidence' => 'Reads native balance, rates, policy and revision for one granted contract line and date.']],
            self::REGISTER => ['method' => 'POST', 'path' => $path.'/consumptions', 'parity' => ['status' => 'partial',
                'evidence' => 'Native employee registration, quota, overuse policy, revision and idempotent receipt for one granted contract line; omits employee and private rate snapshot fields.']],
        ];
    }

    public static function read(Request $request, stdClass $principal, string $tool, array $args): array
    {
        self::authorize($request, $principal, $tool, $args);
        $client = Client::query()->findOrFail($args['client_id']);
        $item = self::contractItem($client->id, (int) $args['contract_item_id']);
        if ($tool === self::CONTEXT) {
            $date = Carbon::parse($args['work_date'])->startOfDay();
            $contract = $item->contract;
            abort_unless(in_array($contract->approval_status, ['approved', 'won'], true) && $contract->start_date && $date->gte($contract->start_date)
                && (! $contract->end_date || $date->lte($contract->end_date)), 404);
            $policy = app(ClientTimebankQuickPolicy::class)->get();
            $balance = app(CalculateClientTimebankBalances::class)->forContractItem($client, $contract, $item, $date);

            return ['client_id' => $client->id, 'contract_id' => $item->contract_id, 'contract_item_id' => $item->id,
                'work_date' => $date->toDateString(), 'period_start' => $balance['period_start']->toDateString(),
                'period_end' => $balance['period_end']->toDateString(), 'revision' => TimebankRevision::of($balance, $policy), 'policy' => $policy,
                'actor_can_overconsume' => $request->user()->can('commercial.timebank.overconsume'), 'time_rate_options' => $balance['time_rate_options']->values()->all()]
                + Arr::only($balance, ['adjustment_minutes', 'effective_included_minutes', 'used_minutes', 'remaining_minutes', 'overused_minutes']);
        }
        $receipt = CommercialCommandReceipt::query()->where('actor_key', ExecuteCommercialCommand::actorKey($request))->where('operation', self::OPERATION)
            ->where('key_hash', hash('sha256', self::key($principal, $args)))->first();
        $data = $receipt?->result['data'] ?? [];
        if (! $receipt || (int) ($data['client_id'] ?? 0) !== $client->id || (int) ($data['contract_item_id'] ?? 0) !== $item->id) {
            return ['operation_status' => 'not_found'];
        }
        AgentCommercialRecords::consumptionScope($client->id, (int) $data['id']);

        return ['operation_status' => 'committed', 'operation_id' => $receipt->id, 'data' => Arr::only($data, self::FIELDS)];
    }

    public static function execute(Request $request, array $args, string $correlation, ?string $taskReference): array
    {
        self::authorize($request, app(AgentAccessIdentity::class)->require($request), self::REGISTER, $args);

        return app(EconomyMutex::class)->run(function () use ($request, $args, $correlation, $taskReference): array {
            User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $principal = app(AgentAccessIdentity::class)->require($request, true);
            self::authorize($request, $principal, self::REGISTER, $args);
            $client = Client::query()->findOrFail($args['client_id']);
            $item = self::contractItem($client->id, (int) $args['contract_item_id'], lock: true);
            $route = Route::getRoutes()->getByName(self::OPERATION);
            abort_unless($route, 503);
            $route = clone $route;
            $native = Request::create('/api/v1/commercial/clients/'.$client->id.'/timebank/consumptions', 'POST',
                Arr::only($args, ['contract_item_id', 'time_rate_source', 'work_date', 'minutes', 'note']), server: ['HTTP_ACCEPT' => 'application/json']);
            $native->setUserResolver($request->getUserResolver());
            $route->bind($native);
            $native->setRouteResolver(static fn () => $route);
            $native->headers->set('If-Match', $args['expected_revision']);
            $native->headers->set('Idempotency-Key', self::key($principal, $args));
            $result = app(CommercialApiErrors::class)->handle($native, fn () => app(CommercialTimebankController::class)->store($native))->getData(true);
            DB::afterCommit(fn () => Log::info('agent_access.quick_timebank_consumption', ['principal' => $principal->id, 'user_id' => $principal->user_id,
                'client_id' => $client->id, 'contract_item_id' => $item->id, 'operation_id' => $result['operation_id'], 'replayed' => $result['replayed'],
                'correlation_id' => $correlation, 'task_reference' => $taskReference]));

            return Arr::only($result, ['operation_id', 'replayed']) + ['data' => Arr::only($result['data'], self::FIELDS)];
        }, advance: false);
    }

    public static function contractItem(int $client, int $id, bool $lock = false): ContractItem
    {
        $query = ContractItem::query()->whereHas('contract', fn ($contract) => $contract->where('client_id', $client))->with(['contract', 'service']);
        $item = (clone $query)->findOrFail($id);
        if ($lock) {
            AgentCommercialRecords::contract($client, (int) $item->contract_id);
            $item = $query->where('contract_id', $item->contract_id)->lockForUpdate()->findOrFail($id);
        }
        abort_unless($item->service?->timebank_enabled, 404);

        return $item;
    }

    private static function authorize(Request $request, stdClass $principal, string $tool, array $args): void
    {
        abort_unless($principal->kind === 'employee', 403);
        app(DomainApiAuthorization::class)->authorize($request, 'client.view');
        app(DomainApiAuthorization::class)->authorize($request, self::definitions()[$tool]['permission']);
        abort_unless(AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('client_id', (int) $args['client_id'])
            ->where('object_id', (int) $args['contract_item_id'])->exists(), 403);
    }

    private static function key(stdClass $principal, array $args): string
    {
        return 'mcp:'.hash('sha256', implode(':', [$principal->id, (int) $args['client_id'], (int) $args['contract_item_id'], strtolower($args['idempotency_key'])]));
    }
}
