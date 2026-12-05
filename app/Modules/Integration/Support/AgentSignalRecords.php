<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Modules\Contact\Models\Contact;
use App\Modules\Contact\Queries\ContactsForClient;
use App\Modules\Signal\Models\Signal;
use App\Modules\Signal\Models\SignalRuleExecution;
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
        ];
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
        ];

        return array_map(static fn (array $route): array => ['method' => 'GET', 'path' => $route[0],
            'parity' => ['status' => 'partial', 'evidence' => $route[1]]], $routes);
    }

    public static function read(string $tool, array $args, Request $request, stdClass $principal): array
    {
        $client = Client::query()->findOrFail($args['client_id']);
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

    private static function visibleSignals(Client $client, Request $request, stdClass $principal): Builder
    {
        $contacts = app(ContactsForClient::class)->query($client)->select('contacts.id');
        $tickets = Ticket::query()->where('client_id', $client->id)->whereNull('metadata->transfer_message_cutoff')
            ->whereHas('workContext', fn (Builder $context) => $context->where('type', 'client')->where('client_id', $client->id))->select('tickets.id');
        $contacts = self::visibleReferences($contacts, $client->id, 'contact.view', 'nexum.contacts.get', $request, $principal);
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
