<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Modules\Commercial\Support\CommercialRevision;
use App\Modules\Contact\Actions\StoreContact;
use App\Modules\Contact\Controllers\Api\V1\ContactController;
use App\Modules\Contact\Controllers\Api\V1\ContactWorkspaceController;
use App\Modules\Contact\Models\Contact;
use App\Modules\Contact\Queries\ContactApiQuery;
use App\Modules\Contact\Queries\ContactIdentityMatches;
use App\Modules\Contact\Queries\ContactsForClient;
use App\Modules\Contact\Resources\Api\V1\ContactResource;
use App\Modules\Contact\Support\ContactApiInput;
use App\Modules\Contact\Support\ContactApiState;
use App\Modules\Contact\Support\ContactSettings;
use App\Modules\CustomerPortal\Models\CustomerPortalAccount;
use App\Modules\CustomerPortal\Models\CustomerPortalInvitation;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;

final class AgentContacts
{
    public const PACKAGE = 'client_contacts';

    private const SEARCH = 'nexum.contacts.search';

    private const PROFILE = 'nexum.contacts.profile';

    private const CONTEXT = 'nexum.contacts.form_context';

    private const LOOKUP = 'nexum.contacts.lookup';

    private const DUPLICATES = 'nexum.contacts.duplicate_matches';

    private const STATISTICS = 'nexum.contacts.statistics';

    public const PREVIEW = 'nexum.contacts.preview_create';

    private const CREATE = 'nexum.contacts.create';

    private const UPDATE = 'nexum.contacts.update';

    private const FORM_FIELDS = ['display_name', 'organization_name', 'job_title', 'preferred_language', 'email', 'phone',
        'address', 'co_address', 'zip', 'city', 'county', 'country'];

    private const SUMMARY = ['id', 'display_name', 'organization_name', 'job_title', 'type', 'status'];

    private const PROFILE_FIELDS = [...self::SUMMARY, 'primary_email', 'primary_phone', 'preferred_language', 'do_not_call', 'do_not_email'];

    public static function reads(): array
    {
        $base = ['permission' => 'contact.view', 'pack' => self::PACKAGE, 'principal_kinds' => ['employee']];
        $client = ['client_id' => 'id'];
        $site = $client + ['site_id' => 'id?'];
        $page = ['page' => 'id?', 'per_page' => 'limit?'];
        $search = ['q' => 'query?', 'email' => 'nullable_billing_email?', 'phone' => 'contact_phone?', 'status' => 'contact_status?'];

        return [
            self::SEARCH => $base + ['description' => 'Search contacts canonically associated with this customer or one of its own sites.', 'fields' => $site + $search + $page],
            self::PROFILE => $base + ['description' => 'Read a granted contact’s profile, customer-specific relations and revision for profile edits.',
                'fields' => $client + ['contact_id' => 'id']],
            self::CONTEXT => $base + ['description' => 'Read native Contact defaults and current customer or site details for creating a contact.', 'fields' => $site],
            self::LOOKUP => $base + ['description' => 'Find the granted customer, its sites or job titles used by the customer’s contacts.',
                'fields' => $client + ['kind' => 'contact_lookup', 'q' => 'query?', 'after' => 'cursor?', 'limit' => 'limit?']],
            self::DUPLICATES => $base + ['description' => 'Find exact normalized email or phone matches within the granted customer. Use an in-scope contact ID to exclude it.',
                'fields' => $client + ['email' => 'nullable_billing_email?', 'phone' => 'contact_phone?', 'exclude_contact_id' => 'id?']],
            self::STATISTICS => $base + ['description' => 'Read native contact counts for the granted customer or one of its sites.', 'fields' => $site],
            self::PREVIEW => ['permission' => 'contact.create', 'pack' => self::PACKAGE, 'principal_kinds' => ['employee'],
                'description' => 'Preview a new contact on the granted customer. Review the proposed profile and use the returned revision to create it. Existing canonical identities need separate review.',
                'fields' => $client + self::createFields()],
        ];
    }

    public static function commands(): array
    {
        $base = ['pack' => self::PACKAGE, 'principal_kinds' => ['employee']];

        return [
            self::CREATE => $base + ['permission' => 'contact.create',
                'description' => 'Create the reviewed new contact on the granted customer using the same preview fields and revision. Keep the UUID for retries and receipt lookup.',
                'fields' => self::createFields() + ['expected_revision' => 'revision']],
            self::UPDATE => $base + ['permission' => 'contact.update',
                'description' => 'Update the supplied profile details on one granted contact belonging exclusively to the customer. Use its current profile revision. The existing relationship and site stay attached.',
                'fields' => ['contact_id' => 'id', 'expected_revision' => 'revision'] + self::formFields()],
        ];
    }

