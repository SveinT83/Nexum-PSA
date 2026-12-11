<?php

namespace App\Modules\Integration\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AgentNativeOrganizationTools
{
    public const PACKAGE = 'native_organization';

    public static function operations(): array
    {
        static $catalog;
        return $catalog ??= json_decode(file_get_contents(__DIR__.'/../Resources/Api/V1/native-organization-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function definitions(): array
    {
        static $definitions;
        if (isset($definitions)) {
            return $definitions;
        }
        $definitions = [];
        foreach (self::operations() as $name => $op) {
            $definitions[$name] = ['pack' => self::PACKAGE, 'scope' => 'organization', 'principal_kinds' => $op['principalKinds'] ?? ['employee'],
                'permission' => $op['permission'], 'description' => $op['description'], 'fields' => [],
                'additionalPermissions' => $op['additionalPermissions'] ?? [],
                'write' => self::isWrite($op), 'nativeAuthorization' => true];
        }

        return $definitions;
    }

    public static function contract(string $name): array
    {
        $op = self::operations()[$name];
        $write = self::isWrite($op);
        $schema = $op['inputSchema'];
        $description = $op['description'].' Requires an organization grant for this operation and the caller’s native Nexum API authorization.';
        if ($write) {
            $schema['properties']['receipt_only'] = ['type' => 'boolean',
                'description' => 'Look up the recorded outcome for the same arguments and key.'];
            $description .= ' Reuse the same arguments and key with receipt_only to check a prior result.';
            if (self::isBookStackCommand($op)) {
                $description .= ' A state of unconfirmed requires reconciliation. Reuse the key to check the receipt after an interruption.';
            }
        }

        return ['name' => $name, 'scope' => 'organization', 'description' => $description, 'inputSchema' => self::schemaObjects($schema),
            'nativeAuthorization' => true, 'annotations' => ['readOnlyHint' => ! $write,
                'destructiveHint' => $write, 'idempotentHint' => true, 'openWorldHint' => false]];
    }

    /** PHP decodes an empty property map and an empty JSON list into the same array. */
    private static function schemaObjects(array $schema): array
    {
        foreach (['properties', '$defs'] as $map) {
            if (isset($schema[$map])) {
                $schema[$map] = (object) array_map(self::schemaObjects(...), $schema[$map]);
            }
        }
        foreach (['items', 'additionalProperties'] as $key) {
            if (is_array($schema[$key] ?? null)) {
                $schema[$key] = self::schemaObjects($schema[$key]);
            }
        }
        foreach (['allOf', 'oneOf', 'anyOf'] as $key) {
            if (isset($schema[$key])) {
                $schema[$key] = array_map(self::schemaObjects(...), $schema[$key]);
            }
        }

        return $schema;
    }

    public static function nativeOperations(): array
    {
        return array_map(static function (array $op): array {
            $evidence = null;
            if (AgentNativeReportDiscoveryPolicy::applies($op)) {
                $evidence = 'Original ReportRegistry index and detail responses are compared with both named organization tools under the same actor and current permissions.';
            } elseif ($op['method'] === 'GET' && in_array($op['routeName'], ['api.v1.data-exchange.sources.index', 'api.v1.data-exchange.sources.show'], true)) {
                $evidence = 'AgentNativeDataExchangeCatalogTest compares each complete native response using the same employee credential, visible source permissions and exact organization grant.';
            } elseif ($op['method'] === 'GET' && $op['routeName'] === 'api.v1.sales.settings.approval-policy') {
                $evidence = 'AgentNativeOrganizationExecutorTest compares the complete approval policy and revision with the native employee GET, before and after a separately granted update.';
            } elseif (self::isTicketContext($op)) {
                $evidence = 'AgentNativeTicketDiscoveryTest checks full native Ticket form context with all catalog links on the PSA origin and the same employee token.';
            } elseif (preg_match('/^api\.v1\.taxonomy\.(categories|tags)\.(index:GET|show:GET|store:POST|update:PUT|update:PATCH|destroy:DELETE)$/D', $op['routeName'].':'.$op['method'])) {
                $evidence = 'NativeReferenceActorTest compares all twelve named Taxonomy tools with their original HTTP status and full JSON resources, including filtered pagination and committed deletion.';
            }
            return ['method' => $op['method'], 'path' => $op['path'], 'parity' => [
                'status' => $evidence === null ? 'partial' : 'verified',
                'evidence' => $evidence ?? (self::isTicketCapabilities($op)
                    ? 'Preserves the native employee and token eligibility flags for each operation. Static conditional_authorization text is filtered from the direct result.'
                    : 'Uses a fixed native route and typed OpenAPI input with the original caller credential. Full business parity requires comparison with the native operation.'),
            ]];
        }, self::operations());
    }

    public static function isTicketContext(array $op): bool
    {
        return $op['method'] === 'GET' && $op['routeName'] === 'api.v1.tickets.context' && $op['path'] === '/api/v1/tickets/context';
    }

    private static function isTicketCapabilities(array $op): bool
    {
        return $op['method'] === 'GET' && $op['routeName'] === 'api.v1.tickets.capabilities' && $op['path'] === '/api/v1/tickets/capabilities';
    }

    public static function isReadOnlyPost(array $op): bool
    {
        $reviewed = match ($op['path']) {
            '/api/v1/storage/automation-policy/preview' => ['api.v1.storage.policy.preview', \App\Modules\Storage\Controllers\Api\V1\StorageWorkflowController::class.'@read'],
            '/api/v1/workday-settings/retention-preview' => ['api.v1.workdays.retention-preview', \App\Modules\Workday\Controllers\Admin\RetentionController::class.'@preview'],
            default => null,
        };
        return ($op['readOnly'] ?? false) === true && $op['method'] === 'POST'
            && $reviewed === [$op['routeName'], $op['action']];
    }

    private static function isWrite(array $op): bool
    {
        return $op['method'] !== 'GET' && ! self::isReadOnlyPost($op);
    }

    public static function dispatch(Request $outer, string $name): JsonResponse
    {
        $op = self::operations()[$name] ?? abort(404);
        $executor = app(AgentNativeOrganizationExecutor::class);
        $input = $outer->validate(['arguments' => 'present|array', 'task_reference' => ['sometimes', 'string', 'regex:/\A[A-Za-z0-9_.-]{1,96}\z/']]);
        abort_if(array_diff(array_keys($outer->all()), ['arguments', 'task_reference']), 422);
        $args = $input['arguments'];
        $write = self::isWrite($op);
        $receiptOnly = $args['receipt_only'] ?? false;
        if ($write && array_key_exists('receipt_only', $args)) {
            abort_unless(is_bool($receiptOnly), 422);
            unset($args['receipt_only']);
        }
        self::checkShape($op['inputSchema'], $args, 'arguments', $op['inputSchema']['$defs'] ?? []);
        $correlation = $outer->header('X-Correlation-ID');
        abort_unless(Str::isUuid($correlation), 422);

        $result = DB::transaction(function () use ($outer, $executor, $name, $op, $args, $input, $write, $receiptOnly, $correlation) {
            $principal = app(AgentAccessIdentity::class)->require($outer, true);
            abort_unless(AgentToolCatalogue::eligible(self::definitions()[$name], $principal->kind)
                && AgentAccessIdentity::allowsOrganizationTool($principal, $name)
                && $executor->canInvoke($outer, $principal, $op), 403);
            $nativeArgs = Arr::only($args, ['path', 'query', 'headers', 'body']);
            if ($write && str_starts_with($op['routeName'], 'api.v1.booking.')) {
                abort_unless(config('booking.api_staff_writes_enabled'), 503, 'Booking API mutation execution is disabled.');
            }
            if (! $write) {
                return self::response($op, $executor->execute($outer, $principal, $name, $op, $nativeArgs));
            }
            $token = $executor->nativeTokenFor($outer, $principal);
            abort_unless($token, 403);
            $key = $args['idempotency_key'];
            $fingerprint = hash('sha256', json_encode(self::canonical($args), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            $scope = ['principal_id' => $principal->id, 'organization_id' => $principal->organization_id,
                'environment' => $principal->environment, 'tool' => $name, 'key_hash' => hash('sha256', $key)];
            $existing = DB::table('mcp_organization_operation_receipts')->where($scope)->first();
            if ($existing) {
                abort_unless((string) $existing->native_token_id === (string) $token->id && $existing->department === $principal->department, 403);
                abort_unless(hash_equals($existing->fingerprint, $fingerprint), 409);
                if ($op['routeName'] === 'api.v1.workdays.settings.update') {
                    abort_unless(DB::table('workday_mutation_receipts')->where('actor_id', $principal->user_id)
                        ->where('operation', 'settings:manual_workflow')->where('key_hash', $scope['key_hash'])
                        ->where('expires_at', '>', now())->exists(), 410);
                }
                return self::response($op, json_decode($existing->result, true, flags: JSON_THROW_ON_ERROR));
            }
            abort_if($receiptOnly, 404, 'No committed receipt for this operation.');
            if (in_array('Idempotency-Key', array_column($op['parameters'], 'name'), true)) {
                $nativeArgs['headers']['Idempotency-Key'] = $key;
            }
            $receipt = $scope + ['id' => (string) Str::uuid(), 'native_token_id' => $token->id,
                'department' => $principal->department, 'fingerprint' => $fingerprint, 'correlation_id' => $correlation,
                'task_reference' => $input['task_reference'] ?? null, 'created_at' => now()];
            $execute = static fn (): array => self::response($op, $executor->execute($outer, $principal, $name, $op, $nativeArgs));
            if (self::isBookStackCommand($op)) {
                // Commit the claim before contacting the provider. A lost response must never send the same operation twice.
                abort_unless(DB::transactionLevel() === 1, 503, 'The provider operation needs a separately committed receipt.');
                $pending = ['receipt_id' => $receipt['id'], 'state' => 'unconfirmed', 'reconciliation_required' => true,
                    'status' => 202, 'headers' => [], 'body' => null];
                DB::table('mcp_organization_operation_receipts')->insert($receipt + ['result' => json_encode($pending, JSON_THROW_ON_ERROR)]);
                return static fn (): array => self::finishBookStackCommand($execute, $pending);
            }
            $result = $execute();
            if ($result['status'] < 200 || $result['status'] >= 300) {
                throw new HttpResponseException(response()->json($result, $result['status'] >= 400 ? $result['status'] : 502)->header('Cache-Control', 'no-store'));
            }
            $result['receipt_id'] = $receipt['id'];
            DB::table('mcp_organization_operation_receipts')->insert($receipt + ['result' => json_encode($result, JSON_THROW_ON_ERROR)]);

            return $result;
        });
        if ($result instanceof \Closure) {
            $result = $result();
            // Provider I/O can outlive the grant. Keep the receipt and recheck access before returning its data.
            $principal = app(AgentAccessIdentity::class)->require($outer);
            abort_unless(AgentAccessIdentity::allowsOrganizationTool($principal, $name) && $executor->canInvoke($outer, $principal, $op), 403);
        }

        Log::info('agent_access.organization_tool', ['principal' => $outer->header('X-Nexum-Principal'), 'tool' => $name,
            'organization' => config('agent-access.organization_id'), 'environment' => config('agent-access.environment'),
            'correlation_id' => $correlation, 'task_reference' => $input['task_reference'] ?? null, 'status' => $result['status']]);
        return response()->json($result, $result['status'] >= 400 && ! $receiptOnly ? $result['status'] : 200)->header('Cache-Control', 'no-store');
    }

    public static function isBookStackCommand(array $op): bool
    {
        return $op['method'] === 'POST' && AgentBookStackProjection::matches($op);
    }

    private static function finishBookStackCommand(\Closure $execute, array $pending): array
    {
        $result = $execute();
        if ($result['status'] >= 500) {
            return $pending;
        }
        $completedWithErrors = $result['status'] === 422 && isset($result['body']['data']);
        $result['state'] = match (true) {
            $completedWithErrors => 'completed_with_errors',
            $result['status'] >= 400 => 'rejected',
            default => 'completed',
        };
        $result['receipt_id'] = $pending['receipt_id'];
        $result['reconciliation_required'] = $completedWithErrors;
        DB::table('mcp_organization_operation_receipts')->where('id', $pending['receipt_id'])
            ->update(['result' => json_encode($result, JSON_THROW_ON_ERROR)]);
        return $result;
    }

    private static function response(array $op, array $result): array
    {
        $status = $result['status'];
        $result['body'] = AgentBookStackProjection::body($op, $result['body']);
        $shape = $op['responseShapes'][$status] ?? null;
        if ($status === 422 && self::isBookStackCommand($op) && isset($result['body']['data'])) {
            $shape = $op['responseShapes'][200];
        } elseif ($status >= 400) {
            $shape = ['fields' => ['message' => true, 'code' => true, 'errors' => ['values' => ['list' => true]]]];
        }
        // An unlisted successful status may still have committed. Keep its receipt and status.
        $body = self::project($result['body'], $shape ?? ['fields' => []]);
        if ($status === 200 && self::isTicketCapabilities($op)
            && ($shape['fields']['data']['fields']['operations']['list']['fields']['token_authorized']['scalar'] ?? null) === true) {
            foreach ($result['body']['data']['operations'] ?? [] as $index => $row) {
                if (is_int($index) && is_array($body['data']['operations'][$index] ?? null) && is_bool($row['token_authorized'] ?? null)) {
                    $body['data']['operations'][$index]['token_authorized'] = $row['token_authorized'];
                }
            }
        }
        $result['body'] = $body;

        return $result;
    }

    private static function project(mixed $value, array|bool $shape): mixed
    {
        if (isset($shape['variants'])) {
            $out = null;
            foreach ($shape['variants'] as $variant) {
                $matches = $variant === true || (is_array($value)
                    ? (array_is_list($value) ? isset($variant['list']) || ($value === [] && isset($variant['fields'])) : isset($variant['fields']))
                    : isset($variant['scalar']));
                if ($matches) {
                    $projected = self::project($value, $variant);
                    $out = is_array($out) && is_array($projected) ? array_replace_recursive($out, $projected) : $projected;
                }
            }
            return $out;
        }
        if ($value === null || (isset($shape['scalar']) && is_array($value))) {
            return null;
        }
        if (is_array($shape) && ! isset($shape['scalar']) && ! is_array($value)) {
            return null;
        }
        if (is_string($value)) {
            return preg_replace([
                '~-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(?:-----END [A-Z ]*PRIVATE KEY-----|$)~s',
                '~\b(?:Bearer|Basic)\s+[A-Za-z0-9_+/=.|\~-]{6,}~i',
                '~\b(?:nxm_[A-Za-z0-9_-]{43}|\d{1,20}\|[A-Za-z0-9_.-]{16,}|eyJ[\w-]+\.[\w-]+\.[\w-]+)~',
                '~\b((?:api[ _-]?key|access[ _-]?token|password|client[ _-]?secret)\s*[:=]\s*)[^\s,;&}]+~i',
            ], '[REDACTED]', $value);
        }
        if (! is_array($value)) {
            return $value;
        }
        if (isset($shape['list']) && array_is_list($value)) {
            return array_map(fn ($child) => self::project($child, $shape['list']), $value);
        }
        $out = [];
        foreach ($value as $key => $child) {
            $childShape = $shape === true ? true : ($shape['fields'][$key] ?? $shape['values'] ?? false);
            if ($childShape === false) {
                continue;
            }
            $normalized = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', (string) $key);
            if (preg_match('/(^|[_-])(authorization|bearer|cookie|credentials?|password|passwd|secret|token|api[_-]?key|private[_-]?key)($|[_-])/i', $normalized)) {
                continue;
            }
            $out[$key] = self::project($child, $childShape);
        }
        return $out;
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        return array_map(self::canonical(...), $value);
    }

    /** Native validators enforce business constraints. The envelope restricts names, types and required fields before dispatch. */
    private static function checkShape(array|bool $schema, mixed $value, string $field, array $definitions, int $depth = 0): void
    {
        $bad = static function () use ($field): never {
            throw ValidationException::withMessages([$field => 'Value does not satisfy the native tool contract.']);
        };
        if ($depth > 64) {
            $bad();
        }
        if (is_bool($schema)) {
            if (! $schema) {
                $bad();
            }

            return;
        }
        if (array_key_exists('$ref', $schema)) {
            if (! preg_match('~\A#/\$defs/([A-Za-z][A-Za-z0-9]*)\z~', $schema['$ref'], $reference)
                || ! isset($definitions[$reference[1]])) {
                $bad();
            }
            self::checkShape($definitions[$reference[1]], $value, $field, $definitions, $depth + 1);
        }
        foreach ($schema['allOf'] ?? [] as $variant) {
            self::checkShape($variant, $value, $field, $definitions, $depth + 1);
        }
        foreach (['anyOf', 'oneOf'] as $union) {
            if (! isset($schema[$union])) {
                continue;
            }
            $matches = 0;
            foreach ($schema[$union] as $variant) {
                try {
                    self::checkShape($variant, $value, $field, $definitions, $depth + 1);
                    $matches++;
                } catch (ValidationException) {
                    continue;
                }
            }
            if ($matches === 0 || ($union === 'oneOf' && $matches !== 1)) {
                $bad();
            }
        }
        $types = (array) ($schema['type'] ?? []);
        $valid = match (true) {
            $value === null => 'null', is_bool($value) => 'boolean', is_int($value) => 'integer',
            is_float($value) => 'number', is_string($value) => 'string',
            is_array($value) && in_array('object', $types, true) && (! array_is_list($value) || $value === []) => 'object',
            is_array($value) && array_is_list($value) => 'array', default => '',
        };
        if (($types && ! in_array($valid, $types, true) && ! ($valid === 'integer' && in_array('number', $types, true)))
            || (isset($schema['enum']) && ! in_array($value, $schema['enum'], true))) {
            $bad();
        }
        if ($valid === 'object') {
            if (array_diff($schema['required'] ?? [], array_keys($value))) {
                $bad();
            }
            foreach ($value as $key => $child) {
                $childSchema = $schema['properties'][$key] ?? ($schema['additionalProperties'] ?? false);
                if ($childSchema === false) {
                    $bad();
                }
                if (is_array($childSchema)) {
                    self::checkShape($childSchema, $child, $field.'.'.$key, $definitions, $depth + 1);
                }
            }
        }
        if ($valid === 'array' && array_key_exists('items', $schema)) {
            foreach ($value as $i => $child) {
                self::checkShape($schema['items'], $child, $field.'.'.$i, $definitions, $depth + 1);
            }
        }
        if ($valid === 'string' && (mb_strlen($value) < ($schema['minLength'] ?? 0) || mb_strlen($value) > ($schema['maxLength'] ?? PHP_INT_MAX))) {
            $bad();
        }
    }
}
