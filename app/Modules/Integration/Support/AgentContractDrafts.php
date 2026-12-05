<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Commercial\Actions\BuildContractPdf;
use App\Modules\Commercial\Controllers\Api\V1\CommercialContractController;
use App\Modules\Commercial\Http\Middleware\CommercialApiErrors;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Queries\CommercialCatalogueQuery;
use App\Modules\Commercial\Queries\CommercialContractFormContext;
use App\Modules\Commercial\Support\CommercialRevision;
use App\Modules\Commercial\Support\ContractCustomerDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use stdClass;

final class AgentContractDrafts
{
    public const PACKAGE = 'contract_drafts';

    private const CREATE = 'nexum.contracts.create_draft';

    private const CONTEXT = 'nexum.contracts.draft_context';

    private const LOOKUP = 'nexum.contracts.draft_lookup';

    private const UPDATE = 'nexum.contracts.update_draft';

    private const DELETE = 'nexum.contracts.delete_draft';

    private const ADD_ITEM = 'nexum.contracts.add_item';

    private const UPDATE_ITEM = 'nexum.contracts.update_item';

    private const REMOVE_ITEM = 'nexum.contracts.remove_item';

    private const SYNC_CADENCE = 'nexum.contracts.sync_item_cadence';

    private const PRICING = 'nexum.contracts.preview_pricing';

    private const TERMS = 'nexum.contracts.update_terms';

    private const REFRESH_TERMS = 'nexum.contracts.refresh_terms';

    private const DOCUMENT = 'nexum.contracts.approved_pdf';

    private const PERMISSION = 'commercial.contract_manage';

    private const BASE_PATH = '/api/v1/commercial/contracts';

    private const LOOKUP_FIELDS = [
        'clients' => ['id', 'name', 'client_number'],
        'slas' => ['id', 'name', 'is_default'],
        'services' => ['id', 'name', 'sku', 'status', 'billing_cycle', 'unitId', 'price_ex_vat', 'price_currency', 'availability_audience', 'orderable'],
        'time-rates' => ['id', 'name', 'code', 'amount_ex_vat', 'currency', 'unit', 'rate_type', 'is_active', 'applies_with_contract', 'is_customer_visible'],
    ];

    private const CONTRACT_FIELDS = ['id', 'client_id', 'description', 'approval_status', 'sla_id', 'start_date', 'end_date',
        'binding_end_date', 'auto_renew', 'renewal_months', 'editable', 'ready', 'terms_current', 'revision'];

    private const LINE_FIELDS = ['id', 'contract_id', 'service_id', 'name', 'sku', 'customer_description', 'customer_unit_singular',
        'customer_unit_plural', 'unit_price', 'price_currency', 'quantity', 'unit', 'billing_interval', 'discount_value', 'discount_type',
        'setup_fee', 'sla_id', 'uses_contract_default_sla'];

    /** Fixed native operation metadata and entry points. PUT and PATCH share the same native conditional update. */
    private const ROUTES = [
        self::CREATE => ['POST', '', 'store', 'store', 'Draft is created under the authorized customer and current employee; returns metadata.'],
        self::CONTEXT => ['GET', '/context', 'context', null, 'Native draft defaults and restricted customer, SLA, service and time-rate lookups.'],
        self::LOOKUP => ['GET', '/context/{lookup}', 'lookup', null, 'Keyset pagination and fixed projections; customer lookup returns only the granted customer.'],
        self::UPDATE => ['PATCH', '/{contract}', 'update', 'update', 'Draft metadata only; owner and actor are immutable through this tool.'],
        self::DELETE => ['DELETE', '/{contract}', 'destroy', 'destroy', 'Confirmed native draft deletion with revision and idempotency.'],
        self::ADD_ITEM => ['POST', '/{contract}/items', 'items.store', 'saveItem', 'Native editable item save; excludes externally managed offer, internal cost and rate override inputs.'],
        self::UPDATE_ITEM => ['PATCH', '/{contract}/items/{item}', 'items.update', 'saveItem', 'Native line save; excludes externally managed offer, internal cost and rate override inputs.'],
        self::REMOVE_ITEM => ['DELETE', '/{contract}/items/{item}', 'items.destroy', 'removeItem', 'Confirmed native draft line removal with revision and idempotency.'],
        self::SYNC_CADENCE => ['POST', '/{contract}/items/{item}/sync-cadence', 'items.sync-cadence', 'syncCadence', 'Native cadence sync with current contract revision.'],
        self::PRICING => ['POST', '/{contract}/pricing-preview', 'pricing-preview', 'previewPricing', 'Native line and billing totals preview; excludes internal profit and cost.'],
        self::TERMS => ['PATCH', '/{contract}/terms', 'terms.update', 'saveTerms', 'Updates only explicitly supplied draft term snapshots; omits snapshot text from response.'],
        self::REFRESH_TERMS => ['POST', '/{contract}/terms/refresh', 'terms.refresh', 'refreshTerms', 'Native draft term refresh; returns readiness and revision.'],
        self::DOCUMENT => ['GET', '/{contract}/pdf', 'pdf', null, 'Bounded native PDF export of an authorized contract with approved immutable evidence.'],
    ];

