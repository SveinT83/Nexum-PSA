<?php

declare(strict_types=1);

use App\Modules\DataExchange\Controllers\Api\V1\DataExchangeController;
use App\Modules\DataExchange\Http\Middleware\DataExchangeApiGuard;
use Illuminate\Routing\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

return static function (iterable $registered): array {
    $approved = [
        'api.v1.data-exchange.sources.index' => ['api/v1/data-exchange/sources', 'sources'],
        'api.v1.data-exchange.sources.show' => ['api/v1/data-exchange/sources/{sourceKey}', 'source'],
    ];
    $found = [];
    foreach ($registered as $route) {
        $name = $route instanceof Route ? $route->getName() : null;
        if (! isset($approved[$name])) {
            continue;
        }
        [$uri, $handler] = $approved[$name];
        $action = DataExchangeController::class.'@'.$handler;
        $middleware = $route->gatherMiddleware();
        $abilities = array_values(array_filter($middleware, static fn (string $guard): bool => str_starts_with($guard, CheckAbilities::class.':')));
        if (isset($found[$name]) || $route->uri() !== $uri || $route->getActionName() !== $action
            || array_values(array_diff($route->methods(), ['HEAD'])) !== ['GET']
            || array_diff(['auth:sanctum', DataExchangeApiGuard::class], $middleware)
            || $abilities !== [CheckAbilities::class.':data_exchange.read']
            || ($route->defaults['dx_ability'] ?? null) !== 'read' || ($route->defaults['dx_permission'] ?? null) !== 'view') {
            throw new LogicException('Data Exchange source catalogue route or authority changed: '.$name);
        }
        $found[$name] = ['method' => 'GET', 'path' => '/'.$uri, 'routeName' => $name, 'action' => $action,
            'permission' => 'data_exchange.view', 'nativeAbilities' => ['data_exchange.read'], 'principalKinds' => ['employee']];
    }
    if ($missing = array_diff_key($approved, $found)) {
        throw new LogicException('Missing Data Exchange source catalogue routes: '.implode(', ', array_keys($missing)));
    }

    return array_values($found);
};
