<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Modules\Clients\Actions\ExportClientTimeReport;
use App\Modules\Clients\Controllers\Api\V1\ClientTimeReportApiController;
use App\Modules\Clients\Queries\ClientTimeReportQuery;
use App\Modules\Clients\Reports\ClientTimeReportDefinition;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AgentClientTimeReports
{
    public const PACKAGE = 'client_time_reports';

    private const ACTIONS = [
        'nexum.reports.client_time' => 'summary',
        'nexum.reports.client_time_items' => 'items',
        'nexum.reports.client_time_entries' => 'entries',
        'nexum.reports.export_client_time' => 'export',
    ];

    public static function definitions(): array
    {
        $fields = ['client_id' => 'id', 'date_from' => 'date?', 'date_to' => 'date?'];
        $page = ['page' => 'id?', 'per_page' => 'limit?'];
        $detail = [
            'summary' => ['Summarize customer work minutes, billing basis, and stored timebank corrections.', []],
            'items' => ['List the customer work items and their time totals by page.', $page],
            'entries' => ['List identified time entries, billing basis and recorded corrections by page.', $page],
            'export' => ['Download the customer time report as a PDF or Excel workbook with its size and SHA-256 digest. Up to 500 report rows and 192 KiB per file.', ['format' => 'time_report_format']],
        ];
        $tools = [];
        foreach (self::ACTIONS as $name => $action) {
            [$description, $extra] = $detail[$action];
            $tools[$name] = ['permission' => 'report.view', 'pack' => self::PACKAGE, 'principal_kinds' => ['employee'],
                'description' => $description.' Requires all native client-time report permissions. Includes records attributable to the current customer.',
                'fields' => $fields + $extra];
        }

        return $tools;
    }

    public static function nativeOperations(): array
    {
        $routes = [];
        foreach (self::ACTIONS as $tool => $action) {
            $routes[$tool] = ['method' => 'GET', 'path' => '/api/v1/clients/{client}/reports/time'.($action === 'summary' ? '' : '/'.$action),
                'parity' => ['status' => 'partial', 'evidence' => 'Uses the native employee report, dates, visibility and metrics. Direct grants cover only currently attributable customer history. Exports are bounded.']];
        }

        return $routes;
    }

    public static function visible(Request $request): bool
    {
        return app(ClientTimeReportDefinition::class)->visibleTo($request->user())
            && app(DomainApiAuthorization::class)->permits($request, 'client.view');
    }

    public static function read(string $tool, array $args, Request $request): array
    {
        abort_unless(self::visible($request), 403);
        $action = self::ACTIONS[$tool];
        $client = Client::query()->lockForUpdate()->findOrFail($args['client_id']);
        $url = route('api.v1.clients.reports.time.'.$action, ['client' => $client]);
        $native = Request::create($url, 'GET', Arr::except($args, 'client_id'));
        $native->setUserResolver($request->getUserResolver());
        $controller = app(ClientTimeReportApiController::class);
        $query = new ClientTimeReportQuery(currentCustomerHistoryOnly: true);
        if ($action !== 'export') {
            return $controller->{$action}($native, $client, $query)->getData(true);
        }

        $file = $controller->export($native, $client, $query, new ExportClientTimeReport(maxRows: 500));
        if ($file instanceof StreamedResponse) {
            ob_start();
            try {
                $file->sendContent();
                $bytes = ob_get_contents();
            } finally {
                ob_end_clean();
            }
        } else {
            $bytes = $file->getContent();
        }
        if (! is_string($bytes) || $bytes === '' || strlen($bytes) > 192 * 1024) {
            throw ValidationException::withMessages(['date_from' => 'The report file exceeds the direct export limit. Use a shorter date range or page through the entries.']);
        }

        return ['client_id' => $client->id, 'filename' => 'client-'.$client->id.'-time.'.$args['format'],
            'media_type' => $file->headers->get('Content-Type'), 'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
            'content_base64' => base64_encode($bytes)];
    }
}