    private static function formFields(): array
    {
        return ['display_name' => 'site_text?', 'organization_name' => 'site_text?', 'job_title' => 'site_text?',
            'preferred_language' => 'contact_language?', 'email' => 'nullable_billing_email?', 'phone' => 'contact_phone?',
            'address' => 'site_text?', 'co_address' => 'site_text?', 'zip' => 'postcode?', 'city' => 'locality?', 'county' => 'locality?', 'country' => 'locality?'];
    }

    private static function createFields(): array
    {
        return ['display_name' => 'site_text', 'site_id' => 'id?', 'type' => 'contact_type?', 'relation_type' => 'contact_relation?'] + self::formFields();
    }

    public static function nativeOperations(): array
    {
        $path = '/api/v1/contacts';
        $mapping = [
            self::SEARCH => [['GET'], $path, 'Native filters and pagination constrained to canonical customer relations.'],
            self::PROFILE => [['GET'], $path.'/{contact}', 'Shows profile and relation data for the selected customer, with a scoped revision.'],
            self::CONTEXT => [['GET'], $path.'/context', 'Customer-scoped creation context with native defaults; omits provider capabilities.'],
            self::LOOKUP => [['GET'], $path.'/lookups/{kind}', 'Client and site choices and job titles restricted to the granted customer.'],
            self::DUPLICATES => [['GET'], $path.'/duplicates', 'Matches exact normalized identifiers using the native query; only customer matches affect the result.'],
            self::STATISTICS => [['GET'], $path.'/statistics', 'Native profile counters with a mandatory customer filter and optional matching site.'],
            self::PREVIEW => [['POST'], $path.'/preview', 'Native rollback preview of a new local contact, with duplicate protection and review revision.'],
            self::CREATE => [['POST'], $path, 'Creates a new contact under one customer with native validation and a durable MCP receipt. Canonical upsert and invitations require their own workflow.'],
            self::UPDATE => [['PATCH', 'PUT'], $path.'/{contact}', 'Updates an exclusive local contact under its current revision, preserving existing customer and site associations.'],
        ];

        return array_map(static fn (array $entry): array => array_map(static fn (string $method): array => ['method' => $method, 'path' => $entry[1],
            'parity' => ['status' => 'partial', 'evidence' => $entry[2]]], $entry[0]), $mapping);
    }

    public static function handlesWrite(string $tool): bool
    {
        return in_array($tool, [self::PREVIEW, self::CREATE, self::UPDATE], true);
    }

    public static function read(Request $request, stdClass $principal, string $tool, array $args): array
    {
        $client = self::authorize($request, $principal, $tool, $args);
        $site = isset($args['site_id']) ? $client->sites()->findOrFail($args['site_id']) : null;
        $query = ['client_id' => $client->id] + ($site ? ['site_id' => $site->id] : []);

        return match ($tool) {
            self::SEARCH => self::search($request, $args, $query),
            self::PROFILE => ['data' => self::profile($request, $client, self::contact($client->id, (int) $args['contact_id']))],
            self::CONTEXT => self::context($request, $query),
            self::LOOKUP => self::lookup($client, $args),
            self::DUPLICATES => self::duplicates($client, $args),
            self::STATISTICS => app(ContactWorkspaceController::class)->statistics(self::native($request, '/api/v1/contacts/statistics', 'GET', $query),
                app(ContactApiQuery::class))->getData(true),
        };
    }

    public static function dispatch(Request $request, string $tool, array $args, string $correlation, ?string $taskReference): array
    {
        self::authorize($request, app(AgentAccessIdentity::class)->require($request), $tool, $args);
        abort_unless(Schema::hasTable('contact_api_mutex'), 503, 'Apply the Contact command migration before using this tool.');

        return DB::transaction(function () use ($request, $tool, $args, $correlation, $taskReference): array {
            DB::table('contact_api_mutex')->where('id', 1)->lockForUpdate()->firstOrFail();
            $principal = app(AgentAccessIdentity::class)->require($request, true);
            $client = self::authorize($request, $principal, $tool, $args);
            if ($tool === self::PREVIEW) {
                $native = self::createRequest($request, $client, $args, preview: true);
                $revision = ContactApiState::revision(true);
                self::requireNewIdentity($native);
                $response = app(ContactController::class)->preview($native, app(StoreContact::class))->getData(true);

                return ['dry_run' => true, 'data' => Arr::only($response['data'], array_diff(self::PROFILE_FIELDS, ['id'])),
                    'revision' => trim(ContactApiState::previewTag($native, $revision), '"')];
            }

            return AgentBusinessCommands::execute($request, $principal, $tool, $args, $correlation, $taskReference);
        }, 3);
    }

