<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Task\Actions\ApplyTaskTemplateViaApi;
use App\Modules\Task\Actions\RunTaskScheduleViaApi;
use App\Modules\Task\Actions\ValidateTaskTemplateGraph;
use App\Modules\Task\Models\Task;
use App\Modules\Task\Models\TaskRecurringTemplate;
use App\Modules\Task\Models\TaskTemplateGroup;
use App\Modules\Task\Models\TaskTemplateItem;
use App\Modules\Task\Models\TaskTemplateRun;
use App\Modules\Task\Resources\Api\V1\TaskRecurringScheduleResource;
use App\Modules\Task\Resources\Api\V1\TaskSummaryResource;
use App\Modules\Task\Resources\Api\V1\TaskTemplateGroupResource;
use App\Modules\Task\Resources\Api\V1\TaskTemplateItemResource;
use App\Modules\Task\Resources\Api\V1\TaskTemplateRunResource;
use App\Modules\Task\Services\TaskApiScope;
use App\Modules\Task\Services\TaskTemplateSnapshot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;
use Throwable;

final class AgentTaskTemplates
{
    private const PACK = ['pack' => 'task_templates'];

    public const APPLY = 'nexum.task_templates.apply';

    public const RUN_SCHEDULE = 'nexum.task_templates.run_schedule';

    private const MANAGE = 'task.manage_templates';

    private const ITEM_RELATIONS = ['checklistItems', 'tags'];

    public static function definitions(): array
    {
        $read = ['permission' => 'task.create|task.manage_templates'] + self::PACK;
        $create = ['permission' => 'task.create'] + self::PACK;
        $manage = ['permission' => self::MANAGE] + self::PACK;
        $client = ['client_id' => 'id'];
        $template = $client + ['template_id' => 'id'];
        $schedule = $template + ['template_schedule_id' => 'id'];
        $run = $template + ['template_run_id' => 'id'];
        $page = ['after' => 'cursor?', 'limit' => 'limit?'];
        $snapshot = ['expected_template_snapshot' => 'revision'];

        return [
            'nexum.task_templates.targets' => $create + ['fields' => $client, 'description' => 'Verify that the granted customer can own generated tasks.'],
            'nexum.task_templates.list' => $read + ['fields' => $client + $page + ['q' => 'query?'],
                'description' => 'List templates with recorded runs or schedules exclusively linked to this granted customer. Use next_after to continue.'],
            'nexum.task_templates.get' => $read + ['fields' => $template, 'description' => 'Read a task template and current template snapshot bound exclusively to the granted customer.'],
            'nexum.task_templates.items' => $read + ['fields' => $template + $page,
                'description' => 'Read the template steps, checklists and dependency links for a template bound to this customer.'],
            'nexum.task_templates.item' => $read + ['fields' => $template + ['template_item_id' => 'id'],
                'description' => 'Read one step and its checklist and dependencies in the granted customer template.'],
            'nexum.task_templates.preview' => $create + ['fields' => $template,
                'description' => 'Validate the current template graph and preview task count and snapshot for the granted customer.'],
            self::APPLY => $create + ['write' => true, 'fields' => $template + $snapshot + ['idempotency_key' => 'uuid'],
                'description' => 'Generate tasks for this customer as the original calling identity. Supply the snapshot from task_templates.preview.'],
            'nexum.task_templates.runs' => $read + ['fields' => $template + $page,
                'description' => 'Read generation history belonging to the granted customer. Non-managers see runs created under their own identity.'],
            'nexum.task_templates.run' => $read + ['fields' => $run,
                'description' => 'Read the status and generated task count of a granted customer template run.'],
            'nexum.task_templates.run_tasks' => $read + ['fields' => $run + $page,
                'description' => 'List same-customer tasks produced by this run. Requires current task visibility and a task read grant.'],
            'nexum.task_templates.schedules' => $manage + ['fields' => $template + $page,
                'description' => 'List schedules for this template whose owner is the granted customer.'],
            'nexum.task_templates.schedule' => $manage + ['fields' => $schedule,
                'description' => 'Read the interval, dates, and latest result of a schedule owned by this customer.'],
            'nexum.task_templates.schedule_runs' => $manage + ['fields' => $schedule + $page,
                'description' => 'Read recorded runs for this customer-owned schedule and template.'],
            'nexum.task_templates.schedule_run_preview' => $manage + ['fields' => $schedule,
                'description' => 'Read the configured creator, task count and both snapshots for a customer-owned schedule.'],
            self::RUN_SCHEDULE => $manage + ['write' => true, 'principal_kinds' => ['employee'],
                'fields' => $schedule + $snapshot + ['expected_schedule_snapshot' => 'revision', 'idempotency_key' => 'uuid'],
                'description' => 'Run a customer-owned schedule once using its configured active creator. The actual employee requester is recorded. Use both current preview snapshots.'],
        ];
    }

