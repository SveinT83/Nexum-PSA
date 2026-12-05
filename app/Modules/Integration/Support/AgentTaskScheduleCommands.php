<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Task\Actions\DeleteTaskRecurringSchedule;
use App\Modules\Task\Actions\RunTaskScheduleViaApi;
use App\Modules\Task\Actions\SaveTaskRecurringSchedule;
use App\Modules\Task\Actions\SetTaskRecurringScheduleActive;
use App\Modules\Task\Actions\ValidateTaskTemplateGraph;
use App\Modules\Task\Models\TaskRecurringTemplate;
use App\Modules\Task\Models\TaskTemplateGroup;
use App\Modules\Task\Resources\Api\V1\TaskRecurringScheduleResource;
use App\Modules\Task\Services\TaskTemplateSnapshot;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use stdClass;

final class AgentTaskScheduleCommands
{
    public const PACKAGE = 'task_schedule_config';

    public const INTERVALS = ['daily', 'weekly', 'monthly', 'quarterly'];

    private const CREATE = 'nexum.task_templates.create_schedule';

    private const UPDATE = 'nexum.task_templates.update_schedule';

    private const ACTIVE = 'nexum.task_templates.set_schedule_active';

    private const DELETE = 'nexum.task_templates.delete_schedule';

    public static function definitions(): array
    {
        $base = ['permission' => 'task.manage_templates', 'pack' => self::PACKAGE, 'principal_kinds' => ['employee']];
        $template = ['template_id' => 'id'];
        $schedule = $template + ['template_schedule_id' => 'id', 'expected_schedule_snapshot' => 'revision'];
        $config = ['schedule_name' => 'site_text', 'interval' => 'task_schedule_interval', 'next_run_at' => 'calendar_instant',
            'timezone' => 'calendar_timezone', 'due_offset_minutes' => 'task_schedule_offset?'];

        return [
            self::CREATE => $base + ['fields' => $template + ['expected_template_snapshot' => 'revision'] + $config,
                'description' => 'Create an active schedule for this customer under your own employee identity. Requires an exact grant for the template, which must be bound to this customer.'],
            self::UPDATE => $base + ['fields' => $schedule + $config,
                'description' => 'Update name, interval, next date and timezone on your own customer schedule. Supply its current snapshot. The original owner, creator and assignee remain bound.'],
            self::ACTIVE => $base + ['fields' => $schedule + ['is_active' => 'boolean'],
                'description' => 'Explicitly enable or disable your own customer schedule using its current snapshot.'],
            self::DELETE => $base + ['fields' => $schedule + ['confirm_delete' => 'boolean'], 'destructive' => true,
                'description' => 'Confirm deletion of your own customer schedule using its current snapshot. Existing generated history is preserved.'],
        ];
    }

    public static function nativeOperations(): array
    {
        $path = '/api/v1/task-templates/{template}/schedules';
        $routes = [
            self::CREATE => ['POST', $path, 'Native schedule creation under an active employee and exact customer/template grant.'],
            self::UPDATE => ['PUT', $path.'/{schedule}', 'Native configuration with original creator, customer, template and assignee retained.'],
            self::ACTIVE => ['PATCH', $path.'/{schedule}/active', 'Native active setter with exact customer/schedule grant and original creator.'],
            self::DELETE => ['DELETE', $path.'/{schedule}', 'Native confirmed schedule deletion with preserved generated history and direct operation receipt.'],
        ];

        return array_map(static fn (array $route): array => ['method' => $route[0], 'path' => $route[1],
            'parity' => ['status' => 'partial', 'evidence' => $route[2]]], $routes);
    }

