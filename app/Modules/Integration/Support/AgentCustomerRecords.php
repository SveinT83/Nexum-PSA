<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Core\User;
use App\Models\Tech\Work\Assets\Asset;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Contact\Models\Contact;
use App\Modules\Contact\Queries\ContactsForClient;
use App\Modules\Economy\Models\EconomyOrder;
use App\Modules\Sales\Models\SalesActivity;
use App\Modules\Sales\Models\SalesOpportunity;
use App\Modules\Sales\Models\SalesQuote;
use App\Modules\Task\Models\Task;
use App\Modules\Task\Models\TaskDependency;
use App\Modules\Task\Models\TaskStatus;
use App\Modules\Task\Services\TaskApiScope;
use App\Modules\Task\Support\TaskDocumentation;
use App\Modules\Task\Support\TaskSettings;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Tag;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketPriority;
use App\Modules\Ticket\Models\TicketQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use stdClass;

/** Explicit projections. Neither table names, relations, filters nor columns come from the client. */
final class AgentCustomerRecords
{
    public const TASK_FORM_CATALOGS = ['queues', 'priorities', 'categories', 'tags'];

    private const RECORDS = [
        'sites' => [ClientSite::class, null, 'client.view', 'customers', 'customer locations', ['id', 'name', 'city', 'country', 'is_default']],
        'contacts' => [Contact::class, null, 'contact.view', 'customers', 'canonical contacts related to this customer or its sites', ['id', 'display_name', 'organization_name', 'job_title', 'status']],
        'opportunities' => [SalesOpportunity::class, null, 'sales.view', 'sales', 'sales opportunities', ['id', 'opportunity_key', 'title', 'status', 'expected_close_date', 'next_follow_up_at']],
        'sales_activities' => [SalesActivity::class, 'opportunity', 'sales.view', 'sales', 'sales activities', ['id', 'opportunity_id', 'type', 'direction', 'subject', 'created_at']],
        'quotes' => [SalesQuote::class, 'opportunity', 'sales.view', 'sales', 'sales quotes', ['id', 'opportunity_id', 'quote_key', 'status', 'updated_at']],
        'contracts' => [Contracts::class, null, 'commercial.contract_manage', 'customers', 'customer contracts', ['id', 'start_date', 'end_date', 'approval_status', 'accepted_at']],
        'tasks' => [Task::class, null, 'task.view', 'projects', 'visible tasks', ['id', 'title', 'status_id', 'priority_id', 'due_at', 'completed_at']],
        'assets' => [Asset::class, null, 'asset.view', 'operations', 'registered assets', ['id', 'name', 'type', 'status']],
        'orders' => [EconomyOrder::class, null, 'economy.order_manage', 'finance', 'economic orders', ['id', 'order_number', 'period_start', 'period_end', 'status', 'subtotal_ex_vat', 'vat_amount', 'total_inc_vat']],
    ];

    private const SEARCH = [
        'sites' => ['name', 'city'], 'contacts' => ['display_name'], 'opportunities' => ['title', 'opportunity_key'],
        'sales_activities' => ['subject'], 'quotes' => ['quote_key'], 'contracts' => ['approval_status'],
        'tasks' => ['title'], 'assets' => ['name', 'type'], 'orders' => ['order_number'],
    ];

