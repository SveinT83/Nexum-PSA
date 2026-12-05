<?php

namespace App\Modules\Integration\Support;

use App\Modules\Commercial\Actions\ExecuteCommercialCommand;
use App\Modules\Commercial\Controllers\Api\V1\CommercialCommunicationController;
use App\Modules\Commercial\Models\CommercialCommandReceipt;
use App\Modules\Commercial\Models\CommercialDeliveryAttempt;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use stdClass;

final class AgentCommercialDeliveryReceipt
{
    public const PACKAGE = 'contract_delivery_operation';

    public const TOOL = 'nexum.contracts.delivery_operation';

    private const PATH = '/api/v1/commercial/operations/{operation}';

    private const RECEIPT_TYPES = [
        'api.v1.commercial.contracts.communication-preview' => [['quote', 'contract', 'resend'], ['preview']],
        'api.v1.commercial.contracts.send-quote' => [['quote'], ['queued', 'no_recipient']],
        'api.v1.commercial.contracts.send-contract' => [['contract'], ['queued', 'no_recipient']],
        'api.v1.commercial.contracts.resend' => [['resend'], ['queued']],
        'api.v1.commercial.contracts.deliveries.recover' => [['quote', 'contract', 'resend'], ['queued']],
    ];

    public static function definitions(): array
    {
        return [self::TOOL => [
            'pack' => self::PACKAGE, 'permission' => self::operation()['permission'], 'principal_kinds' => ['employee'], 'nativeAuthorization' => true,
            'fields' => ['client_id' => 'id', 'contract_id' => 'id', 'operation_id' => 'id'],
            'description' => 'Read your original Commercial delivery operation receipt for the granted contract. Returns the state recorded by the command and the delivery attempt ID. Use the delivery tool for current status. A recorded operation does not confirm email delivery.',
        ]];
    }

    public static function operation(): array
    {
        return [
            'method' => 'GET', 'path' => self::PATH,
            'routeName' => 'api.v1.commercial.operations.show',
            'action' => CommercialCommunicationController::class.'@operation',
            'permission' => 'commercial.contract_manage', 'nativeAbilities' => ['commercial.operations.read'],
            'principalKinds' => ['employee'],
            'parameters' => [['in' => 'path', 'name' => 'operation', 'required' => true]],
        ];
    }

    public static function nativeOperations(): array
    {
        return [self::TOOL => ['method' => 'GET', 'path' => self::PATH, 'parity' => ['status' => 'partial',
            'evidence' => 'Original receipt handler with the employee’s native credential; exact contract grant and original customer-bound delivery attempt required. Limited to Commercial communication receipts and selected status metadata.']]];
    }

    public static function grants(stdClass $principal): Builder
    {
        return AgentAccessIdentity::grants($principal)->where('tool', self::TOOL)->where('object_id', '>', 0);
    }

    public static function authorize(Request $request, array $args): CommercialCommandReceipt
    {
        $principal = app(AgentAccessIdentity::class)->require($request, lock: true);
        $client = (int) $args['client_id'];
        $contract = (int) $args['contract_id'];
        abort_unless(AgentNativeOrganizationExecutor::canInvoke($request, $principal, self::operation())
            && self::grants($principal)->where('client_id', $client)->where('object_id', $contract)->lockForUpdate()->first(), 403);
        AgentCommercialRecords::contract($client, $contract);

        return CommercialCommandReceipt::query()->where('actor_key', ExecuteCommercialCommand::actorKey($request))
            ->whereIn('operation', array_keys(self::RECEIPT_TYPES))->lockForUpdate()
            ->findOrFail($args['operation_id'], ['id', 'operation', 'created_at']);
    }

    public static function project(CommercialCommandReceipt $receipt, array $body, array $args, int $actor): array
    {
        $recorded = $body['data']['result']['data'] ?? null;
        $operation = $receipt->operation;
        [$kinds, $states] = self::RECEIPT_TYPES[$operation];
        abort_unless(is_array($recorded) && (int) ($body['data']['id'] ?? 0) === (int) $receipt->id
            && ($body['data']['operation'] ?? null) === $operation
            && (string) ($recorded['contract_id'] ?? '') === (string) (int) $args['contract_id']
            && is_string($recorded['id'] ?? null) && Str::isUuid($recorded['id'])
            && in_array($recorded['kind'] ?? null, $kinds, true)
            && in_array($recorded['state'] ?? null, $states, true), 404);
        $delivery = CommercialDeliveryAttempt::query()->where('client_id', (int) $args['client_id'])
            ->where('contract_id', (int) $args['contract_id'])->where('actor_id', $actor)->where('kind', $recorded['kind'])
            ->findOrFail($recorded['id'], ['id']);

        return ['operation_id' => $receipt->id, 'operation' => $operation, 'recorded_at' => $receipt->created_at->toISOString(),
            'contract_id' => (int) $args['contract_id'], 'delivery_id' => $delivery->id, 'kind' => $recorded['kind'],
            'recorded_state' => $recorded['state']];
    }
}
