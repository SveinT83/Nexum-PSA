<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Calendar\Actions\DeleteCalendarEvent;
use App\Modules\Calendar\Actions\StoreCalendarEvent;
use App\Modules\Calendar\Actions\UpdateCalendarEvent;
use App\Modules\Calendar\Models\Calendar;
use App\Modules\Calendar\Models\CalendarEvent;
use App\Modules\Calendar\Queries\CalendarOverlayQuery;
use App\Modules\Calendar\Resources\Api\V1\CalendarEventResource;
use App\Modules\Calendar\Services\CalendarVisibility;
use App\Modules\Calendar\Support\CalendarApiContract;
use App\Modules\WorkContext\Actions\ResolveWorkContext;
use App\Modules\WorkContext\Models\WorkContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use stdClass;

final class AgentCalendarTools
{
    private const EMPLOYEE = ['pack' => 'calendar', 'principal_kinds' => ['employee']];

    private const EVENT = ['calendar_event_id' => 'id'];

    private const EDITABLE_FIELDS = ['title', 'description', 'location', 'meeting_url', 'starts_at', 'ends_at', 'timezone',
        'all_day', 'status', 'transparency', 'visibility'];

    private const LIST_FIELDS = ['id', 'uuid', 'occurrence_key', 'is_recurring', 'calendar_id', 'calendar_name', 'work_context_id',
        'title', 'description', 'location', 'starts_at', 'ends_at', 'timezone', 'all_day', 'status', 'transparency', 'visibility'];

    public const STATUSES = ['confirmed', 'tentative', 'cancelled'];

    public const TRANSPARENCIES = ['busy', 'free', 'tentative', 'out_of_office', 'working_elsewhere'];

    public const VISIBILITIES = ['default', 'public', 'private', 'confidential'];

    public static function reads(): array
    {
        $view = ['permission' => 'calendar.view'] + self::EMPLOYEE;
        $client = ['client_id' => 'id'];

        return [
            'nexum.calendar.context' => $view + [
                'description' => 'List this customer’s work contexts and your active personal calendars for local customer events. Does not create calendars or work contexts.',
                'fields' => $client,
            ],
            'nexum.calendar.events' => $view + [
                'description' => 'Read visible events in the named customer work context. Include both endpoints for a date-time range of at most 93 days. Use next_offset to continue.',
                'fields' => $client + ['work_context_id' => 'id', 'from' => 'calendar_instant', 'to' => 'calendar_instant',
                    'offset' => 'cursor?', 'limit' => 'limit?'],
            ],
            'nexum.calendar.event' => $view + [
                'description' => 'Read a visible calendar event for this customer, including its current revision and participant statuses.',
                'fields' => $client + self::EVENT,
            ],
            'nexum.calendar.participants' => $view + [
                'description' => 'Read recorded local participant statuses of the granted event. These statuses do not establish delivery of invitations.',
                'fields' => $client + self::EVENT,
            ],
            'nexum.calendar.delete_preview' => ['permission' => 'calendar.delete'] + self::EMPLOYEE + [
                'description' => 'Preview deletion of one non-recurring local event from your personal calendar. Keep its revision and preview proof for confirmed deletion.',
                'fields' => $client + self::EVENT,
            ],
        ];
    }

    public static function commands(): array
    {
        $optional = ['title' => 'site_text?', 'description' => 'nullable_note?', 'location' => 'nullable_location?',
            'meeting_url' => 'nullable_website?', 'starts_at' => 'calendar_instant?', 'ends_at' => 'calendar_instant?',
            'timezone' => 'calendar_timezone?', 'all_day' => 'boolean?', 'status' => 'calendar_status?',
            'transparency' => 'calendar_transparency?', 'visibility' => 'calendar_visibility?'];
        $version = ['expected_revision' => 'revision'];

        return [
            'nexum.calendar.create_event' => ['permission' => 'calendar.create'] + self::EMPLOYEE + [
                'description' => 'Create a local single event in your personal calendar for this customer. An existing matching work context can be specified. This action does not send invitations.',
                'fields' => ['calendar_id' => 'id', 'work_context_id' => 'id?', 'title' => 'site_text',
                    'starts_at' => 'calendar_instant', 'ends_at' => 'calendar_instant'] + $optional,
            ],
            'nexum.calendar.update_event' => ['permission' => 'calendar.update'] + self::EMPLOYEE + [
                'description' => 'Update supplied fields of a local single event in your personal calendar. Use the current revision. Omitted fields and participants keep their values.',
                'fields' => self::EVENT + $version + $optional,
            ],
            'nexum.calendar.delete_event' => ['permission' => 'calendar.delete', 'destructive' => true] + self::EMPLOYEE + [
                'description' => 'Confirm deletion of the local event using the revision and proof from calendar.delete_preview.',
                'fields' => self::EVENT + $version + ['confirm_delete' => 'boolean', 'preview_proof' => 'revision'],
            ],
        ];
    }