    public static function execute(string $tool, array $args, Request $request, stdClass $principal): Contact
    {
        $client = self::authorize($request, $principal, $tool, $args);
        $revision = ContactApiState::revision(true);
        if ($tool === self::CREATE) {
            $native = self::createRequest($request, $client, $args, preview: false);
            abort_unless(hash_equals(trim(ContactApiState::previewTag($native, $revision), '"'), $args['expected_revision']), 412,
                'Contact state or input changed; preview the contact again.');
            self::requireNewIdentity($native);
            $data = ContactApiInput::payload($native) + ['created_from' => 'agent_access'];
            $contact = app(StoreContact::class)->handle($data);

            return self::contact($client->id, $contact->id);
        }
        $contact = self::contact($client->id, (int) $args['contact_id'], lock: true);
        self::requireExclusive($client, $contact);
        abort_unless(hash_equals(self::revision($contact), $args['expected_revision']), 412, 'Contact state changed; read the profile again.');
        $fields = Arr::only($args, self::FORM_FIELDS);
        abort_if($fields === [], 422, 'Specify at least one profile field.');
        $native = self::native($request, '/api/v1/contacts/'.$contact->id, 'PATCH', $fields);

        return app(StoreContact::class)->handle(ContactApiInput::payload($native, $contact));
    }

    public static function receiptScope(Request $request, stdClass $principal, string $tool, string $operation, int $client, int $contact): void
    {
        $args = ['client_id' => $client];
        if ($operation === self::UPDATE) {
            $args['contact_id'] = $contact;
        }
        $owner = self::authorize($request, $principal, $tool, $args, $operation);
        $record = self::contact($client, $contact);
        if ($operation === self::UPDATE) {
            self::requireExclusive($owner, $record);
        }
    }

    public static function contact(int $client, int $id, bool $lock = false): Contact
    {
        $record = Client::query()->findOrFail($client);

        return app(ContactsForClient::class)->query($record)->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($id);
    }

    private static function authorize(Request $request, stdClass $principal, string $tool, array $args, ?string $operation = null): Client
    {
        abort_unless($principal->kind === 'employee', 403);
        $permissions = app(DomainApiAuthorization::class);
        $permissions->authorize($request, 'client.view');
        $name = $operation ?? $tool;
        $definition = (self::reads() + self::commands())[$name];
        $permissions->authorize($request, $definition['permission']);
        if (in_array($name, [self::PREVIEW, self::CREATE], true)) {
            $permissions->authorize($request, 'contact.update');
        }
        abort_unless(AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('client_id', (int) $args['client_id'])
            ->where('object_id', (int) ($args['contact_id'] ?? 0))->exists(), 403);

        return Client::query()->findOrFail($args['client_id']);
    }

    private static function search(Request $request, array $args, array $context): array
    {
        $native = self::native($request, '/api/v1/contacts', 'GET', $context + Arr::only($args, ['q', 'email', 'phone', 'status', 'page', 'per_page']));
        $page = app(ContactApiQuery::class)->handle($native)->paginate((int) ($args['per_page'] ?? 25), ['*'], 'page', (int) ($args['page'] ?? 1));

        return ['data' => $page->getCollection()->map(static fn (Contact $contact) => $contact->only(self::SUMMARY))->all(),
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()];
    }

    private static function context(Request $request, array $context): array
    {
        $native = self::native($request, '/api/v1/contacts/context', 'GET', $context);
        $result = app(ContactWorkspaceController::class)->context($native, app(ContactSettings::class))->getData(true)['data'];
        $data = Arr::only($result, ['client', 'site', 'contact_types', 'statuses', 'relation_types']);
        $data['defaults'] = Arr::except($result['defaults'], ['send_portal_invitation_by_default']);

        return ['data' => $data];
    }

