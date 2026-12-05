<?php

declare(strict_types=1);

use App\Modules\Booking\Controllers\Api\V1\BookingController;
use App\Modules\Booking\Support\BookingApiAccess;
use App\Modules\Booking\Support\BookingApiErrors;
use App\Modules\Knowledge\Actions\ExecuteKnowledgeApiCommand;
use App\Modules\Knowledge\Controllers\Api\V1\KnowledgeWorkspaceController;
use App\Modules\Knowledge\Support\KnowledgeApiAccess;
use App\Modules\LeadIntelligence\Actions\ExecuteLeadApiCommand;
use App\Modules\LeadIntelligence\Controllers\Api\V1\LeadSegmentController;
use App\Modules\LeadIntelligence\Support\LeadApiAccess;
use App\Modules\Sales\Controllers\Api\V1\SalesAdministrationController;
use App\Modules\Sales\Http\Middleware\SalesApiFields;
use App\Modules\Sales\Http\Middleware\SalesApiGuard;
use App\Modules\Workday\Controllers\Admin\WorkdaySettingsController;
use Illuminate\Routing\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

/** Employee-only installation-wide policy, authoring defaults and lead definitions. */
return static function (iterable $registered): array {
    $knowledgePermissions = ['knowledge.manage_settings'];
    $knowledgeFields = ['default_visibility', 'default_status', 'default_review_days', 'default_priority'];
    $knowledgeFormPermissions = ['knowledge.view', 'knowledge.manage_drafts', 'knowledge.create', 'knowledge.update', 'knowledge.manage_settings'];
    $bookingGuards = [BookingApiAccess::class, BookingApiErrors::class];
    $approved = [
        'booking.context' => ['GET', 'booking/context', BookingController::class.'@context',
            'booking.view|booking.manage|booking.request_review', 'booking.read', $bookingGuards, ['booking_permission' => null]],
        'booking.summary' => ['GET', 'booking/summary', BookingController::class.'@summary',
            'booking.view', 'booking.read', $bookingGuards, ['booking_permission' => 'booking.view']],
        'booking.settings' => ['GET', 'booking/settings', BookingController::class.'@settings',
            'booking.view', 'booking.read', $bookingGuards, ['booking_permission' => 'booking.view']],
        'booking.setting' => ['GET', 'booking/settings/{setting}', BookingController::class.'@setting',
            'booking.manage', 'booking.read', $bookingGuards, ['booking_permission' => 'booking.manage']],
        'booking.saveSetting' => ['POST', 'booking/settings', BookingController::class.'@saveSetting',
            'booking.manage', 'booking.settings.write', $bookingGuards, ['booking_permission' => 'booking.manage']],
        'booking.updateSetting' => ['PUT', 'booking/settings/{setting}', BookingController::class.'@updateSetting',
            'booking.manage', 'booking.settings.write', $bookingGuards, ['booking_permission' => 'booking.manage']],
        'booking.toggle' => ['POST', 'booking/settings/{setting}/toggle', BookingController::class.'@toggle',
            'booking.manage', 'booking.settings.write', $bookingGuards, ['booking_permission' => 'booking.manage']],
        'sales.initialize' => ['POST', 'sales/initialize', SalesAdministrationController::class.'@initialize',
            'sales.manage_settings', 'sales.settings.manage', [SalesApiGuard::class, SalesApiFields::class],
            ['sales_admin' => true, 'sales_permission' => 'sales.manage_settings', 'sales_fields' => []]],
        'sales.reports.quotes' => ['GET', 'sales/reports/quotes', SalesAdministrationController::class.'@reporting',
            'sales.manage_settings', 'sales.reports.read', [SalesApiGuard::class, SalesApiFields::class],
            ['sales_admin' => true, 'sales_permission' => 'sales.manage_settings', 'sales_fields' => []]],
        'sales.settings.approval-policy' => ['GET', 'sales/settings/approval-policy', SalesAdministrationController::class.'@policy',
            'sales.manage_settings', 'sales.settings.read', [SalesApiGuard::class, SalesApiFields::class],
            ['sales_admin' => true, 'sales_permission' => 'sales.manage_settings', 'sales_fields' => []]],
        'sales.settings.approval-policy.update' => ['PATCH', 'sales/settings/approval-policy', SalesAdministrationController::class.'@updatePolicy',
            'sales.manage_settings', 'sales.settings.manage', [SalesApiGuard::class, SalesApiFields::class],
            ['sales_admin' => true, 'sales_permission' => 'sales.manage_settings',
                'sales_fields' => ['enabled', 'discount_percent_threshold', 'minimum_margin_percent', 'quote_total_ex_vat_threshold', 'manual_line_ex_vat_threshold']]],
        'workdays.settings' => ['GET', 'workday-settings', WorkdaySettingsController::class.'@settings',
            'workday.manage_settings', 'workdays.settings', [], []],
        'workdays.settings.update' => ['PATCH', 'workday-settings', WorkdaySettingsController::class.'@updateSettings',
            'workday.manage_settings', 'workdays.settings', [], []],
        'workdays.retention-preview' => ['POST', 'workday-settings/retention-preview', \App\Modules\Workday\Controllers\Admin\RetentionController::class.'@preview',
            'workday.manage_settings', 'workdays.settings', [], []],
        'knowledge.settings' => ['GET', 'knowledge/settings', KnowledgeWorkspaceController::class.'@settings',
            'knowledge.manage_settings', 'knowledge.settings.read', [KnowledgeApiAccess::class, ExecuteKnowledgeApiCommand::class],
            ['knowledge_settings' => true, 'knowledge_permissions' => $knowledgePermissions, 'knowledge_fields' => [],
                'knowledge_ability' => 'knowledge.settings.read', 'knowledge_key_required' => false]],
        'knowledge.updateSettings' => ['PUT', 'knowledge/settings', KnowledgeWorkspaceController::class.'@updateSettings',
            'knowledge.manage_settings', 'knowledge.settings.write', [KnowledgeApiAccess::class, ExecuteKnowledgeApiCommand::class],
            ['knowledge_settings' => true, 'knowledge_permissions' => $knowledgePermissions, 'knowledge_fields' => $knowledgeFields,
                'knowledge_ability' => 'knowledge.settings.write', 'knowledge_key_required' => true]],
        'knowledge.lookups' => ['GET', 'knowledge/lookups', KnowledgeWorkspaceController::class.'@lookups',
            implode('|', $knowledgeFormPermissions), 'knowledge.read', [KnowledgeApiAccess::class, ExecuteKnowledgeApiCommand::class],
            ['knowledge_permissions' => [], 'knowledge_any_permissions' => $knowledgeFormPermissions, 'knowledge_ability' => 'knowledge.read',
                'knowledge_fields' => ['type', 'q', 'page', 'per_page', 'shelf_id', 'book_id'], 'knowledge_key_required' => false]],
        'lead-segments.index' => ['GET', 'lead-segments', LeadSegmentController::class.'@index',
            'sales.lead_manage', 'lead-intelligence.read', [LeadApiAccess::class, ExecuteLeadApiCommand::class],
            ['lead_ability' => 'lead-intelligence.read', 'lead_fields' => ['q', 'enabled', 'page', 'per_page']]],
        'lead-segments.show' => ['GET', 'lead-segments/{segment}', LeadSegmentController::class.'@show',
            'sales.lead_manage', 'lead-intelligence.read', [LeadApiAccess::class, ExecuteLeadApiCommand::class],
            ['lead_ability' => 'lead-intelligence.read', 'lead_fields' => []]],
    ];

    $integer = ['type' => 'integer'];
    $string = ['type' => 'string'];
    $boolean = ['type' => 'boolean'];
    $listOfStrings = ['type' => 'array', 'items' => $string];
    $leadDefinition = ['type' => 'object', 'properties' => [
        'id' => $integer, 'name' => $string, 'enabled' => $boolean, 'schedule_enabled' => $boolean,
        'geography' => $listOfStrings, 'industries' => $listOfStrings, 'nace_codes' => $listOfStrings,
        'keywords' => $listOfStrings, 'excluded_keywords' => $listOfStrings, 'target_roles' => $listOfStrings,
    ]];
    $settingsRecord = ['type' => 'object', 'properties' => [
        'default_visibility' => $string, 'default_status' => $string, 'default_review_days' => $integer, 'default_priority' => $integer,
    ]];
    $response = static fn (array $properties, string $description): array => [200 => [
        'description' => $description,
        'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => $properties]]],
    ]];
    $responses = [
        'sales.reports.quotes' => $response(['data' => ['type' => 'object', 'properties' => array_fill_keys(
            ['templates', 'active_templates', 'accepted_snapshots', 'pending_conversion_plans', 'declined_quotes', 'expired_sent_quotes'], $integer)]],
            'Organization-wide quote and template counts'),
        'sales.initialize' => $response(['data' => ['type' => 'object', 'properties' => ['initialized' => $boolean]],
            'operation' => ['type' => 'object', 'properties' => ['type' => $string, 'initialized' => $boolean,
                'operation_id' => $integer, 'replayed' => $boolean]]], 'Organization Sales defaults and native operation receipt'),
        'knowledge.settings' => $response(['data' => $settingsRecord], 'Current organization Knowledge defaults'),
        'knowledge.updateSettings' => $response(['data' => $settingsRecord, 'operation_id' => $string, 'replayed' => $boolean], 'Saved organization Knowledge defaults'),
        'knowledge.lookups' => $response(['data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => $integer, 'name' => $string]]],
            'current_page' => $integer, 'last_page' => $integer, 'per_page' => $integer, 'total' => $integer], 'Organization categories or tags'),
        'lead-segments.index' => $response(['data' => ['type' => 'array', 'items' => $leadDefinition],
            'meta' => ['type' => 'object', 'properties' => ['current_page' => $integer, 'per_page' => $integer, 'total' => $integer]]],
            'Paginated organization lead definitions'),
        'lead-segments.show' => $response(['data' => $leadDefinition], 'One organization lead definition'),
    ];

    $found = [];
    foreach ($registered as $route) {
        if (! $route instanceof Route || ! str_starts_with($route->getName() ?? '', 'api.v1.')) {
            continue;
        }
        $name = substr($route->getName(), strlen('api.v1.'));
        if (! isset($approved[$name])) {
            continue;
        }
        [$method, $path, $action, $permission, $ability, $guards, $defaults] = $approved[$name];
        $methods = array_values(array_diff($route->methods(), ['HEAD']));
        $middleware = $route->gatherMiddleware();
        $abilityMiddleware = array_values(array_filter($middleware, static fn (string $entry): bool => str_starts_with($entry, CheckAbilities::class.':')));
        if (isset($found[$name]) || $route->uri() !== 'api/v1/'.$path || $methods !== [$method] || $route->getActionName() !== $action
            || array_diff(['auth:sanctum', ...$guards], $middleware) || $abilityMiddleware !== [CheckAbilities::class.':'.$ability]
            || (str_starts_with($name, 'booking.') && str_contains($path, '{setting}') && $route->bindingFieldFor('setting') !== 'slug')
            || array_intersect_key($route->defaults, $defaults) != $defaults
            || ($route->defaults['lead_external'] ?? false) || ($route->defaults['knowledge_external'] ?? false)) {
            throw new LogicException('Organization business route or authority changed: '.$name);
        }
        $row = ['method' => $method, 'path' => '/api/v1/'.$path, 'routeName' => $route->getName(), 'action' => $action,
            'permission' => $permission, 'nativeAbilities' => [$ability], 'principalKinds' => ['employee']];
        if ($name === 'knowledge.lookups') {
            $row['queryEnums'] = ['type' => ['categories', 'tags']];
        }
        if ($name === 'sales.settings.approval-policy.update') {
            $row['requiredHeaders'] = ['If-Match', 'Idempotency-Key'];
        }
        if ($name === 'workdays.retention-preview') {
            $row['readOnly'] = true;
        }
        if (isset($responses[$name])) {
            $row['contractSupplement'] = ['responses' => $responses[$name]];
        }
        $found[$name] = $row;
    }
    if ($missing = array_diff_key($approved, $found)) {
        throw new LogicException('Missing organization business routes: '.implode(', ', array_keys($missing)));
    }

    return array_values($found);
};
