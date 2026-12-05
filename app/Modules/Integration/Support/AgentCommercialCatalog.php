<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Modules\Commercial\Controllers\Api\V1\CommercialCatalogueController;
use App\Modules\Commercial\Http\Middleware\CommercialApiGuard;
use App\Modules\Commercial\Models\Contracts\ContractItem;
use App\Modules\Commercial\Models\Contracts\ContractItemTimeRate;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Models\CostRelations;
use App\Modules\Commercial\Models\Services\Services;
use App\Modules\Commercial\Queries\CommercialCatalogueQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use stdClass;

final class AgentCommercialCatalog
{
    private const KINDS = [
        'services' => ['service', 'commercial.service_manage', ['id', 'sku', 'name', 'status', 'orderable', 'billing_cycle', 'price_ex_vat', 'price_currency']],
        'packages' => ['package', 'commercial.package_manage', []],
        'costs' => ['cost', 'commercial.cost_manage', ['id', 'name', 'cost', 'currency', 'recurrence']],
        'terms' => ['term', 'commercial.contract_manage', ['id', 'name', 'type', 'origin']],
        'slas' => ['sla', 'commercial.sla_manage', ['id', 'name', 'is_default']],
        'time-rates' => ['rate', 'commercial.rate_manage', ['id', 'name', 'code', 'unit', 'rate_type', 'amount_ex_vat', 'currency', 'is_active']],
        'units' => ['unit', 'economy.manage_settings', ['id', 'name', 'short']],
    ];

    private static function name(string $kind, string $action): string
    {
        return 'nexum.commercial_catalog.'.str_replace('-', '_', $kind).'_'.$action;
    }

    public static function definitions(): array
    {
        $tools = [];
        foreach (self::KINDS as $kind => [$single, $permission, $columns]) {
            $base = ['pack' => 'commercial_catalog', 'principal_kinds' => ['employee'], 'permission' => $permission];
            $client = ['client_id' => 'id'];
            $contract = $client + ['contract_id' => 'id'];
            $page = ['q' => 'query?', 'after' => 'cursor?', 'limit' => 'limit?'];
            $tools[self::name($kind, 'context')] = $base + ['description' => 'Read official '.$kind.' catalog lookup links, valid units and editing headers.',
                'fields' => $client];
            if ($columns) {
                $tools[self::name($kind, 'list')] = $base + ['description' => 'Find current '.$kind.' catalog entries referenced by a contract or its services. Prices are current catalog values.',
                    'fields' => $contract + $page];
                $tools[self::name($kind, 'get')] = $base + ['description' => 'Read the current '.$single.' catalog entry referenced by this contract or its services.',
                    'fields' => $contract + ['catalog_id' => 'id']];
            }
            $kinds = array_values(array_intersect((new CommercialCatalogueQuery)->lookups($kind), array_keys(array_filter(self::KINDS, fn ($entry) => $entry[2]))));
            $tools[self::name($kind, 'lookup')] = $base + ['description' => 'Find contract-linked reference values for '.$kind.'. Lookups: '.implode(', ', $kinds).'. Access to the referenced catalog is required.',
                'fields' => $contract + ['lookup' => 'query'] + $page];
        }

        return $tools;
    }

    public static function nativeOperations(): array
    {
        $routes = [];
        foreach (self::KINDS as $kind => [$single, $permission, $fields]) {
            $path = '/api/v1/commercial/'.$kind;
            $partial = ['status' => 'partial', 'evidence' => 'Current catalog fields are selected only for live references on the caller’s visible customer contract.'];
            $routes[self::name($kind, 'context')] = ['method' => 'GET', 'path' => $path.'/context', 'parity' => ['status' => 'verified',
                'evidence' => 'AgentCommercialCatalogTest compares every catalog context with the native response under the same employee identity.']];
            $routes[self::name($kind, 'lookup')] = ['method' => 'GET', 'path' => $path.'/context/{lookup}', 'parity' => $partial];
            if ($fields) {
                $routes[self::name($kind, 'list')] = ['method' => 'GET', 'path' => $path, 'parity' => $partial];
                $routes[self::name($kind, 'get')] = ['method' => 'GET', 'path' => $path.'/{'.$single.'}', 'parity' => $partial];
            }
        }

        return $routes;
    }

    public static function read(string $tool, array $args, Request $request, stdClass $principal): array
    {
        $name = substr($tool, strlen('nexum.commercial_catalog.'));
        $split = strrpos($name, '_');
        $kind = str_replace('_', '-', substr($name, 0, $split));
        $action = substr($name, $split + 1);
        $client = (int) $args['client_id'];
        Client::query()->findOrFail($client);
        if ($action === 'context') {
            $route = Route::getRoutes()->getByName('api.v1.commercial.'.$kind.'.context');
            abort_unless($route && $route->getActionName() === CommercialCatalogueController::class.'@context'
                && $route->defaults['commercial_kind'] === $kind && $route->defaults['commercial_permission'] === self::KINDS[$kind][1], 503);
            $native = Request::create('/api/v1/commercial/'.$kind.'/context');
            $native->setUserResolver($request->getUserResolver());
            $native->setRouteResolver(static fn () => $route);

            return app(CommercialApiGuard::class)->handle($native, fn ($native) => app(CommercialCatalogueController::class)->context($native))->getData(true);
        }
        $id = (int) $args['contract_id'];
        $auth = app(DomainApiAuthorization::class);
        $auth->authorize($request, 'commercial.contract_manage');
        abort_unless(AgentAccessIdentity::allows($principal, 'nexum.contracts.items', $client, $id), 403);
        $contract = AgentCommercialRecords::contract($client, $id);
        if ($action === 'lookup') {
            $lookup = $args['lookup'];
            abort_unless(in_array($lookup, app(CommercialCatalogueQuery::class)->lookups($kind), true)
                && ! empty(self::KINDS[$lookup][2]), 422);
            $kind = $lookup;
            $auth->authorize($request, self::KINDS[$kind][1]);
            abort_unless(AgentAccessIdentity::allows($principal, self::name($kind, 'list'), $client, $id), 403);
        }
        $query = self::referenced($contract, $kind);
        $columns = self::KINDS[$kind][2];

        return $action === 'get' ? ['data' => $query->findOrFail($args['catalog_id'])->only($columns)]
            : AgentRecordPage::read($query, ['name'], $args, fn ($record) => $record->only($columns));
    }

    private static function referenced(Contracts $contract, string $kind): Builder
    {
        $items = ContractItem::query()->where('contract_id', $contract->id);
        $serviceIds = (clone $items)->select('service_id');
        $query = CommercialCatalogueQuery::model($kind)::query();

        return match ($kind) {
            'services' => $query->whereIn('id', $serviceIds),
            'costs' => $query->whereIn('id', CostRelations::query()->whereIn('serviceId', $serviceIds)->select('costId')),
            'terms' => $query->whereIn('id', DB::table('service_term_pivot')->whereIn('service_id', $serviceIds)->select('term_id')),
            'units' => $query->whereIn('id', Services::query()->whereIn('id', $serviceIds)->select('unitId')),
            'time-rates' => $query->whereIn('id', ContractItemTimeRate::query()->whereIn('contract_item_id', $items->select('id'))->select('time_rate_id')),
            'slas' => $query->where(fn (Builder $sla) => $sla->whereKey($contract->sla_id)
                ->orWhereIn('id', $items->select('sla_id'))->orWhereIn('id', Services::query()->whereIn('id', $serviceIds)->select('sla_id'))),
        };
    }
}
