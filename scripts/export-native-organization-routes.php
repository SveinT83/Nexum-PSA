<?php

declare(strict_types=1);

use App\Modules\Integration\Http\Middleware\RequireDomainApiPermission;
use Illuminate\Contracts\Console\Kernel;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$routes = [];
foreach ($app->make('router')->getRoutes() as $route) {
    $uri = '/'.$route->uri();
    // These namespaces administer installation-wide commercial and ticket reference data.
    if (! preg_match('~^/api/v1/(commercial/(services|packages|costs|terms|slas|time-rates|units|settings)|ticket-(types|queues|statuses|priorities))(/|$)~D', $uri)) {
        continue;
    }
    $abilities = [];
    $permissions = [];
    $middleware = $route->gatherMiddleware();
    foreach ($middleware as $guard) {
        if (str_starts_with($guard, CheckAbilities::class.':')) {
            array_push($abilities, ...explode(',', substr($guard, strlen(CheckAbilities::class) + 1)));
        }
        if (str_starts_with($guard, RequireDomainApiPermission::class.':')) {
            $permissions[] = substr($guard, strlen(RequireDomainApiPermission::class) + 1);
        }
    }
    if (isset($route->defaults['commercial_permission'])) {
        $permissions[] = $route->defaults['commercial_permission'];
    }
    if (count($permissions) !== 1 || ! $abilities || ! in_array('auth:sanctum', $middleware, true)
        || ! $route->getName() || ! str_starts_with($route->getActionName(), 'App\\Modules\\')) {
        throw new LogicException('Unreviewed native route authority for '.$uri);
    }
    foreach (array_diff($route->methods(), ['HEAD']) as $method) {
        $routes[] = ['method' => $method, 'path' => $uri, 'routeName' => $route->getName(),
            'action' => $route->getActionName(), 'permission' => $permissions[0], 'nativeAbilities' => $abilities];
    }
}
$routes = array_merge($routes, (require __DIR__.'/native-organization-company-routes.php')($app->make('router')->getRoutes()));
$routes = array_merge($routes, (require __DIR__.'/native-organization-ticket-discovery-routes.php')($app->make('router')->getRoutes()));
$stockRoutes = require __DIR__.'/native-organization-stock-routes.php';
$routes = array_merge($routes, $stockRoutes($app->make('router')->getRoutes()));
$routes = array_merge($routes, (require __DIR__.'/native-organization-storage-policy-routes.php')($app->make('router')->getRoutes()));
$referenceRoutes = require __DIR__.'/native-organization-reference-routes.php';
$routes = array_merge($routes, $referenceRoutes($app->make('router')->getRoutes()));
$workflowRoutes = require __DIR__.'/native-organization-workflow-routes.php';
$routes = array_merge($routes, $workflowRoutes($app->make('router')->getRoutes()));
$routes = array_merge($routes, (require __DIR__.'/native-organization-business-settings.php')($app->make('router')->getRoutes()));
$routes = array_merge($routes, (require __DIR__.'/native-organization-bookstack-routes.php')($app->make('router')->getRoutes()));
$routes = array_merge($routes, (require __DIR__.'/native-organization-data-exchange-routes.php')($app->make('router')->getRoutes()));
$routes = array_merge($routes, (require __DIR__.'/native-organization-sales-templates.php')($app->make('router')->getRoutes()));
$routes = array_merge($routes, (require __DIR__.'/native-organization-documentation-definitions.php')($app->make('router')->getRoutes()));
$routes = array_merge($routes, (require __DIR__.'/native-organization-notification-channel-routes.php')($app->make('router')->getRoutes()));
usort($routes, fn ($a, $b) => [$a['path'], $a['method']] <=> [$b['path'], $b['method']]);
echo json_encode($routes, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