    public static function definitions(): array
    {
        $base = ['permission' => self::PERMISSION, 'pack' => self::PACKAGE, 'principal_kinds' => ['employee']];
        $client = ['client_id' => 'id'];
        $contract = $client + ['contract_id' => 'id'];
        $input = $contract + ['expected_revision' => 'revision', 'idempotency_key' => 'uuid'];
        $item = $input + ['item_id' => 'id'];
        $write = ['write' => true];
        $destructive = $write + ['destructive' => true];

        return [
            self::CREATE => $base + $write + ['description' => 'Create a contract draft for the granted customer with the current employee as creator. Keep the UUID for safe retry.',
                'fields' => $client + ['metadata' => 'create_contract_draft', 'idempotency_key' => 'uuid']],
            self::CONTEXT => $base + ['description' => 'Read native draft defaults and allowed lookup names for this customer.', 'fields' => $client],
            self::LOOKUP => $base + ['description' => 'Look up selectable customer, SLA, service or time rate for the granted customer. Follow next_after for more rows.',
                'fields' => $client + ['lookup' => 'contract_draft_lookup', 'q' => 'query?', 'after' => 'cursor?', 'limit' => 'limit?']],
            self::UPDATE => $base + $write + ['description' => 'Change the supplied metadata fields on a granted editable contract. Supply the current contract revision and a UUID.',
                'fields' => $input + ['metadata' => 'update_contract_draft']],
            self::DELETE => $base + $destructive + ['description' => 'Confirm deletion of the granted draft when business rules allow it. Supply its current revision and a UUID.',
                'fields' => $input + ['confirm_delete' => 'boolean']],
            self::ADD_ITEM => $base + $write + ['description' => 'Add a selected service as a line on the granted editable contract. Supply its current revision and a UUID.',
                'fields' => $input + ['line' => 'add_contract_draft_item']],
            self::UPDATE_ITEM => $base + $write + ['description' => 'Edit the supplied fields of an existing line on the granted editable contract. Supply the current contract revision and a UUID.',
                'fields' => $item + ['line' => 'update_contract_draft_item']],
            self::REMOVE_ITEM => $base + $destructive + ['description' => 'Confirm removal of one line from the granted editable contract. Supply its current revision and a UUID.',
                'fields' => $item + ['confirm_delete' => 'boolean']],
            self::SYNC_CADENCE => $base + $write + ['description' => 'Set one granted contract line’s billing interval to the service’s current billing cadence. Supply the current revision and a UUID.',
                'fields' => $item],
            self::PRICING => $base + ['description' => 'Calculate proposed customer line prices and totals without saving on the granted contract.',
                'fields' => $contract + ['items' => 'contract_draft_pricing_items']],
            self::TERMS => $base + $write + ['description' => 'Replace only the supplied terms on the granted editable contract. A supplied null clears that snapshot. Supply the current revision and a UUID.',
                'fields' => $input + ['terms' => 'contract_draft_terms']],
            self::REFRESH_TERMS => $base + $write + ['description' => 'Regenerate terms using the native rules for an editable contract. Supply the current revision and a UUID.',
                'fields' => $input],
            self::DOCUMENT => $base + ['description' => 'Read the bounded base64 PDF of a granted contract with approved immutable document evidence.', 'fields' => $contract],
        ];
    }

