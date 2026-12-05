<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Modules\Clients\Actions\ExecuteClientCommand;
use App\Modules\Clients\Controllers\Api\V1\ClientController;
use App\Modules\Clients\Controllers\Api\V1\ClientOperationsController;
use App\Modules\Clients\Http\Middleware\ClientApiErrors;
use App\Modules\Clients\Support\ClientRevision;
use App\Modules\CustomField\Actions\SyncCustomFieldValues;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use stdClass;

final class AgentClientProfileTools
{
    public const PACKAGE = 'client_profile';

    private const PROFILE = 'nexum.clients.profile';

    private const UPDATE = 'nexum.clients.update_profile';

    private const SETTINGS = 'nexum.clients.settings';

    private const UPDATE_SETTINGS = 'nexum.clients.update_settings';

    private const SITES = 'nexum.sites.index';

    private const SITE_CONTEXT = 'nexum.sites.context';

    private const DELETE_SITE = 'nexum.sites.delete';

    private const PROFILE_FIELDS = ['id', 'name', 'client_number', 'org_no', 'website', 'billing_email', 'active', 'client_format_id'];

    private const SITE_FIELDS = ['id', 'client_id', 'name', 'address', 'co_address', 'zip', 'city', 'county', 'country', 'is_default'];

    private const CONTACT_FIELDS = ['name', 'website', 'billing_email'];

    public static function definitions(): array
    {
        $base = ['pack' => self::PACKAGE, 'principal_kinds' => ['employee']];
        $read = $base + ['permission' => 'client.view'];
        $settings = $base + ['permission' => 'client.manage_settings'];
        $client = ['client_id' => 'id'];
        $site = $client + ['site_id' => 'id'];
        $preconditions = ['expected_revision' => 'revision', 'idempotency_key' => 'uuid'];
        $details = ['website' => 'nullable_website?', 'billing_email' => 'nullable_billing_email?'];

        return [
            self::PROFILE => $read + ['description' => 'Read the granted customer’s local profile and revision. Customer and organization numbers are read-only.', 'fields' => $client],
            self::UPDATE => $base + ['permission' => 'client.update', 'write' => true,
                'description' => 'Update the supplied local profile fields on the granted customer. Supply the current profile revision and a UUID for safe retry.',
                'fields' => $client + $preconditions + ['name' => 'site_text?'] + $details],
            self::SETTINGS => $settings + ['description' => 'Read supported local settings and revision for the granted customer.', 'fields' => $client],
            self::UPDATE_SETTINGS => $settings + ['write' => true,
                'description' => 'Save the named customer’s local settings. Include the current name if you are only changing website, billing email or notes. Supply the current settings revision and a UUID.',
                'fields' => $client + $preconditions + ['name' => 'site_text', 'notes' => 'nullable_note?'] + $details],
            self::SITES => $read + ['description' => 'List sites for the granted customer. Search by name, address, ZIP, city or country and use next_after for more results.',
                'fields' => $client + ['q' => 'query?', 'after' => 'cursor?', 'limit' => 'limit?', 'direction' => 'direction?']],
            self::SITE_CONTEXT => $read + ['description' => 'Read the granted site’s address, current revision and default-site status for the customer.', 'fields' => $site],
            self::DELETE_SITE => $base + ['permission' => 'client.delete', 'write' => true, 'destructive' => true,
                'description' => 'Confirm deletion of a specifically granted non-default site. Nexum rejects sites with linked records or provider history. Supply its current revision and a UUID.',
                'fields' => $site + $preconditions + ['confirm_delete' => 'boolean']],
        ];
    }

