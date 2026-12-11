<?php

declare(strict_types=1);

use App\Modules\Notification\Actions\ExecuteNotificationApiCommand;
use App\Modules\Notification\Controllers\Api\V1\NotificationAdministrationController;
use App\Modules\Notification\Support\NotificationApiAccess;
use Illuminate\Routing\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

/** Channel definitions are installation-wide. The edit context also contains separate record inventories. */
return static function (iterable $registered): array {
    $base = '/api/v1/notifications/channels';
    $routes = [
        'api.v1.notifications.channels.index' => [$base, 'index'],
        'api.v1.notifications.channels.show' => [$base.'/{channel}', 'show'],
        'api.v1.notifications.channels.context' => [$base.'/{channel}/context', 'context'],
    ];
    $ability = 'notifications.channels.read';
    $scope = 'notification.manage_channels';
    $boolean = ['type' => 'boolean'];
    $integer = ['type' => 'integer'];
    $string = ['type' => 'string'];
    $object = static fn (array $fields): array => ['type' => 'object', 'properties' => $fields, 'additionalProperties' => false];
    $list = static fn (array $item): array => ['type' => 'array', 'items' => $item];

    $channel = $object(['id' => $integer, 'name' => $string, 'label' => $string, 'driver' => $string,
        'is_enabled' => $boolean, 'config' => $object([
            'provider' => $string, 'sender_name' => $string, 'default_country_code' => $string,
            'nextcloud_connection_id' => $integer, 'talk_destination_id' => $integer,
            'talk_delivery_mode' => ['type' => 'string', 'enum' => ['conversation', 'legacy']],
        ]),
        'webhook_configured' => $boolean, 'base_url_configured' => $boolean,
        'last_tested_at' => $string, 'last_test_recorded' => $boolean, 'etag' => $string,
    ]);
    $projection = [
        'index' => $list($channel),
        'show' => $channel,
        'context' => $object(['channel' => $channel, 'sms_templates' => $list($object(['key' => $string, 'name' => $string]))]),
    ];

    $found = [];
    foreach ($registered as $route) {
        if (! $route instanceof Route || ! isset($routes[$route->getName()])) {
            continue;
        }
        $name = $route->getName();
        [$path, $handler] = $routes[$name];
        $action = NotificationAdministrationController::class.'@'.$handler;
        $middleware = $route->gatherMiddleware();
        $defaults = $route->defaults;
        if (isset($found[$name]) || '/'.$route->uri() !== $path
            || array_values(array_diff($route->methods(), ['HEAD'])) !== ['GET'] || $route->getActionName() !== $action
            || array_diff(['auth:sanctum', NotificationApiAccess::class, ExecuteNotificationApiCommand::class], $middleware)
            || array_values(array_filter($middleware, static fn ($guard): bool => str_starts_with($guard, CheckAbilities::class.':'))) !== [CheckAbilities::class.':'.$ability]
            || ($defaults['notification_ability'] ?? null) !== $ability || ($defaults['notification_fields'] ?? null) !== []
            || ($defaults['notification_admin'] ?? null) !== true || ($defaults['notification_command'] ?? false)
            || ($defaults['notification_external'] ?? false) || ($defaults['notification_portal'] ?? false)
            || ($defaults['notification_legacy'] ?? false)) {
            throw new LogicException('Unreviewed Notification channel definition route: '.$name);
        }

        $found[$name] = ['method' => 'GET', 'path' => $path, 'routeName' => $name, 'action' => $action,
            'permission' => $scope, 'nativeAbilities' => [$ability], 'principalKinds' => ['employee'],
            'contractSupplement' => ['responses' => [200 => [
                'description' => 'Organization channel metadata and applicable SMS template references',
                'content' => ['application/json' => ['schema' => $object(['data' => $projection[$handler]])]],
            ]]]];
    }
    if ($missing = array_diff_key($routes, $found)) {
        throw new LogicException('Missing Notification channel definition routes: '.implode(', ', array_keys($missing)));
    }

    return array_values($found);
};
