<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Modules\Economy\Actions\EconomyOrderWorkflow;
use App\Modules\Economy\Models\EconomyOrder;
use App\Modules\Economy\Models\EconomyOrderLine;
use App\Modules\Economy\Support\EconomyAuthority;
use App\Modules\Economy\Support\EconomyMutex;
use App\Modules\Economy\Support\EconomyRevision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class AgentEconomyOrders
{
    public const CONTEXT = 'nexum.orders.context';

    public const WORKFLOW_CONTEXT = 'nexum.orders.workflow_context';

    public const LINES = 'nexum.orders.lines';

    public const READY = 'nexum.orders.mark_ready';

    public const DRAFT = 'nexum.orders.mark_draft';

    private const ACCESS = ['permission' => 'economy.order_manage', 'pack' => 'finance', 'principal_kinds' => ['employee']];

    public static function reads(): array
    {
        $customer = ['client_id' => 'id'];
        $order = $customer + ['order_id' => 'id'];

        return [
            self::CONTEXT => self::ACCESS + ['fields' => $customer, 'description' => 'Read native order statuses and default period for a granted customer.'],
            self::WORKFLOW_CONTEXT => self::ACCESS + ['fields' => $order, 'description' => 'Read an order’s current status, publication state and revision before making a local status change.'],
            self::LINES => self::ACCESS + ['fields' => $order + ['after' => 'cursor?', 'limit' => 'limit?'],
                'description' => 'Read recorded amounts and work dates on one granted customer order. Use next_after as after to continue.'],
        ];
    }

    public static function commands(): array
    {
        $base = self::ACCESS + ['fields' => ['order_id' => 'id', 'expected_revision' => 'revision']];

        return [
            self::READY => $base + ['description' => 'Mark a granted unpublished draft order ready. Use the revision from orders.workflow_context and keep the original idempotency key for receipt lookup.'],
            self::DRAFT => $base + ['description' => 'Move a granted unpublished ready order back to draft. Use the revision from orders.workflow_context and keep the original idempotency key for receipt lookup.'],
        ];
    }

    public static function nativeOperations(): array
    {
        $root = '/api/v1/economy/orders';
        $order = $root.'/{order}';
        $routes = [
            self::CONTEXT => ['GET', $root.'/context', 'A granted customer is required. Returns native status choices and period defaults.'],
            self::WORKFLOW_CONTEXT => ['GET', $order, 'Projects current order state, publication flag and the native revision under employee and customer authority.'],
            self::LINES => ['GET', $order.'/lines', 'Reads stored financial fields with cursor pagination. Excludes foreign lines, mismatched Ticket sources, descriptions and source metadata.'],
            self::READY => ['POST', $order.'/ready', 'Native draft-to-ready transition for an unpublished order, with required revision and a principal-bound receipt.'],
            self::DRAFT => ['POST', $order.'/draft', 'Native ready-to-draft transition for an unpublished order, with required revision and a principal-bound receipt.'],
        ];

        return array_map(static fn (array $route): array => ['method' => $route[0], 'path' => $route[1],
            'parity' => ['status' => 'partial', 'evidence' => $route[2]]], $routes);
    }

    public static function read(string $tool, array $args, Request $request): array
    {
        EconomyAuthority::check($request);
        $client = (int) $args['client_id'];
        if ($tool === self::CONTEXT) {
            Client::query()->findOrFail($client);

            return ['statuses' => ['draft', 'ready', 'approved', 'exported', 'manual_invoiced', 'cancelled'],
                'period_defaults' => ['period_start' => now()->startOfMonth()->toDateString(), 'period_end' => now()->endOfMonth()->toDateString()]];
        }

        $order = self::order($client, (int) $args['order_id']);
        if ($tool === self::WORKFLOW_CONTEXT) {
            return ['id' => $order->id, 'client_id' => $order->client_id, 'order_number' => $order->order_number,
                'status' => $order->status, 'portal_visible' => $order->isPortalVisible(), 'revision' => EconomyRevision::order($order)];
        }

        return AgentRecordPage::read(self::scopedLines($order), [], $args, static fn (EconomyOrderLine $line): array => $line->only([
            'id', 'work_date', 'line_type', 'quantity', 'unit', 'unit_price_ex_vat', 'line_total_ex_vat',
            'vat_rate', 'vat_amount', 'total_inc_vat', 'currency', 'status',
        ]));
    }

    public static function execute(string $tool, array $args, Request $request): EconomyOrder
    {
        EconomyAuthority::check($request);

        return app(EconomyMutex::class)->run(function () use ($tool, $args, $request): EconomyOrder {
            $order = self::order((int) $args['client_id'], (int) $args['order_id'], true);
            abort_if($order->isPortalVisible(), 409, 'Use the native workflow for an order visible in the customer portal.');
            abort_unless(self::scopedLines($order)->count() === $order->lines()->count(), 409, 'Review the order’s customer sources before changing its state.');
            abort_unless(hash_equals(EconomyRevision::order($order), $args['expected_revision']), 409);
            $action = $tool === self::READY ? 'ready' : 'draft';
            app(EconomyOrderWorkflow::class)->handle($order->id, $action, $request->user(), request: $request);

            return $order->refresh();
        }, advance: false);
    }

    public static function order(int $client, int $id, bool $lock = false): EconomyOrder
    {
        $query = EconomyOrder::query()->where('client_id', $client);

        return ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
    }

    private static function scopedLines(EconomyOrder $order): Builder
    {
        return $order->lines()->getQuery()->where('client_id', $order->client_id)
            ->where(fn (Builder $line) => $line->whereNull('ticket_id')
                ->orWhereHas('ticket', fn (Builder $ticket) => $ticket->where('client_id', $order->client_id)
                    ->whereNull('metadata->transfer_message_cutoff')));
    }
}
