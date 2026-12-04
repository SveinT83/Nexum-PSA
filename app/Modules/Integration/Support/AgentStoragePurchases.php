<?php

namespace App\Modules\Integration\Support;

use App\Modules\Storage\Models\Item;
use App\Modules\Storage\Models\PurchaseOrder;
use App\Modules\Storage\Models\PurchaseOrderLine;
use App\Modules\Storage\Queries\StorageApiQuery;
use App\Modules\Storage\Resources\Api\V1\PurchaseOrderLineResource;
use App\Modules\Storage\Resources\Api\V1\PurchaseOrderResource;
use App\Modules\Storage\Support\StorageApiAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;

final class AgentStoragePurchases
{
    private const EMPLOYEE = ['pack' => 'storage_purchases', 'principal_kinds' => ['employee']];

    private const ORDER = ['client_id' => 'id', 'purchase_order_id' => 'id'];

    private const ORDER_FIELDS = ['id', 'po_number', 'supplier_name_snapshot', 'status', 'status_changed_at',
        'closed_at', 'cancelled_at', 'ordered_at', 'expected_at', 'currency', 'progress', 'lines_count'];

    private const LINE_FIELDS = ['id', 'purchase_order_id', 'item_id', 'item_name_snapshot', 'sku_snapshot', 'supplier_sku_snapshot',
        'qty_ordered', 'qty_received', 'qty_cancelled', 'qty_outstanding', 'unit_cost', 'tax_rate', 'currency', 'expected_at', 'cancelled_at'];

    public static function definitions(): array
    {
        $view = self::EMPLOYEE + ['permission' => 'storage.purchase_view'];
        $page = ['after' => 'cursor?', 'limit' => 'limit?'];

        return [
            'nexum.storage.guide' => ['pack' => 'storage_reference', 'principal_kinds' => ['employee'], 'permission' => 'storage.view',
                'description' => 'Read the Nexum storage guide. Topics are inventory, items, suppliers, picking, purchasing and automation.',
                'fields' => ['client_id' => 'id', 'topic' => 'query?']],
            'nexum.purchases.list' => $view + [
                'description' => 'List purchase orders whose lines all belong to the granted customer. Search by purchase order number. Use next_after to continue.',
                'fields' => ['client_id' => 'id', 'q' => 'query?', 'status' => 'storage_purchase_status?'] + $page,
            ],
            'nexum.purchases.order' => $view + [
                'description' => 'Read status, expected date, supplier snapshot and quantity totals of a purchase order fully linked to the granted customer.',
                'fields' => self::ORDER,
            ],
            'nexum.purchases.lines' => $view + [
                'description' => 'Read stored article and quantity fields for a fully customer-linked purchase order. Pass next_after as after for the next page.',
                'fields' => self::ORDER + $page,
            ],
            'nexum.purchases.line' => $view + [
                'description' => 'Read the quantity and article snapshot for one line within a granted purchase order that belongs wholly to this customer.',
                'fields' => self::ORDER + ['purchase_line_id' => 'id'],
            ],
            'nexum.purchases.item' => self::EMPLOYEE + ['permission' => 'storage.view',
                'description' => 'Read the article identifier and tracking flags for an item used on the granted customer’s order. Requires current purchase-order view permission as well.',
                'fields' => self::ORDER + ['item_id' => 'id'],
            ],
            'nexum.purchases.edit_context' => self::EMPLOYEE + ['permission' => 'storage.purchase_manage',
                'description' => 'Read a customer-linked draft or placed purchase order’s current status and whether there is shipment or receiving history.',
                'fields' => self::ORDER,
            ],
            'nexum.purchases.receiving_context' => self::EMPLOYEE + ['permission' => 'storage.purchase_receive',
                'description' => 'Read whether a purchase order fully linked to this customer is open for receiving and how many units remain outstanding.',
                'fields' => self::ORDER,
            ],
        ];
    }

    public static function nativeOperations(): array
    {
        $collection = '/api/v1/storage/purchase-orders';
        $order = $collection.'/{purchaseOrder}';
        $routes = [
            'nexum.purchases.list' => [$collection, 'Purpose-bound order list with fully proved customer linkage and safe summary fields.'],
            'nexum.purchases.order' => [$order, 'Whole-order scope verified before projection; drops free text, ticket and provider metadata.'],
            'nexum.purchases.lines' => [$order, 'Page the safe native order-line fields under a wholly customer-linked order.'],
            'nexum.purchases.line' => [$order, 'Exact line lookup against the wholly customer-linked order; ticket reading remains separate.'],
            'nexum.purchases.item' => ['/api/v1/storage/items/{item}', 'Article identity and tracking flags for an item referenced on the granted order only.'],
            'nexum.purchases.edit_context' => [$order.'/edit-context', 'Customer-linked order state and operational-history flag, with no installation-wide supplier or inventory references.'],
            'nexum.purchases.receiving_context' => [$order.'/receiving-context', 'Native receiving preconditions and quantity summary, without provider/placement data or write token.'],
        ];

        return array_map(static fn (array $route): array => ['method' => 'GET', 'path' => $route[0],
            'parity' => ['status' => 'partial', 'evidence' => $route[1]]], $routes)
            + ['nexum.storage.guide' => ['method' => 'GET', 'path' => '/api/v1/storage/docs',
                'parity' => ['status' => 'verified', 'evidence' => 'Tests compare the complete Markdown bytes with the native Storage docs response for every supported topic.']]];
    }