    public static function nativeOperations(): array
    {
        $client = '/api/v1/clients/{client}';
        $site = '/api/v1/client-sites';
        $mapping = [
            self::PROFILE => [['GET'], $client, 'Scoped contact and identifying metadata with native revision; omits notes, risk and custom fields.'],
            self::UPDATE => [['PATCH', 'PUT'], $client, 'Native customer update of only name, website and billing email with a durable local command receipt.'],
            self::SETTINGS => [['GET'], $client.'/settings', 'Local settings, revision and provider configuration status; excludes external identifiers and custom fields.'],
            self::UPDATE_SETTINGS => [['PATCH'], $client.'/settings', 'Native local settings update with revision and receipt; excludes provider, numbering and custom field edits.'],
            self::SITES => [['GET'], $site, 'Single-customer site listing with bounded keyset pagination and no custom fields.'],
            self::SITE_CONTEXT => [['GET'], $site.'/{site}/context', 'Scoped site context with current native revision and default site; excludes custom fields.'],
            self::DELETE_SITE => [['DELETE'], $site.'/{site}', 'Exact customer/site capability with explicit confirmation, revision and native blockers; protects default sites.'],
        ];

        return array_map(static fn (array $entry): array => array_map(static fn (string $method): array => [
            'method' => $method, 'path' => $entry[1], 'parity' => ['status' => 'partial', 'evidence' => $entry[2]],
        ], $entry[0]), $mapping);
    }

    public static function requiresSiteGrant(string $tool): bool
    {
        return $tool === self::DELETE_SITE;
    }

    public static function visible(stdClass $principal, string $tool): bool
    {
        return ! self::requiresSiteGrant($tool) || AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('object_id', '>', 0)->exists();
    }

    public static function read(Request $request, stdClass $principal, string $tool, array $args): array
    {
        self::authorize($request, $principal, $tool, $args);
        $client = Client::query()->findOrFail($args['client_id']);

        return match ($tool) {
            self::PROFILE => self::profile($client),
            self::SETTINGS => self::settings($request, $client),
            self::SITES => AgentRecordPage::read($client->sites()->getQuery(), ['name', 'address', 'zip', 'city', 'country'], $args,
                self::site(...)),
            self::SITE_CONTEXT => self::siteContext($client, (int) $args['site_id']),
        };
    }

    public static function execute(Request $request, string $tool, array $args, string $correlation, ?string $taskReference): array
    {
        self::authorize($request, app(AgentAccessIdentity::class)->require($request), $tool, $args);
        abort_unless(Schema::hasTable('client_api_mutex'), 503, 'Apply the Client command migration before using this tool.');

        return DB::transaction(function () use ($request, $tool, $args, $correlation, $taskReference): array {
            DB::table('client_api_mutex')->where('id', 1)->lockForUpdate()->firstOrFail();
            $principal = app(AgentAccessIdentity::class)->require($request, true);
            self::authorize($request, $principal, $tool, $args);
            $client = Client::query()->whereKey($args['client_id'])->lockForUpdate()->firstOrFail();
            $result = match ($tool) {
                self::UPDATE => self::updateProfile($request, $principal, $client, $args),
                self::UPDATE_SETTINGS => self::updateSettings($request, $principal, $client, $args),
                self::DELETE_SITE => self::deleteSite($request, $principal, $client, $args),
            };
            DB::afterCommit(fn () => Log::info('agent_access.client_profile', ['principal' => $principal->id, 'user_id' => $principal->user_id,
                'tool' => $tool, 'client_id' => $client->id, 'site_id' => $args['site_id'] ?? null, 'operation_id' => $result['operation_id'],
                'replayed' => $result['replayed'], 'correlation_id' => $correlation, 'task_reference' => $taskReference]));

            return $result;
        }, 3);
    }

    private static function authorize(Request $request, stdClass $principal, string $tool, array $args): void
    {
        abort_unless($principal->kind === 'employee', 403);
        app(DomainApiAuthorization::class)->authorize($request, self::definitions()[$tool]['permission']);
        $allowed = AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('client_id', (int) $args['client_id'])
            ->when($tool === self::DELETE_SITE, fn ($grants) => $grants->where('object_id', (int) $args['site_id']),
                fn ($grants) => $grants->whereIn('object_id', [0, (int) ($args['site_id'] ?? 0)]));
        abort_unless($allowed->exists(), 403);
    }

