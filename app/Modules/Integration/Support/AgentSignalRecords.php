<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Modules\Contact\Models\Contact;
use App\Modules\Contact\Queries\ContactsForClient;
use App\Modules\Signal\Models\Signal;
use App\Modules\Signal\Models\SignalRuleExecution;
use App\Modules\Signal\Queries\RelatedSignals;
use App\Modules\Signal\Resources\Api\V1\SignalApiView;
use App\Modules\Ticket\Models\Ticket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use stdClass;

final class AgentSignalRecords
{
    public const LIST = 'nexum.signals.list';

    public const GET = 'nexum.signals.get';

    public const RELATED = 'nexum.signals.for_client';

    public const EXECUTIONS = 'nexum.signals.executions';

    public const EXECUTION = 'nexum.signals.execution';
    public const CONTACT_PACKAGE = 'contact_signal_reads';
    public const CONTACT_SIGNALS = 'nexum.contacts.signals';
    public const RELATED_CONTACT = 'nexum.signals.for_contact';

    private const SIGNAL_FIELDS = ['id', 'client_id', 'source_domain', 'signal_type', 'severity', 'confidence', 'status', 'occurred_at', 'created_at'];

    private const EXECUTION_FIELDS = ['id', 'signal_id', 'attempt', 'status', 'executed_at'];

    public static function definitions(): array
    {
        $base = ['pack' => 'signals', 'permission' => 'signal.view', 'principal_kinds' => ['employee']];
        $client = ['client_id' => 'id'];
        $signal = $client + ['signal_id' => 'id'];
        $page = ['after' => 'cursor?', 'limit' => 'limit?', 'direction' => 'direction?'];

        return [
            self::LIST => $base + ['fields' => $client + $page + ['q' => 'query?'],
                'description' => 'List verified customer Signal metadata by ID. Search by type or source domain. Use next_after with the same filters.'],
            self::GET => $base + ['fields' => $signal,
                'description' => 'Read type, severity and status on one granted Signal with verified customer provenance.'],
            self::RELATED => $base + ['fields' => $client + $page,
                'description' => 'List verified Signals belonging to the granted customer. Requires native Client view and an independent customer lookup grant.'],
            self::EXECUTIONS => $base + ['fields' => $signal + $page,
                'description' => 'List execution attempt metadata for a granted Signal. Each result requires an independent execution grant.'],
            self::EXECUTION => $base + ['fields' => $signal + ['signal_execution_id' => 'id'],
                'description' => 'Read the stored status and time of one granted execution attempt under its granted parent Signal.'],
        ] + self::contactDefinitions();
    }

    public static function contactDefinitions(): array
    {
        $base = ['pack' => self::CONTACT_PACKAGE, 'principal_kinds' => ['employee'], 'nativeAuthorization' => true];
        $contact = ['client_id' => 'id', 'contact_id' => 'id'];

        return [
            self::CONTACT_SIGNALS => $base + ['permission' => 'contact.view', 'nativeAbilities' => ['contacts.read'], 'fields' => $contact,
                'description' => 'Read up to 10 recent Signal references on the granted contact. Requires a Nexum API token with contacts.read.'],
            self::RELATED_CONTACT => $base + ['permission' => 'signal.view', 'additionalPermissions' => ['contact.view'],
                'nativeAbilities' => ['signals.read'], 'fields' => $contact + ['per_page' => 'limit?'],
                'description' => 'Read recent Signal metadata related to the granted contact. Requires contact.view and a Nexum API token with signals.read.'],
        ];
    }

    public static function contactGrants(stdClass $principal, string $tool): \Illuminate\Database\Query\Builder
    {
        return AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('object_id', '>', 0);
    }

    public static function nativeOperations(): array
    {
        $root = '/api/v1/signals';
        $signal = $root.'/{signal}';
        $routes = [
            self::LIST => [$root, 'Verified customer-owned metadata and cursor pagination. Source objects must be eligible for the caller.'],
            self::GET => [$signal, 'A granted current-customer Signal with verified sources and subjects. Excludes raw summaries, payloads and contact identities.'],
            self::RELATED => [$root.'/related/clients/{client}', 'Native Client view with an independent Client grant. Requires a matching persisted Signal customer.'],
            self::EXECUTIONS => [$signal.'/executions', 'Lists independently granted execution attempts of one granted Signal, without rule or action material.'],
            self::EXECUTION => [$signal.'/executions/{execution}', 'Exact parent ownership and separate execution grant. Returns attempt status and dates without action results.'],
            self::CONTACT_SIGNALS => ['/api/v1/contacts/{contact}/signals', 'Uses the native Contact relation and ordering with contacts.read. Returns the safe reference fields for up to 10 proven customer-owned Signals.'],
            self::RELATED_CONTACT => [$root.'/related/contacts/{contact}', 'Uses the native Signal relation and bounded newest-first listing with signals.read and both original permissions. Returns only proven customer-owned metadata.'],
        ];

        return array_map(static fn (array $route): array => ['method' => 'GET', 'path' => $route[0],
            'parity' => ['status' => 'partial', 'evidence' => $route[1]]], $routes);
    }