    private static function lookup(Client $client, array $args): array
    {
        if ($args['kind'] === 'titles') {
            $query = app(ContactsForClient::class)->query($client)->whereNotNull('job_title')->where('job_title', '!=', '');
            $q = trim($args['q'] ?? '');
            $titles = $query->when($q !== '', fn ($query) => $query->where('job_title', 'like', '%'.$q.'%'))->distinct()->orderBy('job_title')
                ->limit(min((int) ($args['limit'] ?? 20), 20))->pluck('job_title');

            return ['items' => $titles->all(), 'next_after' => null];
        }
        $query = $args['kind'] === 'clients' ? Client::query()->whereKey($client->id) : $client->sites()->getQuery();

        return AgentRecordPage::read($query, ['name'], $args, static fn ($row) => $row->only(['id', 'name']));
    }

    private static function duplicates(Client $client, array $args): array
    {
        if (isset($args['exclude_contact_id'])) {
            self::contact($client->id, (int) $args['exclude_contact_id']);
        }
        $matches = app(ContactIdentityMatches::class)->handle($args['email'] ?? null, $args['phone'] ?? null, $args['exclude_contact_id'] ?? null);
        $allowed = app(ContactsForClient::class)->query($client)->whereKey($matches->pluck('id'))->pluck('id')->flip();
        $hits = $matches->filter(fn (Contact $contact) => $allowed->has($contact->id))->values();

        return ['data' => $hits->take(25)->map(static fn (Contact $contact) => $contact->only(self::SUMMARY))->all(), 'ambiguous' => $hits->count() > 1];
    }

    private static function profile(Request $request, Client $client, Contact $contact): array
    {
        $profile = (new ContactResource($contact->load(['emails', 'phones', 'relations.related'])))->resolve($request);
        $relations = $contact->relations->filter(fn ($relation) => $relation->related instanceof Client && $relation->related->id === $client->id
            || $relation->related instanceof ClientSite && (int) $relation->related->client_id === $client->id)->map(static fn ($relation) => [
                'site_id' => $relation->related instanceof ClientSite ? $relation->related->id : null, 'relation_type' => $relation->relation_type,
                'is_primary' => (bool) $relation->is_primary])->values()->all();

        return Arr::only($profile, self::PROFILE_FIELDS) + ['client_id' => $client->id, 'relations' => $relations, 'revision' => self::revision($contact)];
    }

    private static function revision(Contact $contact): string
    {
        $snapshot = [$contact->getRawOriginal()];
        foreach (['emails', 'phones', 'addresses', 'relations', 'clientUsers'] as $relation) {
            $snapshot[] = $contact->{$relation}()->orderBy('id')->get()->map->getRawOriginal()->all();
        }

        return hash('sha256', json_encode(CommercialRevision::stable($snapshot), JSON_THROW_ON_ERROR));
    }

    private static function requireExclusive(Client $client, Contact $contact): void
    {
        $contact->load(['relations.related', 'clientUsers.site']);
        $owns = static fn ($owner): bool => $owner instanceof Client && (int) $owner->id === $client->id
            || $owner instanceof ClientSite && (int) $owner->client_id === $client->id;
        abort_unless($contact->relations->every(fn ($relation) => $owns($relation->related))
            && $contact->clientUsers->where('active', true)->every(fn ($bridge) => $owns($bridge->site))
            && ! $contact->externalRefs()->lockForUpdate()->first() && ! $contact->user()->exists()
            && ! CustomerPortalAccount::where('contact_id', $contact->id)->exists()
            && ! CustomerPortalInvitation::where('contact_id', $contact->id)->exists(), 409,
            'This profile requires its owning workflow before changes can be made.');
    }

    private static function createRequest(Request $request, Client $client, array $args, bool $preview): Request
    {
        if (isset($args['site_id'])) {
            $client->sites()->findOrFail($args['site_id']);
        }
        $path = '/api/v1/contacts'.($preview ? '/preview' : '');

        return self::native($request, $path, 'POST', ['client_id' => $client->id] + Arr::only($args, [...self::FORM_FIELDS, 'site_id', 'type', 'relation_type']));
    }

    private static function requireNewIdentity(Request $request): void
    {
        $matches = app(ContactIdentityMatches::class)->handle($request->input('email'), $request->input('phone'));
        abort_unless($matches->isEmpty(), 409, 'The proposed contact identity requires review before creation.');
    }

    private static function native(Request $request, string $path, string $method, array $data): Request
    {
        $native = Request::create($path, $method, $data, server: ['HTTP_ACCEPT' => 'application/json']);
        $native->setUserResolver($request->getUserResolver());

        return $native;
    }
}
