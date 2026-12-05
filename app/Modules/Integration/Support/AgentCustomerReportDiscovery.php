<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Report\Support\ReportEntry;
use App\Modules\Report\Support\ReportRegistry;
use Illuminate\Support\Arr;

final class AgentCustomerReportDiscovery
{
    public const PACKAGE = 'customer_report_discovery';

    private const LIST = 'nexum.reports.customer_definitions';

    private const SHOW = 'nexum.reports.customer_definition';

    private const CUSTOMER_ROUTES = [
        '/api/v1/clients/{client}/reports/time',
        '/api/v1/clients/{client}/reports/time/items',
        '/api/v1/clients/{client}/reports/time/entries',
        '/api/v1/clients/{client}/reports/time/export',
    ];

    public static function definitions(): array
    {
        $base = ['permission' => 'report.view', 'pack' => self::PACKAGE, 'additionalPermissions' => ['client.view']];
        $scope = ['client_id' => 'id'];

        return [
            self::LIST => $base + ['description' => 'Find report definitions visible to the caller that offer a customer-scoped API. Returns report metadata for this customer.',
                'fields' => $scope + ['q' => 'query?', 'domain' => 'transition?']],
            self::SHOW => $base + ['description' => 'Read one visible report definition and its API scopes for the granted customer.',
                'fields' => $scope + ['report_key' => 'transition']],
        ];
    }

    public static function nativeOperations(): array
    {
        $evidence = 'Uses current native report visibility and includes only report definitions with a verified customer-scoped API. Does not calculate or export any report.';

        return [
            self::LIST => ['method' => 'GET', 'path' => '/api/v1/reports', 'parity' => ['status' => 'partial', 'evidence' => $evidence]],
            self::SHOW => ['method' => 'GET', 'path' => '/api/v1/reports/{reportKey}', 'parity' => ['status' => 'partial', 'evidence' => $evidence]],
        ];
    }

    public static function visible(User $actor): bool
    {
        return $actor->checkPermissionTo('client.view', 'web');
    }

    public static function read(string $tool, array $args, User $actor): array
    {
        abort_unless(self::visible($actor), 403);
        $client = Client::query()->select('id')->findOrFail($args['client_id']);
        $needle = mb_strtolower(trim($args['q'] ?? ''));
        $reports = app(ReportRegistry::class)->visibleFor($actor, $args['domain'] ?? null)
            ->filter(static fn (ReportEntry $entry): bool =>
                self::clientEndpoints($entry) !== [] && ($needle === '' || collect([
                    $entry->title, $entry->key, $entry->description, $entry->domain, ...$entry->tags,
                ])->contains(static fn (string $field): bool => str_contains(mb_strtolower($field), $needle))));
        if ($tool === self::SHOW) {
            $report = $reports->first(static fn (ReportEntry $entry): bool => $entry->key === $args['report_key']);
            abort_unless($report, 404);

            return ['client_id' => $client->id, 'data' => self::project($report)];
        }

        return ['client_id' => $client->id, 'data' => $reports->map(self::project(...))->values()->all()];
    }

    private static function clientEndpoints(ReportEntry $entry): array
    {
        return array_values(array_filter($entry->apiEndpoints, static fn (array $route): bool =>
            ($route['method'] ?? null) === 'GET'
            && isset($route['uri_template'], $route['parameters'])
            && in_array($route['uri_template'], self::CUSTOMER_ROUTES, true)
            && in_array('client', $route['parameters'], true)));
    }

    private static function project(ReportEntry $entry): array
    {
        return ['key' => $entry->key, 'title' => $entry->title, 'description' => $entry->description,
            'domain' => $entry->domain, 'tags' => $entry->tags, 'api_endpoints' => array_map(static fn (array $route): array =>
                Arr::only($route, ['method', 'uri_template', 'abilities', 'permissions', 'parameters']), self::clientEndpoints($entry))];
    }
}
