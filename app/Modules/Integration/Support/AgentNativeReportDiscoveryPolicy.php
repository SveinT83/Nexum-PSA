<?php

namespace App\Modules\Integration\Support;

use App\Modules\Report\Controllers\Api\V1\ReportController;

final class AgentNativeReportDiscoveryPolicy
{
    public const ROUTES = [
        'api.v1.reports.index' => ['/api/v1/reports', 'index'],
        'api.v1.reports.show' => ['/api/v1/reports/{reportKey}', 'show'],
    ];

    public static function applies(array $operation): bool
    {
        $route = self::ROUTES[$operation['routeName'] ?? ''] ?? null;

        // Only this original metadata controller has per-report visibility and no route-level domain permission.
        return $route !== null && ($operation['method'] ?? null) === 'GET'
            && ($operation['path'] ?? null) === $route[0] && ($operation['action'] ?? null) === ReportController::class.'@'.$route[1]
            && ($operation['nativeAbilities'] ?? null) === ['report.read'] && ($operation['principalKinds'] ?? null) === ['employee', 'agent']
            && array_key_exists('permission', $operation) && $operation['permission'] === null && ($operation['additionalPermissions'] ?? []) === [];
    }

    public static function tool(string $name): bool
    {
        if (! in_array($name, ['nexum.org.reports.index.get', 'nexum.org.reports.show.get'], true)) {
            return false;
        }
        $operation = AgentNativeOrganizationTools::operations()[$name] ?? [];

        return self::applies($operation) && $name === 'nexum.org.'.substr($operation['routeName'], 7).'.get';
    }
}