    public static function nativeOperations(): array
    {
        $collection = '/api/v1/calendar/events';
        $event = $collection.'/{event}';
        $routes = [
            'nexum.calendar.context' => [['GET'], '/api/v1/calendar/context', 'Customer work contexts and active, personally owned calendar choices only.'],
            'nexum.calendar.events' => [['GET'], $collection, 'Native range expansion and masking, bound to one granted client work context. Masked events are excluded before paging.'],
            'nexum.calendar.event' => [['GET'], $event, 'Native detail and revision with same-customer work context and current calendar/private-detail visibility.'],
            'nexum.calendar.participants' => [['GET'], $event, 'Existing event-scoped participant role and response status; no sending or mailbox access.'],
            'nexum.calendar.delete_preview' => [['POST'], $event.'/delete-preview', 'Actor- and revision-bound record-deletion preview for an owned single local event.'],
            'nexum.calendar.create_event' => [['POST'], $collection, 'Native one-off event creation with a server-verified customer work context on a personal calendar, and no participant delivery.'],
            'nexum.calendar.update_event' => [['PATCH', 'PUT'], $event, 'Native partial event update on an owned local event. Participants, customer, calendar and series ownership are preserved.'],
            'nexum.calendar.delete_event' => [['DELETE'], $event, 'Native confirmed record deletion with receipt, excluding recurrence changes.'],
        ];

        return array_map(static fn (array $route): array => array_map(static fn (string $method): array => ['method' => $method, 'path' => $route[1],
            'parity' => ['status' => 'partial', 'evidence' => $route[2]]], $route[0]), $routes);
    }

    public static function read(string $tool, array $args, Request $request): array
    {
        $actor = CalendarApiContract::actor($request, self::reads()[$tool]['permission']);
        $client = (int) $args['client_id'];
        if ($tool === 'nexum.calendar.context') {
            return ['data' => ['work_contexts' => WorkContext::query()->clientContext()->where('client_id', $client)
                ->orderBy('id')->get(['id', 'name', 'is_default']),
                'personal_calendars' => self::ownedCalendars($actor)->orderBy('id')->get(['id', 'name', 'timezone'])]];
        }
        if ($tool === 'nexum.calendar.events') {
            return self::events($actor, $client, $args);
        }
        $event = self::scope($client, (int) $args['calendar_event_id'], $actor);

        return match ($tool) {
            'nexum.calendar.event' => ['data' => self::project($event, $request)],
            'nexum.calendar.participants' => ['event_id' => $event->id, 'data' => $event->participants()->orderBy('id')
                ->get(['id', 'name', 'role', 'response_status'])],
            'nexum.calendar.delete_preview' => self::preview($event, $client, $actor),
        };
    }

    public static function execute(string $tool, array $args, Request $request): CalendarEvent
    {
        $actor = CalendarApiContract::actor($request, self::commands()[$tool]['permission']);
        $client = (int) $args['client_id'];
        $input = Arr::only($args, self::EDITABLE_FIELDS);
        if ($tool === 'nexum.calendar.create_event') {
            $calendar = self::ownedCalendars($actor)->lockForUpdate()->findOrFail($args['calendar_id']);
            $workContextId = $args['work_context_id'] ?? app(ResolveWorkContext::class)->client(
                Client::query()->where('active', true)->findOrFail($client))->id;
            $context = self::workContext($client, (int) $workContextId, lock: true);
            self::validateWindow($input);

            return app(StoreCalendarEvent::class)->handle($input + ['calendar_id' => $calendar->id, 'work_context_id' => $context->id], $actor);
        }
        $event = self::scope($client, (int) $args['calendar_event_id'], $actor, lock: true);
        self::workContext($client, (int) $event->work_context_id, lock: true);
        self::assertEditable($event, $actor);
        abort_unless(hash_equals(CalendarApiContract::revision($event), $args['expected_revision']), 409, 'The event changed. Read its current revision.');
        if ($tool === 'nexum.calendar.delete_event') {
            abort_unless($args['confirm_delete'] === true, 422, 'Confirm deletion explicitly.');
            $preview = self::preview($event, $client, $actor);
            abort_unless(hash_equals($preview['preview_proof'], $args['preview_proof']), 409, 'Read the current deletion preview.');

            return app(DeleteCalendarEvent::class)->handle($actor, $event);
        }
        abort_if($input === [], 422, 'Supply an event field to update.');
        $payload = $input + $event->only(self::EDITABLE_FIELDS);
        self::validateWindow($payload);

        return app(UpdateCalendarEvent::class)->handle($event, $payload, $actor);
    }

