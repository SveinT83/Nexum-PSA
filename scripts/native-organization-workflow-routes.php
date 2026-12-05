<?php

declare(strict_types=1);

use App\Modules\Integration\Http\Middleware\RequireDomainApiPermission;
use App\Modules\Task\Controllers\Api\V1\TaskTemplateApiController;
use App\Modules\Ticket\Controllers\Api\V1\TicketAssignmentApiController;
use App\Modules\Ticket\Controllers\Api\V1\TicketWorkflowDefinitionController;
use Illuminate\Routing\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

/** The allowlist contains configuration records only. Customer execution stays on customer-scoped tools. */
return static function (iterable $registered): array {
    $taskRead = ['tasks.templates.read', 'task.create|task.manage_templates'];
    $taskContext = ['tasks.templates.read', 'task.manage_templates'];
    $taskWrite = ['tasks.templates.manage', 'task.manage_templates'];
    $assignmentRead = ['tickets.assignment.read', 'ticket.manage_settings'];
    $profileWrite = ['tickets.assignment.manage', 'ticket.manage_settings'];
    $ruleWrite = ['tickets.assignment.manage', 'ticket.manage_rules'];
    $workflowRead = ['tickets.workflow.read', 'ticket.manage_workflows'];
    $workflowWrite = ['tickets.workflow.manage', 'ticket.manage_workflows'];
    $workflowPublish = ['tickets.workflow.publish', 'ticket.manage_workflows', 'ticket.workflow_publish'];

    $families = [
        TaskTemplateApiController::class => [
            'task-templates.index' => ['GET', 'task-templates', 'index', $taskRead],
            'task-templates.show' => ['GET', 'task-templates/{template}', 'show', $taskRead],
            'task-templates.store' => ['POST', 'task-templates', 'store', $taskWrite],
            'task-templates.update' => ['PUT', 'task-templates/{template}', 'update', $taskWrite],
            'task-templates.destroy' => ['DELETE', 'task-templates/{template}', 'destroy', $taskWrite],
            'task-templates.items.index' => ['GET', 'task-templates/{template}/items', 'items', $taskRead],
            'task-templates.items.show' => ['GET', 'task-templates/{template}/items/{item}', 'item', $taskRead],
            'task-templates.items.store' => ['POST', 'task-templates/{template}/items', 'storeItem', $taskWrite],
            'task-templates.items.update' => ['PUT', 'task-templates/{template}/items/{item}', 'updateItem', $taskWrite],
            'task-templates.items.destroy' => ['DELETE', 'task-templates/{template}/items/{item}', 'destroyItem', $taskWrite],
            'task-templates.context' => ['GET', 'task-templates/context/{catalog}', 'context', $taskContext],
        ],
        TicketAssignmentApiController::class => [
            'ticket-assignment.profiles.index' => ['GET', 'ticket-assignment-profiles', 'profiles', $assignmentRead],
            'ticket-assignment.profiles.show' => ['GET', 'ticket-assignment-profiles/{profile}', 'profile', $assignmentRead],
            'ticket-assignment.profiles.store' => ['POST', 'ticket-assignment-profiles', 'storeProfile', $profileWrite],
            'ticket-assignment.profiles.update' => ['PUT', 'ticket-assignment-profiles/{profile}', 'updateProfile', $profileWrite],
            'ticket-assignment.rules.index' => ['GET', 'ticket-assignment-rules', 'rules', $assignmentRead],
            'ticket-assignment.rules.show' => ['GET', 'ticket-assignment-rules/{rule}', 'rule', $assignmentRead],
            'ticket-assignment.rules.store' => ['POST', 'ticket-assignment-rules', 'storeRule', $ruleWrite],
            'ticket-assignment.rules.destroy' => ['DELETE', 'ticket-assignment-rules/{rule}', 'destroyRule', $ruleWrite],
        ],
        TicketWorkflowDefinitionController::class => [
            'ticket-workflows.catalog' => ['GET', 'ticket-workflow-catalog', 'catalog', $workflowRead],
            'ticket-workflows.index' => ['GET', 'ticket-workflows', 'index', $workflowWrite],
            'ticket-workflows.show' => ['GET', 'ticket-workflows/{workflow}', 'show', $workflowWrite],
            'ticket-workflows.store' => ['POST', 'ticket-workflows', 'store', $workflowWrite],
            'ticket-workflows.update' => ['PUT', 'ticket-workflows/{workflow}', 'update', $workflowWrite],
            'ticket-workflows.publish' => ['POST', 'ticket-workflows/{workflow}/publish', 'publish', $workflowPublish],
        ],
    ];

    $approved = [];
    foreach ($families as $controller => $family) {
        foreach ($family as $name => [$method, $path, $handler, $authority]) {
            [$ability, $permission, $additional] = array_pad($authority, 3, null);
            $row = ['method' => $method, 'path' => '/api/v1/'.$path, 'routeName' => 'api.v1.'.$name,
                'action' => $controller.'@'.$handler, 'permission' => $permission, 'nativeAbilities' => [$ability]];
            if ($additional !== null) {
                $row['additionalPermissions'] = [$additional];
            }
            if (in_array($name, ['ticket-workflows.store', 'ticket-workflows.update'], true)) {
                $row['recursiveValueSchemas'] = ['#/components/schemas/RuleJsonValue'];
            }
            if ($controller === TicketWorkflowDefinitionController::class && $name !== 'ticket-workflows.catalog') {
                $row['workflowRequirementTree'] = true;
            }
            if ($name === 'ticket-workflows.publish') {
                $row['requiredHeaders'] = ['If-Match'];
            }
            $approved[$row['routeName']] = $row;
        }
    }

    // The shared OpenAPI record is also used for customer and user searches.
    // Only these configured reference catalogs and their actual fields belong here.
    $reference = &$approved['api.v1.task-templates.context'];
    $reference['pathEnums'] = ['catalog' => ['statuses', 'queues', 'priorities', 'categories', 'tags']];
    $reference['contractSupplement'] = ['responses' => [200 => [
        'description' => 'Paginated active task-definition reference',
        'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => ['data', 'meta', 'links'],
            'properties' => [
                'data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'name'], 'properties' => [
                    'id' => ['type' => 'integer'], 'name' => ['type' => 'string'],
                    'is_done' => ['type' => 'boolean'], 'is_cancelled' => ['type' => 'boolean'],
                    'level' => ['type' => 'integer'], 'type' => ['type' => 'string', 'nullable' => true], 'slug' => ['type' => 'string'],
                ]]],
                'meta' => ['$ref' => '#/components/schemas/ParityPageMeta'],
                'links' => ['$ref' => '#/components/schemas/ParityPageLinks'],
            ],
        ]]],
    ]]];
    unset($reference);

    $found = [];
    foreach ($registered as $route) {
        if (! $route instanceof Route || ! isset($approved[$route->getName()])) {
            continue;
        }
        $name = $route->getName();
        $expected = $approved[$name];
        $methods = array_values(array_diff($route->methods(), ['HEAD']));
        $middleware = $route->gatherMiddleware();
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
        if (isset($found[$name]) || '/'.$route->uri() !== $expected['path'] || $methods !== [$expected['method']]
            || $route->getActionName() !== $expected['action'] || ! in_array('auth:sanctum', $middleware, true)
            || $abilities !== $expected['nativeAbilities']
            || $permissions !== [$expected['permission'], ...($expected['additionalPermissions'] ?? [])]) {
            throw new LogicException('Native workflow route or authority changed: '.$name);
        }
        $found[$name] = $expected;
    }
    if ($missing = array_diff_key($approved, $found)) {
        throw new LogicException('Missing native workflow definition routes: '.implode(', ', array_keys($missing)));
    }

    $exported = array_values($found);
    usort($exported, fn (array $a, array $b): int => [$a['path'], $a['method']] <=> [$b['path'], $b['method']]);

    return $exported;
};
