<?php

namespace App\Modules\Integration\Support;

use App\Http\Middleware\EnforceTechRoutePermission;
use App\Models\Core\User;
use App\Modules\Sales\Models\SalesQuoteVersion;
use App\Modules\Sales\Support\TicketQuotePdfEvidence;
use App\Modules\Storage\Models\Item;
use App\Modules\Storage\Models\PurchaseOrderLine;
use App\Modules\Ticket\Actions\ConvertApprovedTicketPlannedLine;
use App\Modules\Ticket\Actions\DeleteTicketPlannedLine;
use App\Modules\Ticket\Actions\ProcessAcceptedTicketQuote;
use App\Modules\Ticket\Actions\RequestTicketPurchase;
use App\Modules\Ticket\Actions\StoreTicketPlannedLine;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketPlannedLine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use stdClass;

final class AgentTicketPlannedLineTools
{
    public const PACKAGE = 'ticket_planned_line_commands';

    public const READ = 'nexum.tickets.planned_line';

    public const ADD = 'nexum.tickets.create_storage_planned_line';

    public const REMOVE = 'nexum.tickets.delete_storage_planned_line';

    public const CONVERT = 'nexum.tickets.convert_approved_planned_line';

    public const PURCHASE = 'nexum.tickets.request_planned_line_purchase';

    private const TICKET = ['client_id' => 'id', 'ticket_id' => 'id'];

    private const LINE = self::TICKET + ['planned_line_id' => 'id'];

    public static function definitions(): array
    {
        $access = ['pack' => self::PACKAGE, 'principal_kinds' => ['employee'], 'nativeAuthorization' => true];
        $write = $access + ['nativeAbilities' => ['tickets.actions'], 'write' => true];
        $reviewedLine = self::LINE + ['expected_revision' => 'revision', 'idempotency_key' => 'uuid'];

        $tools = [
            self::READ => $access + ['nativeAbilities' => ['tickets.costs.read'], 'permission' => 'ticket.view',
                'fields' => self::LINE, 'description' => 'Read the exact planned line in the granted ticket and its current revision.'],
            self::ADD => $write + ['permission' => 'ticket.plan_cost', 'additionalPermissions' => ['storage.view'],
                'fields' => self::TICKET + ['storage_item_id' => 'id', 'quantity' => 'quote_quantity', 'expected_revision' => 'revision', 'idempotency_key' => 'uuid'],
                'description' => 'Add an active Storage item as a planned line using the current ticket revision. Nexum uses the catalog terms and existing quote workflow.'],
            self::REMOVE => $write + ['permission' => 'ticket.plan_cost', 'destructive' => true, 'fields' => $reviewedLine,
                'description' => 'Delete one unapproved Storage-backed planned line using its current revision.'],
            self::CONVERT => $write + ['permission' => 'ticket.update|storage.reserve', 'fields' => $reviewedLine,
                'description' => 'Convert one eligible customer-approved line to a pending cost or stock reservation under the matching native right.'],
            self::PURCHASE => $write + ['permission' => 'storage.purchase_manage', 'fields' => $reviewedLine,
                'description' => 'Create a draft purchase need for one explicitly approved, orderable line. Returns the customer’s own purchase line.'],
        ];
        foreach ([self::ADD, self::REMOVE, self::CONVERT, self::PURCHASE] as $name) {
            $tools[$name.'_receipt'] = array_replace($tools[$name], ['fields' => self::TICKET + ['idempotency_key' => 'uuid'],
                'write' => false, 'destructive' => false, 'description' => 'Read the committed receipt for '.$name.' on this granted ticket.']);
        }

        return $tools;
    }

    public static function nativeOperations(): array
    {
        $collection = '/api/v1/tickets/{ticket}/planned-lines';
        $line = $collection.'/{plannedLine}';
        $routes = [
            self::READ => ['GET', $collection, 'Exact safe projection of a nested record in the native collection.'],
            self::ADD => ['POST', $collection, 'Native Storage item planning, quote lifecycle and workflow with an explicit ticket and active catalog item.'],
            self::REMOVE => ['DELETE', $line, 'Native deletion of one unapproved Storage line without pending or accepted linked fulfilment.'],
            self::CONVERT => ['POST', $line.'/convert', 'Native selective conversion under the employee, with exact accepted selection and matching price and quantity.'],
            self::PURCHASE => ['POST', $line.'/purchase', 'Native selected-line draft purchase need under the employee and scoped own-line readback.'],
        ];

        return array_map(static fn (array $route): array => ['method' => $route[0], 'path' => $route[1],
            'parity' => ['status' => 'partial', 'evidence' => $route[2]]], $routes);
    }

    public static function grants(stdClass $principal, string $name): \Illuminate\Database\Query\Builder
    {
        return AgentAccessIdentity::grants($principal)->where('tool', $name)->where('object_id', '>', 0);
    }