    public static function authorizeReceipt(stdClass $principal, stdClass $receipt, array $result, Request $request): void
    {
        $client = (int) $receipt->client_id;
        $scope = $receipt->scope_object_id === null ? null : (int) $receipt->scope_object_id;
        abort_unless($principal->id === $receipt->principal_id && AgentAccessIdentity::allows($principal, $receipt->tool, $client, $scope), 403);
        $actor = CalendarApiContract::actor($request, self::commands()[$receipt->tool]['permission']);
        $event = self::scope($client, (int) $result['object_id'], $actor, deleted: $receipt->tool === 'nexum.calendar.delete_event');
        self::assertEditable($event, $actor);
    }

    public static function scope(int $client, int $id, User $actor, bool $lock = false, bool $deleted = false): CalendarEvent
    {
        $query = CalendarEvent::query()->with(['calendar.owner', 'workContext', 'participants', 'series.exceptions'])
            ->whereHas('workContext', fn (Builder $context) => $context->clientContext()->where('client_id', $client));
        if ($deleted) {
            $query->onlyTrashed();
        }
        $event = ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
        abort_unless(app(CalendarOverlayQuery::class)->visibleCalendars($actor)->contains('id', $event->calendar_id)
            && app(CalendarVisibility::class)->canViewPrivateDetails($actor, $event), 404);

        return $event;
    }

    private static function events(User $actor, int $client, array $args): array
    {
        $context = self::workContext($client, (int) $args['work_context_id']);
        $from = Carbon::parse($args['from'])->utc();
        $to = Carbon::parse($args['to'])->utc();
        if ($to->lte($from) || $from->diffInSeconds($to) > 93 * 86400) {
            throw ValidationException::withMessages(['to' => 'Choose an increasing range of at most 93 days.']);
        }
        $visible = app(CalendarOverlayQuery::class)->eventsForRange($actor, $from, $to, [], $context->id, $context->type)
            ->filter(fn (array $event): bool => $event['details_visible'] && (int) $event['work_context_id'] === $context->id)->values();
        $offset = (int) ($args['offset'] ?? 0);
        $limit = (int) ($args['limit'] ?? 25);
        $page = $visible->slice($offset, $limit)->map(fn (array $event): array => Arr::only($event, self::LIST_FIELDS))->values();

        return ['items' => $page->all(), 'next_offset' => $offset + $limit < $visible->count() ? $offset + $limit : null];
    }

    private static function workContext(int $client, int $id, bool $lock = false): WorkContext
    {
        $query = WorkContext::query()->clientContext()->where('client_id', $client);

        return ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
    }

    private static function ownedCalendars(User $actor): Builder
    {
        return Calendar::query()->where('is_active', true)->where('type', 'personal')
            ->where('owner_type', $actor::class)->where('owner_id', $actor->id);
    }

    private static function assertEditable(CalendarEvent $event, User $actor): void
    {
        abort_unless(self::ownedCalendars($actor)->whereKey($event->calendar_id)->exists()
            && app(CalendarVisibility::class)->canManageCalendar($actor, $event->calendar), 403);
        abort_unless($event->source === 'local' && $event->external_source === null && $event->series_id === null, 422,
            'Only a one-off local event can be edited here.');
    }

    private static function project(CalendarEvent $event, Request $request): array
    {
        return Arr::except((new CalendarEventResource($event))->resolve($request),
            ['external_source', 'external_calendar_id', 'external_event_id', 'external_uid', 'sync_status']);
    }

    private static function preview(CalendarEvent $event, int $client, User $actor): array
    {
        self::assertEditable($event, $actor);
        $revision = CalendarApiContract::revision($event);

        return ['event_id' => $event->id, 'calendar_id' => $event->calendar_id, 'scope' => 'record',
            'revision' => $revision, 'preview_proof' => hash_hmac('sha256',
                json_encode(['nexum.mcp.calendar.delete', $actor->id, $client, $event->id, $revision], JSON_THROW_ON_ERROR), config('app.key'))];
    }

    private static function validateWindow(array $payload): void
    {
        if (Carbon::parse($payload['ends_at'])->lte(Carbon::parse($payload['starts_at']))) {
            throw ValidationException::withMessages(['ends_at' => 'End must be after start.']);
        }
    }
}
