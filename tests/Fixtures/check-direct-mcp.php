<?php

declare(strict_types=1);

use App\Modules\Task\Models\Task;
use App\Modules\Ticket\Models\Ticket;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$dir = realpath(getenv('NEXUM_E2E_DIR') ?: '');
if (! $dir || ! str_starts_with(basename($dir), 'nexum-mcp-e2e-') || ! is_file($dir.'/test-only')
    || getenv('APP_ENV') !== 'testing' || ! in_array(getenv('DB_DATABASE'), [$dir.'/psa.sqlite', $dir.'/restore.sqlite'], true) || getenv('DB_CONNECTION') !== 'sqlite') {
    exit(2);
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== getenv('DB_DATABASE')) {
    exit(2);
}
$fixture = json_decode(file_get_contents($dir.'/fixture.json'), true, flags: JSON_THROW_ON_ERROR);
$check = json_decode(file_get_contents($dir.'/check.json'), true, flags: JSON_THROW_ON_ERROR);
$task = Task::query()->whereKey($check['task'])->where('created_by', $fixture['user'])->where('client_id', $fixture['client'])->first();
$match = $task && $task->due_at?->toDateString() === '2035-06-15' && $task->estimated_minutes === 45
    && $task->checklistItems()->pluck('title')->all() === ['Inspect the synthetic record', 'Verify its receipt'];
$receipt = DB::table('mcp_operation_receipts')->where('id', $check['receipt'])->where('principal_id', $fixture['id'])
    ->where('task_reference', 'E2E-1')->where('correlation_id', $check['correlation'])->exists();
$expected = 1;
if (isset($check['paperclip'])) {
    $expected++;
    $runner = $check['paperclip'];
    $match = $match && $runner['task'] !== $check['task'] && Task::query()->whereKey($runner['task'])
        ->where('created_by', $fixture['user'])->where('client_id', $fixture['client'])->exists();
    $receipt = $receipt && DB::table('mcp_operation_receipts')->where('id', $runner['receipt'])->where('principal_id', $fixture['id'])
        ->where('tool', 'nexum.tasks.create')->where('client_id', $fixture['client'])
        ->where('task_reference', 'PC-E2E-1')->where('correlation_id', $runner['correlation'])->exists();
}
$stillBlocked = Task::query()->whereKey($fixture['ticket_task'])->whereNull('completed_at')->whereDoesntHave('timeEntries')->exists();
$ticket = Ticket::query()->whereKey($check['ticket'])->where('client_id', $fixture['client'])->where('created_by', $fixture['user'])
    ->where('priority_id', $fixture['ticket_priority'])->where('ticket_type_id', $fixture['ticket_type'])->first();
$ticketStored = $ticket && $ticket->events()->where('type', 'created')->where('actor_id', $fixture['user'])->count() === 1
    && DB::table('mcp_operation_receipts')->where('id', $check['ticketReceipt'])->where('principal_id', $fixture['id'])
        ->where('tool', 'nexum.tickets.create')->where('client_id', $fixture['client'])->exists();
if (! $match || ! $receipt || ! $stillBlocked || ! $ticketStored || Ticket::query()->count() !== 2
    || Task::query()->count() !== $expected + 1 || DB::table('mcp_operation_receipts')->count() !== $expected + 1) {
    exit(1);
}
file_put_contents($dir.'/verified-receipt', $check['receipt']);
