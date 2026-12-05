<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\System\Integrations\Integration;
use App\Modules\Clients\Actions\ExecuteClientCommand;
use App\Modules\Clients\Controllers\Api\V1\ClientLicenceController;
use App\Modules\Clients\Models\ClientApiCommand;
use App\Modules\Integration\Models\CloudFactory\Operation;
use App\Modules\Integration\Models\CloudFactory\Subscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use stdClass;

final class AgentLicenceProviderTools
{
    public const PACKAGE = 'licence_provider';

    private const INPUT = [
        'issue' => ['offer_id' => 'uuid', 'quantity' => 'licence_issue_quantity'],
        'quantity' => ['quantity' => 'licence_quantity'],
        'renewal' => ['enabled' => 'boolean'],
        'status' => ['status' => 'licence_provider_status'],
    ];

    public static function operations(): array
    {
        $operations = [];
        foreach (self::INPUT as $kind => $fields) {
            $issue = $kind === 'issue';
            $op = ['method' => $issue ? 'POST' : 'PATCH', 'path' => '/api/v1/clients/{client}/licenses'.($issue ? '' : '/{subscription}/'.$kind),
                'routeName' => 'api.v1.clients.licenses.'.$kind, 'action' => ClientLicenceController::class.'@write',
                'permission' => 'client.view', 'additionalPermissions' => ['integration.cloudfactory_write'], 'nativeAbilities' => ['clients.licenses.write'],
                'principalKinds' => ['employee'], 'requestMedia' => ['application/json'], 'kind' => $kind, 'fields' => $fields,
                'parameters' => [['in' => 'path', 'name' => 'client', 'required' => true],
                    ['in' => 'header', 'name' => 'If-Match', 'required' => true], ['in' => 'header', 'name' => 'Idempotency-Key', 'required' => true]]];
            if (! $issue) {
                $op['parameters'][] = ['in' => 'path', 'name' => 'subscription', 'required' => true];
            }
            $operations['nexum.licenses.'.$kind] = $op;
        }

        return $operations;
    }

    public static function definitions(): array
    {
        $definitions = [];
        foreach (self::operations() as $tool => $op) {
            $readback = ' Use the licence revision from licenses.context or licenses.list. Use the receipt to check whether provider outcome is confirmed.';
            $description = match ($op['kind']) {
                'issue' => 'Submit issuance of one existing provider offer for this customer.',
                'quantity' => 'Submit a quantity change on the customer’s existing provider subscription.',
                'renewal' => 'Set automatic renewal on the customer’s existing provider subscription.',
                'status' => 'Submit activation or suspension of the customer’s existing Microsoft subscription.',
            };
            $base = ['pack' => self::PACKAGE, 'permission' => $op['permission'], 'principal_kinds' => $op['principalKinds'],
                'nativeAuthorization' => true, 'nativeAbilities' => $op['nativeAbilities'], 'additionalPermissions' => $op['additionalPermissions'],
                'fields' => ['client_id' => 'id', 'idempotency_key' => 'uuid', 'expected_revision' => 'revision']
                    + ($op['kind'] === 'issue' ? [] : ['subscription_id' => 'uuid']) + $op['fields']];
            $definitions[$tool] = $base + ['write' => true, 'openWorld' => true,
                'destructive' => in_array($op['kind'], ['status', 'quantity'], true), 'description' => $description.$readback];
            $definitions[$tool.'_receipt'] = $base + ['description' => 'Read the persisted receipt for this licence action using its original arguments and idempotency key.'];
        }

        return $definitions;
    }

    public static function nativeOperations(): array
    {
        return array_map(static fn (array $op): array => ['method' => $op['method'], 'path' => $op['path'], 'parity' => ['status' => 'partial',
            'evidence' => 'Invokes the original staff route with exact customer grant and same employee native PAT. Native provider gate and durable intent remain authoritative.']], self::operations());
    }

    public static function visible(string $tool, array $allowed): bool
    {
        return str_ends_with($tool, '_receipt') ? isset($allowed[substr($tool, 0, -8)]) : (bool) config('clients-api.provider_writes_enabled');
    }

