<?php

namespace App\Modules\Integration\Support;

use App\Modules\Sales\Models\SalesQuoteVersion;
use App\Modules\Task\Models\Task;
use App\Modules\Task\Services\TaskApiScope;
use App\Modules\Ticket\Models\Ticket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use stdClass;

final class AgentTicketLinkedRecords
{
    public const TASKS = 'nexum.tickets.tasks';

    public const SCHEDULE = 'nexum.tickets.schedule';

    public const QUOTE_VERSIONS = 'nexum.tickets.quote_versions';

    public const QUOTE_VERSION = 'nexum.tickets.quote_version';

    public static function definitions(): array
    {
        $base = ['permission' => 'ticket.view', 'pack' => 'service'];
        $scope = ['client_id' => 'id', 'ticket_id' => 'id'];

        return [
            self::TASKS => $base + ['fields' => $scope + ['after' => 'cursor?', 'limit' => 'limit?'],
                'description' => 'List granted tasks owned by this ticket. Requires task.view and a tasks.get grant for each result. Use next_after to continue.'],
            self::SCHEDULE => $base + ['fields' => $scope,
                'description' => 'Read the stored schedule for the granted ticket. An unset schedule is null.'],
            self::QUOTE_VERSIONS => $base + ['fields' => $scope + ['after' => 'cursor?', 'limit' => 'limit?'],
                'description' => 'List quote version statuses linked to the granted ticket. Requires access to list versions on the linked Sales opportunity.'],
            self::QUOTE_VERSION => $base + ['fields' => $scope + ['version_id' => 'id'],
                'description' => 'Read one quote version status linked to the granted ticket. Requires access to read versions on the linked Sales opportunity.'],
        ];
    }

    public static function nativeOperations(): array
    {
        $quote = ['status' => 'partial', 'evidence' => 'Returns status and lifecycle dates on the same-customer opportunity under independent Ticket and Sales grants. Excludes quote content, prices and acceptance details.'];

        return [
            self::TASKS => ['method' => 'GET', 'path' => '/api/v1/tickets/{ticket}/tasks', 'parity' => ['status' => 'partial',
                'evidence' => 'Returns task summaries with cursor paging only where ticket, task and customer work context match and both records are granted.']],
            self::SCHEDULE => ['method' => 'GET', 'path' => '/api/v1/tickets/{ticket}/schedule', 'parity' => ['status' => 'partial',
                'evidence' => 'Returns local schedule fields. Calendar and template identifiers, archived tickets and transferred history are outside the projection.']],
            self::QUOTE_VERSIONS => ['method' => 'GET', 'path' => '/api/v1/tickets/{ticket}/quote-versions', 'parity' => $quote],
            self::QUOTE_VERSION => ['method' => 'GET', 'path' => '/api/v1/tickets/{ticket}/quote-versions/{version}', 'parity' => $quote],
        ];
    }

    public static function read(string $tool, Ticket $ticket, array $args, Request $request, stdClass $principal): array
    {
        abort_if(array_key_exists('transfer_message_cutoff', $ticket->metadata ?? []), 403);
        if ($tool === self::SCHEDULE) {
            $schedule = $ticket->schedule()->first();

            return ['schedule' => $schedule?->only(['id', 'ticket_id', 'schedule_type', 'planned_start_at', 'planned_end_at',
                'timezone', 'recurrence_rule', 'recurrence_ends_at', 'sla_mode', 'status', 'created_at', 'updated_at'])];
        }
        if (in_array($tool, [self::QUOTE_VERSIONS, self::QUOTE_VERSION], true)) {
            self::authorize($request, $principal, 'sales.view');

            return self::quoteVersions($tool, $ticket, $args, $principal);
        }

        self::authorize($request, $principal, 'task.view');
        $actor = $request->user();
        $scope = app(TaskApiScope::class);
        $tasks = $scope->visible($ticket->tasks()->getQuery()->where('client_id', $ticket->client_id)
            ->where('work_context_id', $ticket->work_context_id), $actor);
        $grants = AgentAccessIdentity::grants($principal)->where('tool', 'nexum.tasks.get')->where('client_id', $ticket->client_id);
        if (! (clone $grants)->where('object_id', 0)->exists()) {
            $tasks->whereIn('id', $grants->select('object_id'));
        }

        return AgentRecordPage::read($tasks, [], $args, static function (Task $task) use ($scope, $actor): array {
            $scope->assert($task, $actor);

            return $task->only(['id', 'title', 'status_id', 'assigned_to', 'due_at', 'completed_at']);
        });
    }

    private static function quoteVersions(string $tool, Ticket $ticket, array $args, stdClass $principal): array
    {
        $opportunity = $ticket->salesContext()->with('opportunity')->first()?->opportunity;
        $list = $tool === self::QUOTE_VERSIONS;
        if ($opportunity === null) {
            abort_unless($list, 404);

            return ['items' => [], 'next_after' => null];
        }
        abort_unless((int) $opportunity->client_id === (int) $ticket->client_id, 404);
        $grant = $list ? 'nexum.quotes.versions' : 'nexum.quotes.version';
        abort_unless(AgentAccessIdentity::allows($principal, $grant, (int) $ticket->client_id, $opportunity->id), 403);
        $versions = SalesQuoteVersion::query()->whereHas('quote.opportunity', fn (Builder $query) => $query
            ->whereKey($opportunity->id)->where('client_id', $ticket->client_id));
        $project = static fn (SalesQuoteVersion $version): array => $version->only([
            'id', 'quote_id', 'version_number', 'status', 'approval_status', 'expires_at', 'sent_at', 'accepted_at', 'declined_at',
        ]);

        return $list ? AgentRecordPage::read($versions, [], $args, $project) : $project($versions->findOrFail($args['version_id']));
    }

    private static function authorize(Request $request, stdClass $principal, string $permission): void
    {
        $permitted = $principal->kind === 'agent' ? $request->user()->checkPermissionTo($permission, 'web')
            : app(DomainApiAuthorization::class)->permits($request, $permission);
        abort_unless($permitted, 403);
    }
}