    public static function read(string $tool, array $args, Request $request): array
    {
        $actor = StorageApiAccess::actor();
        abort_unless((int) $actor->id === (int) $request->user()?->id, 403);
        StorageApiAccess::authorize($actor, [self::definitions()[$tool]['permission']]);
        $client = (int) $args['client_id'];
        if ($tool === 'nexum.storage.guide') {
            $native = Request::create('/api/v1/storage/docs', 'GET', Arr::only($args, ['topic']));
            $native->setUserResolver($request->getUserResolver());
            $route = Route::getRoutes()->getByName('api.v1.storage.docs');
            abort_unless($route && ($route->defaults['storage_operation'] ?? null) === 'docs', 503);
            $native->setRouteResolver(static fn () => $route);
            $document = app(StorageApiQuery::class)->handle($native);
            $contents = file_get_contents($document->getFile()->getPathname());
            abort_unless(is_string($contents), 503);

            return ['content_type' => 'text/markdown', 'markdown' => $contents];
        }
        if ($tool === 'nexum.purchases.list') {
            $query = self::projectableOrders($client)->when(isset($args['status']), fn (Builder $query) => $query->where('status', $args['status']));

            return AgentRecordPage::read($query, ['po_number'], $args, fn (PurchaseOrder $order): array => self::projectOrder($order, $request));
        }
        if ($tool === 'nexum.purchases.item') {
            StorageApiAccess::authorize($actor, ['storage.purchase_view']);
        }
        $order = self::order($client, (int) $args['purchase_order_id']);

        return match ($tool) {
            'nexum.purchases.order' => ['data' => self::projectOrder($order, $request)],
            'nexum.purchases.lines' => AgentRecordPage::read(self::lines($order, $client), [], $args,
                fn (PurchaseOrderLine $line): array => self::projectLine($line, $request)),
            'nexum.purchases.line' => ['data' => self::projectLine(self::lines($order, $client)->findOrFail($args['purchase_line_id']), $request)],
            'nexum.purchases.item' => ['data' => self::item($order, $client, (int) $args['item_id'])],
            'nexum.purchases.edit_context' => self::editContext($order, $request),
            'nexum.purchases.receiving_context' => self::receivingContext($order, $request),
        };
    }

    public static function order(int $client, int $id): PurchaseOrder
    {
        return self::projectableOrders($client)->findOrFail($id);
    }

    private static function projectableOrders(int $client): Builder
    {
        return self::customerOrders(PurchaseOrder::query(), $client)->withExists(['shipments', 'receipts'])
            ->withCount('lines')->withSum('lines as qty_ordered_total', 'qty_ordered')
            ->withSum('lines as qty_received_total', 'qty_received')->withSum('lines as qty_cancelled_total', 'qty_cancelled');
    }

    private static function customerOrders(Builder $orders, int $client): Builder
    {
        return $orders->whereHas('lines')
            ->whereDoesntHave('lines', function (Builder $lines) use ($client): void {
                $lines->whereDoesntHave('ticket', function (Builder $tickets) use ($client): void {
                    $tickets->where('client_id', $client)
                        ->whereHas('workContext', fn (Builder $context) => $context->clientContext()->where('client_id', $client))
                        ->whereJsonDoesntContainKey('metadata->transfer_message_cutoff');
                })->orWhere(function (Builder $line): void {
                    $line->whereNotNull('ticket_planned_line_id')
                        ->whereDoesntHave('ticketPlannedLine', fn (Builder $planned) => $planned->whereColumn('ticket_planned_lines.ticket_id', 'storage_purchase_order_lines.ticket_id'));
                });
            });
    }

    private static function lines(PurchaseOrder $order, int $client): Builder
    {
        return $order->lines()->getQuery()->whereHas('purchaseOrder', fn (Builder $orders) => self::customerOrders($orders, $client));
    }

    private static function projectOrder(PurchaseOrder $order, Request $request): array
    {
        return Arr::only((new PurchaseOrderResource($order))->resolve($request), self::ORDER_FIELDS);
    }

    private static function projectLine(PurchaseOrderLine $line, Request $request): array
    {
        return Arr::only((new PurchaseOrderLineResource($line))->resolve($request), self::LINE_FIELDS);
    }

    private static function item(PurchaseOrder $order, int $client, int $itemId): array
    {
        return Item::query()->whereIn('id', self::lines($order, $client)->select('item_id'))->findOrFail($itemId)
            ->only(['id', 'sku', 'name', 'has_serials', 'track_batch', 'expiry_enabled', 'status']);
    }

    private static function editContext(PurchaseOrder $order, Request $request): array
    {
        abort_unless(in_array($order->status, [PurchaseOrder::STATUS_DRAFT, PurchaseOrder::STATUS_ORDERED], true),
            409, 'This purchase order is locked for normal editing.');

        return ['data' => ['purchase_order' => self::projectOrder($order, $request),
            'has_operational_history' => $order->shipments_exists || $order->receipts_exists]];
    }

    private static function receivingContext(PurchaseOrder $order, Request $request): array
    {
        abort_unless(in_array($order->status, [PurchaseOrder::STATUS_ORDERED, PurchaseOrder::STATUS_PARTIALLY_RECEIVED], true),
            409, 'This purchase order is not open for receiving.');
        $projected = self::projectOrder($order, $request);
        abort_unless($projected['progress']['qty_outstanding'] > 0, 409, 'This purchase order has no outstanding quantity.');

        return ['data' => ['purchase_order' => $projected]];
    }
}