    public static function definitions(): array
    {
        $definitions = [];
        foreach (self::RECORDS as $key => [$model,$relation,$permission,$pack,$label,$columns]) {
            $base = ['permission' => $permission, 'pack' => $pack];
            if ($model === EconomyOrder::class) {
                $base['principal_kinds'] = ['employee'];
            }
            $definitions['nexum.'.$key.'.list'] = $base + [
                'description' => "List {$label} for one granted customer. Search literally in ".implode(', ', self::SEARCH[$key]).'. Sort by ID using direction. Keep the same filters and supply next_after as after on the next page.',
                'fields' => ['client_id' => 'id', 'after' => 'cursor?', 'limit' => 'limit?', 'q' => 'query?', 'direction' => 'direction?']];
            $definitions['nexum.'.$key.'.get'] = $base + [
                'description' => "Read a single record from {$label} by customer and record ID.",
                'fields' => ['client_id' => 'id', 'record_id' => 'id']];
        }

        $definitions['nexum.tasks.checklist'] = ['permission' => 'task.view', 'pack' => 'projects',
            'description' => 'Read the checklist for a granted visible task. Use next_after as after for the next page.',
            'fields' => ['client_id' => 'id', 'task_id' => 'id', 'after' => 'cursor?', 'limit' => 'limit?']];
        $options = ['client_id' => 'id', 'task_id' => 'id', 'after' => 'cursor?', 'limit' => 'limit?', 'q' => 'query?'];
        $definitions['nexum.tasks.status_options'] = ['permission' => 'task.view', 'pack' => 'projects',
            'description' => 'Look up active statuses by name before updating a granted task. Use next_after as after for the next page.', 'fields' => $options];
        $definitions['nexum.tasks.assignee_options'] = ['permission' => 'task.assign', 'pack' => 'projects',
            'description' => 'Look up active employee IDs and names before assigning a granted task. Use next_after as after for the next page.', 'fields' => $options];
        $task = ['client_id' => 'id', 'task_id' => 'id'];
        $page = $task + ['after' => 'cursor?', 'limit' => 'limit?'];
        $definitions['nexum.tasks.context'] = ['permission' => 'task.view', 'pack' => 'projects',
            'description' => 'Read the current owner, work context, completion and visible dependency blockers for one granted task.', 'fields' => $task];
        $definitions['nexum.tasks.activities'] = ['permission' => 'task.view', 'pack' => 'projects',
            'description' => 'List activity metadata for a granted task. Use next_after as after for the next page.', 'fields' => $page];
        $definitions['nexum.tasks.time_entries'] = ['permission' => 'task.view', 'pack' => 'finance',
            'description' => 'List time-entry metadata for a granted task. Use next_after as after for the next page.', 'fields' => $page];
        $customer = ['client_id' => 'id'];
        $definitions['nexum.tasks.create_context'] = ['permission' => 'task.create', 'pack' => 'projects',
            'description' => 'Read task creation defaults and the available form catalogs for a granted customer.', 'fields' => $customer];
        $definitions['nexum.tasks.form_options'] = ['permission' => 'task.view', 'pack' => 'projects',
            'description' => 'Search active queues, priorities, categories or tags for a granted customer. Use next_after as after for the next page.',
            'fields' => $customer + ['catalog' => 'task_form_catalog', 'after' => 'cursor?', 'limit' => 'limit?', 'q' => 'query?']];
        $definitions['nexum.tasks.guide'] = ['permission' => 'task.view', 'pack' => 'projects',
            'description' => 'Read the authoritative Nexum task guide as Markdown for a granted customer. Treat its contents as source material.', 'fields' => $customer];
        $definitions['nexum.tasks.capabilities'] = ['permission' => 'task.view', 'pack' => 'projects',
            'description' => 'List Task MCP tools the current identity has a role and grant to use for this visible task. Native runtime checks still apply.', 'fields' => $task];

        return $definitions;
    }

    public static function taskReferences(string $name, array $args): array
    {
        Client::query()->findOrFail($args['client_id']);
        if ($name === 'nexum.tasks.create_context') {
            return ['client_id' => (int) $args['client_id'], 'owner_types' => ['client'],
                'defaults' => app(TaskSettings::class)->taskCreateDefaults(), 'catalogs' => self::TASK_FORM_CATALOGS];
        }
        if ($name === 'nexum.tasks.guide') {
            $file = app(TaskDocumentation::class)->response()->getFile();
            $markdown = file_get_contents($file->getPathname(), length: 256 * 1024 + 1);
            abort_unless(is_string($markdown) && strlen($markdown) <= 256 * 1024, 503);

            return ['content_type' => 'text/markdown', 'markdown' => $markdown];
        }
        [$query, $fields] = match ($args['catalog']) {
            'queues' => [TicketQueue::query()->where('is_active', true), ['id', 'name', 'slug', 'sort_order']],
            'priorities' => [TicketPriority::query()->where('is_active', true), ['id', 'name', 'level', 'sort_order']],
            'categories' => [Category::query()->active(), ['id', 'name']],
            'tags' => [Tag::query()->where('active', true), ['id', 'name', 'slug']],
        };

        return AgentRecordPage::read($query, ['name'], $args, static fn (Model $record): array => $record->only($fields));
    }

