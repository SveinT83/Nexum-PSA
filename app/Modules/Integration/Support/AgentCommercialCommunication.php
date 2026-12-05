<?php

namespace App\Modules\Integration\Support;

use App\Modules\Commercial\Http\Middleware\CommercialApiErrors;
use App\Modules\Commercial\Models\CommercialDeliveryAttempt;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Services\CommercialDelivery;
use App\Modules\Commercial\Support\CommercialRevision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

final class AgentCommercialCommunication
{
    public const PREVIEW = 'nexum.contracts.preview_communication';

    public const PACKAGE = 'contract_communication';

    public const KINDS = ['quote', 'contract'];

    private const STATUS = 'nexum.contracts.delivery';

    private const HISTORY = 'nexum.contracts.delivery_history';

    private const REVIEW = 'nexum.contracts.review_communication_preview';

    private const ACCESS = ['pack' => self::PACKAGE, 'permission' => 'commercial.contract_manage', 'principal_kinds' => ['employee']];

    public static function commands(): array
    {
        return [self::PREVIEW => self::ACCESS + [
            'description' => 'Stage a native, unsent quote or contract communication preview for a granted draft. Supply the contract revision. The receipt includes the preview ID for review.',
            'fields' => ['contract_id' => 'id', 'expected_revision' => 'revision', 'kind' => 'contract_communication_kind'],
        ]];
    }

    public static function reads(): array
    {
        $contract = ['client_id' => 'id', 'contract_id' => 'id'];
        $delivery = $contract + ['delivery_id' => 'uuid'];

        return [
            self::STATUS => self::ACCESS + [
                'description' => 'Read your own customer-bound delivery outcome for a granted contract.',
                'fields' => $delivery,
            ],
            self::HISTORY => self::ACCESS + [
                'description' => 'List your customer-bound communication previews and delivery outcomes, newest first. Use next_offset for the next page.',
                'fields' => $contract + ['offset' => 'cursor?', 'limit' => 'limit?'],
            ],
            self::REVIEW => self::ACCESS + [
                'description' => 'Review the subject, billing recipient, document totals and dates of your own current unsent preview.',
                'fields' => $delivery,
            ],
        ];
    }

    public static function nativeOperations(): array
    {
        $base = '/api/v1/commercial/contracts/{contract}';
        $preview = ['method' => 'POST', 'path' => $base.'/communication-preview'];
        $delivery = ['method' => 'GET', 'path' => $base.'/deliveries/{delivery}'];

        return [
            self::PREVIEW => $preview + ['parity' => ['status' => 'partial', 'evidence' => 'Native local, revision-checked quote or contract preview and durable receipt; excludes resend and dispatch.']],
            self::REVIEW => $delivery + ['parity' => ['status' => 'partial', 'evidence' => 'Read the authenticated employee’s frozen preview summary for this delivery attempt.']],
            self::STATUS => $delivery + ['parity' => ['status' => 'partial', 'evidence' => 'Actor- and customer-bound delivery status without provider identifiers, preview hashes or recipients.']],
            self::HISTORY => $delivery + ['parity' => ['status' => 'partial', 'evidence' => 'Enumerate the same native attempts visible to the current actor for this authorized customer contract.']],
        ];
    }

    public static function preview(array $args, Request $request): array
    {
        $contract = AgentCommercialRecords::contract((int) $args['client_id'], (int) $args['contract_id']);
        abort_unless(hash_equals(CommercialRevision::of($contract), $args['expected_revision']), 409, 'The contract changed; review its current revision.');
        $attempt = app(CommercialApiErrors::class)->handle($request,
            fn () => app(CommercialDelivery::class)->preview($contract, $request->user(), $args['kind']));

        return [$contract->refresh(), self::status($attempt) + ['contract_revision' => CommercialRevision::of($contract)]];
    }

    public static function read(string $tool, array $args, Request $request): array
    {
        $contract = AgentCommercialRecords::contract((int) $args['client_id'], (int) $args['contract_id']);
        $attempts = self::attempts($contract, $request);
        if ($tool === self::HISTORY) {
            $offset = (int) ($args['offset'] ?? 0);
            $limit = (int) ($args['limit'] ?? 25);
            $page = $attempts->orderByDesc('created_at')->orderByDesc('id')->offset($offset)->limit($limit + 1)->get();

            return ['contract_id' => $contract->id, 'items' => $page->take($limit)->map(self::status(...))->values()->all(),
                'next_offset' => $page->count() > $limit ? $offset + $limit : null];
        }

        $attempt = $attempts->findOrFail($args['delivery_id']);
        $result = ['contract_id' => $contract->id, 'revision' => CommercialRevision::of($contract), 'delivery' => self::status($attempt)];
        if ($tool === self::REVIEW) {
            abort_unless($attempt->state === 'preview' && $attempt->expires_at->isFuture()
                && hash_equals($attempt->revision, app(CommercialDelivery::class)->revision($contract)), 409, 'The preview changed or expired.');
            $result['review'] = Arr::only($attempt->payload, ['to', 'subject']) + [
                'document' => Arr::only($attempt->payload['document'], ['document', 'dates', 'totals']),
            ];
        }

        return $result;
    }

    public static function authorizeReceipt(int $client, int $contractId, string $deliveryId, Request $request): void
    {
        $contract = AgentCommercialRecords::contract($client, $contractId);
        self::attempts($contract, $request)->findOrFail($deliveryId);
    }

    private static function attempts(Contracts $contract, Request $request): Builder
    {
        return CommercialDeliveryAttempt::query()->where('client_id', $contract->client_id)
            ->where('contract_id', $contract->id)->where('actor_id', $request->user()->id);
    }

    private static function status(CommercialDeliveryAttempt $attempt): array
    {
        return Arr::only(app(CommercialDelivery::class)->projection($attempt), ['id', 'kind', 'state', 'expires_at', 'started_at', 'finished_at',
            'inbox_delivery_confirmed', 'provider_submission_confirmed', 'recovery_allowed', 'needs_reconciliation']);
    }
}
