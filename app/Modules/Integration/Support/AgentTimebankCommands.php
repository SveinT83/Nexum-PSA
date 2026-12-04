<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Actions\ExecuteCommercialCommand;
use App\Modules\Commercial\Actions\TimebankCorrectionWorkflow;
use App\Modules\Commercial\Models\CommercialCommandReceipt;
use App\Modules\Commercial\Models\Contracts\ContractItem;
use App\Modules\Economy\Support\EconomyMutex;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use stdClass;
use Symfony\Component\HttpFoundation\InputBag;

final class AgentTimebankCommands
{
    public const PACKAGE = 'timebank_adjustments';

    public const PREVIEW = 'nexum.timebank.adjustment_preview';

    public const APPLY = 'nexum.timebank.apply_adjustment';

    public const RECEIPT = self::APPLY.'_receipt';

    private const NATIVE_OPERATION = 'api.v1.commercial.timebank.corrections.adjustments';

    private const INPUT = ['contract_item_id', 'effective_date', 'mode', 'target_minutes', 'reason'];

    public static function definitions(): array
    {
        $base = ['permission' => 'commercial.timebank.adjust', 'pack' => self::PACKAGE, 'principal_kinds' => ['employee']];
        $reference = ['client_id' => 'id', 'contract_id' => 'id', 'contract_item_id' => 'id'];
        $input = $reference + ['effective_date' => 'date', 'mode' => 'timebank_adjustment_mode', 'target_minutes' => 'timebank_minutes?', 'reason' => 'reason'];

        return [
            self::PREVIEW => $base + [
                'description' => 'Preview a change to the available timebank minutes on a granted contract line. Custom mode takes target_minutes. Review the minutes and blockers before applying.',
                'fields' => $input,
            ],
            self::APPLY => $base + [
                'description' => 'Apply a reviewed timebank balance adjustment on the granted contract line. Supply the same inputs, the preview proof, the preview revision and a UUID idempotency key. Employee work records are preserved.',
                'fields' => $input + ['preview_proof' => 'preview_proof', 'expected_revision' => 'revision', 'idempotency_key' => 'uuid'],
                'write' => true,
            ],
            self::RECEIPT => $base + [
                'description' => 'Read your own committed timebank adjustment receipt using the original contract line and idempotency key.',
                'fields' => $reference + ['idempotency_key' => 'uuid'],
            ],
        ];
    }

    public static function nativeOperations(): array
    {
        $path = '/api/v1/commercial/clients/{client}/timebank/';

        return [
            self::PREVIEW => ['method' => 'POST', 'path' => $path.'adjustment-preview', 'parity' => ['status' => 'partial',
                'evidence' => 'Employee-only native preview with a customer and contract grant; omits the internal dependency digest.']],
            self::APPLY => ['method' => 'POST', 'path' => $path.'adjustments', 'parity' => ['status' => 'partial',
                'evidence' => 'Employee-only native command with preview and revision checks, actor-bound idempotency and an exact contract line; omits sensitive correction evidence.']],
        ];
    }

    public static function read(Request $request, stdClass $principal, string $tool, array $args): array
    {
        $workflow = app(TimebankCorrectionWorkflow::class);
        $workflow->authorize($request, 'adjustment');
        $client = self::scopedClient($principal, $tool, $args);
        if ($tool === self::PREVIEW) {
            $preview = $workflow->preview(self::nativeInput($request, $args), $client, 'adjustment');

            return Arr::except($preview, ['dependency', 'preview_token']) + ['preview_proof' => $preview['preview_token']];
        }

        $receipt = CommercialCommandReceipt::query()->where('actor_key', ExecuteCommercialCommand::actorKey($request))
            ->where('operation', self::NATIVE_OPERATION)->where('key_hash', hash('sha256', self::nativeKey($principal, $args['idempotency_key'])))->first();
        if (! $receipt || (int) data_get($receipt->result, 'data.client_id') !== $client->id
            || (int) data_get($receipt->result, 'data.effects.0.contract_item_id') !== (int) $args['contract_item_id']) {
            return ['operation_status' => 'not_found'];
        }

        return ['operation_status' => 'committed'] + AgentCommercialRecords::timebankOperation($client, $receipt->id, $request);
    }

    public static function apply(Request $request, array $args, string $correlation, ?string $taskReference): array
    {
        self::requireGrant(app(AgentAccessIdentity::class)->require($request), self::APPLY, $args);
        // Native timebank operations take the Economy mutex before actor, receipt and source locks.
        return app(EconomyMutex::class)->run(function () use ($request, $args, $correlation, $taskReference): array {
            User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $principal = app(AgentAccessIdentity::class)->require($request, true);
            $workflow = app(TimebankCorrectionWorkflow::class);
            $workflow->authorize($request, 'adjustment');
            $client = self::scopedClient($principal, self::APPLY, $args);
            $nativeRequest = self::nativeInput($request, $args);
            $nativeRoute = Route::getRoutes()->getByName(self::NATIVE_OPERATION);
            abort_unless($nativeRoute, 503);
            $nativeRequest->setRouteResolver(static fn () => $nativeRoute);
            $nativeRequest->headers->set('If-Match', $args['expected_revision']);
            $nativeRequest->headers->set('Idempotency-Key', self::nativeKey($principal, $args['idempotency_key']));
            $result = $workflow->apply($nativeRequest, $client, 'adjustment');
            DB::afterCommit(fn () => Log::info('agent_access.timebank_adjustment', ['principal' => $principal->id, 'user_id' => $principal->user_id,
                'client_id' => $client->id, 'contract_id' => (int) $args['contract_id'], 'operation_id' => $result['operation_id'],
                'correlation_id' => $correlation, 'task_reference' => $taskReference, 'replayed' => $result['replayed']]));

            return ['operation_id' => $result['operation_id'], 'replayed' => $result['replayed'],
                'correction' => AgentCommercialRecords::correctionProjection($result['data'])];
        }, advance: false);
    }

    private static function scopedClient(stdClass $principal, string $tool, array $args): Client
    {
        self::requireGrant($principal, $tool, $args);
        $client = (int) $args['client_id'];
        $contract = (int) $args['contract_id'];
        AgentCommercialRecords::contract($client, $contract);
        ContractItem::query()->where('contract_id', $contract)->lockForUpdate()->findOrFail($args['contract_item_id']);

        return Client::query()->findOrFail($client);
    }

    private static function requireGrant(stdClass $principal, string $tool, array $args): void
    {
        abort_unless($principal->kind === 'employee' && AgentAccessIdentity::grants($principal)->where('tool', $tool)
            ->where('client_id', (int) $args['client_id'])->where('object_id', (int) $args['contract_id'])->exists(), 403);
    }

    private static function nativeInput(Request $request, array $args): Request
    {
        $nativeRequest = clone $request;
        $nativeRequest->query->replace([]);
        $input = Arr::only($args, self::INPUT);
        if (isset($args['preview_proof'])) {
            $input['preview_token'] = $args['preview_proof'];
        }
        $input['contract_item_id'] = (int) $input['contract_item_id'];
        if (isset($input['target_minutes'])) {
            $input['target_minutes'] = (int) $input['target_minutes'];
        }
        $nativeRequest->setJson(new InputBag($input));

        return $nativeRequest;
    }

    private static function nativeKey(stdClass $principal, string $key): string
    {
        return 'mcp:'.hash('sha256', $principal->id.':'.strtolower($key));
    }
}