    public static function validateGrant(string $name, int $client, int $ticket, User $actor): void
    {
        abort_unless($actor->isActive() && ! $actor->isSystemActor(), 403);
        $definition = self::definitions()[$name];
        foreach ([$definition['permission'], ...($definition['additionalPermissions'] ?? [])] as $group) {
            abort_unless(collect(explode('|', $group))->contains(fn ($right) => app(EnforceTechRoutePermission::class)->allowsActor($actor, $right)), 403);
        }
        AgentTicketTimeTools::ticket($client, $ticket, lock: true);
    }

    public static function dispatch(Request $request, string $name, array $args, string $correlation, ?string $taskReference): array
    {
        return DB::transaction(function () use ($request, $name, $args, $correlation, $taskReference): array {
            $principal = app(AgentAccessIdentity::class)->require($request, true);
            $definition = self::definitions()[$name];
            $client = (int) $args['client_id'];
            $ticketId = (int) $args['ticket_id'];
            abort_unless($principal->kind === 'employee' && self::grants($principal, $name)->where('client_id', $client)
                ->where('object_id', $ticketId)->exists() && AgentNativeOrganizationExecutor::canInvoke($request, $principal, $definition), 403);
            $token = AgentNativeOrganizationExecutor::nativeTokenFor($request, $principal);
            abort_unless($token !== null, 403);
            $actor = (clone $request->user())->withAccessToken($token);
            $ticket = AgentTicketTimeTools::ticket($client, $ticketId, lock: true);
            if ($name === self::READ) {
                return ['data' => self::project($ticket->plannedLines()->findOrFail($args['planned_line_id']))];
            }

            $receiptOnly = str_ends_with($name, '_receipt');
            $operation = $receiptOnly ? substr($name, 0, -8) : $name;
            $key = strtolower($args['idempotency_key']);
            unset($args['idempotency_key']);
            ksort($args);
            $fingerprint = hash('sha256', json_encode($args, JSON_THROW_ON_ERROR));
            $receipt = DB::table('mcp_operation_receipts')->where('principal_id', $principal->id)
                ->where('tool', $operation)->where('idempotency_key', $key)->first();
            if ($receipt) {
                abort_unless((int) $receipt->client_id === $client && (int) $receipt->scope_object_id === $ticketId, 404);
                abort_unless($receiptOnly || hash_equals($receipt->fingerprint, $fingerprint), 409);
                $result = json_decode($receipt->result, true, flags: JSON_THROW_ON_ERROR);
                if ($operation === self::CONVERT) {
                    self::conversionPermission($request, $result['data']['kind'] === 'storage_reservation');
                }

                return $result;
            }
            if ($receiptOnly) {
                return ['status' => 'not_found'];
            }

            $data = self::apply($request, $name, $ticket, $args, $actor);
            $result = ['status' => 'committed', 'receipt_id' => (string) Str::uuid(), 'client_id' => $client,
                'object_id' => $data['id'], 'tool' => $operation, 'correlation_id' => $correlation, 'data' => $data];
            DB::table('mcp_operation_receipts')->insert(['id' => $result['receipt_id'], 'principal_id' => $principal->id, 'tool' => $name,
                'scope_object_id' => $ticketId, 'client_id' => $client, 'idempotency_key' => $key, 'fingerprint' => $fingerprint,
                'result' => json_encode($result, JSON_THROW_ON_ERROR), 'correlation_id' => $correlation,
                'task_reference' => $taskReference, 'created_at' => now(), 'updated_at' => now()]);
            DB::afterCommit(fn () => Log::info('agent_access.tool', ['principal' => $principal->id, 'user_id' => $actor->id,
                'organization' => $principal->organization_id, 'environment' => $principal->environment, 'tool' => $name,
                'client_id' => $client, 'ticket_id' => $ticketId, 'correlation_id' => $correlation, 'task_reference' => $taskReference,
                'result' => 'success']));

            return $result;
        }, 3);
    }

