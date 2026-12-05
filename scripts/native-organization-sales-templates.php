<?php

declare(strict_types=1);

use App\Modules\Sales\Controllers\Api\V1\SalesQuoteTemplateWorkflowController;
use App\Modules\Sales\Http\Middleware\SalesApiFields;
use App\Modules\Sales\Http\Middleware\SalesApiGuard;
use Illuminate\Routing\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

return static function (iterable $registered): array {
    $prefix = 'api.v1.sales.quote-templates.';
    $base = 'api/v1/sales/quote-templates';
    $approved = [
        'catalog' => ['GET', 'api/v1/sales/quote-template-catalog', 'catalog'],
        'index' => ['GET', $base, 'index'],
        'show' => ['GET', $base.'/{template}', 'show'],
        'store' => ['POST', $base, 'store'],
        'update' => ['PUT', $base.'/{template}', 'update'],
        'destroy' => ['DELETE', $base.'/{template}', 'destroy'],
        'lines.store' => ['POST', $base.'/{template}/lines', 'storeLine'],
        'lines.destroy' => ['DELETE', $base.'/{template}/lines/{line}', 'destroyLine'],
        'acknowledgements.store' => ['POST', $base.'/{template}/acknowledgements', 'storeAcknowledgement'],
        'acknowledgements.destroy' => ['DELETE', $base.'/{template}/acknowledgements/{acknowledgement}', 'destroyAcknowledgement'],
    ];
    $found = [];
    foreach ($registered as $route) {
        if (! $route instanceof Route || ! str_starts_with($route->getName() ?? '', $prefix)) {
            continue;
        }
        $name = substr($route->getName(), strlen($prefix));
        if (! isset($approved[$name])) {
            continue;
        }
        [$method, $uri, $handler] = $approved[$name];
        $action = SalesQuoteTemplateWorkflowController::class.'@'.$handler;
        $scope = 'sales.quote_templates.'.($method === 'GET' ? 'read' : 'manage');
        $middleware = $route->gatherMiddleware();
        $abilities = array_values(array_filter($middleware, static fn (string $entry): bool => str_starts_with($entry, CheckAbilities::class.':')));
        if (isset($found[$name]) || $route->uri() !== $uri || $route->getActionName() !== $action
            || array_values(array_diff($route->methods(), ['HEAD'])) !== [$method]
            || array_diff(['auth:sanctum', SalesApiGuard::class, SalesApiFields::class], $middleware)
            || $abilities !== [CheckAbilities::class.':'.$scope]
            || ($route->defaults['sales_permission'] ?? null) !== 'sales.manage_settings'
            || ($route->defaults['sales_admin'] ?? null) !== true) {
            throw new LogicException('Sales quote template route or authority changed: '.$name);
        }
        $found[$name] = ['method' => $method, 'path' => '/'.$uri, 'routeName' => $route->getName(), 'action' => $action,
            'permission' => 'sales.manage_settings', 'nativeAbilities' => [$scope], 'principalKinds' => ['employee']];
    }
    if ($missing = array_diff_key($approved, $found)) {
        throw new LogicException('Missing organization Sales template routes: '.implode(', ', array_keys($missing)));
    }

    // The published choice map declares strings, but native billing cadences are structured records.
    $cadence = ['type' => 'object', 'properties' => array_fill_keys(['label', 'summary_label', 'unit', 'suffix'], ['type' => 'string'])];
    $catalog = [
        'type' => 'object',
        'properties' => ['data' => ['allOf' => [
            ['$ref' => '#/components/schemas/SalesTemplateCatalog'],
            ['type' => 'object', 'properties' => ['billing_cadences' => ['type' => 'object', 'additionalProperties' => $cadence]]],
        ]]],
    ];
    $found['catalog']['contractSupplement'] = ['responses' => [200 => [
        'description' => 'Authorized organization Sales template catalogue.',
        'content' => ['application/json' => ['schema' => $catalog]],
    ]]];

    return array_values($found);
};
