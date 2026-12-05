<?php

declare(strict_types=1);

use App\Modules\Documentation\Actions\ExecuteDocumentationApiCommand;
use App\Modules\Documentation\Controllers\Api\V1\DocumentationCategoryController;
use App\Modules\Documentation\Controllers\Api\V1\DocumentationTemplateController;
use App\Modules\Documentation\Support\DocumentationApiAccess;
use Illuminate\Routing\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

return static function (iterable $registered): array {
    $prefix = 'api.v1.knowledge.documentation-';
    $base = 'api/v1/knowledge/documentation-';
    $category = DocumentationCategoryController::class;
    $template = DocumentationTemplateController::class;
    $categoryManage = ['taxonomy.manage_categories'];
    $categoryRead = ['documentation.view', ...$categoryManage];
    $templateRead = ['documentation.view', 'documentation.manage_templates'];
    $accepted = [
        'categories.index' => [['GET'], 'categories', $category.'@index', 'knowledge.read', [], $categoryRead, null],
        'categories.show' => [['GET'], 'categories/{category}', $category.'@show', 'knowledge.read', [], $categoryRead, 'category'],
        'categories.store' => [['POST'], 'categories', $category.'@store', 'knowledge.create', $categoryManage, [], null],
        'categories.update' => [['PUT', 'PATCH'], 'categories/{category}', $category.'@update', 'knowledge.update', $categoryManage, [], 'category'],
        'templates.index' => [['GET'], 'templates', $template.'@index', 'knowledge.read', [], $templateRead, null],
        'templates.show' => [['GET'], 'templates/{documentationTemplate}', $template.'@show', 'knowledge.read', [], $templateRead, 'documentationTemplate'],
    ];

    $string = ['type' => 'string'];
    $field = ['type' => 'object', 'properties' => array_fill_keys(['Name', 'labelName', 'type', 'layout'], $string)];
    $definition = ['type' => 'object', 'properties' => [
        'id' => ['type' => 'integer'],
        'category_id' => ['type' => 'integer'],
        'category' => ['$ref' => '#/components/schemas/DocumentationApiReference'],
        'name' => $string,
        'fields' => ['type' => 'array', 'items' => $field],
        'is_active' => ['type' => 'boolean'],
        'created_at' => $string,
        'updated_at' => $string,
        'links' => ['$ref' => '#/components/schemas/DocumentationApiLinks'],
    ]];
    // Legacy template rows can carry arbitrary field values; project structural definitions only.
    $templateResponse = static function (bool $list) use ($definition): array {
        $schema = ['type' => 'object', 'properties' => ['data' => $definition]];
        if ($list) {
            $schema['properties']['data'] = ['type' => 'array', 'items' => $definition];
            $schema['properties']['links'] = ['$ref' => '#/components/schemas/DocumentationApiPageLinks'];
            $schema['properties']['meta'] = ['$ref' => '#/components/schemas/DocumentationApiPageMeta'];
        }

        return ['responses' => [200 => ['description' => 'Authorized reusable Documentation template structure.',
            'content' => ['application/json' => ['schema' => $schema]]]]];
    };

    $found = [];
    foreach ($registered as $route) {
        if (! $route instanceof Route || ! str_starts_with($route->getName() ?? '', $prefix)) {
            continue;
        }
        $name = substr($route->getName(), strlen($prefix));
        if (! isset($accepted[$name])) {
            continue;
        }
        [$methods, $path, $action, $ability, $all, $any, $target] = $accepted[$name];
        $middleware = $route->gatherMiddleware();
        $abilities = array_values(array_filter($middleware, static fn (string $entry): bool => str_starts_with($entry, CheckAbilities::class.':')));
        if (isset($found[$name]) || $route->uri() !== $base.$path || $route->getActionName() !== $action
            || array_values(array_diff($route->methods(), ['HEAD'])) !== $methods
            || array_diff(['auth:sanctum', DocumentationApiAccess::class, ExecuteDocumentationApiCommand::class], $middleware)
            || $abilities !== [CheckAbilities::class.':'.$ability]
            || ($route->defaults['documentation_ability'] ?? null) !== $ability
            || ($route->defaults['documentation_permissions'] ?? []) !== $all
            || ($route->defaults['documentation_any_permissions'] ?? []) !== $any
            || ($route->defaults['documentation_target'] ?? null) !== $target
            || ($route->defaults['documentation_preview'] ?? false)) {
            throw new LogicException('Documentation definition route or authority changed: '.$name);
        }
        foreach ($methods as $method) {
            $entry = ['method' => $method, 'path' => '/'.$base.$path, 'routeName' => $route->getName(), 'action' => $action,
                'permission' => implode('|', $any ?: $all), 'nativeAbilities' => [$ability], 'principalKinds' => ['employee']];
            if (str_starts_with($name, 'templates.')) {
                $entry['contractSupplement'] = $templateResponse($name === 'templates.index');
            }
            $found[$name][] = $entry;
        }
    }
    if ($missing = array_diff_key($accepted, $found)) {
        throw new LogicException('Missing organization Documentation definition routes: '.implode(', ', array_keys($missing)));
    }

    return array_merge(...array_values($found));
};