    public static function nativeOperations(): array
    {
        $collection = '/api/v1/task-templates';
        $template = $collection.'/{template}';
        $schedule = $template.'/schedules/{schedule}';
        $routes = [
            'nexum.task_templates.targets' => ['GET', '/api/v1/task-template-targets', 'Single authorized active customer owner.'],
            'nexum.task_templates.list' => ['GET', $collection, 'Exclusively customer-linked templates with cursor paging.'],
            'nexum.task_templates.get' => ['GET', $template, 'Native template readback for an exclusively linked customer.'],
            'nexum.task_templates.items' => ['GET', $template.'/items', 'Native steps, checklist and same-template dependencies in customer-bound scope.'],
            'nexum.task_templates.item' => ['GET', $template.'/items/{item}', 'Exact item and same-template dependencies in customer-bound scope.'],
            'nexum.task_templates.preview' => ['GET', $template.'/preview', 'Native graph validation and snapshot for one customer owner.'],
            self::APPLY => ['POST', $template.'/apply', 'Direct original identity, current customer binding and native idempotent generation/failure history.'],
            'nexum.task_templates.runs' => ['GET', $template.'/runs', 'Customer-owner-scoped history with native manager/creator rules.'],
            'nexum.task_templates.run' => ['GET', $template.'/runs/{run}', 'Exact customer run, without failure diagnostics or arbitrary metadata.'],
            'nexum.task_templates.run_tasks' => ['GET', $template.'/runs/{run}/tasks', 'Native Task visibility, exact customer/work context and direct task-read grants.'],
            'nexum.task_templates.schedules' => ['GET', $template.'/schedules', 'Customer-owned schedules with native template management permission.'],
            'nexum.task_templates.schedule' => ['GET', $schedule, 'Exact template/customer/schedule binding.'],
            'nexum.task_templates.schedule_runs' => ['GET', $schedule.'/runs', 'Native generation history narrowed to the exact current customer-owned schedule.'],
            'nexum.task_templates.schedule_run_preview' => ['GET', $schedule.'/run-preview', 'Native snapshot review and configured creator for a customer-owned schedule.'],
            self::RUN_SCHEDULE => ['POST', $schedule.'/run', 'Reviewed employee run preserves configured creator authority, requester identity and native idempotency.'],
        ];

        return array_map(static fn (array $route): array => ['method' => $route[0], 'path' => $route[1],
            'parity' => ['status' => 'partial', 'evidence' => $route[2]]], $routes);
    }

