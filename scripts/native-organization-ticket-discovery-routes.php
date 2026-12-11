<?php

declare(strict_types=1);

use App\Modules\Integration\Http\Middleware\RequireDomainApiPermission;
use App\Modules\Ticket\Controllers\Api\V1\TicketReadbackController;
use Illuminate\Routing\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

return static function (iterable $registered): array {
    $handlers = ['api.v1.tickets.capabilities' => 'capabilities', 'api.v1.tickets.context' => 'context'];
    $permission = 'ticket.view|ticket.create|ticket.update';
    $ability = 'tickets.read';
    $routes = [];

    foreach ($registered as $route) {
        if (! $route instanceof Route || ! isset($handlers[$route->getName() ?? ''])) {
            continue;
        }
        $name = $route->getName();
        $handler = $handlers[$name];
        $uri = 'api/v1/tickets/'.$handler;
        $action = TicketReadbackController::class.'@'.$handler;
        $middleware = $route->gatherMiddleware();
        $nativeAbilities = array_values(array_filter($middleware, static fn (string $guard): bool => str_starts_with($guard, CheckAbilities::class.':')));
        $permissions = array_values(array_filter($middleware, static fn (string $guard): bool => str_starts_with($guard, RequireDomainApiPermission::class.':')));

        if (isset($routes[$name]) || $route->uri() !== $uri || $route->getActionName() !== $action
            || array_values(array_diff($route->methods(), ['HEAD'])) !== ['GET']
            || ! in_array('auth:sanctum', $middleware, true)
            || $nativeAbilities !== [CheckAbilities::class.':'.$ability] || $permissions !== [RequireDomainApiPermission::class.':'.$permission]) {
            throw new LogicException('Ticket discovery route changed: '.$name);
        }

        $routes[$name] = ['method' => 'GET', 'path' => '/'.$uri, 'routeName' => $name, 'action' => $action,
            'permission' => $permission, 'nativeAbilities' => [$ability], 'principalKinds' => ['employee']];
    }

    if ($missing = array_diff_key($handlers, $routes)) {
        throw new LogicException('Missing Ticket discovery routes: '.implode(', ', array_keys($missing)));
    }

    return array_values($routes);
};
