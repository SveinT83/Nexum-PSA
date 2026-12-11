<?php

declare(strict_types=1);

use App\Modules\CustomField\Support\CustomFieldApiAccess;
use App\Modules\Integration\Http\Middleware\RequireDomainApiPermission;
use Illuminate\Routing\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

/** Collect reviewed reference operations from the bootstrapped Laravel router. */
return static function (iterable $registered): array {
    $approved = [
        'task-settings.show' => ['task-settings', ['GET']],
        'task-settings.update' => ['task-settings', ['PUT']],
        'task-settings.context' => ['task-settings/context/{catalog}', ['GET']],
        'task-settings.initialize' => ['task-settings/initialize', ['POST']],
        'task-settings.history' => ['task-settings/history', ['GET']],
        'ticket-settings.show' => ['ticket-settings', ['GET']],
        'ticket-settings.solution' => ['ticket-settings/solution-policy', ['PUT']],
        'ticket-settings.portal' => ['ticket-settings/portal-policy', ['PUT']],
        'ticket-settings.quote' => ['ticket-settings/quote-cost-policy', ['PUT']],
        'ticket-settings.context' => ['ticket-settings/context/{catalog}', ['GET']],
        'custom-fields.index' => ['custom-fields', ['GET']],
        'custom-fields.show' => ['custom-fields/{definition}', ['GET']],
        'custom-fields.context' => ['custom-fields/context', ['GET']],
        'custom-fields.operation' => ['custom-fields/operations/{operation}', ['GET']],
        'custom-fields.store' => ['custom-fields', ['POST']],
        'custom-fields.update' => ['custom-fields/{definition}', ['PATCH']],
        'custom-fields.destroy' => ['custom-fields/{definition}', ['DELETE']],
    ];
    foreach (['categories' => 'category', 'tags' => 'tag'] as $catalog => $parameter) {
        $path = 'taxonomy/'.$catalog;
        $recordPath = $path.'/{'.$parameter.'}';
        $approved += [
            'taxonomy.'.$catalog.'.index' => [$path, ['GET']],
            'taxonomy.'.$catalog.'.show' => [$recordPath, ['GET']],
            'taxonomy.'.$catalog.'.store' => [$path, ['POST']],
            'taxonomy.'.$catalog.'.update' => [$recordPath, ['PATCH', 'PUT']],
            'taxonomy.'.$catalog.'.destroy' => [$recordPath, ['DELETE']],
        ];
    }
    $catalogEnums = [
        'task-settings.context' => ['statuses', 'priorities'],
        'ticket-settings.context' => ['categories', 'tags', 'queues', 'statuses', 'priorities', 'types', 'slas'],
    ];
    $taxonomyContract = static function (string $name, string $method): array {
        if ($method === 'DELETE') {
            return []; // Both native controllers return 204 without a body.
        }

        // Field rules mirror validatedCategory / validatedTag. Record shapes
        // describe CategoryResource / TagResource, never their attached records.
        $integer = ['type' => 'integer'];
        $string = ['type' => 'string'];
        $nullableString = $string + ['nullable' => true];
        $fields = ['name' => $string + ['maxLength' => 255], 'description' => $nullableString];
        $category = str_starts_with($name, 'taxonomy.categories.');
        $fields += $category
            ? ['parent_id' => $integer + ['nullable' => true], 'type' => $nullableString + ['maxLength' => 50], 'is_active' => ['type' => 'boolean']]
            : ['color' => $nullableString + ['maxLength' => 20], 'icon' => $nullableString + ['maxLength' => 100], 'active' => ['type' => 'boolean']];
        $recordFields = $fields + [
            'id' => $integer, 'slug' => $string,
            'created_at' => $nullableString + ['format' => 'date-time'],
            'updated_at' => $nullableString + ['format' => 'date-time'],
            'links' => ['type' => 'object', 'properties' => ['self' => $string]],
        ];
        $recordFields += $category ? [
            'parent' => ['type' => 'object', 'properties' => ['id' => $integer + ['nullable' => true],
                'name' => $nullableString, 'slug' => $nullableString, 'type' => $nullableString]],
            'children_count' => $integer, 'services_count' => $integer, 'templates_count' => $integer,
        ] : ['usages_count' => $integer];
        $record = ['type' => 'object', 'properties' => $recordFields, 'required' => ['id', 'name', 'slug']];
        $list = str_ends_with($name, '.index');
        $response = ['type' => 'object', 'required' => ['data'],
            'properties' => ['data' => $list ? ['type' => 'array', 'items' => $record] : $record]];
        $result = [];
        if ($list) {
            // Laravel paginated resources expose each navigation link, including its active state.
            $pageLink = ['type' => 'object', 'properties' => ['url' => $nullableString, 'label' => $string,
                'page' => $integer + ['nullable' => true], 'active' => ['type' => 'boolean']]];
            $pageMeta = ['type' => 'object', 'properties' => [
                'current_page' => $integer, 'last_page' => $integer, 'per_page' => $integer, 'total' => $integer,
                'from' => $integer + ['nullable' => true], 'to' => $integer + ['nullable' => true],
                'path' => $string, 'links' => ['type' => 'array', 'items' => $pageLink],
            ]];
            $response['properties'] += ['meta' => $pageMeta,
                'links' => ['$ref' => '#/components/schemas/ParityPageLinks']];
            $response['required'] = ['data', 'meta', 'links'];
            $result['parameters'] = [['name' => 'page', 'in' => 'query', 'required' => false, 'schema' => $integer + ['minimum' => 1]]];
        }
        if (in_array($method, ['POST', 'PATCH', 'PUT'], true)) {
            $body = ['type' => 'object', 'properties' => $fields, 'additionalProperties' => false];
            if ($method === 'POST') {
                $body['required'] = ['name'];
            }
            $result['requestBody'] = ['required' => true, 'content' => ['application/json' => ['schema' => $body]]];
        }
        $result['responses'] = [($method === 'POST' ? 201 : 200) => [
            'description' => $method === 'POST' ? 'Created taxonomy record' : 'Taxonomy readback',
            'content' => ['application/json' => ['schema' => $response]],
        ]];

        return $result;
    };

    $exported = [];
    $found = [];
    foreach ($registered as $route) {
        if (! $route instanceof Route || ! str_starts_with($route->getName() ?? '', 'api.v1.')) {
            continue;
        }
        $name = substr($route->getName(), strlen('api.v1.'));
        if (! isset($approved[$name])) {
            continue;
        }
        [$path, $expectedMethods] = $approved[$name];
        $methods = array_values(array_diff($route->methods(), ['HEAD']));
        sort($methods);
        $middleware = $route->gatherMiddleware();
        $action = $route->getActionName();
        $module = match (true) {
            str_starts_with($name, 'taxonomy.') => 'Taxonomy',
            str_starts_with($name, 'custom-fields.') => 'CustomField',
            str_starts_with($name, 'task-settings.') => 'Task',
            default => 'Ticket',
        };
        $controller = match ($module) {
            'Task' => 'TaskSettingsApiController',
            'Ticket' => 'TicketSettingsApiController',
            'CustomField' => 'CustomFieldDefinitionController',
            default => str_starts_with($name, 'taxonomy.categories.') ? 'CategoryController' : 'TagController',
        };
        $expectedAction = 'App\\Modules\\'.$module.'\\Controllers\\Api\\V1\\'.$controller.'@'.substr(strrchr($name, '.'), 1);
        if (isset($found[$name]) || $route->uri() !== 'api/v1/'.$path || $methods !== $expectedMethods
            || ! in_array('auth:sanctum', $middleware, true)
            || $action !== $expectedAction) {
            throw new LogicException('Native reference route changed: '.$name);
        }
        $found[$name] = true;
        $abilities = [];
        $permissions = [];
        foreach ($middleware as $guard) {
            if (str_starts_with($guard, CheckAbilities::class.':')) {
                array_push($abilities, ...explode(',', substr($guard, strlen(CheckAbilities::class) + 1)));
            }
            if (str_starts_with($guard, RequireDomainApiPermission::class.':')) {
                $permissions[] = substr($guard, strlen(RequireDomainApiPermission::class) + 1);
            }
        }
        if ($module === 'CustomField' && in_array(CustomFieldApiAccess::class, $middleware, true)
            && $abilities === [$route->defaults['customfield_ability'] ?? null] && $permissions === []) {
            // All organization grants use the existing manager path, including discovery.
            $permissions[] = 'customfield.manage_settings';
        }
        if ($module === 'Taxonomy' && $permissions === []) {
            // The native API independently requires its Sanctum scope. MCP also
            // checks the corresponding existing administrative browser permission.
            $permissions[] = match (true) {
                $methods === ['GET'] => 'taxonomy.view',
                str_starts_with($name, 'taxonomy.categories.') => 'taxonomy.manage_categories',
                default => 'taxonomy.manage_tags',
            };
        }
        if (count($permissions) !== 1 || $permissions[0] === '' || ! $abilities || in_array('', $abilities, true)) {
            throw new LogicException('Native reference authority changed: '.$name);
        }
        if ($name === 'task-settings.history' && ($permissions !== ['task.manage_settings'] || $abilities !== ['tasks.settings.read'])) {
            throw new LogicException('Task settings history authority changed');
        }
        foreach ($methods as $method) {
            $row = ['method' => $method, 'path' => '/'.$route->uri(), 'routeName' => $route->getName(),
                'action' => $action, 'permission' => $permissions[0], 'nativeAbilities' => $abilities];
            if ($name === 'task-settings.history') {
                $row['principalKinds'] = ['employee'];
            }
            if ($module === 'Taxonomy') {
                $row['principalKinds'] = ['employee', 'agent'];
                if ($method === 'PUT') {
                    // Laravel registers PUT and PATCH on the same reviewed handler.
                    $row['schemaMethod'] = 'PATCH';
                }
                if ($contract = $taxonomyContract($name, $method)) {
                    $row['contractSupplement'] = $contract;
                }
            }
            if (isset($catalogEnums[$name])) {
                $row['pathEnums'] = ['catalog' => $catalogEnums[$name]];
            }
            $exported[] = $row;
        }
    }
    if ($missing = array_diff_key($approved, $found)) {
        throw new LogicException('Missing native reference routes: '.implode(', ', array_keys($missing)));
    }

    usort($exported, fn (array $a, array $b): int => [$a['path'], $a['method']] <=> [$b['path'], $b['method']]);

    return $exported;
};