    public static function read(string $tool, array $args, Request $request, stdClass $principal): array
    {
        $actor = $request->user();
        $client = (int) $args['client_id'];
        if ($tool === 'nexum.task_templates.targets') {
            return ['data' => self::activeClient($request, $principal, $client)->only(['id', 'name', 'client_number'])];
        }
        if ($tool === 'nexum.task_templates.list') {
            return AgentRecordPage::read(self::exclusiveTemplates($client, $actor), ['name'], $args,
                fn (TaskTemplateGroup $record): array => (new TaskTemplateGroupResource($record))->resolve($request));
        }
        $template = (int) $args['template_id'];
        if (in_array($tool, ['nexum.task_templates.get', 'nexum.task_templates.items', 'nexum.task_templates.item', 'nexum.task_templates.preview'], true)) {
            return self::readTemplate($tool, self::exclusiveTemplates($client, $actor)->findOrFail($template), $args, $request, $principal);
        }
        if (isset($args['template_schedule_id'])) {
            $schedule = self::schedules($client)->where('template_group_id', $template)->findOrFail($args['template_schedule_id']);

            return match ($tool) {
                'nexum.task_templates.schedule' => ['data' => self::scheduleProjection($schedule, $request)],
                'nexum.task_templates.schedule_runs' => self::runs($client, $actor, $template,
                    $args + ['source_schedule' => $schedule->id], $request),
                'nexum.task_templates.schedule_run_preview' => self::schedulePreview($schedule),
            };
        }
        if (isset($args['template_run_id'])) {
            $run = self::runQuery($client, $actor)->where('template_group_id', $template)->findOrFail($args['template_run_id']);

            return $tool === 'nexum.task_templates.run' ? ['data' => self::runProjection($run, $request)]
                : self::runTasks($run, $args, $request, $principal);
        }

        return $tool === 'nexum.task_templates.schedules'
            ? AgentRecordPage::read(self::schedules($client)->where('template_group_id', $template), [], $args,
                fn (TaskRecurringTemplate $record): array => self::scheduleProjection($record, $request))
            : self::runs($client, $actor, $template, $args, $request);
    }

    public static function dispatch(string $tool, Request $request, array $args, string $correlation, ?string $taskReference): array
    {
        $result = DB::transaction(function () use ($tool, $request, $args, $correlation, $taskReference): array|Throwable {
            $principal = app(AgentAccessIdentity::class)->require($request, true);
            $definition = self::definitions()[$tool];
            $client = (int) $args['client_id'];
            $templateId = (int) $args['template_id'];
            $scope = (int) ($args['template_schedule_id'] ?? $templateId);
            abort_unless(AgentToolCatalogue::eligible($definition, $principal->kind)
                && self::permits($request, $principal, $definition['permission'])
                && AgentAccessIdentity::allows($principal, $tool, $client, $scope), 403);
            $actor = $request->user();
            $input = Arr::only($args, ['expected_schedule_snapshot', 'expected_template_snapshot']);
            $input['idempotency_key'] = 'mcp:'.$principal->id.':'.strtolower($args['idempotency_key']);
            if ($tool === self::APPLY) {
                $owner = self::activeClient($request, $principal, $client);
                $template = self::exclusiveTemplates($client, $actor)->lockForUpdate()->findOrFail($templateId);
            } else {
                $schedule = self::schedules($client)->where('template_group_id', $templateId)->lockForUpdate()->findOrFail($scope);
                TaskTemplateGroup::query()->findOrFail($templateId);
            }
            try {
                $run = $tool === self::APPLY ? app(ApplyTaskTemplateViaApi::class)->handle($template, $actor, $owner, $input)
                    : app(RunTaskScheduleViaApi::class)->handle($schedule, $actor, $input);
            } catch (Throwable $error) {
                // Shared generation records failed attempts before raising an error.
                return $error;
            }
            self::runQuery($client, $actor)->where('template_group_id', $templateId)->findOrFail($run->id);
            DB::afterCommit(fn () => Log::info('agent_access.task_template', ['principal' => $principal->id, 'client_id' => $client,
                'tool' => $tool, 'run_id' => $run->id, 'correlation_id' => $correlation, 'task_reference' => $taskReference]));

            return ['data' => self::runProjection($run, $request)];
        });
        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }

