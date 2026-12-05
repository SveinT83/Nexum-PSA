<?php

declare(strict_types=1);

use App\Modules\Storage\Actions\ExecuteStorageApiCommand;
use App\Modules\Storage\Controllers\Api\V1\StorageController;
use App\Modules\Storage\Controllers\Api\V1\StorageWorkflowController;
use App\Modules\Storage\Support\StorageApiAccess;
use Illuminate\Routing\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

return static function (iterable $registered): array {
    $inventory = [
        'items.index' => ['items', ['GET'], 'items'],
        'items.store' => ['items', ['POST'], 'storeItem'],
        'items.show' => ['items/{item}', ['GET'], 'showItem'],
        'items.update' => ['items/{item}', ['PATCH', 'PUT'], 'updateItem'],
        'items.adjust' => ['items/{item}/adjust', ['POST'], 'adjustItem'],
        'items.destroy' => ['items/{item}', ['DELETE'], 'destroyItem'],
        'warehouses.index' => ['warehouses', ['GET'], 'warehouses'],
        'warehouses.store' => ['warehouses', ['POST'], 'storeWarehouse'],
        'warehouses.update' => ['warehouses/{warehouse}', ['PATCH', 'PUT'], 'updateWarehouse'],
        'boxes.index' => ['boxes', ['GET'], 'boxes'],
        'boxes.store' => ['boxes', ['POST'], 'storeBox'],
        'boxes.update' => ['boxes/{box}', ['PATCH', 'PUT'], 'updateBox'],
    ];
    $reference = [
        'boxes.show' => ['boxes/{box}', ['GET'], 'box'],
        'items.edit-context' => ['items/{item}/edit-context', ['GET'], 'item-edit-context'],
        'items.movements' => ['items/{item}/movements', ['GET'], 'movements'],
        'lookups.items' => ['lookups/items', ['GET'], 'item-lookup'],
        'rooms.index' => ['rooms', ['GET'], 'rooms'],
        'carriers.index' => ['carriers', ['GET'], 'carriers'],
        'suppliers.index' => ['suppliers', ['GET'], 'suppliers'],
        'suppliers.show' => ['suppliers/{supplier}', ['GET'], 'supplier'],
        'context' => ['context', ['GET'], 'context'],
        'summary' => ['summary', ['GET'], 'summary'],
        'settings.show' => ['settings', ['GET'], 'settings'],
        'settings.update' => ['settings', ['PUT'], 'settings-update'],
    ];

    $integer = ['type' => 'integer'];
    $string = ['type' => 'string'];
    $boolean = ['type' => 'boolean'];
    $number = ['type' => 'number'];
    $object = static fn (array $fields): array => ['type' => 'object', 'properties' => $fields];
    $list = static fn (array $item): array => ['type' => 'array', 'items' => $item];
    $fields = static fn (array $names, array $type): array => array_fill_keys($names, $type);
    $page = ['current_page' => $integer, 'last_page' => $integer, 'per_page' => $integer, 'total' => $integer,
        'from' => $integer, 'to' => $integer, 'next_page_url' => $string, 'prev_page_url' => $string];
    $wrappedPage = static fn (array $schema): array => ['data' => $list($schema),
        'meta' => $object($page), 'links' => $object($fields(['first', 'last', 'prev', 'next'], $string))];
    $nativePage = static fn (array $schema): array => ['data' => $list($schema)] + $page;
    $record = static fn (array $schema): array => ['data' => $schema, 'operation_id' => $string, 'replayed' => $boolean];

    $warehouseReference = $object(['id' => $integer, 'name' => $string, 'code' => $string]);
    $warehouse = $object($warehouseReference['properties'] + ['address' => $string, 'is_active' => $boolean,
        'items_count' => $integer, 'boxes_count' => $integer, 'created_at' => $string, 'updated_at' => $string]);
    $boxReference = $object(['id' => $integer, 'warehouse_id' => $integer, 'name' => $string, 'code_human' => $string]);
    $stock = $object(['id' => $integer, 'qty_on_hand' => $integer, 'qty_reserved' => $integer, 'status' => $string]);
    $box = $object($boxReference['properties'] + $fields(['uuid', 'barcode_value', 'barcode_type', 'status', 'created_at', 'updated_at'], $string)
        + ['room_id' => $integer, 'is_active' => $boolean, 'warehouse' => $warehouseReference, 'items_count' => $integer,
            'items' => $list($object($stock['properties'] + ['sku' => $string, 'name' => $string]))]);
    $supplier = $object(['id' => $integer, 'name' => $string, 'vendor_code' => $string]
        + $fields(['is_vendor', 'is_supplier', 'is_manufacturer', 'is_active'], $boolean));
    $item = $object($stock['properties']
        + $fields(['sku', 'name', 'short_description', 'long_description', 'manufacturer', 'manufacturer_part_number', 'ean_number', 'created_at', 'updated_at'], $string)
        + $fields(['warehouse_id', 'room_id', 'box_id', 'primary_vendor_id', 'manufacturer_vendor_id', 'qty_available', 'qty_incoming', 'reorder_point',
            'target_level', 'suggested_order_qty', 'lead_time_days', 'moq', 'default_warranty_months'], $integer)
        + $fields(['purchase_price', 'markup_percent', 'sale_price', 'vat_rate'], $number)
        + $fields(['has_serials', 'track_batch', 'expiry_enabled', 'becomes_asset', 'needs_reorder', 'should_order', 'can_be_ordered',
            'requires_customer_quote', 'tracking_configuration_locked', 'can_use_generic_adjustment'], $boolean)
        + ['warehouse' => $warehouseReference, 'box' => $boxReference, 'primary_supplier' => $supplier, 'manufacturer_vendor' => $supplier]);
    $responses = [
        'warehouses.index' => $wrappedPage($warehouse),
        'warehouses.store' => $record($warehouse),
        'warehouses.update' => $record($warehouse),
        'boxes.index' => $wrappedPage($box),
        'boxes.store' => $record($box),
        'boxes.update' => $record($box),
        'boxes.show' => $record($box),
        'items.index' => $wrappedPage($item),
        'items.show' => $record($item),
        'items.store' => $record($item),
        'items.update' => $record($item),
        // A stock-adjuster retains only fields that the adjustment permission
        // can always read. A receipt never caches pricing from a secondary role.
        'items.adjust' => $record($stock),
        'items.movements' => $nativePage($object($fields(['id', 'qty_before', 'qty_delta', 'qty_after'], $integer)
            + $fields(['type', 'created_at'], $string))),
        'items.edit-context' => $record($object(['item' => $item, 'tracking_configuration_locked' => $boolean,
            'can_use_generic_adjustment' => $boolean, 'warehouses' => $list($warehouseReference),
            'boxes' => $list($boxReference), 'default_vat_rate' => $number])),
        'lookups.items' => $nativePage($object(['id' => $integer, 'sku' => $string, 'name' => $string, 'warehouse_id' => $integer,
            'primary_vendor_id' => $integer, 'purchase_price' => $number, 'vat_rate' => $number, 'status' => $string, 'can_be_ordered' => $boolean])),
        'rooms.index' => $nativePage($object(['id' => $integer, 'warehouse_id' => $integer, 'name' => $string, 'code' => $string, 'is_active' => $boolean])),
        'carriers.index' => $nativePage($object(['id' => $integer, 'name' => $string, 'code' => $string, 'lifecycle_state' => $string])),
        'suppliers.index' => $nativePage($supplier),
        'suppliers.show' => $record($supplier),
        'context' => $record($object(['default_warehouse_id' => $integer, 'default_vat_rate' => $number,
            'warehouses' => $list($warehouseReference), 'boxes' => $list($boxReference), 'inventory_sorts' => $list($string)])),
        'summary' => $record($object($fields(['total_items', 'out_of_stock', 'should_order', 'reserved'], $integer))),
        'settings.show' => $record($object(['default_warehouse_id' => $integer, 'warehouses' => $list($warehouse)])),
        'settings.update' => $record($object(['default_warehouse_id' => $integer])),
    ];
    $pageParameter = ['name' => 'page', 'in' => 'query', 'schema' => $integer + ['minimum' => 1]];
    $sizeParameter = ['name' => 'per_page', 'in' => 'query', 'schema' => $integer + ['minimum' => 1, 'maximum' => 100]];
    $query = [
        'warehouses.index' => [['name' => 'q', 'in' => 'query', 'schema' => $string + ['maxLength' => 255]],
            ['name' => 'is_active', 'in' => 'query', 'schema' => $boolean], $pageParameter, $sizeParameter],
        'carriers.index' => [$pageParameter, $sizeParameter],
    ];

    $selected = $inventory + $reference;
    $found = [];
    $exported = [];
    $prefix = 'api.v1.storage.';
    foreach ($registered as $route) {
        if (! $route instanceof Route || ! str_starts_with($route->getName() ?? '', $prefix)) {
            continue;
        }
        $name = substr($route->getName(), strlen($prefix));
        if (! isset($selected[$name])) {
            continue;
        }
        [$path, $expectedMethods, $handler] = $selected[$name];
        $methods = array_values(array_diff($route->methods(), ['HEAD']));
        sort($methods);
        $middleware = $route->gatherMiddleware();
        $defaults = $route->defaults;
        $isInventory = isset($inventory[$name]);
        $action = $isInventory ? StorageController::class.'@'.$handler
            : StorageWorkflowController::class.($methods === ['GET'] ? '@read' : '@write');
        $permissions = $defaults['storage_permissions'] ?? [];
        $anyPermissions = $defaults['storage_any_permissions'] ?? [];
        $abilities = [];
        foreach ($middleware as $guard) {
            if (str_starts_with($guard, CheckAbilities::class.':')) {
                array_push($abilities, ...explode(',', substr($guard, strlen(CheckAbilities::class) + 1)));
            }
        }
        $permission = count($permissions) === 1 && $anyPermissions === [] ? $permissions[0] : null;
        if ($permissions === [] && $methods === ['GET'] && in_array('storage.view', $anyPermissions, true)) {
            $permission = 'storage.view'; // Use the inventory-view branch of native reference reads.
        }
        if (isset($found[$name]) || $route->uri() !== 'api/v1/storage/'.$path || $methods !== $expectedMethods
            || $route->getActionName() !== $action || (! $isInventory && ($defaults['storage_operation'] ?? null) !== $handler)
            || array_diff(['auth:sanctum', StorageApiAccess::class, ExecuteStorageApiCommand::class], $middleware)
            || ! $permission || ! $abilities || ($defaults['storage_abilities'] ?? $abilities) !== $abilities
            || ($defaults['storage_external'] ?? false) || ($defaults['storage_preview'] ?? false)) {
            throw new LogicException('Unreviewed Storage inventory route authority: '.$name);
        }
        $found[$name] = true;
        foreach ($methods as $method) {
            $row = ['method' => $method, 'path' => '/'.$route->uri(), 'routeName' => $route->getName(),
                'action' => $route->getActionName(), 'permission' => $permission, 'nativeAbilities' => $abilities];
            if ($method !== 'GET' && isset($defaults['storage_revision'])) {
                $row['requiredHeaders'] = ['If-Match'];
            }
            $supplement = [];
            if (isset($query[$name])) {
                $supplement['parameters'] = $query[$name];
            }
            if (isset($responses[$name])) {
                $supplement['responses'] = [($method === 'POST' && $name !== 'items.adjust' ? 201 : 200) => [
                    'description' => 'Reviewed inventory readback',
                    'content' => ['application/json' => ['schema' => $object($responses[$name])]],
                ]];
            }
            if ($supplement !== []) {
                $row['contractSupplement'] = $supplement;
            }
            $exported[] = $row;
        }
    }
    if ($missing = array_diff_key($selected, $found)) {
        throw new LogicException('Missing reviewed Storage inventory routes: '.implode(', ', array_keys($missing)));
    }

    return $exported;
};
