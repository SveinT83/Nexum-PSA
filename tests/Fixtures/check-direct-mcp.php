<?php

declare(strict_types=1);

use App\Modules\Task\Models\Task;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$dir = realpath(getenv('NEXUM_E2E_DIR') ?: '');
if (! $dir || ! str_starts_with(basename($dir), 'nexum-mcp-e2e-') || ! is_file($dir.'/test-only')
    || getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== $dir.'/psa.sqlite' || getenv('DB_CONNECTION') !== 'sqlite') {
    exit(2);
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== $dir.'/psa.sqlite') {
    exit(2);
}
$fixture = json_decode(file_get_contents($dir.'/fixture.json'), true, flags: JSON_THROW_ON_ERROR);
$check = json_decode(file_get_contents($dir.'/check.json'), true, flags: JSON_THROW_ON_ERROR);
$match = Task::query()->whereKey($check['task'])->where('created_by', $fixture['user'])->where('client_id', $fixture['client'])->exists();
$receipt = DB::table('mcp_operation_receipts')->where('id', $check['receipt'])->where('principal_id', $fixture['id'])
    ->where('task_reference', 'E2E-1')->where('correlation_id', $check['correlation'])->exists();
if (! $match || ! $receipt || Task::query()->count() !== 1 || DB::table('mcp_operation_receipts')->count() !== 1) {
    exit(1);
}
file_put_contents($dir.'/verified-receipt', $check['receipt']);
