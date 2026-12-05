<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Task\Controllers\Api\V1\TaskController;
use App\Modules\Task\Models\Task;
use App\Modules\Task\Services\TaskApiScope;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Ticket\Models\TicketPriority;
use App\Modules\Ticket\Models\TicketQueue;
use App\Modules\WorkContext\Actions\ResolveWorkContext;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\InputBag;

final class AgentTaskClassification
{
    public const READ = 'nexum.tasks.classification';

    public const WRITE = 'nexum.tasks.set_classification';

    private const LOOKUPS = ['category_id' => Category::class, 'priority_id' => TicketPriority::class, 'queue_id' => TicketQueue::class];

    public static function definitions(): array
    {
        return [self::READ => ['permission' => 'task.view', 'pack' => 'projects',
            'fields' => ['client_id' => 'id', 'task_id' => 'id'],
            'description' => 'Read the queue, priority, category and revision for a granted task owned by the selected customer.']];
    }

    public static function commands(): array
    {
        return [self::WRITE => ['permission' => 'task.update', 'pack' => 'projects',
            'fields' => ['task_id' => 'id', 'expected_revision' => 'revision'] + array_fill_keys(array_keys(self::LOOKUPS), 'nullable_id?'),
            'description' => 'Set the queue, priority or category of a granted customer-owned task using its current revision. Supply at least one field. Null clears that value. Find active IDs with tasks.form_options.']];
    }

    public static function nativeOperations(): array
    {
        $path = '/api/v1/tasks/{task}';

        return [self::READ => ['method' => 'GET', 'path' => $path, 'parity' => ['status' => 'partial',
            'evidence' => 'Read classification and revision on an expressly granted, visible Client-owned task.']],
            self::WRITE => array_map(static fn (string $method): array => ['method' => $method, 'path' => $path,
                'parity' => ['status' => 'partial', 'evidence' => 'Native Task update validation and history for queue, priority and category only, with a customer-bound receipt.']], ['PATCH', 'PUT'])];
    }

    public static function read(array $args, Request $request): array
    {
        $task = self::task((int) $args['client_id'], (int) $args['task_id'], $request->user());

        return $task->only(['id', 'client_id', ...array_keys(self::LOOKUPS)]) + ['revision' => self::revision($task)];
    }

    public static function execute(array $args, Request $request): Task
    {
        $task = self::task((int) $args['client_id'], (int) $args['task_id'], $request->user());
        abort_unless(hash_equals(self::revision($task), $args['expected_revision']), 409, 'The task changed. Read its current classification.');
        $changes = Arr::only($args, array_keys(self::LOOKUPS));
        abort_if($changes === [], 422, 'Supply at least one classification field.');
        foreach ($changes as $field => $id) {
            if ($id !== null) {
                $class = self::LOOKUPS[$field];
                $class::query()->where('is_active', true)->lockForUpdate()->findOrFail($id);
            }
        }
        $native = clone $request;
        $native->query = new InputBag();
        $native->setJson(new InputBag($changes));

        return app(TaskController::class)->update($native, $task, app(ResolveWorkContext::class))->resource;
    }

    public static function task(int $client, int $id, User $actor): Task
    {
        $task = Task::query()->where('client_id', $client)->where('owner_type', (new Client)->getMorphClass())->where('owner_id', $client)
            ->lockForUpdate()->findOrFail($id);
        app(TaskApiScope::class)->assert($task, $actor);

        return $task;
    }

    private static function revision(Task $task): string
    {
        return hash('sha256', json_encode($task->getRawOriginal(), JSON_THROW_ON_ERROR));
    }
}
