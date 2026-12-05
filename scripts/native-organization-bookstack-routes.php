<?php

declare(strict_types=1);

use App\Modules\Integration\Controllers\Api\V1\BookStackSyncController;
use Illuminate\Routing\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

return static function (iterable $registered): array {
    $approved = ['status' => ['GET', 'integration.bookstack.read'], 'test' => ['POST', 'integration.bookstack.run'],
        'pull' => ['POST', 'integration.bookstack.run'], 'push' => ['POST', 'integration.bookstack.run']];
    $prefix = 'api.v1.integrations.book-stack.';
    $routes = [];
    foreach ($registered as $route) {
        if (! $route instanceof Route || ! str_starts_with($route->getName() ?? '', $prefix)) {
            continue;
        }
        $handler = substr($route->getName(), strlen($prefix));
        if (! isset($approved[$handler])) {
            continue;
        }

        [$method, $scope] = $approved[$handler];
        $uri = 'api/v1/integrations/book-stack/'.$handler;
        $action = BookStackSyncController::class.'@'.$handler;
        $middleware = $route->gatherMiddleware();
        $abilities = array_values(array_filter($middleware, static fn ($guard): bool => str_starts_with($guard, CheckAbilities::class.':')));
        if (isset($routes[$handler]) || $route->uri() !== $uri || $route->getActionName() !== $action
            || array_values(array_diff($route->methods(), ['HEAD'])) !== [$method]
            || ! in_array('auth:sanctum', $middleware, true) || $abilities !== [CheckAbilities::class.':'.$scope]) {
            throw new LogicException('BookStack integration route changed: '.$handler);
        }
        $routes[$handler] = ['method' => $method, 'path' => '/'.$uri, 'routeName' => $route->getName(), 'action' => $action,
            'permission' => 'integration.bookstack_manage', 'nativeAbilities' => [$scope], 'principalKinds' => ['employee', 'agent']];
    }
    if ($missing = array_diff_key($approved, $routes)) {
        throw new LogicException('Missing BookStack integration routes: '.implode(', ', array_keys($missing)));
    }

    return array_values($routes);
};