    private static function apply(Request $request, string $operation, Ticket $ticket, array $args, User $actor): array
    {
        if ($operation === self::ADD) {
            abort_unless(hash_equals(AgentTicketCommands::revision($ticket), $args['expected_revision']), 409);
            Item::query()->where('status', 'active')->lockForUpdate()->findOrFail($args['storage_item_id']);

            $line = app(StoreTicketPlannedLine::class)->handle($ticket,
                ['storage_item_id' => $args['storage_item_id'], 'quantity' => $args['quantity']], $actor);

            return self::project($ticket->plannedLines()->findOrFail($line->id));
        }

        $line = $ticket->plannedLines()->lockForUpdate()->findOrFail($args['planned_line_id']);
        abort_unless(hash_equals(self::revision($line), $args['expected_revision']), 409, 'The planned line has changed.');
        if ($operation === self::REMOVE) {
            abort_unless($line->source_type === 'storage_item' && $line->storage_item_id !== null && $line->approved_quote_version_id === null
                && $line->converted_cost_entry_id === null && ! $line->purchaseOrderLine()->exists(), 409);
            app(DeleteTicketPlannedLine::class)->handle($ticket, $line, $actor);

            return ['id' => (int) $line->id, 'deleted' => true];
        }

        [$version, $selection] = self::acceptedSelection($ticket, $line);
        $item = $line->storage_item_id !== null
            ? Item::query()->where('status', 'active')->lockForUpdate()->findOrFail($line->storage_item_id) : null;
        if ($operation === self::CONVERT) {
            self::conversionPermission($request, $item !== null);
            abort_if($line->purchaseOrderLine()->exists(), 409, 'This line already has a purchase need.');
            abort_unless((float) $selection['discount_value'] === 0.0
                && (float) $selection['unit_price_ex_vat'] === (float) $line->unit_price_ex_vat
                && (! $item || ((float) $selection['unit_price_ex_vat'] === (float) $item->sale_price
                    && (int) $item->qty_available >= (int) $line->quantity)), 409,
                'The approved price, discount or available stock needs separate handling.');
            $record = app(ConvertApprovedTicketPlannedLine::class)->handle($ticket, $line, $actor);
            $kind = $item ? 'storage_reservation' : 'manual_cost';
        } else {
            abort_unless($item !== null && ! $line->converted_cost_entry_id && ! $line->purchaseOrderLine()->exists(), 409);
            $record = app(RequestTicketPurchase::class)->handle($ticket, $line, $actor);
            abort_unless((int) $record->ticket_id === (int) $ticket->id && (int) $record->ticket_planned_line_id === (int) $line->id, 409);
            $kind = 'purchase_need';
        }
        app(ProcessAcceptedTicketQuote::class)->reconcileManualLine($version, $line->fresh(), (int) $selection['id'], $record, $actor);
        $fields = $record instanceof PurchaseOrderLine
            ? ['id', 'ticket_id', 'item_id', 'qty_ordered', 'qty_received']
            : ['id', 'ticket_id', 'quantity', 'status', 'billing_status'];

        return $record->only($fields) + ['planned_line_id' => $line->id, 'kind' => $kind];
    }

    private static function acceptedSelection(Ticket $ticket, TicketPlannedLine $line): array
    {
        abort_unless($line->status === 'approved' && $line->approved_quote_version_id, 409, 'Customer acceptance of this line is required.');
        $context = $ticket->salesContext()->lockForUpdate()->firstOrFail();
        $version = SalesQuoteVersion::query()->where('quote_id', $context->quote_id)
            ->whereHas('quote.opportunity', fn ($opportunity) => $opportunity->whereKey($context->opportunity_id)
                ->where('client_id', $ticket->client_id)->whereJsonDoesntContainKey('metadata->'.TicketQuotePdfEvidence::CUSTOMER_REVISION))
            ->lockForUpdate()->findOrFail($line->approved_quote_version_id);
        abort_unless($version->status === 'accepted' && $version->accepted_at, 409, 'The approved quote is no longer accepted.');
        $acceptance = $version->acceptanceSnapshot()->firstOrFail();
        $matches = collect($acceptance->selected_lines)->filter(fn ($selected) => is_array($selected)
            && (int) data_get($selected, 'source_snapshot.ticket_planned_line_id') === (int) $line->id);
        abort_unless($matches->count() === 1, 409, 'The line is missing from the selected customer acceptance snapshot.');
        $selection = $matches->first();
        abort_unless($version->lines()->whereKey($selection['id'])->exists()
            && in_array((int) $selection['id'], array_map('intval', $acceptance->selected_line_ids ?? []), true)
            && $selection['source_type'] === $line->source_type && (int) $selection['source_id'] === (int) $line->source_id
            && ($line->storage_item_id === null || (int) $selection['source_id'] === (int) $line->storage_item_id)
            && (float) $selection['quantity'] === (float) $line->quantity && floor((float) $line->quantity) === (float) $line->quantity,
            409, 'The current item or quantity differs from the supported customer-approved scope.');

        return [$version, $selection];
    }

    private static function conversionPermission(Request $request, bool $storage): void
    {
        app(DomainApiAuthorization::class)->authorize($request, $storage ? 'storage.reserve' : 'ticket.update');
    }

    private static function project(TicketPlannedLine $line): array
    {
        return $line->only(['id', 'ticket_id', 'storage_item_id', 'name', 'quantity', 'unit', 'unit_price_ex_vat', 'status'])
            + ['revision' => self::revision($line)];
    }

    private static function revision(TicketPlannedLine $line): string
    {
        $fields = $line->getRawOriginal();
        ksort($fields);

        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
    }
}