    public static function scope(string $tool, string $field, int $client, int $id, User $target): Model
    {
        return match ($field) {
            'template_schedule_id' => self::schedules($client)->findOrFail($id),
            'template_run_id' => self::runQuery($client, $target)->findOrFail($id),
            'template_id' => in_array($tool, ['nexum.task_templates.runs', 'nexum.task_templates.schedules'], true)
                ? TaskTemplateGroup::query()->where(fn (Builder $query) => $query
                    ->whereHas('recurringTemplates', fn (Builder $q) => self::customerOwner($q, $client))
                    ->orWhereHas('runs', fn (Builder $q) => self::customerRun($q, $client)))->findOrFail($id)
                : self::exclusiveTemplates($client, $target)->findOrFail($id),
        };
    }

    private static function readTemplate(string $tool, TaskTemplateGroup $template, array $args, Request $request, stdClass $principal): array
    {
        $items = $template->allItems()->getQuery()->reorder()->with(self::ITEM_RELATIONS)
            ->where(fn (Builder $query) => $query->whereNull('parent_id')
                ->orWhereHas('parent', fn (Builder $parent) => $parent->where('template_group_id', $template->id)));
        $items->with(['dependencies' => fn ($dependencies) => $dependencies->whereHas('dependsOnTemplateItem',
            fn (Builder $item) => $item->where('template_group_id', $template->id))]);
        if ($tool === 'nexum.task_templates.preview') {
            abort_unless($template->is_active, 404);
            $owner = self::activeClient($request, $principal, (int) $args['client_id']);
            app(ValidateTaskTemplateGraph::class)->handle($template->allItems()->with('dependencies')->get());

            return ['data' => ['template_id' => $template->id, 'owner_type' => 'client', 'owner_id' => $owner->id,
                'will_create_task_count' => $template->allItems()->count(), 'expected_template_snapshot' => app(TaskTemplateSnapshot::class)->fingerprint($template)]];
        }

        return match ($tool) {
            'nexum.task_templates.get' => ['data' => (new TaskTemplateGroupResource($template))->resolve($request)
                + ['expected_template_snapshot' => app(TaskTemplateSnapshot::class)->fingerprint($template)]],
            'nexum.task_templates.items' => AgentRecordPage::read($items, [], $args, fn (TaskTemplateItem $item): array => (new TaskTemplateItemResource($item))->resolve($request)),
            'nexum.task_templates.item' => ['data' => (new TaskTemplateItemResource($items->findOrFail($args['template_item_id'])))->resolve($request)],
        };
    }

    private static function runs(int $client, User $actor, int $template, array $args, Request $request): array
    {
        $query = self::runQuery($client, $actor)->where('template_group_id', $template);
        if (isset($args['source_schedule'])) {
            $query->where('source_type', 'task_recurring_template')->where('source_id', $args['source_schedule']);
        }

        return AgentRecordPage::read($query, [], $args, fn (TaskTemplateRun $run): array => self::runProjection($run, $request));
    }

    private static function runTasks(TaskTemplateRun $run, array $args, Request $request, stdClass $principal): array
    {
        abort_unless(self::permits($request, $principal, 'task.view'), 403);
        $client = (int) $args['client_id'];
        $grants = AgentAccessIdentity::grants($principal)->where('client_id', $client)->where('tool', 'nexum.tasks.get');
        abort_unless((clone $grants)->exists(), 403);
        if ($run->work_context_id === null) {
            return ['items' => [], 'next_after' => null];
        }
        $query = app(TaskApiScope::class)->visible($run->tasks()->getQuery(), $request->user())
            ->where('client_id', $client)->where('work_context_id', $run->work_context_id)
            ->whereHas('workContext', fn (Builder $context) => $context->clientContext()->where('client_id', $client));
        self::customerOwner($query, $client);
        if (! (clone $grants)->where('object_id', 0)->exists()) {
            $query->whereIn('id', $grants->select('object_id'));
        }

        return AgentRecordPage::read($query, [], $args, fn (Task $task): array => (new TaskSummaryResource($task))->resolve($request));
    }