    public static function read(string $tool, array $args, Request $request, stdClass $principal): array
    {
        $client = Client::query()->findOrFail($args['client_id']);
        if ($definition = self::contactDefinitions()[$tool] ?? null) {
            return self::contactSignals($tool, $args, $request, $principal, $client, $definition);
        }
        if ($tool === self::RELATED) {
            abort_unless(app(DomainApiAuthorization::class)->permits($request, 'client.view')
                && AgentAccessIdentity::allows($principal, 'nexum.clients.get', $client->id, null), 403);
        }
        $signals = self::visibleSignals($client, $request, $principal);
        $signalView = static fn (Signal $signal): array => $signal->only(self::SIGNAL_FIELDS);
        if ($tool === self::LIST || $tool === self::RELATED) {
            return AgentRecordPage::read($signals, ['signal_type', 'source_domain'], $args, $signalView);
        }
        $signal = $signals->findOrFail($args['signal_id']);
        if ($tool === self::GET) {
            return $signalView($signal);
        }

        abort_unless(AgentAccessIdentity::allows($principal, self::GET, $client->id, $signal->id), 403);
        $executions = self::granted($signal->executions()->getQuery(), $client->id, self::EXECUTION, $principal)
            ->where(fn (Builder $attempt) => $attempt->whereNull('retry_of_execution_id')
                ->orWhereHas('retryOf', fn (Builder $retry) => $retry->where('signal_id', $signal->id)));
        $executionView = static fn (SignalRuleExecution $attempt): array => $attempt->only(self::EXECUTION_FIELDS);

        return $tool === self::EXECUTIONS ? AgentRecordPage::read($executions, [], $args, $executionView)
            : $executionView($executions->findOrFail($args['signal_execution_id']));
    }

    public static function scope(string $field, int $client, int $id): Signal|SignalRuleExecution
    {
        return $field === 'signal_id' ? Signal::query()->where('client_id', $client)->findOrFail($id)
            : SignalRuleExecution::query()->whereHas('signal', fn (Builder $signal) => $signal->where('client_id', $client))->findOrFail($id);
    }

    private static function contactSignals(string $tool, array $args, Request $request, stdClass $principal, Client $client, array $definition): array
    {
        abort_unless(AgentNativeOrganizationExecutor::canInvoke($request, $principal, $definition)
            && self::contactGrants($principal, $tool)->where('client_id', $client->id)->where('object_id', $args['contact_id'])->exists(), 403);
        $contact = AgentContacts::contact($client->id, $args['contact_id'], lock: true);
        $signals = self::visibleSignals($client, $request, $principal, $contact);
        $fields = ['id', 'client_id', 'contact_id', 'source_domain', 'signal_type', 'severity', 'confidence', 'occurred_at'];
        if ($tool === self::RELATED_CONTACT) {
            array_push($fields, 'status', 'created_at');
        }
        $limit = $tool === self::CONTACT_SIGNALS ? 10 : ($args['per_page'] ?? 50);

        return ['data' => app(RelatedSignals::class)->contactQuery($contact, $signals)->limit($limit)->get($fields)
            ->map(static fn (Signal $signal): array => SignalApiView::safe($signal->only($fields)))->all()];
    }

    private static function visibleSignals(Client $client, Request $request, stdClass $principal, ?Contact $target = null): Builder
    {
        $contacts = app(ContactsForClient::class)->query($client)->select('contacts.id');
        $tickets = Ticket::query()->where('client_id', $client->id)->whereNull('metadata->transfer_message_cutoff')
            ->whereHas('workContext', fn (Builder $context) => $context->where('type', 'client')->where('client_id', $client->id))->select('tickets.id');
        $contacts = $target ? $contacts->whereKey($target->id)
            : self::visibleReferences($contacts, $client->id, 'contact.view', 'nexum.contacts.get', $request, $principal);
        $tickets = self::visibleReferences($tickets, $client->id, 'ticket.view', 'nexum.tickets.get', $request, $principal);
        $clientType = $client->getMorphClass();
        $contactType = (new Contact)->getMorphClass();
        $ticketType = (new Ticket)->getMorphClass();

        return Signal::query()->where('client_id', $client->id)
            ->where(fn (Builder $signal) => $signal->whereNull('contact_id')->orWhereIn('contact_id', clone $contacts))
            ->where(fn (Builder $signal) => $signal
                ->where(fn (Builder $empty) => $empty->whereNull('source_type')->whereNull('source_id'))
                ->orWhere(fn (Builder $owner) => $owner->where('source_type', $clientType)->where('source_id', $client->id))
                ->orWhere(fn (Builder $ticket) => $ticket->where('source_type', $ticketType)->whereIn('source_id', clone $tickets))
                ->orWhere(fn (Builder $contact) => $contact->where('source_type', $contactType)->whereIn('source_id', clone $contacts)
                    ->where(fn (Builder $consistent) => $consistent->whereNull('contact_id')->orWhereColumn('contact_id', 'source_id'))))
            ->where(fn (Builder $signal) => $signal
                ->where(fn (Builder $empty) => $empty->whereNull('subject_type')->whereNull('subject_id'))
                ->orWhere(fn (Builder $owner) => $owner->where('subject_type', $clientType)->where('subject_id', $client->id))
                ->orWhere(fn (Builder $ticket) => $ticket->where('subject_type', $ticketType)->whereIn('subject_id', clone $tickets))
                ->orWhere(fn (Builder $contact) => $contact->where('subject_type', $contactType)->whereIn('subject_id', clone $contacts)
                    ->where(fn (Builder $consistent) => $consistent->whereNull('contact_id')->orWhereColumn('contact_id', 'subject_id'))));
    }

    private static function visibleReferences(Builder $records, int $client, string $permission, string $tool, Request $request, stdClass $principal): Builder
    {
        if (! app(DomainApiAuthorization::class)->permits($request, $permission)) {
            return $records->whereRaw('1 = 0');
        }

        return self::granted($records, $client, $tool, $principal);
    }

    private static function granted(Builder $records, int $client, string $tool, stdClass $principal): Builder
    {
        $grants = AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('client_id', $client);
        if (! (clone $grants)->where('object_id', 0)->exists()) {
            $records->whereIn($records->getModel()->qualifyColumn('id'), $grants->select('object_id'));
        }

        return $records;
    }
}
