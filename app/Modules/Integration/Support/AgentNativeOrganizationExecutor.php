<?php

namespace App\Modules\Integration\Support;

use App\Models\Core\User;
use App\Modules\Ticket\Models\Ticket;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use JsonException;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AgentNativeOrganizationExecutor
{
    private const MAX_BODY = 1048576;

    private const MAX_QUERY = 8192;

    private const MAX_RESPONSE = 4194304;

    public static function nativeTokenFor(Request $outer, stdClass $principal): ?PersonalAccessToken
    {
        $actor = $outer->user();
        $header = self::bearer($outer);
        if (! $actor instanceof User || (int) $principal->user_id !== (int) $actor->id || $header === null) {
            return null;
        }
        $eligible = match ($principal->kind ?? null) {
            'employee' => $actor->isActive() && ! $actor->isSystemActor(),
            'agent' => $actor->isDisabled() && $actor->isSystemActor() && $actor->system_actor_key === 'agentkontoret:'.$principal->id,
            default => false,
        };
        if (! $eligible) {
            return null;
        }

        $model = Sanctum::$personalAccessTokenModel;
        $token = $model::findToken(substr($header, 7));
        if (! $token instanceof PersonalAccessToken || (string) $token->getKey() === (string) $principal->personal_access_token_id
            || $token->tokenable_type !== $actor->getMorphClass() || (int) $token->tokenable_id !== (int) $actor->id
            || ! is_array($token->abilities) || $token->abilities === []
            || array_filter($token->abilities, static fn ($ability): bool => ! is_string($ability)
                || str_contains($ability, '*') || str_starts_with($ability, 'nexum.mcp.'))
            || ($token->expires_at !== null && ! $token->expires_at->isFuture())) {
            return null;
        }

        $expiration = config('sanctum.expiration');
        if ($expiration && (! $token->created_at || ! $token->created_at->gt(now()->subMinutes($expiration)))) {
            return null;
        }

        return $token;
    }

    public static function canInvoke(Request $outer, stdClass $principal, array $operation): bool
    {
        return self::permitsOperation($outer, $principal, self::nativeTokenFor($outer, $principal), $operation);
    }

    /** Catalogue entries share this one authenticated lookup; a later command always resolves its own live token. */
    public static function catalogueFilter(Request $outer, stdClass $principal): \Closure
    {
        $token = self::nativeTokenFor($outer, $principal);

        return static fn (array $operation): bool => self::permitsOperation($outer, $principal, $token, $operation);
    }

    private static function permitsOperation(Request $outer, stdClass $principal, ?PersonalAccessToken $token, array $operation): bool
    {
        if (! in_array($principal->kind, $operation['principalKinds'] ?? ['employee'], true)) {
            return false;
        }
        $abilities = $operation['nativeAbilities'] ?? [];
        $additional = $operation['additionalPermissions'] ?? [];
        if ($token === null || ! is_array($abilities) || $abilities === [] || array_diff($abilities, $token->abilities) !== []
            || ! is_array($additional)) {
            return false;
        }
        if (AgentNativeReportDiscoveryPolicy::applies($operation)) {
            return true;
        }
        if (($operation['permission'] ?? null) === 'workday.manage_settings') {
            $actor = clone $outer->user();
            try {
                app(\App\Modules\Workday\Support\WorkdayAccess::class)->authorize($actor->withAccessToken($token), 'manage_settings', true);
                return true;
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                if ($error->getStatusCode() !== 403) {
                    throw $error;
                }
                return false;
            }
        }

        return collect([$operation['permission'] ?? null, ...$additional])->every(fn ($permission): bool =>
            is_string($permission) && $permission !== '' && ($principal->kind === 'agent'
                ? collect(explode('|', $permission))->contains(static fn (string $right): bool => $outer->user()->checkPermissionTo($right, 'web'))
                : app(DomainApiAuthorization::class)->permits($outer, $permission)));
    }

    public static function execute(Request $outer, stdClass $principal, string $tool, array $operation, array $args): array
    {
        $fixed = AgentNativeOrganizationTools::operations()[$tool] ?? null;
        abort_unless(is_array($fixed) && $fixed === $operation, 404);
        $current = app(AgentAccessIdentity::class)->require($outer);
        abort_unless($current->id === $principal->id && AgentAccessIdentity::allowsOrganizationTool($current, $tool)
            && self::canInvoke($outer, $current, $fixed), 403);

        return self::runRegistered($outer, $fixed, $args);
    }

    public static function readClientWorkspace(Request $outer, string $tool, array $args): array
    {
        $op = AgentClientWorkspaceReads::operations()[$tool] ?? abort(404);
        $client = (int) $args['client_id'];
        $current = app(AgentAccessIdentity::class)->require($outer);
        abort_unless($client > 0 && AgentAccessIdentity::allows($current, $tool, $client, null)
            && self::canInvoke($outer, $current, $op), 403);
        $path = ['client' => $client];
        if (isset($op['section'])) {
            $path['section'] = $op['section'];
        }
        $result = self::runRegistered($outer, $op, ['path' => $path, 'query' => Arr::only($args, ['page', 'per_page'])]);
        abort_unless($result['status'] === 200, $result['status'] >= 400 ? $result['status'] : 502);

        return AgentClientWorkspaceReads::project($op, $result['body']);
    }

    public static function writeClientLicence(Request $outer, string $tool, array $args): array
    {
        $operation = AgentLicenceProviderTools::operations()[$tool] ?? abort(404);
        $token = AgentLicenceProviderTools::authorize($outer, $tool, $args);
        abort_unless(config('clients-api.provider_writes_enabled'), 409, 'Client API provider writes are disabled.');
        abort_unless(DB::transactionLevel() === 0, 503, 'A provider command requires a separately committed intent.');

        return self::runRegistered($outer, $operation, AgentLicenceProviderTools::arguments($operation, $args), function () use ($outer, $tool, $args, $token): void {
            $current = AgentLicenceProviderTools::authorize($outer, $tool, $args, DB::transactionLevel() > 0);
            abort_unless((string) $current->id === (string) $token->id, 403);
        });
    }

    public static function readCommercialDeliveryReceipt(Request $outer, array $args): array
    {
        return DB::transaction(function () use ($outer, $args): array {
            $receipt = AgentCommercialDeliveryReceipt::authorize($outer, $args);
            $result = self::runRegistered($outer, AgentCommercialDeliveryReceipt::operation(), ['path' => ['operation' => $receipt->id]]);
            abort_unless($result['status'] === 200, $result['status'] >= 400 ? $result['status'] : 502);

            return AgentCommercialDeliveryReceipt::project($receipt, $result['body'], $args, (int) $outer->user()->id);
        }, 3);
    }

    public static function readContractAttestationPreviewStatus(Request $outer, array $args): array
    {
        return DB::transaction(function () use ($outer, $args): array {
            $contract = AgentContractAttestationPreview::authorize($outer, $args);
            $type = $args['document_type'];
            $result = self::runRegistered($outer, AgentContractAttestationPreview::operation(), [
                'path' => ['contract' => $contract->id], 'query' => ['document_type' => $type],
            ]);

            return AgentContractAttestationPreview::project($contract, $type, $result);
        }, 3);
    }

    public static function readKnowledgeBookStackStatus(Request $outer, array $args): array
    {
        return DB::transaction(function () use ($outer, $args): array {
            $article = AgentKnowledgeBookStackStatus::authorize($outer, $args);
            $article->setRelation('bookStackSyncState', $article->bookStackSyncState()->lockForUpdate()->first());
            $result = self::runRegistered($outer, AgentKnowledgeBookStackStatus::operation(), ['path' => ['article' => $article->getRouteKey()]]);
            abort_unless($result['status'] === 200, $result['status'] >= 400 ? $result['status'] : 502);

            return AgentKnowledgeBookStackStatus::project($article, $result['body']);
        }, 3);
    }

    public static function prepareTicketReplyDraft(Request $outer, array $args): array
    {
        return DB::transaction(function () use ($outer, $args): array {
            $ticket = AgentTicketReplyDraft::authorize($outer, $args);
            $result = self::runRegistered($outer, AgentTicketReplyDraft::operation(), [
                'path' => ['ticket' => $ticket->getRouteKey(), 'relationship' => (int) $args['relationship_id']],
                'body' => Arr::only($args, ['mode', 'idempotency_key']),
            ]);

            if ($result['status'] !== 200) {
                throw new HttpResponseException(response()->json($result['body'], $result['status'] >= 400 ? $result['status'] : 502)
                    ->header('Cache-Control', 'no-store'));
            }

            return AgentTicketReplyDraft::project($result['body']);
        }, 3);
    }

    public static function updateTicketDetails(Request $outer, stdClass $principal, array $args): Ticket
    {
        $ticket = AgentTicketDetailUpdates::authorize($outer, $principal, AgentTicketDetailUpdates::UPDATE, (int) $args['client_id'], (int) $args['ticket_id']);
        $fields = Arr::only($args, ['subject', 'description']);
        abort_if($fields === [], 422, 'Provide a subject or description to edit.');
        abort_unless(hash_equals(AgentTicketCommands::revision($ticket), $args['expected_revision']), 409, 'The ticket changed. Read it again.');
        $result = self::runRegistered($outer, AgentTicketDetailUpdates::operation(), ['path' => ['ticket' => $ticket->getRouteKey()], 'body' => $fields]);
        if ($result['status'] !== 200) {
            throw new HttpResponseException(response()->json($result['body'], $result['status'] >= 400 ? $result['status'] : 502)
                ->header('Cache-Control', 'no-store'));
        }
        abort_unless((int) data_get($result, 'body.data.id') === (int) $ticket->id, 502);

        return AgentTicketTimeTools::ticket((int) $args['client_id'], (int) $args['ticket_id'], lock: true);
    }

    private static function runRegistered(Request $outer, array $fixed, array $args, ?\Closure $licenceAuthorize = null): array
    {
        $authorization = self::bearer($outer);
        $inner = self::request($outer, $fixed, $args, $authorization);
        $router = app(Router::class);
        $route = $router->getRoutes()->match($inner);
        abort_unless($route->getName() === $fixed['routeName'] && $route->getActionName() === $fixed['action']
            && '/'.$route->uri() === $fixed['path'] && $inner->getMethod() === $fixed['method']
            && in_array('auth:sanctum', $route->middleware(), true), 404);
        if ($fixed['readOnly'] ?? false) {
            abort_unless(AgentNativeOrganizationTools::isReadOnlyPost($fixed), 404);
            if ($fixed['routeName'] === 'api.v1.storage.policy.preview') {
                $defaults = $route->defaults;
                abort_unless(($defaults['storage_preview'] ?? null) === true && ($defaults['storage_preview_target'] ?? null) === 'policy'
                    && ($defaults['storage_operation'] ?? null) === 'preview' && ($defaults['storage_revision'] ?? null) === 'policy'
                    && ($defaults['storage_external'] ?? null) === false && ($defaults['storage_key_required'] ?? null) === false, 404);
            }
        }
        if ($licenceAuthorize) {
            abort_unless(($route->defaults['licence_action'] ?? null) === $fixed['kind'] && ! ($route->defaults['clients_portal'] ?? false), 404);
            $inner->attributes->set('direct_mcp_licence_authorize', $licenceAuthorize);
        }

        $tokenId = explode('|', substr($authorization, 7), 2)[0];

        return self::readResponse($outer, self::dispatch($inner, $router, $tokenId), $authorization, $fixed);
    }

    private static function bearer(Request $outer): ?string
    {
        $headers = $outer->headers->all('X-Nexum-Native-Bearer');
        $header = $headers[0] ?? null;

        return count($headers) === 1 && is_string($header) && preg_match('/\ABearer [1-9][0-9]{0,19}\|[A-Za-z0-9_.-]{16,240}\z/', $header)
            ? $header : null;
    }

    private static function request(Request $outer, array $operation, array $args, string $authorization): Request
    {
        $method = $operation['method'];
        $template = $operation['path'];
        abort_unless(in_array($method, ['GET', 'POST', 'PATCH', 'PUT', 'DELETE'], true)
            && preg_match('~\A/api/v1/(?:[A-Za-z0-9_-]+|\{[A-Za-z_][A-Za-z0-9_]*\})(?:/(?:[A-Za-z0-9_.-]+|\{[A-Za-z_][A-Za-z0-9_]*\}))*\z~', $template), 404);
        abort_if(array_diff(array_keys($args), ['path', 'query', 'body', 'headers']), 422);
        $parts = $args + ['path' => [], 'query' => [], 'headers' => []];
        $allowed = ['path' => [], 'query' => [], 'headers' => []];
        foreach (array_keys($allowed) as $in) {
            abort_unless(is_array($parts[$in]), 422);
        }
        foreach ($operation['parameters'] as $parameter) {
            $in = $parameter['in'] === 'header' ? 'headers' : $parameter['in'];
            $name = $parameter['name'];
            abort_unless(isset($allowed[$in]), 404);
            $allowed[$in][] = $name;
            abort_if($parameter['required'] && ! array_key_exists($name, $parts[$in]), 422);
        }
        foreach ($allowed as $in => $keys) {
            abort_unless(array_diff(array_keys($parts[$in]), $keys) === [], 422);
        }
        $path = preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', static function (array $match) use ($parts): string {
            $value = $parts['path'][$match[1]] ?? null;
            abort_unless((is_int($value) || is_string($value)) && preg_match('/\A[A-Za-z0-9_~-][A-Za-z0-9._~-]{0,239}\z/', (string) $value), 422);

            return rawurlencode((string) $value);
        }, $template);
        abort_if(preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path) || strlen($path) > 2048, 422);
        $query = http_build_query($parts['query'], '', '&', PHP_QUERY_RFC3986);
        abort_if(strlen($query) > self::MAX_QUERY, 413);

        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $authorization, 'REMOTE_ADDR' => $outer->server->get('REMOTE_ADDR')];
        foreach ($parts['headers'] as $name => $value) {
            abort_unless(in_array($name, ['If-Match', 'Idempotency-Key'], true) && is_string($value) && strlen($value) <= 1024
                && ! preg_match('/[\x00-\x1F\x7F]/', $value), 422);
            $server['HTTP_'.str_replace('-', '_', strtoupper($name))] = $value;
        }
        $content = null;
        if (array_key_exists('body', $args)) {
            abort_unless($method !== 'GET' && in_array('application/json', $operation['requestMedia'], true) && is_array($args['body']), 422);
            try {
                $content = json_encode($args['body'] === [] ? new stdClass : $args['body'], JSON_THROW_ON_ERROR, 64);
            } catch (JsonException) {
                abort(422, 'The native JSON body is invalid.');
            }
            abort_if(strlen($content) > self::MAX_BODY, 413);
            $server['CONTENT_TYPE'] = 'application/json';
            $server['CONTENT_LENGTH'] = (string) strlen($content);
        }

        return Request::create($outer->getSchemeAndHttpHost().$path.($query === '' ? '' : '?'.$query), $method, [], [], [], $server, $content);
    }

    private static function dispatch(Request $inner, Router $router, string $tokenId): Response
    {
        $app = app();
        $originalRequest = $app->make('request');
        $originalUserResolver = $originalRequest->getUserResolver();
        $originalRoute = $router->current();
        $originalRouterRequest = $router->getCurrentRequest();
        $originalAuth = $app->make('auth');
        $originalDriver = $app->resolved('auth.driver') ? $app->make('auth.driver') : null;
        $originalDefault = $originalAuth->getDefaultDriver();
        $originalStatefulGuards = config('sanctum.guard');
        $nativeKernel = clone $app->make(Kernel::class);
        $nativeAuth = clone $originalAuth;
        $nativeAuth->forgetGuards()->resolveUsersUsing(static fn ($guard = null) => $nativeAuth->guard($guard)->user());
        Auth::swap($nativeAuth);
        $app->forgetInstance('auth.driver');
        config(['sanctum.guard' => []]);

        try {
            $response = $nativeKernel->handle($inner);
            if ($response->isSuccessful()) {
                $authenticatedToken = $inner->user()?->currentAccessToken();
                abort_unless($authenticatedToken instanceof PersonalAccessToken && (string) $authenticatedToken->getKey() === $tokenId, 403);
            }

            return $response;
        } finally {
            Auth::swap($originalAuth);
            config(['auth.defaults.guard' => $originalDefault, 'sanctum.guard' => $originalStatefulGuards]);
            $app->forgetInstance('auth.driver');
            if ($originalDriver !== null) {
                $app->instance('auth.driver', $originalDriver);
            }
            $restoreRoute = function () use ($originalRoute, $originalRouterRequest): void {
                $this->current = $originalRoute;
                $this->currentRequest = $originalRouterRequest;
            };
            $restoreRoute->call($router);
            $app->forgetInstance(Route::class);
            if ($originalRoute !== null) {
                $app->instance(Route::class, $originalRoute);
            }
            $app->instance('request', $originalRequest);
            $originalRequest->setUserResolver($originalUserResolver);
            Facade::clearResolvedInstance('request');
        }
    }

    private static function readResponse(Request $outer, Response $response, string $authorization, array $operation): array
    {
        $status = $response->getStatusCode();
        $headers = [];
        if ($status >= 500) {
            return ['status' => $status, 'headers' => $headers, 'body' => ['message' => 'The native API could not complete the request.']];
        }
        $secret = explode('|', $authorization, 2)[1];
        foreach (['ETag', 'X-Operation-Receipt', 'X-Operation-Id'] as $name) {
            $value = $response->headers->get($name);
            if (is_string($value) && strlen($value) <= 160 && ! str_contains($value, $secret) && ! preg_match('/[\x00-\x1F\x7F]/', $value)) {
                $headers[$name] = $value;
            }
        }
        if ($location = $response->headers->get('Location')) {
            $relative = str_starts_with($location, $outer->getSchemeAndHttpHost().'/') ? substr($location, strlen($outer->getSchemeAndHttpHost())) : $location;
            if (preg_match('#\A/api/v1/[A-Za-z0-9_/.~-]+\z#D', $relative) && ! str_contains($relative, '..') && ! str_contains($relative, $secret)) {
                $headers['Location'] = $relative;
            }
        }

        if ($status === 204 || $status === 205) {
            return ['status' => $status, 'headers' => $headers, 'body' => null];
        }
        $content = $response instanceof StreamedResponse ? false : $response->getContent();
        $body = null;
        if (is_string($content) && strlen($content) <= self::MAX_RESPONSE && ! str_contains($content, $secret)) {
            try {
                $body = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                // Only reviewed JSON responses are part of this transport.
            }
        }
        if (! is_array($body)) {
            return ['status' => $status >= 400 ? $status : 502, 'headers' => [], 'body' => ['message' => 'The native API returned an unavailable response.']];
        }

        if ($status === 200 && AgentNativeOrganizationTools::isTicketContext($operation)) {
            $links = $body['data']['catalogs'] ?? null;
            $catalogs = \App\Modules\Ticket\Queries\TicketApiReferenceQuery::CATALOGS;
            $expected = array_combine($catalogs, array_map(static fn (string $catalog): string =>
                $outer->getSchemeAndHttpHost().'/api/v1/tickets/context/'.$catalog, $catalogs));
            if ($links !== $expected) {
                return ['status' => 502, 'headers' => [], 'body' => ['message' => 'The native Ticket catalog URLs are unavailable.']];
            }
        }

        if ($status === 422 && AgentNativeOrganizationTools::isBookStackCommand($operation) && is_array($body['data'] ?? null)) {
            return ['status' => $status, 'headers' => $headers, 'body' => Arr::only($body, ['data'])];
        }
        return ['status' => $status, 'headers' => $headers, 'body' => $status >= 400 ? Arr::only($body, ['message', 'errors', 'code']) : $body];
    }
}