    public static function schedules(int $client): Builder
    {
        return self::customerOwner(TaskRecurringTemplate::query()->whereHas('templateGroup'), $client);
    }

    private static function runQuery(int $client, User $actor): Builder
    {
        return self::customerRun(TaskTemplateRun::query()->whereHas('templateGroup'), $client)
            ->when(! $actor->can(self::MANAGE), fn (Builder $query) => $query->where('actor_id', $actor->id));
    }

    private static function customerOwner(Builder $query, int $client): Builder
    {
        return $query->where('owner_type', (new Client)->getMorphClass())->where('owner_id', $client);
    }

    private static function customerRun(Builder $query, int $client): Builder
    {
        return self::customerOwner($query, $client)
            ->where(fn (Builder $q) => $q->whereNull('client_id')->orWhere('client_id', $client))
            ->where(fn (Builder $q) => $q->whereNull('work_context_id')->orWhereHas('workContext',
                fn (Builder $context) => $context->clientContext()->where('client_id', $client)));
    }

    public static function exclusiveTemplates(int $client, User $actor): Builder
    {
        $kind = (new Client)->getMorphClass();

        return TaskTemplateGroup::query()->when(! $actor->can(self::MANAGE), fn (Builder $q) => $q->where('is_active', true))
            ->where(fn (Builder $query) => $query->whereHas('recurringTemplates', fn (Builder $q) => self::customerOwner($q, $client))
                ->orWhereHas('runs', fn (Builder $q) => self::customerRun($q, $client)))
            ->whereDoesntHave('recurringTemplates', fn (Builder $q) => $q->where('owner_type', '!=', $kind)->orWhere('owner_id', '!=', $client)
                ->orWhereNull('owner_type')->orWhereNull('owner_id'))
            ->whereDoesntHave('runs', fn (Builder $q) => $q
                ->where('owner_type', '!=', $kind)->orWhere('owner_id', '!=', $client)
                ->orWhereNull('owner_type')->orWhereNull('owner_id')
                ->orWhere(fn (Builder $row) => $row->whereNotNull('client_id')->where('client_id', '!=', $client))
                ->orWhere(fn (Builder $row) => $row->whereNotNull('work_context_id')->whereDoesntHave('workContext',
                    fn (Builder $context) => $context->clientContext()->where('client_id', $client))));
    }

    private static function schedulePreview(TaskRecurringTemplate $schedule): array
    {
        $template = $schedule->templateGroup;

        return ['data' => ['schedule_id' => $schedule->id, 'template_id' => $template->id, 'will_create_task_count' => $template->allItems()->count(),
            'configured_creator_id' => $schedule->created_by, 'owner_type' => $schedule->owner_type, 'owner_id' => $schedule->owner_id,
            'active' => $schedule->is_active && $template->is_active, 'expected_schedule_snapshot' => app(RunTaskScheduleViaApi::class)->snapshot($schedule),
            'expected_template_snapshot' => app(TaskTemplateSnapshot::class)->fingerprint($template)]];
    }

    private static function runProjection(TaskTemplateRun $run, Request $request): array
    {
        return Arr::except((new TaskTemplateRunResource($run))->resolve($request), ['failure_reason']);
    }

    private static function scheduleProjection(TaskRecurringTemplate $schedule, Request $request): array
    {
        return Arr::except((new TaskRecurringScheduleResource($schedule))->resolve($request), ['last_failure_reason']);
    }

    private static function activeClient(Request $request, stdClass $principal, int $client): Client
    {
        abort_unless(self::permits($request, $principal, 'client.view') && $request->user()->can('client.view'), 403);

        return Client::query()->where('active', true)->findOrFail($client);
    }

    private static function permits(Request $request, stdClass $principal, string $permission): bool
    {
        return $principal->kind === 'agent' ? $request->user()->checkPermissionTo($permission, 'web')
            : app(DomainApiAuthorization::class)->permits($request, $permission);
    }
}
