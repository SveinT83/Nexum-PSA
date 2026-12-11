<?php

declare(strict_types=1);

use App\Modules\Storage\Actions\ExecuteStorageApiCommand;
use App\Modules\Storage\Controllers\Api\V1\StorageWorkflowController;
use App\Modules\Storage\Support\StorageApiAccess;
use App\Modules\Storage\Support\StorageApiErrors;
use Illuminate\Routing\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

/** The installation policy routes are separate from supplier profiles, imports, and orders. */
return static function (iterable $registered): array {
    $policy = '/api/v1/storage/automation-policy';
    $permission = 'storage.purchase_import_policy_manage';
    $approved = [
        'api.v1.storage.policy.show' => ['GET', $policy, 'read', 'policy', 'storage.policy.read', null],
        'api.v1.storage.policy.preview' => ['POST', $policy.'/preview', 'read', 'preview', 'storage.policy.update', 'policy'],
        'api.v1.storage.policy.update' => ['PUT', $policy, 'write', 'policy-update', 'storage.policy.update', null],
    ];
    $fields = ['runtime_mode', 'default_warehouse_id', 'ai_agent_id', 'ai_mode', 'amount_tolerance', 'max_lines',
        'max_quantity_per_line', 'max_order_total', 'max_new_items', 'supplier_bootstrap_mode', 'new_item_mode',
        'silent_success', 'daily_digest_enabled', 'confirm'];
    $found = [];
    foreach ($registered as $route) {
        if (! $route instanceof Route || ! isset($approved[$route->getName()])) {
            continue;
        }
        $name = $route->getName();
        [$method, $path, $handler, $operation, $ability, $preview] = $approved[$name];
        $middleware = $route->gatherMiddleware();
        $defaults = $route->defaults;
        $action = StorageWorkflowController::class.'@'.$handler;
        if (isset($found[$name]) || '/'.$route->uri() !== $path || array_values(array_diff($route->methods(), ['HEAD'])) !== [$method]
            || $route->getActionName() !== $action
            || array_diff(['auth:sanctum', StorageApiAccess::class, StorageApiErrors::class, ExecuteStorageApiCommand::class], $middleware)
            || array_values(array_filter($middleware, static fn ($item): bool => str_starts_with($item, CheckAbilities::class.':'))) !== [CheckAbilities::class.':'.$ability]
            || ($defaults['storage_permissions'] ?? null) !== [$permission] || ($defaults['storage_any_permissions'] ?? null) !== []
            || ($defaults['storage_abilities'] ?? null) !== [$ability] || ($defaults['storage_operation'] ?? null) !== $operation
            || ($defaults['storage_revision'] ?? null) !== 'policy' || ($defaults['storage_revision_parameter'] ?? null) !== 'policy'
            || ($defaults['storage_external'] ?? null) !== false || ($defaults['storage_preview'] ?? null) !== ($preview !== null)
            || ($defaults['storage_preview_target'] ?? null) !== $preview || ($defaults['storage_key_required'] ?? null) !== ($method === 'PUT')
            || ($defaults['storage_fields'] ?? null) !== ($method === 'GET' ? [] : $fields)) {
            throw new LogicException('Unreviewed Storage automation policy route: '.$name);
        }
        $row = ['method' => $method, 'path' => $path, 'routeName' => $name, 'action' => $action,
            'permission' => $permission, 'nativeAbilities' => [$ability], 'principalKinds' => ['employee']];
        if ($preview !== null) {
            $row['readOnly'] = true;
        }
        $found[$name] = $row;
    }
    if ($missing = array_diff_key($approved, $found)) {
        throw new LogicException('Missing Storage automation policy routes: '.implode(', ', array_keys($missing)));
    }

    return array_values($found);
};