    public static function execute(string $tool, array $args, Request $request, stdClass $principal): TaskRecurringTemplate
    {
        $actor = $request->user();
        $client = (int) $args['client_id'];
        $templateId = (int) $args['template_id'];
        $scope = (int) ($args['template_schedule_id'] ?? $templateId);
        self::requireGrant($principal, $tool, $client, $scope);
        if ($tool === self::CREATE) {
            $template = AgentTaskTemplates::exclusiveTemplates($client, $actor)->lockForUpdate()->findOrFail($templateId);
            abort_unless($template->is_active, 409, 'The task template is inactive.');
            abort_unless(hash_equals(app(TaskTemplateSnapshot::class)->fingerprint($template), $args['expected_template_snapshot']), 409, 'Review the current template preview.');
            app(ValidateTaskTemplateGraph::class)->handle($template->allItems()->with('dependencies')->get());
            $owner = Client::query()->where('active', true)->findOrFail($client);

            return app(SaveTaskRecurringSchedule::class)->handle($template, $owner, self::configuration($args), $actor);
        }
        $schedule = AgentTaskTemplates::schedules($client)->where('template_group_id', $templateId)->lockForUpdate()->findOrFail($scope);
        self::requireCreator($schedule, $actor);
        abort_unless(hash_equals(app(RunTaskScheduleViaApi::class)->snapshot($schedule), $args['expected_schedule_snapshot']), 409, 'Read the current schedule snapshot.');
        $template = $schedule->templateGroup;
        if ($tool === self::DELETE) {
            abort_unless($args['confirm_delete'] === true, 422, 'Confirm deleting the schedule.');
            app(DeleteTaskRecurringSchedule::class)->handle($template, $schedule, $actor);

            return $schedule;
        }
        if ($tool === self::ACTIVE) {
            if ((bool) $args['is_active']) {
                abort_unless($template->is_active && $schedule->owner?->active, 409, 'An active task template and customer are required.');
            }

            return app(SetTaskRecurringScheduleActive::class)->handle($template, $schedule, (bool) $args['is_active'], $actor);
        }
        $owner = Client::query()->where('active', true)->findOrFail($client);

        return app(SaveTaskRecurringSchedule::class)->handle($template, $owner,
            self::configuration($args, $schedule) + ['assigned_to' => $schedule->assigned_to], $actor, $schedule);
    }

    public static function result(string $operation, TaskRecurringTemplate $schedule, Request $request): array
    {
        if ($operation === self::DELETE) {
            return ['id' => $schedule->id, 'template_group_id' => $schedule->template_group_id, 'deleted' => true];
        }

        return Arr::except((new TaskRecurringScheduleResource($schedule))->resolve($request), ['last_failure_reason']);
    }

    public static function authorizeReceipt(stdClass $principal, stdClass $receipt, array $data, Request $request): void
    {
        $client = (int) $receipt->client_id;
        $scope = (int) $receipt->scope_object_id;
        abort_unless($receipt->principal_id === $principal->id, 404);
        self::requireGrant($principal, $receipt->tool, $client, $scope);
        if ($receipt->tool === self::DELETE) {
            abort_unless(TaskTemplateGroup::whereKey($data['data']['template_group_id'])->exists()
                && ! TaskRecurringTemplate::whereKey($data['object_id'])->exists(), 404);

            return;
        }
        $schedule = AgentTaskTemplates::schedules($client)->where('template_group_id', $data['data']['template_group_id'])
            ->findOrFail($data['object_id']);
        self::requireCreator($schedule, $request->user());
    }

    public static function validateGrant(string $tool, int $client, int $id, User $actor): void
    {
        if ($tool === self::CREATE) {
            AgentTaskTemplates::exclusiveTemplates($client, $actor)->findOrFail($id);

            return;
        }
        self::requireCreator(AgentTaskTemplates::schedules($client)->findOrFail($id), $actor);
    }

    public static function visible(stdClass $principal, string $tool): bool
    {
        return AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('object_id', '>', 0)->exists();
    }

    private static function configuration(array $args, ?TaskRecurringTemplate $schedule = null): array
    {
        return Arr::only($args, ['schedule_name', 'interval', 'next_run_at', 'timezone', 'due_offset_minutes'])
            + ['due_offset_minutes' => $schedule?->due_offset_minutes];
    }

    private static function requireGrant(stdClass $principal, string $tool, int $client, int $id): void
    {
        abort_unless($principal->kind === 'employee' && $id > 0 && AgentAccessIdentity::grants($principal)
            ->where('tool', $tool)->where('client_id', $client)->where('object_id', $id)->exists(), 403);
    }

    private static function requireCreator(TaskRecurringTemplate $schedule, User $actor): void
    {
        abort_unless($actor->isActive() && ! $actor->isSystemActor() && (int) $schedule->created_by === (int) $actor->id, 403);
    }
}
