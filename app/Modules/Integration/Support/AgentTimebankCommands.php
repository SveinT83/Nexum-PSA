<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Actions\ExecuteCommercialCommand;
use App\Modules\Commercial\Actions\TimebankCorrectionWorkflow;
use App\Modules\Commercial\Models\CommercialCommandReceipt;
use App\Modules\Commercial\Models\Contracts\ContractItem;
use App\Modules\Economy\Support\EconomyMutex;
use App\Modules\Task\Models\Task;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketTimeEntry;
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

    public const REVERSAL_PACKAGE = 'timebank_reversals';

    public const PREVIEW = 'nexum.timebank.adjustment_preview';

    public const APPLY = 'nexum.timebank.apply_adjustment';

    public const RECEIPT = self::APPLY.'_receipt';

    private const QUICK_PREVIEW = 'nexum.timebank.preview_quick_reversal';

    private const QUICK_APPLY = 'nexum.timebank.reverse_quick_charge';

    private const TICKET_PREVIEW = 'nexum.timebank.preview_ticket_reversal';

    private const TICKET_APPLY = 'nexum.timebank.reverse_ticket_charge';

    private const ADJUSTMENT_OPERATION = 'api.v1.commercial.timebank.corrections.adjustments';

    private const REVERSAL_OPERATION = 'api.v1.commercial.timebank.corrections.reversals';

    private const INPUT = ['contract_item_id', 'effective_date', 'mode', 'target_minutes', 'reason'];

    private const REVERSALS = [
        self::QUICK_PREVIEW => ['quick', 'consumption_id'],
        self::QUICK_APPLY => ['quick', 'consumption_id'],
        self::QUICK_APPLY.'_receipt' => ['quick', 'consumption_id'],
        self::TICKET_PREVIEW => ['ticket', 'time_entry_id'],
        self::TICKET_APPLY => ['ticket', 'time_entry_id'],
        self::TICKET_APPLY.'_receipt' => ['ticket', 'time_entry_id'],
    ];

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
        ] + self::reversalDefinitions(self::QUICK_PREVIEW, self::QUICK_APPLY, 'consumption_id', 'quick timebank charge')
            + self::reversalDefinitions(self::TICKET_PREVIEW, self::TICKET_APPLY, 'time_entry_id', 'Ticket or Task billing entry');
    }

    private static function reversalDefinitions(string $preview, string $apply, string $field, string $source): array
    {
        $base = ['permission' => 'commercial.timebank.reverse', 'pack' => self::REVERSAL_PACKAGE, 'principal_kinds' => ['employee']];
        $reference = ['client_id' => 'id', $field => 'id'];
        $input = $reference + ['reason' => 'reason'];

        return [
            $preview => $base + ['description' => "Preview reversal of the customer charge for one granted {$source}. Review the minute effects and any financial blockers.",
                'fields' => $input],
            $apply => $base + ['description' => "Reverse the reviewed customer charge for one granted {$source}. Reuse the reason, provide the preview proof and revision, and keep the UUID for retries. Employee work remains on the original record.",
                'fields' => $input + ['preview_proof' => 'preview_proof', 'expected_revision' => 'revision', 'idempotency_key' => 'uuid'],
                'write' => true, 'destructive' => true],
            $apply.'_receipt' => $base + ['description' => "Read your own committed reversal receipt for the original {$source} and idempotency key.",
                'fields' => $reference + ['idempotency_key' => 'uuid']],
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
            self::QUICK_PREVIEW => self::reversalRoute($path.'reversal-preview', 'Native preview for a granted quick consumption; omits draft line identifiers and internal validation data.'),
            self::TICKET_PREVIEW => self::reversalRoute($path.'reversal-preview', 'Native preview for a granted Ticket/Task billing entry, preserving current ticket and private task authorization.'),
            self::QUICK_APPLY => self::reversalRoute($path.'reversals', 'Native append-only reversal for a granted quick consumption; linked Economy lines require the native economy.update ability.'),
            self::TICKET_APPLY => self::reversalRoute($path.'reversals', 'Native append-only reversal for a granted Ticket/Task billing entry; linked Economy lines require the native economy.update ability.'),
        ];
    }

    private static function reversalRoute(string $path, string $evidence): array
    {
        return ['method' => 'POST', 'path' => $path, 'parity' => ['status' => 'partial', 'evidence' => $evidence]];
    }

    public static function isWrite(string $tool): bool
    {
        return in_array($tool, [self::APPLY, self::QUICK_APPLY, self::TICKET_APPLY], true);
    }

    public static function read(Request $request, stdClass $principal, string $tool, array $args): array
    {
        $workflow = app(TimebankCorrectionWorkflow::class);
        $kind = self::kind($tool);
        $workflow->authorize($request, $kind);
        $client = self::scopedClient($request, $principal, $tool, $args);
        if (in_array($tool, [self::PREVIEW, self::QUICK_PREVIEW, self::TICKET_PREVIEW], true)) {
            $preview = $workflow->preview(self::nativeInput($request, $tool, $args), $client, $kind);

            return Arr::except($preview, ['dependency', 'preview_token', 'draft_line_ids']) + ['preview_proof' => $preview['preview_token']];
        }

        $receipt = CommercialCommandReceipt::query()->where('actor_key', ExecuteCommercialCommand::actorKey($request))
            ->where('operation', self::operation($tool))->where('key_hash', hash('sha256', self::nativeKey($principal, $tool, $args)))->first();
        if (! $receipt || ! self::receiptMatches($receipt, $client, $tool, $args)) {
            return ['operation_status' => 'not_found'];
        }

        return ['operation_status' => 'committed'] + AgentCommercialRecords::timebankOperation($client, $receipt->id, $request);
    }

    public static function apply(Request $request, string $tool, array $args, string $correlation, ?string $taskReference): array
    {
        abort_unless(self::isWrite($tool), 403);
        self::requireGrant(app(AgentAccessIdentity::class)->require($request), $tool, $args);
        // Native timebank operations take the Economy mutex before actor, receipt and source locks.
        return app(EconomyMutex::class)->run(function () use ($request, $tool, $args, $correlation, $taskReference): array {
            User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $principal = app(AgentAccessIdentity::class)->require($request, true);
            $workflow = app(TimebankCorrectionWorkflow::class);
            $kind = self::kind($tool);
            $workflow->authorize($request, $kind);
            $client = self::scopedClient($request, $principal, $tool, $args);
            $nativeRequest = self::nativeInput($request, $tool, $args);
            $nativeRoute = Route::getRoutes()->getByName(self::operation($tool));
            abort_unless($nativeRoute, 503);
            $nativeRequest->setRouteResolver(static fn () => $nativeRoute);
            $nativeRequest->headers->set('If-Match', $args['expected_revision']);
            $nativeRequest->headers->set('Idempotency-Key', self::nativeKey($principal, $tool, $args));
            $result = $workflow->apply($nativeRequest, $client, $kind);
            DB::afterCommit(fn () => Log::info('agent_access.timebank_'.$kind, ['principal' => $principal->id, 'user_id' => $principal->user_id,
                'tool' => $tool, 'client_id' => $client->id, 'contract_id' => $args['contract_id'] ?? null,
                'object_id' => self::object($tool, $args), 'operation_id' => $result['operation_id'],
                'correlation_id' => $correlation, 'task_reference' => $taskReference, 'replayed' => $result['replayed']]));

            return ['operation_id' => $result['operation_id'], 'replayed' => $result['replayed'],
                'correction' => AgentCommercialRecords::correctionProjection($result['data'])];
        }, advance: false);
    }

    private static function scopedClient(Request $request, stdClass $principal, string $tool, array $args): Client
    {
        self::requireGrant($principal, $tool, $args);
        $client = (int) $args['client_id'];
        $record = Client::query()->findOrFail($client);
        $id = self::object($tool, $args);
        match (self::REVERSALS[$tool][0] ?? null) {
            'quick' => AgentCommercialRecords::consumptionScope($client, $id),
            'ticket' => self::ticketSource($request, $record, $id),
            default => self::adjustmentScope($client, $id, (int) $args['contract_item_id']),
        };

        return $record;
    }

    private static function adjustmentScope(int $client, int $contract, int $item): ContractItem
    {
        AgentCommercialRecords::contract($client, $contract);

        return ContractItem::query()->where('contract_id', $contract)->lockForUpdate()->findOrFail($item);
    }

    public static function validateTicketGrant(int $client, int $entry, User $actor): void
    {
        $request = Request::create('/api/v1/commercial/clients/'.$client.'/timebank/reversal-preview', 'POST');
        $request->setUserResolver(static fn () => $actor);
        self::ticketSource($request, Client::query()->findOrFail($client), $entry);
    }

    private static function ticketSource(Request $request, Client $client, int $id): TicketTimeEntry
    {
        $ticket = TicketTimeEntry::query()->whereKey($id)->value('ticket_id');
        Ticket::query()->where('client_id', $client->id)->lockForUpdate()->findOrFail($ticket);
        $entry = TicketTimeEntry::query()->where('ticket_id', $ticket)->lockForUpdate()->findOrFail($id);
        if ($entry->task_id) {
            Task::query()->where('client_id', $client->id)->lockForUpdate()->findOrFail($entry->task_id);
        }
        if ($entry->contract_item_id) {
            ContractItem::query()->whereHas('contract', fn ($contract) => $contract->where('client_id', $client->id))
                ->lockForUpdate()->findOrFail($entry->contract_item_id);
        }

        return app(TimebankCorrectionWorkflow::class)->source($request, $client, 'ticket', $entry->id);
    }

    private static function requireGrant(stdClass $principal, string $tool, array $args): void
    {
        abort_unless($principal->kind === 'employee' && AgentAccessIdentity::grants($principal)->where('tool', $tool)
            ->where('client_id', (int) $args['client_id'])->where('object_id', self::object($tool, $args))->exists(), 403);
    }

    private static function nativeInput(Request $request, string $tool, array $args): Request
    {
        $nativeRequest = clone $request;
        $nativeRequest->query->replace([]);
        $input = isset(self::REVERSALS[$tool]) ? ['reason' => $args['reason'], 'source_type' => self::REVERSALS[$tool][0], 'source_id' => self::object($tool, $args)]
            : Arr::only($args, self::INPUT);
        if (isset($args['preview_proof'])) {
            $input['preview_token'] = $args['preview_proof'];
        }
        if (isset($input['contract_item_id'])) {
            $input['contract_item_id'] = (int) $input['contract_item_id'];
        }
        if (isset($input['target_minutes'])) {
            $input['target_minutes'] = (int) $input['target_minutes'];
        }
        $nativeRequest->setJson(new InputBag($input));

        return $nativeRequest;
    }

    private static function object(string $tool, array $args): int
    {
        return (int) $args[self::REVERSALS[$tool][1] ?? 'contract_id'];
    }

    private static function kind(string $tool): string
    {
        return isset(self::REVERSALS[$tool]) ? 'reversal' : 'adjustment';
    }

    private static function operation(string $tool): string
    {
        return isset(self::REVERSALS[$tool]) ? self::REVERSAL_OPERATION : self::ADJUSTMENT_OPERATION;
    }

    private static function receiptMatches(CommercialCommandReceipt $receipt, Client $client, string $tool, array $args): bool
    {
        $data = $receipt->result['data'] ?? [];
        if ((int) ($data['client_id'] ?? 0) !== $client->id) {
            return false;
        }

        return isset(self::REVERSALS[$tool]) ? ($data['source_type'] ?? null) === self::REVERSALS[$tool][0]
            && (int) ($data['source_id'] ?? 0) === self::object($tool, $args)
            : (int) data_get($data, 'effects.0.contract_item_id') === (int) $args['contract_item_id'];
    }

    private static function nativeKey(stdClass $principal, string $tool, array $args): string
    {
        $key = strtolower($args['idempotency_key']);
        $parts = [$principal->id, $key];
        if (isset(self::REVERSALS[$tool])) {
            array_push($parts, (int) $args['client_id'], self::REVERSALS[$tool][0], self::object($tool, $args));
        }

        return 'mcp:'.hash('sha256', implode(':', $parts));
    }
}