    private static function profile(Client $client): array
    {
        return $client->only(self::PROFILE_FIELDS) + ['revision' => ClientRevision::of($client)];
    }

    private static function settings(Request $request, Client $client): array
    {
        $result = app(ClientOperationsController::class)->settings($request, $client)->getData(true)['data'];

        return Arr::only($result['client'], [...self::PROFILE_FIELDS, 'notes']) + ['revision' => $result['revision'],
            'rmm_configured' => $result['rmm']['configured']];
    }

    private static function siteContext(Client $client, int $id): array
    {
        $site = $client->sites()->findOrFail($id);

        return self::site($site) + ['revision' => ClientRevision::of($site),
            'default_site_id' => $client->sites()->where('is_default', true)->value('id')];
    }

    private static function site(ClientSite $site): array
    {
        return ['is_default' => (bool) $site->is_default] + $site->only(self::SITE_FIELDS);
    }

    private static function updateProfile(Request $request, stdClass $principal, Client $client, array $args): array
    {
        $changes = Arr::only($args, self::CONTACT_FIELDS);
        abort_if($changes === [], 422, 'Supply at least one profile field.');
        $native = self::nativeRequest($request, $principal, $client, $args, 'PATCH', '/api/v1/clients/'.$client->id, 'clients.update', $changes);

        return app(ClientApiErrors::class)->handle($native, fn () => app(ExecuteClientCommand::class)->handle($native,
            fn () => null, function () use ($native, $client): array {
                app(ClientController::class)->update($native, $client, app(SyncCustomFieldValues::class));

                return ['data' => self::profile($client->fresh())];
            }));
    }

    private static function updateSettings(Request $request, stdClass $principal, Client $client, array $args): array
    {
        $changes = Arr::only($args, [...self::CONTACT_FIELDS, 'notes']);
        $native = self::nativeRequest($request, $principal, $client, $args, 'PATCH', '/api/v1/clients/'.$client->id.'/settings', 'clients.settings.update', $changes);
        $result = app(ClientApiErrors::class)->handle($native, fn () => app(ClientOperationsController::class)->updateSettings($native, $client))->getData(true);

        return Arr::only($result, ['operation_id', 'replayed']) + ['data' => Arr::only($result['data'], [...self::PROFILE_FIELDS, 'notes', 'revision'])];
    }

    private static function deleteSite(Request $request, stdClass $principal, Client $client, array $args): array
    {
        abort_unless($args['confirm_delete'] === true, 422, 'Deletion requires explicit confirmation.');
        $id = (int) $args['site_id'];
        $site = ClientSite::query()->whereKey($id)->lockForUpdate()->first();
        abort_if($site && (int) $site->client_id !== $client->id, 404);
        abort_if($site?->is_default, 409, 'Select a different default site before deleting this site.');
        $native = self::nativeRequest($request, $principal, $client, $args, 'DELETE', '/api/v1/client-sites/'.$id, 'client-sites.destroy');

        // The native command replays its scoped receipt even after the Site no longer exists.
        return app(ClientApiErrors::class)->handle($native, fn () => app(ClientOperationsController::class)->deleteSite($native))->getData(true);
    }

    private static function nativeRequest(Request $original, stdClass $principal, Client $client, array $args, string $method, string $path, string $name, array $body = []): Request
    {
        $route = Route::getRoutes()->getByName('api.v1.'.$name);
        abort_unless($route, 503);
        $route = clone $route;
        $request = Request::create($path, $method, $body, server: ['HTTP_ACCEPT' => 'application/json']);
        $request->setUserResolver(fn () => $original->user());
        $route->bind($request);
        $route->setParameter('client', $client);
        $request->setRouteResolver(static fn () => $route);
        $request->headers->set('If-Match', $args['expected_revision']);
        $key = hash('sha256', implode(':', [$principal->id, $client->id, $args['site_id'] ?? 0, strtolower($args['idempotency_key'])]));
        $request->headers->set('Idempotency-Key', 'mcp:'.$key);

        return $request;
    }
}