    public static function authorize(Request $request, string $tool, array $args, bool $lock = false): PersonalAccessToken
    {
        $principal = app(AgentAccessIdentity::class)->require($request, $lock);
        $definition = self::definitions()[$tool] ?? abort(404);
        $token = AgentNativeOrganizationExecutor::nativeTokenFor($request, $principal);
        $client = (int) $args['client_id'];
        $tools = str_ends_with($tool, '_receipt') ? [$tool, substr($tool, 0, -8)] : [$tool];
        abort_unless($token && AgentNativeOrganizationExecutor::canInvoke($request, $principal, $definition)
            && AgentAccessIdentity::grants($principal)->where('client_id', $client)->where('object_id', 0)
                ->whereIn('tool', $tools)->distinct()->count('tool') === count($tools), 403);
        Client::query()->findOrFail($client);
        if (isset($args['subscription_id'])) {
            Subscription::query()->where('client_id', $client)->whereHas('integration', fn (Builder $query) => $query->where('type', 'cloudfactory'))
                ->whereHas('clientLink', fn (Builder $query) => $query->where('client_id', $client)
                    ->whereColumn('cloudfactory_client_links.integration_id', 'cloudfactory_subscriptions.integration_id'))
                ->where(fn (Builder $query) => $query->whereNull('contract_id')
                    ->orWhereHas('contract', fn (Builder $contract) => $contract->where('client_id', $client)))
                ->findOrFail($args['subscription_id']);
        }

        return $token;
    }

    public static function arguments(array $operation, array $args): array
    {
        $path = ['client' => (int) $args['client_id']];
        if ($operation['kind'] !== 'issue') {
            $path['subscription'] = $args['subscription_id'];
        }

        return ['path' => $path, 'headers' => ['If-Match' => $args['expected_revision'], 'Idempotency-Key' => $args['idempotency_key']],
            'body' => array_intersect_key($args, $operation['fields'])];
    }

    public static function receipt(Request $request, string $tool, array $args): array
    {
        return DB::transaction(function () use ($request, $tool, $args): array {
            $token = self::authorize($request, $tool, $args, lock: true);
            $op = self::operations()[substr($tool, 0, -8)];
            $native = self::arguments($op, $args);
            $client = $native['path']['client'];
            abort_unless(Schema::hasTable('client_api_commands'), 503);
            $command = ClientApiCommand::query()->where('actor_key', ExecuteClientCommand::staffActorKey($request->user()->id, $token->id))
                ->where('operation', $op['routeName'])->where('key_hash', hash('sha256', $args['idempotency_key']))
                ->where('resource_key', 'cloudfactory:'.$client)->firstOrFail();
            $path = ltrim(strtr($op['path'], ['{client}' => (string) $client, '{subscription}' => $native['path']['subscription'] ?? '']), '/');
            $hash = ExecuteClientCommand::requestHash($op['method'], $path, $native['body'], $args['expected_revision']);
            abort_unless(hash_equals($command->request_hash, $hash), 409, 'This key was already used with different input.');
            $result = ['client_id' => $client, 'operation_id' => $command->id, 'state' => $command->state, 'confirmed' => false,
                'reconciliation_required' => in_array($command->state, ['running', 'unknown'], true)];
            if ($command->state !== 'completed' || ! isset($command->result['provider_operation_id'])) {
                return $result;
            }
            $provider = Operation::query()->where('client_id', $client)
                ->where(function (Builder $query) use ($client, $native): void {
                    if (isset($native['path']['subscription'])) {
                        $query->where('subscription_id', $native['path']['subscription']);
                    } else {
                        $query->whereNull('subscription_id')->orWhereHas('subscription', fn (Builder $sub) => $sub->where('client_id', $client));
                    }
                })->findOrFail($command->result['provider_operation_id']);
            $data = $provider->only(['id', 'subscription_id', 'action', 'status', 'submitted_at', 'confirmed_at', 'failed_at']);
            $result['confirmed'] = $provider->status === 'confirmed';
            $result['reconciliation_required'] = in_array($provider->status, ['failed', 'unknown', 'pending'], true);
            $data += ['confirmed' => $result['confirmed'], 'reconciliation_required' => $result['reconciliation_required']];

            return $result + ['provider_operation_id' => $provider->id, 'data' => $data];
        }, 3);
    }
}
