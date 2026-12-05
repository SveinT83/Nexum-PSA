<?php

declare(strict_types=1);

use App\Modules\Clients\Controllers\Api\V1\ClientOperationsController;
use App\Modules\Clients\Http\Middleware\ClientApiGuard;
use App\Modules\Integration\Support\AgentNativeReportDiscoveryPolicy;
use App\Modules\Report\Controllers\Api\V1\ReportController;
use App\Modules\System\Controllers\Api\V1\SystemController;
use App\Modules\System\Support\SystemApiAccess;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

/** Shared company profile, branding and customer format definitions contain no individual customer target. */
return static function (iterable $registered): array {
    $company = [
        'company-profile.show' => ['GET', 'company-profile', 'company', 'system.settings.read'],
        'company-profile.update' => ['PUT', 'company-profile', 'updateCompany', 'system.settings.write'],
        'branding.show' => ['GET', 'branding', 'branding', 'system.settings.read'],
        'branding.update' => ['PUT', 'branding', 'updateBranding', 'system.settings.write'],
        'branding.presets' => ['GET', 'branding/presets', 'presets', 'system.settings.read'],
        'branding.preview' => ['POST', 'branding/preview', 'previewBranding', 'system.settings.read'],
        'branding.preset' => ['POST', 'branding/preset', 'applyPreset', 'system.settings.write'],
        'branding.reset' => ['PUT', 'branding/reset', 'reset', 'system.settings.write'],
    ];
    $formats = [
        'index' => ['GET', '', 'formats', 'clients.settings.read'],
        'show' => ['GET', '/{clientFormat}', 'formatShow', 'clients.settings.read'],
        'store' => ['POST', '', 'formatStore', 'clients.settings.update'],
        'update' => ['PATCH', '/{clientFormat}', 'formatUpdate', 'clients.settings.update'],
    ];
    $expected = [];
    foreach ($company as $suffix => [$method, $path, $handler, $scope]) {
        $expected['api.v1.system.'.$suffix] = [$method, 'api/v1/system/'.$path, SystemController::class.'@'.$handler,
            'system.settings_manage', $scope, [SystemApiAccess::class],
            ['system_permission' => 'system.settings_manage', 'system_scope' => $scope]];
    }
    foreach ($formats as $suffix => [$method, $extension, $handler, $scope]) {
        $expected['api.v1.clients.formats.'.$suffix] = [$method, 'api/v1/client-settings/formats'.$extension,
            ClientOperationsController::class.'@'.$handler, 'client.manage_settings', $scope,
            [ClientApiGuard::class, CheckAbilities::class.':'.$scope], ['client_permissions' => ['client.manage_settings']]];
    }
    // Each controller persists shared defaults; an individual customer record is never the settings target.
    $domains = [
        ['assets', 'asset', \App\Modules\Asset\Controllers\Api\V1\AssetWorkspaceController::class, \App\Modules\Asset\Support\AssetApiAccess::class,
            ['GET' => ['settings', 'read'], 'PUT' => ['settings.update', 'update']]],
        ['contacts', 'contact', \App\Modules\Contact\Controllers\Api\V1\ContactWorkspaceController::class, \App\Modules\Contact\Support\ContactApiAccess::class,
            ['GET' => ['settings.show', 'read'], 'PUT' => ['settings.update', 'manage']]],
        ['economy', 'economy', \App\Modules\Economy\Controllers\Api\V1\EconomyController::class, \App\Modules\Economy\Http\Middleware\EconomyApiGuard::class,
            ['GET' => ['settings.show', 'read'], 'PATCH' => ['settings.update', 'update']]],
        ['risk', 'risk', \App\Modules\Risk\Controllers\Api\V1\RiskController::class, \App\Modules\Risk\Http\Middleware\RiskApiGuard::class,
            ['GET' => ['settings', 'read'], 'PATCH' => ['updateSettings.patch', 'update'], 'PUT' => ['updateSettings.put', 'update']]],
    ];
    foreach ($domains as [$prefix, $domain, $controller, $guard, $operations]) {
        foreach ($operations as $method => [$routeName, $operationScope]) {
            $permission = $domain.'.manage_settings';
            $scope = $prefix.'.settings.'.$operationScope;
            $expected['api.v1.'.$prefix.'.'.$routeName] = [$method, 'api/v1/'.$prefix.'/settings',
                $controller.'@'.($method === 'GET' ? 'settings' : 'updateSettings'), $permission, $scope,
                [$guard, CheckAbilities::class.':'.$scope], [$domain.'_permissions' => [$permission]]];
        }
    }
    foreach (AgentNativeReportDiscoveryPolicy::ROUTES as $name => [$path, $handler]) {
        $expected[$name] = ['GET', ltrim($path, '/'), ReportController::class.'@'.$handler,
            null, 'report.read', [CheckAbilities::class.':report.read'], [], ['employee', 'agent']];
    }

    $result = [];
    foreach ($registered as $route) {
        $name = $route->getName();
        if (! isset($expected[$name])) {
            continue;
        }
        [$method, $path, $action, $permission, $scope, $guards, $defaults] = $expected[$name];
        $kinds = $expected[$name][7] ?? ['employee'];
        if (isset($result[$name]) || $route->uri() !== $path || $route->getActionName() !== $action
            || array_values(array_diff($route->methods(), ['HEAD'])) !== [$method]
            || array_diff(['auth:sanctum', ...$guards], $route->gatherMiddleware())
            || array_filter(array_keys($defaults), static fn ($key) => ($route->defaults[$key] ?? null) !== $defaults[$key])
            || ($name === 'api.v1.reports.show' && ($route->wheres['reportKey'] ?? null) !== '[A-Za-z0-9_.-]+')) {
            throw new LogicException('Company configuration route or authority changed: '.$name);
        }
        $result[$name] = ['routeName' => $name, 'method' => $method, 'path' => '/'.$path, 'action' => $action,
            'nativeAbilities' => [$scope], 'permission' => $permission, 'principalKinds' => $kinds];
    }
    if (array_diff_key($expected, $result)) {
        throw new LogicException('Missing registered company configuration route.');
    }

    return array_values($result);
};