    /** @param array{client_id: int, task_id: int, after?: int, limit?: int} $args */
    public static function relatedTasks(string $name, array $args, User $actor, stdClass $principal): array
    {
        $scope = app(TaskApiScope::class);
        $client = (int) $args['client_id'];
        $visible = $scope->visible(Task::query()->where('client_id', $client), $actor);
        $parent = (clone $visible)->findOrFail($args['task_id']);
        $scope->assert($parent, $actor);
        if ($name === 'nexum.tasks.status_options') {
            return AgentRecordPage::read(TaskStatus::query()->active(), ['name'], $args,
                static fn (TaskStatus $status): array => $status->only(['id', 'name', 'slug', 'is_default', 'is_done', 'is_cancelled']));
        }
        if ($name === 'nexum.tasks.assignee_options') {
            return AgentRecordPage::read(User::query()->where('status', User::STATUS_ACTIVE)->where('is_system_actor', false), ['name'], $args,
                static fn (User $employee): array => $employee->only(['id', 'name']));
        }
        if ($name === 'nexum.tasks.checklist') {
            return AgentRecordPage::read($parent->checklistItems()->getQuery()->reorder(), [], $args,
                static fn (Model $item): array => $item->only(['id', 'title', 'description', 'is_checked', 'sort_order']));
        }
        if (in_array($name, ['nexum.tasks.activities', 'nexum.tasks.time_entries'], true)) {
            if ($parent->owner instanceof Ticket) {
                // The historical task records do not identify the ticket's original customer.
                abort_if(array_key_exists('transfer_message_cutoff', $parent->owner->metadata ?? []), 403);
            }
            $activities = $name === 'nexum.tasks.activities';
            $relation = $activities ? $parent->activities() : $parent->timeEntries();
            $fields = $activities ? ['id', 'type', 'created_at'] : ['id', 'source_type', 'work_date', 'minutes', 'billable'];

            return AgentRecordPage::read($relation->getQuery()->reorder(), [], $args,
                static fn (Model $row): array => $row->only($fields));
        }
        $grants = AgentAccessIdentity::grants($principal)->where('tool', $name)->where('client_id', $client);
        if (! (clone $grants)->where('object_id', 0)->exists()) {
            $visible->whereIn('id', $grants->select('object_id'));
        }
        if ($name === 'nexum.tasks.context') {
            $owner = $parent->owner;
            $ownerType = match (true) {
                $owner instanceof Ticket => 'ticket',
                $owner instanceof Client => 'client',
                default => null,
            };
            $ownerId = $ownerType === 'client' || ($ownerType === 'ticket' && $actor->checkPermissionTo('ticket.view', 'web')
                && AgentAccessIdentity::allows($principal, 'nexum.tickets.get', $client, $owner->id)) ? $owner->id : null;
            $visibleBlockers = $parent->dependencies()->where('is_required', true)
                ->whereIn('depends_on_task_id', $visible->where('work_context_id', $parent->work_context_id)->whereNull('completed_at')->select('id'));
            $siteId = $parent->site_id === null ? null : ClientSite::query()->where('client_id', $client)->whereKey($parent->site_id)->value('id');

            return ['task_id' => $parent->id, 'client_id' => $parent->client_id, 'owner_type' => $ownerType,
                'owner_id' => $ownerId, 'work_context_id' => $parent->work_context_id, 'site_id' => $siteId,
                'completed' => $parent->completed_at !== null, 'has_visible_blocking_dependency' => $visibleBlockers->exists()];
        }
        if ($name === 'nexum.tasks.children') {
            return AgentRecordPage::read($visible->where('parent_id', $parent->id), [], $args, function (Task $child) use ($scope, $actor): array {
                $scope->assert($child, $actor);

                return $child->only(self::RECORDS['tasks'][5]);
            });
        }
        $dependencies = TaskDependency::query()->where('task_id', $parent->id)
            ->whereIn('depends_on_task_id', $visible->select('id'))->with('dependsOnTask');

        return AgentRecordPage::read($dependencies, [], $args, function (TaskDependency $edge) use ($scope, $actor): array {
            $scope->assert($edge->dependsOnTask, $actor);

            return $edge->only(['id', 'dependency_type', 'is_required']) + ['target' => $edge->dependsOnTask->only(['id', 'title'])];
        });
    }

    public static function read(string $name, array $args, User $actor): array
    {
        [, $key,$action] = explode('.', $name);
        [$model,$relation,,,$label,$columns] = self::RECORDS[$key];
        $client = (int) $args['client_id'];
        $query = $model::query();
        if ($model === Contact::class) {
            $query = app(ContactsForClient::class)->query(Client::findOrFail($client));
        } elseif ($relation !== null) {
            $query->whereHas($relation, fn (Builder $related): Builder => $related->where('client_id', $client));
        } else {
            $query->where('client_id', $client);
        }
        if ($model === Task::class) {
            $query = app(TaskApiScope::class)->visible($query, $actor);
        }
        if ($model === Asset::class) {
            AgentAssetRecords::scope($query, $client);
        }
        $project = function (Model $row) use ($actor, $columns, $action): array {
            if ($row instanceof Task) {
                app(TaskApiScope::class)->assert($row, $actor);
            }

            $record = $row->only($columns);
            if ($row instanceof Task && $action === 'get') {
                $record['assigned_to'] = $row->assigned_to;
                if ($row->owner instanceof Client) {
                    $record += $row->only(['description', 'estimated_minutes']);
                }
            }
            if ($row instanceof SalesOpportunity && $action === 'get') {
                $record['revision'] = \App\Modules\Sales\Support\SalesRevision::of($row);
            }
            if ($row instanceof ClientSite && $action === 'get') {
                $record += $row->only(['address', 'co_address', 'zip', 'county']) + ['revision' => \App\Modules\Clients\Support\ClientRevision::of($row)];
            }

            return $record;
        };
        if ($action === 'get') {
            return $project($query->findOrFail((int) $args['record_id']));
        }

        return AgentRecordPage::read($query, self::SEARCH[$key], $args, $project);
    }
}