    public static function nativeOperations(): array
    {
        return array_map(static function (array $route): array {
            $operation = ['method' => $route[0], 'path' => self::BASE_PATH.$route[1],
                'parity' => ['status' => 'partial', 'evidence' => $route[4]]];

            return $route[0] === 'PATCH' ? [$operation, array_replace($operation, ['method' => 'PUT'])] : [$operation];
        }, self::ROUTES);
    }

    public static function requiresContract(array $definition): bool
    {
        return isset($definition['fields']['contract_id']);
    }

    public static function visible(stdClass $principal, string $tool, array $definition): bool
    {
        return AgentAccessIdentity::grants($principal)->where('tool', $tool)
            ->where('object_id', self::requiresContract($definition) ? '>' : '=', 0)->exists();
    }

    public static function argumentSchemas(): array
    {
        $id = ['type' => 'integer', 'minimum' => 1];
        $nullableId = ['type' => ['integer', 'null'], 'minimum' => 1];
        $date = ['type' => 'string', 'format' => 'date'];
        $nullableDate = ['type' => ['string', 'null'], 'format' => 'date'];
        $text = ['type' => ['string', 'null'], 'maxLength' => 255];
        $switch = ['type' => 'boolean'];
        $amount = ['type' => ['number', 'string'], 'minimum' => 0, 'pattern' => '^\d+(?:\.\d+)?$'];
        $nullableAmount = ['type' => ['number', 'string', 'null']] + Arr::except($amount, ['type']);
        $terms = ['type' => ['string', 'null'], 'maxLength' => 200000];
        $object = static fn (array $fields, array $required = []): array => ['type' => 'object', 'properties' => $fields,
            'required' => $required, 'additionalProperties' => false, 'minProperties' => 1];
        $metadata = ['sla_id' => $nullableId, 'description' => ['type' => ['string', 'null'], 'maxLength' => 10000],
            'start_date' => $date, 'end_date' => $nullableDate, 'binding_end_date' => $nullableDate,
            'auto_renew' => $switch, 'renewal_months' => $nullableId, 'allow_indexing_during_binding' => $switch,
            'allow_decrease_during_binding' => $switch, 'allow_license_additions' => $switch, 'allow_license_increases' => $switch,
            'allow_license_decreases' => $switch, 'allow_license_price_updates' => $switch,
            'max_index_pct_binding' => ['type' => ['number', 'null']], 'post_binding_index_pct' => ['type' => ['number', 'null']]];
        $pricing = ['unit_price' => $amount, 'quantity' => $id, 'price_currency' => ['type' => 'string', 'enum' => ['NOK']],
            'billing_interval' => ['type' => 'string', 'enum' => ['monthly', 'quarterly', 'yearly', 'one_time']],
            'discount_value' => $nullableAmount, 'discount_type' => ['type' => ['string', 'null'], 'enum' => ['percent', 'amount', null]],
            'setup_fee' => $nullableAmount];
        $line = ['service_id' => $id, 'name' => ['type' => 'string', 'maxLength' => 255], 'sku' => $text,
            'customer_description' => ['type' => ['string', 'null'], 'maxLength' => 2000],
            'customer_unit_singular' => $text, 'customer_unit_plural' => $text, 'unit' => $text, 'sla_id' => $nullableId,
            'uses_contract_default_sla' => ['type' => ['boolean', 'null']]] + $pricing;

        return [
            'create_contract_draft' => $object($metadata, ['start_date']),
            'update_contract_draft' => $object($metadata),
            'contract_draft_lookup' => ['type' => 'string', 'enum' => array_keys(self::LOOKUP_FIELDS)],
            'add_contract_draft_item' => $object($line, ['service_id']),
            'update_contract_draft_item' => $object($line),
            'contract_draft_pricing_items' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100,
                'items' => $object(['item_id' => $id, 'service_id' => $id] + $pricing, ['unit_price', 'quantity', 'billing_interval'])],
            'contract_draft_terms' => $object(array_fill_keys(['terms_snapshot', 'dpa_snapshot', 'legal_snapshot', 'sla_snapshot', 'general_snapshot'], $terms)),
        ];
    }

    public static function argumentRules(): array
    {
        $rules = [];
        foreach (self::argumentSchemas() as $name => $schema) {
            $rules[$name] = match ($schema['type']) {
                'object' => ['array:'.implode(',', array_keys($schema['properties'])), 'min:1'],
                'array' => ['array', 'min:1', 'max:100'],
                'string' => ['in:'.implode(',', $schema['enum'])],
            };
        }

        return $rules;
    }

    public static function read(Request $request, stdClass $principal, string $tool, array $args): array
    {
        self::authorize($request, $principal, $tool, $args);
        $clientId = (int) $args['client_id'];
        if ($tool === self::CONTEXT) {
            Client::query()->findOrFail($clientId);

            return ['client_id' => $clientId, 'defaults' => app(CommercialContractFormContext::class)->defaults(),
                'lookups' => array_keys(self::LOOKUP_FIELDS), 'billing_intervals' => ['monthly', 'quarterly', 'yearly', 'one_time'],
                'sale_currencies' => ['NOK'], 'discount_types' => ['percent', 'amount']];
        }
        if ($tool === self::LOOKUP) {
            return self::lookup($clientId, $args);
        }
        $contract = AgentCommercialRecords::contract($clientId, (int) $args['contract_id']);
        if ($tool === self::DOCUMENT) {
            return self::pdf($request, $contract);
        }
        $result = self::native($request, self::PRICING, $args, ['items' => $args['items']]);

        return Arr::only($result['data'], ['lines', 'pricing', 'revision']);
    }

    public static function execute(Request $request, string $tool, array $args, string $correlation, ?string $taskReference): array
    {
        $definitions = self::definitions();
        abort_unless($definitions[$tool]['write'] ?? false, 403);
        self::authorize($request, app(AgentAccessIdentity::class)->require($request), $tool, $args);

        return DB::transaction(function () use ($request, $tool, $args, $correlation, $taskReference): array {
            User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $principal = app(AgentAccessIdentity::class)->require($request, true);
            self::authorize($request, $principal, $tool, $args);
            $client = (int) $args['client_id'];
            if ($tool === self::CREATE) {
                Client::query()->whereKey($client)->lockForUpdate()->firstOrFail();
            } else {
                $owner = Contracts::query()->whereKey($args['contract_id'])->lockForUpdate()->first();
                // A committed deletion still has a native receipt after its contract record is gone.
                abort_unless($owner ? (int) $owner->client_id === $client : $tool === self::DELETE, 404);
            }
            $result = self::native($request, $tool, $args, self::writeInput($tool, $args), $principal);
            $scope = $args['contract_id'] ?? $result['data']['id'];
            DB::afterCommit(fn () => Log::info('agent_access.contract_draft', ['principal' => $principal->id, 'user_id' => $principal->user_id,
                'tool' => $tool, 'client_id' => $client, 'contract_id' => (int) $scope, 'operation_id' => $result['operation_id'],
                'correlation_id' => $correlation, 'task_reference' => $taskReference, 'replayed' => $result['replayed']]));

            $data = match ($tool) {
                self::ADD_ITEM, self::UPDATE_ITEM, self::SYNC_CADENCE => Arr::only($result['data'], self::LINE_FIELDS),
                self::DELETE, self::REMOVE_ITEM => Arr::only($result['data'], ['id', 'deleted']),
                default => Arr::only($result['data'], self::CONTRACT_FIELDS),
            };

            return $data + Arr::only($result, ['operation_id', 'replayed', 'contract_revision']);
        }, 3);
    }

    private static function authorize(Request $request, stdClass $principal, string $tool, array $args): void
    {
        abort_unless($principal->kind === 'employee', 403);
        app(DomainApiAuthorization::class)->authorize($request, self::PERMISSION);
        abort_unless(AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('client_id', (int) $args['client_id'])
            ->where('object_id', (int) ($args['contract_id'] ?? 0))->exists(), 403);
    }

    private static function lookup(int $clientId, array $args): array
    {
        $kind = $args['lookup'];
        abort_unless(isset(self::LOOKUP_FIELDS[$kind]), 422);
        $fields = self::LOOKUP_FIELDS[$kind];
        $query = $kind === 'clients' ? Client::query()->whereKey($clientId) : CommercialCatalogueQuery::model($kind)::query();

        return AgentRecordPage::read($query->select($fields), ['name'], $args, static fn ($value) => $value->only($fields));
    }

    private static function pdf(Request $request, Contracts $contract): array
    {
        abort_unless(in_array($contract->approval_status, ['approved', 'won'], true)
            && app(ContractCustomerDocument::class)->hasStoredSnapshot($contract), 409, 'An approved, captured contract document is required.');
        $artifact = app(CommercialApiErrors::class)->handle($request, fn () => app(BuildContractPdf::class)->handle($contract));
        $size = strlen($artifact['bytes']);
        abort_if($size > 196608, 422, 'The contract PDF exceeds the direct MCP size limit.');

        return ['contract_id' => $contract->id, 'filename' => $artifact['filename'], 'media_type' => 'application/pdf',
            'size_bytes' => $size, 'sha256' => hash('sha256', $artifact['bytes']), 'content_base64' => base64_encode($artifact['bytes'])];
    }

    private static function writeInput(string $tool, array $args): array
    {
        if ($tool === self::DELETE || $tool === self::REMOVE_ITEM) {
            abort_unless($args['confirm_delete'] === true, 422, 'Deletion requires explicit confirmation.');
        }
        $body = match ($tool) {
            self::CREATE, self::UPDATE => ['metadata', $tool === self::CREATE ? 'create_contract_draft' : 'update_contract_draft'],
            self::ADD_ITEM, self::UPDATE_ITEM => ['line', $tool === self::ADD_ITEM ? 'add_contract_draft_item' : 'update_contract_draft_item'],
            self::TERMS => ['terms', 'contract_draft_terms'],
            default => null,
        };
        if ($body === null) {
            return [];
        }
        [$field, $schema] = $body;
        $data = validator($args, [$field => ['required', ...self::argumentRules()[$schema]]])->validate()[$field];

        return $tool === self::CREATE ? ['client_id' => (int) $args['client_id']] + $data : $data;
    }

    private static function native(Request $original, string $tool, array $args, array $body, ?stdClass $principal = null): array
    {
        [$method, $suffix, $routeName, $action] = self::ROUTES[$tool];
        $route = Route::getRoutes()->getByName('api.v1.commercial.contracts.'.$routeName);
        abort_unless($route && $action, 503);
        $route = clone $route;
        $path = self::BASE_PATH.strtr($suffix, ['{contract}' => (string) ($args['contract_id'] ?? ''), '{item}' => (string) ($args['item_id'] ?? '')]);
        $request = Request::create($path, $method, $body, server: ['HTTP_ACCEPT' => 'application/json']);
        $request->setUserResolver(fn () => $original->user());
        $route->bind($request);
        $request->setRouteResolver(static fn () => $route);
        if ($principal) {
            $key = hash('sha256', implode(':', [$principal->id, $args['client_id'], $args['contract_id'] ?? 0, strtolower($args['idempotency_key'])]));
            $request->headers->set('Idempotency-Key', 'mcp:'.$key);
            if (isset($args['expected_revision'])) {
                $request->headers->set('If-Match', $args['expected_revision']);
            }
        }

        return app(CommercialApiErrors::class)->handle($request, fn () => app(CommercialContractController::class)->{$action}($request))->getData(true);
    }
}
